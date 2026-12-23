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
            ."List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".$entete."\r\nBonjour\r\n";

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
        (new Sources($this->fichierSources))->noms();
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
