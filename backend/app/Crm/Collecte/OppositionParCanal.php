<?php

namespace App\Crm\Collecte;

use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * V2-47 / V2-11 — opposition PAR CANAL (e-mail, SMS, appel) d'un commercial collecté, contrôlée à l'ingestion.
 *
 * - Une opposition ne supprime RIEN : elle ajoute une ligne (`commerciaux_collectes_oppositions_canaux`, ajout seul) ; un déclencheur en base
 *   retire alors le canal de `canaux_disponibles`. Le commercial, son téléphone et son empreinte d'e-mail restent.
 * - Sources d'opposition lues : liste de suppression (adresse), registre manuel (adresse, domaine, téléphone), oppositions déjà posées sur la fiche.
 * - Un numéro au registre ferme `appel` ET `sms` (même numéro, même personne). Une adresse ou un domaine ferme `email` seulement.
 * - Aucun envoi, aucun appel : ce service ne fait que lire des listes et écrire des oppositions.
 * - Hypothèse (fiche V2-47 introuvable dans docs/) : le contrôle se fait à l'ingestion ; V2-03/04 appelle `appliquerALIngestion()`.
 */
final class OppositionParCanal
{
    public const CANAUX = ['email', 'sms', 'appel'];

    /** Numéro E.164 normalisé (espaces, points et tirets retirés), ou exception au message français. */
    public static function normaliserTelephone(string $numero): string
    {
        $n = (string) preg_replace('/[\s.\-()]/', '', trim($numero));
        if (preg_match('/^\+[1-9][0-9]{6,14}$/', $n) !== 1) {
            throw new InvalidArgumentException('Numéro invalide (format international attendu, exemple : +33100000000).');
        }

        return $n;
    }

    public static function empreinteTelephone(string $e164): string
    {
        return hash('sha256', $e164);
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
            if (ListeSuppression::estSupprimee($adresse)
                || RegistreOppositionManuel::refuse($workspaceId, $adresse, null)
                || DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)->where('portee', 'adresse')->where('empreinte', $empreinte)->exists()) {
                $poses[] = 'email';
            }
        }
        if ($telephone !== null && trim($telephone) !== '') {
            try {
                $n = self::normaliserTelephone($telephone);
            } catch (InvalidArgumentException) {
                $n = null; // numéro illisible : pas de correspondance possible, la validation relève de l'ingestion
            }
            // Registre d'empreintes V2-01 : un numéro déjà opposé (même fiche effacée depuis) reste fermé.
            if ($n !== null && (bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, ?, NULL) AS o', [$workspaceId, $n])->o) {
                array_push($poses, 'appel', 'sms');
            }
            if ($n !== null && DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)->where('portee', 'telephone')->where('empreinte', self::empreinteTelephone($n))->exists()) {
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
