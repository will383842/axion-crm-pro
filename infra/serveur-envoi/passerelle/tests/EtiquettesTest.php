<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Reponse;
use Passerelle\Sources;

/** ENV-L1-ETIQ : source d'envoi choisie par la passerelle, id_injection transmis, refus fermés. Faux moteur seulement. */
final class EtiquettesTest extends PasserelleTestCase
{
    private const MAIL_FROM = 'rb-0123456789abcdef0123456789abcdef0123456789@bounce.client.example.test';

    private function injecter(array $plus = [], string $entete = ''): Reponse
    {
        $m = "From: <a@client.example.test>\r\nList-Unsubscribe: <mailto:u@client.example.test>\r\n"
            ."List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".$entete.self::alternative();

        return $this->envoyer($this->signer('POST', '/v1/injections', json_encode($plus + [
            'id_injection' => self::ID_1, 'mail_from' => self::MAIL_FROM,
            'rcpt_to' => 'cible@client.example.test', 'message' => base64_encode($m),
        ], JSON_THROW_ON_ERROR)));
    }

    private function assertRefus(int $statut, string $erreur, Reponse $r): void
    {
        $this->assertSame($statut, $r->statut);
        $this->assertSame($erreur, json_decode($r->corps, true)['erreur']);
        $this->assertSame([], $this->kumo->appels);
    }

    public function test_source_unique_et_id_injection_transmis_au_moteur(): void
    {
        $this->assertSame(202, $this->injecter()->statut);
        $this->assertSame('ip-1', $this->kumo->appels[0]['params']['source']);
        $this->assertSame(self::ID_1, $this->kumo->appels[0]['params']['id_injection']);
    }

    public function test_plusieurs_sources_sans_champ_503_puis_champ_accepte(): void
    {
        $this->ecrireSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']);
        $this->assertRefus(503, 'source_requise', $this->injecter());
        $this->assertSame(202, $this->injecter(['source' => 'ip-2', 'id_injection' => self::ID_2])->statut);
        $this->assertSame('ip-2', $this->kumo->appels[0]['params']['source']);
    }

    public function test_source_donnee_par_son_ip(): void
    {
        $this->ecrireSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2', '3' => '2001:db8::1']);
        foreach ([['192.0.2.2', self::ID_1, 'ip-2'], ['2001:DB8:0::1', self::ID_2, '3']] as $i => [$ip, $id, $nom]) {
            $this->assertSame(202, $this->injecter(['source' => $ip, 'id_injection' => $id])->statut);
            $this->assertSame($nom, $this->kumo->appels[$i]['params']['source']);
            $this->assertSame($i === 0 ? '192.0.2.2' : '2001:db8::1', $this->kumo->appels[$i]['params']['ip'], 'IP transmise au moteur');
        }
    }

    public function test_ip_absente_ou_mal_ecrite_422_jamais_une_autre(): void
    {
        foreach (['192.0.2.9', '192.0.2.01', '192.0.2.1 ', '192.0.2.1,192.0.2.2', '0', ''] as $demandee) {
            $this->assertRefus(422, 'source_inconnue', $this->injecter(['source' => $demandee]));
        }
    }

    public function test_ip_dans_une_liste_invalide_503(): void
    {
        $this->ecrireSources(['ip-1' => '192.0.2.1', 'ip-2' => 'pas-une-ip']);
        $this->assertRefus(503, 'sources_invalides', $this->injecter(['source' => '192.0.2.1']));
    }

    public function test_source_inconnue_422(): void
    {
        $this->assertRefus(422, 'source_inconnue', $this->injecter(['source' => 'ip-9']));
    }

    public function test_fichier_des_sources_invalide_echec_ferme(): void
    {
        $neuf = array_combine(array_map(fn (int $i) => "s$i", range(1, 9)), array_fill(0, 9, '192.0.2.1'));
        foreach (['', '{}', '[]', 'x', '{"A.b":"192.0.2.1"}', '{"ip-1":"pas-une-ip"}', json_encode($neuf)] as $contenu) {
            file_put_contents($this->fichierSources, $contenu);
            $this->assertRefus(503, 'sources_invalides', $this->injecter());
        }
        unlink($this->fichierSources);
        $this->assertRefus(503, 'sources_invalides', $this->injecter());
        $this->expectException(\RuntimeException::class);
        (new Sources($this->fichierSources))->choisir(null);
    }

    public function test_controle_des_ip_meme_table_de_cas_que_le_lua(): void
    {
        $lignes = array_filter(explode("\n", (string) file_get_contents(__DIR__.'/../../tests/cas-ip.txt')), static fn (string $l): bool => $l !== '' && $l[0] !== '#');
        $this->assertGreaterThan(20, count($lignes));
        foreach ($lignes as $ligne) {
            [$attendu, $ip] = explode(' ', $ligne, 2);
            $this->ecrireSources(['ip-1' => $ip]);
            $this->assertSame($attendu === 'ok', (new Sources($this->fichierSources))->etat()['valide'], $ligne);
        }
    }

    public function test_injection_retient_les_noms_pour_une_pause(): void
    {
        $this->ecrireSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']);
        $this->injecter(['source' => 'ip-2']);
        $this->assertSame(['ip-1.192-0-2-1', 'ip-2.192-0-2-2'], $this->stockage->sourcesVues());
    }

    public function test_espace_en_pause_503(): void
    {
        $this->stockage->noterSuspension(self::WS_A, 'susp-1');
        $this->assertRefus(503, 'espace_en_pause', $this->injecter());
        $this->stockage->lever(self::WS_A, 'susp-1');
        $this->assertSame(202, $this->injecter()->statut);
    }

    public function test_etiquettes_presentes_dans_le_message_422(): void
    {
        foreach (["X-Tenant: autre\r\n", "x-campaign : autre\r\n"] as $entete) {
            $this->assertRefus(422, 'conformite', $this->injecter([], $entete));
        }
    }
}
