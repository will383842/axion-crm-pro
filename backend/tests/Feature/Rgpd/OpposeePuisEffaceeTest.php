<?php

use App\Crm\Opposition\StatutOpposition;
use App\Crm\Rgpd\CauseEffacement;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\SiteGdprService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancCampagne;
use Tests\TestCase;

/**
 * PR #1241 : une personne déjà opposée PUIS effacée porte un motif distinct, qui dit les deux : l'écran ne la nomme plus, et son opposition n'est jamais oubliée. Seul le motif change : ni la date du refus, ni le nombre rendu, ni aucun
 * refus ; aucune ligne n'est supprimée. Joué sous `axion_app` (RLS), données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const OE_ADRESSE = 'opposee.puis.effacee@exemple.test';
const OE_DATE = '2026-01-15 09:30:00+00';

function oeEspace(string $slug = ''): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => $slug === '' ? 'oe-' . substr($id, 0, 8) : $slug, 'name' => 'Espace test', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function oePersonne(string $ws, string $adresse = OE_ADRESSE, ?string $motif = null, ?string $le = OE_DATE): int
{
    return (int) DB::table('personnes')->insertGetId(['workspace_id' => $ws, 'person_key' => 'cle-' . Str::random(8), 'email' => $adresse, 'email_hash' => ListeSuppression::empreinte($adresse), 'first_name' => 'Zoe', 'last_name' => 'Fictive',
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => $le, 'opposition_motif' => $motif, 'updated_at' => '2026-01-15 09:30:00+00']);
}

/** @return array<string, mixed> */
function oeEtat(int $id): array
{
    return (array) DB::table('personnes')->where('id', $id)->selectRaw("to_char(opposition_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS le, opposition_motif AS motif, to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') AS maj")->first();
}

test('effacée par la console : le motif change dans CHAQUE espace, la date du refus et le nombre rendu ne changent pas, aucun refus n’est retiré', function (?string $motif) {
    [$a, $b] = [oeEspace(), oeEspace()];
    // Dans l'autre espace : ni fiche liée, ni abonnement, ni demande ; l'adresse est déjà sur la liste des refus.
    $p = [oePersonne($a, motif: $motif), oePersonne($b, motif: $motif)];
    $voisine = oePersonne($b, 'voisine@exemple.test', $motif);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(OE_ADRESSE), 'scope' => 'business', 'source' => 'site', 'reason' => 'opposition_synchro', 'created_at' => OE_DATE]);
    $refus = DB::table('opt_out')->get()->all();

    $r = BancCampagne::sous('app', fn () => WorkspaceContext::run($a, fn () => app(GdprErasureService::class)->erase(OE_ADRESSE)));

    expect($r['deleted']['personnes'])->toBe(0);
    foreach ($p as $id) {
        expect(oeEtat($id))->toMatchArray(['le' => '2026-01-15 09:30:00', 'motif' => 'opposition_puis_effacement']);
    }
    expect(oeEtat($voisine))->toBe(['le' => '2026-01-15 09:30:00', 'motif' => $motif, 'maj' => '2026-01-15'])
        ->and(DB::table('personnes')->count())->toBe(3)
        ->and(DB::table('opt_out')->whereIn('id', array_column($refus, 'id'))->get()->all())->toEqual($refus);
    // Le refus vaut toujours, dans les deux espaces ; et l'opposition d'origine n'est pas prise pour un simple effacement.
    foreach ([$a, $b] as $ws) {
        $s = BancCampagne::sous('app', fn () => WorkspaceContext::run($ws, fn () => [
            (new StatutOpposition)->pourLignes($ws, [['email' => OE_ADRESSE, 'siren' => null]])[0]['opposee'],
            (new StatutOpposition)->pourLignes($ws, [['email' => OE_ADRESSE, 'siren' => null]], sansEffacements: true)[0]['motifs'],
            CauseEffacement::seule($ws, [], [(object) ['id' => 0, 'email' => OE_ADRESSE, 'phone' => null]]),
        ]));
        expect($s)->toBe([true, ['stop', 'art21'], false]);
    }
})->with(['opposée depuis le site, sans motif' => [null], 'opposée avec un motif' => ['opposition']]);

test('effacée depuis le site : même effet dans l’espace du site, un rejeu ne change plus rien', function () {
    $ws = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? oeEspace('axion-ia'));
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $p = oePersonne($ws);
    $effacer = fn () => BancCampagne::sous('app', fn () => app(SiteGdprService::class)->erase('cle-inconnue', OE_ADRESSE));
    expect($effacer()['mis_a_l_ecart']['business']['personnes'])->toBe(0)
        ->and(oeEtat($p))->toMatchArray(['le' => '2026-01-15 09:30:00', 'motif' => 'opposition_puis_effacement']);
    DB::table('personnes')->where('id', $p)->update(['updated_at' => '2026-02-01 00:00:00+00']);
    expect($effacer()['mis_a_l_ecart']['business']['personnes'])->toBe(0)->and(oeEtat($p)['maj'])->toBe('2026-02-01');
});

test('MiseAEcart::personnes : seul l’effacement reprend un motif posé ; le nombre rendu reste celui des personnes nouvellement écartées', function () {
    [$ws, $autre] = [oeEspace(), oeEspace()];
    $neuve = oePersonne($ws, 'neuve@exemple.test', null, null);
    $opposee = oePersonne($ws, 'opposee@exemple.test', 'opposition');
    $effacee = oePersonne($ws, 'effacee@exemple.test', MiseAEcart::MOTIF_EFFACEMENT);
    $deja = oePersonne($ws, 'deja@exemple.test', MiseAEcart::MOTIF_OPPOSEE_EFFACEE);
    $ailleurs = oePersonne($autre, 'ailleurs@exemple.test', 'opposition');
    $ecarter = fn (array $ids, string $motif) => BancCampagne::sous('app', fn () => WorkspaceContext::run($ws, fn () => MiseAEcart::personnes($ids, $motif)));

    // Un autre motif ne réécrit ni une opposition ni un effacement.
    expect($ecarter([$opposee, $effacee], 'autre_motif'))->toBe(['personnes' => 0, 'abonnements' => 0])
        ->and(oeEtat($opposee))->toBe(['le' => '2026-01-15 09:30:00', 'motif' => 'opposition', 'maj' => '2026-01-15'])
        ->and(oeEtat($effacee)['motif'])->toBe(MiseAEcart::MOTIF_EFFACEMENT);

    expect($ecarter([$neuve, $opposee, $effacee, $deja, $ailleurs], MiseAEcart::MOTIF_EFFACEMENT))->toBe(['personnes' => 1, 'abonnements' => 0])
        ->and(oeEtat($neuve)['motif'])->toBe(MiseAEcart::MOTIF_EFFACEMENT)->and(oeEtat($neuve)['le'])->not->toBeNull()
        ->and(oeEtat($opposee))->toMatchArray(['le' => '2026-01-15 09:30:00', 'motif' => MiseAEcart::MOTIF_OPPOSEE_EFFACEE])
        ->and(oeEtat($opposee)['maj'])->not->toBe('2026-01-15')
        ->and(oeEtat($effacee))->toBe(['le' => '2026-01-15 09:30:00', 'motif' => MiseAEcart::MOTIF_EFFACEMENT, 'maj' => '2026-01-15']) // déjà effacée : pas réécrite
        ->and(oeEtat($deja))->toBe(['le' => '2026-01-15 09:30:00', 'motif' => 'opposition_puis_effacement', 'maj' => '2026-01-15'])
        ->and(oeEtat($ailleurs)['motif'])->toBe('opposition'); // autre espace : hors d'atteinte sous RLS
});

test('opposition SANS motif, seule trace du refus : jamais prise pour un simple effacement', function (?string $motif, array $attendu) {
    $ws = oeEspace();
    oePersonne($ws, motif: $motif);
    $lire = fn (bool $sansEffacements) => BancCampagne::sous('app', fn () => WorkspaceContext::run($ws, fn () => (new StatutOpposition)->pourLignes($ws, [['email' => OE_ADRESSE, 'siren' => null]], sansEffacements: $sansEffacements)[0]['motifs']));
    expect($lire(true))->toBe($attendu)->and($lire(false))->toBe(['art21']); // pour écrire, un effacement compte toujours
})->with(['sans motif' => [null, ['art21']], 'avec un motif' => ['opposition', ['art21']], 'seulement effacée' => [MiseAEcart::MOTIF_EFFACEMENT, []]]);
