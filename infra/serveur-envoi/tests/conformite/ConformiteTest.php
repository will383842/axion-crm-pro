<?php

declare(strict_types=1);

namespace Conformite;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Kit de conformité de la passerelle (contrat 26 § 3.5). INDÉPENDANT du code de la passerelle : il signe et parle HTTP
 * tout seul, donc il valide une implémentation quelconque. Paramètres (environnement) :
 *   PASSERELLE_URL        adresse de base (sans « / » final) — absente : tout le kit est ignoré
 *   PASSERELLE_WORKSPACE  UUID de l'espace de test
 *   PASSERELLE_CLE        clé HMAC de TEST de cet espace (jamais une clé de production)
 *   PASSERELLE_CLE_ID     identifiant de clé (défaut « 1 »)
 *   PASSERELLE_SOURCE     nom d'une source d'envoi, et PASSERELLE_SOURCE_IP son IP ; PASSERELLE_SOURCE_IP_ABSENTE une IP hors de sa liste
 *   PASSERELLE_URL_DEUX   (facultatif) même espace et même clé, passerelle à PLUSIEURS sources ; absent : le cas est ignoré
 *   PASSERELLE_CURSEUR_PURGE  (facultatif) un curseur situé SOUS la borne de purge ; absent : le cas 410 est ignoré
 * La passerelle de test pilote un faux KumoMTA : aucun envoi réel.
 */
final class ConformiteTest extends TestCase
{
    private string $url;
    private string $ws;
    private string $cle;
    private string $cleId;

    protected function setUp(): void
    {
        $url = getenv('PASSERELLE_URL') ?: '';
        if ($url === '') {
            $this->markTestSkipped('PASSERELLE_URL absent : kit de conformité non exécuté.');
        }
        $this->url = rtrim($url, '/');
        $this->ws = (string) getenv('PASSERELLE_WORKSPACE');
        $this->cle = (string) getenv('PASSERELLE_CLE');
        $this->cleId = getenv('PASSERELLE_CLE_ID') ?: '1';
        $this->assertNotSame('', $this->ws, 'PASSERELLE_WORKSPACE requis');
        $this->assertGreaterThanOrEqual(32, strlen($this->cle), 'PASSERELLE_CLE (32 octets au moins) requise');
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @return array{0:string,1:array<string,string>} chemin complet + en-têtes signés (charge : METHODE\nchemin\nts\nnonce\nws\ncorps) */
    private function signer(string $methode, string $chemin, string $requete, string $corps, ?int $ts = null, ?string $nonce = null, ?string $cle = null): array
    {
        $ts ??= time();
        $nonce ??= self::uuid();
        $charge = $methode."\n".$chemin."\n".$ts."\n".$nonce."\n".$this->ws."\n".($methode === 'GET' ? $requete : $corps);
        $sig = hash_hmac('sha256', $charge, $cle ?? $this->cle);

        return [$chemin.($requete !== '' ? '?'.$requete : ''), [
            'X-Envoi-Workspace' => $this->ws, 'X-Envoi-Timestamp' => (string) $ts, 'X-Envoi-Nonce' => $nonce,
            'X-Envoi-Signature' => 'k='.$this->cleId.',sha256='.$sig,
        ]];
    }

    /**
     * @param array<string,string> $entetes
     * @return array{0:int,1:string,2:array<string,string>}
     */
    private function appeler(string $methode, string $cheminComplet, array $entetes, string $corps = ''): array
    {
        $lignes = array_map(static fn (string $k, string $v): string => $k.': '.$v, array_keys($entetes), $entetes);
        $ctx = stream_context_create(['http' => ['method' => $methode, 'header' => implode("\r\n", $lignes), 'content' => $corps, 'ignore_errors' => true, 'timeout' => 10]]);
        $reponse = @file_get_contents($this->url.$cheminComplet, false, $ctx);
        $this->assertNotFalse($reponse, 'passerelle injoignable sur '.$this->url);
        $statut = 0;
        $retour = [];
        foreach ($http_response_header ?? [] as $l) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $l, $m) === 1) {
                $statut = (int) $m[1];
            } elseif (str_contains($l, ':')) {
                [$k, $v] = explode(':', $l, 2);
                $retour[strtolower(trim($k))] = trim($v);
            }
        }

        return [$statut, $reponse, $retour];
    }

    /** @return array{0:int,1:string,2:array<string,string>} */
    private function lire(string $requete, ?int $ts = null, ?string $nonce = null, ?string $cle = null): array
    {
        [$chemin, $h] = $this->signer('GET', '/v1/evenements', $requete, '', $ts, $nonce, $cle);

        return $this->appeler('GET', $chemin, $h);
    }

    public function test_signature_fausse_401(): void
    {
        [$statut] = $this->lire('curseur=&limite=1', null, null, str_repeat('x', 40));
        $this->assertSame(401, $statut);
    }

    /** @return array<string,array{0:int}> */
    public static function horodatagesHorsFenetre(): array
    {
        return ['6 min dans le passé' => [-360], '6 min dans le futur' => [360]];
    }

    #[DataProvider('horodatagesHorsFenetre')]
    public function test_horodatage_hors_fenetre_401(int $decalage): void
    {
        [$statut] = $this->lire('curseur=&limite=1', time() + $decalage);
        $this->assertSame(401, $statut, 'signature valide mais horodatage à ±6 min');
    }

    public function test_nonce_rejoue_409(): void
    {
        $ts = time();
        $nonce = self::uuid();
        $this->assertSame(200, $this->lire('curseur=&limite=1', $ts, $nonce)[0]);
        $this->assertSame(409, $this->lire('curseur=&limite=1', $ts, $nonce)[0], 'même nonce = rejeu = 409 (et non 401)');
    }

    public function test_commande_rejouee_donne_la_meme_reponse(): void
    {
        $corps = json_encode(['commande_id' => self::uuid(), 'commande' => 'pause'], JSON_THROW_ON_ERROR);
        $envoyer = function () use ($corps): array {
            [$chemin, $h] = $this->signer('POST', '/v1/commandes/pause', '', $corps);

            return $this->appeler('POST', $chemin, $h + ['Content-Type' => 'application/json'], $corps);
        };
        [$s1, $c1] = $envoyer();
        [$s2, $c2] = $envoyer(); // nouveau nonce, MÊME commande_id
        $this->assertSame($s1, $s2);
        $this->assertSame($c1, $c2, 'rejouée = même réponse');
        $this->assertContains($s1, [200, 502], 'réponse de commande attendue');
    }

    public function test_curseur_trop_grand_409(): void
    {
        [$statut, $corps] = $this->lire('curseur=999999999999&limite=1');
        $this->assertSame(409, $statut);
        $this->assertSame('curseur_desynchronise', json_decode($corps, true)['erreur'] ?? null);
    }

    public function test_410_sous_la_borne_de_purge(): void
    {
        $curseur = getenv('PASSERELLE_CURSEUR_PURGE');
        if ($curseur === false || $curseur === '') {
            $this->markTestSkipped('PASSERELLE_CURSEUR_PURGE absent : cas 410 ignoré (il faut une passerelle déjà purgée).');
        }
        [$statut, $corps] = $this->lire('curseur='.$curseur.'&limite=1');
        $this->assertSame(410, $statut);
        $this->assertArrayHasKey('curseur_minimal', json_decode($corps, true));
    }

    public function test_reponse_signee_avec_le_nonce_de_la_requete(): void
    {
        $nonce = self::uuid();
        [$statut, $corps, $h] = $this->lire('curseur=&limite=1', null, $nonce);
        $this->assertSame(200, $statut);
        $attendue = hash_hmac('sha256', "REPONSE\n".$nonce."\n".$this->ws."\n200\n".$corps, $this->cle);
        $this->assertSame('k='.$this->cleId.',sha256='.$attendue, $h['x-envoi-signature'] ?? '');
    }

    private const MAIL_FROM = 'rb-0123456789abcdef0123456789abcdef0123456789@bounce.client.example.test';

    private static function message(bool $desinscription = true): string
    {
        return "From: Contact <contact@client.example.test>\r\nTo: cible@client.example.test\r\nSubject: Essai\r\n"
            .($desinscription ? "List-Unsubscribe: <https://client.example.test/u/abc>, <mailto:u@client.example.test>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n" : '')
            ."MIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"=_essai\"\r\n\r\n"
            ."--=_essai\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nBonjour\r\n"
            ."--=_essai\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>Bonjour</p>\r\n--=_essai--\r\n";
    }

    /** @return array{0:int,1:string,2:array<string,string>} */
    private function injecter(string $id, bool $desinscription = true, ?string $source = null): array
    {
        $corps = json_encode(['id_injection' => $id, 'mail_from' => self::MAIL_FROM, 'rcpt_to' => 'cible@client.example.test',
            'message' => base64_encode(self::message($desinscription))] + ($source === null ? [] : ['source' => $source]), JSON_THROW_ON_ERROR);
        [$chemin, $h] = $this->signer('POST', '/v1/injections', '', $corps);

        return $this->appeler('POST', $chemin, $h, $corps);
    }

    public function test_injection_acceptee_rejouee_puis_refusee_422(): void
    {
        $id = self::uuid();
        [$statut, $corps] = $this->injecter($id);
        $this->assertSame(202, $statut);
        $this->assertSame('en_file', json_decode($corps, true)['etat']);

        [$statut2, $corps2] = $this->injecter($id);
        $this->assertSame(202, $statut2, 'rejeu identique : même réponse');
        $this->assertSame(json_decode($corps, true), json_decode($corps2, true));

        [$statut3, $corps3] = $this->injecter(self::uuid(), false);
        $this->assertSame(422, $statut3, 'sans List-Unsubscribe : refus de conformité');
        $this->assertSame('conformite', json_decode($corps3, true)['erreur']);
    }

    public function test_source_par_nom_ou_par_ip_et_ip_absente_refusee(): void
    {
        foreach (['PASSERELLE_SOURCE', 'PASSERELLE_SOURCE_IP'] as $variable) {
            $this->assertNotSame('', (string) getenv($variable), $variable.' requis');
            $this->assertSame(202, $this->injecter(self::uuid(), source: (string) getenv($variable))[0], $variable);
        }
        [$statut, $corps] = $this->injecter(self::uuid(), source: (string) getenv('PASSERELLE_SOURCE_IP_ABSENTE'));
        $this->assertSame(422, $statut, 'IP absente de la liste : jamais une autre IP');
        $this->assertSame('source_inconnue', json_decode($corps, true)['erreur']);
    }

    public function test_plusieurs_sources_la_source_est_exigee(): void
    {
        $url = (string) getenv('PASSERELLE_URL_DEUX');
        if ($url === '') {
            $this->markTestSkipped('PASSERELLE_URL_DEUX absent : cas à plusieurs sources ignoré.');
        }
        $this->url = rtrim($url, '/');
        $id = self::uuid();
        [$statut, $corps] = $this->injecter($id);
        $this->assertSame(503, $statut);
        $this->assertSame('source_requise', json_decode($corps, true)['erreur']);
        $this->assertSame(202, $this->injecter($id, source: (string) getenv('PASSERELLE_SOURCE_IP'))[0], 'même id rejouable avec la source');
    }

    public function test_etat_dune_injection_connue_et_inconnue(): void
    {
        $id = self::uuid();
        $this->injecter($id);
        [$chemin, $h] = $this->signer('GET', '/v1/injections/'.$id, '', '');
        [$statut, $corps] = $this->appeler('GET', $chemin, $h);
        $this->assertSame(200, $statut);
        $this->assertSame('en_file', json_decode($corps, true)['etat']);

        [$chemin, $h] = $this->signer('GET', '/v1/injections/'.self::uuid(), '', '');
        [$statut, $corps] = $this->appeler('GET', $chemin, $h);
        $this->assertSame(200, $statut, 'jamais 404 : aucune fuite entre espaces');
        $this->assertSame('inconnu', json_decode($corps, true)['etat']);
    }
}
