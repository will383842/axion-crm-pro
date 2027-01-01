<?php

namespace App\Crm\Presse;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * L'OBJET `podcast` d'une ligne de `crm:presse:importer` : validation stricte
 * (clés fermées, un motif par refus) et rangement dans `media_podcasts`.
 *
 * Un relevé (`releve_le`) plus ancien que celui en base ne change rien ; une
 * valeur absente n'efface rien. Aucune coordonnée n'est écrite ici.
 */
final class PodcastsPresse
{
    private const CLES = [
        'premier_episode', 'dernier_episode', 'nombre_episodes', 'flux_rss', 'note', 'note_detail', 'source_url', 'releve_le',
    ];

    /** Les critères de la note, liste FERMÉE (chacun de 0 à 100). */
    public const CRITERES = ['anciennete', 'regularite', 'activite', 'volume', 'contact', 'audience'];

    /** Préfixe obligatoire de `identifiant` quand la ligne porte un objet `podcast`. */
    public const PREFIXE_IDENTIFIANT = 'presse:podcast:';

    private const ADRESSE_MAX = 500;

    private const NOMBRE_MAX = 100000;

    /**
     * @return array{premier_episode: ?string, dernier_episode: ?string, nombre_episodes: ?int, flux_rss: ?string, note: ?int, note_detail: ?array<string, int|float>, source_url: ?string, releve_le: string}
     */
    public static function lire(mixed $brut, string $type, ?string $identifiant): array
    {
        if (! is_array($brut) || array_is_list($brut)) {
            throw new InvalidArgumentException('podcast_invalide');
        }
        if (array_diff(array_keys($brut), self::CLES) !== []) {
            throw new InvalidArgumentException('cle_inconnue');
        }
        if ($type !== 'podcast') {
            throw new InvalidArgumentException('podcast_hors_type');
        }
        if ($identifiant === null || ! str_starts_with($identifiant, self::PREFIXE_IDENTIFIANT)) {
            throw new InvalidArgumentException('podcast_identifiant_invalide');
        }

        $releve = self::date($brut['releve_le'] ?? null);
        if ($releve === null) {
            throw new InvalidArgumentException('podcast_releve_manquant');
        }
        if ($releve > now()->toDateString()) {
            throw new InvalidArgumentException('podcast_date_invalide');
        }
        $premier = self::date($brut['premier_episode'] ?? null);
        $dernier = self::date($brut['dernier_episode'] ?? null);
        if (($premier !== null && $dernier !== null && $premier > $dernier) || max($premier ?? '', $dernier ?? '') > $releve) {
            throw new InvalidArgumentException('podcast_dates_incoherentes');
        }

        $nombre = $brut['nombre_episodes'] ?? null;
        if ($nombre !== null && (! is_int($nombre) || $nombre < 0 || $nombre > self::NOMBRE_MAX)) {
            throw new InvalidArgumentException('podcast_nombre_invalide');
        }
        $note = $brut['note'] ?? null;
        if ($note !== null && (! is_int($note) || $note < 0 || $note > 100)) {
            throw new InvalidArgumentException('podcast_note_invalide');
        }
        $detail = $brut['note_detail'] ?? null;
        if ($detail !== null) {
            if (! is_array($detail) || ($detail !== [] && array_is_list($detail)) || array_diff(array_keys($detail), self::CRITERES) !== []) {
                throw new InvalidArgumentException('podcast_note_detail_invalide');
            }
            foreach ($detail as $valeur) {
                if ((! is_int($valeur) && ! is_float($valeur)) || $valeur < 0 || $valeur > 100) {
                    throw new InvalidArgumentException('podcast_note_detail_invalide');
                }
            }
        }

        return [
            'premier_episode' => $premier,
            'dernier_episode' => $dernier,
            'nombre_episodes' => $nombre,
            'flux_rss' => self::adresse($brut['flux_rss'] ?? null, ['https'], 'podcast_flux_invalide'),
            'note' => $note,
            'note_detail' => $detail === [] ? null : $detail,
            'source_url' => self::adresse($brut['source_url'] ?? null, ['https', 'http'], 'podcast_source_invalide'),
            'releve_le' => $releve,
        ];
    }

    /** Le média de cet espace qui porte ce flux (corbeille comprise : l'appelant refuse). */
    public static function mediaDuFlux(string $espace, string $flux): ?\stdClass
    {
        return DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')
            ->where('p.workspace_id', $espace)->where('m.workspace_id', $espace)->where('p.flux_rss', $flux)
            ->first(['m.id', 'm.company_id', 'm.deleted_at']);
    }

    /** La fiche porte-t-elle un podcast vivant dont le flux est AUTRE que celui-ci ? */
    public static function autreFlux(string $espace, int $companyId, string $flux): bool
    {
        return DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')
            ->where('p.workspace_id', $espace)->where('m.company_id', $companyId)->whereNull('m.deleted_at')
            ->whereNotNull('p.flux_rss')->where('p.flux_rss', '!=', $flux)->exists();
    }

    /** Le seul podcast vivant de la fiche (un titre renommé garde sa ligne). */
    public static function seulMediaDeLaFiche(string $espace, int $companyId): ?int
    {
        $ids = DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')
            ->where('p.workspace_id', $espace)->where('m.company_id', $companyId)->whereNull('m.deleted_at')
            ->limit(2)->pluck('m.id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /**
     * @param  array<string, mixed>  $p  valeurs rendues par `lire()`
     * @return string le compteur à incrémenter
     */
    public static function ecrire(string $espace, int $mediaId, array $p): string
    {
        $detail = $p['note_detail'];
        unset($p['note_detail']);
        $valeurs = array_filter($p, static fn ($v): bool => $v !== null);
        $ligne = DB::table('media_podcasts')->where('workspace_id', $espace)->where('media_id', $mediaId)->first();

        if ($ligne === null) {
            DB::table('media_podcasts')->insert($valeurs + [
                'workspace_id' => $espace,
                'media_id' => $mediaId,
                'note_detail' => $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return 'podcasts_ajoutes';
        }
        if ($p['releve_le'] < (string) $ligne->releve_le) {
            return 'podcasts_releves_anciens';
        }

        $maj = [];
        foreach ($valeurs as $colonne => $valeur) {
            if ((string) $ligne->{$colonne} !== (string) $valeur) {
                $maj[$colonne] = $valeur;
            }
        }
        // Le détail suit SA note : une note relevée sans détail n'en garde pas un ancien.
        if ($p['note'] !== null) {
            $actuel = $ligne->note_detail === null ? null : json_decode((string) $ligne->note_detail, true);
            if ($actuel != $detail) {
                $maj['note_detail'] = $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR);
            }
        }
        if ($maj === []) {
            return 'podcasts_inchanges';
        }
        DB::table('media_podcasts')->where('id', $ligne->id)->update($maj + ['updated_at' => now()]);

        return 'podcasts_mis_a_jour';
    }

    private static function date(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }
        if (! is_string($valeur) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valeur, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('podcast_date_invalide');
        }

        return $valeur;
    }

    /**
     * Adresse web sans identifiants ; protocole et hôte en minuscules (deux
     * écritures d'un même flux doivent se reconnaître).
     *
     * @param  list<string>  $protocoles
     */
    private static function adresse(mixed $valeur, array $protocoles, string $motif): ?string
    {
        if ($valeur === null) {
            return null;
        }
        if (! is_string($valeur) || strlen($valeur) > self::ADRESSE_MAX || preg_match('/\s/', trim($valeur)) === 1) {
            throw new InvalidArgumentException($motif);
        }
        $parties = parse_url(trim($valeur));
        $protocole = strtolower((string) ($parties['scheme'] ?? ''));
        if ($parties === false || ! in_array($protocole, $protocoles, true) || ! isset($parties['host'])
            || isset($parties['user']) || isset($parties['pass'])) {
            throw new InvalidArgumentException($motif);
        }

        return $protocole . '://' . strtolower($parties['host'])
            . (isset($parties['port']) ? ':' . $parties['port'] : '')
            . ($parties['path'] ?? '')
            . (isset($parties['query']) ? '?' . $parties['query'] : '');
    }
}
