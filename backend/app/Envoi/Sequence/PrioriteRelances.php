<?php

namespace App\Envoi\Sequence;

use App\Envoi\Campagnes\ChargePrevue;
use App\Envoi\Campagnes\EtalementEcheances;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\JourEnvoi;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Les relances passent avant les nouveaux, au moment du départ : un PREMIER message attend quand les relances encore dues aujourd'hui (toutes
 * séquences non en pause) remplissent ce qui reste du jour. La préparation garde déjà leur place ; ceci couvre les calendriers préparés
 * avant, les relances décalées et les limites que la préparation ne connaît pas (boîte, domaine par défaut, tous espaces).
 * LECTURE SEULE ; les plafonds restent tenus par la porte.
 */
final class PrioriteRelances
{
    public const MOTIF = 'place_aux_relances';

    /** Après la dernière relance due : le temps que son tour passe. */
    private const MARGE_MINUTES = 10;

    public function __construct(private readonly DepotSocle $socle) {}

    /**
     * L'instant où représenter ce premier message, ou null s'il peut partir. Plus tard le même jour s'il reste de la place : une relance qui
     * finit reportée (adresse à revérifier, par exemple) rend alors sa place, au lieu de repousser les nouveaux chaque jour.
     *
     * @param  ?string  $boite  boîte figée de l'inscription ; null : aucune limite de boîte ni de domaine à lire
     */
    public function attendre(string $ws, string $inscription, ?string $boite, string $expediteur, FenetreHoraire $fenetre, DateTimeImmutable $maintenant): ?DateTimeImmutable
    {
        $paris = $maintenant->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU));
        $lignes = DB::select(
            "SELECT i.boite_id, split_part(lower(b.adresse), '@', 2) AS domaine, count(*) AS n, max(i.prochaine_echeance) AS derniere
               FROM envoi_inscriptions i LEFT JOIN envoi_boites b ON b.workspace_id = i.workspace_id AND b.id = i.boite_id
              WHERE i.workspace_id = ? AND i.prochaine_echeance < ? AND " . ChargePrevue::RELANCE_VIVE_SQL . ' GROUP BY 1, 2',
            [$ws, $paris->setTime(0, 0)->modify('+1 day')->format('c')],
        );
        if ($lignes === []) {
            return null;
        }
        $places = $this->places($ws, $boite, $expediteur, $maintenant);
        $cede = false;
        foreach (['espace' => null, 'boite' => $boite, 'domaine' => Fournisseur::domaine($expediteur)] as $limite => $valeur) {
            if (! isset($places[$limite])) {
                continue;
            }
            // Relance sans boîte figée : elle peut prendre n'importe laquelle.
            $dues = array_sum(array_map(static fn (\stdClass $l): int => $limite === 'espace' || $l->boite_id === null
                || (string) ($limite === 'boite' ? $l->boite_id : $l->domaine) === $valeur ? (int) $l->n : 0, $lignes));
            $cede = $cede || ($dues > 0 && $dues >= $places[$limite]);
        }
        if (! $cede) {
            return null;
        }
        $derniere = max($maintenant, ...array_map(static fn (\stdClass $l): DateTimeImmutable => new DateTimeImmutable((string) $l->derniere), $lignes));
        $des = $derniere->modify('+' . self::MARGE_MINUTES . ' minutes')->getTimestamp();
        $reste = $paris->setTime($fenetre->fin, 0)->getTimestamp() - $des;
        if ($reste <= 0 || min($places) <= 0) {
            return $fenetre->echeance($maintenant, 1);
        }
        // Heure irrégulière et stable : ceux qui attendent ne repartent pas tous ensemble.
        $part = EtalementEcheances::ALEA_MAX * hexdec(substr(hash('sha256', $inscription), 0, 12)) / (16 ** 12);

        return $paris->setTimestamp($des + (int) floor($reste * $part));
    }

    /** @return array{espace: int, boite?: int, domaine?: int} places encore libres aujourd'hui, limite par limite : les mêmes nombres que la porte */
    private function places(string $ws, ?string $boite, string $expediteur, DateTimeImmutable $maintenant): array
    {
        $jour = JourEnvoi::de($maintenant);
        $espace = min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws)) - $this->socle->injectesLe($ws, $jour);
        $global = min((int) config('envoi.plafond_global_jour'), max(1, (int) config('envoi.plafond_global_borne'))) - $this->socle->injectesLeGlobal($jour);
        $places = ['espace' => min($espace, $global)];
        if ($boite !== null) {
            // Résolues ici seulement : l'essai à blanc n'a pas de boîte et ne doit jamais atteindre l'alerte réelle, dont la garde dépend.
            [$garde, $chauffe] = [app(GardeChauffe::class), app(DepotChauffe::class)];
            $freins = $garde->freinsDesLimites($ws, $maintenant);
            $limites = $garde->limites($ws, $boite, $expediteur, $jour, $freins['humain'], $freins['part']);
            $places['boite'] = $limites['boite'] - $chauffe->envoyesBoite($ws, $boite, $jour);
            $places['domaine'] = $limites['domaine'] - $chauffe->envoyesDomaine($ws, Fournisseur::domaine($expediteur), $jour);
        }

        return $places;
    }
}
