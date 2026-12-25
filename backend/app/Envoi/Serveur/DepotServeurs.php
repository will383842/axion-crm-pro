<?php

namespace App\Envoi\Serveur;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Envoi\Smtp\GardeHoteSmtp;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Serveurs d'envoi d'un espace (`envoi_serveurs`, dette K16-D5) : au plus UN actif, sinon la fabrique Kumo refuse tout envoi
 * (`source_ambigue`). Lecture et écriture sous le contexte de l'espace ET avec filtre `workspace_id` (RLS + filtre). Rien n'est
 * supprimé : un serveur se désactive et garde son époque et l'état de son tirage. Aucun réseau (l'hôte n'est pas résolu) ;
 * l'adresse effective et le secret viennent de la configuration et ne sont jamais rendus. Jamais appelé par une route.
 */
final class DepotServeurs
{
    public function __construct(private readonly DepotSocle $journal, private readonly DepotAccesServeur $acces) {}

    /** @return string `inscrit` | `reactive` | `inchange` */
    public function inscrire(string $ws, string $source, string $url, string $auteur): string
    {
        $this->exigerAuteur($auteur);
        $this->exigerSource($source);
        $base = $this->base($url);
        $configuree = $this->configuree('urls', $source);
        if ($configuree !== '' && $this->baseOuNull($configuree) !== $base) {
            throw new InvalidArgumentException('l’adresse n’est pas celle de cette source dans ENVOI_SERVEUR_URLS');
        }

        return $this->sousVerrou($ws, function (string $ws) use ($source, $base, $auteur): string {
            $ligne = DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->first(['url_base', 'actif']);
            if ($ligne !== null && ($this->baseOuNull((string) $ligne->url_base) ?? $ligne->url_base) !== $base) {
                throw new InvalidArgumentException('source déjà inscrite avec une autre adresse (un nouveau serveur = une nouvelle source)');
            }
            if ($ligne !== null && $ligne->actif) {
                return 'inchange';
            }
            $active = DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->value('source');
            if ($active !== null) {
                throw new InvalidArgumentException("la source « {$active} » est déjà active dans cet espace, la désactiver d’abord");
            }
            if ($ligne === null) {
                DB::table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => $source, 'url_base' => $base]);
            } else {
                DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->update(['actif' => true]);
            }
            $geste = $ligne === null ? 'inscrit' : 'reactive';
            $this->journal->journaliser($ws, 'serveur_envoi_' . $geste, $auteur, ['source' => $source]);

            return $geste;
        });
    }

    /**
     * Refus tant que des retraits attendent : ils partent vers la source active du moment, donc vers le PROCHAIN serveur, alors que le
     * message est peut-être dans la file de celui-ci.
     *
     * @return bool faux si la source était déjà inactive (rien changé)
     */
    public function desactiver(string $ws, string $source, string $auteur, bool $malgreRetraits = false): bool
    {
        $this->exigerAuteur($auteur);
        $this->exigerSource($source);

        return $this->sousVerrou($ws, function (string $ws) use ($source, $auteur, $malgreRetraits): bool {
            $actif = DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->value('actif');
            if ($actif === null) {
                throw new InvalidArgumentException('source inconnue dans cet espace');
            }
            if (! $actif) {
                return false;
            }
            $attente = $this->retraitsEnAttente($ws);
            if ($attente > 0 && ! $malgreRetraits) {
                throw new InvalidArgumentException("{$attente} demande(s) de retrait attendent encore de partir vers ce serveur. Lancer envoi:retraits:envoyer, vérifier, puis recommencer ; si le serveur est perdu, ajouter --malgre-retraits");
            }
            DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->update(['actif' => false]);
            $this->journal->journaliser($ws, 'serveur_envoi_desactive', $auteur, ['source' => $source] + ($attente > 0 ? ['retraits_en_attente' => $attente] : []));

            return true;
        });
    }

    /** Demandes de retrait (oppositions) de cet espace pas encore envoyées : `EnvoiRetraitsDemandes` les adresse à la source active du moment. */
    public function retraitsEnAttente(string $ws): int
    {
        return WorkspaceContext::run($ws, fn (): int => DB::table('envoi_retraits_demandes')->where('workspace_id', $ws)->where('statut', 'en_attente')->count());
    }

    /** @return list<array{source: string, actif: bool, tirage_arrete: bool, manque: list<string>, cree_le: string}> */
    public function lister(string $ws): array
    {
        $ws = $this->espace($ws);
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->orderBy('id')->get(['source', 'actif', 'tirage_bloque_le', 'cree_le']));

        return array_values(array_map(fn (object $l): array => [
            'source' => (string) $l->source,
            'actif' => (bool) $l->actif,
            'tirage_arrete' => $l->tirage_bloque_le !== null,
            'manque' => $this->acces->etat($ws, (string) $l->source)['etat'] === DepotAccesServeur::ENREGISTRE ? [] : $this->manque((string) $l->source),
            'cree_le' => (string) $l->cree_le,
        ], $lignes->all()));
    }

    /** @return list<string> variables sans entrée pour cette source : des NOMS, jamais une valeur */
    private function manque(string $source): array
    {
        return array_keys(array_filter(
            ['ENVOI_SERVEUR_URLS' => 'urls', 'ENVOI_SERVEUR_SECRETS' => 'secrets'],
            fn (string $cle): bool => $this->configuree($cle, $source) === '',
        ));
    }

    /**
     * Contexte de l'espace, transaction et verrou par espace : deux inscriptions simultanées se suivent, jamais deux actives.
     *
     * @template T
     *
     * @param  \Closure(string): T  $f
     * @return T
     */
    private function sousVerrou(string $ws, \Closure $f): mixed
    {
        $ws = $this->espace($ws);

        return WorkspaceContext::run($ws, fn (): mixed => DB::transaction(function () use ($ws, $f): mixed {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_serveurs|' || ?, 0))", [$ws]);

            return $f($ws);
        }));
    }

    /** UUID en minuscules (la RLS compare du texte) d'un espace existant et non supprimé. */
    private function espace(string $ws): string
    {
        $ws = strtolower($ws);
        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            throw new InvalidArgumentException('espace inconnu ou invalide');
        }

        return $ws;
    }

    private function exigerAuteur(string $auteur): void
    {
        if (! DepotIps::auteurValide($auteur)) {
            throw new InvalidArgumentException('auteur obligatoire (--auteur, 1 à 100 caractères, sans @)');
        }
    }

    /** Même forme que le CHECK de la table. */
    private function exigerSource(string $source): void
    {
        if (preg_match('/^[a-z0-9_-]{1,64}$/D', $source) !== 1) {
            throw new InvalidArgumentException('source invalide (1 à 64 caractères : a-z, 0-9, _ et -)');
        }
    }

    /** Adresse normalisée, avec la règle de forme du client. Une IP littérale doit être publique ; un nom n'est pas résolu ici. */
    private function base(string $url): string
    {
        return $this->baseOuNull($url) ?? throw new InvalidArgumentException('adresse invalide (https://hôte public, port 443 ou 8443, sans chemin, identifiant ni paramètre)');
    }

    private function baseOuNull(string $url): ?string
    {
        try {
            $forme = GardeHoteServeur::forme($url);
        } catch (ServeurEnvoiRefuse) {
            return null;
        }
        $ipPrivee = filter_var($forme['hote'], FILTER_VALIDATE_IP) !== false && ! GardeHoteSmtp::estPublique($forme['hote']);

        return $ipPrivee ? null : $forme['base'];
    }

    private function configuree(string $cle, string $source): string
    {
        $table = config('envoi.serveur.' . $cle, []);
        $valeur = is_array($table) ? ($table[$source] ?? '') : '';

        return is_string($valeur) ? $valeur : '';
    }
}
