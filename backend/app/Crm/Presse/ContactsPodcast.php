<?php

namespace App\Crm\Presse;

use App\Crm\Opposition\StatutOpposition;
use App\Support\MasquageCoordonnees;
use Illuminate\Support\Facades\DB;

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
        $noms = array_filter(array_map('trim', preg_split('/\s*(?:[,;\/&|]|\bet\b)\s*/u', $noms) ?: []));
        foreach ($noms as $nom) {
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
     * Effacement d'une personne : vide les contacts des podcasts qui portent
     * l'une de ses adresses, ou dont un média est le sien.
     *
     * @param  list<string>  $adresses
     * @param  list<int>  $mediaIds
     */
    public static function effacer(string $espace, array $adresses, array $mediaIds = []): int
    {
        $adresses = array_values(array_unique(array_filter(array_map(static fn (string $a): string => mb_strtolower(trim($a)), $adresses))));
        if ($adresses === [] && $mediaIds === []) {
            return 0;
        }

        return DB::table('media_podcasts')->where('workspace_id', $espace)
            ->where(static function ($q) use ($adresses, $mediaIds): void {
                $q->whereIn('media_id', $mediaIds);
                foreach ($adresses as $adresse) {
                    $q->orWhereRaw("lower(email) = ? OR ? = ANY(string_to_array(lower(coalesce(autres_emails, '')), ' '))", [$adresse, $adresse]);
                }
            })
            ->update(array_fill_keys(self::COLONNES, null) + ['contacts_effaces_le' => now(), 'updated_at' => now()]);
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
        if ($contacts === [] || self::refuses($espace, $contacts)) {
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
