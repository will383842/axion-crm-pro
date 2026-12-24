<?php

namespace Tests\Support;

use App\Models\User;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use stdClass;

/**
 * Banc des tests du micro-CRM apporteurs (MC-05, MC-06, MC-09). Données FICTIVES : `.test`, numéros à zéros, SIREN d'exemple.
 * Les verrous sont levés POUR LE TEST ; en vrai le drapeau est faux et la colonne `charge` hors-portée.
 */
final class BancMicroCrm
{
    public const SIREN = '123456782';

    public const APPORTEUR = 'site:apporteur:00000000-0000-4000-8000-0000000000a1';

    public static function ouvrir(): void
    {
        config([
            'crm.console_v2' => true,
            'crm.ingest.reseau_enrichissements_enabled' => true,
            'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte',
            'crm.ingest.reseau_enrichissements_journal_classement' => 'couverte',
            'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32),
            'crm.person_key.secret' => str_repeat('p', 32),
        ]);
    }

    public static function espace(): string
    {
        $id = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $id, 'name' => 'Micro', 'slug' => 'micro-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Compte de l'espace ; `PermissionsAndRolesSeeder` doit être joué. */
    public static function compte(string $ws, string $role = 'owner'): User
    {
        $u = User::create(['id' => (string) Str::uuid(), 'email' => 'micro-' . Str::random(8) . '@exemple.test', 'name' => 'Compte ' . $role,
            'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
        setPermissionsTeamId($ws);
        $u->assignRole($role);

        return $u;
    }

    /**
     * Une transmission en file.
     *
     * @param  array<string, mixed>  $plus
     * @param  ?array<string, mixed>  $personne  null : entreprise seule
     * @param  array<string, mixed>  $entreprise
     */
    public static function file(string $ws, array $plus = [], ?array $personne = [], array $entreprise = []): int
    {
        $charge = ['sequence' => 1768903200000, 'carnet_ref' => 'site:carnet-interlocuteur:' . Str::uuid(),
            'entreprise' => $entreprise + ['siren' => self::SIREN, 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => 'https://exemple.test', 'est_media' => false],
            'personne' => $personne === null ? null : $personne + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Directrice', 'email' => 'jeanne@exemple.test', 'telephone' => '0600000000']];

        return self::dans($ws, fn (): int => (int) DB::table('reseau_enrichissements')->insertGetId($plus + [
            'workspace_id' => $ws, 'event_id' => (string) Str::uuid(), 'subject_ref' => 'site:transmission:' . Str::uuid(), 'apporteur_ref' => self::APPORTEUR,
            'type' => $personne === null ? 'entreprise' : 'entreprise_interlocuteur', 'charge' => json_encode($charge), 'candidats' => '[]', 'action_proposee' => 'creer',
            'information_tiers_version' => 'information-article-14/v5',
        ]));
    }

    /** @param array<string, mixed> $plus */
    public static function fiche(string $ws, array $plus = []): int
    {
        return self::dans($ws, fn (): int => (int) DB::table('companies')->insertGetId($plus + [
            'workspace_id' => $ws, 'siren' => self::SIREN, 'denomination' => 'Exemple SAS', 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b',
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    /** @param array<string, mixed> $plus */
    public static function contact(string $ws, int $entreprise, array $plus = []): int
    {
        return self::dans($ws, fn (): int => (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => $ws, 'company_id' => $entreprise, 'last_name' => 'Exemple',
            'first_name' => 'Jeanne', 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
    }

    public static function candidats(int $entreprise, int ...$personnes): string
    {
        return (string) json_encode([['entite' => 'entreprise', 'id' => $entreprise, 'motif' => 'meme_siren', 'score' => 1.0, 'a_la_corbeille' => false],
            ...array_map(static fn (int $id): array => ['entite' => 'personne', 'id' => $id, 'motif' => 'meme_nom_personne', 'score' => 0.85, 'a_la_corbeille' => false], $personnes)]);
    }

    /** @param array<string, mixed> $ou */
    public static function lire(string $ws, string $table, array $ou): ?stdClass
    {
        return self::dans($ws, fn (): ?stdClass => DB::table($table)->where($ou)->first());
    }

    /** @return list<stdClass> */
    public static function journal(string $ws, string $lot): array
    {
        return self::dans($ws, fn (): array => array_values(DB::table('reseau_enrichissements_journal')->where('lot_id', $lot)->orderBy('id')->get()->all()));
    }

    /** L'espace technique du réseau, avec un apporteur fictif. */
    public static function apporteur(string $reference = self::APPORTEUR): string
    {
        $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
        self::dans($reseau, fn () => DB::table('reseau_apporteurs')->insert(['workspace_id' => $reseau, 'reference_externe' => $reference, 'type' => 'societe', 'statut' => 'actif']));

        return $reseau;
    }

    /** Tout ce que contient l'espace, pour prouver que rien n'a été écrit. */
    public static function photo(string $ws): string
    {
        return self::dans($ws, fn (): string => (string) json_encode(array_map(
            static fn (string $t): array => DB::table($t)->where('workspace_id', $ws)->orderBy('id')->get()->all(),
            ['companies', 'contacts', 'reseau_enrichissements', 'reseau_enrichissements_journal', 'propositions_champs', 'contacts_provenances_tiers'],
        )));
    }

    /** Joue le geste sous le rôle APPLICATIF : la RLS décide, comme en production. */
    public static function sousRls(Closure $geste): mixed
    {
        DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
        try {
            return $geste();
        } finally {
            DB::statement('RESET ROLE');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $geste
     * @return T
     */
    public static function dans(string $ws, Closure $geste)
    {
        return WorkspaceContext::run($ws, $geste);
    }
}
