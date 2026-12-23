<?php

namespace App\Crm\Collecte;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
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
     * Inscrit un numéro au registre d'opposition (portée « telephone »). Idempotent, ajout seul.
     */
    public function inscrireTelephone(string $workspaceId, string $numero, string $motif, string $auteur): void
    {
        $n = self::normaliserTelephone($numero);
        DB::table('envoi_oppositions_registre')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'portee' => 'telephone',
            'empreinte' => self::empreinteTelephone($n),
            'valeur' => null,
            'valeur_chiffree' => Crypt::encryptString($n),
            'motif' => trim($motif),
            'source' => 'manuel',
            'auteur' => $auteur,
        ]);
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
        $personne = $commercialId === null ? ['canaux' => [], 'numeros' => []] : self::personne($workspaceId, $commercialId);
        $poses = array_merge($poses, $personne['canaux']);
        $numeros = array_values(array_unique($telephone !== null && trim($telephone) !== '' ? [$telephone, ...$personne['numeros']] : $personne['numeros']));
        // Illisible : on ne sait pas qui c'est, on ne l'appelle ni ne lui écrit par SMS. Fermer, jamais ouvrir.
        $illisibles = array_filter($numeros, static fn (string $n): bool => NormaliseurTelephone::internationale($n) === null);
        if ($illisibles !== [] || NumeroOppose::parmi($workspaceId, $numeros)) {
            array_push($poses, 'appel', 'sms');
        }
        $poses = array_values(array_unique($poses));
        sort($poses);

        return $poses;
    }

    /**
     * L'opposition suit la PERSONNE : une fiche, celle à laquelle elle est rattachée et toutes celles qui lui sont rattachées, de proche en
     * proche. Rend les canaux fermés posés sur l'une d'elles, et tous leurs numéros, actuels et ANCIENS (un refus peut arriver après une
     * correction ou une fusion). Une seule fiche opposée ou effacée en entier : aucun canal n'est ouvert.
     *
     * @return array{canaux: list<string>, numeros: list<string>}
     */
    public static function personne(string $workspaceId, string $commercialId): array
    {
        $fiches = DB::select(
            'WITH RECURSIVE haut(id) AS (
                SELECT ?::uuid
                UNION SELECT c.fusionnee_dans FROM commerciaux_collectes c JOIN haut ON c.id = haut.id WHERE c.workspace_id = ? AND c.fusionnee_dans IS NOT NULL
             ), toutes(id) AS (
                SELECT id FROM haut
                UNION SELECT c.id FROM commerciaux_collectes c JOIN toutes ON c.fusionnee_dans = toutes.id WHERE c.workspace_id = ?
             )
             SELECT c.id, c.telephone, (c.oppose_le IS NOT NULL OR c.efface_le IS NOT NULL) AS fermee
             FROM commerciaux_collectes c JOIN toutes USING (id) WHERE c.workspace_id = ?',
            [$commercialId, $workspaceId, $workspaceId, $workspaceId],
        );
        $ids = array_column($fiches, 'id');
        $canaux = in_array(true, array_column($fiches, 'fermee'), true) ? self::CANAUX
            : DB::table('commerciaux_collectes_oppositions_canaux')->where('workspace_id', $workspaceId)->whereIn('commercial_id', $ids)->pluck('canal')->all();
        $anciens = DB::table('commerciaux_collectes_historique')->where('workspace_id', $workspaceId)->whereIn('commercial_id', $ids)
            ->where('champ', 'telephone')->whereNotNull('valeur')->pluck('valeur')->all();
        $chaines = static fn (array $v): array => array_values(array_unique(array_map('strval', array_filter($v))));

        return ['canaux' => $chaines($canaux), 'numeros' => $chaines([...array_column($fiches, 'telephone'), ...$anciens])];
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
