<?php

use App\Crm\Ingest\RapprochementApporteur as R;

/*
 * MC-02 — règles pures du rapprochement anti-doublon d'un contact transmis (plan 14 §4). Aucune base.
 * Données inventées : domaines exemple.test, SIREN de test valides (clé de Luhn).
 */

const RA_SIREN = '732829320';
const RA_SIREN_B = '552100554';

function raSiret(string $siren, string $nic = '0001'): string
{
    for ($c = 0; $c <= 9; $c++) {
        $s = $siren . $nic . $c;
        if (R::chiffresLuhn($s, 14) !== null) {
            return $s;
        }
    }
    throw new LogicException('pas de clé');
}

function raEntrante(array $plus = []): array
{
    return $plus + ['siren' => null, 'siret' => null, 'denomination' => 'Boulangerie Exemple', 'code_postal' => '75000',
        'ville' => 'Paris', 'site_web' => null, 'telephone' => null, 'est_media' => false, 'personne' => null];
}

function raFiche(int $id, array $plus = []): array
{
    return $plus + ['entite' => 'entreprise', 'id' => $id, 'siren' => null, 'siret' => null, 'nom' => 'Autre Nom', 'code_postal' => '33000',
        'ville' => 'Bordeaux', 'site_web' => null, 'telephone' => null, 'a_la_corbeille' => false, 'protegee' => false];
}

function raContact(int $id, int $ent, array $plus = []): array
{
    return $plus + ['id' => $id, 'entreprise_id' => $ent, 'prenom' => 'Zoe', 'nom' => 'Martin', 'email' => null, 'telephone' => null, 'a_la_corbeille' => false];
}

test('Luhn : un SIREN ou SIRET faux est ignoré, jamais deviné', function () {
    expect(R::chiffresLuhn(RA_SIREN, 9))->toBe(RA_SIREN)
        ->and(R::chiffresLuhn('732 829 320', 9))->toBe(RA_SIREN)
        ->and(R::chiffresLuhn('732829321', 9))->toBeNull()
        ->and(R::chiffresLuhn('73282932', 9))->toBeNull()
        ->and(R::chiffresLuhn(raSiret(RA_SIREN), 14))->not->toBeNull();
    $r = R::evaluer(raEntrante(['siren' => '732829321']), [raFiche(1, ['siren' => '732829321'])]);
    expect($r['action_proposee'])->toBe('creer');
});

test('rang 1 : SIRET exact = certain, mettre_a_jour, créer désactivé', function () {
    $siret = raSiret(RA_SIREN);
    $r = R::evaluer(raEntrante(['siret' => $siret]), [raFiche(7, ['siret' => $siret]), raFiche(8)]);
    expect($r['action_proposee'])->toBe('mettre_a_jour')->and($r['statut'])->toBe('a_valider')
        ->and($r['candidats'][0]['motif'])->toBe(R::MEME_SIRET)->and($r['candidats'][0]['force'])->toBe('certain')
        ->and($r['creer_autorise'])->toBeFalse();
});

test('rang 2 : SIREN exact = certain, et il écrase les rangs suivants', function () {
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN, 'denomination' => 'Boulangerie Exemple']), [
        raFiche(1, ['siren' => RA_SIREN, 'nom' => 'Tout Autre', 'code_postal' => '1']),
        raFiche(2, ['nom' => 'Boulangerie Exemple', 'code_postal' => '75000']),
    ]);
    expect($r['candidats'])->toHaveCount(1)->and($r['candidats'][0]['motif'])->toBe(R::MEME_SIREN)->and($r['action_proposee'])->toBe('mettre_a_jour');
});

test('deux candidats certains : a_arbitrer, créer désactivé', function () {
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN]), [raFiche(1, ['siren' => RA_SIREN]), raFiche(2, ['siret' => raSiret(RA_SIREN)])]);
    expect($r['action_proposee'])->toBe('a_arbitrer')->and($r['statut'])->toBe('a_arbitrer')->and($r['creer_autorise'])->toBeFalse();
});

test('rang 3 : domaine du site = probable 0,90 ; messagerie grand public et domaine partagé ignorés', function () {
    $f = [raFiche(1, ['site_web' => 'https://www.exemple.test/contact'])];
    $r = R::evaluer(raEntrante(['denomination' => 'Zzz', 'site_web' => 'http://exemple.test']), $f);
    expect($r['candidats'][0]['motif'])->toBe(R::MEME_DOMAINE)->and($r['candidats'][0]['score'])->toBe(0.90)->and($r['action_proposee'])->toBe('a_arbitrer')
        ->and($r['creer_autorise'])->toBeTrue();
    expect(R::evaluer(raEntrante(['denomination' => 'Zzz', 'site_web' => 'http://exemple.test']), $f, [], false, ['exemple.test'])['action_proposee'])->toBe('creer');
    expect(R::evaluer(raEntrante(['denomination' => 'Zzz', 'site_web' => 'gmail.com']), [raFiche(1, ['site_web' => 'gmail.com'])])['action_proposee'])->toBe('creer');
});

test('rang 4 : téléphone porté par une seule entreprise ; deux porteurs = rien', function () {
    $un = [raFiche(1, ['telephone' => '01 23 45 67 89']), raFiche(2)];
    $r = R::evaluer(raEntrante(['denomination' => 'Zzz', 'telephone' => '+33 1 23 45 67 89']), $un);
    expect($r['candidats'][0]['motif'])->toBe(R::MEME_TELEPHONE)->and($r['candidats'][0]['score'])->toBe(0.85);
    $deux = [raFiche(1, ['telephone' => '0123456789']), raFiche(2, ['telephone' => '0123456789'])];
    expect(R::evaluer(raEntrante(['denomination' => 'Zzz', 'telephone' => '0123456789']), $deux)['action_proposee'])->toBe('creer');
});

test('rangs 5 et 6 : nom + ville en trigramme ; même nom dans une autre ville ne rapproche pas', function () {
    $fort = R::evaluer(raEntrante(), [raFiche(1, ['nom' => 'Boulangerie Éxemple', 'code_postal' => '75000', 'ville' => 'Paris'])]);
    expect($fort['candidats'][0]['motif'])->toBe(R::NOM_VILLE_FORT)->and($fort['action_proposee'])->toBe('a_arbitrer');
    $proche = R::evaluer(raEntrante(), [raFiche(1, ['nom' => 'Boulangerie Exemples Pere', 'ville' => 'PARIS'])]);
    expect($proche['candidats'][0]['motif'])->toBe(R::NOM_VILLE_PROCHE)->and($proche['candidats'][0]['force'])->toBe('possible');
    expect(R::evaluer(raEntrante(), [raFiche(1, ['nom' => 'Boulangerie Exemple'])])['action_proposee'])->toBe('creer');
    expect(R::similarite('abc', 'abc'))->toBe(1.0)->and(R::similarite('abc', 'xyz'))->toBe(0.0)->and(R::similarite('', 'abc'))->toBe(0.0);
});

test('deux SIREN différents ne forment jamais une paire, même au même nom et au même domaine', function () {
    $f = raFiche(1, ['siren' => RA_SIREN_B, 'nom' => 'Boulangerie Exemple', 'code_postal' => '75000', 'site_web' => 'exemple.test']);
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN, 'site_web' => 'exemple.test']), [$f]);
    expect($r['candidats'])->toBe([])->and($r['action_proposee'])->toBe('creer');
});

test('rang 7 : média au nom proche = possible', function () {
    $r = R::evaluer(raEntrante(['denomination' => 'Le Journal Exemple', 'code_postal' => null, 'ville' => null]), [raFiche(1, ['entite' => 'media', 'nom' => 'Le Journal Exemple'])]);
    expect($r['candidats'][0]['motif'])->toBe(R::MEDIA_NOM_PROCHE)->and($r['action_proposee'])->toBe('a_arbitrer');
});

test('corbeille, journaliste ou apporteur : a_arbitrer, créer désactivé pour la corbeille', function () {
    $c = R::evaluer(raEntrante(['siren' => RA_SIREN]), [raFiche(1, ['siren' => RA_SIREN, 'a_la_corbeille' => true])]);
    expect($c['action_proposee'])->toBe('a_arbitrer')->and($c['creer_autorise'])->toBeFalse();
    $j = R::evaluer(raEntrante(['siren' => RA_SIREN]), [raFiche(1, ['entite' => 'journaliste', 'siren' => RA_SIREN])]);
    expect($j['action_proposee'])->toBe('a_arbitrer');
});

test('fiche protégée : mettre_a_jour avec tous les champs en conflit', function () {
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN]), [raFiche(1, ['siren' => RA_SIREN, 'protegee' => true])]);
    expect($r['action_proposee'])->toBe('mettre_a_jour')->and($r['fiche_protegee'])->toBeTrue();
});

test('opposition : rien n est mis en file, statut opposee, aucun candidat', function () {
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN]), [raFiche(1, ['siren' => RA_SIREN])], [], true);
    expect($r['statut'])->toBe('opposee')->and($r['action_proposee'])->toBeNull()->and($r['candidats'])->toBe([]);
});

test('interlocuteur : e-mail unique = certain dans l entreprise retenue → mettre_a_jour', function () {
    $p = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => 'Zoe@Exemple.test', 'telephone' => null];
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN, 'personne' => $p]), [raFiche(1, ['siren' => RA_SIREN])], [raContact(5, 1, ['email' => 'zoe@exemple.test'])]);
    expect($r['action_proposee'])->toBe('mettre_a_jour')->and($r['contacts'][0]['motif'])->toBe(R::EMAIL_EXACT);
});

test('interlocuteur : e-mail déjà porté dans une AUTRE entreprise = clés contradictoires → a_arbitrer', function () {
    $p = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => 'zoe@exemple.test', 'telephone' => null];
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN, 'personne' => $p]), [raFiche(1, ['siren' => RA_SIREN])], [raContact(5, 2, ['email' => 'zoe@exemple.test'])]);
    expect($r['action_proposee'])->toBe('a_arbitrer')->and($r['creer_autorise'])->toBeFalse();
    $sans = R::evaluer(raEntrante(['personne' => $p, 'denomination' => 'Zzz']), [], [raContact(5, 2, ['email' => 'zoe@exemple.test'])]);
    expect($sans['action_proposee'])->toBe('a_arbitrer');
});

test('interlocuteur : e-mail en doublon (plusieurs contacts) = ambigu → a_arbitrer', function () {
    $p = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => 'zoe@exemple.test', 'telephone' => null];
    $c = [raContact(5, 1, ['email' => 'zoe@exemple.test']), raContact(6, 1, ['email' => 'zoe@exemple.test'])];
    $r = R::evaluer(raEntrante(['siren' => RA_SIREN, 'personne' => $p]), [raFiche(1, ['siren' => RA_SIREN])], $c);
    expect($r['action_proposee'])->toBe('a_arbitrer')->and($r['contacts'][0]['motif'])->toBe(R::EMAIL_EN_DOUBLON);
});

test('interlocuteur : téléphone = probable, sauf le standard de l entreprise ; nom identique = probable seulement dans l entreprise', function () {
    $p = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => null, 'telephone' => '0611223344'];
    $e = raEntrante(['siren' => RA_SIREN, 'personne' => $p]);
    $f = [raFiche(1, ['siren' => RA_SIREN])];
    expect(R::evaluer($e, $f, [raContact(5, 9, ['prenom' => 'Autre', 'nom' => 'Nom', 'telephone' => '+33 6 11 22 33 44'])])['contacts'][0]['motif'])->toBe(R::MEME_TELEPHONE);
    $std = $e;
    $std['telephone'] = '06 11 22 33 44';
    expect(R::evaluer($std, $f, [raContact(5, 9, ['prenom' => 'Autre', 'nom' => 'Nom', 'telephone' => '0611223344'])])['contacts'])->toBe([]);
    $q = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => null, 'telephone' => null];
    expect(R::evaluer(raEntrante(['siren' => RA_SIREN, 'personne' => $q]), $f, [raContact(5, 1)])['contacts'][0]['motif'])->toBe(R::MEME_NOM_PERSONNE);
    expect(R::evaluer(raEntrante(['siren' => RA_SIREN, 'personne' => $q]), $f, [raContact(5, 2)])['contacts'])->toBe([]);
});

test('l empreinte change quand les candidats changent (409 « la situation a changé »)', function () {
    $e = raEntrante(['siren' => RA_SIREN]);
    $a = R::evaluer($e, [raFiche(1, ['siren' => RA_SIREN])]);
    $b = R::evaluer($e, [raFiche(2, ['siren' => RA_SIREN])]);
    expect($a['empreinte'])->not->toBe($b['empreinte'])->and($a['empreinte'])->toBe(R::evaluer($e, [raFiche(1, ['siren' => RA_SIREN])])['empreinte']);
});

test('aucun candidat → créer ; la classe ne touche pas à la base ni à la migration MC-01m', function () {
    expect(R::evaluer(raEntrante(), [])['action_proposee'])->toBe('creer');
    $code = (string) file_get_contents(app_path('Crm/Ingest/RapprochementApporteur.php'));
    expect($code)->not->toMatch('/\bDB::|reseau_enrichissements|->table\(|Eloquent/');
});

test('autre établissement du même SIREN (deux SIRET connus et différents) : jamais certain, à arbitrer', function () {
    $r = R::evaluer(
        raEntrante(['siret' => raSiret(RA_SIREN, '0001')]),
        [raFiche(1, ['siren' => RA_SIREN, 'siret' => raSiret(RA_SIREN, '0002')])],
    );

    expect($r['statut'])->toBe('a_arbitrer')
        ->and($r['action_proposee'])->toBe('a_arbitrer')
        ->and($r['candidats'])->toHaveCount(1)
        ->and($r['candidats'][0]['force'])->toBe('probable');
});

test('SIREN commun avec un SIRET seulement d’un côté : reste certain', function () {
    $r = R::evaluer(raEntrante(['siret' => raSiret(RA_SIREN, '0001')]), [raFiche(1, ['siren' => RA_SIREN])]);

    expect($r['candidats'][0]['force'])->toBe('certain')->and($r['action_proposee'])->toBe('mettre_a_jour');
});

test('contact trouvé sans fiche entreprise retenue : a_arbitrer, jamais mettre_a_jour (garde MC-03)', function () {
    $p = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => null, 'telephone' => '0611223344'];
    $probable = R::evaluer(raEntrante(['personne' => $p, 'denomination' => 'Zzz']), [], [raContact(5, 2, ['telephone' => '+33 6 11 22 33 44'])]);
    expect($probable['contacts'][0]['force'])->toBe('probable')
        ->and($probable['action_proposee'])->toBe('a_arbitrer');

    $p2 = ['prenom' => 'Zoe', 'nom' => 'Martin', 'email' => 'zoe@exemple.test', 'telephone' => null];
    $certain = R::evaluer(raEntrante(['personne' => $p2, 'denomination' => 'Zzz']), [], [raContact(5, 2, ['email' => 'zoe@exemple.test'])]);
    expect($certain['action_proposee'])->toBe('a_arbitrer');
});
