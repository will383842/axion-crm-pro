<?php

namespace App\Crm\Presse;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le classement en piles des chaînes `media_raw` à rattacher, et son cache PAR ESPACE (audit vitesse, C10).
 *
 * Le cache ne porte que la date du dernier calcul complet et, par empreinte de chaîne, une pile (`b` ou `c`) : ni nom, ni adresse, ni
 * numéro, ni média. La pile `a` se calcule en direct, sans recherche. Toutes les lectures de base supposent le contexte de l'espace posé.
 *
 * ── Comment les candidats sont trouvés ────────────────────────────────────
 * `media_raw` n'est pas un nom de média, c'est un blob (« TF1 - tech, sciences,
 * innovation (prix internationaux) »). Une similarité trigramme brute entre ce
 * blob et « TF1 » est proche de zéro — la comparaison est noyée par les mots
 * qui ne concernent pas le média.
 *
 * D'où deux étages :
 *   1. **Le crible**, index-able : `name_normalized % <sonde>`, où les sondes
 *      sont des fragments COURTS extraits du blob (avant le séparateur, puis
 *      les 2 et 3 premiers mots). C'est ce que l'index GIN trigramme accélère,
 *      et c'est la condition pour que l'écran s'affiche en moins d'une seconde.
 *   2. **Le score**, exact : `word_similarity(name_normalized, blob)`, qui
 *      mesure à quel point le nom du média se retrouve DANS le blob, où qu'il
 *      s'y trouve. Sans index, mais appliqué à quelques dizaines de lignes
 *      seulement, celles que le crible a laissées passer.
 *
 * Et le filtre qui fait le plus de travail : **`audiovisual_production` est
 * exclue par défaut**. Un journaliste ne travaille pas pour une société de
 * production. Sur « TF1 », ce seul filtre fait tomber 22 candidats à ~8.
 */
final class ClassementRattachement
{
    /** Au-delà, le classement n'est plus dit « à jour » : la base des médias a pu bouger. */
    public const FRAIS_MINUTES = 60;

    private const GARDE_JOURS = 7;

    /** Au-delà, un candidat unique est considéré comme une évidence (pile B). */
    private const SEUIL_EVIDENCE = 0.75;

    /** Nombre maximum de candidats montrés. Au-delà, on n'aide plus, on noie. */
    private const MAX_CANDIDATS = 5;

    /**
     * Mots qui décrivent un MÉTIER, pas un média.
     *
     * Une chaîne qui n'en contient pas d'autres ne nomme aucune rédaction : la
     * rapprocher des 55 830 médias ne rendrait que du bruit. La liste est
     * volontairement courte et sans accents (elle s'applique après
     * normalisation) — l'allonger indéfiniment ferait basculer en pile A des
     * chaînes qui nomment un vrai média, ce qui est l'erreur coûteuse : une
     * fiche rangée en « rien à rattacher » ne revient plus devant les yeux.
     *
     * @var list<string>
     */
    private const MOTS_METIER = [
        'journaliste', 'journalistes', 'redacteur', 'redactrice', 'redaction',
        'chef', 'cheffe', 'pigiste', 'reporter', 'grand', 'chroniqueur',
        'chroniqueuse', 'presentateur', 'presentatrice', 'correspondant',
        'correspondante', 'directeur', 'directrice', 'freelance', 'independant',
        'independante', 'editorialiste', 'en', 'de', 'du', 'la', 'le', 'les',
        'et', 'a', 'au', 'aux', 'des', 'un', 'une', 'pour', 'sur', 'specialise',
        'specialisee', 'senior', 'adjoint', 'adjointe',
    ];

    public static function cle(string $workspaceId): string
    {
        return "presse:rattachement:v1:{$workspaceId}";
    }

    public static function empreinte(string $raw): string
    {
        return hash('sha256', $raw);
    }

    /**
     * Un groupe = une chaîne `media_raw`.
     *
     * @return Collection<int, \stdClass>
     */
    public function groupes(string $workspaceId): Collection
    {
        return DB::table('journalists')
            ->select('media_raw', DB::raw('count(*) as nb'))
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->whereNull('media_id')
            ->whereNotNull('media_raw')
            ->groupBy('media_raw')
            ->orderByRaw('count(*) DESC, media_raw ASC')
            ->get();
    }

    /** @return array{date: ?string, piles: array<string, string>} date null : aucun calcul complet */
    public function lire(string $workspaceId): array
    {
        $garde = Cache::get(self::cle($workspaceId));

        $date = is_array($garde) && is_string($garde['date'] ?? null) ? $garde['date'] : null;
        $piles = is_array($garde) && is_array($garde['piles'] ?? null) ? array_filter($garde['piles'], is_string(...)) : [];

        return ['date' => $date, 'piles' => $piles];
    }

    /**
     * @param  array{date: ?string, piles: array<string, string>}  $garde
     * @param  array<string, ?string>  $piles  la pile connue de chaque groupe d'aujourd'hui
     */
    public function estFrais(array $garde, array $piles): bool
    {
        if (in_array(null, $piles, true)) {
            return false;
        }
        // Que des chaînes sans média : rien à calculer.
        if (array_diff($piles, ['a']) === []) {
            return true;
        }

        return $garde['date'] !== null && Carbon::parse($garde['date'])->greaterThan(now()->subMinutes(self::FRAIS_MINUTES));
    }

    /** Le calcul complet, pour la tâche de fond. */
    public function classer(string $workspaceId): void
    {
        $date = now()->utc()->toIso8601ZuluString();
        $piles = [];
        foreach ($this->groupes($workspaceId) as $groupe) {
            $raw = (string) $groupe->media_raw;
            if (! $this->sansMedia($raw)) {
                $piles[self::empreinte($raw)] = $this->pile($this->candidats($workspaceId, $raw));
            }
        }
        $this->garder($workspaceId, ['date' => $date, 'piles' => $piles]);
    }

    /**
     * Les piles revues par une recherche en direct. La date ne bouge pas : le reste du classement n'est pas plus frais.
     *
     * @param  array<string, string>  $revues  chaîne => pile
     */
    public function corriger(string $workspaceId, array $revues): void
    {
        if ($revues === []) {
            return;
        }
        $garde = $this->lire($workspaceId);
        foreach ($revues as $raw => $pile) {
            $garde['piles'][self::empreinte((string) $raw)] = $pile;
        }
        $this->garder($workspaceId, $garde);
    }

    /** @param  array<int, \stdClass>  $candidats */
    public function pile(array $candidats): string
    {
        $evidence = count($candidats) === 1
            || (count($candidats) > 1 && $candidats[0]->similarite >= self::SEUIL_EVIDENCE
                && $candidats[1]->similarite < self::SEUIL_EVIDENCE);

        return $evidence ? 'b' : 'c';
    }

    /** @param  array{date: ?string, piles: array<string, string>}  $garde */
    private function garder(string $workspaceId, array $garde): void
    {
        Cache::put(self::cle($workspaceId), $garde, now()->addDays(self::GARDE_JOURS));
    }

    /**
     * La chaîne ne nomme-t-elle QUE des métiers ?
     *
     * Heuristique assumée : on retire les mots de métier et les mots-outils ; ce
     * qui reste est-il vide ? « Journaliste tech & droit » → « tech droit »
     * subsiste, donc ce n'est PAS pile A (et c'est correct : « tech » pourrait
     * appartenir à un titre). « Rédacteur en chef » → rien, donc pile A.
     */
    public function sansMedia(string $raw): bool
    {
        $normalise = $this->normaliser($raw);
        $restants = array_filter(
            preg_split('/\s+/', $normalise) ?: [],
            fn (string $mot): bool => $mot !== ''
                && mb_strlen($mot) > 1
                && ! in_array($mot, self::MOTS_METIER, true),
        );

        return $restants === [];
    }

    /**
     * Candidats médias pour une chaîne brute — crible indexé, puis score exact.
     *
     * @return array<int, \stdClass>
     */
    public function candidats(string $workspaceId, string $raw): array
    {
        if (! Schema::hasTable('media') || ! Schema::hasColumn('media', 'name_normalized')) {
            return [];
        }

        $sondes = $this->sondes($raw);
        if ($sondes === []) {
            return [];
        }

        // Le crible : une clause `%` par sonde, toutes en OR. C'est cette forme
        // que l'index GIN trigramme sait servir — un `word_similarity(...) > x`
        // en WHERE ne serait pas indexable et balaierait les 55 830 lignes.
        $crible = implode(' OR ', array_fill(0, count($sondes), 'm.name_normalized % ?'));

        $sql = "
            SELECT m.id, m.name, m.media_type, m.media_family, m.city,
                   m.department_code, m.email, m.cppap_number, m.arcom_id,
                   round(word_similarity(m.name_normalized, normalize_name(?))::numeric, 3) AS similarite
            FROM media m
            WHERE m.workspace_id = ?
              AND m.deleted_at IS NULL
              -- Un journaliste ne travaille pas pour une société de production.
              -- `IS DISTINCT FROM` et non `<>` : une famille NULL doit RESTER
              -- candidate — l'écarter ferait disparaître les médias non encore
              -- classés, qui sont souvent les plus pertinents.
              AND m.media_family IS DISTINCT FROM 'audiovisual_production'
              AND ({$crible})
            ORDER BY similarite DESC, length(m.name) ASC
            LIMIT " . self::MAX_CANDIDATS;

        $params = array_merge([$raw, $workspaceId], $sondes);

        return DB::select($sql, $params);
    }

    /**
     * Fragments COURTS extraits du blob, servant de sondes indexées.
     *
     * Trois formes, parce qu'aucune ne suffit seule : le nom du média est tantôt
     * avant un séparateur (« Le Figaro Économie - rédactrice en chef »), tantôt
     * les premiers mots sans séparateur (« Les Échos »), tantôt absent du début
     * (« Analyste IA, Journal du Net »). Le troisième cas est justement ce que
     * le score `word_similarity` rattrape sur les lignes que ces sondes ont
     * laissées passer.
     *
     * @return list<string>
     */
    private function sondes(string $raw): array
    {
        $normalise = $this->normaliser($raw);
        $mots = array_values(array_filter(preg_split('/\s+/', $normalise) ?: []));
        if ($mots === []) {
            return [];
        }

        $sondes = [];

        // Avant le premier séparateur explicite.
        $avant = preg_split('/\s+[-–—,\/]\s+/', $normalise);
        if (is_array($avant) && $avant !== [] && trim($avant[0]) !== '' && $avant[0] !== $normalise) {
            $sondes[] = trim($avant[0]);
        }

        // Les 2 et 3 premiers mots.
        $sondes[] = implode(' ', array_slice($mots, 0, 2));
        if (count($mots) >= 3) {
            $sondes[] = implode(' ', array_slice($mots, 0, 3));
        }

        return array_values(array_unique(array_filter(
            $sondes,
            fn (string $s): bool => mb_strlen($s) >= 3,
        )));
    }

    private function normaliser(string $texte): string
    {
        $sansAccent = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texte);
        $base = is_string($sansAccent) ? $sansAccent : $texte;

        return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($base)) ?? '');
    }
}
