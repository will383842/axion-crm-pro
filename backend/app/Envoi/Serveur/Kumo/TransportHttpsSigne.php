<?php

namespace App\Envoi\Serveur\Kumo;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Transport d'injection par HTTPS signé (`POST /v1/injections`, ADR K0 D7). Le corps du message, déjà RFC 5322 complet
 * (List-Unsubscribe, pied art. 14), part TEL QUEL en base64 : rien n'est reconstruit, aucun en-tête interne ajouté.
 * Plusieurs IP d'envoi : le champ `source` porte l'IP liée au domaine (`envoi:domaine-ip`), jamais devinée. Une seule IP : pas de champ ; domaine lié à une IP retirée : refus.
 * Aucun appel réseau dans une transaction ni sans les deux interrupteurs (contrôles du client).
 */
final class TransportHttpsSigne implements TransportInjection
{
    private const MAX_MESSAGE_OCTETS = 1_048_576;

    /** 503 après lesquels on réessaie : report d'ATTENTE, jamais plafonné, le contact n'est jamais écarté. */
    private const ERREURS_ATTENTE = ['espace_en_pause', 'source_requise', 'sources_invalides', 'indisponible', 'injection_en_cours'];

    public function __construct(private readonly ClientServeurEnvoiHmac $client, private readonly DepotIps $ips = new DepotIps) {}

    public function envoyer(MessageAEnvoyer $message, string $jeton, string $source = ''): int
    {
        if ($message->idInjection === null || $message->cheminRetour === null) {
            throw ServeurEnvoiRefuse::motif('identifiant ou chemin de retour absent');
        }
        if (strlen($message->corps) > self::MAX_MESSAGE_OCTETS) {
            throw ServeurEnvoiRefuse::motif('message trop volumineux');
        }
        $ip = $this->ipDEnvoi($message);
        $corps = json_encode([
            'id_injection' => $message->idInjection,
            'mail_from' => $message->cheminRetour,
            'rcpt_to' => $message->destinataire,
            'message' => base64_encode($message->corps),
        ] + ($ip === null ? [] : ['source' => $ip]), JSON_THROW_ON_ERROR);

        ['statut' => $statut, 'json' => $json, 'reessayer_dans' => $delai] = $this->client->injecter($message->workspaceId, $source, $corps);

        $erreur = $json['erreur'] ?? null;
        if (in_array($statut, [422, 429, 503], true) && in_array($erreur, RefusGardeFou::MOTIFS, true)) {
            throw new RefusGardeFou($erreur, $delai);
        }

        return match ($statut) {
            202 => 250,
            429 => self::codeSmtp($json, 400, 499),
            422 => $erreur === 'source_inconnue'
                ? throw new InjectionEnAttente($erreur) // l'IP du domaine manque au serveur : le message n'est pas en cause
                : self::codeSmtp($json, 500, 599),
            503 => in_array($json['erreur'] ?? null, self::ERREURS_ATTENTE, true)
                ? throw new InjectionEnAttente($json['erreur'])
                : throw new CoupureTransport(false),
            504 => throw new CoupureTransport(true),
            409 => ($json['erreur'] ?? null) === 'retire'
                ? throw new InjectionRetiree
                : throw new CoupureTransport(true), // id déjà utilisé : sort incertain, jamais renvoyé
            401 => self::horloge($json, $message->workspaceId),
            default => throw ServeurEnvoiRefuse::motif('réponse inattendue.'),
        };
    }

    /** L'IP liée au domaine de l'expéditeur ; null si l'espace n'a jamais eu plusieurs IP (la passerelle prend sa seule source). */
    private function ipDEnvoi(MessageAEnvoyer $message): ?string
    {
        try {
            $domaine = Fournisseur::domaine($message->expediteur);
            if (! $this->ips->plusieursIps($message->workspaceId) && ! $this->ips->lieAUneIpRetiree($message->workspaceId, $domaine)) {
                return null;
            }
            $ip = $this->ips->ipDuDomaine($message->workspaceId, $domaine);
        } catch (Throwable $e) {
            Log::error('envoi.ip_du_domaine_illisible', ['workspace_id' => $message->workspaceId, 'classe' => $e::class]);
            throw new InjectionEnAttente(InjectionEnAttente::IP_ILLISIBLE);
        }

        return $ip ?? throw new InjectionEnAttente(InjectionEnAttente::DOMAINE_SANS_IP);
    }

    /** @param array<string, mixed> $json */
    private static function codeSmtp(array $json, int $min, int $max): int
    {
        $code = $json['code_smtp'] ?? null;
        if (! is_int($code) || $code < $min || $code > $max) {
            throw ServeurEnvoiRefuse::motif('code SMTP absent ou hors plage.'); // jamais inventé
        }

        return $code;
    }

    /** @param array<string, mixed> $json */
    private static function horloge(array $json, string $workspaceId): never
    {
        if (($json['erreur'] ?? null) !== 'horloge_hors_fenetre') {
            throw ServeurEnvoiRefuse::motif('réponse en erreur (statut 401).');
        }
        Log::critical('envoi.passerelle_horloge_hors_fenetre : injection refusée pour écart d\'horloge, rien n\'est parti.', ['workspace_id' => $workspaceId]);

        throw new CoupureTransport(false);
    }
}
