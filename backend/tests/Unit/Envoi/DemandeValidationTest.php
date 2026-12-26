<?php

/**
 * Demande de validation d'expéditeur : reconnue, et surtout NON reconnue au moindre doute. Fonctions pures, messages FICTIFS (`.example.test`).
 * Les domaines des filtres sont ceux de leurs éditeurs ; les textes sont inventés d'après leur forme générale, pas copiés de vrais messages.
 */

use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\Classificateur;
use App\Envoi\Imap\DemandeValidation;
use App\Envoi\Imap\ExtraitTexte;
use App\Envoi\Imap\LecteurBoiteWebklex;
use App\Envoi\Imap\MessageBrut;

/** @param array<string, string> $h @param list<string> $liens */
function dvMsg(string $de, string $sujet, string $corps, array $h = [], array $liens = [], ?string $dsn = null): MessageBrut
{
    return new MessageBrut(1, 'r1@filtre.example.test', 'envoi-1@zz.example.test', [], $de, new DateTimeImmutable('2026-12-02 10:00:00 UTC'), $sujet, $corps, $h, $dsn, liens: $liens);
}

dataset('demandes', [
    'Mailinblack, français, bouton HTML' => [dvMsg('noreply@mailinblack.com', 'Votre message est en attente de validation', "Bonjour,\nPour que votre message soit remis à son destinataire, cliquez sur le bouton ci-dessous.\nJe valide", [], ['https://app.mailinblack.com/captcha/9f8e7d6c5b4a3f2e1d']), 'Mailinblack', 'https://app.mailinblack.com/captcha/9f8e7d6c5b4a3f2e1d'],
    'Mailinblack, écrit au nom du destinataire, slogan « stop aux spams »' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Authentifiez-vous pour que votre message me parvienne : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d\nMailinblack, stop aux spams"), 'Mailinblack', 'https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'],
    'écrit au nom du destinataire, après une salutation' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Bonjour Madame, Monsieur,\n\nPour que votre message soit remis : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d"), 'Mailinblack', 'https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'],
    'Altospam, français' => [dvMsg('validation@altospam.com', 'Demande de validation de votre message', 'Merci de confirmer votre identité d’expéditeur : https://www.altospam.com/valider?id=abcdef0123456789.', ['auto-submitted' => 'auto-replied']), 'Altospam', 'https://www.altospam.com/valider?id=abcdef0123456789'],
    'Altospam, anglais' => [dvMsg('no-reply@altospam.com', 'Sender verification required', 'Your message is being held until you confirm that you are a human: https://www.altospam.com/confirm/abcdef0123456789'), 'Altospam', 'https://www.altospam.com/confirm/abcdef0123456789'],
    'SpamEnMoins, français, code à recopier' => [dvMsg('robot@spamenmoins.com', 'Validez votre message', "Votre courriel est retenu en attente de confirmation.\nRecopiez ce code : 4821\nhttps://www.spamenmoins.com/validation/0123456789abcdef", ['precedence' => 'bulk']), 'SpamEnMoins', 'https://www.spamenmoins.com/validation/0123456789abcdef'],
    'Vade, anglais' => [dvMsg('noreply@vadesecure.com', 'Your email is awaiting verification', 'Before your email can be delivered, please verify your identity: https://auth.vadesecure.com/challenge/0123456789abcdef'), 'Vade', 'https://auth.vadesecure.com/challenge/0123456789abcdef'],
    'filtre inconnu mais automatique' => [dvMsg('antispam@filtre.example.test', 'Demande de validation expéditeur', "Votre e-mail est bloqué en attente de validation.\nhttps://filtre.example.test/validation/0123456789abcdef", ['auto-submitted' => 'auto-generated']), DemandeValidation::INCONNU, 'https://filtre.example.test/validation/0123456789abcdef'],
    'filtre connu, lien non https : reconnu, lien refusé' => [dvMsg('noreply@protecmail.com', 'Validez votre message', 'Pour que votre message soit distribué : http://www.protecmail.com/validation/0123456789abcdef'), 'Protecmail', null],
]);

test('les demandes de validation sont reconnues, avec leur filtre et leur lien', function (MessageBrut $m, string $filtre, ?string $lien) {
    expect(Classificateur::classer($m))->toBe(ClasseRetour::ValidationDemandee)
        ->and(DemandeValidation::reconnaitre($m))->toBe(['filtre' => $filtre, 'lien' => $lien])
        ->and(Classificateur::juger($m, validation: false)['classe'])->not->toBe(ClasseRetour::ValidationDemandee);
})->with('demandes');

test('au doute, le classement d’avant est gardé', function (MessageBrut $m, ClasseRetour $attendu) {
    expect(DemandeValidation::reconnaitre($m))->toBeNull()
        ->and(Classificateur::classer($m))->toBe($attendu)
        ->and(Classificateur::juger($m))->toBe(Classificateur::juger($m, validation: false));
})->with([
    'absence' => [dvMsg('zoe@client.example.test', 'Absence du bureau', 'Je suis absente. Pour que votre message soit remis à une collègue, écrivez à https://client.example.test/confirmation/0123456789abcdef', ['auto-submitted' => 'auto-replied']), ClasseRetour::AutoReponse],
    'vrai STOP, au-dessus d’une demande citée' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "STOP\n\n> Authentifiez-vous pour que votre message soit remis\n> https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d"), ClasseRetour::Desinscription],
    'STOP écrit avec les mots d’un filtre' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Validez votre message ailleurs, ne m’écrivez plus. https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'), ClasseRetour::Desinscription],
    'refus au-dessus d’une demande citée' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Nous ne sommes pas intéressés, votre message est resté en attente de validation.\n\n> https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d", [], ['https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d']), ClasseRetour::ReponseHumaine],
    'refus, lien du filtre et phrase type en signature' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Nous ne sommes pas intéressés.\n-- \nAuthentifiez-vous pour que votre message me parvienne : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d"), ClasseRetour::ReponseHumaine],
    'une personne, le lien du filtre seulement en HTML ou en citation' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Votre message est en attente de validation chez nous.\n\n> https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d", [], ['https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d']), ClasseRetour::ReponseHumaine],
    'une personne, page du filtre sans jeton' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Votre message est en attente de validation chez nous.\nhttps://www.mailinblack.com/nos-solutions/protection-messagerie"), ClasseRetour::ReponseHumaine],
    'STOP en gras' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Merci de ne *plus* me contacter. Validez votre message : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'), ClasseRetour::Desinscription],
    'STOP mis en valeur, envoi automatique' => [dvMsg('noreply@mailinblack.com', 'Validez votre message', 'Ne *plus *me contacter. https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'), ClasseRetour::ReponseHumaine],
    'STOP sous un en-tête de citation' => [dvMsg('noreply@mailinblack.com', 'Validez votre message', "Pour que votre message soit remis : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d\n\nLe 1 décembre 2026 à 10:00, Claire <claire@envoi.example.test> a écrit :\nSTOP"), ClasseRetour::ReponseHumaine],
    'ne plus nous contacter, signature du filtre' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Merci de ne plus nous contacter.\n-- \nAuthentifiez-vous pour que votre message me parvienne : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d"), ClasseRetour::ReponseHumaine],
    'non merci, signature du filtre' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Bonjour,\nNon merci.\n-- \nAuthentifiez-vous pour que votre message me parvienne : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d"), ClasseRetour::ReponseHumaine],
    'texte quelconque avant la phrase type' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', "Bien reçu, je transmets à ma collègue.\n-- \nAuthentifiez-vous pour que votre message me parvienne : https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d"), ClasseRetour::ReponseHumaine],
    'année dans l’adresse, pas un jeton' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Votre message est en attente de validation. https://www.mailinblack.com/blog/les-tendances-du-phishing-2026'), ClasseRetour::ReponseHumaine],
    'campagne datée dans l’adresse, pas un jeton' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Votre message est en attente de validation. https://www.mailinblack.com/?utm_campaign=signature-entreprise-2026&utm_content=printempsentreprise2026'), ClasseRetour::ReponseHumaine],
    'refus après la phrase type' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Votre message est en attente de validation, mais cela ne nous intéresse pas. https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'), ClasseRetour::ReponseHumaine],
    'refus au pluriel, envoi automatique' => [dvMsg('noreply@mailinblack.com', 'Validez votre message', 'Ne nous contactez plus. https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'), ClasseRetour::ReponseHumaine],
    'menace' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Confirmez votre identité, je vais porter plainte. https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d'), ClasseRetour::Hostile],
    'rebond' => [dvMsg('mailer-daemon@client.example.test', 'Votre message est en attente de validation', 'https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d', [], [], '5.1.1'), ClasseRetour::RebondDur],
    'réponse humaine qui cite le mot validation' => [dvMsg('zoe@client.example.test', 'Re: Bonjour', 'Votre message est en attente de validation par ma direction, je reviens vers vous. https://www.client.example.test'), ClasseRetour::ReponseHumaine],
    'une personne qui travaille chez l’éditeur, avec sa signature' => [dvMsg('zoe@mailinblack.com', 'Re: Bonjour', "Votre message est en attente de validation chez nous.\nhttps://www.mailinblack.com"), ClasseRetour::ReponseHumaine],
    'accusé de réception d’un guichet' => [dvMsg('noreply@client.example.test', 'Accusé de réception', 'Votre demande a bien été reçue. Suivi : https://client.example.test/validation/0123456789abcdef', ['auto-submitted' => 'auto-replied']), ClasseRetour::AutoReponse],
    'filtre inconnu, lien non https' => [dvMsg('noreply@filtre.example.test', 'Demande', 'Votre message est bloqué en attente de validation : http://filtre.example.test/validation/0123456789abcdef', ['auto-submitted' => 'auto-replied']), ClasseRetour::AutoReponse],
]);

test('reçu sur notre adresse d’abus : la plainte passe avant', function () {
    $m = new MessageBrut(1, 'r1@x.example.test', null, [], 'noreply@mailinblack.com', new DateTimeImmutable('2026-12-02 10:00:00 UTC'), 'Validez votre message', 'https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d', adressesLocales: ['abuse@envoi.example.test']);
    expect(Classificateur::classer($m, ['envoi.example.test']))->toBe(ClasseRetour::Hostile)
        ->and(Classificateur::classer($m))->toBe(ClasseRetour::ValidationDemandee);
});

test('un lien douteux est refusé', function (string $url) {
    expect(DemandeValidation::lienSur($url))->toBeNull();
})->with([
    'http://app.mailinblack.com/v/0123456789abcdef', 'javascript:alert(1)', 'data:text/html,x', '//app.mailinblack.com/v/1',
    'https://app.mailinblack.com@pirate.example.test/v/1', 'https://pirate.example.test\\@app.mailinblack.com/v/1', 'https://192.0.2.1/v/1',
    'https://app.mailinblack.com:8443/v/1', "https://app.mailinblack.com/v/1\nx", 'https://éditeur.example.test/v/1', 'https://localhost/v/1',
    'https://app.mailinblack.com/' . str_repeat('a', 2100),
]);

test('un domaine qui imite un filtre n’est pas pris pour lui ; notre lien de désinscription n’est jamais proposé', function () {
    $imite = dvMsg('noreply@mailinblack.com.pirate.example.test', 'Validez votre message', 'https://mailinblack.com.pirate.example.test/valider/0123456789abcdef');
    $notre = dvMsg('noreply@mailinblack.com', 'Validez votre message', "https://envoi.example.test/desinscription/valider-0123456789abcdef\nhttps://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d");
    expect(DemandeValidation::reconnaitre($imite)['filtre'])->toBe(DemandeValidation::INCONNU)
        ->and(DemandeValidation::reconnaitre($notre)['lien'])->toBe('https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d');
});

test('les liens d’un message HTML sont lus sans rien rendre ni ouvrir', function () {
    expect(ExtraitTexte::liens('<p><a class="b" href="https://app.mailinblack.com/v?a=1&amp;b=2">Je valide</a><a href=\'http://x.example.test/\'>x</a><img src="https://pixel.example.test/i.gif"></p>'))
        ->toBe(['https://app.mailinblack.com/v?a=1&b=2', 'http://x.example.test/']);
});

test('de bout en bout depuis un vrai format de message (MIME, bouton en HTML seulement)', function () {
    $brut = implode("\r\n", [
        'From: Filtre <noreply@mailinblack.com>', 'To: claire@envoi.example.test', 'Subject: =?UTF-8?Q?Votre_message_est_en_attente_de_validation?=', 'Message-ID: <r1@filtre.example.test>',
        'In-Reply-To: <envoi-1@zz.example.test>', 'Date: Tue, 01 Dec 2026 10:00:00 +0000', 'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="b1"', '',
        '--b1', 'Content-Type: text/plain; charset=UTF-8', '', 'Cliquez sur le bouton pour que votre message soit remis.', '',
        '--b1', 'Content-Type: text/html; charset=UTF-8', '', '<p>Bonjour</p><a href="https://app.mailinblack.com/v?t=9f8e7d6c5b4a&amp;l=fr">Je valide</a>', '', '--b1--', '',
    ]);
    $lecteur = new LecteurBoiteWebklex(['host' => 'imap.example.test', 'username' => 'zz', 'password' => 'zz'], 'b');
    $m = (new ReflectionMethod($lecteur, 'lireUn'))->invoke($lecteur, 1, new DateTimeImmutable('2026-12-01 10:00:00 UTC'), $brut);

    expect(DemandeValidation::reconnaitre($m))->toBe(['filtre' => 'Mailinblack', 'lien' => 'https://app.mailinblack.com/v?t=9f8e7d6c5b4a&l=fr']);
});
