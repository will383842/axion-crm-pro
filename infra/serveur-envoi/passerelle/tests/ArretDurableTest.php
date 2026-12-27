<?php

declare(strict_types=1);

namespace Passerelle\Tests;

use Passerelle\Arret;
use Passerelle\Kumo;
use Passerelle\KumoInactif;
use Passerelle\Passerelle;
use Passerelle\Reponse;
use Passerelle\Sources;

require_once __DIR__.'/fsync-essai.php';

/** « Tout arrêter » survit au redémarrage : l'état écrit pour KumoMTA (dossier jetable, faux moteur, aucun envoi). */
final class ArretDurableTest extends PasserelleTestCase
{
    private const VIDE = "axion-arret 1\nfin 0\n";

    private const A_SEUL = "axion-arret 1\n".self::WS_A."\nfin 1\n";

    private string $dossier;

    private Arret $arret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dossier = $this->fichier.'.arret';
        mkdir($this->dossier);
        file_put_contents($this->dossier.'/etat', self::VIDE); // posé par installer.sh à la première installation
        $this->arret = new Arret($this->dossier);
        \Passerelle\FsyncEssai::$rates = [];
        $this->relancer();
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dossier.'/{,.}[!.]*', GLOB_BRACE) ?: []), ...(glob($this->fichier.'.*.verrou') ?: [])] as $f) {
            unlink($f);
        }
        @rmdir($this->dossier);
        parent::tearDown();
    }

    /** La passerelle redémarre seule : même base, même dossier. */
    private function relancer(?Kumo $kumo = null): void
    {
        $this->demarrer();
        $this->passerelle = new Passerelle($this->stockage, $kumo ?? $this->kumo, [self::WS_A => self::CLE_A, self::WS_B => self::CLE_B],
            fn (): int => $this->maintenant, static fn (int $ms) => null, function (string $code): void { $this->alertesAbus[] = $code; },
            limites: $this->fichierLimites, sources: new Sources($this->fichierSources), arret: $this->arret);
    }

    private function etat(): ?string
    {
        return is_file($this->dossier.'/etat') ? (string) file_get_contents($this->dossier.'/etat') : null;
    }

    private function ordonner(string $nom, ?string $id = null, string $ws = self::WS_A): Reponse
    {
        return $this->envoyer($this->commande($nom, $id ?? self::uuid(), $ws));
    }

    private function injection(string $ws = self::WS_A): string
    {
        $message = "From: <a@client.example.test>\r\nTo: <b@example.test>\r\nSubject: x\r\nMessage-ID: <1@client.example.test>\r\nList-Unsubscribe: <mailto:u@client.example.test>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n".self::alternative();
        $r = $this->envoyer($this->signer('POST', '/v1/injections', json_encode(['id_injection' => self::uuid(), 'mail_from' => 'rb-'.str_repeat('0', 42).'@bounce.client.example.test',
            'rcpt_to' => 'b@example.test', 'message' => base64_encode($message)], JSON_THROW_ON_ERROR), $ws));

        return $r->statut.' '.(json_decode($r->corps, true)['erreur'] ?? '');
    }

    public function test_l_arret_est_ecrit_avant_l_appel_du_moteur_et_efface_seulement_apres_son_accord(): void
    {
        $this->assertSame('202 ', $this->injection());
        $vus = [];
        $this->kumo->pendant = function () use (&$vus): void { $vus[] = $this->etat(); };
        $this->assertSame(200, $this->ordonner('pause')->statut);
        $this->assertSame(200, $this->ordonner('reprise')->statut);
        $this->assertSame([self::A_SEUL, self::A_SEUL], $vus);
        $this->assertSame(self::VIDE, $this->etat());
        $this->assertSame(0644, fileperms($this->dossier.'/etat') & 0777); // le moteur a un autre compte
        $this->assertSame([], glob($this->dossier.'/.etat*'));
    }

    public function test_moteur_en_panne_l_arret_reste_et_la_reprise_n_efface_rien(): void
    {
        $this->kumo->echec = true;
        $this->assertSame(502, $this->ordonner('pause')->statut);
        $this->assertSame(self::A_SEUL, $this->etat());
        $this->assertSame('503 espace_en_pause', $this->injection());
        $this->assertSame(502, $this->ordonner('reprise', self::ID_1)->statut);
        $this->assertSame(self::A_SEUL, $this->etat());
        $this->kumo->echec = false;
        $this->assertSame(200, $this->ordonner('reprise', self::ID_1)->statut);
        $this->assertSame(self::VIDE, $this->etat());
        $this->assertSame('202 ', $this->injection());
    }

    public function test_envoi_eteint_l_arret_est_quand_meme_ecrit(): void
    {
        $this->relancer(new KumoInactif);
        $this->assertSame(502, $this->ordonner('pause')->statut);
        $this->assertSame(self::A_SEUL, $this->etat());
    }

    public function test_dossier_non_inscriptible_le_moteur_est_suspendu_mais_l_echec_est_dit(): void
    {
        rename($this->dossier, $this->dossier.'-ailleurs');
        $this->assertSame(502, $this->ordonner('pause')->statut);
        $this->assertSame('pause', $this->kumo->appels[0]['operation']);
        $this->assertContains('arret_non_ecrit', $this->alertesAbus);
        $this->assertSame('503 espace_en_pause', $this->injection());
        rename($this->dossier.'-ailleurs', $this->dossier); // dossier rendu : le contrôle de santé suivant répare seul
        $this->envoyer($this->signer('GET', '/v1/sante', ''));
        $this->assertSame(self::A_SEUL, $this->etat());
    }

    public function test_double_et_desordre(): void
    {
        [$pause, $reprise] = [self::uuid(), self::uuid()];
        $this->ordonner('pause', $pause);
        $this->kumo->echec = true;
        $this->assertSame(502, $this->ordonner('reprise', $reprise)->statut); // sera renvoyée
        $this->kumo->echec = false;
        $this->assertSame(200, $this->ordonner('pause')->statut); // arrêt plus récent
        $appels = count($this->kumo->appels);
        $r = $this->ordonner('reprise', $reprise);
        $this->assertSame([409, 'reprise_depassee'], [$r->statut, json_decode($r->corps, true)['erreur']]);
        $this->assertCount($appels, $this->kumo->appels); // le moteur n'a rien reçu
        $this->assertSame(self::A_SEUL, $this->etat());
        $derniere = self::uuid();
        $this->assertSame(200, $this->ordonner('reprise', $derniere)->statut);
        $this->assertSame(200, $this->ordonner('pause', $pause)->statut); // double d'une pause déjà faite : simple rappel
        $this->assertSame(self::VIDE, $this->etat());
        $this->ordonner('pause');
        $this->assertSame(200, $this->ordonner('reprise', $derniere)->statut); // double d'une reprise déjà faite : n'ouvre rien
        $this->assertSame(self::A_SEUL, $this->etat());
    }

    public function test_arret_recu_pendant_une_reprise_gagne(): void
    {
        $this->ordonner('pause');
        $this->kumo->pendant = function (): void {
            $this->kumo->pendant = null;
            $this->assertSame(502, $this->ordonner('pause')->statut); // la reprise en cours peut encore défaire la suspension : à renvoyer
        };
        $this->assertSame(409, $this->ordonner('reprise')->statut);
        $this->assertSame(self::A_SEUL, $this->etat());
        $this->assertSame('503 espace_en_pause', $this->injection());
    }

    public function test_verrou_impossible_a_ouvrir_la_pause_suspend_quand_meme_et_la_reprise_echoue(): void
    {
        $verrou = $this->fichier.'.'.self::WS_A.'.verrou';
        mkdir($verrou); // un dossier à sa place : l'ouverture échoue
        try {
            $this->assertSame(502, $this->ordonner('pause')->statut); // à renvoyer, comme « verrou pris »
            $this->assertSame(['pause'], array_column($this->kumo->appels, 'operation'));
            $this->assertSame(503, $this->ordonner('reprise')->statut);
            $this->assertCount(1, $this->kumo->appels); // le moteur n'a rien reçu
            $this->assertSame(self::A_SEUL, $this->etat());
        } finally {
            rmdir($verrou);
        }
    }

    public function test_la_passerelle_redemarre_seule_et_les_espaces_sont_separes(): void
    {
        $this->ordonner('pause');
        $this->ordonner('pause', null, self::WS_B);
        $this->relancer();
        $this->assertSame('503 espace_en_pause', $this->injection());
        $this->ordonner('reprise');
        $this->assertSame("axion-arret 1\n".self::WS_B."\nfin 1\n", $this->etat());
        $this->assertSame('202 ', $this->injection());
        $this->assertSame('503 espace_en_pause', $this->injection(self::WS_B));
        // Base perdue : le fichier fait foi, il n'est jamais rouvert par le contrôle de santé.
        foreach (['', '-wal', '-shm'] as $s) {
            @unlink($this->fichier.$s);
        }
        $this->relancer();
        $this->envoyer($this->signer('GET', '/v1/sante', ''));
        $this->assertSame('503 espace_en_pause', $this->injection(self::WS_B));
    }

    public function test_fichier_abime_ou_disparu_vaut_arret_jusqu_a_une_reprise(): void
    {
        $this->ordonner('pause', null, self::WS_B);
        foreach (['', substr(self::A_SEUL, 0, -3), "axion-arret 1\nfin 1\n", null] as $contenu) {
            $contenu === null ? unlink($this->dossier.'/etat') : file_put_contents($this->dossier.'/etat', $contenu);
            $this->envoyer($this->signer('GET', '/v1/sante', ''));
            $this->assertContains('arret_incertain', $this->alertesAbus);
            $this->assertSame('503 espace_en_pause', $this->injection());
            $this->ordonner('pause'); // une pause ne « répare » pas : elle rouvrirait les autres espaces
            $this->assertSame($contenu, $this->etat());
            $this->assertSame(200, $this->ordonner('reprise')->statut);
            $this->assertSame("axion-arret 1\n".self::WS_B."\nfin 1\n", $this->etat()); // B, noté en base, reste arrêté
            $this->alertesAbus = [];
        }
    }

    private function sante(): void
    {
        $this->alertesAbus = [];
        $this->envoyer($this->signer('GET', '/v1/sante', ''));
    }

    public function test_etat_absent_tout_est_arrete_et_chaque_espace_a_sa_propre_reprise(): void
    {
        unlink($this->dossier.'/etat'); // serveur reconstruit, dossier perdu ou vide : base neuve, rien de noté
        $this->sante();
        $this->assertContains('arret_incertain', $this->alertesAbus);
        $this->assertNull($this->etat()); // le contrôle de santé n'ouvre rien
        $this->assertSame(['503 espace_en_pause', '503 espace_en_pause'], [$this->injection(), $this->injection(self::WS_B)]);
        $this->assertSame(200, $this->ordonner('reprise')->statut);
        $this->assertSame("axion-arret 1\n".self::WS_B."\nfin 1\n", $this->etat());
        $this->assertSame(['202 ', '503 espace_en_pause'], [$this->injection(), $this->injection(self::WS_B)]);
        $this->sante();
        $this->assertContains('arret_incertain', $this->alertesAbus); // B est fermé par doute, sans arrêt demandé : toujours dit
        $this->assertSame(200, $this->ordonner('reprise', null, self::WS_B)->statut);
        $this->assertSame([self::VIDE, '202 '], [$this->etat(), $this->injection(self::WS_B)]);
        $this->sante();
        $this->assertSame([], $this->alertesAbus);
    }

    public function test_fichier_abime_et_base_perdue_la_reprise_d_un_espace_ne_rouvre_pas_les_autres(): void
    {
        $this->ordonner('pause', null, self::WS_B);
        file_put_contents($this->dossier.'/etat', 'abime');
        foreach (['', '-wal', '-shm'] as $s) {
            @unlink($this->fichier.$s);
        }
        $this->relancer();
        $this->assertSame(200, $this->ordonner('reprise')->statut);
        $this->assertSame("axion-arret 1\n".self::WS_B."\nfin 1\n", $this->etat());
        $this->assertSame('503 espace_en_pause', $this->injection(self::WS_B));
    }

    public function test_ecriture_non_confirmee_par_le_disque_refaite_a_l_appel_suivant(): void
    {
        \Passerelle\FsyncEssai::$rates = [2]; // 1 : le fichier ; 2 : le dossier, donc APRÈS le renommage
        $this->assertSame(502, $this->ordonner('pause', self::ID_1)->statut);
        $this->assertSame(self::A_SEUL, $this->etat()); // le contenu est bon, mais rien ne dit qu'il survivra
        \Passerelle\FsyncEssai::$rates = [2];
        $this->assertSame(502, $this->ordonner('pause', self::ID_1)->statut);
        $this->assertSame(200, $this->ordonner('pause', self::ID_1)->statut);
        $this->assertContains('arret_non_ecrit', $this->alertesAbus);
    }
}
