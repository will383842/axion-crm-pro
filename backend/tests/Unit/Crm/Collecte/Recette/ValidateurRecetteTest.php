<?php

/**
 * V1-36 — schéma `recette.v2` et validateur. Recettes FICTIVES (exemple.test), jamais un vrai site.
 */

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

function codes(array $recette, bool $clic = false): array
{
    return array_column((new ValidateurRecette)->valider($recette, $clic), 'code');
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
    $ok['decouverte'] = ['mode' => 'api_json', 'depart' => 'https://exemple.test/api/liste?page={n}'];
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
