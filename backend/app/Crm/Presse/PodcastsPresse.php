<?php

namespace App\Crm\Presse;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * L'OBJET `podcast` d'une ligne de `crm:presse:importer` : clés fermées, un
 * motif par refus, rangement dans `media_podcasts`.
 *
 * Seuls `releve_le` et l'identifiant sont obligatoires. Un TYPE mal formé
 * rejette la ligne ; une valeur hors liste d'un champ facultatif est ignorée et
 * comptée. Une valeur vide vaut absente. `adresse` et `adresse_source` sont
 * lues et jetées (ce peut être un domicile), comme le code postal : la ville
 * suffit. Un texte libre qui la cite, ou qui porte une adresse e-mail ou un
 * numéro, perd ce passage (`sansCoordonnee`).
 *
 * Un relevé (`releve_le`) plus ancien que celui en base ne change rien ; une
 * valeur absente n'efface rien. Les contacts publiés passent par
 * `ContactsPodcast`.
 */
final class PodcastsPresse
{
    /** Texte libre : nom de la clé => colonne. */
    private const TEXTES = [
        'anciennete' => 'anciennete', 'format_preuve' => 'format_preuve', 'nouveaute' => 'nouveaute', 'langue' => 'langue',
        'rubrique' => 'rubrique', 'presentation' => 'presentation', 'region' => 'region', 'pays' => 'pays', 'pays_preuve' => 'pays_preuve',
        'ville_adresse' => 'ville', 'apple' => 'apple', 'deja_connu' => 'deja_connu', 'podcasteur' => 'podcasteur',
        'societe_ou_proprietaire' => 'societe_ou_proprietaire', 'email_source' => 'email_source', 'linkedin_source' => 'linkedin_source',
        'telephone_source' => 'telephone_source',
    ];

    /** Textes où une coordonnée peut s'être glissée. */
    private const TEXTES_LIBRES = ['format_preuve', 'nouveaute', 'rubrique', 'presentation', 'pays_preuve', 'societe_ou_proprietaire'];

    /** Listes fermées : la valeur rangée est l'une de celles-ci (casse et accents ignorés à la lecture). */
    public const LISTES = [
        'genre' => ['Radio', 'Indépendant ou entreprise', 'Institution ou association', 'Média', 'Radio à vérifier'],
        'format' => ['audio', 'video', 'les_deux'],
        'video' => ['oui', 'probable', 'a_verifier', 'non_trouvee'],
        'nouveau' => ['oui', 'non', 'a_verifier'],
        'activite' => ['Intelligence artificielle', 'Dirigeants et entrepreneurs', 'Entreprises, PME et management', 'Technologie et numérique', 'Marketing, vente et finance'],
        'region_certitude' => ['probable', 'sûre', 'à vérifier', 'national'],
        'pays_certitude' => ['France probable', 'France prouvée'],
    ];

    /** Lues et jetées. */
    private const JETEES = ['adresse', 'adresse_source', 'code_postal'];

    /** Les critères de la note, liste FERMÉE (chacun de 0 à 100). */
    public const CRITERES = ['anciennete', 'regularite', 'activite', 'volume', 'contact', 'audience'];

    /** Préfixes admis de `identifiant` quand la ligne porte un objet `podcast`. */
    private const PREFIXES = ['presse:podcastindex:', 'presse:youtube:', 'presse:podcast:'];

    /** Format de la collecte : leur flux peut n'être publié qu'en `http`. */
    private const PREFIXES_COLLECTE = ['presse:podcastindex:', 'presse:youtube:'];

    private const ADRESSE_MAX = 500;

    private const TEXTE_MAX = 2000;

    private const NOMBRE_MAX = 100000;

    /**
     * @return array{colonnes: array<string, mixed>, ignorees: int, adresse_jetee: bool}
     *                                                                                   `colonnes` : les seules valeurs présentes, `releve_le` toujours
     */
    public static function lire(mixed $brut, string $type, ?string $identifiant): array
    {
        if (! is_array($brut) || array_is_list($brut)) {
            throw new InvalidArgumentException('podcast_invalide');
        }
        $connues = [
            'pi_id', 'genre', 'radio', 'premier_episode', 'dernier_episode', 'nombre_episodes', 'note', 'note_detail', 'releve_le', 'source_url',
            'flux_rss', 'format', 'video', 'chaine_youtube', 'nouveau', 'activite', 'autres_activites', 'region_certitude', 'pays_certitude',
            'email', 'autres_emails', 'linkedin', 'linkedin_a_verifier', 'autres_reseaux',
            ...array_keys(self::TEXTES), ...self::JETEES,
        ];
        if (array_diff(array_keys($brut), $connues) !== []) {
            throw new InvalidArgumentException('cle_inconnue');
        }
        if ($type !== 'podcast') {
            throw new InvalidArgumentException('podcast_hors_type');
        }
        if ($identifiant === null || ! self::prefixe($identifiant, self::PREFIXES)) {
            throw new InvalidArgumentException('podcast_identifiant_invalide');
        }
        $brut = array_filter($brut, static fn ($v): bool => $v !== null && $v !== [] && (! is_string($v) || trim($v) !== ''));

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
        $pi = $brut['pi_id'] ?? null;
        if ($pi !== null && (! is_int($pi) || $pi < 0)) {
            throw new InvalidArgumentException('podcast_type_invalide');
        }
        $detail = $brut['note_detail'] ?? null;
        if ($detail !== null) {
            if (! is_array($detail) || array_is_list($detail) || array_diff(array_keys($detail), self::CRITERES) !== []) {
                throw new InvalidArgumentException('podcast_note_detail_invalide');
            }
            foreach ($detail as $valeur) {
                if ((! is_int($valeur) && ! is_float($valeur)) || $valeur < 0 || $valeur > 100) {
                    throw new InvalidArgumentException('podcast_note_detail_invalide');
                }
            }
        }

        $ignorees = 0;
        $c = [
            'releve_le' => $releve, 'premier_episode' => $premier, 'dernier_episode' => $dernier,
            'nombre_episodes' => $nombre, 'note' => $note, 'note_detail' => $detail, 'pi_id' => $pi,
            'flux_rss' => self::adresse($brut['flux_rss'] ?? null, self::prefixe($identifiant, self::PREFIXES_COLLECTE) ? ['https', 'http'] : ['https'], 'podcast_flux_invalide'),
            'source_url' => self::adresse($brut['source_url'] ?? null, ['https', 'http'], 'podcast_source_invalide'),
        ];
        foreach (self::TEXTES as $cle => $colonne) {
            $texte = self::texte($brut[$cle] ?? null);
            $c[$colonne] = in_array($cle, self::TEXTES_LIBRES, true) ? self::sansCoordonnee($texte, $brut['adresse'] ?? null) : $texte;
        }
        foreach (self::LISTES as $cle => $admises) {
            $valeur = self::texte($brut[$cle] ?? null);
            $c[$cle] = $valeur === null ? null : self::dansLaListe($valeur, $admises);
            $ignorees += $valeur !== null && $c[$cle] === null ? 1 : 0;
        }

        // Oui / non : texte ou booléen.
        foreach (['radio' => ['oui', 'non', 'a_verifier'], 'linkedin_a_verifier' => null] as $cle => $admises) {
            $valeur = $brut[$cle] ?? null;
            $valeur = is_bool($valeur) ? ($valeur ? 'Oui' : 'Non') : self::texte($valeur);
            if ($valeur === null) {
                $c[$cle] = null;
            } elseif ($admises !== null) {
                $c[$cle] = self::dansLaListe(str_replace(' ', '_', $valeur), $admises);
                $ignorees += $c[$cle] === null ? 1 : 0;
            } else {
                // Texte libre (souvent un profil possible) ; « non » vaut absent.
                $c[$cle] = match (self::plier($valeur)) {
                    'non' => null,
                    'oui' => 'oui',
                    default => $valeur,
                };
            }
        }

        // Texte ou tableau de textes.
        foreach (['autres_activites' => ' ; ', 'autres_reseaux' => ' '] as $cle => $separateur) {
            $c[$cle] = self::liste($brut[$cle] ?? null, $separateur);
        }

        $email = self::texte($brut['email'] ?? null);
        $c['email'] = $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($email) : null;
        $ignorees += $email !== null && $c['email'] === null ? 1 : 0;
        $autres = self::liste($brut['autres_emails'] ?? null, ' ');
        preg_match_all('/[^\s,;|<>()]+@[^\s,;|<>()]+\.[^\s,;|<>().]+/u', (string) $autres, $m);
        $c['autres_emails'] = $m[0] === [] ? null : implode(' ', array_unique(array_map('mb_strtolower', $m[0])));
        $ignorees += $autres !== null && $c['autres_emails'] === null ? 1 : 0;

        foreach (['linkedin' => 'linkedin\.com', 'chaine_youtube' => '(?:youtube\.com|youtu\.be)'] as $cle => $hote) {
            $valeur = self::texte($brut[$cle] ?? null);
            $c[$cle] = null;
            if ($valeur !== null && preg_match('#^(?:https?://)?(?:[\w-]+\.)*' . $hote . '/\S+$#i', $valeur) === 1) {
                $c[$cle] = preg_match('#^https?://#i', $valeur) === 1 ? $valeur : 'https://' . $valeur;
            }
            $ignorees += $valeur !== null && $c[$cle] === null ? 1 : 0;
        }

        return [
            'colonnes' => array_filter($c, static fn ($v): bool => $v !== null),
            'ignorees' => $ignorees,
            'adresse_jetee' => isset($brut['adresse']) || isset($brut['adresse_source']),
        ];
    }

    /** Le média de cet espace qui porte ce flux (corbeille comprise : l'appelant refuse). */
    public static function mediaDuFlux(string $espace, string $flux): ?\stdClass
    {
        return DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')
            ->where('p.workspace_id', $espace)->where('m.workspace_id', $espace)->where('p.flux_rss', $flux)
            ->first(['m.id', 'm.company_id', 'm.deleted_at']);
    }

    /**
     * La fiche porte-t-elle un podcast vivant qui est AUTRE que celui-ci ? Les
     * flux tranchent ; si l'un manque, les numéros de l'annuaire (`pi_id`).
     */
    public static function autrePodcast(string $espace, int $companyId, ?string $flux, ?int $pi): bool
    {
        return DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')
            ->where('p.workspace_id', $espace)->where('m.company_id', $companyId)->whereNull('m.deleted_at')
            ->whereRaw('CASE WHEN p.flux_rss IS NOT NULL AND ?::text IS NOT NULL THEN p.flux_rss <> ?::text ELSE COALESCE(p.pi_id <> ?::bigint, false) END', [$flux, $flux, $pi])
            ->exists();
    }

    /** Un podcast de ce nom a été mis à la corbeille, et aucun n'est vivant (un autre flux connu : c'en est un autre). */
    public static function alaCorbeille(string $espace, string $nom, ?string $flux): bool
    {
        $duNom = 'normalize_name(media.name) = normalize_name(?)';

        return DB::table('media')->where('media.workspace_id', $espace)->where('media.media_type', 'podcast')->whereNotNull('media.deleted_at')
            ->whereRaw($duNom, [$nom])
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('media_podcasts as p')->whereColumn('p.media_id', 'media.id')
                ->whereRaw('p.flux_rss <> ?::text', [$flux]))
            ->exists()
            && DB::table('media')->where('media.workspace_id', $espace)->where('media.media_type', 'podcast')->whereNull('media.deleted_at')
                ->whereRaw($duNom, [$nom])->doesntExist();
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
     * Un média vivant porte-t-il déjà ce nom, ce site ou cette adresse, quel
     * que soit son type ? Sert au signalement `deja_connu` que le rapprochement
     * n'a pas su placer : c'est un doute, jamais une seconde fiche.
     */
    public static function ressembleAUnMedia(string $espace, string $nom, ?string $site, ?string $email): bool
    {
        $nu = static fn (string $adresse): string => "regexp_replace(lower({$adresse}), '^https?://(www\\.)?|/+$', '', 'g')";

        return DB::table('media')->where('workspace_id', $espace)->whereNull('deleted_at')
            ->where(static function ($q) use ($nom, $site, $email, $nu): void {
                $q->whereRaw('normalize_name(name) = normalize_name(?)', [$nom]);
                if ($site !== null) {
                    $q->orWhereRaw($nu('website') . ' = ' . $nu('?::text'), [$site]);
                }
                if ($email !== null) {
                    $q->orWhere('email', $email);
                }
            })->exists();
    }

    /**
     * @param  array<string, mixed>  $p  `colonnes` rendues par `lire()`
     * @param  bool  $refus  la personne est opposée ou retirée : ses contacts sont vidés, même sur un relevé ancien
     * @return string le compteur à incrémenter
     */
    public static function ecrire(string $espace, int $mediaId, array $p, bool $refus): string
    {
        $ligne = DB::table('media_podcasts')->where('workspace_id', $espace)->where('media_id', $mediaId)->first();
        $vides = array_fill_keys([...ContactsPodcast::COLONNES, ...ContactsPodcast::TEXTES_VIDES], null);
        if ($refus || ($ligne !== null && $ligne->contacts_effaces_le !== null)) {
            $p = array_diff_key($p, $vides);
        }
        $avecDetail = array_key_exists('note', $p);
        $detail = $p['note_detail'] ?? null;
        unset($p['note_detail']);

        if ($ligne === null) {
            DB::table('media_podcasts')->insert($p + [
                'workspace_id' => $espace,
                'media_id' => $mediaId,
                'note_detail' => $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return 'podcasts_ajoutes';
        }

        $ancien = $p['releve_le'] < (string) $ligne->releve_le;
        $maj = [];
        foreach ($ancien ? [] : $p as $colonne => $valeur) {
            if ((string) $ligne->{$colonne} !== (string) $valeur) {
                $maj[$colonne] = $valeur;
            }
        }
        // Le détail suit SA note : une note relevée sans détail n'en garde pas un ancien.
        if (! $ancien && $avecDetail) {
            $actuel = $ligne->note_detail === null ? null : json_decode((string) $ligne->note_detail, true);
            if ($actuel != $detail) {
                $maj['note_detail'] = $detail === null ? null : json_encode($detail, JSON_THROW_ON_ERROR);
            }
        }
        if ($refus) {
            foreach (array_keys($vides) as $colonne) {
                if ($ligne->{$colonne} !== null) {
                    $maj[$colonne] = null;
                }
            }
        }
        if ($maj === []) {
            return $ancien ? 'podcasts_releves_anciens' : 'podcasts_inchanges';
        }
        DB::table('media_podcasts')->where('id', $ligne->id)->update($maj + ['updated_at' => now()]);

        return $ancien ? 'podcasts_releves_anciens' : 'podcasts_mis_a_jour';
    }

    /** @param  list<string>  $prefixes */
    private static function prefixe(string $identifiant, array $prefixes): bool
    {
        foreach ($prefixes as $prefixe) {
            if (str_starts_with($identifiant, $prefixe)) {
                return true;
            }
        }

        return false;
    }

    private static function texte(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }
        if (! is_string($valeur)) {
            throw new InvalidArgumentException('podcast_type_invalide');
        }
        $valeur = trim($valeur);

        return $valeur === '' ? null : mb_substr($valeur, 0, self::TEXTE_MAX);
    }

    /** Le texte sans adresse postale, adresse e-mail ni numéro de téléphone. */
    private static function sansCoordonnee(?string $texte, mixed $adresse): ?string
    {
        if ($texte === null) {
            return null;
        }
        $motifs = [
            // « 12 bis rue X, 69001 VILLE » : jusqu'à la fin de la phrase.
            '/\b\d{1,4}\s*(?:bis|ter|quater)?\s*,?\s+(?:rue|avenue|av\.|boulevard|bd|blvd|impasse|all[ée]e|chemin|quai|square|faubourg|lotissement|r[ée]sidence)\s[^.;\n]*/iu',
            // Voies au nom ambigu (« 3 cours ») : seulement suivies d'un code postal.
            '/\b\d{1,4}\s*(?:bis|ter|quater)?\s*,?\s+(?:place|route|cours|passage|voie|hameau)\s[^.;\n]{0,80}?\b\d{5}\b[^.;\n]*/iu',
            '/[^\s,;|<>()]+@[^\s,;|<>()]+\.[^\s,;|<>().]+/u',
            '/(?<![\d\/])(?:(?:\+|00)33[\s.-]?(?:\(0\)\s?)?|0)[1-9](?:[\s.-]?\d{2}){4}(?!\d)/u',
        ];
        if (is_string($adresse) && mb_strlen(trim($adresse)) >= 5) {
            // L'adresse jetée de la même ligne, aux espaces et à la casse près.
            array_unshift($motifs, '/' . implode('\s+', array_map(static fn (string $m): string => preg_quote($m, '/'), preg_split('/\s+/u', trim($adresse)) ?: [])) . '/iu');
        }
        // Une lecture qui échoue ne laisse rien passer.
        $net = trim((string) preg_replace($motifs, '', $texte));

        return $net === '' ? null : $net;
    }

    private static function liste(mixed $valeur, string $separateur): ?string
    {
        if (is_array($valeur)) {
            if (! array_is_list($valeur)) {
                throw new InvalidArgumentException('podcast_type_invalide');
            }
            $valeur = implode($separateur, array_filter(array_map(self::texte(...), $valeur)));
        }

        return self::texte($valeur);
    }

    private static function plier(string $valeur): string
    {
        return mb_strtolower(strtr($valeur, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'É' => 'e', 'À' => 'a', 'à' => 'a', 'û' => 'u']));
    }

    /** @param  list<string>  $admises */
    private static function dansLaListe(string $valeur, array $admises): ?string
    {
        foreach ($admises as $admise) {
            if (self::plier($admise) === self::plier($valeur)) {
                return $admise;
            }
        }

        return null;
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
