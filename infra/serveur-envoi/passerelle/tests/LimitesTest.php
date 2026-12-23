<?php

declare(strict_types=1);

namespace Passerelle\Tests;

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
            ."List-Unsubscribe: <https://client.example.test/u/abc>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n\r\n".$corps;

        return $this->envoyer($this->signer('POST', '/v1/injections', json_encode([
            'id_injection' => $id, 'mail_from' => 'rb-'.str_repeat('a', 42).'@bounce.'.$domaine,
            'rcpt_to' => 'cible@autre.example.test', 'message' => base64_encode($message),
        ], JSON_THROW_ON_ERROR), $ws));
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
        $html = static fn (string $h): string => "Content-Type: text/html; charset=utf-8\r\n\r\n".$h."\r\n";
        $cas = [
            "\r\nVoir {$mauvais}\r\n",
            "Content-Transfer-Encoding: quoted-printable\r\n\r\nhttps://pirate.exam=\r\nple.test/\r\n",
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
            "\r\nVoir www.pirate.example.test\r\n",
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
        $html = static fn (string $h): array => ["Content-Type: text/html; charset=utf-8\r\n\r\n".$h."\r\n"];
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
    }

    #[DataProvider('contournements')]
    public function test_contournement_refuse(string $suite): void
    {
        $this->refus($this->injecter(self::ID_1, message: self::ENTETES.$suite), 422, 'lien_interdit');
        $this->assertCount(0, $this->kumo->appels);
    }

    public function test_html_legitime_accepte(): void
    {
        $h = "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><style>a{color:#333;background:url(cid:f)}</style></head><body>\r\n"
            ."<!--[if !mso]><!--><p>a < b<br /></p><!--<![endif]--><![if !mso]><o:p></o:p><![endif]>\r\n"
            ."<!--[if mso]><table><tr><td><![endif]--><a title=\"a > b\" href=\"https://client.example.test/a?x=1&amp;y=2#z\" ping=\"https://client.example.test/p\">é &#8364;</a>\r\n"
            ."<img src=\"cid:logo\" srcset=\"cid:a 1x, https://client.example.test/p.png 2x, data:image/png;base64,AAAA 3x\"><!--[if mso]></td></tr></table><![endif]--></body></html>\r\n";
        $r = $this->injecter(self::ID_1, message: self::ENTETES."Content-Type: text/html; charset=utf-8\r\n\r\n".$h);
        $this->assertSame(202, $r->statut, $r->corps);
        $grand = self::ENTETES."Content-Type: text/html\r\n\r\n<!--".str_repeat('abcd - ', 100_000)."--><p>ok</p>\r\n";
        $this->assertSame(202, $this->injecter(self::uuid(), message: $grand)->statut);
        $latin = self::ENTETES."Content-Type: text/html; charset=iso-8859-1\r\n\r\n<p>Activit\xE9</p>\r\n";
        $this->assertSame(202, $this->injecter(self::ID_2, message: $latin)->statut);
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
}
