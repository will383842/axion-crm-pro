<?php

namespace Tests\Support;

use App\Crm\Presse\SiteMedia;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\VerificationSite;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Fixtures FICTIVES des tests V3-17 et V3-18 : noms « ZZ », domaines `.test`,
 * numéros en 01 99, clés `sk-test-…`. AUCUN réseau : `Http::fake` répond pour
 * l'API Claude comme pour les sites ; ce qui n'est pas prévu rend 404.
 */
final class ClaudeFixtures
{
    public const API = 'https://api.anthropic.com/v1/messages';

    /** @var list<array<string, mixed>> corps envoyés à l'API */
    public static array $envois = [];

    /** @var list<string> clés utilisées */
    public static array $cles = [];

    /** @var list<string> pages demandées */
    public static array $pages = [];

    /** Réglages ouverts, horloge un mardi à 10:00 à Paris, espace business. */
    public static function preparer(): string
    {
        self::$envois = self::$cles = self::$pages = [];
        config([
            'crm.ingest.business_workspace' => 'axion-ia', 'crm.sites_candidats.extensions' => ['test'], 'crm.scrape_funnel.validate_mx' => false,
            'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4),
            'crm.enrichissement' => ['payant_actif' => true, 'annuaires_actifs' => false, 'recherche_site_active' => true, 'claude_recherche_web_active' => true, 'claude_arbitrage_actif' => true],
            'crm.claude' => ['plafond_jour_usd' => null, 'plafond_execution_usd' => null, 'plafonds_postes_usd' => []],
            'services.anthropic.plafond_total_usd' => null,
            'services.anthropic.cles' => ['compte_a' => 'sk-test-AAAA', 'compte_b' => 'sk-test-BBBB'],
            'services.anthropic.cles_enrichissement' => ['compte_a', 'compte_b'],
        ]);
        $espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
        DB::table('workspaces')->updateOrInsert(['id' => $espace], [
            'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
        Sleep::fake();

        return $espace;
    }

    /** Société (forme 5710), lot 1, que l'étape gratuite a cherchée sans résultat. */
    public static function sansResultat(string $espace, string $nom, array $attrs = []): int
    {
        return DoublonsFixtures::fiche($espace, $nom, $attrs + [
            'website' => null, 'effectif_range' => '11', 'legal_form' => '5710', 'city_name' => 'ZZVILLE', 'updated_at' => '2026-01-01 00:00:00',
            'metadata' => json_encode([PerimetreEnrichissement::MARQUEUR => ['etape' => 'candidats', 'resultat' => 'aucun', 'lot' => 1]]),
        ]);
    }

    public static function probable(string $espace, string $nom, array $candidats, array $attrs = []): int
    {
        return self::sansResultat($espace, $nom, $attrs + [
            'metadata' => json_encode([PerimetreEnrichissement::MARQUEUR => ['etape' => 'claude', 'resultat' => 'probable', 'lot' => 1, 'candidats' => $candidats]]),
        ]);
    }

    /** Société au site prouvé par le SIREN sur son accueil. */
    public static function prouvee(string $espace, string $nom, string $site, array $attrs = []): int
    {
        return self::sansResultat($espace, $nom, $attrs + [
            'website' => $site, 'website_method' => 'claude-prouve',
            'metadata' => json_encode([SiteFiable::CLE => ['statut' => SiteMedia::TROUVE_VERIFIE, 'url' => $site, 'preuve' => VerificationSite::PREUVE_ACCUEIL]]),
        ]);
    }

    /** Une réponse 200 de l'API portant ce JSON. */
    public static function rend(array|string $donnees, ?array $usage = ['input_tokens' => 1000, 'output_tokens' => 50]): array
    {
        return [200, ['content' => [['type' => 'text', 'text' => is_string($donnees) ? $donnees : json_encode($donnees)]]] + ($usage === null ? [] : ['usage' => $usage])];
    }

    /**
     * @param  list<array{0: int, 1: array<string, mixed>}|Closure>  $api  réponses, dans l'ordre ; la dernière se répète
     * @param  array<string, string|array{0: int, 1: string, 2?: array<string, string>}|Closure>  $pages  une fermeture rend l'une des deux autres formes
     */
    public static function reseau(array $api, array $pages = []): void
    {
        Http::fake(function (Request $q) use (&$api, $pages) {
            if ($q->url() === self::API) {
                self::$envois[] = $q->data();
                self::$cles[] = $q->header('x-api-key')[0] ?? '';
                $r = count($api) > 1 ? array_shift($api) : ($api[0] ?? [500, []]);
                $r = $r instanceof Closure ? $r() : $r;

                return Http::response($r[1], $r[0]);
            }
            self::$pages[] = $q->url();
            $p = $pages[$q->url()] ?? [404, ''];
            $p = $p instanceof Closure ? $p() : $p;
            $p = is_string($p) ? [200, "<!doctype html><html><body>{$p}</body></html>"] : $p;

            return Http::response($p[1], $p[0], ($p[2] ?? []) + ['Content-Type' => 'text/html; charset=utf-8']);
        });
    }

    /** @return array{code: int, sortie: string} */
    public static function lancer(string $commande, array $options = []): array
    {
        $code = Artisan::call($commande, $options);

        return ['code' => $code, 'sortie' => Artisan::output()];
    }

    public static function ligne(int $id): object
    {
        return DB::table('companies')->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    public static function marqueur(int $id): array
    {
        return json_decode((string) self::ligne($id)->metadata, true)[PerimetreEnrichissement::MARQUEUR] ?? [];
    }

    /** Ce qui a été envoyé, consignes seulement. */
    public static function consignes(): string
    {
        return implode("\n", array_map(static fn (array $c): string => (string) $c['messages'][0]['content'], self::$envois));
    }

    public static function reserve(?string $poste = null): int
    {
        return (int) DB::table('depenses_claude_jour')->when($poste !== null, static fn ($q) => $q->where('poste', $poste))->sum('reserve_micro');
    }
}
