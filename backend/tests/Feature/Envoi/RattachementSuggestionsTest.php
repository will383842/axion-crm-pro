<?php

/**
 * R2-34 / CB34 — fiches proposées pour rattacher une réponse : les envois récents de l'espace vers le même domaine d'adresse,
 * 5 au plus, jamais une personne opposée, jamais un autre espace. Données fictives (example.test), aucun réseau.
 */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Reponses\StockerReponse;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Réponse « à rattacher » venue de `$de` ; rend son id. */
function suggReponse(string $ws, string $de): int
{
    $cle = hash('sha256', Str::random(20));

    return WorkspaceContext::run($ws, function () use ($ws, $de, $cle): int {
        $evenement = DB::table('envoi_evenements')->insertGetId([
            'workspace_id' => $ws, 'boite' => (string) Str::uuid(), 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
            'empreinte_message' => $cle, 'classe' => 'reponse_humaine', 'statut' => 'a_rattacher',
            'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recu_le' => now(),
        ]);
        app(StockerReponse::class)->enregistrer($ws, $cle, 'Objet de test', 'Merci.', $de, 'reponse_humaine');

        return (int) DB::table('envoi_reponses')->where('evenement_id', $evenement)->value('id');
    });
}

/** Un message parti vers une personne ; rend son identifiant d'injection. */
function suggEnvoi(string $ws, string $adresse, string $prenom, int $ilYaJours = 1): string
{
    return WorkspaceContext::run($ws, function () use ($ws, $adresse, $prenom, $ilYaJours): string {
        $entreprise = F::fiche($ws, "ZZ Entreprise {$prenom}", ['country_code' => 'FR']);
        $contact = (int) DB::table('contacts')->insertGetId([
            'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => $prenom, 'last_name' => 'Test', 'email' => $adresse,
        ]);
        $sequence = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Séquence test', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        $inscription = (string) Str::uuid();
        DB::table('envoi_inscriptions')->insert([
            'id' => $inscription, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'prochaine_echeance' => now(), 'version_figee' => '{}',
        ]);
        $injection = (string) DB::table('envoi_injections_locales')->insertGetId(
            ['workspace_id' => $ws, 'cle_idempotence' => "seq-{$inscription}-1", 'adaptateur' => 'faux'],
            'id_injection',
        );
        DB::table('envoi_messages')->insert([
            'workspace_id' => $ws, 'inscription_id' => $inscription, 'etape' => 1, 'statut' => 'envoye',
            'message_id' => "<{$inscription}@example.test>", 'id_injection' => $injection, 'cree_le' => now()->subDays($ilYaJours),
        ]);

        return $injection;
    });
}

/** @return list<array<string, mixed>> */
function suggPropositions(string $ws, int $reponse): array
{
    return app(ServiceReponses::class)->lire($ws, $reponse)['suggestions_rattachement'] ?? [];
}

beforeEach(function () {
    $this->a = AuteurRegistre::espace('zz-sugg-a');
    $this->b = AuteurRegistre::espace('zz-sugg-b');
});

afterEach(function () {
    WorkspaceContext::clear();
});

test('propose les envois récents vers le même domaine, sans coordonnée, et la proposition se rattache', function () {
    $vieux = suggEnvoi($this->a, 'paul@societe-a.example.test', 'Paul', 10);
    $recent = suggEnvoi($this->a, 'anne@societe-a.example.test', 'Anne', 1);
    suggEnvoi($this->a, 'luc@autre.example.test', 'Luc');
    $reponse = suggReponse($this->a, 'zoe@Societe-A.example.test');

    $p = suggPropositions($this->a, $reponse);
    expect(array_column($p, 'reference'))->toBe([$recent, $vieux])
        ->and($p[0]['type'])->toBe('contact')
        ->and($p[0]['libelle'])->toBe('Anne Test, ZZ Entreprise Anne')
        ->and($p[0]['raison'])->toContain('@societe-a.example.test')
        ->and(json_encode($p))->not->toContain('anne@');

    [$etat] = app(ServiceReponses::class)->rattacher($this->a, (string) Str::uuid(), $reponse, $recent);
    expect($etat)->toBe('ok')->and(suggPropositions($this->a, $reponse))->toBe([]);
});

test('cinq propositions au plus', function () {
    foreach (range(1, 7) as $n) {
        suggEnvoi($this->a, "p{$n}@societe-a.example.test", "P{$n}", $n);
    }

    expect(suggPropositions($this->a, suggReponse($this->a, 'zoe@societe-a.example.test')))->toHaveCount(5);
});

test('rien d’un autre espace, rien pour une messagerie grand public', function () {
    suggEnvoi($this->b, 'paul@societe-a.example.test', 'Paul');
    suggEnvoi($this->a, 'paul@gmail.com', 'Paul');

    expect(suggPropositions($this->a, suggReponse($this->a, 'zoe@societe-a.example.test')))->toBe([])
        ->and(suggPropositions($this->a, suggReponse($this->a, 'zoe@gmail.com')))->toBe([]);
});

test('jamais une personne opposée, ni une fiche en corbeille', function () {
    suggEnvoi($this->a, 'oppose@societe-a.example.test', 'Oscar');
    suggEnvoi($this->a, 'efface@societe-a.example.test', 'Eve');
    WorkspaceContext::run($this->a, function (): void {
        DB::table('opt_out')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte('oppose@societe-a.example.test'), 'reason' => 'gdpr_art21', 'source' => 'test']);
        DB::table('contacts')->where('workspace_id', $this->a)->where('first_name', 'Eve')->update(['deleted_at' => now()]);
    });

    expect(suggPropositions($this->a, suggReponse($this->a, 'zoe@societe-a.example.test')))->toBe([]);
});

test('créer la fiche dans l’entreprise choisie, même quand deux portent le même nom', function () {
    [, $choisie] = WorkspaceContext::run($this->a, fn () => [F::fiche($this->a, 'ZZ Homonyme'), F::fiche($this->a, 'ZZ Homonyme')]);
    $ailleurs = WorkspaceContext::run($this->b, fn () => F::fiche($this->b, 'ZZ Ailleurs'));
    $reponse = suggReponse($this->a, 'zoe@societe-a.example.test');
    $creer = fn (int $entreprise) => app(ServiceReponses::class)->creerFiche($this->a, (string) Str::uuid(), $reponse, 'Zoe', 'Test', null, 'Réponse reçue', false, $entreprise);

    expect($creer($ailleurs)[0])->toBe('organisation_inconnue')
        ->and($creer($choisie)[0])->toBe('ok')
        ->and((int) WorkspaceContext::run($this->a, fn () => DB::table('contacts')->where('workspace_id', $this->a)->where('email', 'zoe@societe-a.example.test')->value('company_id')))->toBe($choisie);
});

test('jamais une personne écartée, un domaine, une organisation ou un profil LinkedIn opposé ; un rebond dur ne vaut pas refus', function () {
    $ecarter = [
        'Mira' => fn ($c, string $e) => DB::table('personnes')->insert(['workspace_id' => $this->a, 'person_key' => hash('sha256', $e), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b', 'email' => $e, 'email_hash' => ListeSuppression::empreinte($e), 'opposition_at' => now()]),
        'Lea' => fn ($c, string $e) => DB::table('opt_out')->insert(['scope' => 'lettre', 'email_hash' => ListeSuppression::empreinte($e), 'reason' => 'user_request', 'source' => 'test']),
        'Rene' => fn ($c, string $e) => DB::table('rgpd_requests')->insert(['workspace_id' => $this->a, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $e, 'requested_at' => now()]),
        'Lin' => function ($c): void {
            DB::table('contacts')->where('id', $c->id)->update(['linkedin_url' => 'https://www.linkedin.com/in/exemple-lin-test']);
            (new RegistreOppositionLinkedin)->inscrire($this->a, 'exemple-lin-test', 'opposition fictive', 'test', 'manuel');
        },
        'Orga' => function ($c): void {
            DB::table('companies')->where('id', $c->company_id)->update(['siren' => $siren = F::siren()]);
            F::opposerOrganisation($this->a, $siren);
        },
        // La personne a changé d'entreprise depuis l'envoi : la nouvelle s'oppose.
        'Muta' => function ($c): void {
            $siren = F::siren();
            DB::table('contacts')->where('id', $c->id)->update(['company_id' => F::fiche($this->a, 'ZZ Nouvelle', ['siren' => $siren])]);
            F::opposerOrganisation($this->a, $siren);
        },
    ];
    foreach ($ecarter as $prenom => $geste) {
        $adresse = strtolower($prenom) . '@societe-a.example.test';
        suggEnvoi($this->a, $adresse, $prenom);
        WorkspaceContext::run($this->a, fn () => $geste(DB::table('contacts')->where('workspace_id', $this->a)->where('first_name', $prenom)->first(), $adresse));
    }
    $rebond = suggEnvoi($this->a, 'rebond@societe-a.example.test', 'Remi');
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte('rebond@societe-a.example.test'), 'reason' => ListeSuppression::FERMENT_L_ADRESSE_SEULE[0], 'source' => 'test', 'first_seen_at' => now(), 'last_seen_at' => now()]);

    $p = suggPropositions($this->a, suggReponse($this->a, 'zoe@societe-a.example.test'));
    expect(array_column($p, 'libelle'))->toBe(['Remi Test, ZZ Entreprise Remi'])->and($p[0]['reference'])->toBe($rebond);
});
