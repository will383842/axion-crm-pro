<?php

use App\Envoi\Imap\DepotAccesImap;
use App\Envoi\Imap\HotesImapBoites;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Liste FERMÉE des serveurs de réception : la base, le PHP, l'openapi et l'écran disent la même chose ; Microsoft reste admis
 * en base (lignes anciennes) mais n'est plus proposé. Aucune connexion : données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const HR_NOUVEAUX = ['imap.mail.ovh.net', 'ssl0.ovh.net', 'imap.zoho.com', 'imappro.zoho.com', 'imap.zoho.eu', 'imappro.zoho.eu', 'mail.infomaniak.com'];

/** Casse, espaces, point final, sous-domaine, suffixes trompeurs. */
const HR_REFUSES = ['IMAP.zoho.eu', 'Ssl0.ovh.net', ' imap.zoho.eu', 'imap.zoho.eu ', "imap.zoho.eu\n", 'imap.zoho.eu.', 'a.mail.infomaniak.com',
    'imap.zoho.eu.example.test', 'fauximap.zoho.eu', 'ssl0.ovh.net:993', 'imap.societe-a.example.test', ''];

/** @return array{0: string, 1: string} espace et boîte */
function hrBoite(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Hr', 'slug' => 'hr-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => 'boite-' . substr($id, 0, 6) . '@example.test',
        'hote' => 'smtp.example.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'chiffre-fictif']);

    return [$ws, $id];
}

function hrInserer(string $ws, string $boite, string $hote): void
{
    DB::transaction(fn () => DB::table('envoi_boites_acces_imap')->insert(['workspace_id' => $ws, 'boite_id' => $boite, 'hote' => $hote,
        'port' => 993, 'dossier' => 'INBOX', 'identifiant_chiffre' => 'chiffre-fictif', 'actif' => true]));
}

/** @return list<string> hôtes admis par les CHECK posés sur la seule colonne `hote` */
function hrHotesDeLaBase(): array
{
    $checks = DB::select("SELECT pg_get_constraintdef(c.oid) AS d FROM pg_constraint c
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attname = 'hote'
        WHERE c.conrelid = 'envoi_boites_acces_imap'::regclass AND c.contype = 'c' AND c.conkey = ARRAY[a.attnum]");
    expect($checks)->toHaveCount(1);
    preg_match_all("/'([^']+)'/", $checks[0]->d, $m);

    return $m[1];
}

test('la base, le PHP, l’openapi et l’écran disent la même liste', function () {
    expect(hrHotesDeLaBase())->toBe(HotesImapBoites::ADMIS_EN_BASE);
    preg_match('/AccesImapBoite:.*?hote: \{ type: string, enum: \[([^\]]+)\]/s', (string) file_get_contents(base_path('openapi/envoi/infrastructure.yaml')), $api);
    expect(explode(', ', $api[1] ?? ''))->toBe(HotesImapBoites::PROPOSES);
    preg_match_all("/\{ hote: '([^']+)', nom: '/", (string) file_get_contents(base_path('../frontend/src/features/envoi/infrastructure/composants/AccesReleveBoite.tsx')), $ecran);
    expect($ecran[1])->toBe(HotesImapBoites::PROPOSES);
});

test('la base accepte chaque nouvel hôte et refuse toute variante', function () {
    [$ws, $b] = hrBoite();
    foreach (HR_NOUVEAUX as $hote) {
        hrInserer($ws, $b, $hote);
    }
    expect(DB::table('envoi_boites_acces_imap')->where('boite_id', $b)->count())->toBe(count(HR_NOUVEAUX));
    foreach (HR_REFUSES as $hote) {
        expect(fn () => hrInserer($ws, $b, $hote))->toThrow(QueryException::class, 'envoi_boites_acces_imap_hote');
    }
});

test('le dépôt pose chaque nouvel hôte, refuse toute variante et un nouvel accès Microsoft', function () {
    [$ws, $b] = hrBoite();
    $depot = new DepotAccesImap;
    foreach (HR_NOUVEAUX as $hote) {
        $depot->poser($ws, $b, $hote, 'releve@societe-a.example.test', 'motdepasse-temoin-zz');
        expect($depot->decrire($ws, $b)['hote'])->toBe($hote);
    }
    foreach ([...HR_REFUSES, 'outlook.office365.com'] as $hote) {
        expect(fn () => $depot->poser($ws, $b, $hote, 'releve@societe-a.example.test', 'motdepasse-temoin-zz'))->toThrow(InvalidArgumentException::class);
    }
    expect(DB::table('envoi_boites_acces_imap')->where('boite_id', $b)->count())->toBe(count(HR_NOUVEAUX));
});

test('migration : rejouée deux fois, une ligne ancienne Microsoft est conservée, down() inerte', function () {
    [$ws, $b] = hrBoite();
    // Retour à la contrainte d'origine (sous son nom par défaut), avec une ligne d'avant.
    DB::statement('ALTER TABLE envoi_boites_acces_imap DROP CONSTRAINT IF EXISTS envoi_boites_acces_imap_hote_liste');
    DB::statement('ALTER TABLE envoi_boites_acces_imap DROP CONSTRAINT IF EXISTS envoi_boites_acces_imap_hote_check');
    DB::statement("ALTER TABLE envoi_boites_acces_imap ADD CONSTRAINT envoi_boites_acces_imap_hote_check
        CHECK (hote IS NULL OR hote IN ('imap.gmail.com', 'imap.mail.yahoo.com', 'imap.orange.fr', 'outlook.office365.com'))");
    hrInserer($ws, $b, 'outlook.office365.com');
    $avant = DB::table('envoi_boites_acces_imap')->get();

    $m = require database_path('migrations/2026_12_27_000892_envoi_boites_hotes_reception.php');
    $m->up();
    $m->up();
    $m->down();

    expect(DB::table('envoi_boites_acces_imap')->get()->all())->toEqual($avant->all());
    expect(hrHotesDeLaBase())->toBe(HotesImapBoites::ADMIS_EN_BASE);
    hrInserer($ws, $b, 'mail.infomaniak.com');
});
