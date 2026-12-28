<?php

/**
 * Plusieurs contacts d'une même entreprise nouvelle attendent ensemble : dès que l'un est validé, l'autre doit pouvoir être validé sur l'entreprise
 * créée entre-temps, après une comparaison refaite et MONTRÉE. Reçus par la vraie réception, décidés par l'API. Données fictives.
 *
 * Et « Transmis par » : l'écran sait si l'apporteur est connu du CRM et sous quel état, jamais sa référence.
 */

use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Conformite\RegistreOppositionManuel;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const SECONDE = '/api/v1/crm/reseau/a-valider';

beforeEach(function (): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = B::espace();
    $this->actingAs(B::compte($this->ws));
});

/** Reçoit un contact par la vraie réception et rend le numéro de sa ligne. */
function secondeRecevoir(string $ws, array $personne = [], array $entreprise = []): int
{
    $event = (string) Str::uuid();
    B::dans($ws, fn () => expect(app(ReseauEnrichissementIngest::class)->recevoir($ws, [
        'event_id' => $event, 'subject_ref' => 'site:transmission:' . Str::uuid(), 'apporteur_ref' => B::APPORTEUR, 'carnet_ref' => 'site:carnet-interlocuteur:' . Str::uuid(),
        'sequence' => 1768903200000, 'information_art14' => ['version' => 'information-article-14/v5'],
        'entreprise' => $entreprise + ['siren' => B::SIREN, 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => null, 'est_media' => false],
        'personne' => $personne + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Directrice', 'email' => 'jeanne@exemple.test', 'telephone' => null],
    ]))->toBe('queued'));

    return (int) B::lire($ws, 'reseau_enrichissements', ['event_id' => $event])->id;
}

/** @return array<string, mixed> */
function secondeDetail(TestCase $t, int $id): array
{
    return $t->getJson(SECONDE . "/{$id}")->assertOk()->json('data');
}

/** @param array<string, mixed> $corps */
function secondeValider(TestCase $t, int $id, string $empreinte, array $corps = []): TestResponse
{
    return $t->postJson(SECONDE . "/{$id}/valider", $corps + ['action' => 'creer', 'empreinte' => $empreinte]);
}

/** @return array{0: int, 1: int} entreprises, personnes */
function secondeComptes(string $ws): array
{
    return B::dans($ws, fn (): array => [DB::table('companies')->count(), DB::table('contacts')->count()]);
}

const COLLEGUE = ['prenom' => 'Paul', 'nom' => 'Modele', 'email' => 'paul@exemple.test'];

it('rejeu complet : deux personnes de la même entreprise nouvelle, la seconde se rattache à la fiche créée entre-temps', function (bool $sousRls): void {
    [$un, $deux] = [secondeRecevoir($this->ws), secondeRecevoir($this->ws, COLLEGUE)];
    $parcours = function () use ($un, $deux): void {
        $affichee = secondeDetail($this, $deux); // ouverte AVANT la première validation
        expect([$affichee['action_proposee'], $affichee['entreprises_candidates']])->toBe(['creer', []]);
        $enFile = B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux]);
        secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
        expect(B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux]))->toEqual($enFile); // valider l'une n'écrit rien sur l'autre

        // Le clic sur l'ancien affichage n'écrit rien : la personne doit voir la nouvelle comparaison.
        secondeValider($this, $deux, $affichee['empreinte'])->assertStatus(409)->assertJsonPath('erreur', 'situation_changee');
        expect(secondeComptes($this->ws))->toBe([1, 1]);

        // La liste ne dit plus « Nouvelle fiche », et le détail propose la fiche créée.
        $ligne = collect($this->getJson(SECONDE)->assertOk()->json('data'))->firstWhere('id', $deux);
        expect([$ligne['action_proposee'], $ligne['candidats']])->toBe(['mettre_a_jour', 1]);
        $d = secondeDetail($this, $deux);
        expect($d['action_proposee'])->toBe('mettre_a_jour')->and($d['entreprises_candidates'])->toHaveCount(1)
            ->and($d['entreprises_candidates'][0]['motif'])->toBe('meme_siren')->and($d['personnes_candidates'])->toBe([]);
        $cible = $d['entreprises_candidates'][0]['id'];
        secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $cible])->assertOk();
        expect(secondeComptes($this->ws))->toBe([1, 2])
            ->and((int) B::lire($this->ws, 'contacts', ['last_name' => 'Modele'])->company_id)->toBe($cible);
    };
    $sousRls ? B::sousRls($parcours) : $parcours();
})->with(['compte propriétaire de la base' => [false], 'rôle applicatif (RLS)' => [true]]);

it('même personne transmise deux fois : sa fiche est proposée et mise à jour, jamais une seconde', function (): void {
    [$un, $deux] = [secondeRecevoir($this->ws), secondeRecevoir($this->ws, ['telephone' => '0600000000'])];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    $d = secondeDetail($this, $deux);
    expect(array_column($d['personnes_candidates'], 'motif'))->toBe(['meme_email']);
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'mettre_a_jour', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id'], 'cible_contact_id' => $d['personnes_candidates'][0]['id']])->assertOk();
    expect(secondeComptes($this->ws))->toBe([1, 1])->and(B::lire($this->ws, 'contacts', ['last_name' => 'Exemple'])->phone)->toBe('0600000000');
});

it('une ressemblance (même numéro, nom proche) ne confond jamais deux personnes : c\'est à l\'humain de choisir', function (array $autre): void {
    $premiere = ['telephone' => '0100000000'];
    [$un, $deux] = [secondeRecevoir($this->ws, $premiere), secondeRecevoir($this->ws, $autre)];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    $avant = B::lire($this->ws, 'contacts', ['last_name' => 'Exemple']);
    $d = secondeDetail($this, $deux);
    expect([$d['statut'], $d['action_proposee']])->toBe(['a_arbitrer', 'a_arbitrer'])->and($d['personnes_candidates'])->toHaveCount(1);
    // Sans désigner personne : jamais la seule ressemblance d'office.
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'mettre_a_jour', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']])->assertStatus(422)->assertJsonPath('erreur', 'arbitrage_requis');
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']])->assertOk();
    expect(secondeComptes($this->ws))->toBe([1, 2])->and(B::lire($this->ws, 'contacts', ['id' => $avant->id]))->toEqual($avant);
})->with(['même standard' => [COLLEGUE + ['telephone' => '0100000000']], 'nom proche' => [['prenom' => 'Jeannee', 'email' => 'jeannee@exemple.test']]]);

it('une adresse partagée par deux noms : à vous de choisir, et l\'autre personne n\'est jamais écrite sur la fiche de la première', function (): void {
    [$un, $deux] = [secondeRecevoir($this->ws), secondeRecevoir($this->ws, ['email' => 'jeanne@exemple.test'] + COLLEGUE)];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    $avant = B::lire($this->ws, 'contacts', ['last_name' => 'Exemple']);
    $d = secondeDetail($this, $deux);
    expect($d['action_proposee'])->toBe('a_arbitrer')->and(array_column($d['personnes_candidates'], 'motif'))->toBe(['meme_email']);
    $corps = ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']];
    secondeValider($this, $deux, $d['empreinte'], $corps)->assertStatus(409)->assertJsonPath('erreur', 'doublon_certain');
    secondeValider($this, $deux, $d['empreinte'], $corps + ['valeurs_modifiees' => ['personne' => ['email' => null]]])->assertOk(); // sans l'adresse partagée
    expect(secondeComptes($this->ws))->toBe([1, 2])->and(B::lire($this->ws, 'contacts', ['id' => $avant->id]))->toEqual($avant);
});

it('un simple nom ne rattache jamais seul : la fiche est montrée, rien ne part sans choix', function (): void {
    [$un, $deux] = [secondeRecevoir($this->ws), secondeRecevoir($this->ws, COLLEGUE, ['siren' => null])];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    $d = secondeDetail($this, $deux);
    expect($d['action_proposee'])->toBe('a_arbitrer')->and(array_column($d['entreprises_candidates'], 'motif'))->toBe(['nom_ville_fort']);
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'mettre_a_jour'])->assertStatus(422)->assertJsonPath('erreur', 'arbitrage_requis');
    expect(secondeComptes($this->ws))->toBe([1, 1]);
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']])->assertOk();
    expect(secondeComptes($this->ws))->toBe([1, 2]);
});

it('une opposition arrivée entre-temps bloque la seconde : personne, entreprise, ou fiche créée entre-temps', function (string $qui): void {
    [$un, $deux] = [secondeRecevoir($this->ws), secondeRecevoir($this->ws, $qui === 'fiche' ? ['email' => 'jeanne.autre@exemple.test'] : COLLEGUE)];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    $d = secondeDetail($this, $deux);
    match ($qui) {
        'entreprise' => B::dans($this->ws, fn () => app(RegistreOppositionManuel::class)->inscrire($this->ws, 'organisation', B::SIREN, 'test', 'test')),
        // La même personne, sous une autre adresse : c'est sa fiche, créée par la première validation, qui porte le refus.
        default => DB::table('opt_out')->insert(['email_hash' => hash('sha256', $qui === 'fiche' ? 'jeanne@exemple.test' : COLLEGUE['email']), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']),
    };
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']])->assertStatus(409)->assertJsonPath('erreur', 'opposee');
    expect(secondeComptes($this->ws))->toBe([1, 1])->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux])->charge)->not->toContain('exemple.test');
})->with(['personne', 'entreprise', 'fiche']);

it('le refus d\'une collègue ne vaut que pour elle : même standard ou nom proche, l\'autre contact reste entier et se rattache', function (array $autre): void {
    [$un, $deux] = [secondeRecevoir($this->ws, ['telephone' => '0100000000']), secondeRecevoir($this->ws, $autre)];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    $d = secondeDetail($this, $deux);
    expect($d['personnes_candidates'])->toHaveCount(1);
    $charge = B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux])->charge;
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']])->assertOk();
    $ligne = B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux]);
    // Gardée avec la décision, la collègue ferait écarter la prochaine transmission de ce carnet.
    expect($ligne->charge)->toBe($charge)->and(array_column(json_decode($ligne->candidats, true), 'entite'))->toBe(['entreprise'])->and(secondeComptes($this->ws))->toBe([1, 2]);
})->with(['même standard' => [COLLEGUE + ['telephone' => '0100000000']], 'nom proche' => [['prenom' => 'Jeannee', 'email' => 'jeannee@exemple.test']]]);

it('une personne effacée à sa demande n\'est jamais recréée sous un nom proche : la ligne est écartée, sans être vidée', function (array $standard): void {
    [$un, $deux] = [secondeRecevoir($this->ws, $standard), secondeRecevoir($this->ws, ['prenom' => 'Jeannee', 'email' => 'jeannee@exemple.test'] + $standard)];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    B::dans($this->ws, fn () => DB::table('contacts')->where('last_name', 'Exemple')->update(['deleted_at' => now(), 'metadata' => json_encode(['motif' => MiseAEcart::MOTIF_EFFACEMENT])]));
    $d = secondeDetail($this, $deux);
    expect($d['personnes_candidates'])->toBe([]); // effacée, elle ne se montre plus
    $charge = B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux])->charge;
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']])->assertStatus(409)->assertJsonPath('erreur', 'opposee');
    $ligne = B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux]);
    expect([$ligne->statut, $ligne->charge])->toBe(['opposee', $charge])->and(secondeComptes($this->ws))->toBe([1, 1]);
})->with(['aucun numéro commun' => [[]], 'même standard' => [['telephone' => '0100000000']]]);

it('un vrai refus l\'emporte toujours : le sien, celui du numéro partagé, ou celui de la fiche que l\'humain désigne comme elle', function (string $refus): void {
    [$un, $deux] = [secondeRecevoir($this->ws, ['telephone' => '0100000000']), secondeRecevoir($this->ws, COLLEGUE + ['telephone' => '0100000000'])];
    secondeValider($this, $un, secondeDetail($this, $un)['empreinte'])->assertOk();
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'reason' => 'test'] + match ($refus) {
        'le sien' => ['email_hash' => hash('sha256', COLLEGUE['email'])],
        'le numéro' => ['phone' => '01 00 00 00 00'],
        default => ['email_hash' => hash('sha256', 'jeanne@exemple.test')],
    });
    $d = secondeDetail($this, $deux);
    $designee = $refus === 'la fiche désignée' ? ['cible_contact_id' => $d['personnes_candidates'][0]['id']] : [];
    secondeValider($this, $deux, $d['empreinte'], ['action' => 'rattacher', 'cible_entreprise_id' => $d['entreprises_candidates'][0]['id']] + $designee)->assertStatus(409)->assertJsonPath('erreur', 'opposee');
    expect(secondeComptes($this->ws))->toBe([1, 1])->and(B::lire($this->ws, 'reseau_enrichissements', ['id' => $deux])->charge)->not->toContain('exemple.test');
})->with(['le sien', 'le numéro', 'la fiche désignée']);

it('la liste retrouve les entreprises par l\'index du SIREN, sous le rôle applicatif : jamais toute la table', function (): void {
    secondeRecevoir($this->ws);
    B::fiche($this->ws);
    // Table presque vide : le plan dépendrait des statistiques du moment. On ne garde (le temps de la transaction) que les index du SIREN et du SIRET.
    foreach (DB::select("SELECT i.indexrelid::regclass::text AS nom FROM pg_index i WHERE i.indrelid = 'companies'::regclass
        AND i.indexrelid <> 'idx_companies_siret_sans_siren'::regclass AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid)") as $index) {
        DB::statement('DROP INDEX ' . $index->nom);
    }
    $jouees = [];
    DB::listen(function (QueryExecuted $q) use (&$jouees): void {
        $jouees[] = $q;
    });
    B::sousRls(function () use (&$jouees): void {
        $this->getJson(SECONDE)->assertOk()->assertJsonPath('data.0.candidats', 1);
        $lue = collect($jouees)->first(fn (QueryExecuted $q): bool => str_contains($q->sql, 'from "companies"') && str_contains($q->sql, '"siren" in'));
        expect($lue)->not->toBeNull();
        B::dans($this->ws, function () use ($lue): void {
            DB::statement('SET LOCAL enable_seqscan = off'); // s'il ne prend pas l'index alors, c'est qu'il ne le peut pas
            $plan = implode("\n", array_map(fn (stdClass $l): string => (string) array_values((array) $l)[0], DB::select('EXPLAIN ' . $lue->sql, $lue->bindings)));
            expect($plan)->toMatch('/Index Cond:.*siren/');
        });
    });
});

it('entreprise arrivée par un autre chemin : la comparaison refaite la montre, et lire n\'écrit rien', function (): void {
    $enr = secondeRecevoir($this->ws);
    $id = B::fiche($this->ws);
    $avant = B::photo($this->ws);
    expect(array_column(secondeDetail($this, $enr)['entreprises_candidates'], 'id'))->toBe([$id]);
    $this->postJson(SECONDE . "/{$enr}/coordonnees", ['cible_entreprise_id' => $id])->assertOk();
    expect(B::photo($this->ws))->toBe($avant);
});

it('« Transmis par » : l\'état de l\'apporteur au CRM et le lien vers sa fiche, jamais sa référence', function (?string $statut): void {
    $enr = secondeRecevoir($this->ws);
    $attendu = null;
    if ($statut !== null) {
        $reseau = B::apporteur();
        B::dans($reseau, fn () => DB::table('reseau_apporteurs')->where('reference_externe', B::APPORTEUR)->update(['statut' => $statut]));
        $attendu = ['id' => B::lire($reseau, 'reseau_apporteurs', ['reference_externe' => B::APPORTEUR])->id, 'statut' => $statut, 'etape' => null];
    }
    B::sousRls(function () use ($enr, $attendu): void {
        $r = $this->getJson(SECONDE . "/{$enr}")->assertOk();
        expect($r->json('data'))->toHaveKey('apporteur')->and($r->json('data.apporteur'))->toBe($attendu)->and($r->getContent())->not->toContain('site:apporteur');
    });
})->with(['actif', 'suspendu', 'termine', 'en_attente', 'inconnu du CRM' => [null]]);
