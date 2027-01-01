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

    /** Textes libres qui peuvent nommer la personne : vidés avec ses contacts. */
    public const TEXTES_VIDES = ['presentation', 'format_preuve', 'pays_preuve'];

    /**
     * @param  array<string, mixed>  $c  colonnes du podcast
     * @param  list<?string>  $autresAdresses  adresses de la même ligne (animateur)
     * @param  list<?string>  $autresProfils
     */
    public static function refuses(string $espace, array $c, array $autresAdresses = [], array $autresProfils = []): bool
    {
        $adresses = array_values(array_unique(array_filter([
            ...$autresAdresses, $c['email'] ?? null, ...explode(' ', (string) ($c['autres_emails'] ?? '')),
        ])));
        $statut = new StatutOpposition;
        if ($adresses !== []) {
            $lignes = array_map(static fn (string $a): array => ['email' => $a, 'siren' => null], $adresses);
            if (in_array(true, array_column($statut->pourLignes($espace, $lignes, sansRebondsDurs: true), 'opposee'), true)) {
                return true;
            }
        }
        preg_match_all('#https?://[^\s,;|]*linkedin\.com/[^\s,;|]+#i', implode(' ', [
            (string) ($c['linkedin'] ?? ''), (string) ($c['linkedin_a_verifier'] ?? ''), (string) ($c['autres_reseaux'] ?? ''), ...array_filter($autresProfils),
        ]), $m);
        if ($m[0] !== [] && $statut->liensRefuses($espace, $m[0]) !== []) {
            return true;
        }

        return self::personneOpposee($espace, (string) ($c['podcasteur'] ?? ''));
    }

    /** L'un des noms écrits est celui d'un journaliste opposé ou effacé de l'espace. */
    private static function personneOpposee(string $espace, string $noms): bool
    {
        foreach (self::noms($noms) as $nom) {
            $oppose = DB::table('journalists')->where('workspace_id', $espace)
                ->whereRaw('(opt_out = true OR deleted_at IS NOT NULL)')
                ->whereNotNull('first_name')->whereNotNull('last_name')
                ->whereRaw("normalize_name(first_name || '_' || last_name) = normalize_name(replace(?, ' ', '_'))", [$nom])
                ->exists();
            if ($oppose) {
                return true;
            }
        }

        return false;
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

    /** L'animateur a été mis à l'écart ou retiré de la fiche du podcast, et n'y est plus. */
    private static function animateurRetire(string $espace, int $mediaId, ?string $podcasteur, ?string $linkedin): bool
    {
        $fiche = DB::table('media')->where('workspace_id', $espace)->where('id', $mediaId)->whereNull('deleted_at')->value('company_id');
        if ($fiche === null) {
            return false;
        }
        $siens = DB::table('contacts')->where('workspace_id', $espace)->where('company_id', $fiche)->get(['first_name', 'last_name', 'linkedin_url', 'deleted_at'])
            ->filter(static fn (stdClass $c): bool => self::estLAnimateur($c, $podcasteur, $linkedin));
        if ($siens->isNotEmpty()) {
            return $siens->every(static fn (stdClass $c): bool => $c->deleted_at !== null);
        }
        $ancres = [FusionFiches::ancreDe($espace, (int) $fiche), ...FusionFiches::ancresAbsorbees($espace, (int) $fiche)];
        foreach (self::noms((string) $podcasteur) as $nom) {
            [$prenom, $reste] = explode(' ', $nom, 2) + [1 => null];
            if ($reste !== null && FusionFiches::personneRetiree($espace, $ancres, $prenom, $reste)) {
                return true;
            }
        }

        return false;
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
        $contacts = array_filter(array_intersect_key($c, array_flip(self::COLONNES)), static fn ($v): bool => $v !== null);
        if ($contacts === [] || self::refuses($espace, $contacts)
            || (isset($c['media_id']) && self::animateurRetire($espace, (int) $c['media_id'], $contacts['podcasteur'] ?? null, $contacts['linkedin'] ?? null))) {
            return null;
        }
        if (! MasquageCoordonnees::requis()) {
            return $contacts;
        }
        $masques = array_filter([
            'podcasteur' => $contacts['podcasteur'] ?? null,
            'email' => MasquageCoordonnees::email($contacts['email'] ?? null),
        ]);

        return $masques + ['masque' => true];
    }
}
