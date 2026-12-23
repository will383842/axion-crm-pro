<?php

use App\Crm\Campagnes\Segments;
use App\Crm\Collecte\IngestionCommerciauxCollectes;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * V2-04 — une opposition gagne toujours, QUEL QUE SOIT L'ORDRE DES GESTES, et n'est jamais refusée.
 *
 * Le tableau joue TOUTES les suites (toutes les parties, dans tous les ordres) de ces cinq gestes, avec au moins une opposition :
 * corriger, remplacer, fusionner, recollecter (les anciens numéros et le numéro proposé, ailleurs), opposer. Chaque suite finit par une recollecte de chaque
 * numéro que la personne a porté, ou que sa page a seulement PROPOSÉ, sur une autre page. Aucune fiche portant l'un d'eux ne doit alors
 * être contactable. « Remplacer » reste possible après l'opposition.
 * Numéros et noms inventés.
 */
uses(TestCase::class, RefreshDatabase::class);

const POS_CLE = 'cle-fictive-de-test-0123456789-abcdef';

const POS_GESTES = ['corriger', 'remplacer', 'fusionner', 'recollecter', 'opposer'];

const POS_A = '+33612345671';

const POS_A_PROPOSE = '+262692345672';

const POS_B = '+33612345673';

const POS_CORRIGE = '+33612345674';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', POS_CLE);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pos-' . Str::random(8), 'name' => 'Pos'])->id;
    $this->site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $this->site, 'workspace_id' => $this->espace, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $this->espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->espace, 'role_slug' => 'admin']);
    setPermissionsTeamId($this->espace);
    $u->assignRole('admin');
    Sanctum::actingAs($u);
});

function posCollecter($t, string $page, ?string $numero): void
{
    (new IngestionCommerciauxCollectes)->recevoir($t->espace, $t->site, [['url' => "https://exemple.test/{$page}", 'telephone' => $numero, 'nom' => 'Agent Fictif', 'code_postal' => '38000']]);
}

/** La fiche qui vit encore pour celle-ci (elle-même, ou celle à laquelle elle est rattachée). */
function posVivante(string $fiche): string
{
    while (($vers = DB::table('commerciaux_collectes')->where('id', $fiche)->value('fusionnee_dans')) !== null) {
        $fiche = (string) $vers;
    }

    return $fiche;
}

/** Tranche la première question de ce type sur la fiche ; vrai si elle existait et a été tranchée. */
function posDecider($t, string $fiche, string $type, array $reponse, ?string $avec = null): bool
{
    foreach ($t->getJson("/api/v1/prospects-apporteurs/propositions?prospect={$fiche}")->assertOk()->json('data') as $p) {
        if ($p['type'] === $type && ($avec === null || in_array($avec, array_column($p['fiches'], 'id'), true))) {
            return $t->postJson("/api/v1/prospects-apporteurs/propositions/{$p['id']}/decision", $reponse + ['empreinte' => $p['empreinte']])->status() === 200;
        }
    }

    return false;
}

/**
 * Joue un geste et rend ce qui a échoué à tort. `$portes` retient tous les numéros portés par chaque fiche, dans l'ordre.
 *
 * @param  array<string, list<string>>  $portes
 * @return list<string>
 */
function posGeste($t, string $geste, array &$portes, string $refus, string $cible, string $gardee): array
{
    [$a, $b] = array_keys($portes);
    $erreurs = [];
    if ($geste === 'corriger') {
        $f = posVivante($a);
        if ($t->putJson("/api/v1/prospects-apporteurs/{$f}", ['telephone' => POS_CORRIGE])->assertOk()) {
            $portes[$f][] = POS_CORRIGE;
        }
    } elseif ($geste === 'remplacer') {
        $enAttente = DB::table('commerciaux_collectes_propositions')->where('commercial_id', $a)->where('champ', 'telephone')->where('statut', 'en_attente')->exists();
        $pris = DB::table('commerciaux_collectes')->where('workspace_id', $t->espace)->where('telephone', POS_A_PROPOSE)->exists();
        if (posDecider($t, $a, 'conflit', ['choix' => 'remplacer'])) {
            $portes[$a][] = POS_A_PROPOSE;
        } elseif ($enAttente && ! $pris) {
            $erreurs[] = 'remplacement refusé';
        }
    } elseif ($geste === 'fusionner') {
        if (! posDecider($t, $a, 'fusion', ['choix' => 'fusionner', 'principale' => $gardee === 'A' ? $a : $b], $b)) {
            $erreurs[] = 'fusion refusée';
        }
    } elseif ($geste === 'recollecter') {
        foreach (array_values(array_unique([...array_merge(...array_values($portes)), POS_A_PROPOSE])) as $i => $numero) {
            posCollecter($t, "avant-{$i}", $numero);
        }
    } elseif ($geste === 'opposer') {
        $visee = $cible === 'A' ? $a : $b;
        if ($refus === 'liste') {
            // Le refus arrive par une liste, sous l'écriture nationale du numéro que la personne porte à cet instant.
            $national = preg_replace('/^\+(33|262)/', '0', (string) last($portes[$visee]));
            DB::table('opt_out')->insert(['phone' => $national, 'phone_hash' => null, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

            return $erreurs;
        }
        [$canal, $cle] = [Str::before($refus, ' '), Str::after($refus, ' ') === 'sans clé' ? null : POS_CLE];
        config()->set('crm.provenance_tiers.cle_empreinte_telephone', $cle);
        $r = $t->postJson("/api/v1/prospects-apporteurs/{$visee}/opposition", ['canal' => $canal]);
        if ($r->status() !== 200 || ! in_array($canal, $r->json('data.oppositions'), true)) {
            $erreurs[] = "opposition refusée ({$r->status()})";
        } else {
            $lue = $t->getJson('/api/v1/prospects-apporteurs/' . $r->json('data.id'))->assertOk()->json('data.oppositions');
            if ($lue !== $r->json('data.oppositions')) {
                $erreurs[] = 'la réponse ne dit pas la même chose que la fiche';
            }
        }
        config()->set('crm.provenance_tiers.cle_empreinte_telephone', POS_CLE);
    }

    return $erreurs;
}

/**
 * Recollecte tous les numéros de la personne ailleurs, et rend ce qui reste contactable à tort (vide = l'opposition a gagné).
 *
 * @param  array<string, list<string>>  $portes
 * @return list<string>
 */
function posRecollecterPuisLire($t, array $portes, string $refus, string $cible): array
{
    [$a, $b] = array_keys($portes);
    $erreurs = [];
    // La personne qui s'est opposée : la fiche visée, et l'autre si elles ont été réunies. Tous ses numéros, sur d'autres pages.
    $reunies = posVivante($a) === posVivante($b);
    $personne = $reunies ? array_merge($portes[$a], $portes[$b]) : $portes[$cible === 'A' ? $a : $b];
    if ($reunies || $cible === 'A') {
        $personne[] = POS_A_PROPOSE; // vu sur sa page, retenu ou non
    }
    foreach (array_values(array_unique($personne)) as $i => $numero) {
        posCollecter($t, "apres-{$i}", $numero);
    }
    $fiches = DB::table('commerciaux_collectes')->where('workspace_id', $t->espace)->whereNull('fusionnee_dans')
        ->where(fn ($q) => $q->whereIn('telephone', $personne)->orWhere('id', posVivante($cible === 'A' ? $a : $b)))->pluck('telephone', 'id');
    foreach ($refus === 'liste' ? ['appel', 'sms'] : [Str::before($refus, ' ')] as $canal) {
        foreach (Segments::contactsEligibles($t->espace, $canal, array_map('strval', $fiches->keys()->all())) as $ouverte) {
            $erreurs[] = "{$canal} ouvert sur {$fiches[$ouverte]}";
        }
    }

    return array_values(array_unique($erreurs));
}

/**
 * Parcourt l'arbre des suites : chaque début commun n'est joué qu'une fois, puis la base revient à son état d'avant (points de sauvegarde).
 *
 * @param  list<string>  $debut
 * @param  array<string, list<string>>  $portes
 * @param  list<string>  $erreurs
 * @param  array<string, string>  $bilan  suite → ce qui reste ouvert à tort
 */
function posParcourir($t, array $debut, array $portes, array $erreurs, array &$bilan, string $refus, string $cible, string $gardee): void
{
    if (in_array('opposer', $debut, true)) {
        DB::beginTransaction();
        $bilan[implode(' > ', $debut)] = implode(' ; ', array_unique([...$erreurs, ...posRecollecterPuisLire($t, $portes, $refus, $cible)]));
        DB::rollBack();
    }
    foreach (array_diff(POS_GESTES, $debut) as $geste) {
        DB::beginTransaction();
        $suivants = $portes;
        $nouvelles = posGeste($t, $geste, $suivants, $refus, $cible, $gardee);
        posParcourir($t, [...$debut, $geste], $suivants, [...$erreurs, ...$nouvelles], $bilan, $refus, $cible, $gardee);
        DB::rollBack();
    }
}

// Un test par façon de s'opposer (et non un `with`) : chacun se joue seul avec `--filter`.
foreach ([
    'appel, sur la fiche gardée' => ['appel', 'A', 'A'],
    'sms, sur la fiche rattachée' => ['sms', 'A', 'B'],
    'appel sans clé d\'empreinte, sur la fiche gardée' => ['appel sans clé', 'A', 'A'],
    'appel sans clé d\'empreinte, sur la fiche rattachée' => ['appel sans clé', 'B', 'A'],
    'refus dans une liste, sur la fiche gardée' => ['liste', 'A', 'A'],
    'refus dans une liste, sur la fiche rattachée' => ['liste', 'B', 'A'],
] as $nom => [$refus, $cible, $gardee]) {
    test("toutes les suites de gestes, {$nom} : aucun ancien numéro n'est contactable", function () use ($refus, $cible, $gardee) {
        posCollecter($this, 'a', POS_A);
        posCollecter($this, 'b', POS_B);
        posCollecter($this, 'a', POS_A_PROPOSE); // désaccord en attente sur A
        $ids = DB::table('commerciaux_collectes')->where('workspace_id', $this->espace)->pluck('id', 'url');
        [$a, $b] = [(string) $ids['https://exemple.test/a'], (string) $ids['https://exemple.test/b']];
        $portes = [$a => [POS_A], $b => [POS_B]]; // tous les numéros portés par chacune, dans l'ordre
        $bilan = [];
        posParcourir($this, [], $portes, [], $bilan, $refus, $cible, $gardee);
        expect($bilan)->toHaveCount(261); // témoin : toutes les parties, dans tous les ordres
        $trous = array_filter($bilan);
        expect($trous)->toBe([], count($trous) . ' suite(s) sur 261 perdent l\'opposition');
    });
}
