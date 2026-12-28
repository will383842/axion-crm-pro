<?php

use App\Crm\Doublons\Rapprochement;
use App\Models\EmailAudience;
use App\Models\User;
use App\Services\Audiences\CompositionSegment;
use Database\Seeders\DefaultAudiencesSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * « 35 membres » pour 27 entreprises : `member_count` compte des LIGNES (une par contact, ou une par fiche sans contact). L'écran
 * doit pouvoir dire « N entreprises, M contacts ». Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->ws = F::espace('zz-composition');
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'composition@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('operator');
    $this->actingAs($u);
});

/** Une entreprise à deux contacts, et une entreprise seule : 3 lignes, 2 entreprises, 2 contacts. */
function segmentCompose(string $ws, string $nom, mixed $calculeLe): EmailAudience
{
    $s = EmailAudience::create(['workspace_id' => $ws, 'name' => $nom, 'criteria' => [], 'member_count' => 3, 'refreshed_at' => $calculeLe]);
    $avec = F::fiche($ws, $nom . ' A');
    $seule = F::fiche($ws, $nom . ' B');
    $lignes = [[$seule, null]];
    foreach (['un', 'deux'] as $qui) {
        $lignes[] = [$avec, (int) DB::table('contacts')->insertGetId([
            'workspace_id' => $ws, 'company_id' => $avec, 'last_name' => $qui, 'created_at' => now(), 'updated_at' => now(),
        ])];
    }
    foreach ($lignes as [$fiche, $contact]) {
        DB::table('audience_members')->insert(['audience_id' => $s->id, 'company_id' => $fiche, 'contact_id' => $contact, 'workspace_id' => $ws]);
    }

    return $s;
}

test('26. la liste et la fiche d’un segment disent le nombre d’entreprises et de contacts, compté une fois par calcul', function () {
    $s = segmentCompose($this->ws, 'ZZ calculé', now());
    $enCours = segmentCompose($this->ws, 'ZZ jamais fini', null);
    $comptages = 0;
    DB::listen(function (QueryExecuted $q) use (&$comptages): void {
        $comptages += str_contains($q->sql, 'count(DISTINCT company_id)') ? 1 : 0;
    });

    $liste = collect($this->getJson('/api/v1/audiences')->assertOk()->json('data'))->keyBy('id');
    $fiche = $this->getJson("/api/v1/audiences/{$s->id}")->assertOk()->json('data');

    expect($liste[$s->id]['composition'])->toBe(['entreprises' => 2, 'contacts' => 2])
        ->and($fiche['composition'])->toBe(['entreprises' => 2, 'contacts' => 2])
        ->and($liste[$enCours->id]['composition'])->toBeNull()
        ->and($comptages)->toBe(1);

    // Un nouveau calcul du segment fait recompter.
    DB::table('audience_members')->where('audience_id', $s->id)->whereNull('contact_id')->delete();
    $s->update(['member_count' => 2, 'refreshed_at' => now()->addMinute()]);
    expect($this->getJson("/api/v1/audiences/{$s->id}")->json('data.composition'))->toBe(['entreprises' => 1, 'contacts' => 2]);
});

test('43. motifs de doublon courts, et segments livrés décrits sans jargon', function () {
    foreach (array_keys(Rapprochement::MOTIFS) as $motif) {
        expect(mb_strlen(Rapprochement::libelle($motif)))->toBeLessThanOrEqual(50, $motif);
    }
    expect(array_unique(array_column(Rapprochement::MOTIFS, 1)))->toHaveCount(count(Rapprochement::MOTIFS));

    $this->seed(DefaultAudiencesSeeder::class);
    foreach (DB::table('email_audiences')->where('workspace_id', $this->ws)->pluck('description') as $texte) {
        expect($texte)->not->toMatch('/==|code 11|joignable|email|domaine/');
    }
});

test('un compte trop lent n’est pas retenté à chaque lecture : dix minutes de répit, puis de nouveau', function () {
    $s = segmentCompose($this->ws, 'ZZ lent', now());
    $essais = 0;
    $lent = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$essais, &$lent): void {
        if (str_contains($sql, 'count(DISTINCT company_id)')) {
            $essais++;
            if ($lent) {
                throw new QueryException('pgsql', $sql, [], new RuntimeException('canceling statement due to statement timeout'));
            }
        }
    });
    $lire = fn () => $this->getJson("/api/v1/audiences/{$s->id}")->assertOk()->json('data.composition');
    expect($lire())->toBeNull()->and($lire())->toBeNull()->and($essais)->toBe(1);
    $lent = false;
    $this->travel(11)->minutes();
    expect($lire())->toBe(['entreprises' => 2, 'contacts' => 2])->and($essais)->toBe(2);
});

test('deux lectures en même temps ne comptent qu’une fois : la seconde dit « pas encore compté »', function () {
    $s = segmentCompose($this->ws, 'ZZ verrou', now());
    $verrou = Cache::lock(CompositionSegment::cle($s) . ':verrou', 30);
    expect($verrou->get())->toBeTrue()->and($this->getJson("/api/v1/audiences/{$s->id}")->json('data.composition'))->toBeNull();
    $verrou->release();
    expect($this->getJson("/api/v1/audiences/{$s->id}")->json('data.composition'))->not->toBeNull();
});
