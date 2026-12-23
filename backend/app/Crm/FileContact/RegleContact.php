<?php

namespace App\Crm\FileContact;

use Carbon\CarbonImmutable;

/**
 * V4-15 — règle PURE : qui serait proposable à cet instant, et pourquoi non. Ni base, ni réseau, aucun appel ni envoi.
 *
 * @phpstan-type Candidat array{id: int, personne: string, telephone: ?string, base_legale: ?string,
 *     entreprise_individuelle: bool, opposee: bool, exclusions: list<string>, tentatives_30j: int,
 *     tentee_aujourdhui: bool, dernier_resultat: ?string, relance_le: ?CarbonImmutable}
 */
final class RegleContact
{
    /** Bases qui permettent d'appeler un professionnel. `consent` = lettre ou vivier : pas un accord pour le téléphone. */
    private const BASES_TELEPHONE = ['legitimate_interest_b2b', 'precontractual', 'contract'];

    /** Entreprise individuelle = traitée comme un consommateur : il faut une demande de rappel ou un contrat en cours. */
    private const BASES_CONSOMMATEUR = ['precontractual', 'contract'];

    /**
     * @param  array<string, mixed>  $reglages  cf. {@see ReglagesFileContact}
     * @param  list<Candidat>  $candidats  dans l'ordre de priorité
     * @return array{fermeture: ?string, proposables: list<int>, ecartes: array<int, list<string>>}
     */
    public function evaluer(array $reglages, CarbonImmutable $maintenant, array $candidats, int $personnesTenteesAujourdhui): array
    {
        $fermeture = $this->fermeture($reglages, $maintenant);
        $places = max(0, (int) $reglages['plafond_jour'] - $personnesTenteesAujourdhui);
        $proposables = $ecartes = $vues = [];

        foreach ($candidats as $c) {
            $motifs = $fermeture !== null ? [$fermeture] : $this->motifs($reglages, $maintenant, $c);
            if ($motifs === [] && isset($vues[$c['personne']])) {
                $motifs = ['doublon_personne'];
            } elseif ($motifs === [] && count($proposables) >= $places) {
                $motifs = ['plafond_jour'];
            }
            if ($motifs === []) {
                $proposables[] = $c['id'];
                $vues[$c['personne']] = true;
            } else {
                $ecartes[$c['id']] = $motifs;
            }
        }

        return ['fermeture' => $fermeture, 'proposables' => $proposables, 'ecartes' => $ecartes];
    }

    /** @param  array<string, mixed>  $reglages */
    public function fermeture(array $reglages, CarbonImmutable $maintenant): ?string
    {
        if ($reglages['actif'] !== true) {
            return 'interrupteur_eteint';
        }
        $paris = $maintenant->setTimezone(ReglagesFileContact::FUSEAU);
        if (self::estFerie($paris, $reglages['feries_supplementaires'])) {
            return 'jour_ferie';
        }
        if (! in_array($paris->dayOfWeekIso, $reglages['jours'], true)) {
            return 'jour_non_permis';
        }
        $heure = $paris->format('H:i');
        foreach ($reglages['plages'] as $p) {
            if ($heure >= $p['debut'] && $heure < $p['fin']) {
                return null;
            }
        }

        return 'hors_horaire';
    }

    /** @param  list<string>  $supplementaires  dates AAAA-MM-JJ ajoutées par l'espace */
    public static function estFerie(CarbonImmutable $instant, array $supplementaires = []): bool
    {
        $paris = $instant->setTimezone(ReglagesFileContact::FUSEAU);
        if (in_array($paris->format('m-d'), ['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25'], true)
            || in_array($paris->toDateString(), $supplementaires, true)) {
            return true;
        }
        // Pâques (calendrier grégorien) : lundi de Pâques, Ascension, lundi de Pentecôte.
        $paques = CarbonImmutable::parse($paris->year . '-03-21', ReglagesFileContact::FUSEAU)
            ->addDays(easter_days($paris->year));

        return in_array($paris->toDateString(), array_map(
            static fn (int $jours): string => $paques->addDays($jours)->toDateString(),
            [1, 39, 50],
        ), true);
    }

    /**
     * @param  array<string, mixed>  $reglages
     * @param  Candidat  $c
     * @return list<string>
     */
    private function motifs(array $reglages, CarbonImmutable $maintenant, array $c): array
    {
        $m = $c['exclusions'];
        if ($c['opposee']) {
            $m[] = 'opposition';
        }
        if ($c['telephone'] === null) {
            $m[] = 'sans_telephone';
        }
        if ($c['base_legale'] === null || $c['base_legale'] === '') {
            $m[] = 'base_legale_absente';
        } elseif (! in_array($c['base_legale'], self::BASES_TELEPHONE, true)) {
            $m[] = 'base_legale_non_telephone';
        } elseif ($c['entreprise_individuelle'] && ! in_array($c['base_legale'], self::BASES_CONSOMMATEUR, true)) {
            $m[] = 'consentement_requis_absent';
        }
        if ($c['dernier_resultat'] === 'refus' || $c['dernier_resultat'] === 'coordonnee_invalide') {
            $m[] = $c['dernier_resultat'];
        }
        if ($c['tentatives_30j'] >= (int) $reglages['plafond_personne_30j']) {
            $m[] = 'plafond_personne';
        }
        if ($c['tentee_aujourdhui']) {
            $m[] = 'deja_tentee_aujourdhui';
        }
        if ($c['relance_le'] !== null && $c['relance_le']->greaterThan($maintenant)) {
            $m[] = 'relance_non_echue';
        }

        return $m;
    }
}
