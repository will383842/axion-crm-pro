<?php

namespace App\Crm\Collecte;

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
 *   `EligibiliteCampagne::peutRecevoir` ; téléphone : `opt_out.phone` toutes écritures et `opt_out.phone_hash` HMAC), registre manuel
 *   (adresse, domaine, téléphone), registre durable des fiches effacées, oppositions déjà posées sur la fiche.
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
     * Inscrit un numéro au registre d'opposition (portée « telephone »). Idempotent, ajout seul.
     */
    public function inscrireTelephone(string $workspaceId, string $numero, string $motif, string $auteur): void
    {
        foreach (self::numerosAInscrire($numero) as $n) {
            $this->inscrireForme($workspaceId, $n, $motif, $auteur);
        }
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
     *
     * @return list<string> E.164
     */
    public static function numerosIrreguliers(?string $portee = null): array
    {
        $champs = DB::table('opt_out')->whereNotNull('phone')->when($portee !== null, static fn ($q) => $q->where('scope', $portee))
            ->whereRaw(NormaliseurTelephone::irregulierSql('phone'))->distinct()->pluck('phone')->all();

        return array_values(array_unique(array_merge([], ...array_map(static fn (mixed $c): array => NumerosDuChamp::lire((string) $c), $champs))));
    }

    /**
     * Canaux opposés pour ces coordonnées (et, si connue, la fiche).
     *
     * @return list<string> sous-ensemble trié de {@see self::CANAUX}
     */
    public function canauxOpposes(string $workspaceId, ?string $email, ?string $telephone, ?string $commercialId = null): array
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
        if ($telephone !== null && trim($telephone) !== '') {
            try {
                $n = self::normaliserTelephone($telephone);
            } catch (InvalidArgumentException) {
                $n = null;
            }
            if ($n === null || $this->telephoneOppose($workspaceId, $n, $telephone)) {
                // Illisible : on ne sait pas qui c'est, on ne l'appelle ni ne lui écrit par SMS. Fermer, jamais ouvrir.
                array_push($poses, 'appel', 'sms');
            }
        }
        if ($commercialId !== null) {
            // Fiche opposée ou effacée : aucun canal n'est ouvert.
            $fiche = DB::table('commerciaux_collectes')->where('workspace_id', $workspaceId)->where('id', $commercialId)->first(['oppose_le', 'efface_le']);
            if ($fiche !== null && ($fiche->oppose_le !== null || $fiche->efface_le !== null)) {
                array_push($poses, ...self::CANAUX);
            }
            $deja = DB::table('commerciaux_collectes_oppositions_canaux')->where('workspace_id', $workspaceId)->where('commercial_id', $commercialId)->pluck('canal')->all();
            $poses = array_merge($poses, $deja);
        }
        $poses = array_values(array_unique($poses));
        sort($poses);

        return $poses;
    }

    /** Numéro opposé : registre durable des fiches, registre manuel (HMAC, ou ancien sha256), opt_out global (écritures et empreinte). */
    private function telephoneOppose(string $workspaceId, string $e164, string $brut): bool
    {
        // Chaque forme sous laquelle ce numéro a pu être inscrit, lecture ancienne comprise.
        $formes = array_values(array_unique([...NormaliseurTelephone::formesInternationales($e164), ...NormaliseurTelephone::formesInternationales($brut)]));
        if (self::auRegistreDesFiches($workspaceId, $formes)) {
            return true; // registre V2-01 : un numéro déjà opposé reste fermé, même fiche effacée depuis
        }
        $empreintes = [];
        foreach ($formes as $forme) {
            array_push($empreintes, self::empreinteTelephone($forme), hash('sha256', $forme)); // sha256 : lecture seulement, ancien format, ne rien laisser passer
        }
        if (DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)->where('portee', 'telephone')->whereIn('empreinte', $empreintes)->exists()) {
            return true;
        }
        if (array_intersect([$e164, NormaliseurTelephone::equivalente($e164)], self::numerosIrreguliers('business')) !== []) {
            return true;
        }
        $hashs = array_values(array_unique(array_merge(NormaliseurTelephone::empreintesARechercher($brut), NormaliseurTelephone::empreintesARechercher($e164))));
        $variantes = array_values(array_unique(array_merge(ListeSuppression::variantesTelephone($brut), NumerosDuChamp::chiffres($e164))));
        $q = DB::table('opt_out')->where('scope', 'business')->where(function ($w) use ($hashs, $variantes): void {
            $w->whereIn('phone_hash', $hashs);
            if ($variantes !== []) {
                $w->orWhereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($variantes), '?')) . ')', $variantes);
            }
        });

        return $q->exists();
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
