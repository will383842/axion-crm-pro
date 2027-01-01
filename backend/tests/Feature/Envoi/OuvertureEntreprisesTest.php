<?php

/**
 * Ouvrir le type « entreprises » : une commande sur le serveur, une confirmation écrite, datée et nommée, et une liste d'apporteurs vraiment
 * appliquée à la sélection. Données fictives (`*.example.test`), aucun envoi.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\Segments;
use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi', 'rgpd');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 09:00:00', 'UTC'));
    $this->ws = AuteurRegistre::espace('zz-oue');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    WorkspaceContext::set($this->ws);
});

afterEach(function () {
    WorkspaceContext::clear();
    Carbon::setTestNow();
});

/** @param  list<string>  $adresses */
function oueApporteur(object $t, array $adresses): void
{
    DB::table('reseau_apporteurs')->insert(['id' => $id = (string) Str::uuid(), 'workspace_id' => $t->reseau, 'reference_externe' => 'oue-ref-' . substr($id, 0, 12),
        'type' => 'societe', 'statut' => 'actif', 'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']);
}

/**
 * Une entreprise ordinaire et ses personnes ; la création OUVRE le type (`EntreprisesOrdinaires`).
 *
 * @param  list<string>  $emails
 * @param  array<string, mixed>  $plus
 * @return array{0: int, 1: list<int>} entreprise, contacts
 */
function oueFiche(object $t, array $emails, array $plus = [], ?string $tag = null): array
{
    $le = now()->subDays(3);
    $e = F::fiche($t->ws, 'ZZ Entreprise', O::fiche($t->ws, $plus + ['country_code' => 'FR', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'first_info_at' => $le]));
    if ($tag !== null) {
        F::lier($t->ws, $e, F::tag($t->ws, $tag));
    }
    $contacts = array_map(static fn (string $email): int => (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $e,
        'last_name' => 'Fictif-' . Str::random(6), 'email' => $email, 'email_status' => 'valid', 'created_at' => $le, 'first_info_at' => $le]), $emails);

    return [$e, $contacts];
}

/** @param  list<int>  $entreprises  @return array{0: string, 1: string} campagne, liste */
function oueCampagne(object $t, array $entreprises): array
{
    $liste = (string) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['company_id' => $e, 'contact_id' => null, 'workspace_id' => $t->ws, 'liste_id' => $liste, 'origine' => 'coche']);
    }

    return [app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'test'), $liste];
}

/** @param  list<int>  $entreprises */
function oueLot(object $t, array $entreprises): LotDestinataires
{
    return (new SelectionDestinataires)->lot($t->ws, oueCampagne($t, $entreprises)[0], 'entreprises');
}

/** @return list<int> */
function oueRetenues(LotDestinataires $lot): array
{
    return array_map(static fn ($d): int => (int) $d->entrepriseId, $lot->destinataires);
}

/**
 * @param  array<string, string|null>  $options  null retire l'option
 * @return array{0: int, 1: string}
 */
function oueCommande(object $t, array $options = [], string $action = 'ouvrir'): array
{
    $options += ['--auteur' => 'Responsable Fictif', '--motif' => 'Ouverture décidée pour les essais', '--confirmation' => 'la liste des apporteurs est complète',
        '--confirmee-par' => 'Personne Fictive du site', '--confirmee-le' => '2026-11-15'];

    return [Artisan::call('envoi:segment-entreprises', ['workspace' => $t->ws, 'action' => $action] + array_filter($options, static fn (?string $v): bool => $v !== null)), Artisan::output()];
}

function oueOuvert(object $t): bool
{
    return FonctionsEspace::ouverte($t->ws, 'segment.' . Segments::ENTREPRISES);
}

/** @return list<object> */
function oueJournal(object $t): array
{
    return DB::table('envoi_journal_commandes')->where('workspace_id', $t->ws)->where('commande', 'like', 'segment_entreprises%')->orderBy('id')->get()->all();
}

test('ouverture : confirmation écrite, datée et nommée, liste protégée : le type s’ouvre et le journal garde la confirmation', function () {
    oueApporteur($this, ['apporteur@oue.example.test']);

    [$code] = oueCommande($this);

    $journal = oueJournal($this);
    expect($code)->toBe(0)->and(oueOuvert($this))->toBeTrue()->and($journal)->toHaveCount(1)
        ->and($journal[0]->commande)->toBe('segment_entreprises_ouvrir')->and($journal[0]->auteur)->toBe('Responsable Fictif')
        ->and(json_decode((string) $journal[0]->details, true))->toEqual(['motif' => 'Ouverture décidée pour les essais', 'confirmation' => 'la liste des apporteurs est complète',
            'confirmee_par' => 'Personne Fictive du site', 'confirmee_le' => '2026-11-15', 'apporteurs' => 1]);
});

test('ouverture refusée, raison dite, rien d’écrit', function (array $options, string $raison) {
    oueApporteur($this, ['apporteur@oue.example.test']);

    [$code, $sortie] = oueCommande($this, $options);

    expect($code)->toBe(1)->and($sortie)->toContain($raison)->toContain('Rien n’est changé.')
        ->and(oueOuvert($this))->toBeFalse()->and(oueJournal($this))->toBe([]);
})->with([
    'sans confirmation' => [['--confirmation' => null], '--confirmation="la liste des apporteurs est complète"'],
    'confirmation abrégée' => [['--confirmation' => 'oui'], '--confirmation="la liste des apporteurs est complète"'],
    'sans nom' => [['--confirmee-par' => null], '--confirmee-par'],
    'nom qui est une adresse' => [['--confirmee-par' => 'personne@site.example.test'], '--confirmee-par'],
    'sans date' => [['--confirmee-le' => null], '--confirmee-le'],
    'date impossible' => [['--confirmee-le' => '2026-02-30'], '--confirmee-le'],
    'date à venir' => [['--confirmee-le' => '2026-11-17'], '--confirmee-le'],
    'date trop ancienne' => [['--confirmee-le' => '2026-10-16'], '--confirmee-le'],
    'sans auteur' => [['--auteur' => null], '--auteur'],
    'sans motif' => [['--motif' => null], '--motif'],
]);

test('ouverture refusée : liste jamais reçue, ou un apporteur sans adresse connue', function () {
    expect(oueCommande($this))->sequence(fn ($c) => $c->toBe(1), fn ($s) => $s->toContain('aucun apporteur'));

    oueApporteur($this, ['apporteur@oue.example.test']);
    oueApporteur($this, []);
    expect(oueCommande($this))->sequence(fn ($c) => $c->toBe(1), fn ($s) => $s->toContain('1 apporteur sans adresse connue'))
        ->and(oueOuvert($this))->toBeFalse()->and(oueJournal($this))->toBe([]);
});

test('fermeture à tout moment, sans aucune confirmation, même si la liste n’est plus complète', function () {
    oueApporteur($this, ['apporteur@oue.example.test']);
    oueCommande($this);
    oueApporteur($this, []);

    [$code] = oueCommande($this, ['--confirmation' => null, '--confirmee-par' => null, '--confirmee-le' => null], 'fermer');

    expect($code)->toBe(0)->and(oueOuvert($this))->toBeFalse()
        ->and(array_column(oueJournal($this), 'commande'))->toBe(['segment_entreprises_ouvrir', 'segment_entreprises_fermer']);
});

test('par adresse : l’apporteur n’est jamais inscrit', function () {
    [$sien] = oueFiche($this, ['jean.sien@sien.example.test']);
    [$libre] = oueFiche($this, ['lea.libre@libre.example.test']);
    oueApporteur($this, ['jean.sien@sien.example.test']);

    $lot = oueLot($this, [$sien, $libre]);

    expect(oueRetenues($lot))->toBe([$libre])->and($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(1);
});

test('par SIREN : personne de l’entreprise d’un apporteur, même si son adresse à lui n’est pas professionnelle ; la liste du site vaut aussi', function () {
    [$sienne, $c] = oueFiche($this, ['collegue@sienne.example.test', 'zz.apporteur.fictif@gmail.com']);
    [$corbeille] = oueFiche($this, ['autre@corbeille.example.test', 'parti@ailleurs.example.test']);
    DB::table('contacts')->where('email', 'parti@ailleurs.example.test')->update(['deleted_at' => now()]);
    $siren = O::siren();
    [$listee] = oueFiche($this, ['paul.liste@listee.example.test'], ['siren' => $siren]);
    [$libre, $l] = oueFiche($this, ['lea.libre@libre.example.test']);
    oueApporteur($this, ['zz.apporteur.fictif@gmail.com', 'parti@ailleurs.example.test']);
    NePasDemarcher::recevoir($this->ws, [['siren' => $siren, 'siret' => null, 'fin_le' => null]]);

    $lot = oueLot($this, [$sienne, $corbeille, $listee, $libre]);

    expect(oueRetenues($lot))->toBe([$libre])->and($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(2)->and($lot->compteurs['ne_pas_demarcher'])->toBe(1)
        // Le départ juge comme la sélection : la fiche ne relève plus d'aucun type.
        ->and((new LecteurFicheDb)->lire($this->ws, $c[0])?->segment)->toBeNull()
        ->and((new LecteurFicheDb)->lire($this->ws, $l[0])?->segment)->toBe(Segments::ENTREPRISES);
});

test('par domaine : une autre fiche au domaine professionnel de l’apporteur ; un domaine grand public ne relie personne', function (string $adresse) {
    [$sienne, $c] = oueFiche($this, ['collegue@Domaine-Sien.example.test']);
    [$libre] = oueFiche($this, ['lea.libre@libre.example.test']);
    // L'apporteur est connu sur une AUTRE fiche, ou seulement par l'adresse générale de son domaine, absente du CRM.
    oueFiche($this, $adresse === 'contact@domaine-sien.example.test' ? [] : [$adresse]);
    oueFiche($this, ['zz.apporteur.fictif@gmail.com']);
    oueApporteur($this, [$adresse, 'zz.apporteur.fictif@gmail.com']);

    $lot = oueLot($this, [$sienne, $libre]);

    expect(oueRetenues($lot))->toBe([$libre])->and($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(1)
        ->and((new LecteurFicheDb)->lire($this->ws, $c[0])?->segment)->toBeNull();
})->with(['patron@domaine-sien.example.test', 'contact@domaine-sien.example.test']);

test('hors du type « entreprises », la règle ne change pas : seule l’adresse de l’apporteur est écartée', function () {
    FonctionsEspace::regler($this->ws, Segments::FEDERATIONS, true);
    [$federation] = oueFiche($this, ['apporteur@fede.example.test', 'collegue@fede.example.test'], [], FichesProtegees::TAG_FEDERATIONS);
    oueApporteur($this, ['apporteur@fede.example.test']);

    expect(oueRetenues(oueLot($this, [$federation])))->toBe([$federation]);
});

test('aperçu : type fermé, « 0 partirait », et le nombre si le type était ouvert ; type ouvert, rien de plus', function () {
    FonctionsEspace::regler($this->ws, Segments::FEDERATIONS, true);
    [$a] = oueFiche($this, ['anne.a@a.example.test']);
    [$b] = oueFiche($this, ['bob.b@b.example.test']);
    [$sien] = oueFiche($this, ['jean.sien@sien.example.test']);
    [$federation] = oueFiche($this, ['lea.f@fede.example.test'], [], FichesProtegees::TAG_FEDERATIONS);
    oueApporteur($this, ['jean.sien@sien.example.test']);
    foreach (['anne.a@a.example.test', 'bob.b@b.example.test', 'jean.sien@sien.example.test', 'lea.f@fede.example.test'] as $email) {
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => now()->subDay(), 'source' => 'test']);
    }
    [$id, $liste] = oueCampagne($this, [$a, $b, $sien, $federation]);
    $estimer = fn (): array => app(AssistantCreation::class)->estimer($this->ws, ['type' => 'liste', 'reference' => $liste], $id);

    $ouvert = $estimer();
    expect($ouvert['restant'])->toBe(3)->and($ouvert)->not->toHaveKey('type_ferme');

    FonctionsEspace::regler($this->ws, Segments::ENTREPRISES, false);
    $ferme = $estimer();
    expect($ferme['restant'])->toBe(1)->and($ferme['type_ferme'])->toBe(['partiraient' => 0, 'si_ouvert' => 2]);
});

// Seconde phrase admise : liste reçue en entier, des apporteurs sans SIREN étant acceptés, nommément.

const OUE_PHRASE_EXCEPTIONS = 'la liste des apporteurs est reçue en entier, exceptions sans SIREN acceptées';

test('seconde phrase : avec qui a accepté les exceptions, le type s’ouvre et le journal garde la phrase employée', function () {
    oueApporteur($this, ['apporteur@oue.example.test']);

    [$code] = oueCommande($this, ['--confirmation' => OUE_PHRASE_EXCEPTIONS, '--exceptions-acceptees-par' => 'Décideur Fictif']);

    expect($code)->toBe(0)->and(oueOuvert($this))->toBeTrue()
        ->and(json_decode((string) oueJournal($this)[0]->details, true))->toEqual(['motif' => 'Ouverture décidée pour les essais', 'confirmation' => OUE_PHRASE_EXCEPTIONS,
            'confirmee_par' => 'Personne Fictive du site', 'confirmee_le' => '2026-11-15', 'apporteurs' => 1, 'exceptions_acceptees_par' => 'Décideur Fictif']);
});

test('seconde phrase : refusée sans qui a accepté, ou si la phrase n’est pas exacte', function (array $options, string $raison) {
    oueApporteur($this, ['apporteur@oue.example.test']);

    [$code, $sortie] = oueCommande($this, $options + ['--confirmation' => OUE_PHRASE_EXCEPTIONS, '--exceptions-acceptees-par' => 'Décideur Fictif']);

    expect($code)->toBe(1)->and($sortie)->toContain($raison)->toContain('Rien n’est changé.')
        ->and(oueOuvert($this))->toBeFalse()->and(oueJournal($this))->toBe([]);
})->with([
    'sans qui a accepté' => [['--exceptions-acceptees-par' => null], '--exceptions-acceptees-par'],
    'accepté par une adresse' => [['--exceptions-acceptees-par' => 'personne@site.example.test'], '--exceptions-acceptees-par'],
    'phrase abrégée' => [['--confirmation' => 'la liste des apporteurs est reçue en entier'], OUE_PHRASE_EXCEPTIONS],
    'phrase sans accents' => [['--confirmation' => 'la liste des apporteurs est recue en entier, exceptions sans SIREN acceptees'], OUE_PHRASE_EXCEPTIONS],
]);

test('seconde phrase : les autres refus restent tous', function () {
    $options = ['--confirmation' => OUE_PHRASE_EXCEPTIONS, '--exceptions-acceptees-par' => 'Décideur Fictif'];
    expect(oueCommande($this, $options)[1])->toContain('aucun apporteur');

    oueApporteur($this, ['apporteur@oue.example.test']);
    oueApporteur($this, []);
    expect(oueCommande($this, $options)[1])->toContain('1 apporteur sans adresse connue')
        ->and(oueCommande($this, $options + ['--confirmee-le' => null])[1])->toContain('--confirmee-le')
        ->and(oueOuvert($this))->toBeFalse()->and(oueJournal($this))->toBe([]);
});

test('ouverture : la réponse dit la limite, sans promettre que toute l’entreprise d’un apporteur est écartée', function () {
    oueApporteur($this, ['apporteur@oue.example.test']);

    expect(oueCommande($this)[1])->toContain('OUVERT (journalisé)')->not->toContain('Les entreprises des apporteurs restent écartées')
        ->toContain('seulement si le CRM connaît une adresse qui la désigne');
});

test('type ouvert, seconde phrase : une entreprise ajoutée à la liste « à ne pas démarcher » après la sélection ne part pas', function () {
    oueApporteur($this, ['apporteur@oue.example.test']);
    oueCommande($this, ['--confirmation' => OUE_PHRASE_EXCEPTIONS, '--exceptions-acceptees-par' => 'Décideur Fictif']);
    [$e, $contacts] = oueFiche($this, ['lea.listee@listee.example.test']);
    expect(oueRetenues(oueLot($this, [$e])))->toBe([$e]);
    DB::table('envoi_sequences')->insert(['id' => $sequence = (string) Str::uuid(), 'workspace_id' => $this->ws, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $this->ws, 'sequence_id' => $sequence, 'contact_id' => $contacts[0], 'entreprise_id' => $e,
        'empreinte_adresse' => ListeSuppression::empreinte('lea.listee@listee.example.test'), 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    $depot = new DepotSocleDb;
    expect($depot->adresseOpposee($this->ws, 'lea.listee@listee.example.test'))->toBeFalse();

    NePasDemarcher::recevoir($this->ws, [['siren' => trim((string) DB::table('companies')->where('id', $e)->value('siren')), 'siret' => null, 'fin_le' => null]]);
    expect($depot->adresseOpposee($this->ws, 'lea.listee@listee.example.test'))->toBeTrue()->and(oueRetenues(oueLot($this, [$e])))->toBe([]);
});
