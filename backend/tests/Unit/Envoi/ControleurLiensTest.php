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
