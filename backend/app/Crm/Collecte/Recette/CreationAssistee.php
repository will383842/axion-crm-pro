<?php

namespace App\Crm\Collecte\Recette;

use App\Crm\Claude\ClientClaude;
use App\Crm\Claude\ErreurClaude;
use App\Crm\Claude\PrixClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use App\Jobs\EssaiRecetteJob;
use App\Jobs\PassageRecetteJob;
use App\Services\Audit\AuditHashChain;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * V1-43c — CRÉATION ASSISTÉE d'une recette par Claude.
 *
 *   1. La page d'exemple est lue par le moteur (anti-SSRF, robots, rythme), réduite et MASQUÉE (`MasquePage`) :
 *      aucun téléphone ni e-mail ne part chez Claude ; le texte envoyé est revérifié (`MasquePage::propre`).
 *   2. Le client Claude du dépôt est appelé (poste `recette`) sous le plafond mensuel « recettes » : plafond atteint
 *      = `ErreurClaude::BUDGET`, aucun appel. Le coût réel est compté même si la recette est refusée.
 *   3. La réponse est du JSON ; `ValidateurRecette` la juge (le site est imposé : celui de la ligne, jamais celui
 *      que Claude écrit). Invalide : rien n'est enregistré.
 *   4. `creer()` ajoute la version (origine `claude`, coût, ajout seul) et demande l'essai automatique.
 */
final class CreationAssistee
{
    /** Verrou de création : au moins 180 s (lecture de la page 60 s, appel Claude 30 s par clé, essai demandé ensuite). */
    public const VERROU_SECONDES = 240;

    /** Le format `recette.v2` décrit à Claude (création ET réparation). */
    public const FORMAT = 'Clés : format (« recette.v2 »), site, moteur (« http »), decouverte {mode: sitemap|pagination|listes|api_json, depart, filtre_url}, '
        . "fiche {champs: {nom, telephone, email, ville, code_postal…: liste d'extracteurs css|attr|regex|jsonld|microdata}}, controle {champs_attendus, seuil_casse_pct}.";

    private const SCHEMA = [
        'type' => 'object', 'required' => ['recette'], 'additionalProperties' => false,
        'properties' => ['recette' => ['type' => 'string']],
    ];

    public function __construct(private readonly ?RotationCles $rotation = null) {}

    /** Pourquoi « Créer avec Claude » est fermé maintenant, en clair, ou null. Aucun appel. Les droits et le verrou se jugent à l'appel. */
    public static function refus(string $espace, \stdClass $site): ?string
    {
        return match (true) {
            $site->statut === 'archive' => 'site archivé',
            ! (bool) config('crm.enrichissement.payant_actif', false) => 'enrichissement payant désactivé',
            ! (bool) config('collecte.recettes_claude_enabled', false) => 'la création avec Claude est éteinte (COLLECTE_RECETTES_CLAUDE_ENABLED)',
            self::depenseDuMois($espace) >= self::plafondMicro() => 'plafond de dépense Claude atteint',
            default => PassageRecetteJob::refusHoraire($site),
        };
    }

    /**
     * Sans base de données : lit, masque, interroge Claude, valide.
     *
     * @param  array<string, mixed>  $reglages  réglages du rythme du site
     * @param  int  $depenseMoisMicro  déjà dépensé ce mois-ci par le poste recettes
     * @param  (Closure(int): void)|null  $dormir
     * @param  (Closure(string, list<int>): array{ok: bool, reason: ?string, ip: ?string})|null  $garde
     * @param  int|null  $coutEngage  rempli à la sortie, QUELLE QUE SOIT l'exception : dépense réelle chez Claude, ou
     *                                réservation gardée après une coupure réseau (à compter par l'appelant)
     * @param  int  $faitsAujourdhui  requêtes déjà faites aujourd'hui sur ce site (plafond_jour)
     * @param  int|null  $requetes  rempli à la sortie : requêtes faites vers le site
     *
     * @param-out int $coutEngage
     * @param-out int $requetes
     *
     * @return array{definition: array<string, mixed>, cout_micro: int}
     */
    public function proposer(string $domaine, array $reglages, string $url, int $depenseMoisMicro, ?Closure $dormir = null, ?Closure $garde = null, ?int &$coutEngage = null, int $faitsAujourdhui = 0, ?int &$requetes = null, ?string $cleDepense = null): array
    {
        $coutEngage = 0;
        $requetes = 0;
        // Interrupteur payant éteint : la page n'est même pas lue.
        if (! (bool) config('crm.enrichissement.payant_actif', false)) {
            throw new ErreurClaude(ErreurClaude::PAYANT_INACTIF, 'Enrichissement payant désactivé : aucune lecture, aucun appel.');
        }
        $depense = $depenseMoisMicro;
        try {
            return $this->proposerSuivi($domaine, $reglages, $url, $depense, $dormir, $garde, $faitsAujourdhui, $requetes, $cleDepense);
        } finally {
            $coutEngage = max(0, $depense - $depenseMoisMicro);
        }
    }

    /**
     * @param  array<string, mixed>  $reglages
     * @return array{definition: array<string, mixed>, cout_micro: int}
     */
    private function proposerSuivi(string $domaine, array $reglages, string $url, int &$depense, ?Closure $dormir, ?Closure $garde, int $faitsAujourdhui, int &$requetes, ?string $cleDepense = null): array
    {
        if (! Transport::dansLeSite($url, $domaine)) {
            throw new ErreurCreation('url_hors_site');
        }
        $transport = new Transport($domaine, 60, 10, null, $garde);
        $rythme = new Rythme(['plafond_passage' => 3] + $reglages, $faitsAujourdhui, $dormir);
        try {
            $lu = $rythme->lire($transport, $url, 'html');
        } finally {
            $requetes = $rythme->etat()['passage'];
        }
        if ($lu['refus'] !== null || $lu['code'] < 200 || $lu['code'] >= 300) {
            throw new ErreurCreation('page_illisible');
        }
        $analyse = MasquePage::analyser($lu['corps']);
        $page = $analyse['page'];
        if ($analyse['incomplet']) {
            throw new ErreurCreation('masque_incomplet');
        }
        $prompt = "Tu écris une recette de collecte `recette.v2` (JSON) pour le site {$domaine}. Réponds par {\"recette\": \"<la recette en JSON, sous forme de texte>\"}.\n"
            . self::FORMAT . "\n"
            . "La page ci-dessous est réduite : les téléphones valent [TEL] et les e-mails [EMAIL]. Déduis les sélecteurs de la structure.\n\n" . $page;
        if ($page === '' || ! MasquePage::propre($prompt)) {
            throw new ErreurCreation($page === '' ? 'page_vide' : 'masque_incomplet');
        }

        $client = self::client($this->rotation, $depense, $cleDepense);
        $r = $client->appeler(ClientClaude::POSTE_RECETTE, $prompt, self::SCHEMA);

        return ['definition' => self::definitionValide((string) $r['donnees']['recette'], $domaine, $r['cout_micro']), 'cout_micro' => $r['cout_micro']];
    }

    /**
     * La recette écrite par Claude (création ET réparation), jugée avant tout enregistrement. Le moteur « navigateur »
     * est refusé : ces versions sont essayées et rangées sous le moteur « http ».
     *
     * @return array<string, mixed>
     */
    public static function definitionValide(string $reponse, string $domaine, int $coutMicro): array
    {
        $definition = json_decode($reponse, true, 64);
        if (! is_array($definition) || array_is_list($definition)) {
            throw new ErreurClaude(ErreurClaude::SORTIE_INVALIDE, 'Claude : la recette n\'est pas un objet JSON.');
        }
        $definition['site'] = $domaine;
        $erreurs = (new ValidateurRecette)->valider($definition, $domaine, false);
        if (($definition['moteur'] ?? null) === 'navigateur') {
            array_unshift($erreurs, ['chemin' => 'moteur', 'code' => 'moteur_navigateur', 'message' => 'Claude ne peut proposer qu’une recette au moteur « http ».']);
        }
        if ($erreurs !== []) {
            throw new ErreurCreation('recette_invalide', $erreurs, $coutMicro);
        }

        return $definition;
    }

    /** Le plafond mensuel « recettes » (création ET réparation), en micro-dollars. */
    public static function plafondMicro(): int
    {
        return PrixClaude::plafondRecettesMicro(is_numeric(config('services.anthropic.plafond_recettes_mois_usd')) ? (float) config('services.anthropic.plafond_recettes_mois_usd') : null);
    }

    /** La clé de cache du compteur du mois civil (UTC) de l'espace. */
    public static function cleDepense(string $espace): string
    {
        return "collecte:recettes-claude:{$espace}:" . Carbon::now('UTC')->format('Y-m');
    }

    /** Dépensé ce mois-ci par le poste recettes : le plus haut de la base et du cache. */
    public static function depenseDuMois(string $espace): int
    {
        $debut = Carbon::now('UTC')->startOfMonth();
        $enBase = (int) DB::table('collecte_recettes')->where('workspace_id', $espace)
            ->where('cree_le', '>=', $debut)->where('cree_le', '<', $debut->copy()->addMonth())->sum('cout_claude_micro');

        return max($enBase, (int) Cache::get(self::cleDepense($espace), 0));
    }

    /**
     * Le client Claude borné par le plafond « recettes » ; `$depense` suit la dépense au fil de l'appel.
     */
    public static function client(?RotationCles $rotation, int &$depense, ?string $cleDepense): ClientClaude
    {
        $plafond = self::plafondMicro();

        return new ClientClaude(
            $rotation ?? RotationCles::depuisConfig(),
            static function (string $poste, int $micro) use (&$depense, $plafond, $cleDepense): bool {
                if ($depense + $micro > $plafond) {
                    return false;
                }
                $depense += $micro;
                // Réservation écrite AVANT l'appel : un processus tué pendant l'appel ne perd pas la dépense.
                self::ecrireDepense($cleDepense, $micro);

                return true;
            },
            static function (string $poste, int $reserve, int $reel) use (&$depense, $cleDepense): void {
                $depense += $reel - $reserve;
                self::ecrireDepense($cleDepense, $reel - $reserve); // l'écart seul : jamais de double compte
            },
        );
    }

    /** Applique `$micro` (positif ou négatif) au compteur du mois ; sans clé (usage hors base), rien. */
    private static function ecrireDepense(?string $cle, int $micro): void
    {
        if ($cle === null || $micro === 0) {
            return;
        }
        Cache::add($cle, 0, 35 * 86400);
        $micro > 0 ? Cache::increment($cle, $micro) : Cache::decrement($cle, -$micro);
    }

    /**
     * Crée la version, compte la dépense et demande l'essai automatique. À appeler dans le contexte de l'espace.
     *
     * @return array{version: int, cout_micro: int, essai: string}
     */
    public function creer(string $espace, \stdClass $site, string $url, string $auteur): array
    {
        $cle = self::cleDepense($espace);

        // Un seul appel payant à la fois par espace : le plafond ne se partage pas entre deux requêtes parallèles.
        return Cache::lock("collecte:creation-assistee:{$espace}", self::VERROU_SECONDES)->block(5, function () use ($espace, $site, $url, $auteur, $cle): array {
            $depense = self::depenseDuMois($espace);
            $engage = 0;
            $lectures = 0;
            // Une seule lecture à la fois par site, au compte du jour du site (plafond_jour).
            // La dépense Claude est écrite dans le cache à la réservation puis réglée à l'écart : plus de compte final.
            $r = LecturesDuJour::sous((string) $site->id, function () use ($espace, $site, $url, $depense, $cle, &$engage, &$lectures): array {
                try {
                    return $this->proposer(
                        (string) $site->domaine,
                        EssaiRecetteJob::reglagesDuRythme($site),
                        $url,
                        $depense,
                        null,
                        null,
                        $engage,
                        LecturesDuJour::faits($espace, (string) $site->id),
                        $lectures,
                        $cle,
                    );
                } finally {
                    LecturesDuJour::compter((string) $site->id, $lectures);
                }
            });

            $version = DB::transaction(function () use ($espace, $site, $r, $auteur): int {
                $version = (int) DB::table('collecte_recettes')->where('site_id', $site->id)->max('version') + 1;
                $json = (string) json_encode($r['definition'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                DB::table('collecte_recettes')->insert([
                    'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site->id, 'version' => $version,
                    'format' => 'recette.v2', 'definition' => $json, 'empreinte' => hash('sha256', $json), 'moteur' => 'http',
                    'etat' => 'brouillon', 'origine' => 'claude', 'version_parente' => $version > 1 ? $version - 1 : null,
                    'cout_claude_micro' => $r['cout_micro'], 'auteur' => 'claude:' . $auteur,
                ]);
                (new AuditHashChain)->record([
                    'workspace_id' => $espace, 'user_id' => $auteur, 'method' => 'COLLECTE_RECETTE_CLAUDE',
                    'path' => 'collecte/sites/' . $site->id . ' | recette v' . $version . ' (claude)', 'status' => 201,
                    'payload_hash' => hash('sha256', $json),
                ]);

                return $version;
            });
            dispatch((new EssaiRecetteJob((string) $site->id, $version))->pourEspace($espace));

            return ['version' => $version, 'cout_micro' => $r['cout_micro'], 'essai' => 'demande'];
        });
    }
}
