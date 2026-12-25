<?php

namespace App\Envoi\Dkim;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\Dns\PlanDns;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\DepotServeurs;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * EM-14 — clés DKIM des domaines d'envoi, créées SUR le serveur d'envoi. Le CRM demande, puis ne garde que la clé PUBLIQUE et le
 * sélecteur, pour montrer l'enregistrement DNS à copier. `etat()` ne fait aucun appel réseau.
 */
final class ClesDkim
{
    public const ROLES = ['principal', 'secours'];

    /** Même valeur que le plan DNS d'un domaine sans configuration (EcrituresInfrastructure). */
    private const SELECTEUR = 'axion';

    private const INDISPONIBLE = [
        'serveur_non_configure' => 'La création des clés n’est pas disponible : aucun serveur d’envoi n’est configuré pour cet espace.',
        'envoi_eteint' => 'La création des clés n’est pas disponible : la liaison avec le serveur d’envoi est éteinte.',
        'code_non_disponible' => 'La création des clés n’est pas disponible : le code de confirmation ne peut pas être envoyé au propriétaire par courriel. Prévenez l’administrateur.',
    ];

    /** Mots de la passerelle => refus de la console. Tout autre mot est une panne, jamais recopié. */
    private const REFUS = [
        'cle_deja_presente' => ['cle_deja_presente', 'Une clé existe déjà sur le serveur d’envoi pour ce domaine. Elle n’est jamais remplacée : le responsable du serveur peut relire son enregistrement DNS.'],
        'role_deja_pris' => ['cle_deja_presente', 'Une clé existe déjà sur le serveur d’envoi à cette place, sous un autre nom. Elle n’est jamais remplacée.'],
        'domaine_non_autorise' => ['domaine_non_autorise', 'Ce domaine n’est pas dans la liste autorisée du serveur d’envoi. Cette liste se complète sur le serveur, jamais depuis la console.'],
        'dkim_non_disponible' => ['dkim_non_disponible', 'La création des clés n’est pas ouverte sur le serveur d’envoi : sa liste de domaines autorisés est absente ou refusée.'],
        'introuvable' => ['dkim_non_disponible', 'Le serveur d’envoi ne connaît pas encore cette demande : il doit être mis à jour.'],
    ];

    public function __construct(
        private readonly ClientServeurEnvoiHmac $client,
        private readonly DepotServeurs $serveurs,
        private readonly CodeProprietaire $code,
        private readonly DecisionFeuVert $decision,
        private readonly ListeFeuVert $feuVert,
        private readonly DepotSocle $commandes,
    ) {}

    /**
     * @return array{disponible: bool, raison: ?string, message: string, cles: list<array<string, mixed>>}
     *
     * @throws RefusDkim 404 domaine inconnu de cet espace
     */
    public function etat(string $ws, int $domaineId): array
    {
        $domaine = $this->domaine($ws, $domaineId);
        $raison = $this->indisponible($ws);
        $cles = [];
        foreach (self::ROLES as $role) {
            $l = $this->derniere($ws, $domaine, $role);
            if ($l !== null) {
                $cles[] = [
                    'role' => $role, 'selecteur' => (string) $l->selecteur, 'etat' => $l->publique === null ? 'sans_reponse' : 'creee',
                    'demandee_le' => Carbon::parse((string) $l->demande_le)->utc()->toIso8601String(),
                    'enregistrement' => $l->publique === null ? null : self::enregistrement($domaine, (string) $l->selecteur, (string) $l->publique),
                ];
            }
        }

        return ['disponible' => $raison === null, 'raison' => $raison, 'message' => $raison === null ? '' : self::INDISPONIBLE[$raison], 'cles' => $cles];
    }

    /** @throws RefusDkim */
    public function demanderCode(string $ws, string $userId, int $domaineId, string $role): void
    {
        $domaine = $this->domaine($ws, $domaineId);
        $this->exigerCreable($ws, $domaine, $role);
        $selecteur = $this->selecteur($ws, $domaine, $role);
        $quoi = 'créer la clé DKIM ' . ($role === 'secours' ? 'de secours' : 'principale') . " du domaine {$domaine} (sélecteur « {$selecteur} »)";
        if (! $this->code->envoyer($ws, $userId, self::geste($domaineId, $domaine, $role, $selecteur), $quoi)) {
            throw new RefusDkim('courriel_indisponible', 'Le code n’a pas pu partir : réessayez dans quelques minutes.', 503);
        }
        $this->journal('code_demande', $ws, $userId, $domaineId, $role);
    }

    /** @throws RefusDkim */
    public function creer(string $ws, string $userId, string $auteur, int $domaineId, string $role, #[\SensitiveParameter] string $code): void
    {
        $domaine = $this->domaine($ws, $domaineId);
        try {
            $source = $this->exigerCreable($ws, $domaine, $role);
            $selecteur = $this->selecteur($ws, $domaine, $role);
            if ($code === '') {
                throw new RefusDkim('code_requis', 'Saisissez le code reçu par le propriétaire de l’espace.', 403);
            }
            if (! $this->code->verifier($ws, $userId, self::geste($domaineId, $domaine, $role, $selecteur), $code)) {
                throw new RefusDkim('code_refuse', 'Code faux, expiré ou déjà utilisé : demandez-en un autre.', 403);
            }
            [$commandeId, $tentative] = $this->demande($ws, $userId, $domaine, $role, $selecteur);
            $this->journal('demandee', $ws, $userId, $domaineId, $role);
            $panne = null;
            try {
                $r = $this->client->genererDkim($ws, $source, $commandeId, $domaine, $selecteur, $role);
            } catch (\Throwable $e) {
                $r = ['erreur' => null];
                $panne = $e;
            }
            if (! isset($r['publique'])) {
                $refus = self::REFUS[$r['erreur'] ?? ''] ?? null;
                if ($refus !== null) {
                    $this->commandes->journaliser($ws, ListeFeuVert::DKIM_REFUSEE, $userId, $tentative); // refus certain : rien n'a été créé
                    throw new RefusDkim($refus[0], $refus[1]);
                }
                // Issue inconnue : la clé existe peut-être. L'envoi se ferme tout de suite, sans attendre que la demande soit refaite.
                $this->retirerFeuVert($ws, 'Création d’une clé DKIM restée sans réponse : refaire la demande, puis un essai à blanc.', $auteur);
                if ($panne !== null && ! $panne instanceof ServeurEnvoiRefuse) {
                    throw $panne;
                }
                throw new RefusDkim('serveur_injoignable', 'Le serveur d’envoi n’a pas donné de réponse valable. Par prudence, le feu vert est retiré. Refaites la demande : si la clé a été créée, elle sera retrouvée.', 503);
            }
        } catch (RefusDkim $e) {
            $this->journal('refusee', $ws, $userId, $domaineId, $role, ['motif' => $e->erreur]);
            throw $e;
        }
        $this->recevoir($ws, $commandeId, $r['publique'], $auteur);
        $this->journal('creee', $ws, $userId, $domaineId, $role);
    }

    /** La clé et le retrait du feu vert vont ensemble : jamais une clé nouvelle sous un feu vert ancien. */
    private function recevoir(string $ws, string $commandeId, string $publique, string $auteur): void
    {
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $commandeId, $publique, $auteur): void {
            DecisionFeuVert::verrouiller($ws);
            $ecrite = DB::table('envoi_dkim_publiques')->where('workspace_id', $ws)->where('commande_id', $commandeId)->whereNull('publique')
                ->update(['publique' => $publique, 'recue_le' => now()]);
            if ($ecrite === 1) {
                $this->retirerFeuVert($ws, 'Nouvelle clé de signature DKIM : la mettre en service, refaire un essai à blanc, puis accorder de nouveau.', $auteur);
            }
        }));
    }

    private function retirerFeuVert(string $ws, string $motif, string $auteur): void
    {
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $motif, $auteur): void {
            DecisionFeuVert::verrouiller($ws);
            if (($this->feuVert->derniereDecision($ws)['decision'] ?? null) === 'accorde') {
                $this->decision->decider($ws, 'retire', $motif, $auteur, null);
            }
        }));
    }

    /**
     * Demande en attente pour cette clé, réutilisée avec son `commande_id` : si la réponse s'est perdue, le serveur rend la même clé.
     * Sous verrou : deux clics simultanés font une seule demande.
     *
     * Chaque tentative est notée AVANT l'appel : tant qu'elle n'a pas reçu un refus certain, l'essai à blanc d'avant ne compte plus et
     * l'envoi s'arrête ({@see ListeFeuVert}), même si le CRM tombe pendant l'appel.
     *
     * @return array{0: string, 1: array<string, string>} le `commande_id` et la tentative, à noter à l'identique si elle est refusée
     */
    private function demande(string $ws, string $userId, string $domaine, string $role, string $selecteur): array
    {
        return WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $userId, $domaine, $role, $selecteur): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["envoi_dkim|{$ws}|{$domaine}"]);
            $id = DB::table('envoi_dkim_publiques')->where('workspace_id', $ws)->where('domaine', $domaine)->where('role', $role)
                ->where('selecteur', $selecteur)->whereNull('publique')->orderByDesc('id')->value('commande_id');
            if ($id === null) {
                DB::table('envoi_dkim_publiques')->insert(['workspace_id' => $ws, 'domaine' => $domaine, 'role' => $role, 'selecteur' => $selecteur,
                    'commande_id' => $id = (string) Str::uuid(), 'demande_par' => $userId, 'demande_le' => now()]);
            }

            $tentative = ['commande_id' => (string) $id, 'domaine' => $domaine, 'role' => $role, 'selecteur' => $selecteur, 'tentative' => (string) Str::uuid()];
            $this->commandes->journaliser($ws, ListeFeuVert::DKIM_DEMANDEE, $userId, $tentative);

            return [(string) $id, $tentative];
        }));
    }

    /** @return string la source (serveur) à qui demander */
    private function exigerCreable(string $ws, string $domaine, string $role): string
    {
        $raison = $this->indisponible($ws);
        if ($raison !== null) {
            throw new RefusDkim('dkim_non_disponible', self::INDISPONIBLE[$raison]);
        }
        if ($this->derniere($ws, $domaine, $role)?->publique !== null) {
            throw new RefusDkim('cle_deja_presente', 'Cette clé existe déjà : elle n’est jamais remplacée.');
        }

        return (string) $this->source($ws);
    }

    private function indisponible(string $ws): ?string
    {
        return match (true) {
            $this->source($ws) === null => 'serveur_non_configure',
            config('envoi.reel_actif') !== true || config('envoi.k1_actif') !== true => 'envoi_eteint',
            ! $this->code->disponible() => 'code_non_disponible',
            default => null,
        };
    }

    /** Exactement un serveur actif, adresse et secret posés ; base et configuration seulement, aucun réseau. */
    private function source(string $ws): ?string
    {
        $actifs = array_values(array_filter($this->serveurs->lister($ws), static fn (array $s): bool => $s['actif']));

        return count($actifs) === 1 && $actifs[0]['manque'] === [] ? $actifs[0]['source'] : null;
    }

    private function domaine(string $ws, int $id): string
    {
        $nom = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->where('id', $id)->value('nom'));

        return $nom === null ? throw new RefusDkim('introuvable', 'Domaine introuvable.', 404) : (string) $nom;
    }

    /** Principal : celui que le contrôle DNS attend. Secours : le nom du principal suivi de « -2 ». */
    private function selecteur(string $ws, string $domaine, string $role): string
    {
        $configure = ((array) config('envoi.dns.domaines', []))[$domaine]['selecteur'] ?? self::SELECTEUR;
        $s = is_string($configure) ? $configure : '';
        if ($role === 'secours') {
            $principal = $this->derniere($ws, $domaine, 'principal');
            $s = ($principal?->publique !== null ? (string) $principal->selecteur : $s) . '-2';
        }
        if (! ClientServeurEnvoiHmac::selecteurDkimValide($s)) {
            throw new RefusDkim('selecteur_invalide', 'Le nom de clé (sélecteur) prévu pour ce domaine dans la configuration des contrôles DNS n’est pas accepté : lettres minuscules, chiffres et tirets.');
        }

        return $s;
    }

    /** La clé reçue, sinon la dernière demande sans réponse. */
    private function derniere(string $ws, string $domaine, string $role): ?\stdClass
    {
        return WorkspaceContext::run($ws, fn (): ?\stdClass => DB::table('envoi_dkim_publiques')->where('workspace_id', $ws)->where('domaine', $domaine)->where('role', $role)
            ->orderByRaw('publique IS NULL')->orderByDesc('id')->first(['selecteur', 'publique', 'demande_le']));
    }

    /** @return array{type: string, nom: string, valeur: string, chaines: list<string>} */
    private static function enregistrement(string $domaine, string $selecteur, string $publique): array
    {
        $valeur = 'v=DKIM1; k=rsa; p=' . $publique;

        return ['type' => 'TXT', 'nom' => $selecteur . '._domainkey.' . $domaine, 'valeur' => $valeur, 'chaines' => PlanDns::decouperTxt($valeur)];
    }

    /** Tout ce que le code autorise : changer l'un de ces mots, c'est une autre demande. L'espace et la personne y sont liés par la table. */
    private static function geste(int $domaineId, string $domaine, string $role, string $selecteur): string
    {
        return "dkim|{$domaineId}|{$domaine}|{$role}|{$selecteur}";
    }

    /** @param array<string, string> $contexte */
    private function journal(string $action, string $ws, string $userId, int $domaineId, string $role, array $contexte = []): void
    {
        AuditLogger::log('envoi.dkim.' . $action, ['workspace_id' => $ws, 'actor_user_id' => $userId, 'resource_type' => 'envoi_domaine', 'resource_id' => $domaineId, 'role' => $role] + $contexte);
    }
}
