<?php

/**
 * Une tâche créée APRÈS une fusion, quand la fusion est annulée : elle reste sur la fiche où elle a été créée, sauf si elle vise une personne
 * rendue à la fiche absorbée, qu'elle suit. Aucune tâche n'est perdue. Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->ws = F::espace('zz-doublons-taches');
    [$this->a, $this->b, $this->c] = array_map(fn (string $n): int => F::sansSiren($this->ws, "ZZ Tache {$n}"), ['A', 'B', 'C']);
    $this->seule = F::contact($this->ws, $this->a, 'Zoe', 'ZZSEULE');
    $this->jumelle = F::contact($this->ws, $this->a, 'Zed', 'ZZJUMEAU'); // restera sur A, à la corbeille
    $this->autre = F::contact($this->ws, $this->b, 'Zed', 'ZZJUMEAU');
    $this->fusionner = fn (int $garde, int $absorbee): int => WorkspaceContext::run($this->ws, fn (): int => app(FusionFiches::class)->fusionner($this->ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
    $this->annuler = fn (int $fusion): array => WorkspaceContext::run($this->ws, fn (): array => app(FusionFiches::class)->annuler($this->ws, $fusion));
});

/** @param  array<string, mixed>  $attrs */
function dtaTache(string $ws, string $type, int $sujet, array $attrs = []): int
{
    return (int) DB::table('activities')->insertGetId($attrs + ['workspace_id' => $ws, 'type' => 'task', 'kind' => 'task', 'title' => 'ZZ',
        'subject_type' => $type, 'subject_id' => $sujet, 'created_at' => now()]);
}

/** @return array<int, array{string, int}> toutes les tâches de l'espace : identifiant => sujet */
function dtaSujets(string $ws): array
{
    return DB::table('activities')->where('workspace_id', $ws)->where('kind', 'task')->orderBy('id')->get()
        ->mapWithKeys(fn (object $t): array => [(int) $t->id => [$t->subject_type, (int) $t->subject_id]])->all();
}

test('annulation : la tâche reste où elle a été créée, sauf si elle vise une personne rendue ; aucune n’est perdue', function () {
    $hier = now()->subDay();
    $attendu = [
        dtaTache($this->ws, 'company', $this->a, ['created_at' => $hier]) => ['company', $this->a],
        dtaTache($this->ws, 'company', $this->b, ['created_at' => $hier]) => ['company', $this->b],
        // Créée sur B AVANT la fusion, au sujet d'une personne de A : la fusion n'y est pour rien.
        dtaTache($this->ws, 'company', $this->b, ['created_at' => $hier, 'contact_id' => $this->seule]) => ['company', $this->b],
    ];
    $fusion = ($this->fusionner)($this->b, $this->a);
    $attendu += [
        dtaTache($this->ws, 'company', $this->b) => ['company', $this->b],
        dtaTache($this->ws, 'company', $this->b, ['contact_id' => $this->autre]) => ['company', $this->b],
        dtaTache($this->ws, 'company', $this->b, ['contact_id' => $this->seule]) => ['company', $this->a],
        dtaTache($this->ws, 'company', $this->b, ['contact_id' => $this->seule, 'done_at' => now()]) => ['company', $this->a],
        dtaTache($this->ws, 'company', $this->b, ['payload' => json_encode(['contact_id' => $this->seule])]) => ['company', $this->a],
        dtaTache($this->ws, 'company', $this->b, ['payload' => json_encode(['contact_id' => $this->jumelle])]) => ['company', $this->a],
        dtaTache($this->ws, 'company', $this->b, ['payload' => json_encode(['contact_id' => 'illisible'])]) => ['company', $this->b],
        dtaTache($this->ws, 'contact', $this->seule) => ['contact', $this->seule],
    ];

    $bilan = ($this->annuler)($fusion);

    expect(dtaSujets($this->ws))->toBe($attendu)->and($bilan['taches_suivies'])->toBe(4);
});

test('chaîne A, B, C : la tâche suit la personne à chaque annulation, dans les deux ordres, sans jamais se perdre', function (string $qui, bool $ordre) {
    $f1 = ($this->fusionner)($this->b, $this->a);
    $entre = dtaTache($this->ws, 'company', $this->b, ['contact_id' => $this->{$qui}]);
    $f2 = ($this->fusionner)($this->c, $this->b);
    $apres = dtaTache($this->ws, 'company', $this->c, ['contact_id' => $this->{$qui}]);
    $fiche = fn (): int => (int) DB::table('contacts')->where('id', $this->{$qui})->value('company_id');
    $taches = fn (): array => array_column(dtaSujets($this->ws), 1);
    $vivante = fn (): int => WorkspaceContext::run($this->ws, fn (): int => FusionFiches::gardeDe($this->ws, $fiche())['garde'] ?? $fiche());

    foreach ($ordre ? [$f2, $f1] : [$f1, $f2] as $fusion) {
        ($this->annuler)($fusion);
        // Toujours sur la fiche visible de la personne, jamais sur une fiche à la corbeille.
        expect($taches())->toBe([$vivante(), $vivante()])
            ->and(DB::table('companies')->where('id', $vivante())->value('deleted_at'))->toBeNull();
    }
    expect(array_keys(dtaSujets($this->ws)))->toBe([$entre, $apres]);
})->with(['personne déplacée' => 'seule', 'homonyme resté sur A' => 'jumelle'])->with(['la dernière d’abord' => true, 'la première d’abord' => false]);
