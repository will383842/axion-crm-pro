<?php

/** Qui a refusé par son profil LinkedIn n'est plus proposé à l'appel, sur aucune de ses fiches ; un collègue au même standard, si. Données FICTIVES. */

use App\Crm\Opposition\StatutTelephone;
use App\Crm\Telephone\EtatAppel;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->ws = F::espace('zz-profil-tel');
    $fiche = F::fiche($this->ws, 'ZZ Profil');
    $contact = fn (string $nom, string $cle, ?string $profil, array $champs = []): int => F::contact($this->ws, $fiche, 'Zed', $nom, $champs + [
        'phone' => '+33 1 99 00 00 80', 'person_key' => hash('sha256', $cle), 'linkedin_url' => $profil === null ? null : "https://www.linkedin.com/in/{$profil}",
    ]);
    $this->refuse = $contact('ZZREFUS', 'zz-a', 'zz.refus-fictif');
    $this->corbeille = $contact('ZZDOUBLE', 'zz-c', 'zz.refus-fictif', ['deleted_at' => now()]);
    $this->autreFiche = $contact('ZZAUTRE', 'zz-c', null); // sa fiche au profil refusé est à la corbeille
    $this->collegue = $contact('ZZCOLLEGUE', 'zz-b', 'zz-collegue');
    $this->ids = [$this->refuse, $this->autreFiche, $this->collegue];
    $this->lire = fn (): array => WorkspaceContext::run($this->ws, fn (): array => array_map(fn (int $id): string => (new EtatAppel)->pourContacts($this->ws, $this->ids)[$id], $this->ids));
});

test('refus par profil : aucune fiche de la personne n’est proposée à l’appel, le collègue le reste', function (string $role) {
    expect(($this->lire)())->toBe(array_fill(0, 3, StatutTelephone::OUVERT)); // témoin
    (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/zz.refus-fictif', 'test fictif', 'test', 'manuel');
    if ($role === 'app') {
        DB::statement('SET LOCAL ROLE axion_app');
    }
    $etats = ($this->lire)();
    [$un, $memeCle] = WorkspaceContext::run($this->ws, fn (): array => array_map(fn (int $id): array => (new EtatAppel)->pourContact($this->ws, $id), [$this->refuse, $this->autreFiche]));
    DB::statement('RESET ROLE');

    expect($etats)->toBe([StatutTelephone::OPPOSE, StatutTelephone::OPPOSE, StatutTelephone::OUVERT])->and($un)->toBe(['etat' => StatutTelephone::OPPOSE, 'motif' => StatutTelephone::PERSONNE])
        ->and($memeCle)->toBe(['etat' => StatutTelephone::OPPOSE, 'motif' => StatutTelephone::NUMERO]); // même clé, peut-être une collègue à la même adresse : on ne dit pas qu'elle refuse
})->with(['proprio', 'app']);

test('registre des profils illisible : inconnu, jamais ouvert', function () {
    DB::statement('ALTER TABLE envoi_oppositions_linkedin RENAME TO zz_cachee');

    expect(($this->lire)())->toBe(array_fill(0, 3, StatutTelephone::INCONNU));
});
