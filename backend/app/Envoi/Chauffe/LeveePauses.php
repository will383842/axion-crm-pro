<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\JourEnvoi;
use App\Envoi\Smtp\DepotBoites;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Levée HUMAINE d'une pause de domaine ou de boîte : commandes locales seulement, jamais une route ni une tâche planifiée. Verrou, puis
 * relecture de la pause et de ses causes, puis levée et trace, dans UNE transaction : une pause qui se pose en même temps passe avant
 * (elle est relue) ou après (elle s'applique).
 */
final class LeveePauses
{
    public function __construct(
        private readonly DepotChauffe $chauffe,
        private readonly DepotBoites $boites,
        private readonly DepotSocle $socle,
        private readonly CausesDePause $causes,
    ) {}

    /** @return ?list<string> null : aucune pause ; vide : levée ; sinon les causes du refus (rien n'est écrit) */
    public function domaine(string $ws, string $domaine, string $auteur, string $motif): ?array
    {
        [$auteur, $motif] = self::valider($auteur, $motif);

        return DB::transaction(function () use ($ws, $domaine, $auteur, $motif): ?array {
            $this->chauffe->verrouillerPauseDomaine($ws, $domaine);
            if ($this->chauffe->domaineEnPause($ws, $domaine) === null) {
                return null;
            }
            $causes = $this->causes->domaine($ws, $domaine);
            if ($causes === []) {
                $this->chauffe->leverPauseDomaine($ws, $domaine, $auteur, JourEnvoi::de(), $motif);
            }

            return $causes;
        });
    }

    /** @return ?list<string> comme {@see self::domaine()} ; null aussi pour une boîte inconnue de cet espace */
    public function boite(string $ws, string $boiteId, string $auteur, string $motif): ?array
    {
        [$auteur, $motif] = self::valider($auteur, $motif);

        return DB::transaction(function () use ($ws, $boiteId, $auteur, $motif): ?array {
            $pause = $this->boites->verrouillerPause($ws, $boiteId);
            if ($pause === null) {
                return null;
            }
            $causes = $this->causes->boite($ws, $boiteId, $pause['domaine']);
            if ($causes === []) {
                $this->socle->journaliser($ws, 'pause_boite_levee', $auteur, ['boite' => $boiteId, 'motif' => $motif, 'pause_motif' => $pause['motif']]);
                $this->boites->reprendre($ws, $boiteId);
            }

            return $causes;
        });
    }

    /** @return array{0: string, 1: string} auteur et motif nettoyés (mêmes règles que l'attestation du serveur réel) */
    private static function valider(string $auteur, string $motif): array
    {
        if (! mb_check_encoding($auteur . $motif, 'UTF-8') || preg_match('/[\p{Cf}\p{Cc}]/u', $auteur . $motif) === 1) {
            throw new InvalidArgumentException('Texte invalide (UTF-8 sans caractère de contrôle).');
        }
        [$auteur, $motif] = [DepotPreuves::nettoyer($auteur), DepotPreuves::nettoyer($motif)];
        if ($auteur === '' || mb_strlen($auteur) > 100 || DepotPreuves::ressembleAUneAdresse($auteur)) {
            throw new InvalidArgumentException('--auteur est obligatoire (1 à 100 caractères, sans adresse e-mail).');
        }
        if (mb_strlen($motif) < 10 || mb_strlen($motif) > 500 || DepotPreuves::ressembleAUneAdresse($motif)) {
            throw new InvalidArgumentException('--motif est obligatoire (10 à 500 caractères, sans adresse e-mail).');
        }

        return [$auteur, $motif];
    }
}
