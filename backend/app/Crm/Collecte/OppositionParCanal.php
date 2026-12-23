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
        if ((bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, ?, NULL, NULL) AS o', [$workspaceId, $e164])->o) {
            return true; // registre V2-01 : un numéro déjà opposé reste fermé, même fiche effacée depuis
        }
        $empreintes = [self::empreinteTelephone($e164), hash('sha256', $e164)]; // sha256 : lecture seulement, ancien format, ne rien laisser passer
        if (DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)->where('portee', 'telephone')->whereIn('empreinte', $empreintes)->exists()) {
            return true;
        }
        $hashs = array_values(array_unique(array_merge(NormaliseurTelephone::empreintesARechercher($brut), NormaliseurTelephone::empreintesARechercher($e164))));
        $variantes = array_values(array_unique(array_merge(ListeSuppression::variantesTelephone($brut), ListeSuppression::variantesTelephone($e164))));
        $q = DB::table('opt_out')->where('scope', 'business')->where(function ($w) use ($hashs, $variantes): void {
            $w->whereIn('phone_hash', $hashs);
            if ($variantes !== []) {
                $w->orWhereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($variantes), '?')) . ')', $variantes);
            }
        });

        return $q->exists();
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
