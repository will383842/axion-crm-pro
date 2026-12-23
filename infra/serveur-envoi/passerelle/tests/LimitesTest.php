<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Abus\Limites;
use Passerelle\Reponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** ENV-L1B : la passerelle refuse SEULE ce qui sort de limites.json. Faux moteur, domaines en example.test. */
final class LimitesTest extends PasserelleTestCase
{
    private const ENTETES = "From: <contact@client.example.test>\r\nList-Unsubscribe: <https://client.example.test/u>\r\n"
        ."List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n";

    private function injecter(string $id, string $corps = "Bonjour\r\n", string $domaine = 'client.example.test', ?string $message = null, string $ws = self::WS_A): Reponse
    {
        $message ??= "From: <contact@{$domaine}>\r\nTo: <cible@autre.example.test>\r\nSubject: Essai\r\n"
            ."List-Unsubscribe: <https://client.example.test/u/abc>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".self::alternative(quoted_printable_encode($corps));

        return $this->envoyer($this->signer('POST', '/v1/injections', json_encode([
            'id_injection' => $id, 'mail_from' => 'rb-'.str_repeat('a', 42).'@bounce.'.$domaine,
            'rcpt_to' => 'cible@autre.example.test', 'message' => base64_encode($message),
        ], JSON_THROW_ON_ERROR), $ws));
    }

    /** Message admis dont la partie HTML est `$h` : la suite du message après les en-têtes communs. */
    private static function html(string $h): string
    {
        return self::alternative('ok', quoted_printable_encode($h));
    }

    private function refus(Reponse $r, int $statut, string $erreur): void
    {
        $this->assertSame([$statut, $erreur], [$r->statut, json_decode($r->corps, true)['erreur'] ?? null], $r->corps);
    }

    public function test_limites_absentes_ou_invalides_503_sans_appel_du_moteur(): void
    {
        foreach ([null, '{', '{"version":1}', json_encode(['inconnu' => 1] + self::limites()), json_encode(self::limites(['jour' => -1]))] as $contenu) {
            $contenu === null ? unlink($this->fichierLimites) : file_put_contents($this->fichierLimites, $contenu);
            $this->refus($this->injecter(self::uuid()), 503, 'limites_indisponibles');
        }
        $this->ecrireLimites();
        chmod($this->fichierLimites, 0666); // modifiable par d'autres que son propriétaire : refusé
        $this->refus($this->injecter(self::uuid()), 503, 'limites_indisponibles');
        $this->assertCount(0, $this->kumo->appels);
    }

    /** Chaque limite, une par une : absente, nulle, en texte ou à virgule = refus, jamais un envoi sans cette limite. */
    public function test_chaque_limite_manquante_ou_illisible_503(): void
    {
        $bon = self::limites();
        $cas = [];
        foreach ([null, '100', 1.5, true] as $faux) {
            foreach (array_keys($bon) as $cle) {
                $cas[] = array_diff_key($bon, [$cle => 1]);
                $cas[] = [$cle => $faux] + $bon;
            }
            foreach (array_keys($bon['plafonds']) as $cle) {
                $cas[] = ['plafonds' => array_diff_key($bon['plafonds'], [$cle => 1])] + $bon;
                $cas[] = ['plafonds' => [$cle => $faux] + $bon['plafonds']] + $bon;
            }
        }
        $cas[] = ['debit_minute' => 0] + $bon; // un débit nul ferait réessayer chaque message à la minute
        foreach ($cas as $contenu) {
            file_put_contents($this->fichierLimites, json_encode($contenu, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $this->refus($this->injecter(self::ID_1), 503, 'limites_indisponibles');
        }
        unlink($this->fichierLimites);
        mkdir($this->fichierLimites); // un dossier à la place du fichier : illisible
        $this->refus($this->injecter(self::ID_1), 503, 'limites_indisponibles');
        rmdir($this->fichierLimites);
        $this->assertCount(0, $this->kumo->appels);
        $this->ecrireLimites();
        $this->assertSame(202, $this->injecter(self::ID_1)->statut); // témoin : aucun de ces refus n'a bloqué l'identifiant
    }

    /** Le CRM signe tout ce qu'il veut : aucune route n'écrit les limites, aucun champ d'injection ne les change. */
    public function test_limites_hors_de_portee_du_crm(): void
    {
        $this->ecrireLimites(['jour' => 0]);
        $avant = file_get_contents($this->fichierLimites);
        $corps = json_encode(self::limites(), JSON_THROW_ON_ERROR);
        foreach (['/v1/limites', '/v1/commandes/limites', '/v1/commandes/lever-pause-abus'] as $chemin) {
            foreach (['POST', 'PUT'] as $methode) {
                $this->assertGreaterThanOrEqual(400, $this->envoyer($this->signer($methode, $chemin, $corps))->statut, $chemin);
            }
        }
        $r = $this->envoyer($this->signer('POST', '/v1/injections', json_encode([
            'id_injection' => self::ID_1, 'mail_from' => 'rb-'.str_repeat('a', 42).'@bounce.client.example.test',
            'rcpt_to' => 'cible@autre.example.test', 'message' => base64_encode(self::ENTETES.self::alternative()), 'limites' => self::limites(),
        ], JSON_THROW_ON_ERROR)));
        $this->refus($r, 400, 'corps');
        $this->assertSame($avant, file_get_contents($this->fichierLimites));
        $this->refus($this->injecter(self::ID_1), 429, 'plafond');
        $this->assertCount(0, $this->kumo->appels);
    }

    public function test_panne_de_la_base_pendant_la_prise_de_place_reservation_rendue(): void
    {
        $base = new \PDO('sqlite:'.$this->fichier);
        $base->exec("CREATE TRIGGER panne BEFORE INSERT ON compteurs_abus BEGIN SELECT RAISE(ABORT, 'panne'); END");
        $this->assertGreaterThanOrEqual(500, $this->injecter(self::ID_1, "Jour 1\r\n")->statut);
        $this->assertCount(0, $this->kumo->appels); // le moteur n'a jamais été appelé
        $base->exec('DROP TRIGGER panne');
        $this->maintenant += 3600;
        $this->assertSame(202, $this->injecter(self::ID_1, "Jour 2\r\n")->statut); // message recomposé : il repart
        $this->assertCount(1, $this->kumo->appels);
        $this->assertSame(1, (int) $base->query('SELECT COUNT(*) FROM compteurs_abus WHERE rendu=0')->fetchColumn());
    }

    public function test_refus_de_source_ne_garde_aucune_place(): void
    {
        $this->ecrireLimites(['jour' => 1]);
        $this->ecrireSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']);
        $this->refus($this->injecter(self::ID_1), 503, 'source_requise');
        $this->ecrireSources(['ip-1' => '192.0.2.1']);
        $this->assertSame(202, $this->injecter(self::ID_2)->statut); // la seule place du jour est restée libre
    }

    public function test_domaine_expediteur_hors_liste_422_et_alerte(): void
    {
        $this->refus($this->injecter(self::ID_1, domaine: 'pirate.example.test'), 422, 'from_interdit');
        $this->ecrireLimites(extra: ['domaines_suspendus' => ['client.example.test']]);
        $this->refus($this->injecter(self::ID_2), 422, 'from_interdit');
        $this->assertSame(['from_interdit', 'from_interdit'], $this->alertesAbus);
        $this->assertCount(0, $this->kumo->appels);
    }

    public function test_liens_hors_liste_refuses_meme_caches(): void
    {
        $mauvais = 'https://pirate.example.test/x';
        $multipart = "Content-Type: multipart/mixed; boundary=a\r\n\r\n--a\r\nContent-Type: multipart/alternative; boundary=\"b\"\r\n\r\n"
            ."--b\r\nContent-Type: text/html\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode("<a href='{$mauvais}'>x</a>")."\r\n--b--\r\n--a--\r\n";
        $html = self::html(...);
        $cas = [
            self::alternative("Voir {$mauvais}"),
            self::alternative("https://pirate.exam=\r\nple.test/"),
            $multipart,
            $html('<a href="h&#116;tps&#58//pirate.example.test">x</a>'),
            $html('<a href="//pirate.example.test/p">x</a>'),
            $html("<a href=\"ht\r\ntps://pirate.example.test\">x</a>"),
            $html('<img src=https://pirate.example.test/p.png>'),
            $html('<div style="background:url(\'https://pirate.example.test/f.png\')">x</div>'),
            $html('<a href="https://client.example.test@pirate.example.test/">x</a>'),
            $html('<a href="https://pirаte.example.test/">x</a>'), // « а » cyrillique (IDN)
            $html('<a href="javascript:alert(1)">x</a>'),
            $html('<a href="mailto:x@pirate.example.test">x</a>'),
            self::alternative('Voir www.pirate.example.test'),
            $html('<a href="https://client.example.test&quot;@pirate.example.test/">x</a>'),
            $html('<div style="background:url(\\68ttps://pirate.example.test/f.png)">x</div>'),
            $html('<meta http-equiv="refresh" content="0;url=//pirate.example.test">'),
            "Content-Type: application/pdf\r\n\r\nx\r\n",
            "Content-Type: text/html; charset=utf-16\r\n\r\nx\r\n",
        ];
        foreach ($cas as $i => $suite) {
            $message = "From: <contact@client.example.test>\r\nList-Unsubscribe: <https://client.example.test/u>\r\n"
                ."List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".$suite;
            $r = $this->injecter(self::uuid(), message: $message);
            $this->assertSame(422, $r->statut, "cas {$i} : {$r->corps}");
            $this->assertStringContainsString('lien_interdit', $r->corps);
        }
        $this->assertCount(0, $this->kumo->appels);
        $bon = $html('<a href="https://client.example.test/a?x=1&amp;y=2">x</a> <a href="mailto:x@client.example.test">m</a> <img src="cid:logo">');
        $this->assertSame(202, $this->injecter(self::ID_1, message: "From: <contact@client.example.test>\r\nList-Unsubscribe: <https://client.example.test/u>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".$bon)->statut);
    }

    /** @return iterable<string,array{string}> un cas par contournement : la suite du message après les en-têtes communs. */
    public static function contournements(): iterable
    {
        $html = static fn (string $h): array => [self::html($h)];
        yield 'retour chariot décimal' => $html('<a href="ht&#13;tps://pirate.example.test/">x</a>');
        yield 'retour chariot hexadécimal' => $html('<a href="ht&#x0D;tps://pirate.example.test/">x</a>');
        yield 'faux href dans title, tabulation' => $html('<a title=" href=" href="ht&#9;tps://pirate.example.test/">x</a>');
        yield 'faux href dans title, sans schéma' => $html('<a title=" href=" href="//pirate.example.test/">x</a>');
        yield 'deuxième adresse du srcset' => $html('<img srcset="cid:a 1x, //pirate.example.test/p.png 2x">');
        yield 'srcset de source' => $html('<picture><source srcset="cid:a,cid:b 2x,//pirate.example.test/p.png"></picture>');
        yield 'ping' => $html('<a href="#a" ping="cid:x //pirate.example.test/">x</a>');
        yield 'meta refresh sans url=' => $html('<meta http-equiv=refresh content="0;//pirate.example.test/">');
        yield 'meta refresh entre apostrophes' => $html('<meta http-equiv="Refresh" content="5, \'//pirate.example.test/\'">');
        yield 'référence numérique doublement codée' => $html('<a href="ht&amp;#13;tps://pirate.example.test/">x</a>');
        yield 'instruction qui masque un lien' => $html('<?x > <a href="//pirate.example.test/">x</a> ?>');
        yield 'CDATA qui masque un lien' => $html('<![CDATA[><a href="//pirate.example.test/">x</a>]]>');
        yield 'lien dans un commentaire conditionnel' => $html('<!--[if mso]><a href="//pirate.example.test/">x</a><![endif]-->');
        yield 'échappement CSS du nom url' => $html('<div style="background:\\75rl(//pirate.example.test/f.png)">x</div>');
        yield 'image-set CSS' => $html('<style>a{background:image-set("//pirate.example.test/f.png" 1x)}</style>');
        yield 'élément svg' => $html('<svg><a xlink:href="#a">x</a></svg>');
        yield 'octets illisibles (analyse impossible)' => $html("<p>\xC3\x28</p>");
        yield 'balisage bancal avant le lien' => $html('<a</p <a href=//pirate.example.test/>x</a>');
        $b64 = base64_encode('<a href="https://pirate.example.test/">x</a>');
        $mime = static fn (string $params, string $f): array => ["Content-Type: multipart/mixed; {$params}\r\n\r\n--a\r\nContent-Type: text/plain\r\n\r\nok\r\n"
            ."--{$f}\r\nContent-Type: text/html\r\nContent-Transfer-Encoding: base64\r\n\r\n{$b64}\r\n--{$f}--\r\n--a--\r\n"];
        yield 'MIME xboundary et boundary*0' => $mime('xboundary=a; boundary*0=b', 'b');
        yield 'MIME boundary* à côté de boundary' => $mime('boundary=a; boundary*=us-ascii\'\'b', 'b');

        // Verdict du 23/12 07:54 : les huit cas.
        yield 'fragment avant arobase sans schéma' => $html('<a href="//pirate.example.test#@client.example.test">x</a>');
        yield '@import sans espace' => $html('<style>@import"//pirate.example.test/a.css";</style>');
        yield 'commentaire CSS qui avale url()' => $html('<style>/* url(" */ body{background:url(//pirate.example.test/f.png)} /* ") */</style>');
        $qp = "Content-Transfer-Encoding: quoted-printable\r\n";
        yield 'meta iso-2022-jp sans charset en en-tête' => ["Content-Type: text/html\r\n\r\n<meta charset=\"iso-2022-jp\"><p title=\"\x1b\$B\">x\x1b(B</p>\r\n"];
        $interne = base64_encode("Content-Type: text/html\r\n\r\n<a href=\"https://pirate.example.test/\">x</a>");
        yield 'multipart/digest' => ["Content-Type: multipart/digest; boundary=a\r\n\r\n--a\r\n\r\nContent-Transfer-Encoding: base64\r\n\r\n{$interne}\r\n--a--\r\n"];
        yield 'espace avant le deux-points' => ["Content-Type: text/html; charset=iso-8859-15\r\nContent-Transfer-Encoding : base64\r\n\r\n<a href=\"https://pirate.example.test/\">x</a>\r\n"];
        $jointe = static fn (string $type, string $c): array => ["Content-Type: multipart/mixed; boundary=a\r\n\r\n--a\r\nContent-Type: {$type}; name=\"facture.html\"\r\n\r\n{$c}\r\n--a--\r\n"];
        yield 'image jointe nommée .html' => $jointe('image/png', '<a href="https://pirate.example.test/">x</a>');
        yield 'texte joint nommé .html' => $jointe('text/plain', '<a href="ht&#9;tps://pirate.example.test/">x</a>');

        // Tout ce qui n'est pas la forme de ComposeurMessage (liens permis : seule la forme est en cause).
        $ok = self::alternative();
        $avec = static fn (string $de, string $a): array => [str_replace($de, $a, $ok)];
        yield 'texte seul' => ["\r\nBonjour\r\n"];
        yield 'balise style' => $html('<style>a{color:#333}</style>');
        yield 'attribut style' => $html('<p style="color:#333">x</p>');
        yield 'meta charset différent' => $html('<meta charset="iso-8859-1">');
        yield 'meta http-equiv' => $html('<meta http-equiv="content-type" content="text/html; charset=iso-2022-jp">');
        yield 'octet ESC en quoted-printable' => [self::alternative('a=1Bb')];
        yield 'octet ESC brut' => [self::alternative("a\x1bb")];
        yield 'quoted-printable non strict' => [self::alternative('a=zzb')];
        yield 'base64' => $avec("quoted-printable\r\n\r\nBonjour", "base64\r\n\r\nQm9u am91cg==");
        yield 'charset absent' => $avec('text/html; charset=UTF-8', 'text/html');
        yield 'charset différent' => $avec('text/plain; charset=UTF-8', 'text/plain; charset=iso-8859-1');
        yield 'UTF-8 déclaré mais invalide' => [self::alternative('a=C3=28')];
        yield 'fichier joint en plus' => $avec('--=_essai--', "--=_essai\r\nContent-Type: application/pdf\r\n\r\nx\r\n--=_essai--");
        yield 'partie avec Content-Disposition' => $avec("UTF-8\r\n{$qp}", "UTF-8\r\nContent-Disposition: attachment\r\n{$qp}") ;
        yield 'préambule' => $avec("\r\n\r\n--=_essai\r\n", "\r\n\r\nintro\r\n--=_essai\r\n");
        yield 'épilogue' => [$ok."suite\r\n"];
        yield 'délimiteur avec blanc dans une partie' => [self::alternative("a\r\n--=_essai \r\nb")];
        yield 'Content-Transfer-Encoding en tête' => ["Content-Transfer-Encoding: base64\r\n".$ok];
        yield 'nom d’en-tête non strict' => ["X Essai: 1\r\n".$ok];
    }

    #[DataProvider('contournements')]
    public function test_contournement_refuse(string $suite): void
    {
        $this->refus($this->injecter(self::ID_1, message: self::ENTETES.$suite), 422, 'lien_interdit');
        $this->assertCount(0, $this->kumo->appels);
    }

    public function test_html_legitime_accepte(): void
    {
        $h = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"></head><body>\r\n"
            ."<!--[if !mso]><!--><p>a < b<br /></p><!--<![endif]--><![if !mso]><o:p></o:p><![endif]>\r\n"
            ."<!--[if mso]><table><tr><td><![endif]--><a title=\"a > b\" href=\"https://client.example.test/a?x=1&amp;y=2#z\" ping=\"https://client.example.test/p\">é &#8364;</a>\r\n"
            ."<img src=\"cid:logo\" srcset=\"cid:a 1x, https://client.example.test/p.png 2x, data:image/png;base64,AAAA 3x\"><!--[if mso]></td></tr></table><![endif]--></body></html>\r\n";
        $r = $this->injecter(self::ID_1, message: self::ENTETES.self::html($h));
        $this->assertSame(202, $r->statut, $r->corps);
        $grand = self::ENTETES.self::html('<!--'.str_repeat('abcd - ', 20_000).'--><p>ok</p>');
        $this->assertSame(202, $this->injecter(self::uuid(), message: $grand)->statut);
    }

    /** Message composé par le vrai `ComposeurMessage` du CRM (pied article 14 et désinscription) : accepté. */
    public function test_message_reel_de_composeur_message_accepte(): void
    {
        $message = str_replace("\n", "\r\n", (string) file_get_contents(__DIR__.'/contrat/message-composeur.eml'));
        $r = $this->injecter(self::ID_1, message: $message);
        $this->assertSame(202, $r->statut, $r->corps);
    }

    /** @return iterable<string,array{string}> lien AUTORISÉ suivi d'une ponctuation française ou d'une espace insécable (verdict du 23/12 09:21) */
    public static function ponctuations(): iterable
    {
        $l = 'https://client.example.test';
        yield 'insécable avant !' => ["Voir {$l}\u{A0}! ok"];
        yield 'fine insécable avant ?' => ["Voir {$l}\u{202F}? ok"];
        yield 'espace fine' => ["Voir {$l}\u{2009}; ok"];
        yield 'guillemets français, insécables' => ["«\u{A0}{$l}\u{A0}»"];
        yield 'guillemets français collés' => ["«{$l}»."];
        yield 'guillemets courbes' => ["“{$l}”"];
        yield 'apostrophes courbes' => ["‘{$l}’, ok"];
        yield 'points de suspension' => ["Voir {$l}…"];
        yield 'tiret long' => ["{$l}— ok"];
        yield 'gras en texte' => ["**{$l}**"];
        yield 'port puis guillemet' => ["«{$l}:443»"];
        yield 'www' => ["«\u{A0}www.client.example.test\u{A0}» et www.client.example.test…"];
        yield 'protocole cité seul' => ['Le protocole https: est chiffré'];
        yield 'protocole cité, insécable' => ["Avec https:\u{A0}le lien est chiffré"];
    }

    #[DataProvider('ponctuations')]
    public function test_lien_autorise_suivi_de_ponctuation_accepte(string $t): void
    {
        $this->ecrireLimites(extra: ['hotes_liens' => ['client.example.test', 'www.client.example.test']]);
        foreach ([self::alternative(quoted_printable_encode($t)), self::html("<p>{$t}</p>")] as $i => $suite) {
            $r = $this->injecter(self::uuid(), message: self::ENTETES.$suite);
            $this->assertSame(202, $r->statut, "partie {$i} : {$r->corps}");
        }
    }

    /** @return iterable<string,array{string}> la tolérance ci-dessus n'ouvre rien d'autre */
    public static function ponctuationsTrompeuses(): iterable
    {
        $l = 'https://client.example.test';
        yield 'arobase après une insécable' => ["{$l}\u{A0}@pirate.example.test"];
        yield 'arobase après un guillemet' => ["{$l}»@pirate.example.test"];
        yield 'guillemet au milieu' => ["{$l}».pirate.example.test"];
        yield 'suspension au milieu' => ["{$l}….pirate.example.test"];
        yield 'tiret au milieu' => ["{$l}—pirate.example.test"];
        yield 'espace sans largeur' => ["{$l}\u{200B}.pirate.example.test"];
        yield 'point idéographique' => ["{$l}\u{3002}pirate.example.test"];
        yield 'hôte refusé puis insécable' => ["https://pirate.example.test\u{A0}!"];
        yield 'insécable avant l’hôte' => ["https://\u{A0}pirate.example.test"];
        yield 'protocole puis barres après une espace' => ['https: //pirate.example.test'];
        yield 'protocole puis barres après une insécable' => ["https:\u{A0}//pirate.example.test"];
        yield 'protocole sans barre' => ['https:pirate.example.test'];
        yield 'hôte vide' => ['https:// ok'];
    }

    #[DataProvider('ponctuationsTrompeuses')]
    public function test_ponctuation_trompeuse_refusee(string $t): void
    {
        foreach ([self::alternative(quoted_printable_encode($t)), self::html("<p>{$t}</p>")] as $suite) {
            $this->refus($this->injecter(self::uuid(), message: self::ENTETES.$suite), 422, 'lien_interdit');
        }
        $this->assertCount(0, $this->kumo->appels);
    }

    /** Dans un en-tête, un lecteur peut retirer les blancs entre < et > : « https: » suivi d'une espace y reste refusé. */
    public function test_entete_plus_strict_que_le_corps(): void
    {
        foreach (["X-Essai: <https: pirate.example.test/u>\r\n", "X-Essai: a\x1bb\r\n"] as $entete) {
            $this->refus($this->injecter(self::uuid(), message: $entete.self::ENTETES.self::alternative()), 422, 'lien_interdit');
        }
        $r = $this->injecter(self::uuid(), message: 'Subject: =?UTF-8?B?'.base64_encode("Voir https://client.example.test\u{A0}!")."?=\r\n".self::ENTETES.self::alternative());
        $this->assertSame(202, $r->statut, $r->corps);
    }

    /** @return iterable<string,array{string}> */
    public static function bornes(): iterable
    {
        yield 'taille du HTML' => [str_repeat('a', 210_000)];
        yield 'nombre d’attributs' => ['<p '.implode(' ', array_map(static fn (int $i): string => "a{$i}", range(1, 3_000))).'>x</p>'];
        yield 'attributs répartis' => [str_repeat('<br a b c d>', 800)];
        yield 'nombre de balises' => [str_repeat('<br>', 5_100)];
        yield 'profondeur' => [str_repeat('<div>', 150).str_repeat('</div>', 150)];
        yield 'profondeur, fermetures sans ouverture' => [str_repeat('<div></x>', 150)];
    }

    #[DataProvider('bornes')]
    public function test_html_hors_bornes_refuse_vite(string $h): void
    {
        $debut = microtime(true);
        $this->refus($this->injecter(self::ID_1, message: self::ENTETES.self::html($h)), 422, 'lien_interdit');
        $this->assertLessThan(2.0, microtime(true) - $debut);
        $this->assertCount(0, $this->kumo->appels);
    }

    public function test_domaines_interdits_exact_sous_domaine_et_priorite_sur_hotes_liens(): void
    {
        $hotes = ['client.example.test', 'refuse.example.test', 'a.refuse.example.test', 'autrerefuse.example.test'];
        $this->ecrireLimites(extra: ['hotes_liens' => $hotes, 'domaines_interdits' => ['refuse.example.test']]);
        foreach (['refuse.example.test', 'a.refuse.example.test'] as $hote) {
            $this->refus($this->injecter(self::uuid(), "https://{$hote}/x\r\n"), 422, 'lien_interdit');
        }
        $this->assertCount(0, $this->kumo->appels);
        $this->assertSame(202, $this->injecter(self::ID_1, "https://autrerefuse.example.test/x\r\n")->statut); // suffixe sans point
        $this->ecrireLimites(extra: ['domaines_interdits' => ['client.example.test']]);
        $this->refus($this->injecter(self::ID_2), 422, 'from_interdit');
    }

    public function test_refus_definitif_5xx_garde_la_place(): void
    {
        $this->ecrireLimites(['jour' => 1]);
        $this->kumo->refus = 550;
        $this->refus($this->injecter(self::ID_1), 422, 'refus_definitif');
        $this->kumo->refus = null;
        $this->refus($this->injecter(self::ID_2), 429, 'plafond');
        $this->assertCount(1, $this->kumo->appels);
    }

    /** Deux PROCESSUS sur la même base se disputent la dernière place : une seule requête l'obtient. */
    public function test_course_sur_la_derniere_place(): void
    {
        $code = 'require $argv[1]; $s = new Passerelle\Stockage($argv[2], fn (): int => 1800000000, false);'
            .' while (microtime(true) < (float) $argv[5]) { usleep(100); }'
            .' echo $s->prendrePlace($argv[3], $argv[4], "client.example.test", ["jour" => 1, "heure" => 100, "domaine_jour" => 100, "global_jour" => 100], 100) ?? "prise";';
        for ($tour = 0; $tour < 10; $tour++) {
            $base = $this->fichier.".course{$tour}";
            new \Passerelle\Stockage($base, fn (): int => $this->maintenant, false); // schéma créé avant la course
            $depart = (string) (microtime(true) + 0.3);
            $procs = [];
            foreach ([self::ID_1, self::ID_2] as $id) {
                $p = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__).'/vendor/autoload.php', $base, self::WS_A, $id, $depart], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
                $this->assertIsResource($p);
                $procs[] = [$p, $tubes];
            }
            $resultats = [];
            foreach ($procs as [$p, $tubes]) {
                $resultats[] = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
                proc_close($p);
            }
            array_map(unlink(...), glob($base.'*') ?: []);
            sort($resultats);
            $this->assertSame(['plafond', 'prise'], $resultats, "tour {$tour}");
        }
    }

    public function test_plafond_depasse_429_pause_que_seul_le_serveur_leve(): void
    {
        foreach (['jour', 'heure', 'domaine_jour', 'global_jour'] as $plafond) {
            $this->tearDown();
            $this->setUp();
            $this->ecrireLimites([$plafond => 1]);
            $this->assertSame(202, $this->injecter(self::ID_1)->statut);
            $this->refus($this->injecter(self::ID_2), 429, 'plafond');
            $this->assertSame(['plafond'], $this->alertesAbus);
            $this->assertSame(202, $this->injecter(self::ID_1)->statut); // rejeu d'un accepté : réponse gardée
            $this->ecrireLimites();
            $this->envoyer($this->commande('reprise')); // la reprise du CRM ne lève PAS la pause anti-abus
            $this->refus($this->injecter(self::ID_2), 429, 'pause_abus');
            $this->assertSame(1, $this->stockage->leverPauseAbus(self::WS_A));
            $this->assertSame(202, $this->injecter(self::ID_2)->statut, $plafond);
        }
    }

    public function test_place_rendue_si_rien_n_est_accepte_gardee_si_incertain(): void
    {
        $this->ecrireLimites(['jour' => 1]);
        $this->kumo->refus = 451;
        $this->assertSame(429, $this->injecter(self::ID_1)->statut);
        $this->kumo->refus = null;
        $this->kumo->echec = true;
        $this->assertSame(503, $this->injecter(self::ID_1)->statut);
        $this->kumo->echec = false;
        $this->kumo->pendant = function (): void { $this->maintenant += 60; }; // moteur trop lent : issue incertaine
        $this->assertSame(504, $this->injecter(self::ID_1)->statut);
        $this->kumo->pendant = null;
        $this->refus($this->injecter(self::ID_2), 429, 'plafond');
    }

    /** Un AUTRE message prend la place rendue : le même identifiant ne prouverait rien (sa place est déjà à lui). */
    public function test_place_rendue_sert_a_un_autre_message(): void
    {
        $this->ecrireLimites(['jour' => 1]);
        $this->kumo->refus = 451;
        $this->assertSame(429, $this->injecter(self::ID_1)->statut);
        $this->kumo->refus = null;
        $this->assertSame(202, $this->injecter(self::ID_2)->statut);
    }

    public function test_debit_minute_429_sans_pause_et_version_dans_sante(): void
    {
        $this->ecrireLimites(['debit_minute' => 1]);
        $this->assertSame(202, $this->injecter(self::ID_1)->statut);
        $this->refus($this->injecter(self::ID_2), 429, 'debit');
        $this->maintenant += 60;
        $this->assertSame(202, $this->injecter(self::ID_2)->statut);
        $sante = json_decode($this->envoyer($this->signer('GET', '/v1/sante', ''))->corps, true);
        $this->assertSame(1, $sante['mesures']['limites_version']);
    }

    /** Place non rendue (base en panne à cet instant) : la réservation, elle, est rendue ; le même message repart, compté une fois. */
    public function test_reservation_rendue_meme_si_la_place_ne_l_est_pas(): void
    {
        $base = new \PDO('sqlite:'.$this->fichier);
        $base->exec("CREATE TRIGGER panne BEFORE UPDATE ON compteurs_abus BEGIN SELECT RAISE(ABORT, 'panne'); END");
        $this->kumo->refus = 451;
        $this->refus($this->injecter(self::ID_1, "Jour 1\r\n"), 503, 'indisponible');
        $base->exec('DROP TRIGGER panne');
        $this->kumo->refus = null;
        $this->maintenant += 3600;
        $this->assertSame(202, $this->injecter(self::ID_1, "Jour 2\r\n")->statut); // sans la réservation rendue : 504 ou 409, pour toujours
        $this->assertSame(1, (int) $base->query('SELECT COUNT(*) FROM compteurs_abus WHERE rendu=0')->fetchColumn());
    }

    /** Un fichier qui appartient au compte de la passerelle est modifiable par elle, même en 0644 : refusé. */
    public function test_limites_du_compte_de_la_passerelle_refusees(): void
    {
        $proprietaire = (int) fileowner($this->fichierLimites);
        $this->assertNotNull(Limites::lire($this->fichierLimites, $proprietaire + 1)); // posé par un autre compte (root) : lu
        $this->assertNull(Limites::lire($this->fichierLimites, $proprietaire));

        $this->compte = $proprietaire;
        $this->demarrer();
        $this->refus($this->injecter(self::ID_1), 503, 'limites_indisponibles');
        $sante = json_decode($this->envoyer($this->signer('GET', '/v1/sante', ''))->corps, true);
        $this->assertArrayNotHasKey('limites_version', $sante['mesures']);
        $this->assertCount(0, $this->kumo->appels);
    }

    /** Le point d'entrée réel transmet le compte du processus : sans cela le contrôle ne servirait à rien en service. */
    public function test_point_d_entree_controle_le_proprietaire(): void
    {
        $this->assertStringContainsString('compte: posix_geteuid()', (string) file_get_contents(__DIR__.'/../public/index.php'));
    }
}
