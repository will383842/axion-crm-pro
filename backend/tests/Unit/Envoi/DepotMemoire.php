<?php

namespace Tests\Unit\Envoi;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Exceptions\TemoinRefuse;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

final class DepotMemoire implements DepotSocle
{
    public bool $arret = false;

    /**
     * @param  string|null  $temoinInitial  adresse d'un témoin déjà présent (comme un dépôt réel déjà garni) ;
     *                                      null = valeur historique du double.
     * @param  string  $fournisseurInitial  fournisseur du témoin initial
     */
    public function __construct(?string $temoinInitial = null, string $fournisseurInitial = 'gmail')
    {
        if ($temoinInitial !== null) {
            $this->temoins = [];
            $this->ajouterTemoin('00000000-0000-0000-0000-000000000000', $temoinInitial, $fournisseurInitial, 'Témoin initial', 'initialisation');
            $this->journal = [];
            $this->detailsJournal = [];
        }
    }

    public bool $temoinsAllumes = true;

    /** @var list<string> */
    public array $temoins = ['temoin@example.test'];

    /** @var list<array{empreinte: string, libelle: string, fournisseur: ?string, cree_le: string}> */
    public array $detailsTemoins = [];

    /** @var array<string, int> */
    public array $compteurs = [];

    /** @var list<array{string, string}> */
    public array $journal = [];

    /** @var list<array<string, mixed>> */
    public array $detailsJournal = [];

    public function toutArreter(string $workspaceId): bool
    {
        return $this->arret;
    }

    public function modeTemoins(string $workspaceId): bool
    {
        return $this->temoinsAllumes;
    }

    public function estTemoin(string $workspaceId, string $adresse): bool
    {
        return in_array(EmpreinteTemoin::normaliser($adresse), $this->temoins, true);
    }

    public function injectesLe(string $workspaceId, DateTimeImmutable $jour): int
    {
        return $this->compteurs[$jour->format('Y-m-d')] ?? 0;
    }

    public function essaisTemoinsLe(string $workspaceId, DateTimeImmutable $jour): int
    {
        return count(array_filter($this->ressourcesReservees, fn (array $r, string $cle): bool => ($r['essai'] ?? null) === 'temoin' && $this->statuts[$cle] !== 'liberee', ARRAY_FILTER_USE_BOTH));
    }

    /** @var list<string> */
    public array $cles = [];

    public int $verrous = 0;

    public function injectesLeGlobal(DateTimeImmutable $jour): int
    {
        return $this->compteurs[$jour->format('Y-m-d')] ?? 0;
    }

    /** @var array<string, int> clé => tentatives libérées (comme les clés `<clé>~n` du vrai dépôt) */
    public array $liberees = [];

    /** Clé de journal de la tentative EN COURS : `<clé>`, puis `<clé>~2`, `<clé>~3`… après chaque libération. */
    private function cleJournal(string $cle): string
    {
        $n = $this->liberees[$cle] ?? 0;

        return $n === 0 ? $cle : $cle . '~' . ($n + 1);
    }

    public function dejaInjecte(string $workspaceId, string $cleIdempotence): bool
    {
        return in_array($this->cleJournal($cleIdempotence), $this->cles, true);
    }

    /** @var array<string, string> clé de journal => statut effectif (clés comptées seulement) */
    public array $statuts = [];

    public function etatInjection(string $workspaceId, string $cleIdempotence): ?string
    {
        if (! $this->dejaInjecte($workspaceId, $cleIdempotence)) {
            return null;
        }

        return $this->statuts[$this->cleJournal($cleIdempotence)] ?? 'acceptee';
    }

    /** @var list<string> adresses opposées (stop) pour les tests */
    public array $adressesOpposees = [];

    public function adresseOpposee(string $workspaceId, string $adresse): bool
    {
        return in_array(mb_strtolower(trim($adresse)), $this->adressesOpposees, true);
    }

    /** @var array<string, int> places d'espace prises par jour (butée D7) */
    public array $placesEspace = [];

    public int $plafondEspace = 300;

    public int $plafondDur = 300;

    public function plafondDur(string $workspaceId): int
    {
        return $this->plafondDur;
    }

    public function plafondEspace(string $workspaceId): int
    {
        return $this->plafondEspace;
    }

    public function reserverPlaceEspace(string $workspaceId, DateTimeImmutable $jour, int $plafond): bool
    {
        $j = $jour->format('Y-m-d');
        $m = min($plafond, $this->plafondDur);
        if ($m < 1 || ($this->placesEspace[$j] ?? 0) >= $m) {
            return false;
        }
        $this->placesEspace[$j] = ($this->placesEspace[$j] ?? 0) + 1;

        return true;
    }

    public function reserverInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence, DateTimeImmutable $instant, array $ressources = []): bool
    {
        if ($this->dejaInjecte($workspaceId, $cleIdempotence)) {
            return false;
        }
        $cle = $this->cleJournal($cleIdempotence);
        $this->cles[] = $cle;
        $this->statuts[$cle] = 'reservee';
        $this->ressourcesReservees[$cle] = $ressources;
        $this->compteurs[$jour->format('Y-m-d')] = $this->injectesLe($workspaceId, $jour) + 1;

        return true;
    }

    /** @var array<string, array<string, ?string>> */
    public array $ressourcesReservees = [];

    /** @var array<string, string> */
    public array $ids = [];

    public function reservationsEnCours(string $workspaceId, DateTimeImmutable $jour, ?string $boite, ?string $domaine, ?string $ip = null): array
    {
        $n = ['boite' => 0, 'domaine' => 0, 'ip' => 0];
        foreach ($this->statuts as $cle => $statut) {
            if ($statut === 'reservee' || $statut === 'a_verifier') {
                $r = $this->ressourcesReservees[$cle] ?? [];
                $n['boite'] += $boite !== null && ($r['boite'] ?? null) === $boite ? 1 : 0;
                $n['domaine'] += $domaine !== null && ($r['domaine'] ?? null) === $domaine ? 1 : 0;
                $n['ip'] += $ip !== null && ($r['ip'] ?? null) === $ip ? 1 : 0;
            }
        }

        return $n;
    }

    public function idInjection(string $workspaceId, string $cleIdempotence): ?string
    {
        return $this->ids[$this->cleJournal($cleIdempotence)] ?? null;
    }

    public function concluireInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence, string $statut, ?string $idInjection = null, ?string $reservation = null): bool
    {
        $cle = $reservation ?? $this->cleJournal($cleIdempotence);
        if ($idInjection !== null && $statut === 'acceptee') {
            $this->ids[$cle] = $idInjection;
        }
        if (($this->statuts[$cle] ?? null) === 'a_verifier' && $statut === 'acceptee') {
            $this->statuts[$cle] = 'acceptee'; // renvoi confirmé : une seule fois (le statut n'est plus a_verifier ensuite)

            return true;
        }
        if (($this->statuts[$cle] ?? null) !== 'reservee') {
            return false;
        }
        if ($statut === 'liberee') {
            $this->cles = array_values(array_diff($this->cles, [$cle]));
            unset($this->statuts[$cle]);
            $this->liberees[$cleIdempotence] = ($this->liberees[$cleIdempotence] ?? 0) + 1;
            $jj = $jour->format('Y-m-d');
            $this->placesEspace[$jj] = max(0, ($this->placesEspace[$jj] ?? 0) - 1); // la place d'espace est rendue (jamais sous 0)
            $n = $this->injectesLe($workspaceId, $jour) - 1;
            $n > 0 ? $this->compteurs[$jour->format('Y-m-d')] = $n : $this->compteurs = array_diff_key($this->compteurs, [$jour->format('Y-m-d') => 1]);

            return true;
        }
        $this->statuts[$cle] = $statut;

        return true;
    }

    public function perimerToutesLesReservations(DateTimeImmutable $avant): array
    {
        return array_map(fn (string $cle): array => ['', $cle], $this->perimerReservations('', $avant));
    }

    /** @var list<string> clés à faire passer en `a_verifier` au prochain balayage (simule l'âge d'une réservation) */
    public array $perimees = [];

    /** La version courte (jour, clé en cours) est prouvée sur la base réelle : ce double n'a pas d'âge de réservation. */
    public function perimerReservations(string $workspaceId, DateTimeImmutable $avant, ?DateTimeImmutable $depuisJour = null, ?string $reservationEnCours = null): array
    {
        $faites = [];
        foreach ($this->perimees as $cle) {
            if ($this->concluireInjection($workspaceId, $avant, $cle, 'a_verifier')) {
                $faites[] = $cle;
            }
        }
        $this->perimees = [];

        return $faites;
    }

    public function sousVerrouInjection(DateTimeImmutable $jour, Closure $f): mixed
    {
        $this->verrous++;

        return $f();
    }

    public function noterInjection(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence): void
    {
        if ($this->dejaInjecte($workspaceId, $cleIdempotence)) {
            return;
        }
        $this->cles[] = $this->cleJournal($cleIdempotence);
        $this->compteurs[$jour->format('Y-m-d')] = $this->injectesLe($workspaceId, $jour) + 1;
    }

    public function ajouterTemoin(string $workspaceId, string $adresse, string $fournisseur, string $libelle, string $auteur): bool
    {
        $empreinte = EmpreinteTemoin::pourDecision($adresse);
        if ($empreinte === null || ! in_array($fournisseur, DepotSocleDb::FOURNISSEURS_TEMOINS, true)) {
            throw new InvalidArgumentException('Témoin refusé : adresse non ASCII ou fournisseur inconnu.');
        }
        $nouveau = ! $this->estTemoin($workspaceId, $adresse);
        if ($nouveau) {
            if (count($this->detailsTemoins) >= TemoinRefuse::PLAFOND) {
                throw TemoinRefuse::plafondAtteint();
            }
            foreach ($this->detailsTemoins as $t) {
                if ($t['fournisseur'] === $fournisseur) {
                    throw TemoinRefuse::fournisseurDejaCouvert($fournisseur);
                }
            }
            $this->temoins[] = EmpreinteTemoin::normaliser($adresse);
            $this->detailsTemoins[] = ['empreinte' => $empreinte, 'libelle' => $libelle, 'fournisseur' => $fournisseur, 'cree_le' => '2026-01-01 00:00:00'];
        }
        // Comme la base : trace courte (préfixe d'empreinte), jamais l'adresse.
        $this->journaliser($workspaceId, 'temoin_ajoute', $auteur, ['empreinte' => substr($empreinte, 0, 12), 'fournisseur' => $fournisseur, 'nouveau' => $nouveau]);

        return $nouveau;
    }

    public function listerTemoins(string $workspaceId): array
    {
        return array_values($this->detailsTemoins);
    }

    public function armerToutArreter(string $workspaceId, string $auteur): void
    {
        $this->arret = true;
        $this->journaliser($workspaceId, 'tout_arreter', $auteur);
    }

    public function leverToutArreter(string $workspaceId, string $auteur): bool
    {
        if (! $this->arret) {
            return false;
        }
        $this->arret = false;
        $this->journaliser($workspaceId, 'reprise', $auteur);

        return true;
    }

    public function eteindreTemoins(string $workspaceId, string $auteur, ?int $decision = null): void
    {
        $this->temoinsAllumes = false;
        $this->journaliser($workspaceId, 'temoins_off', $auteur);
    }

    public function rallumerTemoins(string $workspaceId, string $auteur, string $motif, ?int $decision): bool
    {
        $deja = $this->temoinsAllumes;
        $this->temoinsAllumes = true;
        $this->journaliser($workspaceId, 'temoins_on', $auteur);

        return $deja;
    }

    /** @var array<string, true> réservations dont l'appel au serveur a commencé */
    public array $appels = [];

    public function cleReservation(string $workspaceId, string $cleIdempotence): string
    {
        return $this->cleJournal($cleIdempotence);
    }

    public function debuterAppel(string $workspaceId, string $reservation): bool
    {
        if (! isset($this->statuts[$reservation])) {
            return false;
        }

        return $this->appels[$reservation] = true;
    }

    public function libererSansAppel(string $workspaceId, string $reservation): bool
    {
        return ! isset($this->appels[$reservation]) && ($this->ressourcesReservees[$reservation][DepotSocleDb::REPERE_APPEL] ?? null) === '1'
            && $this->concluireInjection($workspaceId, new DateTimeImmutable, explode('~', $reservation)[0], 'liberee');
    }

    public function debuterRejeu(string $workspaceId, DateTimeImmutable $jour, string $cleIdempotence): string
    {
        return $cleIdempotence;
    }

    public function finirRejeu(string $workspaceId, DateTimeImmutable $jour, string $jeton): void {}

    public function injectionsSansIssue(string $workspaceId): int
    {
        return 0;
    }

    public function journaliser(string $workspaceId, string $commande, string $auteur, array $details = [], ?DateTimeImmutable $jour = null): void
    {
        $this->journal[] = [$commande, $auteur];
        $this->detailsJournal[] = $details;
    }
}
