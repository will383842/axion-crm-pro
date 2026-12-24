<?php

namespace App\Http\Controllers\Api;

use App\Crm\Collecte\Recette\RecetteCourante;
use App\Jobs\PassageRecetteJob;
use App\Services\Audit\AuditHashChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V2-15b — lancer maintenant, mettre en pause, reprendre, arrêter un passage de collecte (05 §6.1).
 *
 *   POST /collecte/sites/{site}/passages            : `mode=reel` réservé au PROPRIÉTAIRE (403 sinon) ; `essai` (défaut) reste traité par V1-42.
 *   POST /collecte/passages/{passage}/pause         : un passage en cours passe en pause (le job s'arrête à la prochaine tranche).
 *   POST /collecte/passages/{passage}/reprise       : PROPRIÉTAIRE seul (403 sinon, elle relance des lectures réelles) ; le MÊME passage repart (aucun second passage, l'ingestion ne crée jamais deux fois une page).
 *   POST /collecte/passages/{passage}/arret         : arrêt définitif (`arrete_manuel`).
 *
 * Un lancement réel est refusé (409 avec motif lisible) tant que : l'interrupteur est fermé, la notice ou le registre manque,
 * le site n'est pas actif, l'essai de la recette courante n'est pas réussi, la recette est « à réparer », ou un passage est déjà ouvert.
 * Aucune prise de contact, aucun envoi : seules des lignes du journal `collecte_passages` sont écrites (jamais supprimées).
 */
class CollectePassagesController extends ApiController
{
    private const COLLECTE_FERMEE = 'la collecte réelle (COLLECTE_SITES_REEL_ENABLED) est fermée';

    public function __construct(private readonly AuditHashChain $audit, private readonly CollecteSitesController $sites) {}

    public function lancer(Request $r, string $site): JsonResponse
    {
        $mode = $r->input('mode', 'essai');
        if ($mode !== 'reel') {
            return $this->sites->lancer($r, $site); // essai : comportement V1-42 inchangé
        }
        $espace = $this->espaceOu403();
        $auteur = $this->auteur($r);
        $ligne = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->first();
        abort_if($ligne === null, 404);
        if ($this->role($espace, $auteur) !== 'owner') {
            return response()->json(['message' => 'Lancer un passage réel est réservé au propriétaire de l\'espace.'], 403);
        }
        $cle = $this->cle($r, $site);
        if ($cle === false) {
            return response()->json(['message' => 'Données invalides.', 'erreurs' => ['cle' => 'entre 8 et 64 caractères, sans espace']], 422);
        }

        return DB::transaction(function () use ($espace, $site, $auteur, $ligne, $cle): JsonResponse {
            // Verrou du site : deux clics simultanés ne créent pas deux passages.
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->lockForUpdate()->first(['id']);
            if ($cle !== null && ($deja = DB::table('collecte_passages')->where('workspace_id', $espace)->where('dedup_key', $cle)->first(['id', 'site_id'])) !== null) {
                return $deja->site_id === $site
                    ? response()->json(['data' => ['id' => $deja->id, 'mode' => 'reel', 'rejoue' => true]], 202)
                    : response()->json(['message' => 'Clé d\'idempotence déjà utilisée.'], 409);
            }
            $motif = $this->motifRefus($espace, $ligne);
            if ($motif !== null) {
                return response()->json(['message' => 'Passage refusé.', 'motif' => $motif], 409);
            }
            $version = (int) RecetteCourante::requete($espace, $site)->max('version');
            $id = (string) Str::uuid();
            DB::table('collecte_passages')->insert([
                'id' => $id, 'workspace_id' => $espace, 'systeme' => 'sites', 'site_id' => $site, 'recette_version' => $version,
                'mode' => 'reel', 'moteur' => 'http', 'declencheur' => 'ecran', 'lance_par' => $auteur, 'dedup_key' => $cle,
            ]);
            $this->journal($espace, $auteur, 'COLLECTE_PASSAGE_LANCE', 'collecte/sites/' . $site . '/passages | passage ' . $id . ' (reel)', 202, $id);
            dispatch((new PassageRecetteJob($site, $id, 'ecran'))->pourEspace($espace)->afterCommit());

            return response()->json(['data' => ['id' => $id, 'mode' => 'reel', 'issue' => 'en_cours']], 202);
        });
    }

    public function pause(Request $r, string $passage): JsonResponse
    {
        return $this->transition($r, $passage, 'pause', ['en_cours'], ['issue' => 'pause', 'motif_arret' => 'pause_demandee'], 'COLLECTE_PASSAGE_PAUSE');
    }

    public function reprise(Request $r, string $passage): JsonResponse
    {
        return $this->transition($r, $passage, 'reprise', ['pause'], ['issue' => 'en_cours', 'motif_arret' => 'reprise_demandee', 'fin_le' => null], 'COLLECTE_PASSAGE_REPRISE');
    }

    public function arret(Request $r, string $passage): JsonResponse
    {
        return $this->transition($r, $passage, 'arret', ['en_cours', 'pause'], ['issue' => 'arrete_manuel', 'motif_arret' => 'arret_demande', 'fin_le' => DB::raw('GREATEST(now(), debut_le)')], 'COLLECTE_PASSAGE_ARRET');
    }

    /**
     * @param  list<string>  $depuis  états acceptés (sinon 409)
     * @param  array<string, mixed>  $champs
     */
    private function transition(Request $r, string $passage, string $action, array $depuis, array $champs, string $methode): JsonResponse
    {
        $espace = $this->espaceOu403();
        $auteur = $this->auteur($r);

        return DB::transaction(function () use ($espace, $auteur, $passage, $action, $depuis, $champs, $methode): JsonResponse {
            $p = DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->lockForUpdate()->first();
            abort_if($p === null, 404);
            // La reprise redéclenche une lecture RÉELLE : réservée au propriétaire, comme le lancement (403 avant tout 409).
            if ($action === 'reprise' && $this->role($espace, $auteur) !== 'owner') {
                return response()->json(['message' => 'Reprendre un passage réel est réservé au propriétaire de l\'espace.'], 403);
            }
            if ($p->systeme !== 'sites' || $p->mode !== 'reel' || $p->site_id === null) {
                return response()->json(['message' => 'Action refusée.', 'motif' => 'seul un passage réel d\'un site se pilote ici'], 409);
            }
            if (! in_array($p->issue, $depuis, true)) {
                return response()->json(['message' => 'Action refusée.', 'motif' => 'le passage est « ' . $p->issue . ' » : ' . $action . ' impossible'], 409);
            }
            // Collecte éteinte : le job clôrait aussitôt le passage pour de bon. Refusé ici, il reste en pause et pourra repartir.
            if ($action === 'reprise' && config('collecte.sites_reel_enabled') !== true) {
                return response()->json(['message' => 'Reprise refusée.', 'motif' => self::COLLECTE_FERMEE], 409);
            }
            DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->update($champs);
            $this->journal($espace, $auteur, $methode, 'collecte/passages/' . $passage . '/' . $action, 200, $passage);
            if ($action === 'reprise') {
                // Le MÊME passage repart ; la lecture déjà faite aujourd'hui est comptée par `LecturesDuJour`, l'ingestion dédoublonne.
                dispatch((new PassageRecetteJob((string) $p->site_id, $passage, 'ecran'))->pourEspace($espace)->afterCommit());
            }
            $a = DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->first(['id', 'issue', 'motif_arret']);

            return response()->json(['data' => ['id' => $a?->id, 'issue' => $a?->issue, 'motif_arret' => $a?->motif_arret]]);
        });
    }

    /** Motif lisible du refus, ou null si le passage peut partir. */
    private function motifRefus(string $espace, \stdClass $site): ?string
    {
        if ($site->statut === 'archive') {
            return 'site archivé';
        }
        $technique = PassageRecetteJob::refus($site);
        if ($technique !== null) {
            return match ($technique) {
                'interrupteur_ferme' => self::COLLECTE_FERMEE,
                'notice_absente' => 'la notice d\'information publique est absente',
                'registre_absent' => 'la mention au registre des traitements est absente',
                'site_non_actif' => 'le site n\'est pas actif',
                default => $technique,
            };
        }
        $recette = RecetteCourante::requete($espace, (string) $site->id)->orderByDesc('version')->first(['version', 'version_parente', 'auteur']);
        if ($recette === null) {
            return 'aucune recette pour ce site';
        }
        $version = (int) $recette->version;
        $passages = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site->id)->where('recette_version', $version);
        if ((clone $passages)->where('mode', 'reel')->where('issue', 'arrete_recette_cassee')->exists()) {
            return 'la recette est à réparer (version ' . $version . ')';
        }
        // V2-16b : une réparation validée a été essayée sous le numéro de sa proposition (même définition).
        $essayees = str_starts_with((string) $recette->auteur, RecetteCourante::VALIDEE) ? [$version, (int) $recette->version_parente] : [$version];
        if (! DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site->id)->whereIn('recette_version', $essayees)
            ->where('mode', 'essai')->where('issue', 'reussi')->exists()) {
            return 'l\'essai de la recette (version ' . $version . ') n\'est pas validé';
        }
        if (DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site->id)->where('mode', 'reel')->whereIn('issue', ['en_cours', 'pause'])->exists()) {
            return 'un passage est déjà ouvert pour ce site';
        }

        return null;
    }

    /** null : pas de clé ; false : clé invalide. */
    private function cle(Request $r, string $site): string|false|null
    {
        $brute = ($r->header('Idempotency-Key') ?? $r->input('cle'));
        if ($brute === null || $brute === '') {
            return null;
        }
        if (! is_string($brute) || ! preg_match('/^[A-Za-z0-9._-]{8,64}$/', $brute)) {
            return false;
        }

        return 'ecran:' . substr($site, 0, 8) . ':' . $brute;
    }

    private function journal(string $espace, string $auteur, string $methode, string $chemin, int $statut, string $passage): void
    {
        $this->audit->record([
            'workspace_id' => $espace, 'user_id' => $auteur, 'method' => $methode, 'path' => $chemin, 'status' => $statut,
            'payload_hash' => hash('sha256', json_encode(['passage' => $passage, 'methode' => $methode], JSON_THROW_ON_ERROR)),
        ]);
    }

    private function role(string $espace, string $auteur): ?string
    {
        $role = DB::table('user_workspaces')->where('workspace_id', $espace)->where('user_id', $auteur)->whereNull('revoked_at')->value('role_slug');

        return is_string($role) ? $role : null;
    }

    private function auteur(Request $r): string
    {
        $id = $r->user()?->id;
        abort_if($id === null, 401);

        return (string) $id;
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }
}
