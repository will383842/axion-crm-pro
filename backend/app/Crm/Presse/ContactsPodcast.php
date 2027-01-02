<?php

namespace App\Crm\Presse;

use App\Crm\Doublons\FusionFiches;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Rgpd\MiseAEcart;
use App\Support\MasquageCoordonnees;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Les CONTACTS PUBLIÉS d'un podcast (`media_podcasts`) : gardés pour un contact
 * à la main, jamais recopiés dans `media`, une fiche ou un contact.
 *
 * Une adresse, un profil ou une personne opposée ferme TOUS les contacts publiés
 * du podcast : ils ne sont ni rangés, ni affichés. L'effacement d'une personne
 * les vide et le marque (`contacts_effaces_le`) : aucun rejeu ne les remet.
 */
final class ContactsPodcast
{
    public const COLONNES = [
        'podcasteur', 'societe_ou_proprietaire', 'email', 'email_source', 'autres_emails', 'linkedin', 'linkedin_source',
        'linkedin_a_verifier', 'autres_reseaux', 'telephone_source', 'chaine_youtube',
    ];

    public const HOTE_YOUTUBE = '(youtube\.com|youtu\.be)';

    public const HOTE_LINKEDIN = 'linkedin\.com';

    /** Textes libres qui peuvent nommer la personne : vidés avec ses contacts. */
    public const TEXTES_VIDES = ['presentation', 'format_preuve', 'pays_preuve'];

    /**
     * @param  array<string, mixed>  $c  colonnes du podcast
     * @param  list<?string>  $autresAdresses  adresses de la même ligne (animateur)
     * @param  list<?string>  $autresProfils
     */
    public static function refuses(string $espace, array $c, array $autresAdresses = [], array $autresProfils = []): bool
    {
        return self::refusees($espace, [['c' => $c, 'adresses' => $autresAdresses, 'profils' => $autresProfils]]) !== [];
    }

    /**
     * `refuses` pour plusieurs podcasts, en un nombre de requêtes qui ne dépend pas de leur nombre.
     *
     * @param  array<int, array{c: array<string, mixed>, adresses?: list<?string>, profils?: list<?string>}>  $demandes
     * @return array<int, true> les clés refusées
     */
    private static function refusees(string $espace, array $demandes): array
    {
        $adresses = $liens = $noms = [];
        foreach ($demandes as $cle => $d) {
            $c = $d['c'];
            foreach (array_unique(array_filter([...($d['adresses'] ?? []), $c['email'] ?? null, ...explode(' ', (string) ($c['autres_emails'] ?? ''))])) as $i => $a) {
                $adresses["{$cle}|{$i}"] = ['email' => $a, 'siren' => null];
            }
            preg_match_all('#https?://[^\s,;|]*linkedin\.com/[^\s,;|]+#i', implode(' ', [
                (string) ($c['linkedin'] ?? ''), (string) ($c['linkedin_a_verifier'] ?? ''), (string) ($c['autres_reseaux'] ?? ''), ...array_filter($d['profils'] ?? []),
            ]), $m);
            foreach ($m[0] as $i => $lien) {
                $liens["{$cle}|{$i}"] = $lien;
            }
            $noms[$cle] = self::noms((string) ($c['podcasteur'] ?? ''));
        }
        $statut = new StatutOpposition;
        $refus = [];
        foreach ($adresses === [] ? [] : $statut->pourLignes($espace, $adresses, sansRebondsDurs: true) as $cle => $verdict) {
            if ($verdict['opposee']) {
                $refus[(int) $cle] = true;
            }
        }
        foreach ($liens === [] ? [] : array_keys($statut->liensRefuses($espace, $liens)) as $cle) {
            $refus[(int) $cle] = true;
        }
        $opposes = self::personnesOpposees($espace, array_values(array_unique(array_merge([], ...array_values($noms)))));
        foreach ($noms as $cle => $siens) {
            if (array_intersect($siens, $opposes) !== []) {
                $refus[$cle] = true;
            }
        }

        return $refus;
    }

    /**
     * Ceux de ces noms qui sont celui d'un journaliste opposé ou effacé de l'espace.
     *
     * @param  list<string>  $noms
     * @return list<string>
     */
    private static function personnesOpposees(string $espace, array $noms): array
    {
        if ($noms === []) {
            return [];
        }

        return array_values(array_map(static fn (stdClass $l): string => (string) $l->nom, DB::select(
            "SELECT n.nom FROM jsonb_array_elements_text(?::jsonb) AS n(nom) WHERE EXISTS (
                SELECT 1 FROM journalists j WHERE j.workspace_id = ? AND (j.opt_out = true OR j.deleted_at IS NOT NULL)
                    AND j.first_name IS NOT NULL AND j.last_name IS NOT NULL
                    AND normalize_name(j.first_name || '_' || j.last_name) = normalize_name(replace(n.nom, ' ', '_')))",
            [json_encode($noms, JSON_THROW_ON_ERROR), $espace],
        )));
    }

    /**
     * Effacement d'une personne : vide les contacts des podcasts qui la
     * concernent (`lignesDe`) et masque, sur leur fiche, la personne que le
     * relevé nommait : elle y est entrée SANS adresse, rien d'autre ne l'atteint.
     *
     * @param  list<string>  $adresses
     * @param  list<int>  $mediaIds
     * @param  list<int>  $contactIds
     * @return int personnes masquées ici
     */
    public static function effacer(string $espace, array $adresses, array $mediaIds = [], array $contactIds = []): int
    {
        $lignes = self::lignesDe($espace, $adresses, $mediaIds, $contactIds);
        if ($lignes === []) {
            return 0;
        }
        $personnes = self::personnesDesFiches($espace, $lignes, self::adresses($adresses));
        DB::table('media_podcasts')->where('workspace_id', $espace)->whereIn('id', array_map(static fn (stdClass $l): int => (int) $l->id, $lignes))
            ->update(array_fill_keys([...self::COLONNES, ...self::TEXTES_VIDES], null) + ['contacts_effaces_le' => now(), 'updated_at' => now()]);

        return MiseAEcart::contacts($personnes, MiseAEcart::MOTIF_EFFACEMENT);
    }

    /**
     * Les relevés qui concernent une personne : ils portent l'une de ses
     * adresses, un média est le sien, ou l'une de ses fiches contact est
     * l'animateur du podcast (même profil, ou nom écrit).
     *
     * @param  list<string>  $adresses
     * @param  list<int>  $mediaIds
     * @param  list<int>  $contactIds
     * @return list<stdClass>
     */
    public static function lignesDe(string $espace, array $adresses, array $mediaIds = [], array $contactIds = []): array
    {
        $adresses = self::adresses($adresses);
        $lignes = $adresses === [] && $mediaIds === [] ? [] : DB::table('media_podcasts')->where('workspace_id', $espace)
            ->where(static fn (Builder $q) => self::deCesAdressesOuMedias($q, $adresses, $mediaIds))->get()->all();
        foreach ($contactIds === [] ? [] : DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $contactIds)->whereNotNull('company_id')
            ->get(['company_id', 'first_name', 'last_name', 'linkedin_url']) as $contact) {
            foreach (DB::table('media_podcasts as p')->join('media as m', 'm.id', '=', 'p.media_id')
                ->where('p.workspace_id', $espace)->where('m.company_id', $contact->company_id)->get(['p.*']) as $ligne) {
                if (self::estLAnimateur($contact, $ligne->podcasteur, $ligne->linkedin)) {
                    $lignes[] = $ligne;
                }
            }
        }

        return array_values(array_column($lignes, null, 'id'));
    }

    /**
     * Les relevés que `lignesDe` POURRAIT rendre : les siens, plus ceux des
     * podcasts de la fiche entreprise d'un contact, animateur ou non. Une seule
     * requête, à joindre à une lecture de l'espace : vide, rien n'est à effacer.
     *
     * @param  list<string>  $adresses
     * @param  list<int>  $mediaIds
     * @param  list<int>  $contactIds
     */
    public static function possibles(string $espace, array $adresses, array $mediaIds, array $contactIds): Builder
    {
        return DB::table('media_podcasts')->where('workspace_id', $espace)->where(static function (Builder $q) use ($espace, $adresses, $mediaIds, $contactIds): void {
            self::deCesAdressesOuMedias($q, self::adresses($adresses), $mediaIds);
            $contactIds === [] || $q->orWhereExists(static fn (Builder $e): Builder => $e->selectRaw('1')->from('media as m')->join('contacts as c', 'c.company_id', '=', 'm.company_id')
                ->whereColumn('m.id', 'media_podcasts.media_id')->where('c.workspace_id', $espace)->whereIn('c.id', $contactIds));
        });
    }

    /**
     * @param  list<string>  $adresses  déjà normalisées
     * @param  list<int>  $mediaIds
     */
    private static function deCesAdressesOuMedias(Builder $q, array $adresses, array $mediaIds): void
    {
        $q->whereIn('media_id', $mediaIds);
        foreach ($adresses as $adresse) {
            $q->orWhereRaw("lower(email) = ? OR ? = ANY(string_to_array(lower(coalesce(autres_emails, '')), ' '))", [$adresse, $adresse]);
        }
    }

    /**
     * Les personnes vivantes des fiches que ces relevés désignent. Un relevé à
     * plusieurs noms ne désigne que celle dont l'adresse porte le nom.
     *
     * @param  list<stdClass>  $lignes
     * @param  list<string>  $adresses
     * @return list<int>
     */
    private static function personnesDesFiches(string $espace, array $lignes, array $adresses): array
    {
        $ids = [];
        foreach ($lignes as $l) {
            $seule = count(self::noms((string) $l->podcasteur)) <= 1;
            foreach (DB::table('contacts as c')->join('media as m', 'm.company_id', '=', 'c.company_id')
                ->where('c.workspace_id', $espace)->where('m.workspace_id', $espace)->where('m.id', $l->media_id)->whereNull('c.deleted_at')
                ->get(['c.id', 'c.first_name', 'c.last_name', 'c.linkedin_url']) as $c) {
                $nom = str_replace(' ', '', self::plier((string) $c->last_name));
                $dansLAdresse = $nom !== '' && array_filter($adresses, static fn (string $a): bool => str_contains(self::plier(explode('@', $a)[0]), $nom)) !== [];
                if (self::estLAnimateur($c, $l->podcasteur, $l->linkedin) && ($seule || $dansLAdresse)) {
                    $ids[] = (int) $c->id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private static function estLAnimateur(stdClass $contact, ?string $podcasteur, ?string $linkedin): bool
    {
        $profil = static fn (?string $v): string => (string) preg_replace('#^https?://([\w-]+\.)*linkedin\.com/|[/?\#]+$#i', '', mb_strtolower(trim((string) $v)));
        if ($profil($linkedin) !== '' && $profil($linkedin) === $profil($contact->linkedin_url)) {
            return true;
        }
        $noms = array_map(self::plier(...), self::noms((string) $podcasteur));
        $complet = array_filter([self::plier(trim($contact->first_name . ' ' . $contact->last_name)), self::plier(trim($contact->last_name . ' ' . $contact->first_name))]);

        return array_intersect($noms, $complet) !== [];
    }

    /**
     * Les podcasts dont l'animateur a été mis à l'écart ou retiré de leur fiche, et n'y est plus.
     *
     * @param  array<int, array<string, mixed>>  $releves  `media_id`, `podcasteur`, `linkedin`
     * @return array<int, true> les clés concernées
     */
    private static function animateursRetires(string $espace, array $releves): array
    {
        $ids = array_values(array_filter(array_column($releves, 'media_id')));
        if ($ids === []) {
            return [];
        }
        $fiches = DB::table('media')->where('workspace_id', $espace)->whereIn('id', $ids)->whereNull('deleted_at')->whereNotNull('company_id')->pluck('company_id', 'id')->all();
        if ($fiches === []) {
            return [];
        }
        $personnes = DB::table('contacts')->where('workspace_id', $espace)->whereIn('company_id', array_values($fiches))
            ->get(['company_id', 'first_name', 'last_name', 'linkedin_url', 'deleted_at'])->groupBy('company_id');

        $retires = [];
        $aChercher = []; // sans fiche contact : le registre des retraits tranche
        foreach ($releves as $cle => $r) {
            $fiche = $fiches[$r['media_id'] ?? 0] ?? null;
            if ($fiche === null) {
                continue;
            }
            $siens = collect($personnes->get($fiche))->filter(static fn (stdClass $c): bool => self::estLAnimateur($c, $r['podcasteur'] ?? null, $r['linkedin'] ?? null));
            if ($siens->isNotEmpty()) {
                if ($siens->every(static fn (stdClass $c): bool => $c->deleted_at !== null)) {
                    $retires[$cle] = true;
                }

                continue;
            }
            foreach (self::noms((string) ($r['podcasteur'] ?? '')) as $nom) {
                $parties = explode(' ', $nom, 2);
                if (count($parties) === 2) {
                    $aChercher[] = ['cle' => $cle, 'fiche' => (int) $fiche, 'prenom' => $parties[0], 'nom' => $parties[1]];
                }
            }
        }

        return $retires + self::inscritsAuRegistre($espace, $aChercher);
    }

    /**
     * `FusionFiches::personneRetiree` pour plusieurs personnes à la fois : l'ancre
     * de la fiche et celles des fiches absorbées (16 niveaux), en une requête.
     *
     * @param  list<array{cle: int, fiche: int, prenom: string, nom: string}>  $demandes
     * @return array<int, true>
     */
    private static function inscritsAuRegistre(string $espace, array $demandes): array
    {
        if ($demandes === []) {
            return [];
        }
        $lignes = DB::select(
            "WITH RECURSIVE d AS (
                SELECT * FROM jsonb_to_recordset(?::jsonb) AS x(cle bigint, fiche bigint, prenom text, nom text)
            ), f(fiche, id, niveau) AS (
                SELECT fiche, fiche, 0 FROM d
                UNION SELECT f.fiche, u.absorbee_id, f.niveau + 1 FROM f
                    JOIN fusions_fiches u ON u.garde_id = f.id AND u.annulee_at IS NULL AND u.workspace_id = ?
                    WHERE f.niveau < 16
            ), a AS (
                SELECT f.fiche, NULLIF(btrim(c.siren::text), '') AS siren, NULLIF(btrim(c.country_code::text), '') AS pays,
                       NULLIF(btrim(c.foreign_id::text), '') AS ancre
                FROM f JOIN companies c ON c.id = f.id AND c.workspace_id = ?
            )
            SELECT DISTINCT d.cle FROM d JOIN a ON a.fiche = d.fiche WHERE CASE
                WHEN a.siren IS NOT NULL THEN contacts_retires_contient(?::uuid, a.siren, d.prenom, d.nom)
                WHEN a.ancre IS NOT NULL AND a.pays IS NOT NULL THEN contacts_retires_contient_ancre(?::uuid, a.pays, a.ancre, d.prenom, d.nom)
                ELSE false END",
            [json_encode($demandes, JSON_THROW_ON_ERROR), $espace, $espace, $espace, $espace],
        );

        return array_fill_keys(array_map(static fn (stdClass $l): int => (int) $l->cle, $lignes), true);
    }

    /** @return list<string> les noms écrits dans « podcasteur » */
    private static function noms(string $noms): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\s*(?:[,;\/&|]|\bet\b)\s*/u', $noms) ?: []), static fn (string $n): bool => $n !== ''));
    }

    private static function plier(string $valeur): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($valeur))));
    }

    /**
     * @param  list<string>  $adresses
     * @return list<string>
     */
    private static function adresses(array $adresses): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (string $a): string => mb_strtolower(trim($a)), $adresses), static fn (string $a): bool => $a !== '')));
    }

    /**
     * « Contact publié du podcast », tel que la fiche l'affiche : relu contre les
     * oppositions, masqué pour un compte sans droit sur les coordonnées.
     *
     * @param  array<string, mixed>  $c  colonnes du podcast
     * @return array<string, mixed>|null
     */
    public static function pourLaFiche(string $espace, array $c): ?array
    {
        return self::publies($espace, [$c])[0] ?? null;
    }

    /**
     * La même règle pour plusieurs podcasts (la liste), contrôlés ensemble : un relevé qui a des contacts et manque ici est fermé.
     *
     * @param  array<int, array<string, mixed>>  $releves  colonnes des podcasts
     * @return array<int, array<string, mixed>> les seules clés qui ont quelque chose à montrer
     */
    public static function publies(string $espace, array $releves): array
    {
        $publies = [];
        foreach ($releves as $cle => $c) {
            $contacts = array_filter(array_intersect_key($c, array_flip(self::COLONNES)), static fn ($v): bool => $v !== null);
            if ($contacts !== []) {
                $publies[$cle] = $contacts;
            }
        }
        $publies = array_diff_key($publies, self::refusees($espace, array_map(static fn (array $c): array => ['c' => $c], $publies)));
        $publies = array_diff_key($publies, self::animateursRetires($espace, array_map(
            static fn (int $cle): array => $publies[$cle] + ['media_id' => $releves[$cle]['media_id'] ?? null],
            array_combine(array_keys($publies), array_keys($publies)),
        )));
        if (! MasquageCoordonnees::requis()) {
            return $publies;
        }

        return array_map(static fn (array $contacts): array => array_filter([
            'podcasteur' => $contacts['podcasteur'] ?? null,
            'email' => MasquageCoordonnees::email($contacts['email'] ?? null),
        ]) + ['masque' => true], $publies);
    }

    /**
     * Les liens de la liste : la chaîne YouTube et le profil LinkedIn, sûr ou « à
     * vérifier ». Rien d'autre des contacts publiés n'en sort.
     *
     * @param  array<int, array<string, mixed>>  $releves
     * @return array<int, array{chaine_youtube: ?string, linkedin: ?string, linkedin_a_verifier: ?string}> mêmes clés
     */
    public static function liensPublies(string $espace, array $releves): array
    {
        $publies = self::publies($espace, $releves);
        $liens = [];
        foreach (array_keys($releves) as $cle) {
            $c = $publies[$cle] ?? [];
            // « oui » : c'est le profil relevé qui reste à vérifier.
            $douteux = (string) ($c['linkedin_a_verifier'] ?? '') === 'oui';
            $linkedin = self::lien($c['linkedin'] ?? null, self::HOTE_LINKEDIN);
            $liens[$cle] = [
                'chaine_youtube' => self::lien($c['chaine_youtube'] ?? null, self::HOTE_YOUTUBE),
                'linkedin' => $douteux ? null : $linkedin,
                'linkedin_a_verifier' => $douteux ? $linkedin : self::lien($c['linkedin_a_verifier'] ?? null, self::HOTE_LINKEDIN),
            ];
        }

        return $liens;
    }

    /** La première adresse http(s) écrite dont l'hôte est bien celui attendu, sinon rien. */
    private static function lien(mixed $valeur, string $hote): ?string
    {
        foreach (preg_split('/[\s,;|]+/', (string) $valeur) ?: [] as $adresse) {
            if (preg_match('~' . self::debutDAdresse($hote) . '~i', $adresse) === 1 && ! str_contains($adresse, '\\')) {
                return $adresse;
            }
        }

        return null;
    }

    /** Schéma, hôte exact (sous-domaines compris), puis fin de l'hôte : ni identifiant, ni suffixe. */
    public static function debutDAdresse(string $hote): string
    {
        return '^https?://([a-z0-9-]+\.)*' . $hote . '(:[0-9]+)?([/?#]|$)';
    }

    /**
     * La même règle pour un filtre SQL, sur le texte entier : l'adresse commence
     * au début ou après un séparateur de la liste, finit de même, et ne porte
     * aucune barre inversée.
     */
    public static function adresseDansUnTexte(string $hote): string
    {
        return '(^|[\s,;|])https?://([a-z0-9-]+\.)*' . $hote . '(:[0-9]+)?([/?#][^\s,;|\\\\]*)?($|[\s,;|])';
    }
}
