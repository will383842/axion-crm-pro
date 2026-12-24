<?php

/**
 * Un standard refusé par une personne reste fermé sur toute fiche qu'une fusion a reliée à elle par un homonyme, quoi qu'on annule ensuite.
 *
 * EXHAUSTIF : A dans D, D dans B, B dans E. Toutes les suites possibles de ces trois fusions et de leurs annulations (chacune après sa fusion),
 * le refus arrivant à n'importe quel moment, homonyme présent ou non sur D, B et E, numéros recopiés ou non. Parcours en arbre, un point de
 * sauvegarde par pas : les débuts communs ne sont joués qu'une fois. Données FICTIVES.
 *
 * Une fiche compte comme reliée par ses PROPRES contacts. Une personne qu'une fusion y a seulement amenée (la fiche n'avait pas d'homonyme) et qu'une
 * annulation a rendue à sa fiche d'origine ne la ferme plus : son numéro repart avec elle.
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Propositions\ValeurOpposee;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\CasNombreux;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const RHF_P = '0400000010';
const RHF_FUSIONS = [1 => ['A', 'D'], 2 => ['D', 'B'], 3 => ['B', 'E']];

final class RhfEtat
{
    /** @var array<int, int> fusion → identifiant, en cours */
    public array $enCours = [];

    /** @var list<int> fusions déjà faites */
    public array $faites = [];

    /** @var array<int, list<int>> contact → son groupe d'homonymes, lui compris */
    public array $groupes = [];

    /** @var array<string, list<int>> fiche → ses contacts reconnus homonymes, ou non rendus */
    public array $memoire = ['A' => [], 'D' => [], 'B' => [], 'E' => [], 'Z' => []];

    /** @var array<int, ?int> fusion → contact déplacé par elle */
    public array $deplaces = [];

    public bool $refus = false;

    public string $chemin = '';
}

final class RhfArbre
{
    public int $pas = 0;

    public int $fermees = 0;

    /** Numéros écrits par les fusions. */
    public int $ecrits = 0;

    /** @var array<string, string> premier chemin fautif par nature */
    public array $fautes = [];

    /**
     * @param  array<string, int>  $fiches
     * @param  array<string, int>  $contacts
     */
    public function __construct(public string $ws, public array $fiches, public array $contacts, public bool $recopie, public ?string $quiRefuse) {}

    public function parcourir(RhfEtat $e): void
    {
        $this->controler($e);
        $suites = [];
        $prochaine = count($e->faites) + 1;
        if ($prochaine <= 3) {
            $suites[] = fn (RhfEtat $s) => $this->fusionner($s, $prochaine);
        }
        foreach (array_keys($e->enCours) as $n) {
            $suites[] = fn (RhfEtat $s) => $this->annuler($s, $n);
        }
        if ($this->quiRefuse !== null && ! $e->refus) {
            $suites[] = function (RhfEtat $s): void {
                DB::update("UPDATE contacts SET metadata = metadata || '{\"telephone_ecarte_le\": \"2026-12-01\"}' WHERE id = ?", [$this->contacts[$this->quiRefuse]]);
                $s->refus = true;
                $s->chemin .= ' refus';
            };
        }
        foreach ($suites as $suite) {
            $s = clone $e;
            DB::beginTransaction();
            $suite($s);
            $this->parcourir($s);
            DB::rollBack();
        }
    }

    private function fusionner(RhfEtat $s, int $n): void
    {
        [$absorbee, $garde] = RHF_FUSIONS[$n];
        [$x, $y] = [$this->zed($absorbee), $this->zed($garde)];
        if ($x !== null && $y !== null) {
            $groupe = array_values(array_unique([...$s->groupes[$x] ?? [$x], ...$s->groupes[$y] ?? [$y]]));
            foreach ($groupe as $membre) {
                $s->groupes[$membre] = $groupe;
            }
            $s->memoire[$absorbee][] = $x; // chaque fiche retient le SIEN ; le groupe relie les deux
            $s->memoire[$garde][] = $y;
        }
        $s->deplaces[$n] = $y === null ? $x : null;
        $avant = $this->telephones();
        $s->enCours[$n] = app(FusionFiches::class)->fusionner($this->ws, $this->fiches[$garde], $this->fiches[$absorbee], Rapprochement::NOM_CP_SITE, FusionFiches::MODE_MANUEL);
        $s->faites[] = $n;
        $s->chemin .= " {$absorbee}>{$garde}";
        $this->controlerEcrits($s, $garde, $avant, $avant['companies'][$this->fiches[$absorbee]] ?? null);
        if (! $this->recopie) {
            DB::table('contacts')->where('workspace_id', $this->ws)->where('id', '<>', $this->contacts['A'])->update(['phone' => null]);
        }
    }

    /** @return array<string, array<int, ?string>> table → identifiant → numéro */
    private function telephones(): array
    {
        return array_map(fn (string $t): array => DB::table($t)->where('workspace_id', $this->ws)->pluck('phone', 'id')->all(), ['companies' => 'companies', 'contacts' => 'contacts']);
    }

    /**
     * Ce que la fusion vient d'ÉCRIRE : jamais un numéro fermé pour la fiche gardée ; un numéro permis, lui, est bien recopié.
     *
     * @param  array<string, array<int, ?string>>  $avant
     */
    private function controlerEcrits(RhfEtat $s, string $garde, array $avant, ?string $aRecopier): void
    {
        $apres = $this->telephones();
        $fermee = $this->attendu($s, $garde, $this->contacts());
        $ecrits = array_merge(...array_map(static fn (string $t): array => array_filter(array_diff_assoc($apres[$t], $avant[$t])), array_keys($apres)));
        $this->ecrits += count($ecrits);
        if ($fermee && $ecrits !== []) {
            $this->fautes['numéro refusé ÉCRIT sur ' . $garde] ??= $s->chemin;
        }
        if (! $fermee && $aRecopier !== null && $avant['companies'][$this->fiches[$garde]] === null && $aRecopier !== $apres['companies'][$this->fiches[$garde]]) {
            $this->fautes['numéro permis NON recopié sur ' . $garde] ??= $s->chemin;
        }
    }

    private function annuler(RhfEtat $s, int $n): void
    {
        app(FusionFiches::class)->annuler($this->ws, $s->enCours[$n]);
        unset($s->enCours[$n]);
        // Reparti plus haut, donc pas rendu : il compte toujours sur la fiche qu'il a quittée.
        $absorbee = RHF_FUSIONS[$n][0];
        if ($s->deplaces[$n] !== null && $this->zed($absorbee) !== $s->deplaces[$n]) {
            $s->memoire[$absorbee][] = $s->deplaces[$n];
        } elseif ($s->deplaces[$n] !== null) {
            // Rendu : la fiche qu'il n'a fait que traverser n'avait pas d'homonyme à elle, elle redevient sans lien avec lui.
            $garde = RHF_FUSIONS[$n][1];
            $s->memoire[$garde] = array_values(array_diff($s->memoire[$garde], [$s->deplaces[$n]]));
        }
        $s->chemin .= ' annule ' . implode('>', RHF_FUSIONS[$n]);
    }

    private function zed(string $fiche): ?int
    {
        $id = DB::table('contacts')->where('company_id', $this->fiches[$fiche])->where('last_name', 'ZZJUMEAU')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function controler(RhfEtat $e): void
    {
        $this->pas++;
        $ici = $this->contacts();
        foreach ($ici as $c) {
            $marque = str_contains((string) $c->metadata, 'telephone_ecarte_le');
            // Jamais une autre personne : ni la collègue, ni quelqu'un hors du groupe de qui a refusé.
            $refuseur = $this->quiRefuse === null ? 0 : $this->contacts[$this->quiRefuse];
            if ($marque && ! in_array((int) $c->id, $e->groupes[$refuseur] ?? [$refuseur], true)) {
                $this->fautes['autre personne marquée'] ??= $e->chemin;
            }
        }
        $absorbees = array_map(static fn (int $n): string => RHF_FUSIONS[$n][0], array_keys($e->enCours));
        foreach (array_diff_key($this->fiches, array_flip($absorbees)) as $nom => $id) { // à la corbeille : rien n'y est écrit
            $attendu = $this->attendu($e, $nom, $ici); // aucune écriture depuis la lecture
            $ferme = ValeurOpposee::refusesParContacts($this->ws, [$id], [RHF_P]) !== [];
            $this->fermees += $ferme ? 1 : 0;
            if ($ferme !== $attendu) {
                $this->fautes[($attendu ? 'refus PERDU sur ' : 'fermée à tort : ') . $nom] ??= $e->chemin;
            }
        }
    }

    /** @return Collection<int, stdClass> les contacts de l'espace, tels qu'ils sont à cet instant */
    private function contacts(): Collection
    {
        return DB::table('contacts')->where('workspace_id', $this->ws)->get(['id', 'company_id', 'phone', 'metadata'])->keyBy('id');
    }

    /**
     * L'invariant : le standard doit-il être fermé pour cette fiche ?
     *
     * @param  Collection<int, stdClass>  $ici
     */
    private function attendu(RhfEtat $e, string $nom, Collection $ici): bool
    {
        $reliees = $e->memoire[$nom];
        $chaine = [$nom];
        foreach ([3, 2, 1] as $n) { // du haut vers le bas : ce que la fiche a absorbé, en cours
            if (isset($e->enCours[$n]) && in_array(RHF_FUSIONS[$n][1], $chaine, true)) {
                $chaine[] = RHF_FUSIONS[$n][0];
                $reliees = [...$reliees, ...$e->memoire[RHF_FUSIONS[$n][0]]];
            }
        }
        foreach ($ici as $contact => $c) {
            if (in_array((int) $c->company_id, array_map(fn (string $f): int => $this->fiches[$f], $chaine), true)) {
                $reliees[] = $contact;
            }
        }
        foreach ($reliees as $contact) {
            $groupe = $e->groupes[$contact] ?? [$contact];
            $refuse = $e->refus && in_array($this->contacts[$this->quiRefuse], $groupe, true);
            if ($refuse && array_filter($groupe, static fn (int $m): bool => $ici[$m]->phone !== null) !== []) {
                return true;
            }
        }

        return false;
    }
}

/** @param list<string> $presents fiches qui ont un homonyme, en plus de A */
function rhfJouer(array $presents, bool $recopie, ?string $quiRefuse): RhfArbre
{
    $ws = F::espace('zz-homonymes');
    $fiches = $contacts = [];
    foreach (['A', 'D', 'B', 'E', 'Z'] as $nom) {
        $fiches[$nom] = F::sansSiren($ws, $nom === 'Z' ? 'ZZ Etrangere' : 'ZZ Omega', ['postcode' => '69010', 'phone' => $nom === 'A' ? '+33 4 00 00 00 10' : null]);
        F::contact($ws, $fiches[$nom], 'Zia', 'ZZCOLLEGUE' . $nom);
        if ($nom === 'A' || in_array($nom, $presents, true)) {
            $contacts[$nom] = F::contact($ws, $fiches[$nom], 'Zed', 'ZZJUMEAU', $nom === 'A' ? ['phone' => '+33 4 00 00 00 10'] : []);
        }
    }
    $arbre = new RhfArbre($ws, $fiches, $contacts, $recopie, $quiRefuse);
    WorkspaceContext::run($ws, fn () => $arbre->parcourir(new RhfEtat));

    return $arbre;
}

beforeEach(fn () => $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1));

dataset('presences', [
    'aucun' => [[]], 'D' => [['D']], 'B' => [['B']], 'E' => [['E']],
    'D et B' => [['D', 'B']], 'D et E' => [['D', 'E']], 'B et E' => [['B', 'E']], 'D, B et E' => [['D', 'B', 'E']],
]);

test('toutes les suites de fusions, d’annulations et de refus : jamais un refus perdu, jamais une fiche fermée à tort', function (array $presents, bool $recopie) {
    // Qui refuse : la personne de A, qui porte le standard, ou son homonyme le plus haut (le numéro n'est alors parfois que chez A).
    foreach (array_unique(['A', $presents === [] ? 'A' : end($presents)]) as $qui) {
        $arbre = rhfJouer($presents, $recopie, $qui);

        expect($arbre->fautes)->toBe([])->and($arbre->pas)->toBeGreaterThan(100)->and($arbre->fermees)->toBeGreaterThan(0);
    }
})->with('presences')->with(['numéros recopiés' => [true], 'numéros non recopiés' => [false]]);

test('TÉMOIN, sans aucun refus : le standard reste permis partout, à chaque pas', function (array $presents) {
    $arbre = rhfJouer($presents, true, null);

    expect($arbre->fautes)->toBe([])->and($arbre->fermees)->toBe(0)->and($arbre->pas)->toBeGreaterThan(30)->and($arbre->ecrits)->toBeGreaterThan(0);
})->with('presences');

test('un paquet de fiches est contrôlé en un nombre fixe de lectures, avec le même verdict que fiche par fiche', function () {
    $ws = F::espace('zz-homonymes');
    $lire = function (int $combien) use ($ws): array {
        $numeros = $attendu = [];
        foreach (range(1, $combien) as $i) {
            $id = F::sansSiren($ws, "ZZ Paquet {$i}");
            if ($i % 2 === 1) {
                F::refusChezUneAbsorbee($ws, $id, '+33 4 00 00 00 10');
                $attendu[$id] = true;
            }
            $numeros[$id] = [null, '', RHF_P];
        }
        $lectures = 0;
        DB::listen(function () use (&$lectures): void {
            $lectures++;
        });
        $refusees = WorkspaceContext::run($ws, fn (): array => ValeurOpposee::fichesRefusees($ws, $numeros));
        $n = $lectures;
        expect($refusees)->toBe($attendu);
        foreach (array_keys($numeros) as $id) {
            expect(WorkspaceContext::run($ws, fn (): array => ValeurOpposee::refusesParContacts($ws, [$id], [RHF_P])) !== [])->toBe(isset($attendu[$id]));
        }

        return [$n];
    };

    expect($lire(2))->toBe($lire(20));
});
