<?php

/**
 * LA VÉRIFICATION DES E-MAILS PAR LOTS — verrous bornés, reprise.
 *
 * SANS `RefreshDatabase` : sous elle, toute la commande vivrait dans la
 * transaction du test, et un lot « validé » ne rendrait rien (même raison que
 * `FederationsImportParPaquetsTest`, #256). Ici chaque lot est une VRAIE
 * transaction. Espace propre au test, nettoyé à la fin ; chaîne d'audit
 * simulée ; DNS simulé. Fixtures FICTIVES.
 */

use App\Crm\Emails\Dns\ResolveurDns;
use App\Crm\Emails\Dns\ResultatDns;
use App\Services\Audit\AuditHashChain;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\EspaceValide;
use Tests\Support\ResolveurDnsSimule;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);

    $this->espace = (string) Str::uuid();
    $this->slug = 'zz-vem-lots-' . substr(str_replace('-', '', $this->espace), 0, 8);
    // Le premier espace créé : c'est là qu'une commande sans `--workspace` range son passage. Il repart ainsi avec l'espace du test.
    DB::table('workspaces')->insert([
        'id' => $this->espace, 'slug' => $this->slug, 'name' => 'ZZ vérification par lots', 'settings' => '{}',
        'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => '2000-01-01', 'updated_at' => now(),
    ]);
    config(['crm.ingest.business_workspace' => $this->slug]);
    $this->fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => (string) random_int(900000000, 999999999),
        'denomination' => 'ZZ LOTS', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    EspaceValide::retirer($this->espace);
    DB::table('email_domaines')->where('domaine', 'like', 'zz-lots-%')->delete();
});

/** `$n` personnes, chacune sur SON domaine (`zz-lots-<prefixe>-<i>.example`). */
function vemlContacts(object $t, string $prefixe, int $n): void
{
    $lignes = [];
    for ($i = 1; $i <= $n; $i++) {
        $lignes[] = [
            'workspace_id' => $t->espace, 'company_id' => $t->fiche, 'last_name' => "ZZ {$prefixe} {$i}",
            'email' => "p{$i}@zz-lots-{$prefixe}-{$i}.example", 'created_at' => now(), 'updated_at' => now(),
        ];
    }
    DB::table('contacts')->insert($lignes);
}

/**
 * Repart d'une fiche NEUVE et sans personne : les trois scenarios ecrivent ainsi
 * les memes tables, sans dependre de l'etat laisse par le precedent. Ce n'est PAS
 * ce qui rend le decompte stable (c'est le decompte de verrous DISTINCTS du code
 * produit, cf. le test) : c'est une symetrie sans danger.
 */
function vemlRepartirDeZero(object $t): void
{
    DB::table('contacts')->where('workspace_id', $t->espace)->delete();
    DB::table('companies')->where('workspace_id', $t->espace)->delete();
    $t->fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $t->espace, 'siren' => (string) random_int(900000000, 999999999),
        'denomination' => 'ZZ LOTS', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $options
 * @return array{code: int, sortie: string, verrous: int, tx: int}
 */
function vemlVerifier(array $options): array
{
    $code = Artisan::call('crm:emails:verifier', ['--source' => 'contacts'] + $options);
    $sortie = Artisan::output();
    preg_match('/Verrous tenus au plus en fin de lot : (\d+) \(dont (\d+) d/', $sortie, $m);

    return ['code' => $code, 'sortie' => $sortie, 'verrous' => (int) ($m[1] ?? -1), 'tx' => (int) ($m[2] ?? -1)];
}

test('les verrous tenus ne dependent ni du nombre de lots ni de leur taille', function () {
    app()->instance(ResolveurDns::class, new ResolveurDnsSimule([], ResultatDns::MX));
    vemlContacts($this, 'a', 12);
    $petit = vemlVerifier(['--lot' => '4']);

    vemlRepartirDeZero($this);
    vemlContacts($this, 'b', 60);
    // Un ANALYZE (en CI : l'autovacuum) invalide les plans en cache de la session ;
    // la requete re-planifiee verrouille alors chaque index de `companies` (un
    // RowShareLock par index). Bruit sans rapport avec le verrouillage par lot,
    // que le decompte de verrous DISTINCTS (code produit) neutralise : on le
    // provoque ici a coup sur, il ne doit pas faire rougir le test.
    DB::statement('ANALYZE companies');
    $grandsLots = vemlVerifier(['--lot' => '60']);

    vemlRepartirDeZero($this);
    vemlContacts($this, 'c', 60);
    $nombreuxLots = vemlVerifier(['--lot' => '4']);

    expect($petit['code'])->toBe(0)
        ->and($petit['verrous'])->toBeGreaterThan(0)
        ->and(DB::table('contacts')->where('workspace_id', $this->espace)->where('email_status', 'valid')->count())->toBe(60)
        // Une transaction par lot, sans point de sauvegarde : UN identifiant
        // de transaction, quel que soit le lot.
        ->and($petit['tx'])->toBe(1)
        ->and($grandsLots['tx'])->toBe(1)
        ->and($nombreuxLots['tx'])->toBe(1)
        ->and($grandsLots['verrous'])->toBeLessThanOrEqual($petit['verrous'] + 2)
        ->and($nombreuxLots['verrous'])->toBeLessThanOrEqual($petit['verrous'] + 2);
});

test('une verification INTERROMPUE garde ses lots valides, dit ou reprendre, et reprend sans rien refaire', function () {
    vemlContacts($this, 'd', 10);
    // Panne DNS au 3e lot (contacts 7 à 9, lots de 3).
    $dns = new ResolveurDnsSimule([], ResultatDns::MX, ['zz-lots-d-8.example']);
    app()->instance(ResolveurDns::class, $dns);

    $interrompu = vemlVerifier(['--lot' => '3']);
    $ids = DB::table('contacts')->where('workspace_id', $this->espace)->orderBy('id')->pluck('id')->all();

    expect($interrompu['code'])->toBe(1)
        ->and(DB::transactionLevel())->toBe(0)
        ->and(DB::table('contacts')->where('workspace_id', $this->espace)->where('email_status', 'valid')->count())->toBe(6)
        ->and($interrompu['sortie'])->toContain('Reprendre avec : --source=contacts --depuis-id=' . $ids[5]);

    $reprise = new ResolveurDnsSimule([], ResultatDns::MX);
    app()->instance(ResolveurDns::class, $reprise);
    $fin = vemlVerifier(['--lot' => '3', '--depuis-id' => (string) $ids[5]]);

    expect($fin['code'])->toBe(0)
        ->and(DB::table('contacts')->where('workspace_id', $this->espace)->where('email_status', 'valid')->count())->toBe(10)
        // Rien n'est refait : seuls les quatre derniers domaines sont demandés.
        ->and($reprise->demandes)->toBe(['zz-lots-d-7.example', 'zz-lots-d-8.example', 'zz-lots-d-9.example', 'zz-lots-d-10.example']);
});

test('SIGTERM pendant la pause : la vérification s arrête là et dit où reprendre', function () {
    vemlContacts($this, 's', 4);
    app()->instance(ResolveurDns::class, new ResolveurDnsSimule([], ResultatDns::MX));
    pcntl_async_signals(true);
    $avant = pcntl_signal_get_handler(SIGTERM);
    pcntl_signal(SIGTERM, static function (): void {});
    Sleep::fake();
    Sleep::whenFakingSleep(static fn () => posix_kill(posix_getpid(), SIGTERM));

    try {
        $r = vemlVerifier(['--lot' => '2', '--pause-ms' => '10']);
    } finally {
        pcntl_signal(SIGTERM, $avant);
    }

    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('lot 1 :')->not->toContain('lot 2 :')
        ->and($r['sortie'])->toContain('Reprendre avec : --source=contacts --depuis-id=');
});
