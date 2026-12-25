<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Dkim\CreationCles;
use Passerelle\Passerelle;
use Passerelle\Reponse;
use Passerelle\Stockage;

/** EM-14 : `POST /v1/commandes/dkim_generer`. La clé privée est créée ici, en 0600, et n'en sort jamais. */
final class DkimTest extends PasserelleTestCase
{
    private const DOMAINE = 'client.example.test';

    private string $cles;

    private string $liste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cles = $this->fichier.'.dkim';
        $this->liste = $this->fichier.'.dkim-domaines.json';
        $this->ecrireListe([self::WS_A => [self::DOMAINE], self::WS_B => ['autre.example.test']]);
        $this->brancher();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::vider($this->cles);
        @unlink($this->liste);
    }

    private static function vider(string $dossier): void
    {
        if (is_link($dossier) || ! is_dir($dossier)) {
            @unlink($dossier);

            return;
        }
        foreach (array_diff(scandir($dossier) ?: [], ['.', '..']) as $f) {
            self::vider($dossier.'/'.$f);
        }
        rmdir($dossier);
    }

    private function ecrireListe(mixed $contenu, int $mode = 0644): void
    {
        file_put_contents($this->liste, is_string($contenu) ? $contenu : json_encode($contenu, JSON_THROW_ON_ERROR));
        chmod($this->liste, $mode);
    }

    private function brancher(?CreationCles $dkim = null, bool $sans = false): void
    {
        $this->passerelle = new Passerelle(
            $this->stockage, $this->kumo, [self::WS_A => self::CLE_A, self::WS_B => self::CLE_B], fn (): int => $this->maintenant,
            static fn (int $ms) => null, function (string $code): void { $this->alertesAbus[] = $code; },
            dkim: $sans ? null : ($dkim ?? new CreationCles($this->cles, $this->liste)),
        );
    }

    /** @param array<string,mixed> $extra */
    private function generer(array $extra = [], string $id = self::ID_1, string $ws = self::WS_A): Reponse
    {
        $corps = $extra + ['commande_id' => $id, 'commande' => 'dkim_generer', 'domaine' => self::DOMAINE, 'selecteur' => 'axion', 'role' => 'principal'];

        return $this->envoyer($this->signer('POST', '/v1/commandes/dkim_generer', json_encode(array_filter($corps, static fn ($v): bool => $v !== null), JSON_THROW_ON_ERROR), $ws));
    }

    private function refus(Reponse $r, int $statut, string $erreur): void
    {
        $this->assertSame([$statut, $erreur], [$r->statut, json_decode($r->corps, true)['erreur'] ?? null]);
    }

    /** @return list<string> tous les fichiers sous le dossier des clés */
    private function fichiers(): array
    {
        if (! is_dir($this->cles)) {
            return [];
        }
        $f = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cles, \FilesystemIterator::SKIP_DOTS)) as $x) {
            $f[] = substr((string) $x, strlen($this->cles) + 1);
        }
        sort($f);

        return $f;
    }

    public function test_cle_creee_en_0600_et_seule_la_cle_publique_sort(): void
    {
        $r = $this->generer();
        $this->assertSame(200, $r->statut, $r->corps);
        $d = json_decode($r->corps, true);
        $this->assertSame(['workspace_id', 'commande_id', 'statut', 'resultat'], array_keys($d));
        $this->assertSame(['selecteur', 'publique'], array_keys($d['resultat']), 'la clé publique et le sélecteur, rien d’autre');
        $this->assertSame('axion', $d['resultat']['selecteur']);

        $dossier = $this->cles.'/'.self::DOMAINE;
        $this->assertSame(0600, fileperms($dossier.'/axion.pem') & 0777);
        $this->assertSame(0700, fileperms($dossier) & 0777);
        $this->assertSame(0700, fileperms($this->cles) & 0777);
        $this->assertSame(0600, fileperms($dossier.'/.verrou') & 0777, 'aucun fichier ne naît plus ouvert, même un instant');
        $this->assertSame("axion\n", file_get_contents($dossier.'/principal'), 'même disposition que generer-dkim.sh');
        $privee = openssl_pkey_get_private((string) file_get_contents($dossier.'/axion.pem'));
        $this->assertNotFalse($privee);
        $details = openssl_pkey_get_details($privee);
        $this->assertSame(2048, $details['bits']);
        $this->assertSame(OPENSSL_KEYTYPE_RSA, $details['type']);
        $this->assertSame(preg_replace('/-----[^-]+-----|\s/', '', $details['key']), $d['resultat']['publique'], 'la publique est celle de la clé posée');
        $this->assertSame([], preg_grep('/\.tmp/', $this->fichiers()), 'aucun fichier de passage');
    }

    public function test_garde_private_key_nulle_part_hors_du_fichier(): void
    {
        $journal = $this->fichier.'.log';
        $avant = ini_set('error_log', $journal);
        try {
            $sorties = '';
            foreach ([$this->generer(), $this->generer(), $this->generer(id: self::ID_2), $this->generer(['role' => 'secours', 'selecteur' => 'axion-2'], '44444444-4444-4444-8444-444444444444')] as $r) {
                $sorties .= $r->corps.json_encode($r->entetes);
            }
            foreach (['', '-wal', '-shm', '.log'] as $s) {
                $sorties .= is_file($this->fichier.$s) ? (string) file_get_contents($this->fichier.$s) : '';
            }
            $sorties .= implode(',', $this->alertesAbus);
        } finally {
            ini_set('error_log', (string) $avant);
            @unlink($journal);
        }
        $this->assertStringContainsString('dkim_generer', $sorties, 'témoin : la base est bien lue');
        $this->assertStringNotContainsString('PRIVATE KEY', $sorties);
        foreach (['axion', 'axion-2'] as $s) {
            $lignes = explode("\n", trim((string) file_get_contents($this->cles.'/'.self::DOMAINE."/{$s}.pem")));
            $this->assertStringContainsString('PRIVATE KEY', $lignes[0], 'témoin : la clé existe');
            foreach (array_slice($lignes, 1, -1) as $l) {
                $this->assertStringNotContainsString($l, $sorties, 'aucun morceau de la clé privée');
            }
        }
    }

    public function test_rejeu_du_meme_commande_id_rend_la_meme_reponse_sans_autre_cle(): void
    {
        $un = $this->generer();
        $pem = file_get_contents($this->cles.'/'.self::DOMAINE.'/axion.pem');
        $this->assertSame($un->corps, $this->generer()->corps);
        $this->assertSame($pem, file_get_contents($this->cles.'/'.self::DOMAINE.'/axion.pem'));
        $this->refus($this->generer(['selecteur' => 'autre']), 409, 'commande_id_deja_utilise');
    }

    public function test_meme_commande_id_pour_un_autre_domaine_ou_un_autre_role_refuse(): void
    {
        $this->ecrireListe([self::WS_A => [self::DOMAINE, 'second.example.test']]); // les deux sont permis : seule l'empreinte de la commande les distingue
        $this->assertSame(200, $this->generer()->statut);
        $this->refus($this->generer(['domaine' => 'second.example.test']), 409, 'commande_id_deja_utilise');
        $this->refus($this->generer(['role' => 'secours']), 409, 'commande_id_deja_utilise');
        $this->assertDirectoryDoesNotExist($this->cles.'/second.example.test');
    }

    public function test_jamais_d_ecrasement(): void
    {
        $this->generer();
        $pem = file_get_contents($this->cles.'/'.self::DOMAINE.'/axion.pem');
        $this->refus($this->generer(id: self::ID_2), 409, 'cle_deja_presente');
        $this->refus($this->generer(['role' => 'secours'], self::ID_2), 409, 'commande_id_deja_utilise');
        $this->refus($this->generer(['role' => 'secours'], '44444444-4444-4444-8444-444444444444'), 409, 'cle_deja_presente');
        $this->refus($this->generer(['selecteur' => 'neuf'], '55555555-5555-4555-8555-555555555555'), 409, 'role_deja_pris');
        $this->assertSame($pem, file_get_contents($this->cles.'/'.self::DOMAINE.'/axion.pem'));
        $this->assertSame(200, $this->generer(['role' => 'secours', 'selecteur' => 'axion-2'], '66666666-6666-4666-8666-666666666666')->statut, 'le secours est la seule autre place');
        $this->assertSame("axion-2\n", file_get_contents($this->cles.'/'.self::DOMAINE.'/secours'));
    }

    public function test_panne_avant_ou_apres_la_cle_reprise_par_la_meme_commande(): void
    {
        $c = new CreationCles($this->cles, $this->liste);
        $un = $c->creer(self::WS_A, self::ID_1, self::DOMAINE, 'axion', 'principal');
        $this->assertSame($un, $c->creer(self::WS_A, self::ID_1, self::DOMAINE, 'axion', 'principal'), 'réponse perdue : la même clé, pas une autre');
        // Arrêt entre la place prise et la clé : la place seule ne bloque pas le domaine.
        unlink($this->cles.'/'.self::DOMAINE.'/axion.pem');
        $this->refus($this->generer(['role' => 'secours'], '44444444-4444-4444-8444-444444444444'), 409, 'cle_deja_presente'); // un sélecteur, une seule place
        $this->assertNotSame($un, $c->creer(self::WS_A, self::ID_2, self::DOMAINE, 'axion', 'principal'));
        $this->refus($this->generer(id: self::ID_1), 409, 'cle_deja_presente');
    }

    /** Sans compter sur le verrou : la pose elle-même n'écrase jamais, et le dit. */
    public function test_la_pose_d_un_fichier_n_ecrase_jamais(): void
    {
        mkdir($this->cles, 0700);
        $c = new CreationCles($this->cles, $this->liste);
        $poser = new \ReflectionMethod($c, 'poser');
        $this->assertTrue($poser->invoke($c, $this->cles.'/x.pem', 'un'));
        $this->assertFalse($poser->invoke($c, $this->cles.'/x.pem', 'deux'));
        $this->assertSame('un', file_get_contents($this->cles.'/x.pem'));
        $this->assertSame(['x.pem'], $this->fichiers());
    }

    /**
     * Un fichier apparu PENDANT le tirage de la clé (après le contrôle « existe déjà », malgré le verrou) reste intact : refus 409.
     * L'intrus est un vrai processus ; s'il arrive trop tard, le tour ne compte pas et on recommence.
     */
    public function test_cle_apparue_pendant_le_tirage_jamais_remplacee(): void
    {
        $intrus = 'echo "pret\n"; $d = $argv[1]; $fin = microtime(true) + 10; while (microtime(true) < $fin && ! is_file("$d/axion.commande")) { usleep(50); clearstatcache(); }'
            .' $f = @fopen("$d/axion.pem", "x"); if ($f) { fwrite($f, "intrus"); } echo $f ? "pose" : "tard";';
        for ($tour = 0; $tour < 40; $tour++) {
            $dossier = $this->cles."-intrus-{$tour}";
            $p = proc_open([PHP_BINARY, '-r', $intrus, '--', $dossier.'/'.self::DOMAINE], [1 => ['pipe', 'w']], $tubes);
            $this->assertIsResource($p);
            fgets($tubes[1]); // l'intrus tourne déjà
            try {
                (new CreationCles($dossier, $this->liste))->creer(self::WS_A, self::ID_1, self::DOMAINE, 'axion', 'principal');
                $recu = 'creee';
            } catch (\Passerelle\Dkim\RefusDkim $e) {
                $recu = $e->getCode().' '.$e->getMessage();
            }
            $pose = stream_get_contents($tubes[1]) === 'pose';
            proc_close($p);
            $contenu = file_get_contents($dossier.'/'.self::DOMAINE.'/axion.pem');
            self::vider($dossier);
            if ($pose) {
                $this->assertSame(['409 cle_deja_presente', 'intrus'], [$recu, $contenu]);

                return;
            }
        }
        $this->fail('L’intrus n’est jamais arrivé à temps : le test ne prouve rien.');
    }

    public function test_domaine_hors_liste_refuse_et_signale(): void
    {
        $this->refus($this->generer(['domaine' => 'autre.example.test']), 422, 'domaine_non_autorise'); // autorisé, mais pour un AUTRE espace
        $this->refus($this->generer(['domaine' => 'sous.client.example.test'], self::ID_2), 422, 'domaine_non_autorise');
        $this->assertSame(['dkim_domaine_non_autorise', 'dkim_domaine_non_autorise'], $this->alertesAbus);
        $this->assertSame([], $this->fichiers());
        $this->assertSame(200, $this->generer(['domaine' => 'autre.example.test'], ws: self::WS_B)->statut);
    }

    /** @return iterable<string,array{0:mixed,1?:int}> */
    public static function listesRefusees(): iterable
    {
        yield 'illisible' => ['pas du json'];
        yield 'vide' => [[]];
        yield 'tableau sans espace' => [[['client.example.test']]];
        yield 'espace non UUID' => [['espace' => ['client.example.test']]];
        yield 'domaine à joker' => [[self::WS_A => ['client.example.test', '*.example.test']]];
        yield 'même domaine pour deux espaces' => [[self::WS_A => ['client.example.test'], self::WS_B => ['client.example.test']]];
        yield 'domaines pas en liste' => [[self::WS_A => 'client.example.test']];
        yield 'modifiable par le groupe' => [[self::WS_A => ['client.example.test']], 0664];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listesRefusees')]
    public function test_liste_invalide_echec_ferme(mixed $contenu, int $mode = 0644): void
    {
        $this->ecrireListe($contenu, $mode);
        $this->refus($this->generer(), 503, 'dkim_non_disponible');
        $this->assertSame([], $this->fichiers());
    }

    public function test_sans_liste_ou_liste_a_nous_echec_ferme(): void
    {
        $this->brancher(new CreationCles($this->cles, $this->liste, posix_geteuid())); // la passerelle pourrait la réécrire
        $this->refus($this->generer(), 503, 'dkim_non_disponible');
        unlink($this->liste);
        $this->brancher();
        $this->refus($this->generer(), 503, 'dkim_non_disponible');
        $this->brancher(sans: true);
        $this->refus($this->generer(), 503, 'dkim_non_disponible');
        $this->assertSame([], $this->fichiers());
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function corpsRefuses(): iterable
    {
        foreach (['..', '../client.example.test', 'client.example.test/..', '/etc', 'client..example.test', "client.example.test\n", "client.example.test\0", 'CLIENT.example.test', '.client.example.test', '-a.example.test', 'client', str_repeat('a', 64).'.example.test', str_repeat('a.', 130).'test', ''] as $i => $d) {
            yield "domaine {$i}" => [['domaine' => $d]];
        }
        foreach (['..', '../x', 'a/b', 'a.b', 'A', "axion\n", "a\0", '-a', 'a-', 'a_b', str_repeat('a', 33), ''] as $i => $s) {
            yield "sélecteur {$i}" => [['selecteur' => $s]];
        }
        yield 'domaine tableau' => [['domaine' => ['client.example.test']]];
        yield 'sélecteur nombre' => [['selecteur' => 1]];
        yield 'rôle inconnu' => [['role' => 'tertiaire']];
        yield 'rôle absent' => [['role' => null]];
        yield 'domaine absent' => [['domaine' => null]];
        yield 'clé en trop' => [['chemin' => '/tmp']];
        yield 'autre commande' => [['commande' => 'pause']];
        yield 'commande_id' => [['commande_id' => 'x']];
    }

    /** @param array<string,mixed> $extra */
    #[\PHPUnit\Framework\Attributes\DataProvider('corpsRefuses')]
    public function test_corps_strict(array $extra): void
    {
        $this->refus($this->generer($extra), 400, 'corps');
        $this->assertSame([], $this->fichiers());
        $this->assertFileDoesNotExist(dirname($this->cles).'/axion.pem');
    }

    public function test_nom_dns_complet_borne_a_253(): void
    {
        $long = str_repeat(str_repeat('a', 58).'.', 4).'test'; // 240 caractères : le nom complet dépasse 253 avec un sélecteur de 2
        $this->ecrireListe([self::WS_A => [$long]]);
        $this->refus($this->generer(['domaine' => $long, 'selecteur' => 'ab']), 400, 'corps');
        $this->assertSame(200, $this->generer(['domaine' => $long, 'selecteur' => 'a'], self::ID_2)->statut);
    }

    public function test_dossier_du_domaine_remplace_par_un_lien_refuse(): void
    {
        mkdir($this->cles, 0700);
        $ailleurs = $this->cles.'/ailleurs';
        mkdir($ailleurs, 0700);
        symlink($ailleurs, $this->cles.'/'.self::DOMAINE);
        $this->assertSame(503, $this->generer()->statut);
        $this->assertSame([], array_diff(scandir($ailleurs) ?: [], ['.', '..']));
    }

    public function test_get_requete_et_autres_commandes_inchanges(): void
    {
        $this->assertSame(405, $this->envoyer($this->signer('GET', '/v1/commandes/dkim_generer', ''))->statut);
        $this->assertSame(400, $this->envoyer($this->signer('POST', '/v1/commandes/dkim_generer?a=1', '{}'))->statut);
        $this->assertSame(404, $this->envoyer($this->commande('dkim_lire'))->statut, 'aucune commande ne relit une clé');
        $this->assertSame(200, $this->envoyer($this->commande('pause'))->statut);
        $this->assertSame([], $this->fichiers());
    }

    /** Deux PROCESSUS, deux commande_id, même instant : une seule clé, l'autre reçoit 409. Même sélecteur, puis deux sélecteurs pour une place. */
    public function test_deux_demandes_simultanees_une_seule_cle(): void
    {
        $code = 'require $argv[1]; $c = new Passerelle\Dkim\CreationCles($argv[2], $argv[3]);'
            .' while (microtime(true) < (float) $argv[6]) { usleep(50); }'
            .' try { echo "creee ".$c->creer("'.self::WS_A.'", $argv[4], "'.self::DOMAINE.'", $argv[5], "principal"); } catch (Passerelle\Dkim\RefusDkim $e) { echo $e->getCode(); }';
        foreach ([['axion', 'axion'], ['axion', 'neuf']] as $selecteurs) {
            for ($tour = 0; $tour < 6; $tour++) {
                $dossier = $this->cles."-{$tour}";
                $depart = (string) (microtime(true) + 0.3);
                $procs = [];
                foreach ([self::ID_1, self::ID_2] as $i => $id) {
                    $p = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__).'/vendor/autoload.php', $dossier, $this->liste, $id, $selecteurs[$i], $depart], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
                    $this->assertIsResource($p);
                    $procs[] = [$p, $tubes];
                }
                $res = [];
                foreach ($procs as [$p, $tubes]) {
                    $res[] = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
                    proc_close($p);
                }
                $pems = glob($dossier.'/'.self::DOMAINE.'/*.pem') ?: [];
                $publique = $pems === [] ? '' : preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details(openssl_pkey_get_private((string) file_get_contents($pems[0])))['key']);
                self::vider($dossier);
                sort($res);
                $this->assertCount(1, $pems);
                $this->assertSame(['409', 'creee '.$publique], $res, "tour {$tour}");
            }
        }
    }

    /** De bout en bout : deux requêtes SIGNÉES, deux processus, la même base SQLite. */
    public function test_deux_requetes_signees_simultanees(): void
    {
        $code = 'require $argv[1]; $t = 1800000000; $s = new Passerelle\Stockage($argv[2], fn (): int => $t, false);'
            .' $p = new Passerelle\Passerelle($s, new Passerelle\FauxKumo, ["'.self::WS_A.'" => "'.self::CLE_A.'"], fn (): int => $t, dkim: new Passerelle\Dkim\CreationCles($argv[3], $argv[4]));'
            .' $c = json_encode(["commande_id" => $argv[5], "commande" => "dkim_generer", "domaine" => "'.self::DOMAINE.'", "selecteur" => "axion", "role" => "principal"]);'
            .' $sig = Passerelle\Signature::signer("'.self::CLE_A.'", Passerelle\Signature::chargeRequete("POST", "/v1/commandes/dkim_generer", (string) $t, $argv[5], "'.self::WS_A.'", $c));'
            .' $r = new Passerelle\Requete("POST", "/v1/commandes/dkim_generer", $c, ["x-envoi-workspace" => ["'.self::WS_A.'"], "x-envoi-timestamp" => [(string) $t], "x-envoi-nonce" => [$argv[5]], "x-envoi-signature" => ["k=1,sha256=".$sig]]);'
            .' while (microtime(true) < (float) $argv[6]) { usleep(50); }'
            .' echo $p->traiter($r)->statut;';
        $base = $this->fichier.'.course';
        new Stockage($base, fn (): int => $this->maintenant, false);
        $depart = (string) (microtime(true) + 0.3);
        $procs = [];
        foreach ([self::ID_1, self::ID_2] as $id) {
            $procs[] = [proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__).'/vendor/autoload.php', $base, $this->cles, $this->liste, $id, $depart], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes), $tubes];
        }
        $res = [];
        foreach ($procs as [$p, $tubes]) {
            $res[] = stream_get_contents($tubes[1]).stream_get_contents($tubes[2]);
            proc_close($p);
        }
        array_map(unlink(...), glob($base.'*') ?: []);
        sort($res);
        $this->assertSame(['200', '409'], $res);
    }
}
