<?php

namespace App\Crm\FileContact;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\LectureTexte;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * V4-15 — rassemble les faits d'un espace et les soumet à {@see RegleContact}. LECTURE SEULE : aucun état changé,
 * aucune fonction d'appel, de SMS ou d'envoi. Aucun écran ne le consomme encore. Échec fermé : toute erreur ⇒ rien.
 *
 * LA PERSONNE, PAS LA FICHE : refus, tentatives et oppositions sont réunis sur toutes les fiches de même `person_key`
 * (corbeille comprise, comme `CanauxContact`), sur le même numéro et sur le même contact.
 *
 * LECTURE PAR LOTS : ce qui s'écarte sans calcul l'est en SQL, puis on lit jusqu'à remplir les places du jour. `ecartes`
 * ne cite donc que les affaires LUES puis refusées ; rien n'est lu quand la file est fermée ou qu'il n'y a plus de place.
 *
 * V4-25 ne garde que le compteur et la DERNIÈRE tentative d'une affaire : si celle-ci a moins de 30 jours, tout le
 * compteur est compté dans les 30 jours. On peut proposer trop peu, jamais trop.
 *
 * @phpstan-type Fiches array{ids: list<int>, tels: list<string>, emails: list<string>, efface: bool}
 * @phpstan-type Affaire array{n: int, jour: bool, refus: bool}
 * @phpstan-type Historique array{affaires: array<int, Affaire>, parCle: array<string, array<int, true>>, personnes_du_jour: int}
 *
 * @phpstan-import-type Candidat from RegleContact
 */
final class FileContact
{
    private const ETAPES = ['a_contacter', 'contacte'];

    private const LOT = 200;

    /**
     * Formes juridiques INSEE d'une personne morale. Tout le reste (« 1… » entreprise individuelle, « 2… » groupement de
     * personnes, vide, texte libre, code hors nomenclature) est traité comme une personne.
     */
    private const FORME_SOCIETE = '^(3[12]|41|5[1-8]|6[1-59]|7[1-4]|8[1-5]|9[1-3])[0-9]{2}$|^99[07]0$';

    /** @var array<string, bool> numéro => opposé, le temps d'une construction */
    private array $numeros = [];

    /** @return array{fermeture: ?string, proposables: list<int>, ecartes: array<int, list<string>>} */
    public function construire(string $workspaceId, ?CarbonImmutable $maintenant = null): array
    {
        $t = $maintenant ?? CarbonImmutable::now('UTC');
        $this->numeros = [];

        try {
            return WorkspaceContext::run($workspaceId, fn (): array => $this->remplir($workspaceId, $t));
        } catch (Throwable $e) {
            report($e);

            return ['fermeture' => 'illisible', 'proposables' => [], 'ecartes' => []];
        }
    }

    /** @return array{fermeture: ?string, proposables: list<int>, ecartes: array<int, list<string>>} */
    private function remplir(string $workspaceId, CarbonImmutable $t): array
    {
        $reglages = ReglagesFileContact::lire($workspaceId);
        $regle = new RegleContact;
        $fermeture = $regle->fermeture($reglages, $t);
        $proposables = $ecartes = $vues = [];
        if ($fermeture !== null) {
            return ['fermeture' => $fermeture, 'proposables' => [], 'ecartes' => []];
        }

        $historique = $this->historique($workspaceId, $t);
        $dernier = null;
        while ((int) $reglages['plafond_jour'] > $historique['personnes_du_jour'] + count($proposables)) {
            $lignes = $this->lot($workspaceId, $t, $dernier);
            if ($lignes === []) {
                break;
            }
            $dernier = $lignes[count($lignes) - 1];
            $candidats = $this->candidats($workspaceId, $lignes, $historique);
            $r = $regle->evaluer($reglages, $t, $candidats, $historique['personnes_du_jour'] + count($proposables), $vues);
            $cles = array_column($candidats, 'cles', 'id');
            foreach ($r['proposables'] as $id) {
                $proposables[] = $id;
                $vues += array_fill_keys($cles[$id], true);
            }
            $ecartes += $r['ecartes'];
        }

        return ['fermeture' => null, 'proposables' => $proposables, 'ecartes' => $ecartes];
    }

    /**
     * Tentatives et refus de TOUTES les affaires de l'espace (ouvertes ou non), rangés par clé de personne.
     *
     * @return Historique
     */
    private function historique(string $workspaceId, CarbonImmutable $t): array
    {
        $affaires = $parCle = $vuesDuJour = [];
        $duJour = 0;
        $depuis = $t->subDays(30);
        $minuit = self::minuit($t);
        $lignes = array_values(DB::table('deals as d')
            ->leftJoin('contacts as c', static fn ($j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
            ->where('d.workspace_id', $workspaceId)
            ->where(static fn ($q) => $q->whereNotNull('d.derniere_tentative_le')->orWhereNotNull('d.derniere_tentative_resultat'))
            ->orderBy('d.id')
            ->get(['d.id', 'd.primary_contact_id', 'c.phone', 'c.person_key', 'd.nb_tentatives_contact', 'd.derniere_tentative_le', 'd.derniere_tentative_resultat'])->all());
        $fiches = $this->fiches($workspaceId, $lignes);

        foreach ($lignes as $l) {
            $id = (int) $l->id;
            $le = $l->derniere_tentative_le === null ? null : CarbonImmutable::parse((string) $l->derniere_tentative_le);
            $affaires[$id] = [
                'n' => $le !== null && $le->greaterThanOrEqualTo($depuis) ? max(1, (int) $l->nb_tentatives_contact) : 0,
                'jour' => $le !== null && $le->greaterThanOrEqualTo($minuit),
                'refus' => $l->derniere_tentative_resultat === 'refus', // quel que soit son âge
            ];
            $cles = $this->cles($l, $fiches);
            foreach ($cles as $cle) {
                $parCle[$cle][$id] = true;
            }
            if ($affaires[$id]['jour']) {
                $duJour += array_intersect_key($vuesDuJour, array_flip($cles)) === [] ? 1 : 0;
                $vuesDuJour += array_fill_keys($cles, true);
            }
        }

        return ['affaires' => $affaires, 'parCle' => $parCle, 'personnes_du_jour' => $duJour];
    }

    /**
     * Un lot d'affaires ouvertes, les jamais tentées d'abord, après `$dernier`. Écarté ici : tout ce qu'une condition SQL suffit à refuser.
     *
     * @return list<stdClass>
     */
    private function lot(string $workspaceId, CarbonImmutable $t, ?stdClass $dernier): array
    {
        $requete = DB::table('deals as d')
            ->join('companies as s', static fn ($j) => $j->on('s.id', '=', 'd.company_id')->on('s.workspace_id', '=', 'd.workspace_id'))
            ->join('contacts as c', static fn ($j) => $j->on('c.id', '=', 'd.primary_contact_id')->on('c.workspace_id', '=', 'd.workspace_id'))
            ->where('d.workspace_id', $workspaceId)->where('d.status', 'open')->whereIn('d.etape', self::ETAPES)
            ->whereNull('c.deleted_at')->whereNull('s.deleted_at')->whereNull('s.insee_non_diffusible_le')->whereNull('s.insee_ferme_le')
            ->whereRaw("btrim(COALESCE(c.phone, '')) <> ''")
            ->whereIn('c.legal_basis', RegleContact::BASES_TELEPHONE)
            ->where(static fn ($q) => $q->whereIn('c.legal_basis', RegleContact::BASES_CONSOMMATEUR)->orWhereRaw('s.legal_form ~ ?', [self::FORME_SOCIETE]))
            ->whereRaw("COALESCE(d.derniere_tentative_resultat, '') NOT IN ('refus', 'coordonnee_invalide')")
            ->where(static fn ($q) => $q->whereNull('d.derniere_tentative_le')->orWhere('d.derniere_tentative_le', '<', self::minuit($t)->format('Y-m-d H:i:sP')))
            ->where(static fn ($q) => $q->whereNull('d.prochaine_relance_le')->orWhere('d.prochaine_relance_le', '<=', $t->format('Y-m-d H:i:sP')));
        if ($dernier !== null && $dernier->derniere_tentative_le === null) {
            $requete->where(static fn ($q) => $q->where('d.id', '>', $dernier->id)->orWhereNotNull('d.derniere_tentative_le'));
        } elseif ($dernier !== null) {
            $requete->whereRaw('(d.derniere_tentative_le, d.id) > (?::timestamptz, ?::bigint)', [$dernier->derniere_tentative_le, $dernier->id]);
        }

        return array_values($requete->orderByRaw('d.derniere_tentative_le ASC NULLS FIRST')->orderBy('d.id')->limit(self::LOT)->get([
            'd.id', 'd.primary_contact_id', 'd.derniere_tentative_le', 'd.derniere_tentative_resultat', 'd.prochaine_relance_le',
            'c.phone', 'c.email', 'c.legal_basis', 'c.person_key', 's.siren', 's.legal_form',
        ])->all());
    }

    /**
     * @param  list<stdClass>  $lignes
     * @param  Historique  $historique
     * @return list<Candidat>
     */
    private function candidats(string $workspaceId, array $lignes, array $historique): array
    {
        $fiches = $this->fiches($workspaceId, $lignes);
        $opposees = $this->opposees($workspaceId, $lignes, $fiches);
        $exclus = NePasDemarcher::exclues($workspaceId, array_map(static fn (stdClass $l): string => trim((string) $l->siren), $lignes));
        $candidats = [];
        foreach ($lignes as $l) {
            $cles = $this->cles($l, $fiches);
            $ids = [];
            foreach ($cles as $cle) {
                $ids += $historique['parCle'][$cle] ?? [];
            }
            $passe = array_intersect_key($historique['affaires'], $ids);
            $candidats[] = [
                'id' => (int) $l->id,
                'cles' => $cles,
                'telephone' => (string) $l->phone,
                'base_legale' => $l->legal_basis,
                'comme_personne' => preg_match('/' . self::FORME_SOCIETE . '/D', (string) $l->legal_form) !== 1,
                'opposee' => isset($opposees[(int) $l->id]),
                'exclusions' => isset($exclus[trim((string) $l->siren)]) ? ['ne_pas_demarcher'] : [],
                'tentatives_30j' => array_sum(array_column($passe, 'n')),
                'tentee_aujourdhui' => in_array(true, array_column($passe, 'jour'), true),
                'dernier_resultat' => in_array(true, array_column($passe, 'refus'), true) ? 'refus' : $l->derniere_tentative_resultat,
                'relance_le' => $l->prochaine_relance_le === null ? null : CarbonImmutable::parse((string) $l->prochaine_relance_le),
            ];
        }

        return $candidats;
    }

    /**
     * Les affaires dont la PERSONNE est opposée : une adresse ou un numéro de l'une de ses fiches, une demande d'effacement, une mise à l'écart.
     *
     * @param  list<stdClass>  $lignes
     * @param  array<string, Fiches>  $fiches
     * @return array<int, true>
     */
    private function opposees(string $workspaceId, array $lignes, array $fiches): array
    {
        $opposees = $sujets = [];
        $misesALEcart = $fiches === [] ? [] : array_flip(DB::table('personnes')->where('workspace_id', $workspaceId)
            ->whereIn('person_key', array_map('strval', array_keys($fiches)))->whereNotNull('opposition_at')->pluck('person_key')->all());
        foreach ($lignes as $l) {
            $id = (int) $l->id;
            $personne = self::personne($l);
            $siennes = $fiches[$personne] ?? null;
            $sujets["{$id}|siren"] = ['email' => null, 'siren' => $l->siren];
            foreach (array_unique([(string) $l->email, ...($siennes['emails'] ?? [])]) as $i => $email) {
                $sujets["{$id}|{$i}"] = ['email' => $email, 'siren' => null];
            }
            if (($siennes['efface'] ?? false) || isset($misesALEcart[$personne])) {
                $opposees[$id] = true;
            }
            foreach (array_unique([(string) $l->phone, ...($siennes['tels'] ?? [])]) as $numero) {
                $this->numeros[$numero] ??= in_array('appel', (new OppositionParCanal)->canauxOpposes($workspaceId, null, $numero), true);
                if ($this->numeros[$numero]) {
                    $opposees[$id] = true;
                }
            }
        }
        foreach ((new StatutOpposition)->pourLignes($workspaceId, $sujets) as $cle => $statut) {
            if ($statut['opposee']) {
                $opposees[(int) explode('|', (string) $cle)[0]] = true;
            }
        }

        return $opposees;
    }

    /**
     * Toutes les fiches (corbeille comprise) des personnes citées, par `person_key`.
     *
     * @param  list<stdClass>  $lignes
     * @return array<string, Fiches>
     */
    private function fiches(string $workspaceId, array $lignes): array
    {
        $fiches = [];
        $personnes = array_values(array_unique(array_filter(array_map(self::personne(...), $lignes), static fn (string $p): bool => $p !== '')));
        foreach (array_chunk($personnes, 1000) as $lot) {
            $contacts = DB::table('contacts')->where('workspace_id', $workspaceId)->whereIn('person_key', $lot)->orderBy('id')
                ->get(['id', 'person_key', 'phone', 'email', DB::raw("metadata ->> 'motif' AS motif")]);
            foreach ($contacts as $c) {
                $f = $fiches[$c->person_key] ?? ['ids' => [], 'tels' => [], 'emails' => [], 'efface' => false];
                $f['ids'][] = (int) $c->id;
                if (trim((string) $c->phone) !== '') {
                    $f['tels'][] = (string) $c->phone;
                }
                if (trim((string) $c->email) !== '') {
                    $f['emails'][] = (string) $c->email;
                }
                $f['efface'] = $f['efface'] || $c->motif === LectureTexte::MOTIF_EFFACEMENT;
                $fiches[$c->person_key] = $f;
            }
        }

        return $fiches;
    }

    /**
     * Les clés de la personne : sa clé de rapprochement, ses numéros et ses contacts, toutes fiches réunies ; à défaut, l'affaire seule.
     *
     * @param  array<string, Fiches>  $fiches
     * @return non-empty-list<string>
     */
    private function cles(stdClass $l, array $fiches): array
    {
        $personne = self::personne($l);
        $siennes = $fiches[$personne] ?? ['ids' => [], 'tels' => []];
        $cles = $personne === '' ? [] : ["p:{$personne}"];
        foreach ([(string) $l->phone, ...$siennes['tels']] as $numero) {
            $e164 = NormaliseurTelephone::internationale($numero);
            if ($e164 !== null) {
                $cles[] = "t:{$e164}";
            }
        }
        foreach ([$l->primary_contact_id, ...$siennes['ids']] as $contact) {
            if ($contact !== null) {
                $cles[] = "c:{$contact}";
            }
        }

        return $cles === [] ? ["a:{$l->id}"] : array_values(array_unique($cles));
    }

    private static function personne(stdClass $l): string
    {
        return trim((string) $l->person_key) === '' ? '' : (string) $l->person_key;
    }

    /** Le début du jour civil de Paris. */
    private static function minuit(CarbonImmutable $t): CarbonImmutable
    {
        return $t->setTimezone(ReglagesFileContact::FUSEAU)->startOfDay();
    }
}
