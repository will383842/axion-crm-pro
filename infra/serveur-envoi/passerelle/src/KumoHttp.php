<?php

declare(strict_types=1);

namespace Passerelle;

use Passerelle\Injection\IssueIncertaine;
use Passerelle\Injection\RefusKumo;

/**
 * Adaptateur de la passerelle vers l'API HTTP locale de KumoMTA (C4-A). Hôte local seulement ; aucune nouvelle
 * tentative interne ; jamais de « accepté » sur une erreur. Non câblé (C4-B) : inerte tant que rien ne le construit.
 */
final class KumoHttp implements Kumo
{
    private const CONNEXION_S = 2;

    private const TOTAL_S = 5;

    private string $base;

    public function __construct(string $base, private readonly Stockage $stockage, private readonly Sources $sources)
    {
        $p = parse_url($base);
        if ($p === false || ($p['scheme'] ?? '') !== 'http' || ! in_array($p['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new \InvalidArgumentException('hote_kumo_non_local');
        }
        $this->base = 'http://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
    }

    public function delaiMaximal(): int
    {
        return self::TOTAL_S;
    }

    public function executer(string $workspaceId, string $operation, array $params): array
    {
        return match ($operation) {
            'injecter' => $this->injecter($workspaceId, $params),
            'pause' => $this->pause($workspaceId),
            'reprise' => $this->reprise($workspaceId, ($params['accord'] ?? false) === true),
            'retrait' => $this->retrait($workspaceId, $params),
            default => throw new \RuntimeException('operation_inconnue'),
        };
    }

    /** En-têtes internes, retirés par le moteur avant DKIM. Il refuse (temporaire) si l'IP ou le nom annoncé n'est pas celui de SA liste. */
    public static function etiquettes(string $ws, string $source, string $ip, string $nom, string $id): string
    {
        return 'X-Tenant: '.$ws.'.'.Sources::etiquette($source, $ip)."\r\nX-Campaign: ".$id."\r\nX-Nom-Annonce: ".$nom."\r\n";
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private function injecter(string $ws, array $p): array
    {
        $source = $p['source'] ?? null;
        $ip = $p['ip'] ?? null;
        $nom = $p['nom'] ?? null;
        $id = $p['id_injection'] ?? null;
        if (! is_string($source) || ! is_string($ip) || ! is_string($nom) || ! is_string($id)) {
            throw new \RuntimeException('etiquettes_absentes'); // jamais d'injection sans espace, source, IP, nom ni id
        }
        // En TÊTE du bloc d'en-têtes : aucune ligne vide avant ceux du message.
        $entetes = self::etiquettes($ws, $source, $ip, $nom, $id);
        $rep = $this->appeler('POST', '/api/inject/v1', [
            'envelope_sender' => (string) ($p['mail_from'] ?? ''),
            'recipients' => [['email' => (string) ($p['rcpt_to'] ?? '')]], // une chaîne nue = 422
            'content' => $entetes.(string) ($p['message'] ?? ''),
            'template_dialect' => 'Static', // défaut Jinja : « {{ x }} » disparaîtrait, « {% » ferait un 422
            'trace_headers' => ['supplemental_header' => false], // pas d'en-tête X-KumoRef (destinataire en base64)
        ], true);
        if (($rep['fail_count'] ?? 0) !== 0) {
            throw new \RuntimeException('kumo_refus_partiel'); // 200 avec refus (politique Lua) : jamais « accepté »
        }

        return ['accepte' => true];
    }

    /** @return array<string,mixed> */
    private function pause(string $ws): array
    {
        // Toujours rappeler KumoMTA : le miroir local peut être périmé (suspension expirée à 30 j, redémarrage).
        // Une suspension par source (tenant = <espace>.<source>.<ip>) ; chacune est notée dès qu'elle réussit.
        // Liste fausse ou illisible : on suspend quand même toute étiquette lisible ET toute étiquette déjà vue (la file du moteur peut en
        // contenir ; il peut aussi lire encore une ancienne liste), PUIS on signale l'erreur.
        $etat = $this->sources->etat();
        $echec = $etat['valide'] ? null : new \RuntimeException('sources_invalides');
        foreach (array_unique([...$etat['etiquettes'], ...$this->stockage->sourcesVues()]) as $source) {
            try {
                $rep = $this->appeler('POST', '/api/admin/suspend/v1', ['tenant' => $ws.'.'.$source, 'reason' => 'tout-arreter', 'duration' => '30d']);
                $id = $rep['id'] ?? null;
                if (! is_string($id) || $id === '') {
                    throw new \RuntimeException('suspension_sans_id');
                }
                $this->stockage->noterSuspension($ws, $id);
            } catch (\RuntimeException $e) {
                $echec ??= $e; // les autres sources sont quand même suspendues
            }
        }
        if ($etat['valide']) {
            $this->stockage->noterSources($etat['etiquettes']); // APRÈS les suspensions : une panne d'écriture ne les empêche pas
        }
        if ($echec !== null) {
            throw $echec;
        }

        return ['suspendue' => true];
    }

    /**
     * @param  bool  $accord  arrêt durable : lit toujours la liste du moteur (une réponse est exigée), et lève aussi une suspension de CET
     *                        espace dont l'identifiant n'est jamais revenu (réponse perdue).
     * @return array<string,mixed>
     */
    private function reprise(string $ws, bool $accord): array
    {
        $n = 0;
        $echec = null;
        foreach ($this->stockage->suspensionsActives($ws) as $id) {
            try {
                $this->appeler('DELETE', '/api/admin/suspend/v1', ['id' => $id]);
            } catch (\RuntimeException $e) {
                // 404 : le moteur ne connaît plus cette suspension (expirée, remplacée par une pause plus récente,
                // ou perdue au redémarrage) : elle est levée. Toute autre erreur la laisse notée.
                if ($e->getMessage() !== 'kumo_refus_404') {
                    $echec = $e; // les suivantes sont quand même levées

                    continue;
                }
            }
            $this->stockage->lever($ws, $id);
            $n++;
        }
        if ($echec !== null) {
            throw $echec;
        }
        if ($accord) {
            $listees = $this->suspensionsListees($ws);
            foreach ($listees as $id) {
                $this->appeler('DELETE', '/api/admin/suspend/v1', ['id' => $id]);
                $n++;
            }
            if ($listees !== [] && $this->suspensionsListees($ws) !== []) {
                throw new \RuntimeException('suspension_restante'); // le 200 ne suffit pas : pas d'accord, l'arrêt reste
            }
        }

        return ['levees' => $n];
    }

    /** @return list<string> identifiants des suspensions de CET espace que le moteur applique, d'après sa propre liste */
    private function suspensionsListees(string $ws): array
    {
        $ids = [];
        foreach ($this->appeler('GET', '/api/admin/suspend/v1', []) as $s) {
            if (! is_array($s) || ! is_string($s['id'] ?? null)) {
                throw new \RuntimeException('kumo_liste_inconnue'); // forme inattendue : pas d'accord, l'arrêt reste
            }
            if (str_starts_with((string) ($s['tenant'] ?? ''), $ws.'.')) {
                $ids[] = $s['id'];
            }
        }

        return $ids;
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private function retrait(string $ws, array $p): array
    {
        $cibles = $p['cibles'] ?? null;
        if (! is_array($cibles) || $cibles === []) {
            throw new \RuntimeException('retrait_sans_cible'); // un rebond sans critère viderait la file
        }
        foreach ($cibles as $c) {
            if (! is_string($c) || $c === '') {
                throw new \RuntimeException('retrait_cible_invalide');
            }
        }
        foreach ($cibles as $c) {
            // Sans tenant (toutes les sources) : seulement pour une cible injectée par CET espace.
            if ($this->stockage->injectionConnue($ws, $c)) {
                $this->appeler('POST', '/api/admin/bounce/v1', ['campaign' => $c, 'reason' => 'retrait-opposition', 'duration' => '30d']);
            }
        }

        return ['rebondies' => count($cibles)];
    }

    /**
     * @param  bool  $injection  4xx = refus définitif ; aucune réponse après connexion = issue incertaine
     * @param  array<string,mixed>  $corps
     * @return array<string,mixed>
     */
    private function appeler(string $methode, string $chemin, array $corps, bool $injection = false): array
    {
        $ch = curl_init($this->base.$chemin);
        if ($ch === false) {
            throw new \RuntimeException('kumo_injoignable');
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_POSTFIELDS => $methode === 'GET' ? '' : json_encode($corps, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNEXION_S, CURLOPT_TIMEOUT => self::TOTAL_S,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
        ]);
        $rep = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // Connexion jamais établie (refusée, ou délai de connexion dépassé) : aucun octet n'est parti. curl compte au moins 1 µs.
        $connecte = curl_getinfo($ch, CURLINFO_CONNECT_TIME_T) > 0;
        curl_close($ch);
        if (! is_string($rep) || $code === 0) {
            if ($injection && $connecte) {
                throw new IssueIncertaine;
            }
            throw new \RuntimeException('kumo_injoignable');
        }
        if ($code >= 400 && $code < 500) {
            if ($injection) {
                throw new RefusKumo(550);
            }
            throw new \RuntimeException('kumo_refus_'.$code);
        }
        if ($code < 200 || $code >= 300) {
            throw new \RuntimeException('kumo_injoignable');
        }
        $d = json_decode($rep, true);
        if (is_array($d) && ($methode !== 'GET' || str_starts_with(ltrim($rep), '['))) { // « {} » se lirait comme une liste vide
            return $d;
        }
        if ($injection) {
            throw new IssueIncertaine;
        }
        if ($methode === 'GET') {
            throw new \RuntimeException('kumo_reponse_illisible');
        }

        return []; // levée, rebond : le corps n'est pas lu, le 200 fait foi ; une suspension sans identifiant est refusée par pause()
    }
}
