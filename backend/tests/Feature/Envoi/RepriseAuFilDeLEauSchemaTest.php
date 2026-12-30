<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * Garde de « reprise » d'une séquence de campagne (migration 2026_12_30_000907) : l'ancienne fonction et la nouvelle sont comparées sur TOUTES
 * les combinaisons statut de campagne x état de préparation x inscription. Données fictives, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

function rafMigration(): object
{
    return require database_path('migrations/2026_12_30_000907_envoi_reprise_au_fil_de_l_eau.php');
}

function rafEspace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Raf', 'slug' => 'raf-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $ws;
}

/** Campagne reliée, au statut et à l'état de préparation voulus (chemin légal). @return string sa séquence */
function rafSequence(string $ws, string $statut, ?string $preparation, bool $inscription, string $compteurs = '{}'): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'liste', 'reference' => 'r', 'libelle' => 'l']), 'nb_etapes' => 1, 'cree_par' => 'r']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $s, 'version' => ++$v]);
    }
    ['sequence' => $seq, 'version' => $v] = LienCampagneSequence::poser(DB::connection(), $ws, $id, $v, 1);
    if ($preparation !== null) {
        DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq]);
        DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->update(['compteurs' => $compteurs] + match ($preparation) {
            'terminee' => ['etat' => 'terminee', 'terminee_le' => now()],
            'bloquee' => ['etat' => 'bloquee', 'motif' => 'cible_introuvable'],
            default => [],
        });
    }
    if ($inscription) {
        rafInscrire($ws, $seq);
    }
    foreach (['programmee' => [], 'en_cours' => ['en_cours'], 'en_pause' => ['en_cours', 'en_pause'], 'terminee' => ['en_cours', 'terminee'], 'arretee' => ['en_cours', 'arretee']][$statut] as $s) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $s, 'version' => ++$v]);
    }

    return $seq;
}

function rafInscrire(string $ws, string $seq): void
{
    $n = random_int(1, 2_000_000_000);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $n, 'entreprise_id' => $n, 'empreinte_adresse' => hash('sha256', (string) $n), 'prochaine_echeance' => now()->addDay(),
        'version_figee' => json_encode(['fenetre' => ['debut' => 9, 'fin' => 17], 'etapes' => [['rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 's', 'corps' => 'c']]])]);
}

/** Vrai si la base accepte la reprise ; l'essai est toujours annulé. Un refus est un P0001, jamais une autre erreur. */
function rafAcceptee(string $ws, string $seq, bool $application = false): bool
{
    $acceptee = false;
    try {
        DB::transaction(function () use ($ws, $seq, $application, &$acceptee) {
            if ($application) {
                WorkspaceContext::set($ws);
                DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
            }
            DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $ws, 'sequence_id' => $seq, 'geste' => 'reprise', 'auteur' => 'r']);
            $acceptee = true;
            throw new RuntimeException('annule');
        });
    } catch (QueryException $e) {
        expect((string) $e->getCode())->toBe('P0001');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('annule');
    }

    return $acceptee;
}

function rafSource(): string
{
    return (string) DB::selectOne("SELECT pg_get_functiondef('public.envoi_sequences_gestes_reprise_campagne()'::regprocedure) AS d")->d;
}

test('reprise : la nouvelle garde n\'accepte en plus QUE « campagne en cours, préparation en cours, au moins une inscription »', function () {
    $ws = rafEspace();
    $cas = [];
    foreach (['programmee', 'en_cours', 'en_pause', 'terminee', 'arretee'] as $statut) {
        foreach ([null, 'en_cours', 'terminee', 'bloquee'] as $preparation) {
            foreach ([false, true] as $inscription) {
                $cas["{$statut} / " . ($preparation ?? 'absente') . ' / ' . ($inscription ? 'inscrit' : 'personne')] = rafSequence($ws, $statut, $preparation, $inscription);
            }
        }
    }
    $jouer = fn (bool $app): array => array_keys(array_filter($cas, fn (string $seq): bool => rafAcceptee($ws, $seq, $app)));

    rafMigration()->down();
    $anciennes = $jouer(false);
    rafMigration()->up();
    expect($anciennes)->toBe(['en_cours / terminee / personne', 'en_cours / terminee / inscrit']);
    foreach ([false, true] as $app) {
        expect($jouer($app))->toBe(['en_cours / en_cours / inscrit', ...$anciennes]);
    }
});

test('reprise : l\'inscription compte pour SA séquence et SON espace ; un compteur seul ne suffit pas, un compteur remis à zéro ne bloque pas', function () {
    $ws = rafEspace();
    $autre = rafEspace();
    rafSequence($ws, 'en_cours', 'en_cours', true);      // une autre campagne du même espace a des inscrits
    rafSequence($autre, 'en_cours', 'en_cours', true);   // une campagne d'un autre espace aussi
    $vide = rafSequence($ws, 'en_cours', 'en_cours', false, '{"inscrits": 5}');
    $recomptee = rafSequence($ws, 'en_cours', 'en_cours', true, '{"passage": 1, "inscrits": 0}');
    foreach ([false, true] as $app) {
        expect(rafAcceptee($ws, $vide, $app))->toBeFalse()->and(rafAcceptee($ws, $recomptee, $app))->toBeTrue()
            ->and(rafAcceptee($autre, $recomptee, $app))->toBeFalse();   // séquence d'un autre espace
    }
});

test('reprise : le retour arrière remet exactement la fonction de 2026_12_04_000030, et l\'aller se rejoue', function () {
    $nouvelle = rafSource();
    rafMigration()->down();
    $retour = rafSource();
    (require database_path('migrations/2026_12_04_000030_envoi_campagnes_lien_sequence.php'))->up();   // rejouable : repose la fonction d'origine
    expect($retour)->toBe(rafSource())->not->toBe($nouvelle);
    rafMigration()->up();
    rafMigration()->up();
    expect(rafSource())->toBe($nouvelle);
});
