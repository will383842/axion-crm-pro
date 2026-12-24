<?php

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\PersonnesReunies;
use App\Crm\FileContact\ReglagesFileContact;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V4-15 — une opposition gagne toujours : chaque REGISTRE × chaque CANAL × chaque FICHE où la coordonnée peut se trouver.
 * Données inventées (exemple.test, numéros fictifs).
 *
 * Cases sans objet, car le registre ne sait pas les écrire : `opt_out` et `personnes` ne portent ni domaine ni profil LinkedIn ;
 * un commercial collecté ne porte ni l'un ni l'autre en colonne, seule sa page (`url`) peut en être un.
 */
const V415O_TEL = '+33199000070';
const V415O_MAIL = 'visee@societe-visee.test';
const V415O_DOMAINE = 'societe-visee.test';
const V415O_PROFIL = 'personne-visee';

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC')); // mardi 11:00 à Paris
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function v415oEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'v415o-' . Str::random(8), 'name' => 'Espace V4-15',
        'settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])])]);

    return $id;
}

function v415oFiche(string $ws, array $contact, array $societe = []): int
{
    $cie = DB::table('companies')->insertGetId($societe + ['workspace_id' => $ws, 'denomination' => 'Fictive ' . Str::random(5), 'siren' => (string) random_int(100000000, 999999999), 'legal_form' => '5710']);

    return DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $cie, 'last_name' => 'Fictif' . Str::random(5), 'legal_basis' => 'legitimate_interest_b2b']);
}

/** Une affaire ouverte dont le contact n'a que des coordonnées neutres, sauf celles données. */
function v415oAffaire(string $ws, array $contact = [], array $societe = []): int
{
    $id = v415oFiche($ws, $contact + ['phone' => '+33199000071', 'email' => 'neutre@exemple.test', 'person_key' => 'p-tableau'], $societe);

    return DB::table('deals')->insertGetId(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $id)->value('company_id'), 'primary_contact_id' => $id]);
}

function v415oCommercial(string $ws, array $champs): string
{
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert($champs + ['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => "https://annuaire.exemple.test/{$id}", 'moteur' => 'http']);

    return $id;
}

/** Pose la coordonnée du canal sur la fiche voulue ; rend l'affaire. */
function v415oPoser(string $ws, string $canal, string $lieu, ?string $valeur = null): int
{
    $valeur ??= ['telephone' => V415O_TEL, 'email' => V415O_MAIL, 'domaine' => $lieu === 'entreprise' || $lieu === 'signals' ? 'https://www.' . V415O_DOMAINE . '/contact' : 'autre@' . V415O_DOMAINE,
        'linkedin' => 'https://fr.linkedin.com/in/' . V415O_PROFIL . '/'][$canal];
    $surContact = [['telephone' => 'phone', 'email' => 'email', 'domaine' => 'email', 'linkedin' => 'linkedin_url'][$canal] => $valeur];
    if ($lieu === 'autre fiche' || $lieu === 'corbeille') {
        v415oFiche($ws, $surContact + ['person_key' => 'p-tableau', 'deleted_at' => $lieu === 'corbeille' ? now() : null]);
    } elseif ($lieu === 'commercial') {
        // Relié au contact par l'autre coordonnée : c'est la même personne.
        v415oCommercial($ws, match ($canal) {
            'telephone' => ['telephone' => V415O_TEL, 'email_empreinte' => ListeSuppression::empreinte('neutre@exemple.test')],
            'email' => ['telephone' => '+33199000071', 'email_empreinte' => ListeSuppression::empreinte(V415O_MAIL)],
            'domaine' => ['telephone' => '+33199000071', 'url' => 'https://' . V415O_DOMAINE . '/'],
            default => ['telephone' => '+33199000071', 'url' => 'https://www.linkedin.com/in/' . V415O_PROFIL],
        });
    }

    return v415oAffaire($ws, $lieu === 'contact' ? $surContact : [], match ($lieu) {
        'entreprise' => [['telephone' => 'phone', 'email' => 'email_generic', 'domaine' => 'website', 'linkedin' => 'linkedin_url'][$canal] => $valeur],
        'signals' => ['signals' => json_encode(['contact_channels' => [['telephone' => 'phones', 'email' => 'emails', 'domaine' => 'sites', 'linkedin' => 'linkedin'][$canal] => [$valeur]]])],
        'signals.details' => ['signals' => json_encode(['contact_channels' => ['details' => [$valeur => ['type' => 'generique']]]])],
        default => [],
    });
}

/** Inscrit l'opposition du canal dans le registre voulu. */
function v415oOpposer(string $ws, string $registre, string $canal): void
{
    $empreinte = ListeSuppression::empreinte(V415O_MAIL);
    $page = $canal === 'domaine' ? 'https://' . V415O_DOMAINE . '/' : 'https://www.linkedin.com/in/' . V415O_PROFIL;
    if ($registre === 'opt_out') {
        DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test'] + ($canal === 'telephone' ? ['phone' => V415O_TEL] : ['email_hash' => $empreinte]));
    } elseif ($registre === 'registre de l’espace') {
        match ($canal) {
            'telephone' => (new OppositionParCanal)->inscrireTelephone($ws, V415O_TEL, 'test', 'test'),
            'linkedin' => (new RegistreOppositionLinkedin)->inscrire($ws, V415O_PROFIL, 'essai', 'test', 'manuel'),
            default => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'motif' => 'test', 'source' => 'manuel', 'auteur' => 'test'] + ($canal === 'domaine'
                ? ['portee' => 'domaine', 'empreinte' => RegistreOppositionManuel::empreinte(V415O_DOMAINE), 'valeur' => V415O_DOMAINE]
                : ['portee' => 'adresse', 'empreinte' => $empreinte, 'valeur_chiffree' => 'chiffre-fictif'])),
        };
    } elseif ($registre === 'personnes') {
        DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => 'p-opposee', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b', 'opposition_at' => now()]
            + ($canal === 'telephone' ? ['phone' => '01 99 00 00 70'] : ['email_hash' => $empreinte]));
    } elseif ($registre === 'commerciaux_collectes_oppositions') {
        [$nature, $e] = match ($canal) {
            'telephone' => ['telephone', hash('sha256', V415O_TEL)], 'email' => ['email', $empreinte], default => ['url', hash('sha256', $page)],
        };
        DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => $ws, 'nature' => $nature, 'empreinte' => $e]);
    } else {
        $porte = match ($canal) {
            'telephone' => ['telephone' => V415O_TEL], 'email' => ['email_empreinte' => $empreinte], default => ['url' => $page],
        };
        $id = DB::table('commerciaux_collectes')->where('workspace_id', $ws)->where($porte)->value('id') ?? v415oCommercial($ws, $porte);
        (new OppositionParCanal)->enregistrer($ws, $id, 'appel', 'test');
    }
}

function v415oFile(string $ws): array
{
    return (new FileContact)->construire($ws);
}

/** @return array<string, array{string, string, string}> */
function v415oTableau(): array
{
    $registres = [
        'opt_out' => ['telephone', 'email'],
        'registre de l’espace' => ['telephone', 'email', 'domaine', 'linkedin'],
        'personnes' => ['telephone', 'email'],
        'commerciaux_collectes_oppositions' => ['telephone', 'email', 'domaine', 'linkedin'],
        'canal fermé d’un commercial' => ['telephone', 'email', 'linkedin'],
    ];
    $cas = [];
    foreach ($registres as $registre => $canaux) {
        foreach ($canaux as $canal) {
            foreach (['contact', 'autre fiche', 'corbeille', 'entreprise', 'signals', 'signals.details', 'commercial'] as $lieu) {
                $page = $registre === 'commerciaux_collectes_oppositions' && $canal === 'domaine';
                if (($lieu === 'signals.details' && $canal !== 'email') || ($page && ! in_array($lieu, ['entreprise', 'signals', 'commercial'], true))) {
                    continue; // `details` n'est indexé que par des adresses ; une page n'est pas une adresse e-mail
                }
                $cas["{$registre} × {$canal} × {$lieu}"] = [$registre, $canal, $lieu];
            }
        }
    }

    return $cas;
}

test('une opposition gagne toujours', function (string $registre, string $canal, string $lieu) {
    $ws = v415oEspace();
    // Une page opposée est opposée telle quelle : le site de l'entreprise est alors cette page.
    $valeur = $registre === 'commerciaux_collectes_oppositions' && $canal === 'domaine' && $lieu !== 'commercial' ? 'http://www.' . V415O_DOMAINE : null;
    $affaire = v415oPoser($ws, $canal, $lieu, $valeur);
    expect(v415oFile($ws))->toMatchArray(['proposables' => [$affaire], 'ecartes' => []]); // témoin

    v415oOpposer($ws, $registre, $canal);
    expect(v415oFile($ws))->toMatchArray(['fermeture' => null, 'proposables' => [], 'ecartes' => [$affaire => ['opposition']]]);
})->with(v415oTableau());

test('la même opposition dans un autre espace ne traverse pas', function (string $registre, string $canal, string $lieu) {
    $ws = v415oEspace();
    $affaire = v415oPoser($ws, $canal, $lieu);
    v415oOpposer(v415oEspace(), $registre, $canal);

    expect(v415oFile($ws)['proposables'])->toBe([$affaire]);
})->with(array_filter(v415oTableau(), fn (array $c): bool => $c[0] !== 'opt_out' && in_array($c[2], ['contact', 'signals', 'commercial'], true))); // `opt_out` est commun à tous

test('quelle que soit l’écriture de la coordonnée', function (string $canal, string $valeur, string $lieu) {
    $ws = v415oEspace();
    $affaire = v415oPoser($ws, $canal, $lieu, $valeur);
    v415oOpposer($ws, 'registre de l’espace', $canal);

    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([
    'numéro national' => ['telephone', '01 99 00 00 70'], 'numéro à zéro facultatif' => ['telephone', '+33 (0)1.99.00.00.70'], 'numéro à deux zéros' => ['telephone', '0033199000070'],
    'deux numéros' => ['telephone', '01 99 00 00 71 / 01 99 00 00 70'], 'adresse en majuscules' => ['email', 'Visee@Societe-Visee.TEST'], 'adresse avec alias' => ['email', 'visee+devis@societe-visee.test'],
    'deux adresses' => ['email', 'neutre@exemple.test ; visee@societe-visee.test'], 'profil avec paramètres' => ['linkedin', 'linkedin.com/in/Personne-Visee?trk=public'], 'profil nu' => ['linkedin', 'personne-visee'],
])->with(['contact', 'autre fiche', 'entreprise', 'signals']);

test('outre-mer et étranger : l’opposition dans opt_out est vue sous toutes ses écritures', function (string $opposee, string $portee, string $lieu) {
    $ws = v415oEspace();
    $affaire = v415oPoser($ws, 'telephone', $lieu, $portee);
    expect(v415oFile($ws)['proposables'])->toBe([$affaire]); // témoin
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => $opposee]);

    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([['0692000070', '+262692000070'], ['+262692000070', '06 92 00 00 70'], ['00262692000070', '0692000070'], ['+33692000070', '+262692000070'], ['003220000070', '+32 2 000 00 70']])
    ->with(['contact', 'autre fiche', 'entreprise', 'signals']);

test('valeur illisible, où qu’elle soit : la personne n’est pas proposée', function (string $canal, string $valeur, string $lieu) {
    $ws = v415oEspace();
    $affaire = v415oPoser($ws, $canal, $lieu, $valeur);

    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([['telephone', 'voir accueil'], ['telephone', '01 99 00'], ['email', 'voir le site'], ['email', 'nom chez exemple'], ['linkedin', 'https://exemple.test/profil']])
    ->with(['contact', 'autre fiche', 'entreprise', 'signals']);

test('coordonnées relevées d’une forme inattendue, ou site illisible : affaire écartée', function (array $societe) {
    $ws = v415oEspace();
    $affaire = v415oAffaire($ws, [], $societe);

    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([
    'liste nue' => [['signals' => '{"contact_channels":["01 99 00 00 70"]}']],
    'texte au lieu d’une liste' => [['signals' => '{"contact_channels":{"phones":"01 99 00 00 70"}}']],
    'objet dans la liste' => [['signals' => '{"contact_channels":{"phones":[{"n":1}]}}']],
    'site illisible' => [['website' => 'site en travaux']],
]);

test('coordonnées relevées vides ou nulles : rien n’est écarté', function (string $signals) {
    $ws = v415oEspace();
    $affaire = v415oAffaire($ws, [], ['signals' => $signals, 'linkedin_url' => 'https://www.linkedin.com/company/fictive']);

    expect(v415oFile($ws)['proposables'])->toBe([$affaire]);
})->with(['{}', '{"contact_channels":null}', '{"contact_channels":{"phones":[],"emails":null,"details":{}}}']);

test('plusieurs numéros dans un champ, quel que soit le séparateur : chacun relie la personne', function (string $champ, string $second) {
    $ws = v415oEspace();
    // Le refus ne se lit que par le numéro commun : l'illisibilité du champ ne suffit pas à l'expliquer.
    $contact = v415oFiche($ws, ['phone' => $champ]);
    DB::table('deals')->insert(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $contact)->value('company_id'), 'primary_contact_id' => $contact, 'status' => 'lost',
        'derniere_tentative_resultat' => 'refus', 'derniere_tentative_le' => '2026-01-01']);
    $affaire = v415oAffaire($ws, ['phone' => $second]);

    expect(v415oFile($ws)['ecartes'][$affaire] ?? [])->toContain('refus');
})->with([
    'tiret' => ['01 99 00 00 71-01 99 00 00 70'], 'tiret long' => ['01 99 00 00 71 – 01 99 00 00 70'], 'espace' => ['01 99 00 00 71 01 99 00 00 70'], 'espace, sans autre espace' => ['0199000071 0199000070'],
    'retour à la ligne' => ["01 99 00 00 71\n01 99 00 00 70"], 'collés' => ['01990000710199000070'], 'points' => ['01.99.00.00.71.01.99.00.00.70'], 'internationaux' => ['+33 1 99 00 00 71 +33 1 99 00 00 70'],
    'deux zéros' => ['0033199000071 0033199000070'], 'indicatif sans plus' => ['33199000071 33199000070'], 'texte' => ['Tel 01 99 00 00 71 ou 01 99 00 00 70 (soir)'], 'étranger puis français' => ['+32 2 000 00 71 01 99 00 00 70 / 01 99 00 00 71'],
])->with(['+33199000070', '01 99 00 00 71']);

test('fiche écartée sans affaire, numéro mêlé à d’autres chiffres : elle est retrouvée', function (string $champ) {
    $ws = v415oEspace();
    v415oFiche($ws, ['phone' => $champ, 'metadata' => '{"motif":"demande_effacement"}', 'deleted_at' => now()]);
    $affaire = v415oAffaire($ws, ['phone' => V415O_TEL]);

    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with(['01 99 00 00 70 12', '33 1 99 00 00 70 12', '33 1 99 00 00 70', '0199000079 0199000070', "01 99 00 00 79\n01 99 00 00 70", 'Tel 0199000070']);

test('un numéro suivi d’un poste, ou étrangers accolés : le numéro est retrouvé', function (string $champ, array $attendus) {
    expect(PersonnesReunies::numeros($champ))->toBe($attendus);
})->with([
    ['01 99 00 00 70 12', ['+33199000070']], ['+32 2 000 00 70 +32 2 000 00 71', ['+3220000070', '+3220000071']], ['0032 2 000 00 70 0032 2 000 00 71', ['+3220000070', '+3220000071']],
    ['0692 00 00 70 0199000071', ['+262692000070', '+33199000071']], ['+262 692 00 00 70 - +33 1 99 00 00 71', ['+262692000070', '+33199000071']], ['voir accueil', []], ['', []],
]);

test('même profil LinkedIn, sans autre clé commune : le refus suit la personne', function (string $lien) {
    $ws = v415oEspace();
    $contact = v415oFiche($ws, ['phone' => '+33199000072', 'linkedin_url' => $lien]);
    DB::table('deals')->insert(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $contact)->value('company_id'), 'primary_contact_id' => $contact, 'status' => 'lost',
        'derniere_tentative_resultat' => 'refus', 'derniere_tentative_le' => '2026-01-01']);
    $affaire = v415oAffaire($ws, ['linkedin_url' => 'https://www.linkedin.com/in/élodie-fictive']);

    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['refus']]);
})->with(['https://fr.linkedin.com/in/%C3%A9lodie-fictive/', 'linkedin.com/in/Élodie-Fictive?x=1', 'élodie-fictive']);

test('commercial opposé puis effacé, ancien numéro ou fiche fusionnée : l’opposition suit toujours', function (Closure $preparer) {
    $ws = v415oEspace();
    $affaire = v415oAffaire($ws);
    $opposer = $preparer($ws);
    expect(v415oFile($ws)['proposables'])->toBe([$affaire]); // témoin

    $opposer();
    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([
    'opposé, relié par son adresse' => [function (string $ws) {
        $id = v415oCommercial($ws, ['email_empreinte' => ListeSuppression::empreinte('neutre@exemple.test')]);

        return fn () => DB::table('commerciaux_collectes')->where('id', $id)->update(['oppose_le' => now()]);
    }],
    'effacé, coordonnées vidées' => [function (string $ws) {
        $id = v415oCommercial($ws, ['email_empreinte' => ListeSuppression::empreinte('neutre@exemple.test')]);

        return fn () => DB::table('commerciaux_collectes')->where('id', $id)->update(['efface_le' => now(), 'email_empreinte' => null]);
    }],
    'canal fermé, ancien numéro' => [function (string $ws) {
        $id = v415oCommercial($ws, ['telephone' => '+33199000071']);
        DB::table('commerciaux_collectes')->where('id', $id)->update(['telephone' => '+33199000079']);

        return fn () => (new OppositionParCanal)->enregistrer($ws, $id, 'sms', 'test');
    }],
    'canal fermé sur la fiche gardée' => [function (string $ws) {
        $garde = v415oCommercial($ws, ['telephone' => '+33199000079']);
        v415oCommercial($ws, ['telephone' => '+33199000071', 'fusionnee_dans' => $garde]);

        return fn () => (new OppositionParCanal)->enregistrer($ws, $garde, 'email', 'test');
    }],
    'fiche gardée opposée, sans coordonnée' => [function (string $ws) {
        $garde = v415oCommercial($ws, []);
        v415oCommercial($ws, ['telephone' => '+33199000071', 'fusionnee_dans' => $garde]);

        return fn () => DB::table('commerciaux_collectes')->where('id', $garde)->update(['oppose_le' => now()]);
    }],
    'canal fermé sur le doublon' => [function (string $ws) {
        $garde = v415oCommercial($ws, ['telephone' => '+33199000071']);
        $doublon = v415oCommercial($ws, ['telephone' => '+33199000079', 'fusionnee_dans' => $garde]);

        return fn () => (new OppositionParCanal)->enregistrer($ws, $doublon, 'appel', 'test');
    }],
]);

test('personne dont il ne reste que l’empreinte d’adresse : l’opposition à cette adresse la suit', function (string $table, array $ligne) {
    $ws = v415oEspace();
    $affaire = v415oAffaire($ws);
    DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => 'p-tableau', 'email_hash' => ListeSuppression::empreinte(V415O_MAIL), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']);
    expect(v415oFile($ws)['proposables'])->toBe([$affaire]); // témoin

    if ($table === 'envoi_oppositions') {
        $ligne['lien_id'] = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => $ligne['empreinte_adresse'], 'portee' => 'business']);
    }
    DB::table($table)->insert($ligne + ($table === 'opt_out' || $table === 'email_suppressions' ? [] : ['workspace_id' => $ws]));
    expect(v415oFile($ws)['ecartes'])->toBe([$affaire => ['opposition']]);
})->with([
    'opt_out' => ['opt_out', ['scope' => 'business', 'source' => 'test', 'email_hash' => hash('sha256', V415O_MAIL)]],
    'opt_out, autre portée' => ['opt_out', ['scope' => 'vivier', 'source' => 'test', 'email_hash' => hash('sha256', V415O_MAIL)]],
    'liste de suppression' => ['email_suppressions', ['scope' => 'business', 'reason' => 'manual', 'source' => 'test', 'email_hash' => hash('sha256', V415O_MAIL)]],
    'registre de l’espace' => ['envoi_oppositions_registre', ['portee' => 'adresse', 'empreinte' => hash('sha256', V415O_MAIL), 'valeur_chiffree' => 'chiffre-fictif', 'motif' => 'test', 'source' => 'manuel', 'auteur' => 'test']],
    'désinscription' => ['envoi_oppositions', ['empreinte_adresse' => hash('sha256', V415O_MAIL), 'canal' => 'one_click']],
    'commerciaux' => ['commerciaux_collectes_oppositions', ['nature' => 'email', 'empreinte' => hash('sha256', V415O_MAIL)]],
]);

test('l’entreprise d’une autre fiche de la personne compte aussi, même à la corbeille ; celle d’un inconnu, non', function (array $societe, string $cle, bool $ecartee) {
    $ws = v415oEspace();
    v415oFiche($ws, ['person_key' => $cle, 'email' => 'ailleurs@exemple.test'], $societe);
    $affaire = v415oAffaire($ws);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => V415O_TEL]);

    expect(v415oFile($ws)['proposables'])->toBe($ecartee ? [] : [$affaire]);
})->with([
    'même personne' => [['phone' => V415O_TEL], 'p-tableau', true],
    'entreprise à la corbeille' => [['phone' => V415O_TEL, 'deleted_at' => '2026-01-01'], 'p-tableau', true],
    'inconnu' => [['phone' => V415O_TEL], 'p-inconnue', false],
]);

test('demande RGPD en cours à l’adresse : la personne n’est pas proposée', function (string $statut, bool $ecartee) {
    $ws = v415oEspace();
    $affaire = v415oAffaire($ws);
    DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'erasure', 'status' => $statut, 'subject_email' => 'Neutre@exemple.test']);

    expect(v415oFile($ws)['proposables'])->toBe($ecartee ? [] : [$affaire]);
})->with([['pending', true], ['processing', true], ['rejected', false]]);

test('registre illisible : fermé, rien n’est proposé', function (string $table, string $colonne) {
    $ws = v415oEspace();
    v415oAffaire($ws, ['linkedin_url' => 'https://www.linkedin.com/in/fictive-un']);
    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$colonne} TO illisible");

    expect(v415oFile($ws))->toBe(['fermeture' => 'illisible', 'proposables' => [], 'ecartes' => []]);
})->with([['commerciaux_collectes_oppositions', 'empreinte'], ['envoi_oppositions_linkedin', 'empreinte'], ['companies', 'signals'], ['commerciaux_collectes', 'email_empreinte']]);

test('un rebond ferme l’ADRESSE, pas la personne ni l’entreprise : l’affaire reste à appeler ; un refus l’écarte', function (string $motif, bool $libre, string $lieu) {
    $ws = v415oEspace();
    if ($lieu === 'empreinte seule') {
        $affaire = v415oAffaire($ws);
        DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => 'p-tableau', 'email_hash' => ListeSuppression::empreinte(V415O_MAIL), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']);
    } else {
        $affaire = v415oPoser($ws, 'email', $lieu);
    }
    ListeSuppression::inscrire(V415O_MAIL, $motif, 'test');

    expect(v415oFile($ws)['proposables'])->toBe($libre ? [$affaire] : []);
})->with([
    'rebond dur' => [ListeSuppression::REBOND_DUR, true],
    'rebonds temporaires répétés' => [ListeSuppression::REBOND_TEMPORAIRE, true],
    'syntaxe invalide' => [ListeSuppression::SYNTAXE_INVALIDE, true],
    'plainte' => [ListeSuppression::PLAINTE, false],
    'décision humaine' => [ListeSuppression::MANUEL, false],
])->with(['contact', 'entreprise', 'empreinte seule']);
