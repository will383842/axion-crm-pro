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

/** Le compte d'avant, mot pour mot : les fiches à adresse générique sans personne joignable, par `NOT EXISTS`. */
function svComptesAvant(array $ids): array
{
    return (array) DB::selectOne("
        WITH segment AS MATERIALIZED (SELECT id, email_generic IS NOT NULL AS generique FROM companies WHERE id = ANY(?::bigint[])),
             joignables AS MATERIALIZED (
               SELECT contacts.company_id, count(*) AS n FROM contacts JOIN segment ON segment.id = contacts.company_id
                WHERE contacts.deleted_at IS NULL AND contacts.email_status IN ('" . implode("', '", TriageAutoService::CONTACTABLE_EMAIL_STATUSES) . "')
                  AND " . GardePresse::conditionContactsSql('contacts') . '
                GROUP BY contacts.company_id)
        SELECT (SELECT count(*) FROM segment) AS companies,
               (SELECT COALESCE(sum(n), 0) FROM joignables)
               + (SELECT count(*) FROM segment s WHERE s.generique AND NOT EXISTS (SELECT 1 FROM joignables j WHERE j.company_id = s.id)) AS contacts', ['{' . implode(',', $ids) . '}']);
}

test('la soustraction compte comme le « sans personne joignable » d’avant, valeurs absentes comprises', function () {
    // Toutes les combinaisons : adresse générique ou non × chaque état d'une personne, seule, en double, ou à côté d'une joignable.
    $ws = F::espace('zz-seg-soustraction');
    $personnes = [
        'aucune' => [], 'sans adresse ni statut' => [['email' => null, 'email_status' => null]], 'statut absent' => [['email_status' => null]], 'invalide' => [['email_status' => 'invalid']],
        'corbeille' => [['email_status' => 'valid', 'deleted_at' => now()]], 'journaliste' => [['email_status' => 'valid', 'external_ref' => 'journaliste:zz']],
        'valide' => [['email_status' => 'valid']], 'deux valides' => [['email_status' => 'valid'], ['email_status' => 'unknown']],
        'mêlées' => [['email_status' => 'valid'], ['email_status' => null], ['email_status' => 'catchall', 'deleted_at' => now()]],
    ];
    $n = 0;
    $groupes = ['avec' => [], 'sans' => []];
    foreach ($personnes as $nom => $lignes) {
        foreach (['avec' => 'zz@x.example.test', 'sans' => null] as $generique => $adresse) {
            $id = F::fiche($ws, "ZZ {$nom} {$generique}", ['sector_main' => $generique, 'city_name' => 'zz' . ($n % 4), 'email_generic' => $adresse]);
            $groupes[$generique][] = $id;
            foreach ($lignes as $ligne) {
                $n++;
                F::contact($ws, $id, 'P', "ZZ{$n}", ['external_ref' => isset($ligne['external_ref']) ? $ligne['external_ref'] . $n : null] + $ligne + ['email' => "p{$n}@x.example.test"]);
            }
        }
    }
    $apercu = fn (array $c): array => $this->service->preview($ws, $c);
    $critere = static fn (string $valeur): array => ['all' => [['field' => 'sector_main', 'op' => 'eq', 'value' => $valeur]]];

    $tout = [...$groupes['avec'], ...$groupes['sans']];
    expect($apercu([]))->toBe(array_map(intval(...), svComptesAvant($tout)))->toBe(['companies' => 18, 'contacts' => 14])
        ->and($apercu($critere('avec')))->toBe(array_map(intval(...), svComptesAvant($groupes['avec'])))->toBe(['companies' => 9, 'contacts' => 10])
        ->and($apercu($critere('sans')))->toBe(array_map(intval(...), svComptesAvant($groupes['sans'])))->toBe(['companies' => 9, 'contacts' => 4])
        ->and($apercu($critere('zz-personne')))->toBe(['companies' => 0, 'contacts' => 0]);
});

/** Le plan de l'aperçu sous le rôle applicatif, tel que PostgreSQL l'exécute. */
function svPlanApercu(object $t, array $criteres): array
{
    $plan = null;
    DB::listen(function ($q) use (&$plan): void {
        if ($plan === null && str_starts_with($q->sql, 'WITH segment')) {
            $plan = json_decode(DB::selectOne('EXPLAIN (FORMAT JSON) ' . $q->sql, $q->bindings)->{'QUERY PLAN'}, true)[0]['Plan'];
        }
    });
    svSous('role applicatif', $t->ws, fn () => $t->service->preview($t->ws, $criteres));

    return $plan;
}

/** Les relevés (`segment`, `joignables`) lus sous ce nœud. */
function svReleves(array $noeud): array
{
    $lus = isset($noeud['CTE Name']) ? [$noeud['CTE Name']] : [];
    foreach ($noeud['Plans'] ?? [] as $enfant) {
        if (! str_starts_with($enfant['Subplan Name'] ?? '', 'CTE ')) {
            $lus = [...$lus, ...svReleves($enfant)];
        }
    }

    return $lus;
}

test('sans statistiques, l’aperçu ne rapproche jamais « segment » et « joignables »', function () {
    foreach (['st_companies_espace', 'st_contacts_espace', 'st_company_tag_espace', 'st_contacts_refus_telephone'] as $nom) {
        DB::statement('DROP STATISTICS IF EXISTS ' . $nom); // dans la transaction de l'essai : rendues à la fin
    }
    foreach (array_diff_key(svCriteres($this), ['presse' => 1]) as $cas => $criteres) {
        $plan = svPlanApercu($this, $criteres);
        $jointures = [];
        $visiter = function (array $noeud) use (&$visiter, &$jointures): void {
            if (str_contains($noeud['Node Type'], 'Loop') || str_contains($noeud['Node Type'], 'Join')) {
                $jointures[] = array_unique(svReleves($noeud));
            }
            array_map($visiter, $noeud['Plans'] ?? []);
        };
        $visiter($plan);
        // Témoin : la jointure des personnes au segment est bien vue ; aucune autre ne réunit les deux relevés.
        expect(in_array(['segment'], $jointures, true))->toBeTrue($cas);
        foreach ($jointures as $releves) {
            expect(count($releves))->toBeLessThan(2, $cas);
        }
    }
});

test('une étiquette posée sur plus de 50 000 fiches se lit en un passage, et rend les mêmes nombres', function () {
    $ws = F::espace('zz-seg-repandue');
    $etiquette = F::tag($ws, 'zz-repandue');
    F::tag($ws, 'zz-rare');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert("INSERT INTO companies (workspace_id, siren, denomination, email_generic) SELECT ?, (940000000 + g)::text, 'ZZ', CASE WHEN g % 2 = 0 THEN 'zz@x.example.test' END FROM generate_series(1, 50001) g", [$ws]);
    DB::insert('INSERT INTO company_tag (company_id, tag_id, workspace_id) SELECT id, ?, workspace_id FROM companies WHERE workspace_id = ?', [$etiquette, $ws]);
    // Comme en vrai : sans ce relevé, PostgreSQL peut croire vides ces deux tables qu'on vient de remplir, et les compare ligne à ligne.
    DB::statement('ANALYZE companies');
    DB::statement('ANALYZE company_tag');
    DB::statement('SET LOCAL session_replication_role = origin');
    $critere = static fn (string $slug): array => ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => [$slug]]]];
    $reglages = [];
    DB::listen(function ($q) use (&$reglages): void {
        if (str_contains($q->sql, 'enable_nestloop')) {
            $reglages[] = $q->sql;
        }
    });

    svSous('role applicatif', $ws, function () use ($ws, $critere, &$reglages): void {
        expect($this->service->preview($ws, $critere('zz-repandue')))->toBe(['companies' => 50001, 'contacts' => 25000])
            ->and($reglages)->toBe(['SET enable_nestloop = off', 'RESET enable_nestloop']);
        $reglages = [];
        // Le refus d'un segment trop large, lui aussi : un passage, jamais fiche par fiche.
        expect(fn () => app(ResolveurDestinataires::class)->resoudre($ws, $critere('zz-repandue'), new ReglageDestinataires))->toThrow(RuntimeException::class, 'Segment trop large');
        expect($reglages)->toBe(['SET enable_nestloop = off', 'RESET enable_nestloop']);
        $reglages = [];
        expect($this->service->preview($ws, $critere('zz-rare')))->toBe(['companies' => 0, 'contacts' => 0])->and($reglages)->toBe([])
            ->and($this->service->preview($ws, []))->toBe(['companies' => 50001, 'contacts' => 25000])->and($reglages)->toBe([]);
    });
});

test('une longue liste manuelle : chaque lot se lit en un passage, et rend les mêmes destinataires qu’une courte', function () {
    $ws = F::espace('zz-seg-liste');
    $longue = ListeManuelle::create(['workspace_id' => $ws, 'nom' => 'ZZ longue']);
    $courte = ListeManuelle::create(['workspace_id' => $ws, 'nom' => 'ZZ courte']);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert("INSERT INTO companies (workspace_id, siren, denomination, email_generic) SELECT ?, (950000000 + g)::text, 'ZZ', 'zz' || g || '@x.example.test' FROM generate_series(1, 1002) g", [$ws]);
    DB::insert("INSERT INTO listes_manuelles_membres (workspace_id, liste_id, company_id, origine) SELECT workspace_id, ?, id, 'coche' FROM companies WHERE workspace_id = ?", [$longue->id, $ws]);
    DB::insert("INSERT INTO listes_manuelles_membres (workspace_id, liste_id, company_id, origine) SELECT workspace_id, ?, id, 'coche' FROM companies WHERE workspace_id = ? ORDER BY id LIMIT 3", [$courte->id, $ws]);
    DB::statement('SET LOCAL session_replication_role = origin');
    F::proteger($ws, (int) DB::table('companies')->where('workspace_id', $ws)->max('id'), FichesProtegees::TAG_CONSOLE_CLIENT);
    $passages = 0;
    DB::listen(function ($q) use (&$passages): void {
        $passages += (int) ($q->sql === 'SET enable_nestloop = off');
    });
    $resoudre = static fn (ListeManuelle $l): array => app(ResolveurDestinataires::class)->resoudre($ws, ['all' => [['field' => 'liste_manuelle', 'op' => 'in', 'value' => [$l->id]]]], ReglageDestinataires::depuisTableau([]));

    // 1 002 fiches, dont une cliente de la console, écartée : 1 001, donc deux lots.
    expect($resoudre($longue)['organisations'])->toBe(1001)->and($passages)->toBe(2)
        ->and(DB::scalar('SHOW enable_nestloop'))->toBe('on');
    $passages = 0;
    expect($resoudre($courte)['organisations'])->toBe(3)->and($passages)->toBe(0);
});
