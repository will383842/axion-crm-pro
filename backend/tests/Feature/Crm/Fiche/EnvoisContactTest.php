<?php

/**
 * Lot 3 F2 — envois et réponses d'un contact (service sans route).
 * Données fictives (example.test). Les lectures passent par le rôle applicatif (RLS) : le propriétaire est SUPERUSER.
 */

use App\Crm\Fiche\EnvoisContact;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Lit comme le fait l'application : rôle non propriétaire, espace posé. */
function f2ecLire(string $ws, string $personKey): array
{
    WorkspaceContext::set($ws);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return app(EnvoisContact::class)->pour($ws, $personKey);
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Un contact (clé de personne `$cle`) et son entreprise. @return array{0: int, 1: int} [contact, entreprise] */
function f2ecContact(string $ws, string $cle): array
{
    $entreprise = F::fiche($ws, 'ZZ Entreprise ' . Str::random(4));
    $contact = F::contact($ws, $entreprise, 'Zoe', 'Martin', ['person_key' => $cle]);

    return [$contact, $entreprise];
}

function f2ecSequence(string $ws): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Sequence ZZ']);

    return $id;
}

/** @param  array<string, mixed>  $attrs */
function f2ecInscription(string $ws, string $sequence, int $contact, int $entreprise, array $attrs = []): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(array_merge([
        'id' => $id, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte(Str::random(12) . '@societe-a.example.test'),
        'statut' => 'active', 'prochaine_echeance' => now(), 'version_figee' => json_encode(['etapes' => [1]]),
    ], $attrs));

    return $id;
}

/** Une injection du registre local (celle que l'événement et le message citent). */
function f2ecInjection(string $ws): string
{
    return (string) DB::table('envoi_injections_locales')->insertGetId(
        ['workspace_id' => $ws, 'cle_idempotence' => 'zz-f2ec-' . Str::uuid(), 'adaptateur' => 'faux'],
        'id_injection',
    );
}

function f2ecMessage(string $ws, string $inscription, int $etape, string $statut, ?string $injection = null): void
{
    DB::table('envoi_messages')->insert([
        'workspace_id' => $ws, 'inscription_id' => $inscription, 'etape' => $etape, 'statut' => $statut,
        'message_id' => '<' . Str::uuid() . '@example.test>', 'id_injection' => $injection,
        'refus' => $statut === 'refuse' ? 'zz' : null,
    ]);
}

/** Événement + réponse chiffrée ; `$injection` pose l'id d'injection de l'événement. Rend [reponse, evenement]. */
function f2ecReponse(string $ws, ?string $injection, string $classement = 'interesse'): array
{
    $evenement = DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine',
        'statut' => $injection === null ? 'a_rattacher' : 'rattache', 'id_injection' => $injection,
        'empreinte_expediteur' => ListeSuppression::empreinte('zoe.martin@societe-a.example.test'), 'recu_le' => now(),
    ]);
    $reponse = DB::table('envoi_reponses')->insertGetId([
        'workspace_id' => $ws, 'evenement_id' => $evenement, 'objet_chiffre' => Crypt::encryptString('Objet secret'),
        'extrait_chiffre' => Crypt::encryptString('Texte secret'), 'expediteur_chiffre' => Crypt::encryptString('zoe.martin@societe-a.example.test'),
        'empreinte_expediteur' => ListeSuppression::empreinte('zoe.martin@societe-a.example.test'),
        'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString(),
    ]);
    f2ecGeste($ws, $reponse, 'classement', $classement, 'classificateur');

    return [(int) $reponse, (int) $evenement];
}

function f2ecGeste(string $ws, int $reponse, string $geste, string $classement, string $auteur, ?int $contact = null): void
{
    DB::table('envoi_reponses_classements')->insert([
        'workspace_id' => $ws, 'reponse_id' => $reponse, 'geste' => $geste, 'classement' => $classement, 'auteur' => $auteur, 'confiance' => 90, 'contact_id' => $contact,
    ]);
}

beforeEach(function () {
    $this->ws = F::espace('zz-f2ec-a');
    $this->autre = F::espace('zz-f2ec-b');
    $this->cle = hash('sha256', 'zz-f2ec-' . Str::random(8));
    [$this->contact, $this->entreprise] = f2ecContact($this->ws, $this->cle);
    $this->sequence = f2ecSequence($this->ws);
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

test('F2 envoye devient parti, refuse reste refuse, reserve est en file', function () {
    $ins = f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise);
    f2ecMessage($this->ws, $ins, 1, 'envoye');
    f2ecMessage($this->ws, $ins, 2, 'refuse');
    f2ecMessage($this->ws, $ins, 3, 'reserve');
    $etats = array_column(f2ecLire($this->ws, $this->cle)['envois'], 'etat', 'etape');
    expect($etats)->toBe([1 => 'parti', 2 => 'refuse', 3 => 'en_file']);
});

test('F2 inscription arretee sans message : annule ; inscription active sans message : en file', function () {
    $seq2 = f2ecSequence($this->ws);
    f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise, ['statut' => 'arretee', 'motif_arret' => 'zz', 'arretee_le' => now()]);
    f2ecInscription($this->ws, $seq2, $this->contact, $this->entreprise);
    $etats = array_column(f2ecLire($this->ws, $this->cle)['envois'], 'etat');
    sort($etats);
    expect($etats)->toBe(['annule', 'en_file']);
});

test('F2 reponse rattachee par id_injection de l evenement', function () {
    $inj = f2ecInjection($this->ws);
    $ins = f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise);
    f2ecMessage($this->ws, $ins, 1, 'envoye', $inj);
    [$rep] = f2ecReponse($this->ws, $inj);
    $r = f2ecLire($this->ws, $this->cle)['reponses'];
    expect($r)->toHaveCount(1)->and($r[0]['id'])->toBe($rep)->and($r[0]['classement'])->toBe('interesse');
});

test('F2 reponse rattachee par envoi_rattachements quand l evenement n a pas d id_injection', function () {
    $inj = f2ecInjection($this->ws);
    $ins = f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise);
    f2ecMessage($this->ws, $ins, 1, 'envoye', $inj);
    [$rep, $evt] = f2ecReponse($this->ws, null);
    DB::table('envoi_rattachements')->insert(['workspace_id' => $this->ws, 'evenement_id' => $evt, 'id_injection' => $inj,
        'empreinte_destinataire' => str_repeat('a', 64), 'decide_par' => 'humain']);
    expect(array_column(f2ecLire($this->ws, $this->cle)['reponses'], 'id'))->toBe([$rep]);
});

test('F2 reponse rattachee par le geste fiche', function () {
    [$rep] = f2ecReponse($this->ws, null);
    f2ecGeste($this->ws, $rep, 'fiche', 'interesse', 'humain', $this->contact);
    expect(array_column(f2ecLire($this->ws, $this->cle)['reponses'], 'id'))->toBe([$rep]);
});

test('F2 classee interesse puis annulation : le classement precedent revient', function () {
    $inj = f2ecInjection($this->ws);
    $ins = f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise);
    f2ecMessage($this->ws, $ins, 1, 'envoye', $inj);
    [$rep] = f2ecReponse($this->ws, $inj, 'question');
    f2ecGeste($this->ws, $rep, 'classement', 'interesse', 'humain');
    expect(f2ecLire($this->ws, $this->cle)['reponses'][0]['classement'])->toBe('interesse');
    f2ecGeste($this->ws, $rep, 'annulation', 'interesse', 'humain');
    expect(f2ecLire($this->ws, $this->cle)['reponses'][0]['classement'])->toBe('question');
});

test('F2 inscription population personnes retrouvee par person_key', function () {
    $personne = DB::table('personnes')->insertGetId([
        'workspace_id' => $this->ws, 'person_key' => $this->cle . 'p', 'premiere_source' => 'zz', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b',
    ]);
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => 'envoi.population_personnes', 'valeur' => 'true', 'auteur' => 'test']);
    $ins = f2ecInscription($this->ws, $this->sequence, 0, 0, ['population' => 'personnes', 'personne_id' => $personne, 'contact_id' => null, 'entreprise_id' => null]);
    f2ecMessage($this->ws, $ins, 1, 'envoye');
    expect(f2ecLire($this->ws, $this->cle . 'p')['envois'])->toHaveCount(1);
});

test('F2 deux contacts du meme person_key (deux entreprises) sont agreges', function () {
    [$c2, $e2] = f2ecContact($this->ws, $this->cle);
    f2ecMessage($this->ws, f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise), 1, 'envoye');
    f2ecMessage($this->ws, f2ecInscription($this->ws, $this->sequence, $c2, $e2), 1, 'refuse');
    $etats = array_column(f2ecLire($this->ws, $this->cle)['envois'], 'etat');
    sort($etats);
    expect($etats)->toBe(['parti', 'refuse']);
});

test('F2 la reponse d un autre espace reste invisible', function () {
    [$cb, $eb] = f2ecContact($this->autre, $this->cle); // même person_key dans un autre espace
    $injB = f2ecInjection($this->autre);
    f2ecMessage($this->autre, f2ecInscription($this->autre, f2ecSequence($this->autre), $cb, $eb), 1, 'envoye', $injB);
    f2ecReponse($this->autre, $injB);
    expect(f2ecLire($this->ws, $this->cle))->toBe(['envois' => [], 'reponses' => []]);
    $b = f2ecLire($this->autre, $this->cle);
    expect($b['envois'])->toHaveCount(1)->and($b['reponses'])->toHaveCount(1);
});

test('F2 aucun champ chiffre ni texte en sortie', function () {
    $inj = f2ecInjection($this->ws);
    f2ecMessage($this->ws, f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise), 1, 'envoye', $inj);
    f2ecReponse($this->ws, $inj);
    $json = json_encode(f2ecLire($this->ws, $this->cle));
    expect($json)->not->toContain('chiffre')->and($json)->not->toContain('secret')->and($json)->not->toContain('@')->and($json)->not->toContain('eyJ');
});

test('F2 le repli generique est marque dernier_recours', function () {
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'test']);
    $ins = f2ecInscription($this->ws, $this->sequence, $this->contact, $this->entreprise, ['repli_generique' => true]);
    f2ecMessage($this->ws, $ins, 1, 'envoye');
    $autre = f2ecInscription($this->ws, f2ecSequence($this->ws), $this->contact, $this->entreprise);
    f2ecMessage($this->ws, $autre, 1, 'envoye');
    $drapeaux = array_column(f2ecLire($this->ws, $this->cle)['envois'], 'dernier_recours');
    sort($drapeaux);
    expect($drapeaux)->toBe([false, true]);
});
