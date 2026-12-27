<?php

/**
 * Envoi L8-COMPO — compositeur de séquence et expéditeur par espace. Données FICTIVES (`*.example.test`).
 * Aucun réseau, aucun envoi réel : composition seule, FauxServeurEnvoi absent.
 */

use App\Envoi\Message\MessageRefuse;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Prépare un espace complet (identité, domaine, boîte) ; retourne son id. */
function compoEspace(string $nom, string $domaine, bool $identite = true, bool $domaineOk = true, bool $boite = true): string
{
    $ws = F::espace($nom);
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test']]);
    WorkspaceContext::set($ws);
    if ($identite) {
        app(DepotReglages::class)->enregistrerIdentite($ws, [
            'raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
            'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Vos donnees viennent d\'une source publique (article 14 du RGPD).',
        ], 'test');
    }
    if ($domaineOk) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01']);
    }
    if ($boite) {
        DB::table('envoi_boites')->insert([
            'workspace_id' => $ws, 'adresse' => 'contact@' . $domaine, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x',
        ]);
    }

    return $ws;
}

function compoDemande(string $ws, string $expediteur, ?string $inReplyTo = null): DemandeComposition
{
    return new DemandeComposition($ws, 'dest@client.example.test', $expediteur, 'Sujet test', "Bonjour,\nCorps test.", '<abc123@zz-a.example.test>', $inReplyTo, $inReplyTo === null ? [] : [$inReplyTo]);
}

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

test('le message porte les en-têtes de désinscription, l\'entité, l\'adresse postale, l\'article 14 et le Message-ID réservé', function () {
    $ws = compoEspace('zz-compo-a', 'zz-a.example.test');
    $source = app(SourceExpeditionDb::class);
    $composeur = $source->composeurPour($ws);
    expect($composeur)->toBeInstanceOf(ComposeurSequenceMessage::class);

    $brut = $composeur->composer(compoDemande($ws, 'contact@zz-a.example.test', '<prec@zz-a.example.test>'));

    $brut = preg_replace('/\r\n[ \t]+/', ' ', $brut); // en-têtes dépliés (RFC 5322)
    expect($brut)->toContain('List-Unsubscribe: <https://app.example.test/')
        ->and($brut)->toContain('List-Unsubscribe-Post: List-Unsubscribe=One-Click')
        ->and($brut)->toContain('mailto:contact@zz-a.example.test')
        ->and($brut)->toContain("Message-ID: <abc123@zz-a.example.test>\r\n")
        ->and($brut)->toContain('In-Reply-To: <prec@zz-a.example.test>')
        ->and($brut)->toContain('From: ZZ Expediteur <contact@zz-a.example.test>');
    // Corps décodé : mentions légales et article 14 présents (quoted-printable).
    $decode = quoted_printable_decode($brut);
    expect($decode)->toContain('ZZ Expediteur SAS')->and($decode)->toContain('Ville-Test')->and($decode)->toContain('article 14 du RGPD');
    // Aucun suivi d'ouverture : ni pixel, ni image distante.
    expect(strtolower($brut))->not->toContain('<img')->and(strtolower($brut))->not->toContain('pixel');
    // Un seul Message-ID dans l'en-tête.
    expect(substr_count($brut, "\r\nMessage-ID:") + (str_starts_with($brut, 'Message-ID:') ? 1 : 0))->toBe(1);
});

test('espace sans identité, sans domaine ou sans boîte : refus, aucun Sequenceur, aucune injection', function (bool $identite, bool $domaine, bool $boite) {
    $ws = compoEspace('zz-compo-b', 'zz-b.example.test', $identite, $domaine, $boite);
    $faux = new FauxServeurEnvoi;

    expect(fn () => app(SourceExpeditionDb::class)->sequenceurPour($ws, $faux, new LecteurFicheDb))->toThrow(RuntimeException::class)
        ->and($faux->appels)->toBe(0);
})->with([
    'sans identité' => [false, true, true],
    'sans domaine' => [true, false, true],
    'sans boîte' => [true, true, false],
]);

test('la fabrique rend un Sequenceur DISTINCT par espace, chacun avec son expéditeur', function () {
    $a = compoEspace('zz-compo-c1', 'zz-c1.example.test');
    $b = compoEspace('zz-compo-c2', 'zz-c2.example.test');
    $source = app(SourceExpeditionDb::class);
    $faux = new FauxServeurEnvoi;

    $sa = $source->sequenceurPour($a, $faux, new LecteurFicheDb);
    $sb = $source->sequenceurPour($b, $faux, new LecteurFicheDb);
    $sa2 = $source->sequenceurPour($a, $faux, new LecteurFicheDb);

    $expediteur = fn (object $s): string => (new ReflectionProperty($s, 'expedition'))->getValue($s)->expediteur;
    expect($sa)->not->toBe($sb)->and($sa)->not->toBe($sa2)
        ->and($expediteur($sa))->toBe('contact@zz-c1.example.test')
        ->and($expediteur($sb))->toBe('contact@zz-c2.example.test');
});

test('le nom du site qui termine le corps ou la signature ne bloque pas le message au départ', function (string $corps) {
    $ws = compoEspace('zz-compo-site', 'zz-a.example.test');
    $brut = app(SourceExpeditionDb::class)->composeurPour($ws)->composer(new DemandeComposition($ws, 'dest@client.example.test', 'contact@zz-a.example.test', 'Sujet test', $corps, '<abc123@zz-a.example.test>', null, []));
    expect(substr_count(quoted_printable_decode($brut), 'axion-ia.com'))->toBe(2);   // texte et HTML
})->with([
    'signature' => ["Bonjour,\nBien à vous\naxion-ia.com"], 'point final' => ['Je suis chez axion-ia.com.'], 'nom seul' => ['axion-ia.com'], 'au milieu' => ["Je suis chez axion-ia.com\nBonne journée"],
]);

test('le même message avec un lien déguisé vers le site ne se compose pas', function (string $corps) {
    $ws = compoEspace('zz-compo-lien', 'zz-a.example.test');
    app(SourceExpeditionDb::class)->composeurPour($ws)->composer(new DemandeComposition($ws, 'dest@client.example.test', 'contact@zz-a.example.test', 'Sujet test', $corps, '<abc123@zz-a.example.test>', null, []));
})->with([
    'lien' => ['Voir https://axion-ia.com'], 'schéma à la ligne' => ["https://\naxion-ia.com"], 'www espacé' => ['www. axion-ia.com'], 'chemin espacé' => ['axion-ia.com /offre'], 'variable' => ['{{ville|https://}} axion-ia.com'],
])->throws(MessageRefuse::class, 'axion-ia.com');

test('une valeur de la base collée au nom du site ne bloque plus le départ : son repli part, le message reste contrôlé', function (string $corps, string $valeur, string $attendu) {
    $ws = compoEspace('zz-compo-valeur', 'zz-a.example.test');
    $brut = app(SourceExpeditionDb::class)->composeurPour($ws)->composer(new DemandeComposition($ws, 'dest@client.example.test', 'contact@zz-a.example.test', 'Pour {{organisation|vous}}', $corps, '<abc123@zz-a.example.test>', null, [], ['organisation' => $valeur]));
    $decode = quoted_printable_decode($brut);
    // Texte et HTML disent la même chose, et la valeur écartée n'est nulle part, objet compris.
    expect(substr_count($decode, $attendu))->toBe(2)->and($decode)->not->toContain($valeur)->toContain('Subject: Pour vous');
})->with([
    'point' => ['Ici axion-ia.com {{organisation|votre société}}', '.NET Conseil', 'axion-ia.com votre société'], 'dièse' => ['Ici axion-ia.com {{organisation|votre société}}', '#1 Conseil', 'axion-ia.com votre société'],
    'AT' => ['{{organisation|votre société}}, axion-ia.com', 'SARL AT', 'votre société, axion-ia.com'],
]);

test('un domaine d\'envoi long replie l\'en-tête Message-ID : le message se compose quand même, avec le Message-ID réservé', function (int $longueur) {
    $domaine = str_repeat('a', $longueur - strlen('.example.test')) . '.example.test';
    $ws = compoEspace('zz-compo-long', $domaine);
    $reserve = '<0f8b6c2e-1d3a-4b5c-9e7f-2a4b6c8d0e1f@' . $domaine . '>';

    $brut = app(SourceExpeditionDb::class)->composeurPour($ws)
        ->composer(new DemandeComposition($ws, 'dest@client.example.test', 'contact@' . $domaine, 'Sujet test', 'Bonjour.', $reserve, null, []));

    [$tete] = explode("\r\n\r\n", $brut, 2);
    $deplie = preg_replace('/\r\n(?=[ \t])/', '', $tete);
    expect(strlen($domaine))->toBe($longueur)
        ->and($deplie)->toContain("\r\nMessage-ID: {$reserve}\r\n")
        ->and(preg_match_all('/^Message-ID:/mi', $tete))->toBe(1);
    foreach (explode("\r\n", $tete) as $ligne) {
        expect(strlen($ligne))->toBeLessThanOrEqual(998);
    }
})->with([31, 32, 60]);
