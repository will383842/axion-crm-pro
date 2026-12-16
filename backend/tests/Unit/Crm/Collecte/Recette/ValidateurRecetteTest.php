<?php

// V1-36 — validateur `recette.v2` : recettes FICTIVES (exemple.test), jamais un vrai site.

use App\Crm\Collecte\Recette\ValidateurRecette;

function recetteFictive(array $surcharge = []): array
{
    return array_replace_recursive([
        'format' => 'recette.v2',
        'site' => 'exemple.test',
        'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml', 'filtre_url' => '^/conseiller/[a-z0-9-]+$'],
        'fiche' => ['champs' => [
            'nom' => [['jsonld' => 'familyName'], ['css' => 'h1 .nom']],
            'telephone' => [['attr' => "a[href^='tel:']@href"], ['regex' => '0[1-9](?:[ .-]?\d{2}){4}']],
            'email' => [['attr' => "a[href^='mailto:']@href"], ['decodeur' => 'at_texte', 'css' => '.contact']],
        ]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ], $surcharge);
}

/** Remplace la liste d'extracteurs d'un champ (array_replace_recursive la fusionnerait index par index). */
function avecChamp(string $champ, array $liste): array
{
    $r = recetteFictive();
    $r['fiche']['champs'][$champ] = $liste;

    return $r;
}

function codes(array $recette, bool $clic = false, string $domaine = 'exemple.test'): array
{
    return array_column((new ValidateurRecette)->valider($recette, $domaine, $clic), 'code');
}

test('une recette fictive complète est valide', function () {
    expect(codes(recetteFictive()))->toBe([]);
});

test('regex piégée (imbriquée, qui se recoupe, trop longue, cassée) → 422', function () {
    foreach (['(a+)+$' => 'regex_dangereuse', '(a|aa)+$' => 'regex_dangereuse', '(a|aa)+b' => 'regex_dangereuse',
        str_repeat('a', 201) => 'regex_trop_longue', '(abc' => 'regex_invalide'] as $motif => $code) {
        expect(codes(avecChamp('nom', [['regex' => (string) $motif]])))->toContain($code);
    }
});

test('action inconnue → 422, même avec navigateur et clic autorisé', function () {
    $r = recetteFictive(['moteur' => 'navigateur', 'fiche' => ['etapes' => [['action' => 'executer_script', 'selecteur' => 'body']]]]);
    expect(codes($r, true))->toContain('action_inconnue');
});

test('étape « clic » : 422 sans clic_autorise du site ; permise si le site l’autorise et le moteur est navigateur', function () {
    $etapes = [['action' => 'cliquer', 'selecteur' => 'button.voir-numero', 'si_present' => true], ['action' => 'attendre', 'selecteur' => "a[href^='tel:']", 'max_ms' => 4000]];
    $nav = recetteFictive(['moteur' => 'navigateur', 'fiche' => ['etapes' => $etapes]]);
    expect(codes($nav, false))->toContain('clic_non_autorise')->and(codes($nav, true))->toBe([]);
    expect(codes(recetteFictive(['fiche' => ['etapes' => $etapes]]), true))->toContain('moteur_http_sans_action');
});

test('URL hors du domaine du site refusée (départ, modèle, identifiants, IP, lien noyé)', function () {
    foreach ([
        ['decouverte' => ['depart' => 'https://autre.test/sitemap.xml']],
        ['decouverte' => ['depart' => 'https://exemple.test.autre.test/s.xml']],
        ['decouverte' => ['depart' => 'https://exemple.test@autre.test/x']],
        ['decouverte' => ['depart' => '//autre.test/x']],
        ['decouverte' => ['depart' => 'https://127.0.0.1/x']],
        ['decouverte' => ['mode' => 'pagination', 'pagination' => ['modele' => 'https://autre.test/p?page={n}', 'max_pages' => 10]]],
    ] as $surcharge) {
        expect(codes(recetteFictive($surcharge)))->toContain('url_hors_domaine');
    }
    expect(codes(recetteFictive(['decouverte' => ['depart' => 'https://www.exemple.test/s.xml']])))->toBe([]);
});

test('api_json : modèle d’URL dans le domaine et chemins JSON simples', function () {
    $ok = avecChamp('nom', [['api_json' => 'data.0.nom']]);
    $ok['decouverte'] = ['mode' => 'api_json', 'depart' => 'https://exemple.test/api/liste?page={n}', 'pagination' => ['max_pages' => 10]];
    expect(codes($ok))->toBe([])->and(codes(avecChamp('nom', [['api_json' => 'data[0]; drop']])))->toContain('chemin_json_invalide');
});

test('décodeur, extracteur ou champ hors liste fermée, CSS invalide → 422', function () {
    expect(codes(avecChamp('email', [['decodeur' => 'eval_js', 'css' => '.c']])))->toContain('decodeur_inconnu')
        ->and(codes(avecChamp('nom', [['xpath_libre' => '//a']])))->toContain('extracteur_inconnu')
        ->and(codes(avecChamp('mot_de_passe', [['css' => 'x']])))->toContain('champ_inconnu')
        ->and(codes(avecChamp('nom', [['css' => 'div[[']])))->toContain('css_invalide');
});

test('nom obligatoire ; téléphone OU e-mail exigé', function () {
    $sans = recetteFictive();
    unset($sans['fiche']['champs']['telephone'], $sans['fiche']['champs']['email']);
    $sansNom = recetteFictive();
    unset($sansNom['fiche']['champs']['nom']);
    expect(codes($sans))->toContain('contact_manquant')->and(codes($sansNom))->toContain('nom_manquant');
});

test('format, moteur et clés inconnues refusés ; replis bornés à 8 par champ', function () {
    $r = recetteFictive(['format' => 'recette.v1', 'moteur' => 'script']);
    $r['commande'] = 'rm -rf /';
    expect(codes($r))->toContain('format_inconnu')->and(codes($r))->toContain('moteur_inconnu')->and(codes($r))->toContain('cle_inconnue');
    expect(codes(avecChamp('nom', array_fill(0, 9, ['css' => 'h1']))))->toContain('trop_d_extracteurs');
});

test('URL que les clients HTTP liraient autrement que nous → url_hors_domaine', function () {
    foreach ([
        'https://autre.test\\.exemple.test/x',
        'https://autre.test%2f.exemple.test/',
        'https://exemple.test;@autre.test/',
        'https://exemple.test:@autre.test/',
        "https://autre.test\t.exemple.test/",
        'HTTPS://EXEMPLE.TEST/x',
        'https://Exemple.test/x',
    ] as $url) {
        expect(codes(recetteFictive(['decouverte' => ['depart' => $url]])))->toContain('url_hors_domaine');
    }
    foreach (['https:autre.test', '\\\\autre.test', '/\\autre.test'] as $noyee) {
        expect(codes(avecChamp('nom', [['css' => $noyee]])))->toContain('url_hors_domaine');
    }
});

test('le domaine enregistré fait foi : autre site, adresse déguisée ou nom interne refusés', function () {
    expect(codes(recetteFictive(), false, 'autre.test'))->toContain('site_different');
    foreach (['0x7f.1', 'metadata.google.internal', 'localhost'] as $domaine) {
        expect(codes(recetteFictive(['site' => $domaine]), false, $domaine))->toContain('site_invalide');
    }
});

test('modèle de pagination mal typé → erreur, jamais d’exception', function () {
    set_error_handler(function (int $niveau, string $message): bool {
        if ((error_reporting() & $niveau) === 0) {
            return false;
        }
        throw new ErrorException($message);
    });
    try {
        foreach ([['a'], ['a' => 1], new stdClass, 12] as $modele) {
            $r = recetteFictive();
            $r['decouverte'] = ['mode' => 'pagination', 'pagination' => ['modele' => $modele, 'max_pages' => 10]];
            expect(codes($r))->toContain('modele_sans_numero');
        }
    } finally {
        restore_error_handler();
    }
});

test('contrôle et classement fermés ; recette trop grosse refusée', function () {
    $avec = function (string $cle, mixed $valeur): array {
        $r = recetteFictive();
        $r[$cle] = $valeur;

        return codes($r);
    };
    expect($avec('controle', ['champs_attendus' => ['nom'], 'commande' => 'x']))->toContain('cle_inconnue')
        ->and($avec('controle', 'x'))->toContain('controle_invalide')
        ->and($avec('controle', ['champs_attendus' => ['mot_de_passe']]))->toContain('champs_attendus_invalides')
        ->and($avec('controle', ['champs_attendus' => ['ville']]))->toContain('champs_attendus_invalides')
        ->and($avec('classement', ['secteur' => 'immobilier']))->toBe([])
        ->and($avec('classement', ['perso' => 'x']))->toContain('cle_inconnue')
        ->and($avec('classement', ['secteur' => 'inconnu']))->toContain('secteur_inconnu')
        ->and($avec('classement', ['cible' => 'b2c']))->toBe([])
        ->and(codes(avecChamp('nom', array_fill(0, 8, ['css' => str_repeat('a', 5000)]))))->toContain('recette_trop_grosse');
});

test('classement : cible = liste fermée stricte, réseau = texte non vide de 120 caractères au plus', function () {
    $avec = function (array $classement): array {
        $r = recetteFictive();
        $r['classement'] = $classement;

        return codes($r);
    };
    foreach (['b2b', 'b2c', 'mixte', 'inconnue'] as $cible) {
        expect($avec(['cible' => $cible]))->toBe([]);
    }
    foreach (['reseau', 'B2C', ['b2c'], null, 1] as $cible) {
        expect($avec(['cible' => $cible]))->toContain('cible_inconnue');
    }
    expect($avec(['secteur' => 'immobilier', 'cible' => 'b2c', 'reseau' => 'Reseau Exemple']))->toBe([])
        ->and($avec(['reseau' => str_repeat('a', 120)]))->toBe([]);
    foreach (['', '   ', str_repeat('a', 121), ['x']] as $reseau) {
        expect($avec(['reseau' => $reseau]))->toContain('reseau_invalide');
    }
});

test('étapes bornées : 10 au plus, max obligatoire sur les répétitions, si_present booléen', function () {
    $avec = fn (array $etapes): array => codes(recetteFictive(['moteur' => 'navigateur', 'fiche' => ['etapes' => $etapes]]), true);
    $attendre = ['action' => 'attendre', 'selecteur' => 'body'];
    expect($avec(array_fill(0, 11, $attendre)))->toContain('trop_d_etapes')
        ->and($avec([['action' => 'cliquer_tant_que', 'selecteur' => 'body']]))->toContain('max_obligatoire')
        ->and($avec([['action' => 'defiler_tant_que', 'selecteur' => 'body']]))->toContain('max_obligatoire')
        ->and($avec([$attendre + ['si_present' => []]]))->toContain('booleen_attendu');
});

test('{n} : api_json exige max_pages ; interdit ailleurs que dans le modèle', function () {
    $r = recetteFictive();
    $r['decouverte'] = ['mode' => 'api_json', 'depart' => 'https://exemple.test/api?page={n}'];
    expect(codes($r))->toContain('numero_interdit')
        ->and(codes(recetteFictive(['decouverte' => ['depart' => 'https://exemple.test/s{n}.xml']])))->toContain('numero_interdit');
});

test('regex saines acceptées ; recouvrements refusés', function () {
    foreach (['^/conseiller/([a-z0-9]+-)*[a-z0-9]+$', 'a\~b'] as $motif) {
        expect(codes(avecChamp('nom', [['regex' => $motif]])))->toBe([]);
    }
    foreach (['(b|bb)+$', '(a+)+$', '(a|aa)+$'] as $motif) {
        expect(codes(avecChamp('nom', [['regex' => $motif]])))->toContain('regex_dangereuse');
    }
});

test('decouverte.pagination refusée (cle_inconnue) hors des modes pagination et api_json', function () {
    foreach (['sitemap', 'listes'] as $mode) {
        $r = recetteFictive();
        $r['decouverte'] = ['mode' => $mode, 'depart' => 'https://exemple.test/liste', 'pagination' => ['modele' => 'https://autre.test/p?page={n}', 'max_pages' => 10]];
        expect(codes($r))->toContain('cle_inconnue');
    }
    $ok = recetteFictive();
    $ok['decouverte'] = ['mode' => 'pagination', 'pagination' => ['modele' => 'https://exemple.test/p?page={n}', 'max_pages' => 10]];
    expect(codes($ok))->toBe([]);
});

test('plus de 12 regex dans une recette (filtre_url compris) → trop_de_regex ; 12 passent', function () {
    $regex = fn (int $n) => array_map(fn ($i) => ['regex' => "x{$i}y"], range(1, $n));
    // La recette fictive compte déjà 2 regex (filtre_url + téléphone) : 10 de plus = 12 pile.
    expect(codes(avecChamp('nom', $regex(10))))->not->toContain('trop_de_regex')
        ->and(codes(avecChamp('nom', $regex(11))))->toContain('trop_de_regex');
});

test('attr : un retour à la ligne final est refusé (modificateur D)', function () {
    expect(codes(avecChamp('nom', [['attr' => "a@href\n"]])))->toContain('attr_invalide')
        ->and(codes(avecChamp('nom', [['attr' => 'a@href']])))->toBe([]);
});
