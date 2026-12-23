<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Kumo;
use Passerelle\KumoHttp;
use Passerelle\Passerelle;
use Passerelle\Reponse;
use Passerelle\Sources;
use Passerelle\Stockage;

/**
 * Reprise d'une injection après une attente (503) : même identifiant, message RECOMPOSÉ (autre Message-ID). Vraie classe
 * KumoHttp contre un faux moteur local. Règle : jamais deux envois ; une panne met en attente.
 */
final class RepriseTest extends PasserelleTestCase
{
    /** @var list<resource> */
    private array $processus = [];

    private string $journal;

    private int $port;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journal = $this->fichier.'.journal';
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s); // port libre : tant que rien n'y écoute, la connexion est refusée
        $this->brancher(new KumoHttp('http://127.0.0.1:'.$this->port, $this->stockage, new Sources($this->fichierSources)));
    }

    protected function tearDown(): void
    {
        foreach ($this->processus as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        @unlink($this->journal);
        @unlink($this->journal.'.susp');
        parent::tearDown();
    }

    private function brancher(Kumo $kumo): void
    {
        $this->passerelle = new Passerelle($this->stockage, $kumo, [self::WS_A => self::CLE_A], fn (): int => $this->maintenant,
            static fn (int $ms) => null, limites: $this->fichierLimites, sources: new Sources($this->fichierSources));
    }

    /** @param list<string> $commande */
    private function lancer(array $commande, string $mode = 'ok'): void
    {
        $p = proc_open([PHP_BINARY, ...$commande], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubes, null,
            ['FAUX_KUMO_JOURNAL' => $this->journal, 'FAUX_KUMO_MODE' => $mode, 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($p);
        $this->processus[] = $p;
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $this->port, $e, $m, 0.1);
            if ($c !== false) {
                fclose($c);

                return;
            }
            usleep(50_000);
        }
        $this->fail('faux moteur non démarré');
    }

    private function moteur(string $mode = 'ok'): void
    {
        $this->lancer(['-S', '127.0.0.1:'.$this->port, __DIR__.'/faux-kumomta/routeur.php'], $mode);
    }

    /** Injections REÇUES par le moteur (qu'il ait répondu ou non). */
    private function recues(): int
    {
        return substr_count((string) @file_get_contents($this->journal), '/api/inject/v1');
    }

    private function injecter(string $messageId): Reponse
    {
        $m = "From: <a@client.example.test>\r\nMessage-ID: <{$messageId}@client.example.test>\r\nList-Unsubscribe: <mailto:u@client.example.test>\r\n"
            ."List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".self::alternative();

        return $this->envoyer($this->signer('POST', '/v1/injections', json_encode([
            'id_injection' => self::ID_1, 'mail_from' => 'rb-0123456789abcdef0123456789abcdef0123456789@bounce.client.example.test',
            'rcpt_to' => 'cible@client.example.test', 'message' => base64_encode($m),
        ], JSON_THROW_ON_ERROR)));
    }

    private function assertReponse(int $statut, ?string $erreur, Reponse $r): void
    {
        $this->assertSame([$statut, $erreur], [$r->statut, json_decode($r->corps, true)['erreur'] ?? null]);
    }

    public function test_503_moteur_eteint_puis_meme_id_autre_message_id_202_un_seul_message(): void
    {
        $this->assertReponse(503, 'indisponible', $this->injecter('jour-1')); // connexion refusée : rien n'est parti
        $this->moteur();
        $this->maintenant += 86_400;
        $this->assertReponse(202, null, $this->injecter('jour-2'));
        // Issue connue : un troisième corps est refusé, le même est rejoué ; jamais un second envoi.
        $this->assertReponse(409, 'id_injection_deja_utilise', $this->injecter('jour-3'));
        $this->assertReponse(202, null, $this->injecter('jour-2'));
        $this->assertSame(1, $this->recues());
    }

    public function test_503_pause_ou_sources_puis_meme_id_autre_message_id_202(): void
    {
        $this->moteur();
        $this->stockage->noterSuspension(self::WS_A, 'susp-1');
        $this->assertReponse(503, 'espace_en_pause', $this->injecter('jour-1'));
        $this->stockage->lever(self::WS_A, 'susp-1');
        file_put_contents($this->fichierSources, 'illisible');
        $this->assertReponse(503, 'sources_invalides', $this->injecter('jour-2'));
        $this->ecrireSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']);
        $this->assertReponse(503, 'source_requise', $this->injecter('jour-3'));
        $this->ecrireSources(['ip-1' => '192.0.2.1']);
        $this->assertReponse(202, null, $this->injecter('jour-4'));
        $this->assertSame(1, $this->recues());
    }

    public function test_moteur_lent_504_jamais_de_second_appel(): void
    {
        $this->moteur('lent'); // répond en 8 s, KumoHttp abandonne à 5 s : le moteur A le message
        $this->assertReponse(504, 'issue_incertaine', $this->injecter('jour-1'));
        $this->maintenant += 86_400;
        $this->assertReponse(504, 'issue_incertaine', $this->injecter('jour-1'));
        $this->assertReponse(409, 'id_injection_deja_utilise', $this->injecter('jour-2'));
        $this->assertSame(1, $this->recues());
    }

    public function test_coupure_apres_connexion_504_jamais_de_second_appel(): void
    {
        $this->lancer(['-r', '$s = stream_socket_server("tcp://127.0.0.1:'.$this->port.'"); while ($c = stream_socket_accept($s, 60)) {'
            .' if (($l = (string) fread($c, 65536)) !== "") { file_put_contents(getenv("FAUX_KUMO_JOURNAL"), strtok($l, "\r")."\n", FILE_APPEND); } fclose($c); }']);
        $this->assertReponse(504, 'issue_incertaine', $this->injecter('jour-1'));
        $this->maintenant += 86_400;
        $this->assertReponse(409, 'id_injection_deja_utilise', $this->injecter('jour-2'));
        $this->assertSame(1, $this->recues());
    }

    public function test_delai_de_connexion_depasse_reste_indisponible_et_reprenable(): void
    {
        // File d'attente du port pleine : la connexion n'aboutit jamais, donc aucun octet du message n'est parti.
        $plein = stream_socket_server('tcp://127.0.0.1:'.$this->port, $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 0]]));
        $clients = [];
        for ($i = 0; $i < 3; $i++) {
            $clients[] = @stream_socket_client('tcp://127.0.0.1:'.$this->port, $e, $m, 0.2);
        }
        $this->assertReponse(503, 'indisponible', $this->injecter('jour-1'));
        array_map(static fn ($c) => is_resource($c) && fclose($c), $clients);
        fclose($plein);
        $this->moteur();
        $this->assertReponse(202, null, $this->injecter('jour-2'));
        $this->assertSame(1, $this->recues());
    }

    public function test_reservation_abandonnee_apres_l_appel_jamais_reexecutee(): void
    {
        $this->moteur();
        $corps = 'e';
        $this->stockage->reserverInjection(self::WS_A, self::ID_1, $corps); // processus tué : ni rendue, ni terminée
        $this->maintenant += Stockage::DELAI_RESERVATION + 1;
        $this->assertReponse(409, 'id_injection_deja_utilise', $this->injecter('jour-2')); // autre corps
        $this->assertSame('incertaine', $this->stockage->reserverInjection(self::WS_A, self::ID_1, $corps)['action']); // même corps
        $this->assertSame(0, $this->recues());
    }

    public function test_reponse_du_moteur_connue_mais_base_en_panne_jamais_503(): void
    {
        // Le moteur accepte, puis l'écriture de l'issue échoue : dire « indisponible » ferait repartir le message.
        $this->brancher($this->kumo);
        $this->kumo->pendant = fn () => (new \PDO('sqlite:'.$this->fichier))->exec(
            "CREATE TRIGGER panne BEFORE UPDATE ON injections BEGIN SELECT RAISE(ABORT, 'panne'); END");
        $this->assertReponse(202, null, $this->injecter('jour-1'));
        $this->maintenant += 86_400;
        $this->assertReponse(409, 'id_injection_deja_utilise', $this->injecter('jour-2'));
        $this->assertCount(1, $this->kumo->appels);
    }
}
