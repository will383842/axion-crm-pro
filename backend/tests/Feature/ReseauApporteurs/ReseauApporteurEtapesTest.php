<?php

/**
 * Apporteurs par étape (ADR « apporteurs par étape », 28/12/2026) : réception signée, une ligne par personne, journaux et espace.
 * Données inventées seulement (références, noms « ZZ », adresses en .test).
 */

use App\Crm\ReseauApporteurs\ContratSynchro;
use App\Crm\ReseauApporteurs\Etape;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RE_CANDIDAT = 'site:candidat:zz-0001';
const RE_APPORTEUR = 'site:apporteur:00000000-0000-4000-8000-0000000000e1';

function reSecret(): string
{
    return hash('sha256', 'fixture-etapes');
}

/** @param array<string, mixed> $corps */
function rePartners(string $route, array $corps, ?string $cle = null): TestResponse
{
    static $n = 0;
    $chemin = "/api/internal/partners/v1/{$route}";
    [$json, $ts, $cle] = [json_encode($corps, JSON_THROW_ON_ERROR), (string) (time() + $n++), $cle ?? 're-' . Str::lower(Str::random(16))];

    return test()->call('POST', $chemin, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => 'prod-2026-12', 'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$cle}.{$json}", reSecret())], $json);
}

/** Message d'une étape, émis le jour `$jour` de décembre. @param array<string, mixed> $plus */
function reEtape(string $ref, string $etape, string $statut, int $jour, array $plus = [], ?string $cle = null): TestResponse
{
    return rePartners('reseau-apporteur-synchro', $plus + ['reference_externe' => $ref, 'statut' => $statut, 'etape' => $etape, 'emis_le' => sprintf('2026-12-%02dT10:00:00Z', $jour)], $cle);
}

/** @return list<stdClass> */
function reLignes(): array
{
    return DB::table('reseau_apporteurs')->orderBy('cree_le')->orderBy('reference_externe')->get()->all();
}

function reEmpreinte(string $qui): string
{
    return ListeSuppression::empreinte("{$qui}@example.test");
}

/** @return list<string> */
function reEcarts(): array
{
    return DB::table('audit_logs')->where('event_type', 'reseau.ecart_synchro')->orderBy('id')->pluck('path')->all();
}

beforeEach(function () {
    config(['crm.partners.mode' => 'actif', 'crm.partners.entrant_secrets' => 'prod-2026-12:' . reSecret(), 'crm.partners.sortant_secrets' => '', 'crm.partners.api3_tokens' => '',
        'crm.partners.kid_essai' => '', 'crm.partners.reseau_apporteur_synchro' => true, 'crm.partners.reseau_apporteur_declaration' => true, 'crm.partners.reseau_complement_entreprise' => true,
        'crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array', 'crm.ingest.business_workspace' => 'axion-ia']);
    (new CanalPartnersServiceProvider(app()))->boot();
    OriginesJeu::espace('axion-ia');
});

test('une même personne passe par les huit étapes et garde UNE ligne', function () {
    $type = ['type' => 'particulier'];
    $parcours = [
        [RE_CANDIDAT, 'prospect', 'en_attente', ['prenom' => 'Zzalex', 'nom' => 'ZZFICTIF', 'empreintes' => [reEmpreinte('zz.un')]]],
        [RE_CANDIDAT, 'rendez_vous', 'en_attente', ['etape_le' => '2026-12-20']],
        [RE_APPORTEUR, 'contrat_envoye', 'en_attente', ['remplace_ref' => RE_CANDIDAT]],
        [RE_APPORTEUR, 'contrat_signe', 'en_attente', $type],
        [RE_APPORTEUR, 'actif', 'actif', $type + ['contrat_signe_le' => '2026-12-05']],
        [RE_APPORTEUR, 'suspendu', 'suspendu', $type],
        [RE_APPORTEUR, 'termine', 'termine', $type],
        [RE_APPORTEUR, 'sans_suite', 'termine', $type],
    ];
    expect(array_column($parcours, 1))->toBe(Etape::TOUTES);

    $id = null;
    foreach ($parcours as $i => [$ref, $etape, $statut, $plus]) {
        reEtape($ref, $etape, $statut, $i + 1, $plus)->assertOk()->assertJsonPath('resultat', $i === 0 ? 'cree' : 'mis_a_jour');
        $lignes = reLignes();
        expect($lignes)->toHaveCount(1)
            ->and([$lignes[0]->etape, $lignes[0]->statut, $lignes[0]->reference_externe, $lignes[0]->nom])->toBe([$etape, $statut, $ref, 'ZZFICTIF']);
        $id ??= $lignes[0]->id;
        expect($lignes[0]->id)->toBe($id);
    }
});

test('ancien message : même réponse, même écriture ; l’étape reste vide', function () {
    $ancien = ['reference_externe' => RE_APPORTEUR, 'type' => 'societe', 'statut' => 'actif', 'contrat_signe_le' => '2026-12-01', 'emis_le' => '2026-12-10T10:00:00Z'];
    rePartners('reseau-apporteur-synchro', $ancien)->assertOk()->assertExactJson(['ok' => true, 'resultat' => 'cree']);
    rePartners('reseau-apporteur-synchro', ['emis_le' => '2026-12-11T10:00:00Z'] + $ancien)->assertExactJson(['ok' => true, 'resultat' => 'mis_a_jour']);
    rePartners('reseau-apporteur-synchro', $ancien)->assertExactJson(['ok' => true, 'resultat' => 'ignore']);
    expect(reLignes()[0]->etape)->toBeNull()->and(reLignes()[0]->empreintes)->toBe('{}');
});

test('ancien message après un nouveau : le nom et l’empreinte restent, une étape devenue fausse s’efface', function () {
    reEtape(RE_APPORTEUR, 'contrat_signe', 'en_attente', 1, ['type' => 'societe', 'nom' => 'ZZFICTIF', 'empreintes' => [reEmpreinte('zz.un')]])->assertOk();
    $ancien = ['reference_externe' => RE_APPORTEUR, 'type' => 'societe', 'statut' => 'en_attente', 'emis_le' => '2026-12-02T10:00:00Z'];
    rePartners('reseau-apporteur-synchro', $ancien)->assertOk();
    expect(reLignes()[0]->etape)->toBe('contrat_signe');
    rePartners('reseau-apporteur-synchro', ['statut' => 'actif', 'emis_le' => '2026-12-03T10:00:00Z'] + $ancien)->assertOk();
    $l = reLignes()[0];
    expect([$l->etape, $l->nom, $l->empreintes])->toBe([null, 'ZZFICTIF', '{' . reEmpreinte('zz.un') . '}']);
});

test('messages dans le désordre : l’ancien n’écrase rien, un retour en arrière plus récent est permis', function () {
    reEtape(RE_CANDIDAT, 'rendez_vous', 'en_attente', 5, ['nom' => 'ZZRECENT', 'empreintes' => [reEmpreinte('zz.neuve')]])->assertOk();
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 4, ['nom' => 'ZZVIEUX', 'empreintes' => [reEmpreinte('zz.vieille')]])
        ->assertExactJson(['ok' => true, 'resultat' => 'ignore', 'pris_en_compte' => ['empreintes']]);
    $l = reLignes()[0];
    // Une adresse, même portée par un message en retard, reste bloquée.
    expect([$l->etape, $l->nom])->toBe(['rendez_vous', 'ZZRECENT'])->and($l->empreintes)->toContain(reEmpreinte('zz.neuve'))->toContain(reEmpreinte('zz.vieille'));

    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 6)->assertJsonPath('resultat', 'mis_a_jour');
    expect(reLignes()[0]->etape)->toBe('prospect');
});

test('remplacement reçu AVANT l’ancien message : l’ancien ne crée pas de seconde ligne', function () {
    reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 5, ['remplace_ref' => RE_CANDIDAT])->assertJsonPath('resultat', 'cree');
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, ['empreintes' => [reEmpreinte('zz.un')]])->assertJsonPath('resultat', 'ignore')->assertJsonPath('pris_en_compte', ['empreintes']);
    expect(reLignes())->toHaveCount(1)->and(reLignes()[0]->etape)->toBe('contrat_envoye')->and(reLignes()[0]->empreintes)->toContain(reEmpreinte('zz.un'))
        ->and(reEcarts())->toBe([]);

    // Le site parle encore de l'ancienne référence APRÈS le remplacement : un contrat ne redevient jamais prospect par elle, et l'écart se voit.
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 9)->assertJsonPath('resultat', 'ignore');
    expect(reLignes()[0]->etape)->toBe('contrat_envoye')->and(reEcarts())->toBe(['reseau-apporteurs/' . RE_CANDIDAT . '/reference_remplacee/reference']);
});

test('remplacement émis avant le dernier message du candidat : la référence change, l’étape récente reste', function () {
    reEtape(RE_CANDIDAT, 'rendez_vous', 'en_attente', 5)->assertOk();
    reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 4, ['remplace_ref' => RE_CANDIDAT])->assertExactJson(['ok' => true, 'resultat' => 'mis_a_jour', 'pris_en_compte' => []]);
    expect(reLignes())->toHaveCount(1)->and([reLignes()[0]->reference_externe, reLignes()[0]->etape])->toBe([RE_APPORTEUR, 'rendez_vous']);
});

test('remplacement rejoué : sans effet, avec la même clé comme avec une clé neuve', function () {
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1)->assertOk();
    $r = reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 2, ['remplace_ref' => RE_CANDIDAT], 're-cle-rejeu-0001')->assertOk();
    $avant = reLignes();
    reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 2, ['remplace_ref' => RE_CANDIDAT], 're-cle-rejeu-0001')->assertExactJson($r->json())->assertHeader('Idempotent-Replayed', 'true');
    reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 2, ['remplace_ref' => RE_CANDIDAT])->assertJsonPath('resultat', 'ignore');
    expect(reLignes())->toEqual($avant);
    // Le site peut répéter `remplace_ref` dans les messages suivants.
    reEtape(RE_APPORTEUR, 'contrat_signe', 'en_attente', 3, ['remplace_ref' => RE_CANDIDAT])->assertJsonPath('resultat', 'mis_a_jour');
    expect(reLignes())->toHaveCount(1);
});

test('référence déjà prise : 409, rien d’écrit, aucun mélange, écart noté, clé non mémorisée', function (string $cas) {
    if ($cas === 'la nouvelle a sa ligne') {
        reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, ['nom' => 'ZZUN'])->assertOk();
        reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 1, ['nom' => 'ZZDEUX'])->assertOk();
    } elseif ($cas === 'la nouvelle a sa ligne, l’ancienne est inconnue') {
        reEtape(RE_APPORTEUR, 'contrat_envoye', 'en_attente', 1, ['nom' => 'ZZDEUX'])->assertOk();
    } else { // l'ancienne a déjà été remplacée par une autre
        reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, ['nom' => 'ZZUN'])->assertOk();
        reEtape('site:apporteur:autre-0002', 'contrat_envoye', 'en_attente', 2, ['remplace_ref' => RE_CANDIDAT])->assertOk();
    }
    $avant = reLignes();

    foreach ([1, 2] as $_) {
        reEtape(RE_APPORTEUR, 'contrat_signe', 'en_attente', 9, ['remplace_ref' => RE_CANDIDAT, 'nom' => 'ZZTROIS', 'empreintes' => [reEmpreinte('zz.trois')]], 're-cle-prise-0001')
            ->assertStatus(409)->assertExactJson(['erreur' => 'reference_deja_prise']);
    }
    expect(reLignes())->toEqual($avant)
        ->and(reEcarts())->toBe(['reseau-apporteurs/' . RE_APPORTEUR . '/reference_deja_prise/reference'])
        ->and(DB::table('partners_idempotence')->where('cle_idempotence', 're-cle-prise-0001')->count())->toBe(0);
})->with(['la nouvelle a sa ligne', 'la nouvelle a sa ligne, l’ancienne est inconnue', 'l’ancienne a déjà été remplacée']);

test('deux messages qui se croisent sont mis en file : le verrou est pris avant toute lecture d’une fiche', function () {
    $vues = [];
    DB::listen(function ($q) use (&$vues): void {
        if (str_contains($q->sql, 'reseau_apporteurs') || str_contains($q->sql, 'pg_advisory_xact_lock')) {
            $vues[] = $q->sql;
        }
    });
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1)->assertOk();
    expect($vues[0])->toContain('pg_advisory_xact_lock')->and(count($vues))->toBeGreaterThan(1);
});

test('étape et statut incohérents : 422, rien n’est écrit', function (string $etape, string $statut) {
    reEtape(RE_CANDIDAT, $etape, $statut, 1, ['type' => 'societe'])->assertStatus(422)->assertExactJson(['erreur' => 'corps_invalide']);
    expect(reLignes())->toBe([]);
})->with([['prospect', 'actif'], ['rendez_vous', 'termine'], ['contrat_envoye', 'actif'], ['contrat_signe', 'actif'], ['actif', 'en_attente'], ['suspendu', 'actif'], ['termine', 'en_attente'], ['sans_suite', 'actif'], ['inconnue', 'en_attente']]);

test('type inconnu : accepté tant que le statut est « en_attente », refusé après ; un type connu n’est jamais effacé', function () {
    reEtape(RE_CANDIDAT, 'sans_suite', 'en_attente', 1)->assertOk();
    expect(reLignes()[0]->type)->toBeNull();
    foreach ([['actif', 'actif'], ['suspendu', 'suspendu'], ['termine', 'termine'], ['sans_suite', 'termine']] as [$etape, $statut]) {
        reEtape(RE_CANDIDAT, $etape, $statut, 2)->assertStatus(422);
    }
    reEtape(RE_CANDIDAT, 'contrat_envoye', 'en_attente', 3, ['type' => 'societe'])->assertOk();
    reEtape(RE_CANDIDAT, 'contrat_signe', 'en_attente', 4)->assertOk();
    expect(reLignes()[0]->type)->toBe('societe');
});

test('prénom et nom : clé absente ne change rien, null vide', function () {
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, ['prenom' => 'Zzalex', 'nom' => 'ZZFICTIF'])->assertExactJson(['ok' => true, 'resultat' => 'cree', 'pris_en_compte' => ['etape', 'nom']]);
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 2)->assertJsonPath('pris_en_compte', ['etape']);
    expect([reLignes()[0]->prenom, reLignes()[0]->nom])->toBe(['Zzalex', 'ZZFICTIF']);
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 3, ['prenom' => null])->assertOk();
    expect([reLignes()[0]->prenom, reLignes()[0]->nom])->toBe([null, 'ZZFICTIF']);
});

test('empreintes : elles s’ajoutent et ne se retirent jamais', function () {
    [$a, $b, $c] = [reEmpreinte('zz.a'), reEmpreinte('zz.b'), reEmpreinte('zz.c')];
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, ['empreintes' => [$a, $b]])->assertJsonPath('pris_en_compte', ['etape', 'empreintes']);
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 2, ['empreintes' => [$c, $a]])->assertOk();
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 3, ['empreintes' => []])->assertJsonPath('pris_en_compte', ['etape']);
    $attendu = [$a, $b, $c];
    sort($attendu);
    expect(reLignes()[0]->empreintes)->toBe('{' . implode(',', $attendu) . '}');
});

test('corps refusé en 422, rien n’est écrit', function (array $plus) {
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, $plus)->assertStatus(422)->assertExactJson(['erreur' => 'corps_invalide']);
    expect(reLignes())->toBe([]);
})->with([
    'adresse à la place d’une empreinte' => [['empreintes' => ['zz.un@example.test']]],
    'empreinte en majuscules' => [['empreintes' => [str_repeat('A', 64)]]],
    'six empreintes' => [['empreintes' => array_map(fn (int $i): string => hash('sha256', "zz{$i}"), range(1, 6))]],
    'empreintes nommées' => [['empreintes' => ['une' => str_repeat('a', 64)]]],
    'adresse dans le nom' => [['nom' => 'zz.un@example.test']],
    'téléphone dans le nom' => [['nom' => 'ZZ 01 00 00 00 01']],
    'nom trop long' => [['nom' => str_repeat('z', 101)]],
    'nom en tableau' => [['prenom' => ['Zz']]],
    'remplace elle-même' => [['remplace_ref' => RE_CANDIDAT]],
    'référence remplacée mal formée' => [['remplace_ref' => 'zz un@']],
    'date d’étape impossible' => [['etape_le' => '2026-02-31']],
    'champ inconnu' => [['telephone' => '0100000001']],
]);

test('une date d’étape sans étape est refusée', function () {
    rePartners('reseau-apporteur-synchro', ['reference_externe' => RE_CANDIDAT, 'statut' => 'en_attente', 'etape_le' => '2026-12-01', 'emis_le' => '2026-12-01T10:00:00Z'])->assertStatus(422);
});

test('déclarations et compléments : refusés à chaque étape sauf « actif »', function (string $etape, string $statut) {
    reEtape(RE_APPORTEUR, $etape, $statut, 1, ['type' => 'societe'])->assertOk();
    $commun = ['apporteur_ref' => RE_APPORTEUR, 'emis_le' => '2026-12-10T10:00:00Z'];
    rePartners('reseau-apporteur-declaration', $commun + ['declaration_ref' => 'zz-1', 'entreprise' => ['siret' => '12345678200010']])->assertStatus(422)->assertJson(['erreur' => 'apporteur_inactif']);
    rePartners('reseau-complement-entreprise', $commun + ['complement_ref' => 'zz-1', 'siret' => '12345678200010', 'complements' => [['type' => 'ville', 'valeur' => 'Lyon']]])->assertStatus(422)->assertJson(['erreur' => 'apporteur_inactif']);
})->with([['prospect', 'en_attente'], ['rendez_vous', 'en_attente'], ['contrat_envoye', 'en_attente'], ['contrat_signe', 'en_attente'], ['suspendu', 'suspendu'], ['termine', 'termine'], ['sans_suite', 'en_attente']]);

test('journaux : ni nom ni empreinte, même quand la base tombe en panne', function () {
    $journal = Log::spy();
    reEtape(RE_CANDIDAT, 'rendez_vous', 'en_attente', 5, ['nom' => 'ZZSECRET', 'empreintes' => [reEmpreinte('zz.un')]])->assertOk();
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 4, ['nom' => 'ZZAUTRE'])->assertOk();
    expect(reEcarts())->toBe(['reseau-apporteurs/' . RE_CANDIDAT . '/version_ancienne/etape']);
    expect(json_encode(DB::table('audit_logs')->get()) . json_encode(DB::table('partners_idempotence')->get()))->not->toContain('ZZ')->not->toContain(reEmpreinte('zz.un'));

    // Une vraie erreur SQL recopie les valeurs liées dans son message : il ne doit aller nulle part.
    DB::statement('ALTER TABLE reseau_apporteurs ADD CONSTRAINT zz_panne CHECK (nom IS DISTINCT FROM \'ZZPANNE\') NOT VALID');
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 6, ['nom' => 'ZZPANNE', 'empreintes' => [reEmpreinte('zz.deux')]])->assertStatus(500)->assertJsonPath('erreur', 'panne_interne')->assertDontSee('ZZPANNE');
    $journal->shouldHaveReceived('error')->once()->withArgs(fn (string $m, array $c = []): bool => ! str_contains($m . json_encode($c), 'ZZPANNE') && ! str_contains($m . json_encode($c), reEmpreinte('zz.deux')));
});

test('la base refuse elle-même une adresse en clair, un couple incohérent et un type vide sous contrat', function (array $valeurs) {
    $ws = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    WorkspaceContext::run($ws, fn () => expect(fn () => DB::transaction(fn () => DB::table('reseau_apporteurs')->insert($valeurs + ['workspace_id' => $ws, 'reference_externe' => 'zz-base-0001', 'type' => 'societe'])))->toThrow(QueryException::class));
})->with([[['empreintes' => '{zz.un@example.test}']], [['etape' => 'actif', 'statut' => 'en_attente']], [['type' => null, 'statut' => 'actif']]]);

test('la migration se rejoue sans rien changer', function () {
    reEtape(RE_CANDIDAT, 'prospect', 'en_attente', 1, ['nom' => 'ZZFICTIF'])->assertOk();
    $avant = reLignes();
    (require database_path('migrations/2026_12_28_000901_reseau_apporteurs_etapes.php'))->up();
    expect(reLignes())->toEqual($avant);
});

test('le contrat écrit dit vrai : l’exemple d’un prospect est rejoué', function () {
    preg_match_all('/<!-- exemple: (\S+)-etape reseau-apporteur-synchro -->\n```json\n(.*?)\n```/s', (string) file_get_contents(base_path('../docs/contrats/reseau-partners-v1.md')), $m);
    $ex = array_combine($m[1], array_map(fn (string $j): array => json_decode($j, true, 512, JSON_THROW_ON_ERROR), $m[2]));
    expect(rePartners('reseau-apporteur-synchro', $ex['prospect'])->assertOk()->json())->toBe($ex['reponse']);
    $contrat = (string) file_get_contents(base_path('../docs/contrats/reseau-partners-v1.md'));
    foreach (ContratSynchro::CHAMPS as $champ) {
        expect($contrat)->toContain("`{$champ}`");
    }
});
