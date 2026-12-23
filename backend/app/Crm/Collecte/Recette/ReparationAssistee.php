<?php

namespace App\Crm\Collecte\Recette;

use App\Crm\Claude\ClientClaude;
use App\Crm\Claude\ErreurClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use App\Jobs\EssaiRecetteJob;
use App\Services\Audit\AuditHashChain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V2-16b — RÉPARATION d'une recette par Claude.
 *
 *   1. Trois pages du site sont lues par le moteur (anti-SSRF, robots, rythme) : 1 fiche de référence et 2 fiches
 *      actuelles, réduites et masquées comme à la création (`MasquePage`) ; au moindre doute, rien ne part.
 *   2. Claude est appelé sous le MÊME plafond mensuel « recettes » que la création, avec le même verrou.
 *   3. La réponse validée devient une version PROPOSÉE (origine `claude`, ajout seul), puis un essai est demandé.
 *      L'ancienne version reste la courante.
 *   4. `valider()` : geste humain, permis seulement après un essai réussi de la proposition.
 */
final class ReparationAssistee
{
    private const SCHEMA = [
        'type' => 'object', 'required' => ['recette'], 'additionalProperties' => false,
        'properties' => ['recette' => ['type' => 'string']],
    ];

    public function __construct(private readonly ?RotationCles $rotation = null) {}

    /** Pourquoi la réparation est impossible maintenant, ou null. Aucun appel. */
    public static function motifInactif(string $espace, \stdClass $site, \stdClass $recette): ?string
    {
        $courante = RecetteCourante::requete($espace, (string) $site->id)->orderByDesc('version')->value('version');

        return match (true) {
            ! (bool) config('collecte.recettes_claude_enabled', false) => 'la réparation avec Claude est fermée (COLLECTE_RECETTES_CLAUDE_ENABLED)',
            ! (bool) config('crm.enrichissement.payant_actif', false) => 'enrichissement payant désactivé',
            $site->statut === 'archive' => 'site archivé',
            (int) $courante !== (int) $recette->version => 'cette version n\'est plus la recette courante',
            $recette->moteur !== 'http' => 'les recettes à navigateur ne se réparent pas encore',
            CreationAssistee::depenseDuMois($espace) >= CreationAssistee::plafondMicro() => 'plafond de dépense Claude atteint',
            default => null,
        };
    }

    /**
     * À appeler dans le contexte de l'espace, après `motifInactif()`.
     *
     * @param  array{0: string, 1: string, 2: string}  $urls  fiche de référence, puis les 2 fiches actuelles
     * @return array{version: int, cout_micro: int, essai: string}
     */
    public function reparer(string $espace, \stdClass $site, \stdClass $recette, array $urls, string $auteur): array
    {
        $domaine = (string) $site->domaine;
        foreach ($urls as $url) {
            if (! Transport::dansLeSite($url, $domaine)) {
                throw new ErreurCreation('url_hors_site');
            }
        }

        // Le même verrou que la création : un seul appel payant à la fois par espace.
        return Cache::lock("collecte:creation-assistee:{$espace}", CreationAssistee::VERROU_SECONDES)->block(5, function () use ($espace, $site, $recette, $urls, $auteur, $domaine): array {
            $pages = $this->lirePages($espace, $site, $urls);
            $r = $this->interroger($espace, $domaine, (string) $recette->definition, $pages);

            $version = DB::transaction(function () use ($espace, $site, $recette, $r, $auteur): int {
                $version = (int) DB::table('collecte_recettes')->where('site_id', $site->id)->max('version') + 1;
                $json = (string) json_encode($r['definition'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                DB::table('collecte_recettes')->insert([
                    'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site->id, 'version' => $version,
                    'format' => 'recette.v2', 'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => 'http',
                    'etat' => 'brouillon', 'origine' => 'claude', 'version_parente' => (int) $recette->version,
                    'cout_claude_micro' => $r['cout_micro'], 'auteur' => RecetteCourante::PROPOSITION . $auteur,
                ]);
                (new AuditHashChain)->record([
                    'workspace_id' => $espace, 'user_id' => $auteur, 'method' => 'COLLECTE_RECETTE_REPARATION',
                    'path' => 'collecte/sites/' . $site->id . ' | recette v' . $version . ' proposée (claude)', 'status' => 201,
                    'payload_hash' => hash('sha256', $json),
                ]);

                return $version;
            });
            dispatch((new EssaiRecetteJob((string) $site->id, $version))->pourEspace($espace));

            return ['version' => $version, 'cout_micro' => $r['cout_micro'], 'essai' => 'demande'];
        });
    }

    /**
     * La proposition la plus récente faite à partir de cette version, avec le résultat de son dernier essai.
     *
     * @return array{version: int, definition: array<string, mixed>, essai: ?string, remplissage: array<string, float>}|null
     */
    public static function proposition(string $espace, string $site, int $parente, ?int $version = null): ?array
    {
        $q = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)
            ->where('version_parente', $parente)->where('auteur', 'like', RecetteCourante::PROPOSITION . '%');
        $p = ($version === null ? $q : $q->where('version', $version))->orderByDesc('version')->first(['version', 'definition']);
        if ($p === null) {
            return null;
        }
        $essai = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)->where('mode', 'essai')
            ->where('recette_version', $p->version)->orderByDesc('debut_le')->orderByDesc('id')->first(['issue', 'compteurs']);
        $compteurs = json_decode((string) ($essai->compteurs ?? ''), true);

        return [
            'version' => (int) $p->version,
            'definition' => (array) json_decode((string) $p->definition, true),
            'essai' => $essai?->issue,
            'remplissage' => array_map('floatval', (array) ($compteurs['remplissage'] ?? [])),
        ];
    }

    /**
     * Validation HUMAINE : ajoute la copie qui devient la recette courante. Rend le numéro créé, ou le motif du refus.
     */
    public function valider(string $espace, string $site, int $ancienne, int $version, string $auteur): int|string
    {
        return DB::transaction(function () use ($espace, $site, $ancienne, $version, $auteur): int|string {
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)->lockForUpdate()->first(['id']);
            if ((int) RecetteCourante::requete($espace, $site)->max('version') !== $ancienne) {
                return 'cette version n\'est plus la recette courante';
            }
            $p = self::proposition($espace, $site, $ancienne, $version);
            if ($p === null) {
                return 'proposition introuvable';
            }
            if ($p['essai'] !== 'reussi') {
                return 'l\'essai de la proposition n\'est pas réussi';
            }
            $source = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)->where('version', $version)->first();
            if ($source === null) {
                return 'proposition introuvable';
            }
            $nouvelle = (int) DB::table('collecte_recettes')->where('site_id', $site)->max('version') + 1;
            DB::table('collecte_recettes')->insert([
                'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site, 'version' => $nouvelle,
                'format' => $source->format, 'definition' => $source->definition, 'empreinte' => $source->empreinte,
                'moteur' => $source->moteur, 'etat' => 'validee', 'origine' => 'claude', 'version_parente' => $version,
                'cout_claude_micro' => null, 'auteur' => RecetteCourante::VALIDEE . $auteur,
            ]);
            // La référence de casse devient le remplissage mesuré par l'essai de la recette validée.
            DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $site)
                ->update(['remplissage_reference' => json_encode($p['remplissage'])]);
            (new AuditHashChain)->record([
                'workspace_id' => $espace, 'user_id' => $auteur, 'method' => 'COLLECTE_RECETTE_VALIDATION',
                'path' => 'collecte/sites/' . $site . ' | recette v' . $nouvelle . ' validée (proposition v' . $version . ')', 'status' => 201,
                'payload_hash' => (string) $source->empreinte,
            ]);

            return $nouvelle;
        });
    }

    /**
     * @param  array{0: string, 1: string, 2: string}  $urls
     * @return list<string> les 3 pages réduites et masquées
     */
    private function lirePages(string $espace, \stdClass $site, array $urls): array
    {
        return LecturesDuJour::sous((string) $site->id, function () use ($espace, $site, $urls): array {
            $transport = new Transport((string) $site->domaine, 90, 10, null, null);
            $rythme = new Rythme(['plafond_passage' => 6] + EssaiRecetteJob::reglagesDuRythme($site), LecturesDuJour::faits($espace, (string) $site->id), null);
            $pages = [];
            try {
                foreach ($urls as $url) {
                    $lu = $rythme->lire($transport, $url, 'html');
                    if ($lu['refus'] !== null || $lu['code'] < 200 || $lu['code'] >= 300) {
                        throw new ErreurCreation('page_illisible');
                    }
                    $analyse = MasquePage::analyser($lu['corps']);
                    if ($analyse['incomplet'] || $analyse['page'] === '') {
                        throw new ErreurCreation($analyse['incomplet'] ? 'masque_incomplet' : 'page_vide');
                    }
                    $pages[] = $analyse['page'];
                }
            } finally {
                LecturesDuJour::compter((string) $site->id, $rythme->etat()['passage']);
            }

            return $pages;
        });
    }

    /**
     * @param  list<string>  $pages
     * @return array{definition: array<string, mixed>, cout_micro: int}
     */
    private function interroger(string $espace, string $domaine, string $ancienne, array $pages): array
    {
        // L'ancienne recette ne part que si elle passe le même contrôle que les pages.
        $ancienne = MasquePage::propre($ancienne) ? "\n\nRecette actuelle, qui ne fonctionne plus :\n" . $ancienne : '';
        $prompt = "Tu répares une recette de collecte `recette.v2` (JSON) pour le site {$domaine}. Réponds par {\"recette\": \"<la recette réparée en JSON, sous forme de texte>\"}.\n"
            . 'Garde le même format et les mêmes champs ; corrige les sélecteurs. Les pages sont réduites : les téléphones valent [TEL] et les e-mails [EMAIL].'
            . $ancienne
            . "\n\nFiche de référence :\n" . $pages[0] . "\n\nFiche actuelle 1 :\n" . $pages[1] . "\n\nFiche actuelle 2 :\n" . $pages[2];

        $depense = CreationAssistee::depenseDuMois($espace);
        $client = CreationAssistee::client($this->rotation, $depense, CreationAssistee::cleDepense($espace));
        $r = $client->appeler(ClientClaude::POSTE_RECETTE, $prompt, self::SCHEMA);

        $definition = json_decode((string) $r['donnees']['recette'], true, 64);
        if (! is_array($definition) || array_is_list($definition)) {
            throw new ErreurClaude(ErreurClaude::SORTIE_INVALIDE, 'Claude : la recette n\'est pas un objet JSON.');
        }
        $definition['site'] = $domaine;
        $erreurs = (new ValidateurRecette)->valider($definition, $domaine, false);
        if ($erreurs !== []) {
            throw new ErreurCreation('recette_invalide', $erreurs, $r['cout_micro']);
        }

        return ['definition' => $definition, 'cout_micro' => $r['cout_micro']];
    }
}
