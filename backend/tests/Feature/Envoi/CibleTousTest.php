<?php

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * V2-36a — cible « tous les contacts » (D6, K-quater) : toutes les fiches de l'espace, avec toutes les exclusions ; les prospects apporteurs collectés restent exclus (D9).
 * LECTURE SEULE, aucun envoi. Données fictives (*.example.test).
 */
uses(TestCase::class, RefreshDatabase::class);

function cibEspace(string $slug = 'po'): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Po', 'slug' => $slug . '-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function cibFiche(string $ws, string $email, ?string $siren = null): int
{
    static $n = 0;
    $n++;
    $co = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société fictive ' . $n] + ($siren === null ? [] : ['siren' => $siren])));

    return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $n, 'email' => $email]);
}

function cibLotTous(string $ws, ?Closure $lecteur = null): LotDestinataires
{
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous les contacts'], [], 1, [], 'le responsable');

    return (new SelectionDestinataires($lecteur))->lot($ws, $campagne, 'entreprises');
}

/** @return list<int> */
function cibContacts(LotDestinataires $l): array
{
    $ids = array_map(static fn (Destinataire $d): int => $d->contactId, $l->destinataires);
    sort($ids);

    return $ids;
}

function cibTousPasOpposes(): Closure
{
    return static fn (string $ws, array $lignes): array => array_map(static fn (array $l): array => ['opposee' => false, 'motifs' => []], $lignes);
}

test('V2-36 « tous les contacts » : toutes les fiches de l\'espace, jamais celles d\'un autre espace', function () {
    $ws = cibEspace();
    $autre = cibEspace();
    $a = cibFiche($ws, 'a@po1.example.test');
    $b = cibFiche($ws, 'b@po2.example.test');
    cibFiche($autre, 'x@po3.example.test');

    $lot = cibLotTous($ws, cibTousPasOpposes());

    expect(cibContacts($lot))->toBe([$a, $b])->and($lot->compteurs['membres'])->toBe(2)->and($lot->destinataires[0]->population)->toBe('entreprises');
});

test('V2-36 « tous les contacts » garde l\'opposition : STOP prospection et opposition du lecteur', function () {
    $ws = cibEspace();
    $libre = cibFiche($ws, 'libre@po4.example.test');
    $stop = cibFiche($ws, 'stop@po5.example.test');
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte('stop@po5.example.test'), 'portee' => 'business']);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $ws, 'lien_id' => $lien, 'empreinte_adresse' => ListeSuppression::empreinte('stop@po5.example.test'), 'canal' => 'one_click']);

    $lot = cibLotTous($ws);

    expect(cibContacts($lot))->toBe([$libre])->and($lot->compteurs['opposition'])->toBe(1)->and(in_array($stop, cibContacts($lot), true))->toBeFalse();
});

test('V2-36 « tous les contacts » : opposition absente de la réponse du lecteur = opposée (fermé)', function () {
    $ws = cibEspace();
    cibFiche($ws, 'a@po6.example.test');

    $lot = cibLotTous($ws, static fn (string $w, array $l): array => []);

    expect($lot->destinataires)->toBe([])->and($lot->compteurs['opposition'])->toBe(1);
});

test('V2-36 « tous les contacts » garde « ne pas démarcher » (entreprise)', function () {
    $ws = cibEspace();
    $libre = cibFiche($ws, 'a@po7.example.test', '111111118');
    cibFiche($ws, 'b@po8.example.test', '222222226');
    NePasDemarcher::recevoir($ws, [['siren' => '222222226', 'siret' => null, 'fin_le' => null]]);

    $lot = cibLotTous($ws, cibTousPasOpposes());

    expect(cibContacts($lot))->toBe([$libre])->and($lot->compteurs['ne_pas_demarcher'])->toBe(1);
});

test('V2-36 « tous les contacts » garde la demande RGPD en cours et le déjà-inscrit', function () {
    $ws = cibEspace();
    $libre = cibFiche($ws, 'a@po9.example.test');
    cibFiche($ws, 'rgpd@po10.example.test');
    $inscrit = cibFiche($ws, 'seq@po11.example.test');
    DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'rgpd@po10.example.test']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);
    $co = (int) DB::table('contacts')->where('id', $inscrit)->value('company_id');
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $inscrit, 'entreprise_id' => $co,
        'empreinte_adresse' => ListeSuppression::empreinte('seq@po11.example.test'), 'statut' => 'active', 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);

    $lot = cibLotTous($ws, cibTousPasOpposes());

    expect(cibContacts($lot))->toBe([$libre])->and($lot->compteurs['rgpd_en_cours'])->toBe(1)->and($lot->compteurs['deja_en_sequence'])->toBe(1);
});

test('V2-36 les prospects apporteurs collectés (D9) ne sont jamais dans « tous les contacts »', function () {
    $ws = cibEspace();
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/b', 'moteur' => 'http', 'nom' => 'Prospect fictif']);
    $contact = cibFiche($ws, 'a@po12.example.test');

    $lot = cibLotTous($ws, cibTousPasOpposes());

    expect(cibContacts($lot))->toBe([$contact])->and($lot->compteurs['membres'])->toBe(1);
});

test('V2-36 « tous les contacts » : curseur, et population « personnes » toujours refusée', function () {
    $ws = cibEspace();
    cibFiche($ws, 'a@po13.example.test');
    cibFiche($ws, 'b@po14.example.test');
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous'], [], 1, [], 'le responsable');

    $page = (new SelectionDestinataires(cibTousPasOpposes()))->lot($ws, $campagne, 'entreprises', 0, 1);

    expect($page->curseurSuivant)->not->toBeNull()->and(count($page->destinataires))->toBe(1);
    expect(fn () => (new SelectionDestinataires)->lot($ws, $campagne, 'personnes'))->toThrow(SelectionRefusee::class);
});

test('V2-36 le contrat OpenAPI et les types front connaissent la cible « tous »', function () {
    $yaml = (string) file_get_contents(base_path('openapi/envoi/commun.yaml'));
    expect($yaml)->toMatch('/enum: \[liste, audience, etiquette, carnet, tous\]/');
    foreach (['commun', 'campagnes', 'creation'] as $f) {
        expect((string) file_get_contents(base_path("../frontend/src/features/envoi/api/{$f}.d.ts")))->toContain('TypeCible: "liste" | "audience" | "etiquette" | "carnet" | "tous";');
    }
});
