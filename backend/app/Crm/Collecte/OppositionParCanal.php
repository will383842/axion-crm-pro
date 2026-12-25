<?php

namespace App\Crm\Collecte;

use App\Crm\Campagnes\Segments;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * V2-47 / V2-11 — opposition PAR CANAL (e-mail, SMS, appel) d'un commercial collecté, contrôlée à l'ingestion.
 *
 * - Une opposition ne supprime RIEN : elle ajoute une ligne (`commerciaux_collectes_oppositions_canaux`, ajout seul) ; un déclencheur en base
 *   retire alors le canal de `canaux_disponibles`. Le commercial, son téléphone et son empreinte d'e-mail restent.
 * - Sources d'opposition lues : liste de suppression ET table globale `opt_out` (adresse : MÊME vérification que les campagnes,
 *   `EligibiliteCampagne::peutRecevoir` ; téléphone : {@see NumeroOppose}, toutes écritures et toutes portées), registre manuel
 *   (adresse, domaine, téléphone), registre durable des fiches effacées, oppositions de la personne ({@see self::personne()}).
 * - Téléphone : TOUJOURS ramené à la forme internationale de l'ingestion (`NormaliseurTelephone::internationale`, DOM compris) à l'inscription
 *   comme à la lecture ; empreinte HMAC (`EmpreinteTelephone`), jamais un sha256 sans clé. Numéro illisible : `appel` et `sms` sont FERMÉS.
 * - ⚠️ `canaux_disponibles` ne suffit JAMAIS à autoriser un envoi : c'est une liste dérivée à l'écriture, périmée dès qu'une opposition
 *   arrive ailleurs (opt_out, désinscription, registre). Tout envoi revérifie au moment d'envoyer : {@see self::peutContacter()}.
 * - Un numéro au registre ferme `appel` ET `sms` (même numéro, même personne). Une adresse ou un domaine ferme `email` seulement.
 * - Aucun envoi, aucun appel : ce service ne fait que lire des listes et écrire des oppositions.
 * - Hypothèse (fiche V2-47 introuvable dans docs/) : le contrôle se fait à l'ingestion ; V2-03/04 appelle `appliquerALIngestion()`.
 */
final class OppositionParCanal
{
    public const CANAUX = ['email', 'sms', 'appel'];

    /** Numéro E.164 au format de l'ingestion (DOM compris), ou exception au message français. */
    public static function normaliserTelephone(string $numero): string
    {
        $n = NormaliseurTelephone::internationale($numero);
        if ($n === null || preg_match('/^\+[1-9][0-9]{6,14}$/', $n) !== 1) {
            throw new InvalidArgumentException('Numéro invalide (format international attendu, exemple : +33100000000).');
        }

        return $n;
    }

    /** Empreinte HMAC à clé (jamais un sha256 nu : l'espace des numéros s'inverse en quelques minutes). */
    public static function empreinteTelephone(string $e164): string
    {
        return EmpreinteTelephone::de($e164);
    }

    /**
     * Inscrit un numéro au registre d'opposition (portée « telephone »). Idempotent, ajout seul. Les fiches qui le portent sont marquées :
     * le refus survit au remplacement du numéro ({@see EcartTelephone}).
     *
     * @return bool vrai si une ligne est née
     */
    public function inscrireTelephone(string $workspaceId, string $numero, string $motif, string $auteur): bool
    {
        $numeros = self::numerosAInscrire($numero);
        $nees = 0;
        foreach ($numeros as $n) {
            $nees += $this->inscrireForme($workspaceId, $n, $motif, $auteur);
        }
        EcartTelephone::marquerPorteurs($numeros, $workspaceId);
        (new TransmissionsSortantes)->signalerNumerosSansBloquer($workspaceId, $numeros, 'registre_manuel'); // MC-08

        return $nees > 0;
    }

    /**
     * Comme {@see self::inscrireTelephone()}, pour un champ DÉJÀ gardé sur une fiche : illisible, il ne lève pas. Il est inscrit sous la
     * forme que lui donnait la lecture d'avant, s'il en avait une (« +33 1 99 00 00 7 »).
     *
     * @return bool vrai si une ligne est née
     */
    public function inscrireChamp(string $workspaceId, string $champ, string $motif, string $auteur): bool
    {
        $lus = NumerosDuChamp::lire($champ);
        $nees = 0;
        foreach ($lus === [] ? NormaliseurTelephone::formesInternationales($champ) : $lus as $n) {
            $nees += $this->inscrireForme($workspaceId, $n, $motif, $auteur);
        }

        return $nees > 0;
    }

    private function inscrireForme(string $workspaceId, string $e164, string $motif, string $auteur): int
    {
        return DB::table('envoi_oppositions_registre')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'portee' => 'telephone',
            'empreinte' => self::empreinteTelephone($e164),
            'valeur' => null,
            'valeur_chiffree' => Crypt::encryptString($e164),
            'motif' => trim($motif),
            'source' => 'manuel',
            'auteur' => $auteur,
        ]);
    }

    /**
     * Les numéros d'une saisie, à opposer tous : « 01 99 00 00 71 / 72 » en porte deux. Aucun lisible : exception au message français.
     *
     * @return non-empty-list<string> E.164
     */
    public static function numerosAInscrire(string $numero): array
    {
        $lus = NumerosDuChamp::lire($numero);

        return $lus === [] ? [self::normaliserTelephone($numero)] : $lus;
    }

    /**
     * Les numéros de `opt_out` qu'une comparaison de chiffres ne retrouve pas (« 01 99 00 00 70 / 71 », poste, texte), extraits un à un.
     * Toutes portées : un refus vaut partout.
     *
     * @return list<string> E.164
     */
    public static function numerosIrreguliers(): array
    {
        $champs = DB::table('opt_out')->whereNotNull('phone')->whereRaw(NormaliseurTelephone::irregulierSql('phone'))->distinct()->pluck('phone')->all();

        return array_values(array_unique(array_merge([], ...array_map(static fn (mixed $c): array => NumerosDuChamp::lire((string) $c), $champs))));
    }

    /**
     * Canaux opposés pour ces coordonnées (et, si connue, la fiche).
     *
     * @param  bool  $illisibleFerme  faux : ne rendre que les VRAIES oppositions, pour les poser sur la fiche (irréversible) quand le numéro
     *                                illisible va justement être corrigé ; les numéros qu'il contient restent jugés
     * @return list<string> sous-ensemble trié de {@see self::CANAUX}
     */
    public function canauxOpposes(string $workspaceId, ?string $email, ?string $telephone, ?string $commercialId = null, bool $illisibleFerme = true): array
    {
        $poses = [];
        if ($email !== null && trim($email) !== '') {
            $adresse = mb_strtolower(trim($email));
            $empreinte = ListeSuppression::empreinte($adresse);
            if (! EligibiliteCampagne::peutRecevoir($adresse, 'business') // opt_out (global) + liste de suppression
                || (bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, NULL, NULL, ?) AS o', [$workspaceId, $empreinte])->o
                || RegistreOppositionManuel::refuse($workspaceId, $adresse, null)
                || DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)->where('portee', 'adresse')->where('empreinte', $empreinte)->exists()) {
                $poses[] = 'email';
            }
        }
        $personne = $commercialId === null ? ['canaux' => [], 'numeros' => [], 'emails' => [], 'actuels' => [], 'fiches' => []] : self::personne($workspaceId, $commercialId);
        if ($telephone !== null && trim($telephone) !== '') {
            array_unshift($personne['numeros'], $telephone);
            array_unshift($personne['actuels'], $telephone);
        }

        return self::fermes($workspaceId, $personne, NumeroOppose::lesquels($workspaceId, $personne['numeros']), $poses, $illisibleFerme);
    }

    /**
     * Canaux fermés de plusieurs fiches, lus en peu de requêtes (export) : même règle que {@see self::canauxOpposes()}.
     *
     * @param  list<string>  $fiches
     * @return array<string, list<string>>
     */
    public static function canauxOpposesParFiche(string $workspaceId, array $fiches): array
    {
        $personnes = self::personnes($workspaceId, $fiches);
        $refuses = NumeroOppose::lesquels($workspaceId, array_merge([], ...array_values(array_map(static fn (array $p): array => $p['numeros'], $personnes))));

        return array_map(static fn (array $p): array => self::fermes($workspaceId, $p, $refuses), $personnes);
    }

    /**
     * @param  array{canaux: list<string>, numeros: list<string>, emails: list<string>, actuels: list<string>}  $personne
     * @param  list<string>  $refuses  numéros opposés
     * @param  list<string>  $poses  canaux déjà connus fermés
     * @return list<string>
     */
    private static function fermes(string $workspaceId, array $personne, array $refuses, array $poses = [], bool $illisibleFerme = true): array
    {
        $poses = [...$poses, ...self::canauxHorsNumeros($workspaceId, $personne)];
        // Illisible : on ne sait pas qui c'est, on ne l'appelle ni ne lui écrit par SMS. Fermer, jamais ouvrir. Un ANCIEN numéro illisible ne
        // ferme rien à lui seul : ce qu'il contient est jugé par NumeroOppose.
        $illisibles = ! $illisibleFerme ? [] : array_filter($personne['actuels'], static fn (string $n): bool => NormaliseurTelephone::internationale($n) === null);
        if ($illisibles !== [] || array_intersect($personne['numeros'], $refuses) !== []) {
            array_push($poses, 'appel', 'sms');
        }
        $poses = array_values(array_unique($poses));
        sort($poses);

        return $poses;
    }

    /**
     * Ce qui se lit sans clé d'empreinte : canaux posés sur la personne, et e-mail d'une de ses fiches refusé dans une liste.
     *
     * @param  array{canaux: list<string>, numeros: list<string>, emails: list<string>}  $personne
     * @return list<string>
     */
    public static function canauxHorsNumeros(string $workspaceId, array $personne): array
    {
        $canaux = $personne['canaux'];
        foreach (in_array('email', $canaux, true) ? [] : $personne['emails'] as $empreinte) {
            if (Segments::emailOpposeParEmpreinte($workspaceId, $empreinte)) {
                return [...$canaux, 'email'];
            }
        }

        return $canaux;
    }

    /**
     * L'opposition suit la PERSONNE : une fiche, celle à laquelle elle est rattachée et toutes celles qui lui sont rattachées, de proche en
     * proche. Rend les canaux fermés posés sur l'une d'elles, leurs empreintes d'e-mail et tous leurs numéros, actuels et ANCIENS (un refus peut
     * arriver après une correction ou une fusion). Une seule fiche opposée ou effacée en entier : aucun canal n'est ouvert.
     * `actuels` : les seuls numéros portés aujourd'hui ; `fiches` : les identifiants de la personne.
     *
     * @return array{canaux: list<string>, numeros: list<string>, emails: list<string>, actuels: list<string>, fiches: list<string>}
     */
    public static function personne(string $workspaceId, string $commercialId): array
    {
        return self::personnes($workspaceId, [$commercialId])[strtolower($commercialId)];
    }

    /**
     * @param  list<string>  $fiches
     * @return array<string, array{canaux: list<string>, numeros: list<string>, emails: list<string>, actuels: list<string>, fiches: list<string>}> par identifiant en minuscules, comme la base le rend
     */
    public static function personnes(string $workspaceId, array $fiches): array
    {
        $racines = array_values(array_unique(array_map('strtolower', $fiches)));
        $canaux = $numeros = $emails = $actuels = $membresDe = array_fill_keys($racines, []);
        if ($fiches === []) {
            return [];
        }
        $membres = []; // fiche de la personne → fiches demandées
        foreach (DB::select(
            'WITH RECURSIVE haut(racine, id) AS (
                SELECT r, r FROM unnest(?::uuid[]) AS r
                UNION SELECT haut.racine, c.fusionnee_dans FROM commerciaux_collectes c JOIN haut ON c.id = haut.id WHERE c.workspace_id = ? AND c.fusionnee_dans IS NOT NULL
             ), toutes(racine, id) AS (
                SELECT racine, id FROM haut
                UNION SELECT toutes.racine, c.id FROM commerciaux_collectes c JOIN toutes ON c.fusionnee_dans = toutes.id WHERE c.workspace_id = ?
             )
             SELECT racine, c.id, c.telephone, c.email_empreinte, (c.oppose_le IS NOT NULL OR c.efface_le IS NOT NULL) AS fermee
             FROM commerciaux_collectes c JOIN toutes USING (id) WHERE c.workspace_id = ?',
            ['{' . implode(',', $racines) . '}', $workspaceId, $workspaceId, $workspaceId],
        ) as $l) {
            $membres[(string) $l->id][] = $racine = (string) $l->racine;
            $membresDe[$racine][] = (string) $l->id;
            $numeros[$racine][] = $actuels[$racine][] = (string) $l->telephone;
            $emails[$racine][] = trim((string) $l->email_empreinte);
            if ($l->fermee) {
                $canaux[$racine] = self::CANAUX;
            }
        }
        $ids = array_map('strval', array_keys($membres));
        foreach (DB::table('commerciaux_collectes_oppositions_canaux')->where('workspace_id', $workspaceId)->whereIn('commercial_id', $ids)->get(['commercial_id', 'canal']) as $l) {
            foreach ($membres[(string) $l->commercial_id] as $racine) {
                $canaux[$racine][] = (string) $l->canal;
            }
        }
        foreach (DB::table('commerciaux_collectes_historique')->where('workspace_id', $workspaceId)->whereIn('commercial_id', $ids)
            ->where('champ', 'telephone')->whereNotNull('valeur')->orderBy('id')->get(['commercial_id', 'valeur']) as $l) {
            foreach ($membres[(string) $l->commercial_id] as $racine) {
                $numeros[$racine][] = (string) $l->valeur;
            }
        }
        $propres = static fn (array $v): array => array_values(array_unique(array_filter($v, static fn (string $x): bool => $x !== '')));

        $personnes = [];
        foreach ($racines as $racine) {
            $personnes[$racine] = ['canaux' => $propres($canaux[$racine]), 'numeros' => $propres($numeros[$racine]), 'emails' => $propres($emails[$racine]),
                'actuels' => $propres($actuels[$racine]), 'fiches' => $propres($membresDe[$racine])];
        }

        return $personnes;
    }

    /**
     * L'une de ces formes est-elle au registre durable des fiches (opposées ou effacées) ?
     *
     * @param  list<string>  $formes  E.164
     */
    public static function auRegistreDesFiches(string $workspaceId, array $formes): bool
    {
        return $formes !== [] && (bool) DB::selectOne(
            'SELECT bool_or(commerciaux_collectes_opposee(?::uuid, t, NULL, NULL)) AS o FROM unnest(?::text[]) AS t',
            [$workspaceId, '{' . implode(',', $formes) . '}'],
        )->o;
    }

    /**
     * À appeler AU MOMENT D'ENVOYER (ou d'appeler) : vrai seulement si le canal n'est opposé nulle part à cet instant.
     * `canaux_disponibles` peut être périmé : il ne remplace jamais ce contrôle.
     */
    public function peutContacter(string $workspaceId, string $canal, ?string $email, ?string $telephone, ?string $commercialId = null): bool
    {
        if (! in_array($canal, self::CANAUX, true)) {
            return false;
        }

        return ! in_array($canal, $this->canauxOpposes($workspaceId, $email, $telephone, $commercialId), true);
    }

    /** Pose une opposition sur la fiche (idempotent, ajout seul). */
    public function enregistrer(string $workspaceId, string $commercialId, string $canal, string $source): void
    {
        if (! in_array($canal, self::CANAUX, true)) {
            throw new InvalidArgumentException('Canal inconnu (email, sms ou appel).');
        }
        DB::table('commerciaux_collectes_oppositions_canaux')->insertOrIgnore([
            'workspace_id' => $workspaceId, 'commercial_id' => $commercialId, 'canal' => $canal, 'source' => $source,
        ]);
    }

    /**
     * Contrôle d'ingestion : écrit sur la fiche chaque opposition trouvée dans les listes. Rejouable.
     *
     * @return list<string> canaux opposés (tous, y compris ceux déjà posés)
     */
    public function appliquerALIngestion(string $workspaceId, string $commercialId, ?string $email, ?string $telephone): array
    {
        $opposes = $this->canauxOpposes($workspaceId, $email, $telephone, $commercialId);
        foreach ($opposes as $canal) {
            $this->enregistrer($workspaceId, $commercialId, $canal, 'registre_ingestion');
        }

        return $opposes;
    }
}
