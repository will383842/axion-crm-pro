<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Reponse;

/** ENV-L1B : la passerelle refuse SEULE ce qui sort de limites.json. Faux moteur, domaines en example.test. */
final class LimitesTest extends PasserelleTestCase
{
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
