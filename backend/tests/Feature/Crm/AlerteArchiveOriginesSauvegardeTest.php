<?php

/**
 * L'alerte « archive d'origines volumineuse » part DANS la transaction de l'ingestion. Son échec n'annule jamais ce que l'appelant a écrit :
 * sous Postgres, une seule erreur SQL non rattrapée par un point de sauvegarde condamne toute la transaction, même si PHP l'attrape.
 */

use App\Crm\Ingest\AlerteArchiveOrigines;
use App\Events\NotificationCreated;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $dates = ['created_at' => now(), 'updated_at' => now()];
    $this->espace = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->espace, 'slug' => 'zz-aao', 'name' => 'ZZ AAO', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true] + $dates);
    $role = DB::table('roles')->insertGetId(['team_id' => $this->espace, 'name' => 'owner', 'guard_name' => 'web'] + $dates);
    foreach (['un', 'deux'] as $n) {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'email' => "zz-aao-{$n}@example.invalid", 'name' => 'ZZ owner'] + $dates);
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => $id, 'team_id' => $this->espace]);
    }
    // L'appelant : il écrit, alerte, puis écrit encore. Rend ce qui reste après validation.
    $this->appelant = function (): array {
        DB::transaction(function (): void {
            DB::table('workspaces')->where('id', $this->espace)->update(['name' => 'ZZ avant']);
            AlerteArchiveOrigines::siFranchi($this->espace, 1, 200, 201);
            DB::table('workspaces')->where('id', $this->espace)->update(['slug' => 'zz-aao-apres']);
        });

        return [
            (array) DB::table('workspaces')->where('id', $this->espace)->first(['name', 'slug']),
            DB::table('notifications')->where('type', AlerteArchiveOrigines::TYPE)->count(),
        ];
    };
});

test('alerte refusée par la base : la transaction de l appelant va au bout', function (string $code) {
    // Refus de la base au 2e propriétaire : le premier est déjà écrit.
    DB::statement("CREATE FUNCTION zz_aao_refus() RETURNS trigger LANGUAGE plpgsql AS \$f\$ BEGIN
        IF (SELECT count(*) FROM notifications WHERE type = NEW.type) > 0 THEN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '{$code}'; END IF; RETURN NEW; END \$f\$");
    DB::statement('CREATE TRIGGER zz_aao_refus BEFORE INSERT ON notifications FOR EACH ROW EXECUTE FUNCTION zz_aao_refus()');

    [$espace, $alertes] = ($this->appelant)();

    expect($espace)->toBe(['name' => 'ZZ avant', 'slug' => 'zz-aao-apres'])->and($alertes)->toBe(1); // l'autre propriétaire garde la sienne
})->with(['contrainte' => '23514', 'interblocage' => '40P01']); // Laravel ne rend pas le point de sauvegarde après un interblocage

test('lecture des propriétaires impossible : la transaction de l appelant va au bout', function () {
    DB::statement('ALTER TABLE model_has_roles RENAME TO zz_aao_absente'); // annulé avec la transaction du cas

    expect(($this->appelant)()[0])->toBe(['name' => 'ZZ avant', 'slug' => 'zz-aao-apres']);
});

test('diffusion en panne, même par une erreur SQL : les alertes restent, la transaction de l appelant aussi', function () {
    Event::listen(NotificationCreated::class, fn () => DB::select('SELECT colonne_absente FROM users'));

    expect(($this->appelant)())->toBe([['name' => 'ZZ avant', 'slug' => 'zz-aao-apres'], 2]);
});

test('sans panne : chaque propriétaire reçoit l alerte, diffusée une fois', function () {
    Event::fake([NotificationCreated::class]);

    expect(($this->appelant)())->toBe([['name' => 'ZZ avant', 'slug' => 'zz-aao-apres'], 2]);
    Event::assertDispatchedTimes(NotificationCreated::class, 2);
});
