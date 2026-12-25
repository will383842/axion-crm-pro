<?php

/** Texte cité d'une réponse : un intérêt n'est jamais une opposition, un STOP écrit n'est jamais raté. Fonctions pures, données FICTIVES. */

use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\Classificateur;
use App\Envoi\Imap\ExtraitTexte;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Reponses\ClasseurReponses;
use Symfony\Component\Process\Process;

const CIT_PIED = "Bonjour,\nCorps du message.\n\n-- \nBanc Expediteur SAS\n1 rue de l'Exemple, 00000 Ville-Test\n\nSe désinscrire : https://app.example.test/desinscription/abc123";

function citMsg(string $corps, string $sujet = 'Re: Objet 1', array $h = [], ?string $irt = 'e1@banc.example.test'): MessageBrut
{
    return new MessageBrut(1, 'r1@mx.example.test', $irt, [], 'zoe@societe.example.test', new DateTimeImmutable('2026-11-16'), $sujet, $corps, $h);
}

function citDoute(MessageBrut $m): bool
{
    return Classificateur::juger($m)['doute'];
}

/** @return array<string, array{0: string, 1: string}> forme => [avant la citation, citation] */
function citFormes(): array
{
    $marque = '> ' . str_replace("\n", "\n> ", CIT_PIED);
    $html = nl2br(str_replace('Se désinscrire : https://app.example.test/desinscription/abc123', '<a href="https://app.example.test/desinscription/abc123">Se désinscrire</a>', CIT_PIED));
    $qui = 'Banc <contact@banc.example.test>';
    $quiHtml = 'Banc &lt;contact@banc.example.test&gt;';

    return [
        'Outlook fr' => ["\n\n________________________________\nDe : {$qui}\nEnvoyé : lundi 16 novembre 2026 10:00\nÀ : zoe@societe.example.test\nObjet : Objet 1\n\n", CIT_PIED],
        'Outlook en' => ["\n\nFrom: {$qui}\nSent: Monday, November 16, 2026 10:00 AM\nTo: zoe@societe.example.test\nSubject: Objet 1\n\n", CIT_PIED],
        'Outlook ancien' => ["\n\n-----Message d'origine-----\nDe : {$qui}\nEnvoyé : lundi 16 novembre 2026 10:00\nObjet : Objet 1\n\n", CIT_PIED],
        'Outlook html' => ['<div>&nbsp;</div><div style="border-top:solid #E1E1E1 1.0pt"><p class="MsoNormal"><b>De&nbsp;:</b> ' . $quiHtml . '<br><b>Envoyé&nbsp;:</b> lundi 16 novembre 2026 10:00<br><b>À&nbsp;:</b> zoe<br><b>Objet&nbsp;:</b> Objet 1</p></div>', "<div>{$html}</div>"],
        'Outlook iOS html' => ['<div id="ms-outlook-mobile-signature">Envoyé à partir de Outlook pour iOS</div><hr><div id="divRplyFwdMsg"><b>From:</b> ' . $quiHtml . '<br><b>Sent:</b> Monday<br><b>Subject:</b> Objet 1</div>', "<div>{$html}</div>"],
        'Gmail fr, attribution coupée' => ["\n\nLe lun. 16 nov. 2026 à 10:00, Banc Expediteur <contact@banc.example.test>\na écrit :\n\n", $marque],
        'Gmail html' => ['<br><div class="gmail_quote"><div class="gmail_attr">On Mon, Nov 16, 2026 at 10:00 AM ' . $quiHtml . ' wrote:<br></div><blockquote class="gmail_quote">', "{$html}</blockquote></div>"],
        'Apple Mail en' => ["\n\nOn 16 Nov 2026, at 10:00, {$qui} wrote:\n\n", $marque],
        'iPhone html' => ['<br><div dir="ltr">Envoyé de mon iPhone</div><blockquote type="cite">Le 16 nov. 2026 à 10:00, ' . $quiHtml . ' a écrit&nbsp;:<br>', "{$html}</blockquote>"],
        'Thunderbird html' => ['<div class="moz-cite-prefix">Le 16/11/2026 à 10:00, Banc a écrit&nbsp;:<br></div><blockquote type="cite" cite="mid:e1@banc.example.test">', "{$html}</blockquote>"],
        'Samsung' => ["\n\n-------- Message d'origine --------\nDe : {$qui}\nDate : 16/11/2026 10:00 (GMT+01:00)\nÀ : zoe@societe.example.test\nObjet : Objet 1\n\n", CIT_PIED],
        'Yahoo sans marques' => ["\n\nLe lundi 16 novembre 2026 à 10:00:00 UTC+1, {$qui} a écrit :\n\n", CIT_PIED],
    ];
}

function citTexte(string $s): string
{
    return str_contains($s, '</') ? ExtraitTexte::choisir('', $s) : ExtraitTexte::choisir($s, '');
}

test('intérêt au-dessus de la citation : réponse humaine ; STOP au même endroit : désinscription', function (string $entete, string $citation) {
    $interet = citTexte("Oui, cela m'intéresse, rappelez-moi jeudi." . $entete . $citation);
    expect(Classificateur::classer(citMsg($interet)))->toBe(ClasseRetour::ReponseHumaine)
        ->and(Classificateur::stopIncertain($interet))->toBeFalse()
        ->and(Classificateur::classer(citMsg(citTexte('STOP' . $entete . $citation))))->toBe(ClasseRetour::Desinscription);
})->with(fn () => citFormes());

test('STOP écrit SOUS la citation : jamais raté (désinscription, ou doute relu par une personne)', function (string $entete, string $citation) {
    $bas = citTexte('Bonjour,' . $entete . $citation . (str_contains($entete, '</') ? '<p>Merci de ne plus me contacter.</p>' : "\n\nMerci de ne plus me contacter."));
    $classe = Classificateur::classer(citMsg($bas));
    expect($classe === ClasseRetour::Desinscription || ($classe === ClasseRetour::ReponseHumaine && Classificateur::stopIncertain($bas)))->toBeTrue($classe->value);
    if (str_contains($bas, "\n> ")) {
        expect($classe)->toBe(ClasseRetour::Desinscription); // citation marquée : la frontière est certaine
    }
})->with(fn () => citFormes());

test('frontière inconnue : le pied recopié sans en-tête est un doute, pas une opposition ; une phrase qui ressemble à une attribution ne cache rien', function () {
    $sansEntete = "Oui, volontiers.\n\n" . CIT_PIED;
    expect(Classificateur::classer(citMsg($sansEntete)))->toBe(ClasseRetour::ReponseHumaine)
        ->and(Classificateur::stopIncertain($sansEntete))->toBeTrue()
        ->and(Classificateur::stopIncertain("STOP\n\n" . CIT_PIED))->toBeFalse() // un STOP écrit ne laisse aucun doute
        ->and(Classificateur::classer(citMsg("Le 3 nov. je vous ai dit stop.\nMerci.\nLe 16 nov. 2026 à 10:00, Banc a écrit :\n> Corps")))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg("De : ma part, stop.\nCordialement")))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg("De : Zoe\nObjet : devis\nSTOP")))->toBe(ClasseRetour::Desinscription) // un seul champ : pas un en-tête
        ->and(Classificateur::classer(citMsg('Se désinscrire')))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg("Merci de me de\u{0301}sinscrire")))->toBe(ClasseRetour::Desinscription) // accents décomposés (Apple)
        ->and(Classificateur::classer(citMsg(ExtraitTexte::choisir('', '<blockquote style="margin-left:40px">STOP</blockquote>'))))->toBe(ClasseRetour::Desinscription) // simple retrait
        ->and(Classificateur::classer(citMsg(ExtraitTexte::choisir('', 'Bonjour<div>STOP</div>'))))->toBe(ClasseRetour::Desinscription) // Gmail : première ligne nue, puis <div>
        ->and(Classificateur::classer(citMsg("Oui, volontiers.\nLe 16 nov. 2026, Banc a écrit :\nCorps\nSe désinscrire")))->toBe(ClasseRetour::ReponseHumaine);
});

test('un STOP dans l\'en-tête, dans une citation HTML mal fermée ou sous un objet d\'absence reste un doute', function () {
    $malFermee = ExtraitTexte::choisir('', '<p>Oui</p><blockquote type="cite">Le 16 nov. 2026 à 10:00, Banc a écrit :<p>Corps</p><p>STOP</p>');
    $dansEntete = "Oui\nDe : Zoe\nObjet : stop\nÀ : Banc\n\nCorps";
    $absence = citMsg("Ok\nDe : Banc\nEnvoyé : lundi\nObjet : O\n\nCorps\nSTOP", 'Absence');
    expect(Classificateur::stopIncertain($malFermee))->toBeTrue()->and(Classificateur::stopIncertain($dansEntete))->toBeTrue()
        ->and(Classificateur::stopIncertain("Le mail de 10:00 est de trop, stop\nBanc a écrit :\n> Corps"))->toBeTrue() // avalé par l'attribution
        ->and(Classificateur::classer($absence))->toBe(ClasseRetour::ReponseHumaine);
});

test('citation marquée de plus de 4 000 caractères : le STOP écrit dessous est gardé', function () {
    $long = "Bonjour,\nLe 16/11/2026 à 10:00, Banc a écrit :\n" . str_repeat("> une ligne citée assez longue pour remplir l'extrait\n", 120) . "\nSTOP";
    expect(Classificateur::classer(citMsg(ExtraitTexte::choisir($long, ''))))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::stopIncertain(ExtraitTexte::choisir(str_replace("\nSTOP", "> STOP\n", $long), '')))->toBeTrue(); // tapé dans la citation
});

test('un doute n\'est jamais classé « refus » par les règles : une personne lit', function () {
    [$entete, $citation] = citFormes()['Outlook fr'];
    expect(ClasseurReponses::classer('Re: Objet 1', 'Pas intéressé.' . $entete . $citation, 'reponse_humaine')?->classement)->toBe('refus')
        ->and(ClasseurReponses::classer('Re: Objet 1', 'Pas intéressé.' . $entete . $citation . "\nNe me contactez plus.", 'reponse_humaine'))->toBeNull();
});

test('sous un objet de réponse, nos mots ne sont pas ceux de la personne', function (string $objet) {
    foreach (["{$objet} Arrêtez de perdre du temps", "{$objet} Prévention du harcèlement"] as $sujet) {
        $m = citMsg("Bonjour, cela m'intéresse.", $sujet);
        expect(Classificateur::classer($m))->toBe(ClasseRetour::ReponseHumaine, $sujet)->and(citDoute($m))->toBeTrue($sujet)
            ->and(ClasseurReponses::classer($sujet, 'Pas intéressé.', 'reponse_humaine'))->toBeNull($sujet);
    }
    $conges = citMsg('Merci, bien vu.', "{$objet} Partez en congés");
    expect(Classificateur::classer($conges))->toBe(ClasseRetour::ReponseHumaine)->and(citDoute($conges))->toBeFalse()
        ->and(ClasseurReponses::classer("{$objet} Partez en congés", 'Merci, bien vu.', 'reponse_humaine'))->toBeNull();
})->with(['Re:', 'RE :', 'Rép :', '[EXTERNE] RE:', 'TR:', 'Re[2]:']);

test('objet écrit par la personne : effet de `main` en clair, doute s\'il a fallu le décoder ; auto-réponse à notre objet : doute', function () {
    $decode = static fn (string $sujet, string $corps, bool $decode = true): MessageBrut => new MessageBrut(1, 'r1@mx.example.test', null, [], 'zoe@societe.example.test', new DateTimeImmutable('2026-11-16'), $sujet, $corps, objetDecode: $decode);
    expect(Classificateur::classer(citMsg('Bonjour', 'STOP à vos messages')))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg('Bonjour', 'Je vais porter plainte')))->toBe(ClasseRetour::Hostile)
        ->and(citDoute($decode('Arrêtez vos messages', 'Bonjour')))->toBeTrue()
        ->and(Classificateur::classer($decode('STOP à tout', 'Bonjour')))->toBe(ClasseRetour::ReponseHumaine)
        ->and(Classificateur::classer(citMsg("Ja, gerne.\nVon: Banc\nCorps\nSe désinscrire : https://passerelle.example.test/x9")))->toBe(ClasseRetour::ReponseHumaine) // lien réécrit
        ->and(Classificateur::classer(citMsg("Se désinscrire\nhttps://www.societe.example.test")))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg("Ja, gerne.\nVon: Banc\nBetreff: Arrêtez de perdre du temps\nCorps", 'Re: Arrêtez de perdre du temps')))->toBe(ClasseRetour::ReponseHumaine) // notre objet recopié
        ->and(Classificateur::classer(citMsg('De retour lundi.', 'Réponse automatique : Arrêtez de perdre du temps')))->toBe(ClasseRetour::ReponseHumaine)
        ->and(citDoute(citMsg('De retour lundi.', 'Réponse automatique : Arrêtez de perdre du temps')))->toBeTrue();
});

test('objet d\'absence et STOP long : doute si l\'objet a été décodé, ou si le texte n\'a rien d\'une absence ; sinon la règle D1', function () {
    $stop = "STOP, ne m'écrivez plus et retirez-moi de votre liste, merci d'avance.";
    $absent = "Je suis absent jusqu'au 15 décembre. Pour vous désinscrire de nos lettres, cliquez ici.";
    $lire = static fn (string $corps, bool $decode, array $h = []): MessageBrut => new MessageBrut(1, 'r1@mx.example.test', null, [], 'zoe@societe.example.test', new DateTimeImmutable('2026-11-16'), 'Absence de réponse', $corps, $h, objetDecode: $decode);
    foreach ([[$stop, true], [$stop, false], ['Merci de faire le nécessaire pour le désabonnement de cette adresse.', false], [$absent, true], ["{$absent}\nNe m'écrivez plus.", false]] as [$corps, $decode]) {
        expect(Classificateur::classer($lire($corps, $decode)))->toBe(ClasseRetour::ReponseHumaine)->and(citDoute($lire($corps, $decode)))->toBeTrue();
    }
    expect(citDoute($lire("Je suis absent jusqu'au 15 décembre, à bientôt.\n> STOP", false)))->toBeTrue()
        ->and(ClasseurReponses::classer('Absence', "Pas intéressé.\n> Corps\nArrêtez vos envois.", 'reponse_humaine'))->toBeNull(); // STOP sous la citation
    $sous = $lire('Je vous réponds dès mon retour, merci de votre patience et à bientôt.' . implode('', citFormes()['Outlook fr']) . "\nSTOP", true);
    expect(citDoute($sous))->toBeTrue()
        ->and(Classificateur::classer($lire($absent, false)))->toBe(ClasseRetour::AutoReponse)
        ->and(Classificateur::classer($lire('Je suis absent, je vous réponds lundi.', true)))->toBe(ClasseRetour::AutoReponse)
        ->and(Classificateur::classer($lire("Bonjour, cela m'intéresse, rappelez-moi jeudi matin.", true)))->toBe(ClasseRetour::ReponseHumaine) // notre objet, sans « Re: »
        ->and(citDoute($lire($stop, false, ['precedence' => 'bulk'])))->toBeTrue()
        ->and(Classificateur::classer($lire('Nos nouveautés de novembre, à lire sur notre site.', false, ['precedence' => 'bulk'])))->toBe(ClasseRetour::AutoReponse)
        ->and(ClasseurReponses::classer('Absence', 'Je suis absent. Arrêtez vos messages.', 'auto_reponse'))->toBeNull(); // un humain lit
});

test('demande par le lien mailto : reconnue même générée par la messagerie ; une auto-réponse ordinaire ne l\'est pas', function () {
    foreach (['STOP', 'unsubscribe', 'Désinscription'] as $sujet) {
        expect(Classificateur::classer(citMsg('This message was automatically generated by the mail app.', $sujet, ['auto-submitted' => 'auto-generated'], null)))->toBe(ClasseRetour::Desinscription, $sujet);
    }
    expect(Classificateur::classer(citMsg('Je suis absent.', 'Réponse automatique : STOP', ['auto-submitted' => 'auto-replied'], null)))->toBe(ClasseRetour::AutoReponse);
});

/** @return array<string, string> STOP tapé DANS ou SOUS la citation, que la seule mise en forme ne distingue pas du texte cité */
function citStopsCaches(): array
{
    [$entete, $citation] = citFormes()['Outlook fr'];
    [$gmail, $marque] = citFormes()['Gmail fr, attribution coupée'];
    $html = '<blockquote type="cite">Le 16 nov. 2026 à 10:00, Banc a écrit :<br>Corps<br>%s<a href="https://app.example.test/desinscription/abc"><span>Se désinscrire</span></a>%s</blockquote>';

    return [
        'sous notre pied (texte)' => "{$entete}{$citation}\nSe désinscrire",
        'citation sans notre pied' => "{$entete}Corps\nSe désinscrire",
        'blockquote, avant le pied' => sprintf($html, '<p>STOP, ne m\'écrivez plus</p>', ''),
        'blockquote, après le pied' => sprintf($html, '', '<p>Se désinscrire</p>'),
        'texte marqué' => "{$gmail}{$marque}\n> STOP",
        'site de signature à la ligne' => "{$entete}{$citation}\nSe désinscrire\nhttps://www.societe.example.test",
        'site de signature après « : »' => "{$entete}{$citation}\nSe désinscrire :\nhttps://www.societe.example.test",
        'site de signature, blockquote' => sprintf($html, '', '<p>Se désinscrire</p><p>https://www.societe.example.test/desinscription/x</p>'),
        'plainte sous la citation' => "{$entete}{$citation}\nJe vais porter plainte.",
    ];
}

test('STOP pris dans la citation : doute, et aucune règle (refus, absence) ne tranche', function (string $suite) {
    foreach (['Pas intéressé.', "Je suis absent jusqu'au 30 novembre.", 'Je suis en congés.'] as $haut) {
        $corps = citTexte($haut . $suite);
        expect(Classificateur::classer(citMsg($corps)))->toBe(ClasseRetour::ReponseHumaine, $haut)
            ->and(Classificateur::stopIncertain($corps))->toBeTrue($haut)
            ->and(ClasseurReponses::classer('Re: Objet 1', $corps, 'reponse_humaine'))->toBeNull($haut);
    }
})->with(fn () => array_map(fn (string $s): array => [$s], citStopsCaches()));

test('notre pied seul ne lève pas de doute, même coupé ou relu après stockage', function () {
    [$entete] = citFormes()['Outlook fr'];
    foreach (["Se désinscrire :\nhttps://app.example.test/desinscription/abc", 'Se désinscrire<https://app.example.test/desinscription/abc>', "Se désinscrire\n<https://app.example.test/desinscription/abc>"] as $pied) {
        $corps = "Cela m'intéresse.{$entete}Corps\n{$pied}";
        expect(Classificateur::stopIncertain($corps))->toBeFalse($pied)->and(Classificateur::stopIncertain(ExtraitTexte::depuisHtml($corps)))->toBeFalse($pied);
    }
    expect(Classificateur::stopIncertain("Oui.\n-----Message d'origine-----\nCorps\nSe désinscrire : https://app.example.test/desinscription/abc"))->toBeFalse(); // séparateur seul
});

test('en-tête de citation d\'une langue inconnue, en HTML : le lien « Se désinscrire » est un doute, pas une opposition', function () {
    $corps = ExtraitTexte::choisir('', '<p>Ja, gerne.</p><div><b>Von:</b> Banc<br><b>Gesendet:</b> Montag<br><b>Betreff:</b> O</div><p>Corps</p><a href="https://app.example.test/desinscription/abc">Se désinscrire</a>');
    expect(Classificateur::classer(citMsg($corps)))->toBe(ClasseRetour::ReponseHumaine)->and(Classificateur::stopIncertain($corps))->toBeTrue();
});

test('HTML piégé : lu en temps linéaire, même sans le JIT de PCRE', function () {
    $code = 'require $argv[1]; foreach (["<head>", "<blockquote ", "<blockquote cite", "<a href=https://x ", "<a href=\"https://x\">Se ", "</head ", "\r", "<script>x</head>"] as $m) {
        $t = microtime(true); App\Envoi\Imap\ExtraitTexte::depuisHtml(str_repeat($m, intdiv(192000, strlen($m))) . ">"); echo $m, " ", round(microtime(true) - $t, 2), "\n"; if (microtime(true) - $t > 2) { exit(1); } }';
    $p = new Process([PHP_BINARY, '-d', 'pcre.jit=0', '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php'], timeout: 30);
    expect($p->run())->toBe(0, $p->getOutput() . $p->getErrorOutput());
    expect(ExtraitTexte::depuisHtml('<a href="https://x.example.test">Notre site</a>'))->toBe('Notre site'); // seul notre pied garde son adresse
    expect(ExtraitTexte::depuisHtml('<head><title>x</title></head><header>Bonjour</header><style>a{}</style>STOP'))->toBe('Bonjour STOP');
});

test('mot d\'arrêt qui peut venir de notre objet : doute, quelle que soit la forme de la réponse ; ce que la personne ajoute compte', function (string $prefixe) {
    $formes = [
        "Bonjour, avec plaisir, appelez-moi mardi.\nVon: Banc\nBetreff: Stop aux\nimpayés\n\nCorps",
        "Bonjour, avec plaisir, appelez-moi mardi.\nObjet\nStop aux impayés\nCorps",
        "Bonjour, avec plaisir, appelez-moi mardi.\n\nStop aux impayés\nCorps",
    ];
    foreach ($formes as $corps) {
        $v = Classificateur::juger(citMsg($corps, "{$prefixe}Stop aux impayés"));
        expect($v['classe'])->toBe(ClasseRetour::ReponseHumaine, $corps)->and($v['doute'])->toBeTrue($corps);
    }
    expect(citDoute(citMsg('Merci de ne plus me contacter.', "{$prefixe}Ne plus attendre ses clients")))->toBeTrue(); // à moitié nos mots
    expect(Classificateur::classer(citMsg("STOP, retirez-moi.\nObjet\nStop aux impayés", "{$prefixe}Stop aux impayés")))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg('Réponse : stop à vos mails', "{$prefixe}Vos mails")))->toBe(ClasseRetour::Desinscription)
        ->and(Classificateur::classer(citMsg("Dernier rappel : ne m'écrivez plus, assez de vos envois", "{$prefixe}Vos envois")))->toBe(ClasseRetour::Desinscription);
})->with(['Re: ', 'RES: ', '(Externe) RE: ', 'Re: Re: ', 'R: ', '[EXT] TR: Re: ']);

test('objet d\'absence en clair : tout mot d\'arrêt qui n\'est pas la formule d\'un pied de page est un doute', function (string $stop) {
    foreach (['(Externe) RE: Absence au travail : nos solutions', 'Absence au travail : nos solutions', 'Réponse automatique : congés'] as $sujet) {
        $v = Classificateur::juger(citMsg("Bonjour, je rentre de congés le 3 décembre. {$stop}", $sujet));
        expect($v['doute'] || $v['classe'] === ClasseRetour::Desinscription)->toBeTrue($sujet);
    }
})->with(['Merci de supprimer mon adresse de votre fichier.', 'Stop à ces envois', 'Please remove my address', 'Do not email me again', 'Stop sending this']);

test('demande exacte : tout le texte écrit, signature de messagerie comprise, ou l\'objet seul', function () {
    $exact = static fn (string $corps, string $sujet = 'Re: Objet 1', array $h = []): bool => Classificateur::juger(citMsg($corps, $sujet, $h))['exact'];
    foreach (['STOP', 'Stop svp', 'Se désinscrire', 'Désinscription.', "STOP\n\nEnvoyé de mon iPhone", 'STOP' . implode('', citFormes()['Outlook fr'])] as $corps) {
        expect($exact($corps))->toBeTrue($corps);
    }
    foreach (['STOP aux impayés', 'Merci de ne plus me contacter.', "STOP\nMais rappelez-moi", 'Bonjour'] as $corps) {
        expect($exact($corps))->toBeFalse($corps);
    }
    expect($exact('', 'STOP'))->toBeTrue()->and($exact('Envoyé de mon iPhone', 'STOP'))->toBeTrue()
        ->and($exact('Mail app.', 'STOP', ['auto-submitted' => 'auto-generated']))->toBeTrue()
        ->and($exact('Bonjour, avec plaisir.', 'STOP'))->toBeFalse()->and($exact('', 'Re: STOP'))->toBeFalse();
});

test('deux mots séparés par une ponctuation ne font pas une formule d\'arrêt', function (string $texte) {
    $v = Classificateur::juger(citMsg($texte));
    expect($v['classe'])->toBe(ClasseRetour::ReponseHumaine)->and($v['doute'])->toBeFalse();
    foreach (['Stop aux impayés', 'Prévention du harcèlement'] as $objet) { // notre objet cité apporte un AUTRE mot d'arrêt : un doute, pas une opposition
        $v = Classificateur::juger(citMsg("{$texte}\nObjet\n{$objet}\nCorps", "Re: {$objet}"));
        expect($v['classe'])->toBe(ClasseRetour::ReponseHumaine, $objet)->and($v['doute'])->toBeTrue($objet);
    }
})->with([
    'J\'aimerais en savoir plus, recevoir votre plaquette par exemple.',
    'Oui, dites-m\'en plus. Jamais entendu parler de vous avant.',
    'Thanks for the report. You can call me on Tuesday.',
]);

test('mots d\'arrêt à trait d\'union : toujours une désinscription, même à côté de notre objet', function () {
    foreach (['Retirez-moi de votre liste', 'opt-out'] as $texte) {
        expect(Classificateur::classer(citMsg($texte)))->toBe(ClasseRetour::Desinscription, $texte)
            ->and(Classificateur::classer(citMsg("{$texte}\nObjet\nStop aux impayés", 'Re: Stop aux impayés')))->toBe(ClasseRetour::Desinscription, $texte);
    }
});

test('objet fait pour égarer la recherche de préfixe : aucune désinscription par échec d\'analyse', function () {
    expect(Classificateur::classer(citMsg('Bonjour', str_repeat('extern', 40) . ' bonjour : y')))->toBe(ClasseRetour::ReponseHumaine);
});

test('mise en valeur : retirée par paire entière, sur une seule ligne et hors d\'un mot ; sinon un doute, jamais une opposition', function () {
    $juger = static fn (string $corps): array => Classificateur::juger(citMsg($corps));
    foreach (['Merci de ne _plus_ me contacter.', 'Don´t contact me'] as $corps) {
        expect($juger($corps)['classe'])->toBe(ClasseRetour::Desinscription, $corps);
    }
    foreach (['Merci de ne *plus *me contacter.', 'Je ne veux *plus *de vos messages.', 'Merci de *ne plus *me contacter.', "Merci de ne *plus me\ncontacter*"] as $corps) {
        expect($juger($corps))->toBe(['classe' => ClasseRetour::ReponseHumaine, 'doute' => true, 'exact' => false], $corps);
    }
    expect($juger('*STOP*')['exact'])->toBeTrue()
        ->and($juger('Bonjour, voir s*t*op.'))->toBe(['classe' => ClasseRetour::ReponseHumaine, 'doute' => false, 'exact' => false]);
});
