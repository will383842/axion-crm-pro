<?php

namespace Tests\Feature\Envoi\Conformite;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Opposition\StatutTelephone;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;

/**
 * Le canal téléphone de l'écran des oppositions : prévenir (aperçu, lecture seule), puis inscrire. Mêmes règles que « écran des oppositions »
 * de TableauRefusTelephoneTest : le numéro seul. Données fictives.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const OTL_URI = '/api/v1/envoi/opposition';
const OTL_APERCU = '/api/v1/envoi/opposition/apercu-numero';
const OTL_NUMERO = '01 99 00 00 70';
const OTL_RIEN_DE_PLUS = ['autres_numeros' => 0, 'autres_partages' => 0];

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    $this->espace = $this->espace(true);
    $this->proprio = $this->compte($this->espace, 'owner');
});

function otlSociete(array $champs = []): int
{
    return DB::table('companies')->insertGetId($champs + ['workspace_id' => test()->espace->id, 'denomination' => 'Fictive', 'siren' => (string) random_int(100000000, 999999999)]);
}

function otlFiche(string $lettre, ?string $telephone, array $champs = []): int
{
    return DB::table('contacts')->insertGetId($champs + ['workspace_id' => test()->espace->id, 'company_id' => otlSociete(), 'first_name' => $lettre, 'last_name' => 'Fictif', 'phone' => $telephone,
        'person_key' => 'p-' . $lettre, 'legal_basis' => 'legitimate_interest_b2b']);
}

function otlInscrire(string $numero, string $motif = 'Appel reçu')
{
    return test()->actingAs(test()->proprio)->postJson(OTL_URI, ['portee' => 'telephone', 'valeur' => $numero, 'motif' => $motif]);
}

function otlApercu(string $numero): array
{
    $r = test()->actingAs(test()->proprio)->postJson(OTL_APERCU, ['valeur' => $numero])->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('conformite.yaml', '/envoi/opposition/apercu-numero', 'POST', 200, $r->json()))->toBe([]);

    return $r->json();
}

function otlMarquee(int $id): bool
{
    return DB::table('contacts')->where('id', $id)->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->exists();
}

test('inscrire un numéro : 201 puis 200, une ligne, réponse masquée, numéro opposé sous toutes ses écritures', function () {
    $r = otlInscrire(OTL_NUMERO)->assertCreated();
    expect(ContratOpenApiEnvoi::ecarts('commun.yaml', 'Opposition', $r->json()))->toBe([])
        ->and($r->json('portee'))->toBe('telephone')->and($r->json('valeur'))->toBe('+331******70')->and($r->json('source'))->toBe('manuel');
    $second = otlInscrire('+33 1.99.00.00.70', 'Autre texte')->assertOk();
    $ligne = DB::table('envoi_oppositions_registre')->sole();
    expect($second->json('id'))->toBe($r->json('id'))->and($second->json('motif'))->toBe('Appel reçu')
        ->and($ligne->valeur)->toBeNull()->and($ligne->auteur)->toBe($this->proprio->id)->and(json_encode($ligne))->not->toContain('99000070')
        ->and(NumeroOppose::parmi($this->espace->id, ['0033199000070']))->toBeTrue()
        ->and(DB::table('crm_outbound_events')->count())->toBe(0)->and($this->resolutions)->toBe(0);
});

test('deux numéros dans la saisie : les deux sont inscrits', function () {
    otlInscrire('01 99 00 00 70 / 71')->assertCreated();
    expect(DB::table('envoi_oppositions_registre')->count())->toBe(2)->and(NumeroOppose::lesquels($this->espace->id, ['0199000070', '0199000071']))->toHaveCount(2);
});

test('numéro illisible : 422 en clair, rien n’est inscrit', function (string $uri) {
    $r = $this->actingAs($this->proprio)->postJson($uri, ['portee' => 'telephone', 'valeur' => '12', 'motif' => 'x'])->assertUnprocessable();
    expect($r->json('message'))->toBe('Numéro illisible. Exemple : 01 99 00 00 00.')->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
})->with([OTL_URI, OTL_APERCU]);

test('une seule personne porte le numéro : pas d’avertissement, elle est marquée', function () {
    $a = otlFiche('A', OTL_NUMERO);
    expect(otlApercu('+33199000070'))->toBe(['fiches' => 1, 'partage' => false, 'entreprise' => false] + OTL_RIEN_DE_PLUS);
    otlInscrire(OTL_NUMERO)->assertCreated();
    expect(otlMarquee($a))->toBeTrue();
});

test('numéro partagé ou standard : l’écran est prévenu, l’opposition passe, personne n’est marqué, le portable reste ouvert', function (string $cas) {
    $attendu = match ($cas) {
        'trois personnes' => [otlFiche('A', OTL_NUMERO), otlFiche('B', '+33199000070'), otlFiche('C', '01 99 00 00 69 / 70')] ? ['fiches' => 3, 'partage' => true, 'entreprise' => false] + OTL_RIEN_DE_PLUS : [],
        'standard' => [otlFiche('A', OTL_NUMERO), otlSociete(['phone' => '0199000070'])] ? ['fiches' => 2, 'partage' => true, 'entreprise' => true] + OTL_RIEN_DE_PLUS : [],
        'standard, sans contact' => [otlSociete(['signals' => '{"contact_channels":{"phones":["+33 1 99 00 00 70"]}}'])] ? ['fiches' => 1, 'partage' => true, 'entreprise' => true] + OTL_RIEN_DE_PLUS : [],
        'deux noms à la même adresse' => [otlFiche('A', OTL_NUMERO, ['person_key' => null, 'email' => 'redac@fictive.example.invalid']), otlFiche('Zoe', OTL_NUMERO, ['person_key' => null, 'email' => 'redac@fictive.example.invalid'])] ? ['fiches' => 2, 'partage' => true, 'entreprise' => false] + OTL_RIEN_DE_PLUS : [],
        'une collègue dans une autre table' => [otlFiche('A', OTL_NUMERO), DB::table('health_practitioners')->insert(['workspace_id' => $this->espace->id, 'prenom' => 'B', 'nom' => 'Fictif', 'phone' => OTL_NUMERO])] ? ['fiches' => 2, 'partage' => true, 'entreprise' => false] + OTL_RIEN_DE_PLUS : [],
    };
    $portable = otlFiche('A', '06 99 00 00 72');
    expect(otlApercu(OTL_NUMERO))->toBe($attendu);
    otlInscrire(OTL_NUMERO)->assertCreated();

    $ids = DB::table('contacts')->pluck('id')->all();
    expect(array_filter($ids, otlMarquee(...)))->toBe([])->and((new StatutTelephone)->pourContacts($this->espace->id, [$portable]))->toBe([$portable => 'ouvert'])
        ->and(NumeroOppose::parmi($this->espace->id, [OTL_NUMERO]))->toBeTrue();
})->with(['trois personnes', 'standard', 'standard, sans contact', 'deux noms à la même adresse', 'une collègue dans une autre table']);

test('numéro inconnu, ou connu d’un autre espace seulement : rien à signaler ; une fiche à la corbeille compte', function () {
    $autre = $this->espace(true)->id;
    foreach (['B', 'C'] as $l) {
        otlFiche($l, OTL_NUMERO, ['workspace_id' => $autre, 'company_id' => otlSociete(['workspace_id' => $autre])]);
    }
    expect(otlApercu(OTL_NUMERO))->toBe(['fiches' => 0, 'partage' => false, 'entreprise' => false] + OTL_RIEN_DE_PLUS);
    otlFiche('A', OTL_NUMERO, ['deleted_at' => now()]);
    otlFiche('D', OTL_NUMERO);
    expect(otlApercu(OTL_NUMERO))->toBe(['fiches' => 2, 'partage' => true, 'entreprise' => false] + OTL_RIEN_DE_PLUS);
});

test('aperçu : annonce les numéros fermés en plus, standard partagé compris, et l’inscription ferme exactement ceux-là', function (string $cas, int $autres, int $partages) {
    $a = otlFiche('A', OTL_NUMERO);
    $journaliste = fn (string $numero) => DB::table('journalists')->insert(['workspace_id' => $this->espace->id, 'contact_id' => $a, 'first_name' => 'A', 'last_name' => 'Fictif', 'phone' => $numero]);
    match ($cas) {
        'son portable' => otlFiche('A', '06 99 00 00 72'),
        'standard connu par la presse' => [otlSociete(['phone' => '0199000080']), $journaliste('01 99 00 00 80')],
        'numéro d’une collègue connu par la presse' => [otlFiche('B', '01 99 00 00 80'), $journaliste('01 99 00 00 80')],
        'standard sur sa fiche : il reste ouvert' => [otlSociete(['phone' => '0199000080']), otlFiche('A', '01 99 00 00 80')],
        'déjà au registre' => [otlFiche('A', '06 99 00 00 72'), otlInscrire('06 99 00 00 72')->assertCreated()],
    };
    $avant = DB::table('envoi_oppositions_registre')->count();
    $r = otlApercu(OTL_NUMERO);
    expect([$r['autres_numeros'], $r['autres_partages']])->toBe([$autres, $partages])->and($r['partage'])->toBeFalse()->and(json_encode($r))->not->toContain('9900')->not->toContain('Fictif')
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe($avant)->and(otlMarquee($a))->toBe($cas === 'déjà au registre');
    otlInscrire(OTL_NUMERO);
    expect(DB::table('envoi_oppositions_registre')->count())->toBe($cas === 'déjà au registre' ? $avant : $avant + 1 + $autres);
})->with([['son portable', 1, 0], ['standard connu par la presse', 1, 1], ['numéro d’une collègue connu par la presse', 1, 1], ['standard sur sa fiche : il reste ouvert', 0, 0], ['déjà au registre', 0, 0]]);

test('aperçu : lecture seule, aucun nom ni numéro rendu, propriétaire seul', function () {
    [$a, $b] = [otlFiche('A', OTL_NUMERO), otlFiche('B', OTL_NUMERO)];
    $avant = [DB::table('audit_logs')->count(), DB::table('envoi_oppositions_registre')->count()];
    expect(json_encode(otlApercu(OTL_NUMERO)))->not->toContain('Fictif')->not->toContain('99000070')
        ->and([DB::table('audit_logs')->count(), DB::table('envoi_oppositions_registre')->count()])->toBe($avant)->and([otlMarquee($a), otlMarquee($b)])->toBe([false, false]);
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($this->espace, $role))->postJson(OTL_APERCU, ['valeur' => OTL_NUMERO])->assertForbidden();
    }
    $this->actingAs($this->compte($this->espace(false), 'owner'))->postJson(OTL_APERCU, ['valeur' => OTL_NUMERO])->assertNotFound();
});

test('journal d’audit : la portée, jamais le numéro ; un refus 403 ne laisse pas d’empreinte du numéro', function (string $uri) {
    otlInscrire(OTL_NUMERO)->assertCreated();
    expect(DB::table('audit_logs')->orderByDesc('id')->value('path'))->toContain('portee=telephone');
    $admin = $this->compte($this->espace, 'admin');
    foreach ([OTL_NUMERO, '01 99 00 00 71'] as $numero) {
        $this->actingAs($admin)->postJson($uri, ['portee' => 'telephone', 'valeur' => $numero, 'motif' => 'x'])->assertForbidden();
    }
    $empreintes = DB::table('audit_logs')->where('status_code', 403)->pluck('payload_hash');
    expect($empreintes)->toHaveCount(2)->and($empreintes->unique())->toHaveCount(1)->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('99000070');
})->with([OTL_URI, OTL_APERCU]);

test('clé d’empreinte absente : un message clair, jamais une opposition perdue en silence', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $a = otlFiche('A', OTL_NUMERO);
    $r = otlInscrire(OTL_NUMERO)->assertStatus(503);
    expect($r->json('message'))->toContain('n’a pas été enregistré')->and($r->getContent())->not->toContain('99000070')->and(otlMarquee($a))->toBeFalse();
});

test('la base échoue : ni le journal, ni l’audit, ni la réponse ne citent la valeur saisie', function (string $uri, array $corps, string $panne, int $statut) {
    otlFiche('A', OTL_NUMERO, ['email' => 'a@fictive.example.invalid']);
    match ($panne) {
        'colonne' => DB::statement('ALTER TABLE contacts RENAME COLUMN phone TO illisible'),
        'registre' => DB::statement('ALTER TABLE envoi_oppositions_registre RENAME COLUMN auteur TO illisible'),
        'lecture' => DB::statement('ALTER TABLE envoi_oppositions RENAME COLUMN enregistree_le TO illisible'),
        'écartées' => DB::statement('ALTER TABLE email_suppressions RENAME COLUMN last_seen_at TO illisible'),
        'interblocage' => DB::unprepared("CREATE FUNCTION pg_temp.otl_panne() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END \$\$;
            CREATE TRIGGER otl_panne BEFORE UPDATE ON contacts FOR EACH ROW EXECUTE FUNCTION pg_temp.otl_panne()"),
        'délai' => DB::unprepared("ALTER TABLE contacts RENAME TO contacts_lents; CREATE FUNCTION pg_temp.otl_lent() RETURNS SETOF contacts_lents LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'canceling statement due to statement timeout' USING ERRCODE = '57014'; END \$\$;
            CREATE VIEW contacts AS SELECT * FROM pg_temp.otl_lent()"),
    };
    $journal = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journal): void {
        $journal .= $m->message . (is_string($m->context['exception'] ?? null) ? $m->context['exception'] : '');
        for ($e = $m->context['exception'] ?? null; $e instanceof \Throwable; $e = $e->getPrevious()) {
            $journal .= $e->getMessage() . ($e instanceof QueryException ? json_encode($e->getBindings()) : ''); // les valeurs liées partent aussi chez Sentry
        }
    });
    $r = $this->actingAs($this->proprio)->json($corps === [] ? 'GET' : 'POST', $uri, $corps)->assertStatus($statut);

    expect($journal)->not->toBe('');
    foreach ([$journal, $r->getContent()] as $texte) {
        expect($texte)->not->toContain('99 00 00 70')->not->toContain('99000070')->not->toContain('fictive.example')->not->toContain(hash('sha256', 'a@fictive.example.invalid'));
    }
})->with([
    'aperçu, erreur' => [OTL_APERCU, ['valeur' => OTL_NUMERO], 'colonne', 500],
    'aperçu, délai dépassé' => [OTL_APERCU, ['valeur' => OTL_NUMERO], 'délai', 503],
    'numéro, erreur' => [OTL_URI, ['portee' => 'telephone', 'valeur' => OTL_NUMERO, 'motif' => 'x'], 'registre', 500],
    'numéro, interblocage' => [OTL_URI, ['portee' => 'telephone', 'valeur' => OTL_NUMERO, 'motif' => 'x'], 'interblocage', 500],
    'adresse, erreur' => [OTL_URI, ['portee' => 'adresse', 'valeur' => 'a@fictive.example.invalid', 'motif' => 'x'], 'registre', 500],
    'recherche au registre' => [OTL_URI . '?q=a@fictive.example.invalid', [], 'lecture', 500],
    'recherche des adresses écartées' => ['/api/v1/envoi/adresses-ecartees?q=a@fictive.example.invalid', [], 'écartées', 500],
    'recherche des désinscriptions' => ['/api/v1/envoi/desinscriptions?q=a@fictive.example.invalid', [], 'lecture', 500],
]);
