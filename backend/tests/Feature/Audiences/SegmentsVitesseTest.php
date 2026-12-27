<?php

/**
 * SEGMENTS RELEVÉS UNE FOIS (audit du 27/12/2026, C8). Les cinq étiquettes protégées sont une GARDE : cet essai compare, fiche par fiche,
 * le segment à la forme d'AVANT, gardée ici mot pour mot, sous le rôle propriétaire et sous le rôle applicatif. Fixtures FICTIVES.
 */

use App\Crm\Campagnes\GardePresse;
use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\ResolveurDestinataires;
use App\Crm\FichesProtegees;
use App\Crm\Listes\ListesManuelles;
use App\Models\ListeManuelle;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Triage\TriageAutoService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-seg-vitesse');
    $this->ailleurs = F::espace('zz-seg-ailleurs');
    $this->service = app(AudienceBuilderService::class);
    $this->liste = ListeManuelle::create(['workspace_id' => $this->ws, 'nom' => 'ZZ liste']);
    $this->fiches = [];
    // Chaque étiquette protégée seule, puis des mélanges ; `libre` n'en porte aucune, `ordinaire` une étiquette banale.
    $etiquettes = ['libre' => [], 'ordinaire' => ['zz-banale'], 'possible' => ['media-possible:oui'], 'voisine' => ['src:scraping-presse-2025']];
    foreach (FichesProtegees::TAGS as $tag) {
        $etiquettes['seule ' . $tag] = [$tag];
        $etiquettes['mêlée ' . $tag] = ['zz-banale', $tag];
    }
    $etiquettes['toutes'] = FichesProtegees::TAGS;
    foreach ($etiquettes as $nom => $tags) {
        foreach (['générique', 'personne', 'journaliste', 'corbeille', 'rien', 'deux'] as $forme) {
            $id = F::fiche($this->ws, "ZZ {$nom} {$forme}", ['sector_main' => 'industrie', 'email_generic' => in_array($forme, ['rien', 'personne'], true) ? null : 'zz' . count($this->fiches) . '@x.example.test']);
            $this->fiches["{$nom} {$forme}"] = $id;
            foreach ($tags as $tag) {
                in_array($tag, FichesProtegees::TAGS, true) ? F::proteger($this->ws, $id, $tag) : F::lier($this->ws, $id, F::tag($this->ws, $tag));
            }
            $personne = ['email' => "p{$id}@x.example.test", 'email_status' => 'valid'];
            match ($forme) {
                'personne' => F::contact($this->ws, $id, 'P', 'ZZ', $personne),
                'deux' => [F::contact($this->ws, $id, 'P', 'ZZ', $personne), F::contact($this->ws, $id, 'Q', 'ZZ', ['email' => "q{$id}@x.example.test", 'email_status' => 'unknown'])],
                'journaliste' => F::contact($this->ws, $id, 'J', 'ZZ', $personne + ['sources' => '["presse-2026"]']),
                'corbeille' => F::contact($this->ws, $id, 'C', 'ZZ', $personne + ['deleted_at' => now()]),
                default => null,
            };
        }
    }
    F::fiche($this->ws, 'ZZ fermée', ['sector_main' => 'industrie', 'insee_ferme_le' => '2026-01-01']);
    F::fiche($this->ws, 'ZZ non diffusible', ['sector_main' => 'industrie', 'insee_non_diffusible_le' => '2026-01-01']);
    // Les mêmes étiquettes existent dans un autre espace : leurs identifiants ne protègent ni n'exposent rien ici.
    $la = F::fiche($this->ailleurs, 'ZZ ailleurs', ['sector_main' => 'industrie']);
    foreach (FichesProtegees::TAGS as $tag) {
        F::proteger($this->ailleurs, $la, $tag);
    }
    // Cochées à la main : une de chaque étiquette, et une libre.
    foreach ($this->fiches as $nom => $id) {
        if (str_ends_with($nom, 'générique')) {
            DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $this->liste->id, 'company_id' => $id, 'origine' => 'coche']);
        }
    }
});

function svCriteres(object $t): array
{
    $secteur = ['field' => 'sector_main', 'op' => 'eq', 'value' => 'industrie'];
    $cochees = ['field' => 'liste_manuelle', 'op' => 'in', 'value' => [$t->liste->id]];

    return [
        'tout' => [], 'secteur' => ['all' => [$secteur]], 'avec e-mail' => ['all' => [['field' => 'has_email', 'op' => 'eq', 'value' => true]]],
        'étiquette' => ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-banale']]]],
        'étiquette protégée visée' => ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => FichesProtegees::TAGS]]],
        'au choix' => ['any' => [$secteur, $cochees]], 'liste exigée' => ['all' => [$cochees]], 'liste exigée et secteur' => ['all' => [$cochees, $secteur]],
        'sauf liste' => ['all' => [$secteur], 'not' => [$cochees]], 'presse' => ['all' => [['field' => 'segment', 'op' => 'eq', 'value' => 'presse']]],
    ];
}

/** Les gardes d'AVANT, mot pour mot, sans aucun appel au code modifié : trois exclusions par `slug`. @return list<int> les fiches admises */
function svAdmisesAvant(object $t, string $cas): array
{
    $sans = static fn (array $slugs): string => 'NOT EXISTS (SELECT 1 FROM company_tag a_ct JOIN tags a_t ON a_t.id = a_ct.tag_id WHERE a_ct.company_id = companies.id AND a_t.slug IN (\'' . implode("','", $slugs) . '\'))';
    $q = DB::table('companies')->where('workspace_id', $t->ws)->whereNull('deleted_at')->whereNull('insee_non_diffusible_le')->whereNull('insee_ferme_le')
        ->whereRaw($sans(['src:console-client']));
    if ($cas === 'presse') {
        $q->whereRaw(str_replace("a_t.slug IN ('x')", "a_t.slug LIKE 'media-possible:%'", $sans(['x'])));
    } elseif (str_starts_with($cas, 'liste exigée')) {
        $q->where(fn ($w) => $w->whereRaw($sans(FichesProtegees::TAGS))->orWhereIn('companies.id', ListesManuelles::organisationsMembres([$t->liste->id])))
            ->whereRaw($sans(['src:scraping-presse-2026']));
    } else {
        $q->whereRaw($sans(FichesProtegees::TAGS))->whereRaw($sans(['src:scraping-presse-2026']));
    }

    return $q->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
}

/** @return list<int> le segment SANS ses exclusions d'étiquettes : ce que les critères seuls retiennent */
function svRetenuesParLesCriteres(object $t, string $cas): array
{
    return array_values(array_filter($t->fiches, function (int $id, string $nom) use ($cas): bool {
        return match ($cas) {
            'avec e-mail' => ! str_ends_with($nom, 'rien'),
            'étiquette' => str_starts_with($nom, 'ordinaire') || str_starts_with($nom, 'mêlée'),
            'étiquette protégée visée' => str_starts_with($nom, 'seule') || str_starts_with($nom, 'mêlée') || str_starts_with($nom, 'toutes'),
            'liste exigée', 'liste exigée et secteur' => str_ends_with($nom, 'générique'),
            'sauf liste' => ! str_ends_with($nom, 'générique'),
            'presse' => str_contains($nom, FichesProtegees::TAG_PRESSE) || str_starts_with($nom, 'toutes'),
            default => true,
        };
    }, ARRAY_FILTER_USE_BOTH));
}

/** L'aperçu d'AVANT : trois comptages séparés. @return array{companies: int, contacts: int} */
function svApercuAvant(array $ids): array
{
    $joignables = DB::table('contacts')->whereIn('company_id', $ids)->whereNull('deleted_at')
        ->whereIn('email_status', TriageAutoService::CONTACTABLE_EMAIL_STATUSES)->whereRaw(GardePresse::conditionContactsSql('contacts'));
    $generiques = DB::table('companies')->whereIn('id', $ids)->whereNotNull('email_generic')->whereNotIn('id', (clone $joignables)->pluck('company_id')->all())->count();

    return ['companies' => count($ids), 'contacts' => $joignables->count() + $generiques];
}

test('mêmes fiches et mêmes nombres qu’avant, sous les deux rôles', function (string $connexion) {
    config(['crm.segments_ouverts' => 'presse']);
    $criteres = svCriteres($this);
    $attendus = [];
    foreach (array_keys($criteres) as $cas) {
        $ids = array_values(array_intersect(svAdmisesAvant($this, $cas), svRetenuesParLesCriteres($this, $cas)));
        $attendus[$cas] = [$ids, svApercuAvant($ids)];
    }
    // Le jeu discrimine : la garde écarte bien des fiches que les critères retiennent, et chaque porte s'ouvre à sa mesure.
    expect(count($attendus['secteur'][0]))->toBe(24)->and($attendus['étiquette protégée visée'][0])->toBe([])
        ->and(count($attendus['liste exigée'][0]))->toBe(10)->and(count($attendus['presse'][0]))->toBe(12);

    svSous($connexion, $this->ws, function () use ($criteres, $attendus): void {
        foreach ($criteres as $cas => $c) {
            $lus = $this->service->buildPublicQuery($this->ws, $c)->orderBy('companies.id')->pluck('companies.id')->map(static fn ($id): int => (int) $id)->all();
            expect($lus)->toBe($attendus[$cas][0], $cas);
            if ($cas !== 'presse') {
                expect($this->service->preview($this->ws, $c))->toBe($attendus[$cas][1], $cas);
            }
        }
    });
})->with(['pgsql', 'role applicatif']);

/** Joue `$corps` sous ce rôle, dans la même transaction que les fixtures. */
function svSous(string $role, string $ws, callable $corps): void
{
    if ($role !== 'pgsql') {
        DB::statement('SET LOCAL ROLE axion_app');
    }
    try {
        WorkspaceContext::run($ws, function () use ($role, $corps): void {
            expect(DB::scalar('SELECT current_user'))->toBe($role === 'pgsql' ? 'axion' : 'axion_app');
            $corps();
        });
    } finally {
        DB::statement('RESET ROLE');
    }
}

test('une étiquette protégée posée APRÈS la construction du segment protège quand même : rien n’est gardé en mémoire', function () {
    $ws = F::espace('zz-seg-tardive');
    $id = F::fiche($ws, 'ZZ tardive');
    $segment = $this->service->buildPublicQuery($ws, []);
    expect((clone $segment)->pluck('id')->all())->toBe([$id]);
    foreach (FichesProtegees::TAGS as $tag) {
        F::proteger($ws, $id, $tag); // l'étiquette elle-même naît ici
        expect((clone $segment)->pluck('id')->all())->toBe([], $tag);
        DB::table('company_tag')->where('company_id', $id)->delete();
    }
});

test('aperçu et destinataires relèvent le segment une seule fois', function () {
    $lectures = [];
    DB::listen(function ($q) use (&$lectures): void {
        if (str_contains($q->sql, 'insee_non_diffusible_le" is null')) {
            $lectures[] = $q->sql;
        }
    });
    $this->service->preview($this->ws, []);
    expect($lectures)->toHaveCount(1)->and(substr_count($lectures[0], 'FROM company_tag'))->toBe(1);

    $lectures = [];
    $r = app(ResolveurDestinataires::class)->resoudre($this->ws, [], ReglageDestinataires::depuisTableau([]));
    expect($r['organisations'])->toBe(24)->and($lectures)->toHaveCount(2) // le relevé, puis son unique lot, lu par clé
        ->and($lectures[1])->toContain('"companies"."id" in (');
});

test('une fiche protégée entre le relevé et son lot n’est pas destinataire', function () {
    $cible = $this->fiches['libre générique'];
    $faite = false;
    DB::listen(function ($q) use (&$faite, $cible): void {
        if (! $faite && str_contains($q->sql, 'limit 50001')) {
            $faite = true;
            F::proteger($this->ws, $cible, FichesProtegees::TAG_CONSOLE_CLIENT);
        }
    });
    $r = app(ResolveurDestinataires::class)->resoudre($this->ws, [], ReglageDestinataires::depuisTableau([]), null);

    expect($faite)->toBeTrue()->and($r['organisations'])->toBe(23)
        ->and(array_merge(...array_map(static fn (array $l): array => array_column($l['organisations'], 'id'), $r['lignes'])))->not->toContain($cible);
});

test('segment trop large : le refus arrête le compte à la limite plus une, sans relever ni trier tout le segment', function () {
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert("INSERT INTO companies (workspace_id, siren, denomination, sector_main, signals, metadata) SELECT ?, (930000000 + g)::text, 'ZZ', 'zz-large', '{}', '{}' FROM generate_series(1, ?) g", [$this->ws, ResolveurDestinataires::ORGANISATIONS_MAX + 5]);
    DB::statement('SET LOCAL session_replication_role = origin');
    $sql = [];
    DB::listen(function ($q) use (&$sql): void {
        $sql[] = strtolower($q->sql);
    });
    $resoudre = fn () => app(ResolveurDestinataires::class)->resoudre($this->ws, ['all' => [['field' => 'sector_main', 'op' => 'eq', 'value' => 'zz-large']]], new ReglageDestinataires);

    expect($resoudre)->toThrow(RuntimeException::class, 'Segment trop large pour l aperçu direct : plus de 50000 organisations. Affiner les critères.');
    $releves = array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, 'from "companies"')));
    expect($releves)->toHaveCount(1)->and($releves[0])->toContain('limit 50001')->not->toContain('order by')->not->toContain('count(')
        ->and($sql)->toContain('set enable_hashjoin = off')->and(DB::scalar('SHOW enable_hashjoin'))->toBe('on');
});
