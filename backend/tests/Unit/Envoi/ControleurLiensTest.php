<?php

/*
 * ENV-L5B — contrôle des liens du message FINAL et type de campagne déduit. Fonctions pures, domaines fictifs.
 */

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\TypeCampagne;

const L5B_DOMAINE = 'envoi.example.test';
const L5B_STOP = 'https://app.example.test/desinscription/abc';

function l5bMessage(string $corps): string
{
    return 'List-Unsubscribe: <' . L5B_STOP . ">,\r\n <mailto:a@envoi.example.test>\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($corps . "\r\nSe désinscrire : " . L5B_STOP);
}

function l5bAnalyse(string $corps, TypeCampagne $type = TypeCampagne::ProspectionFroid, int $rang = 1, array $listes = [], array $variables = []): array
{
    return (new ControleurLiens($listes, 'principal.example.test'))->analyser(l5bMessage($corps), L5B_DOMAINE, $type, $rang, $variables);
}

test('ENV-L5B : sans lien (hors désinscription), rien n\'est retenu, même à froid ; un domaine écrit en texte n\'est pas un lien', function () {
    $r = l5bAnalyse('Bonjour, je suis principal.example.test.');
    expect($r['bloquants'])->toBe([])->and($r['forcables'])->toBe([])->and($r['hotes'])->toBe([]);
});

test('ENV-L5B : un lien dans le premier mail à froid est forçable ; à la relance ou chez un client, non retenu', function () {
    $lien = 'Voir https://www.envoi.example.test/offre?a=1&b=2.';
    expect(l5bAnalyse($lien)['forcables'])->toHaveCount(1)
        ->and(l5bAnalyse($lien)['hotes'])->toBe(['www.envoi.example.test'])
        ->and(l5bAnalyse($lien, TypeCampagne::ProspectionFroid, 2)['forcables'])->toBe([])
        ->and(l5bAnalyse($lien, TypeCampagne::Clients)['forcables'])->toBe([]);
});

test('ENV-L5B : hôte hors domaine d\'envoi ou site principal = forçable ; site principal permis chez un client', function () {
    expect(l5bAnalyse('https://ailleurs.example.test/x', TypeCampagne::Relance, 2)['forcables'])->toHaveCount(1)
        ->and(l5bAnalyse('www.principal.example.test', TypeCampagne::Relance, 2)['forcables'])->toHaveCount(1)
        ->and(l5bAnalyse('https://principal.example.test', TypeCampagne::Clients)['forcables'])->toBe([]);
});

test('ENV-L5B : niveau 1 jamais forçable (raccourcisseur, traqueur, hôte listé, adresse IP, variable qui produit un hôte)', function (string $corps, array $variables) {
    expect(l5bAnalyse($corps, TypeCampagne::Clients, 2, ['liste.example.test'], $variables)['bloquants'])->not->toBe([]);
})->with([
    'raccourcisseur' => ['https://bit.ly/x', []],
    'traqueur' => ['https://click.example.test/x', []],
    'hôte listé' => ['https://www.liste.example.test/x', []],
    'adresse IP' => ['https://192.0.2.10/x', []],
    'hôte illisible' => ['https://sanspoint/x', []],
    'variable' => ['Bonjour', ['prenom' => 'www.piege.example.test']],
]);

test('ENV-L5B : plus de deux liens = simple avertissement', function () {
    $r = l5bAnalyse(implode(' ', array_map(fn ($i) => "https://envoi.example.test/{$i}", [1, 2, 3])), TypeCampagne::Relance, 2);
    expect($r['avertissements'])->toHaveCount(1)->and($r['forcables'])->toBe([])->and($r['bloquants'])->toBe([]);
});

test('ENV-L5B : l\'empreinte des hôtes ignore l\'ordre et la casse, change avec l\'ensemble', function () {
    expect(ControleurLiens::empreinteHotes(['B.example.test', 'a.example.test']))->toBe(ControleurLiens::empreinteHotes(['a.example.test', 'b.example.test.']))
        ->and(ControleurLiens::empreinteHotes(['a.example.test']))->not->toBe(ControleurLiens::empreinteHotes(['b.example.test']));
});

test('ENV-L5B type déduit : relance = a répondu ; clients = client ET domaine réservé ; contenu demandé = preuve datée ; sinon froid', function () {
    expect(TypeCampagne::deduire(true, null, false, null))->toBe(TypeCampagne::Relance)
        ->and(TypeCampagne::deduire(false, 'client', true, null))->toBe(TypeCampagne::Clients)
        ->and(TypeCampagne::deduire(false, 'client', false, null))->toBe(TypeCampagne::ProspectionFroid)
        ->and(TypeCampagne::deduire(false, 'prospect', true, new DateTimeImmutable('2026-01-05')))->toBe(TypeCampagne::ContenuDemande)
        ->and(TypeCampagne::deduire(false, null, false, null))->toBe(TypeCampagne::ProspectionFroid);
});

// Type « clients », rang 2 : seul le niveau 1 peut encore bloquer.
function l5bNiveau1(string $corps, array $variables = []): array
{
    return l5bAnalyse($corps, TypeCampagne::Clients, 2, ['Liste.Example.TEST.'], $variables)['bloquants'];
}

test('ENV-L5B : un domaine nu suivi d\'un chemin, « https:/x » et « https:x » sont des liens', function (string $corps, string $hote) {
    $r = l5bAnalyse("Voir {$corps} merci.");
    expect($r['hotes'])->toBe([$hote])->and($r['forcables'])->toContain('Lien dans le premier message à froid.');
})->with([
    'chemin' => ['piege.example/offre', 'piege.example'],
    'barre finale' => ['piege.example/', 'piege.example'],
    'requête' => ['piege.example?c=1', 'piege.example'],
    'port et chemin' => ['piege.example:8443/x', 'piege.example'],
    'antislash' => ['piege.example\\offre', 'piege.example'],
    'accents' => ['piège.example/offre', 'xn--pige-6oa.example'],
    'une seule barre' => ['https:/piege.example/x', 'piege.example'],
    'sans barre' => ['https:piege.example', 'piege.example'],
    'entre parenthèses' => ['(piege.example/offre)', 'piege.example'],
    'point avant le chemin' => ['piege.example./offre', 'piege.example'],
]);

test('ENV-L5B : un domaine nu sans chemin, une adresse e-mail et les écritures courantes restent du texte', function (string $corps) {
    $r = l5bAnalyse($corps);
    expect($r['bloquants'])->toBe([])->and($r['forcables'])->toBe([])->and($r['hotes'])->toBe([]);
})->with([
    'domaine en fin de phrase' => ['Notre domaine est piege.example.'],
    'question' => ['Connaissez-vous piege.example?'],
    'port seul' => ['piege.example:8443'],
    'adresse' => ['Écrire à click.dupont@piege.example, merci.'],
    'adresse à trois parties' => ['Écrire à click.jean.dupont@piege.example, merci.'],
    'note et date' => ['Note 4.5/5 et/ou 12.2026, version 2.5.1.'],
    'protocole nommé' => ['Le protocole https: est chiffré.'],
]);

test('ENV-L5B : niveau 1 même sans « https:// » (raccourcisseur, traqueur, hôte listé même nu, casse de la liste ignorée)', function (string $corps) {
    expect(l5bNiveau1($corps))->not->toBe([])
        ->and(l5bNiveau1('Bonjour', ['prenom' => $corps]))->not->toBe([]);
})->with([
    'raccourcisseur avec chemin' => ['bit.ly/x'],
    'raccourcisseur nu' => ['bit.ly'],
    'raccourcisseur, une barre' => ['https:/bit.ly/x'],
    'raccourcisseur, sans barre' => ['https:bit.ly'],
    'largeur nulle' => ["bit\u{200B}.ly/x"],
    'point idéographique' => ["bit\u{3002}ly"],
    'traqueur nu' => ['sendgrid.net'],
    'nu en fin de phrase' => ['bit.ly.'],
    'hôte listé nu en fin de phrase' => ['liste.example.test.'],
    'préfixe de traqueur nu' => ['click.piege.example'],
    'hôte listé nu' => ['www2.liste.example.test'],
    'hôte listé avec adresse' => ['https://liste.example.test/x'],
]);

test('ENV-L5B : une adresse IP est de niveau 1 sous toutes ses écritures', function (string $corps) {
    expect(l5bNiveau1("Voir {$corps} merci."))->not->toBe([]);
})->with([
    'pointée' => ['https://192.0.2.10/'],
    'trois parties' => ['https://192.0.522/'],
    'deux parties' => ['https://192.522/'],
    'entière' => ['https://3221225994/'],
    'octale' => ['https://0300.0.2.10/'],
    'hexadécimale pointée' => ['https://0xC0.0x00.0x02.0x0A/'],
    'hexadécimale entière' => ['https://0xC000020A/'],
    'point final' => ['https://192.0.2.10./'],
    'encodée' => ['https://%31%39%32.0.2.10/'],
    'pleine chasse' => ['https://１９２.０.２.１０/'],
    'IPv6' => ['https://[2001:db8::1]/'],
    'IPv6 avec IPv4' => ['https://[::ffff:192.0.2.10]/'],
    'sans protocole' => ['192.0.2.10/offre'],
    'nue' => ['192.0.2.10'],
    'nue octale' => ['0300.0.2.10'],
    'nue hexadécimale' => ['0xC0.0x00.0x02.0x0A'],
    'nue courte hexadécimale' => ['0xC0.0x20A/x'],
    'nue IPv6' => ['[2001:db8::1]/x'],
    'www' => ['www.192.0.2.10'],
]);

test('ENV-L5B : les entités HTML sont décodées avant la recherche des liens', function () {
    expect(l5bNiveau1('bit&#46;ly/x'))->not->toBe([])->and(l5bNiveau1('<p>bit&period;ly</p>'))->not->toBe([]);
});
