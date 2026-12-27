<?php

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * Quarantaine des sites devinés non vérifiés (`QuarantaineSite`) jugée DÈS LE CHOIX des destinataires, par la règle du départ.
 * Sous le rôle applicatif (RLS) ET sous le propriétaire. Données fictives (`*.example.test`), aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => WorkspaceContext::clear());
afterEach(fn () => WorkspaceContext::clear());

const SQS_MODES = ['app', 'proprio'];

const SQS_DEVINE = ['website' => 'https://devine.example.test/', 'website_method' => 'guess', 'metadata' => '{}'];

function sqsEspace(bool $repli = true): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Sqs', 'slug' => 'sqs-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    if ($repli) {
        WorkspaceContext::run($id, fn () => DB::table('envoi_reglages')->insert(['workspace_id' => $id, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']));
    }

    return $id;
}

function sqsN(): int
{
    static $n = 30000000;

    return ++$n;
}

function sqsEntreprise(string $ws, array $plus = []): int
{
    return (int) DB::table('companies')->insertGetId(O::fiche($ws, $plus + ['workspace_id' => $ws, 'denomination' => 'Société fictive']));
}

function sqsContact(string $ws, int $co, string $email, ?string $source = null, array $plus = []): int
{
    return (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . sqsN(), 'email' => $email, 'discovery_source' => $source]);
}

function sqsOpposer(string $ws, string $adresse): void
{
    $h = ListeSuppression::empreinte($adresse);
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => $h, 'portee' => 'business']);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $ws, 'lien_id' => $lien, 'empreinte_adresse' => $h, 'canal' => 'one_click']);
}

/** @param list<array{contact?: int, company?: int}> $membres */
function sqsCampagne(string $ws, array $membres): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . sqsN()]);
    foreach ($membres as $m) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'contact_id' => $m['contact'] ?? null, 'company_id' => $m['company'] ?? null, 'origine' => 'coche']);
    }

    return app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'le fondateur');
}

function sqsSel(string $mode, string $ws, string $campagne): LotDestinataires
{
    if ($mode === 'app') {
        WorkspaceContext::set($ws);
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        $l = (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises');
    } finally {
        if ($mode === 'app') {
            DB::statement('RESET ROLE');
        }
    }
    $somme = array_sum(array_map(static fn (string $m): int => $l->compteurs[$m], SelectionDestinataires::MOTIFS));
    expect($l->compteurs['membres'])->toBe($l->compteurs['retenus'] + $somme);

    return $l;
}

/** @return list<int> */
function sqsIds(LotDestinataires $l): array
{
    return array_map(static fn (Destinataire $d): int => (int) $d->contactId, $l->destinataires);
}

function sqsEcartes(LotDestinataires $l): int
{
    return $l->compteurs[EligibiliteAdresse::SITE_NON_VERIFIE] ?? 0;
}

test('un candidat en quarantaine laisse la place à un collègue sain de la même entreprise', function () {
    foreach (SQS_MODES as $mode) {
        $ws = sqsEspace();
        $e = sqsEntreprise($ws, SQS_DEVINE);
        sqsContact($ws, $e, 'zoe.releve@autre.example.test', 'mentions-legales');
        sqsContact($ws, $e, 'yves.domaine@devine.example.test', 'insee');
        $sain = sqsContact($ws, $e, 'xavier.sain@cabinet.example.test', 'insee');
        $l = sqsSel($mode, $ws, sqsCampagne($ws, [['company' => $e]]));
        expect(sqsIds($l))->toBe([$sain], $mode)->and(sqsEcartes($l))->toBe(0);
    }
});

test('tous les nommés en quarantaine : le générique sain ne les remplace pas, l entreprise est comptée une fois', function () {
    foreach (SQS_MODES as $mode) {
        foreach ([true, false] as $repli) {
            $ws = sqsEspace($repli);
            $e = sqsEntreprise($ws, SQS_DEVINE);
            sqsContact($ws, $e, 'zoe.releve@autre.example.test', 'site');
            sqsContact($ws, $e, 'yves.domaine@devine.example.test', 'insee');
            sqsContact($ws, $e, 'contact@cabinet.example.test', 'insee');
            $l = sqsSel($mode, $ws, sqsCampagne($ws, [['company' => $e]]));
            expect(sqsIds($l))->toBe([], $mode)->and(sqsEcartes($l))->toBe(1)->and($l->compteurs['retenus_repli_generique'] ?? 0)->toBe(0);
        }
    }
});

test('tout en quarantaine : chaque entreprise est comptée écartée une seule fois', function () {
    foreach (SQS_MODES as $mode) {
        $ws = sqsEspace();
        $e = sqsEntreprise($ws, SQS_DEVINE);
        sqsContact($ws, $e, 'zoe.releve@autre.example.test', 'site');
        sqsContact($ws, $e, 'yves.domaine@devine.example.test', 'insee');
        sqsContact($ws, $e, 'contact@devine.example.test', 'site');
        // Sans nommé, le repli lui-même est en quarantaine.
        $f = sqsEntreprise($ws, ['website' => 'https://seul.example.test/', 'website_method' => 'guess', 'metadata' => '{}']);
        sqsContact($ws, $f, 'contact@seul.example.test', 'site');
        $l = sqsSel($mode, $ws, sqsCampagne($ws, [['company' => $e], ['company' => $f]]));
        expect(sqsIds($l))->toBe([], $mode)->and(sqsEcartes($l))->toBe(2);
    }
});

test('un nommé en quarantaine ET opposé, avec un générique sain : compté en opposition, personne retenu', function () {
    foreach (SQS_MODES as $mode) {
        $ws = sqsEspace();
        $e = sqsEntreprise($ws, SQS_DEVINE);
        sqsContact($ws, $e, 'zoe.releve@autre.example.test', 'site');
        sqsContact($ws, $e, 'contact@cabinet.example.test', 'insee');
        sqsOpposer($ws, 'zoe.releve@autre.example.test');
        $l = sqsSel($mode, $ws, sqsCampagne($ws, [['company' => $e]]));
        expect(sqsIds($l))->toBe([], $mode)->and($l->compteurs['opposition'])->toBe(1)->and(sqsEcartes($l))->toBe(0);
    }
});

test('même décision que le départ sur les mêmes fiches', function () {
    foreach (SQS_MODES as $mode) {
        $ws = sqsEspace();
        $verifie = sqsEntreprise($ws, ['website' => 'https://verifie.example.test/', 'website_method' => 'guess2', 'metadata' => '{"site_entreprise":{"statut":"verifie"}}']);
        $devine = sqsEntreprise($ws, SQS_DEVINE);
        $ancien = sqsEntreprise($ws, ['website' => 'https://prouve.example.test/', 'website_method' => 'brave',
            'metadata' => '{"site_entreprise":{"statut":"verifie","origine":"candidat","ancien":{"url":"https://ancien.example.test/"}}}']);
        $sans = sqsEntreprise($ws);
        $ailleurs = sqsEntreprise($ws);
        $cas = [
            'vérifié' => [sqsContact($ws, $verifie, 'anne.v@verifie.example.test', 'site'), false],
            'deviné, relevé sur le site' => [sqsContact($ws, $devine, 'bruno.s@autre.example.test', 'mentions-legales'), true],
            'deviné, domaine du site' => [sqsContact($ws, $devine, 'chloe.d@mail.devine.example.test', 'insee'), true],
            'saisie à la main, autre domaine' => [sqsContact($ws, $devine, 'david.m@cabinet.example.test'), false],
            'ancien site' => [sqsContact($ws, $ancien, 'emma.a@ancien.example.test', 'insee'), true],
            'site prouvé' => [sqsContact($ws, $ancien, 'fanny.p@prouve.example.test', 'site'), false],
            'sans site' => [sqsContact($ws, $sans, 'gael.s@libre.example.test', 'site'), false],
            // La même boîte est en quarantaine par une AUTRE fiche.
            'partagée, fiche saine' => [sqsContact($ws, $ailleurs, 'bruno.s@autre.example.test', 'insee'), true],
            'presse' => [sqsContact($ws, $devine, 'hugo.p@autre.example.test', 'site', ['external_ref' => 'journaliste:7']), null],
        ];
        foreach ($cas as $nom => [$contact, $attendu]) {
            $campagne = sqsCampagne($ws, [['contact' => $contact]]);
            $fiche = WorkspaceContext::run($ws, static fn () => (new LecteurFicheDb)->lire($ws, $contact));
            $choix = sqsSel($mode, $ws, $campagne);
            if ($attendu === null) {
                expect($fiche->exclusion)->toBe(LecteurFicheDb::EXCLUSION_PRESSE)->and($choix->compteurs['presse'])->toBe(1, $nom);

                continue;
            }
            $depart = EligibiliteAdresse::motif(mb_strtolower($fiche->email), $fiche->occurrences) === EligibiliteAdresse::SITE_NON_VERIFIE;
            expect($depart)->toBe($attendu, "départ : {$nom}")->and(sqsEcartes($choix) === 1)->toBe($depart, "choix : {$nom}")
                ->and(count($choix->destinataires))->toBe($depart ? 0 : 1, $nom);
        }
    }
});

test('une seule lecture de la quarantaine par lot', function () {
    $ws = sqsEspace();
    $membres = [];
    for ($i = 0; $i < 5; $i++) {
        $e = sqsEntreprise($ws, SQS_DEVINE);
        sqsContact($ws, $e, "nom{$i}.releve@autre.example.test", 'site');
        sqsContact($ws, $e, "nom{$i}.sain@cabinet.example.test", 'insee');
        $membres[] = ['company' => $e];
    }
    $campagne = sqsCampagne($ws, $membres);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures) {
        $lectures += str_contains($q->sql, 'site_entreprise') ? 1 : 0;
    });
    expect(sqsSel('proprio', $ws, $campagne)->destinataires)->toHaveCount(5)->and($lectures)->toBe(1);
});

test('une panne de la lecture de quarantaine refuse le lot, jamais « saine »', function () {
    $ws = sqsEspace();
    $e = sqsEntreprise($ws, SQS_DEVINE);
    sqsContact($ws, $e, 'xavier.sain@cabinet.example.test', 'insee');
    $campagne = sqsCampagne($ws, [['company' => $e]]);
    DB::listen(function ($q) {
        if (str_contains($q->sql, 'site_entreprise')) {
            throw new RuntimeException('panne simulée');
        }
    });
    expect(fn () => (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises'))->toThrow(SelectionRefusee::class);
});
