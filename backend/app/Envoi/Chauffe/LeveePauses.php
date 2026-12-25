<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\JourEnvoi;
use App\Envoi\ListesNoires\DepotControlesDb;
use App\Envoi\ListesNoires\Ressource;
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
    /** Dit d'une pause de liste noire dont le retrait n'est pas encore constaté. */
    public const RETRAIT_A_CONSTATER = 'retrait de la liste noire pas encore constaté : il faut deux contrôles complets « non listé » à une heure d’écart, sans échec entre les deux. Laisser passer envoi:listes-noires:controler, puis relancer.';

    public function __construct(
        private readonly DepotChauffe $chauffe,
        private readonly DepotBoites $boites,
        private readonly DepotSocle $socle,
        private readonly CausesDePause $causes,
        private readonly DepotControlesDb $controles,
    ) {}

    /**
     * Lève la pause du domaine et les pauses de liste noire (ce domaine, IP déclarées de l'espace) dont le retrait est constaté. Une pause de
     * liste noire pas encore levable ne retient pas celle du domaine : elle reste, et la commande le dit.
     *
     * @return ?list<string> null : aucune pause ; vide : levée ; sinon les causes du refus (rien n'est écrit)
     */
    public function domaine(string $ws, string $domaine, string $auteur, string $motif): ?array
    {
        [$auteur, $motif] = self::valider($auteur, $motif);

        return DB::transaction(function () use ($ws, $domaine, $auteur, $motif): ?array {
            $this->chauffe->verrouillerPauseDomaine($ws, $domaine);
            $ressources = [];
            foreach ($this->causes->ressources($ws, $domaine) as $r) { // verrous AVANT toute lecture des contrôles
                $ressources[$r] = new Ressource($ws, ...explode(':', $r, 2));
                $this->controles->verrouiller($ressources[$r]);
            }
            $enPause = $this->chauffe->domaineEnPause($ws, $domaine) !== null;
            $listages = $this->causes->pausesDeListage($ws, $domaine);
            if (! $enPause && $listages === []) {
                return null;
            }
            $causes = $this->causes->domaine($ws, $domaine);
            if ($causes !== []) {
                return $causes;
            }
            $levables = array_values(array_filter($listages, fn (string $r): bool => $this->causes->retraitConstate($ws, $r)));
            if (! $enPause && $levables === []) {
                return array_map(static fn (string $r): string => "{$r} : " . self::RETRAIT_A_CONSTATER, $listages);
            }
            if ($enPause) {
                $this->chauffe->leverPauseDomaine($ws, $domaine, $auteur, JourEnvoi::de(), $motif);
            }
            foreach ($levables as $r) {
                $this->socle->journaliser($ws, 'pause_liste_noire_levee', $auteur, ['ressource' => $r, 'motif' => $motif]);
                $this->controles->leverPause($ressources[$r]);
            }

            return [];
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
    public static function valider(string $auteur, string $motif): array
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
