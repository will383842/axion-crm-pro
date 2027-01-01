<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Injection\RefusKumo;
use Passerelle\Kumo;
use Passerelle\KumoHttp;
use Passerelle\Sources;
use Passerelle\Stockage;
use PHPUnit\Framework\TestCase;

final class KumoHttpTest extends TestCase
{
    private const WS_A = '11111111-1111-4111-8111-111111111111';

    private const WS_B = '22222222-2222-4222-8222-222222222222';

    private const INJ = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    /** @var resource|null */
    private $serveur;

    private string $journal;

    private string $base;

    private string $db;

    private Stockage $stockage;

    protected function setUp(): void
    {
        $this->journal = sys_get_temp_dir().'/fk-'.bin2hex(random_bytes(6)).'.log';
        $this->db = sys_get_temp_dir().'/fk-'.bin2hex(random_bytes(6)).'.sqlite';
        $this->stockage = new Stockage($this->db, fn (): int => 1_800_000_000, false);
    }

    private function sources(): Sources
    {
        if (! is_file($this->db.'.sources')) {
            file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-1' => '192.0.2.1']));
        }

        return new Sources($this->db.'.sources');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->serveur)) {
            proc_terminate($this->serveur);
            proc_close($this->serveur);
        }
        foreach ([$this->journal, $this->db, $this->db.'-wal', $this->db.'-shm', $this->db.'.sources', $this->journal.'.susp'] as $f) {
            @unlink($f);
        }
    }

    private function demarrer(string $mode = 'ok'): KumoHttp
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);
        $this->serveur = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__.'/faux-kumomta/routeur.php'], [], $pipes, null,
            ['FAUX_KUMO_JOURNAL' => $this->journal, 'FAUX_KUMO_MODE' => $mode, 'PATH' => (string) getenv('PATH')],
        );
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $e, $m, 0.1);
            if ($c !== false) {
                fclose($c);
                break;
            }
            usleep(50_000);
        }
        $this->base = "http://127.0.0.1:$port";

        return new KumoHttp($this->base, $this->stockage, $this->sources());
    }

    /** @return list<array{methode:string,chemin:string,corps:mixed}> */
    private function requetes(): array
    {
        if (! is_file($this->journal)) {
            return [];
        }

        return array_map(fn (string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($this->journal)))));
    }

    public function test_injection_envoie_inject_v1_avec_campagne(): void
    {
        $k = $this->demarrer();
        $k->executer(self::WS_A, 'injecter', ['mail_from' => 'a@example.test', 'rcpt_to' => 'b@example.test', 'message' => "Subject: x\r\n\r\nhi", 'id_injection' => self::INJ, 'source' => 'ip-1', 'ip' => '192.0.2.1', 'nom' => 's-ip-1.example.test']);
        $r = $this->requetes();
        $this->assertCount(1, $r);
        $this->assertSame('/api/inject/v1', $r[0]['chemin']);
        $this->assertSame('a@example.test', $r[0]['corps']['envelope_sender']);
        $this->assertSame([['email' => 'b@example.test']], $r[0]['corps']['recipients']); // le moteur refuse une chaîne (422)
        $this->assertSame('Static', $r[0]['corps']['template_dialect']); // jamais un gabarit : « {{ x }} » part tel quel
        $this->assertFalse($r[0]['corps']['trace_headers']['supplemental_header']); // pas de X-KumoRef
        $this->assertStringContainsString('X-Campaign: '.self::INJ, json_encode($r[0]['corps']));
        // En-têtes ajoutés EN TÊTE du bloc d'en-têtes : aucune ligne vide avant ceux du message.
        $this->assertSame('X-Tenant: '.self::WS_A.".ip-1.192-0-2-1\r\nX-Campaign: ".self::INJ."\r\nX-Nom-Annonce: s-ip-1.example.test\r\nSubject: x\r\n\r\nhi", $r[0]['corps']['content']);
    }

    public function test_faux_moteur_refuse_un_destinataire_en_chaine_comme_le_vrai(): void
    {
        $this->demarrer();
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json',
            'content' => '{"envelope_sender":"a@example.test","recipients":["b@example.test"],"content":"x"}', 'ignore_errors' => true]]);
        file_get_contents($this->base.'/api/inject/v1', false, $ctx);
        $this->assertStringContainsString(' 422', $http_response_header[0]);
    }

    public function test_injection_5xx_est_une_exception_jamais_acceptee(): void
    {
        $k = $this->demarrer('500');
        $this->expectException(\RuntimeException::class);
        $k->executer(self::WS_A, 'injecter', ['mail_from' => 'a@example.test', 'rcpt_to' => 'b@example.test', 'message' => 'x', 'id_injection' => self::INJ, 'source' => 'ip-1', 'ip' => '192.0.2.1', 'nom' => 's-ip-1.example.test']);
    }

    public function test_injection_4xx_est_un_refus_definitif(): void
    {
        $k = $this->demarrer('400');
        try {
            $k->executer(self::WS_A, 'injecter', ['mail_from' => 'a@example.test', 'rcpt_to' => 'b@example.test', 'message' => 'x', 'id_injection' => self::INJ, 'source' => 'ip-1', 'ip' => '192.0.2.1', 'nom' => 's-ip-1.example.test']);
            $this->fail('refus attendu');
        } catch (RefusKumo $e) {
            $this->assertFalse($e->temporaire());
        }
    }

    public function test_connexion_refusee_est_une_exception(): void
    {
        $k = new KumoHttp('http://127.0.0.1:1', $this->stockage, $this->sources());
        $this->expectException(\RuntimeException::class);
        $k->executer(self::WS_A, 'pause', []);
    }

    public function test_pause_deux_fois_deux_suspensions_puis_reprise_deux_delete(): void
    {
        $k = $this->demarrer();
        $k->executer(self::WS_A, 'pause', []);
        $k->executer(self::WS_A, 'pause', []);
        $r = $this->requetes();
        $this->assertCount(2, $r);
        foreach ($r as $q) {
            $this->assertSame('/api/admin/suspend/v1', $q['chemin']);
            $this->assertSame(self::WS_A.'.ip-1.192-0-2-1', $q['corps']['tenant']);
        }
        $this->assertCount(2, $this->stockage->suspensionsActives(self::WS_A));
        $this->assertSame(['levees' => 2], $k->executer(self::WS_A, 'reprise', []));
        $r = $this->requetes();
        $this->assertCount(4, $r);
        $this->assertSame('DELETE', $r[2]['methode']);
        $this->assertSame('DELETE', $r[3]['methode']);
        $this->assertSame([], $this->stockage->suspensionsActives(self::WS_A));
    }

    /** @return array<string,string> suspensions encore actives côté (faux) moteur, tenant => id */
    private function suspensionsDuMoteur(): array
    {
        return (array) json_decode((string) @file_get_contents($this->journal.'.susp'), true);
    }

    public function test_reprise_404_suspension_expiree_notee_levee_et_suite(): void
    {
        $k = $this->demarrer();
        $this->stockage->noterSuspension(self::WS_A, 'susp-expiree'); // inconnue du moteur : 30 j passés ou redémarrage
        $k->executer(self::WS_A, 'pause', []);
        $this->assertSame(['levees' => 2], $k->executer(self::WS_A, 'reprise', []));
        $this->assertSame([], $this->stockage->suspensionsActives(self::WS_A));
        $this->assertSame([], $this->suspensionsDuMoteur());
    }

    public function test_reprise_autre_erreur_leve_les_suivantes_puis_signale(): void
    {
        $k = $this->demarrer('refus_delete_ip1');
        file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']));
        $k->executer(self::WS_A, 'pause', []);
        try {
            $k->executer(self::WS_A, 'reprise', []);
            $this->fail('échec attendu');
        } catch (\RuntimeException $e) {
            $this->assertSame('kumo_injoignable', $e->getMessage());
        }
        $this->assertSame([self::WS_A.'.ip-1.192-0-2-1'], array_keys($this->suspensionsDuMoteur())); // ip-2 est levée
        $this->assertSame(array_values($this->suspensionsDuMoteur()), $this->stockage->suspensionsActives(self::WS_A));
    }

    public function test_suspension_notee_perimee_nouvelle_pause_rappelle_kumo(): void
    {
        $k = $this->demarrer();
        // miroir local « suspendu » depuis plus de 30 jours, KumoMTA l'a oubliée : l'arrêt doit quand même repartir
        $this->stockage->noterSuspension(self::WS_A, 'susp-ancienne');
        $rep = $k->executer(self::WS_A, 'pause', []);
        $r = $this->requetes();
        $this->assertCount(1, $r);
        $this->assertSame('POST', $r[0]['methode']);
        $this->assertSame('/api/admin/suspend/v1', $r[0]['chemin']);
        $this->assertTrue($rep['suspendue']);
        $this->assertArrayNotHasKey('deja', $rep);
    }

    public function test_reprise_delete_avec_id_note_puis_ne_refait_rien(): void
    {
        $k = $this->demarrer();
        $k->executer(self::WS_A, 'pause', []);
        $id = $this->stockage->suspensionsActives(self::WS_A)[0];
        $k->executer(self::WS_A, 'reprise', []);
        $k->executer(self::WS_A, 'reprise', []);
        $r = $this->requetes();
        $this->assertCount(2, $r);
        $this->assertSame('DELETE', $r[1]['methode']);
        $this->assertSame($id, $r[1]['corps']['id']);
        $this->assertSame([], $this->stockage->suspensionsActives(self::WS_A));
    }

    public function test_reprise_sans_pause_zero_requete(): void
    {
        $k = $this->demarrer();
        $this->assertSame(['levees' => 0], $k->executer(self::WS_A, 'reprise', []));
        $this->assertCount(0, $this->requetes());
    }

    public function test_reprise_d_un_arret_durable_exige_une_reponse_du_moteur_et_leve_une_suspension_jamais_notee(): void
    {
        try {
            (new KumoHttp('http://127.0.0.1:1', $this->stockage, $this->sources()))->executer(self::WS_A, 'reprise', ['accord' => true]);
            $this->fail('moteur muet : aucun accord');
        } catch (\RuntimeException $e) {
            $this->assertSame('kumo_injoignable', $e->getMessage());
        }
        $k = $this->demarrer();
        file_put_contents($this->journal.'.susp', json_encode([self::WS_A.'.ip-1.192-0-2-1' => 'perdue', self::WS_B.'.ip-1.192-0-2-1' => 'de-b']));
        $this->stockage->noterSuspension(self::WS_A, 'oubliee-au-redemarrage'); // 404
        $this->assertSame(['levees' => 2], $k->executer(self::WS_A, 'reprise', ['accord' => true]));
        $this->assertSame([self::WS_B.'.ip-1.192-0-2-1' => 'de-b'], json_decode((string) file_get_contents($this->journal.'.susp'), true));
        $this->assertSame(['DELETE', 'GET', 'DELETE', 'GET'], array_column($this->requetes(), 'methode')); // relue après la levée
    }

    public function test_reprise_d_un_arret_durable_refusee_si_une_suspension_de_l_espace_reste_dans_la_liste(): void
    {
        $k = $this->demarrer('levee_sans_effet');
        file_put_contents($this->journal.'.susp', json_encode([self::WS_A.'.ip-1.192-0-2-1' => 'tenace']));
        try {
            $k->executer(self::WS_A, 'reprise', ['accord' => true]);
            $this->fail('suspension toujours là : pas d’accord');
        } catch (\RuntimeException $e) {
            $this->assertSame('suspension_restante', $e->getMessage());
        }
        $this->assertSame(['GET', 'DELETE', 'GET'], array_column($this->requetes(), 'methode')); // une seule relecture
    }

    public function test_faux_moteur_rend_a_une_levee_un_texte_qui_n_est_pas_du_json_comme_le_vrai(): void
    {
        $this->demarrer();
        file_put_contents($this->journal.'.susp', json_encode([self::WS_A.'.ip-1.192-0-2-1' => 'x']));
        $corps = (string) file_get_contents($this->base.'/api/admin/suspend/v1', false, stream_context_create(['http' => ['method' => 'DELETE', 'header' => 'Content-Type: application/json', 'content' => '{"id":"x"}']]));
        $this->assertSame(['removed x', null], [$corps, json_decode($corps)]);
    }

    public function test_reprise_d_un_arret_durable_lit_toujours_la_liste_du_moteur(): void
    {
        $k = $this->demarrer();
        $k->executer(self::WS_A, 'pause', []); // notée, et connue du moteur
        $susp = json_decode((string) file_get_contents($this->journal.'.susp'), true);
        file_put_contents($this->journal.'.susp', json_encode($susp + [self::WS_A.'.ip-2.192-0-2-2' => 'autre-source']));
        $k->executer(self::WS_A, 'reprise', ['accord' => true]);
        $this->assertSame([], $this->suspensionsDuMoteur());
    }

    public function test_un_200_au_corps_illisible_n_est_pas_un_accord(): void
    {
        $k = $this->demarrer('illisible');
        try {
            $k->executer(self::WS_A, 'injecter', ['mail_from' => 'a@example.test', 'rcpt_to' => 'b@example.test', 'message' => "Subject: x\r\n\r\nhi", 'id_injection' => self::INJ, 'source' => 'ip-1', 'ip' => '192.0.2.1', 'nom' => 's-ip-1.example.test']);
            $this->fail('jamais « accepté »');
        } catch (\RuntimeException $e) {
            $this->assertSame('issue_incertaine', $e->getMessage()); // le moteur a peut-être le message : ni rendu, ni renvoyé
        }
        $this->stockage->noterSuspension(self::WS_A, 'notee');
        $this->assertSame(['levees' => 1], $k->executer(self::WS_A, 'reprise', [])); // le vrai moteur ne rend pas de JSON à une levée : son 200 fait foi
        try {
            $k->executer(self::WS_A, 'reprise', ['accord' => true]);
            $this->fail('liste illisible : pas d’accord');
        } catch (\RuntimeException $e) {
            $this->assertSame('kumo_reponse_illisible', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function listesFausses(): iterable
    {
        yield 'vide' => [''];
        yield 'texte' => ['<html>'];
        yield 'coupee' => ['[{"id":'];
        yield 'objet' => ['{}'];
        yield 'nul' => ['null'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listesFausses')]
    public function test_liste_des_suspensions_illisible_pas_de_reprise(string $corps): void
    {
        $k = $this->demarrer('liste:'.$corps);
        $this->expectException(\RuntimeException::class);
        $k->executer(self::WS_A, 'reprise', ['accord' => true]);
    }

    public function test_reprise_de_b_ne_leve_pas_la_suspension_de_a(): void
    {
        $k = $this->demarrer();
        $k->executer(self::WS_A, 'pause', []);
        $k->executer(self::WS_B, 'reprise', []);
        $this->assertCount(1, $this->requetes());
        $this->assertCount(1, $this->stockage->suspensionsActives(self::WS_A));
        $this->assertSame([], $this->stockage->suspensionsActives(self::WS_B));
    }

    public function test_retrait_de_trois_cibles_trois_rebonds_avec_campagne_et_tenant(): void
    {
        $k = $this->demarrer();
        $cibles = [self::INJ, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'];
        foreach ($cibles as $c) {
            $this->stockage->reserverInjection(self::WS_A, $c, 'e');
        }
        $k->executer(self::WS_A, 'retrait', ['cibles' => $cibles]);
        $r = $this->requetes();
        $this->assertCount(3, $r);
        foreach ($r as $i => $q) {
            $this->assertSame('/api/admin/bounce/v1', $q['chemin']);
            $this->assertSame($cibles[$i], $q['corps']['campaign']);
            $this->assertArrayNotHasKey('tenant', $q['corps']); // toutes les sources d'un coup
        }
    }

    public function test_retrait_ignore_la_cible_d_un_autre_espace(): void
    {
        $k = $this->demarrer();
        $this->stockage->reserverInjection(self::WS_B, self::INJ, 'e');
        $k->executer(self::WS_A, 'retrait', ['cibles' => [self::INJ]]);
        $this->assertCount(0, $this->requetes());
    }

    public function test_pause_suspend_chaque_source(): void
    {
        $k = $this->demarrer();
        file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']));
        $k->executer(self::WS_A, 'pause', []);
        $this->assertSame([self::WS_A.'.ip-1.192-0-2-1', self::WS_A.'.ip-2.192-0-2-2'], array_column(array_column($this->requetes(), 'corps'), 'tenant'));
    }

    /** @return array{0: list<string>, 1: ?string} tenants suspendus, message de l'erreur signalée */
    private function pauser(KumoHttp $k): array
    {
        $avant = count($this->requetes());
        $erreur = null;
        try {
            $k->executer(self::WS_A, 'pause', []);
        } catch (\RuntimeException $e) {
            $erreur = $e->getMessage();
        }

        return [array_map(static fn (array $r): string => substr($r['corps']['tenant'], 37), array_slice($this->requetes(), $avant)), $erreur];
    }

    public function test_pause_avec_une_ip_fausse_suspend_chaque_source_puis_signale(): void
    {
        $k = $this->demarrer();
        file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.300', 'A.b' => '192.0.2.3']));
        $this->assertSame([['ip-1.192-0-2-1', 'ip-2.192-0-2-300'], 'sources_invalides'], $this->pauser($k));
        $this->assertCount(2, $this->stockage->suspensionsActives(self::WS_A)); // l'espace reste fermé
    }

    public function test_pause_fichier_illisible_suspend_les_derniers_noms_valides_puis_signale(): void
    {
        $k = $this->demarrer();
        file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']));
        $this->assertSame([['ip-1.192-0-2-1', 'ip-2.192-0-2-2'], null], $this->pauser($k));
        foreach (['{"ip-1":', '', '[]', '["192.0.2.1"]'] as $illisible) {
            file_put_contents($this->db.'.sources', $illisible);
            $this->assertSame([['ip-1.192-0-2-1', 'ip-2.192-0-2-2'], 'sources_invalides'], $this->pauser($k), $illisible);
        }
        unlink($this->db.'.sources');
        $this->assertSame([['ip-1.192-0-2-1', 'ip-2.192-0-2-2'], 'sources_invalides'], $this->pauser(new KumoHttp($this->base, $this->stockage, new Sources($this->db.'.sources'))));
    }

    public function test_pause_suspend_aussi_une_source_renommee_qui_a_pu_servir(): void
    {
        $k = $this->demarrer();
        $this->pauser($k);
        file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-11' => '192.0.2.1'])); // le moteur peut encore lire l'ancienne liste
        $this->assertSame([['ip-11.192-0-2-1', 'ip-1.192-0-2-1'], null], $this->pauser($k));
    }

    public function test_pause_suspend_aussi_l_ancienne_ip_d_une_source(): void
    {
        $k = $this->demarrer();
        $this->pauser($k);
        file_put_contents($this->db.'.sources', PasserelleTestCase::listeSources(['ip-1' => '192.0.2.3'])); // des messages attendent encore sous 192.0.2.1
        $this->assertSame([['ip-1.192-0-2-3', 'ip-1.192-0-2-1'], null], $this->pauser($k));
    }

    public function test_pause_suspend_aussi_un_nom_note_avant_les_ip(): void
    {
        $k = $this->demarrer();
        $this->stockage->noterSources(['ip-1']);
        $this->assertSame([['ip-1.192-0-2-1', 'ip-1'], null], $this->pauser($k));
    }

    public function test_injection_sans_ip_refusee_avant_le_moteur(): void
    {
        $k = $this->demarrer();
        try {
            $k->executer(self::WS_A, 'injecter', ['mail_from' => 'a@example.test', 'rcpt_to' => 'b@example.test', 'message' => 'x', 'id_injection' => self::INJ, 'source' => 'ip-1']);
            $this->fail('refus attendu');
        } catch (\RuntimeException $e) {
            $this->assertSame('etiquettes_absentes', $e->getMessage());
        }
        $this->assertSame([], $this->requetes());
    }

    public function test_pause_sans_aucun_nom_connu_est_un_echec_signale(): void
    {
        $k = $this->demarrer();
        file_put_contents($this->db.'.sources', 'x');
        $this->assertSame([[], 'sources_invalides'], $this->pauser($k));
    }

    public function test_injection_refusee_par_le_moteur_en_200_jamais_acceptee(): void
    {
        $k = $this->demarrer('echec_partiel');
        $this->expectException(\RuntimeException::class);
        $k->executer(self::WS_A, 'injecter', ['mail_from' => 'a@example.test', 'rcpt_to' => 'b@example.test', 'message' => "S: x\r\n\r\n", 'id_injection' => self::INJ, 'source' => 'ip-1', 'ip' => '192.0.2.1', 'nom' => 's-ip-1.example.test']);
    }

    public function test_retrait_liste_vide_exception_zero_requete(): void
    {
        $k = $this->demarrer();
        $leve = false;
        try {
            $k->executer(self::WS_A, 'retrait', ['cibles' => []]);
        } catch (\RuntimeException) {
            $leve = true;
        }
        $this->assertTrue($leve);
        $this->assertCount(0, $this->requetes());
    }

    public function test_hote_non_local_refuse_a_la_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new KumoHttp('http://10.0.0.1:8000', $this->stockage, $this->sources());
    }

    public function test_delai_maximal_respecte_la_borne(): void
    {
        $this->assertLessThan(Kumo::DELAI_MAX_SECONDES, (new KumoHttp('http://127.0.0.1:8000', $this->stockage, $this->sources()))->delaiMaximal());
    }
}
