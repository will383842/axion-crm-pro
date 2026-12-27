<?php

/**
 * T4, envoi automatique : le VRAI séquenceur, la vraie passerelle et la vraie garde. Famille Microsoft non mesurée : son message attend sans
 * compteur, Gmail part, puis Microsoft repart une seule fois. Serveur simulé, données fictives, aucun envoi réel.
 */

use App\Crm\FichesProtegees;
use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EspaceTemoins;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const TFS_GMAIL = 'prospect@gmail.example.test';
const TFS_MICROSOFT = 'prospect@microsoft.example.test';

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'frein-sequenceur');
    EspaceTemoins::reglages($this->pki);
    // Un lundi fixe à midi : la fenêtre de la séquence et les jours ouvrés ne dépendent pas du jour où l'essai est joué.
    Carbon::setTestNow(Carbon::parse('2026-11-16 12:00', 'Europe/Paris'));
    app()->bind(ResolveurFournisseur::class, fn () => new ResolveurEnMemoire([
        'gmail.example.test' => Fournisseur::GMAIL, 'microsoft.example.test' => Fournisseur::MICROSOFT,
    ]));
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true]);
    EspaceTemoins::serveur(fn (): ?array => null);
    $this->ws = EspaceTemoins::creer();
    AuteurRegistre::pour($this->ws); // le registre des départs exige un auteur
    Artisan::call('envoi:sante');
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** Une inscription d'une étape, fiche contactable fictive. */
function tfsInscrire(string $ws, string $sequence, string $email): string
{
    $avant = now()->subDays(3)->toImmutable()->format('c');
    $entreprise = F::fiche($ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $avant]);
    F::lier($ws, $entreprise, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));
    $contact = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $ws, 'company_id' => $entreprise, 'last_name' => 'Fictif-' . substr(md5($email), 0, 6),
        'email' => $email, 'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant,
    ]);
    DB::table('envoi_verdicts_adresse')->insert([
        'workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte($email),
        'verdict' => 'valide', 'verifie_le' => now()->subDays(2)->toImmutable()->format('c'), 'source' => 'test',
    ]);

    return (new Inscriptions(new LecteurFicheDb))->inscrire($ws, $sequence, $contact, now()->toDateTimeImmutable());
}

test('Microsoft non mesurée : message reporté sans compteur, Gmail parti, puis Microsoft repart une seule fois', function () {
    $ws = $this->ws;
    foreach (EspaceTemoins::NON_PROUVES as $code) {
        EspaceTemoins::prouver($ws, $code);
    }
    AccordFeuVert::sortirDesTemoins($ws);
    Artisan::call('envoi:sante');
    AccordFeuVert::famillesMesurees($ws, now()->toDateTimeImmutable());
    AccordFeuVert::journee($ws, 'outlook_com', 0, ['reception' => 'absent']); // Microsoft seule n'est plus mesurée

    WorkspaceContext::set($ws);
    FonctionsEspace::regler($ws, 'federations', true);
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Séquence test', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet fictif', 'corps' => 'Corps fictif']);
    $microsoft = tfsInscrire($ws, $sequence, TFS_MICROSOFT);
    $gmail = tfsInscrire($ws, $sequence, TFS_GMAIL);

    $serveur = new ServeurEspion((new FauxServeurEnvoi)->injecter(...));
    $cycle = function () use ($ws, $serveur): array {
        $t = now()->toDateTimeImmutable();
        WorkspaceContext::set($ws);
        DB::table('envoi_domaines')->where('workspace_id', $ws)->update(['dmarc_verifie_le' => $t->format('c'), 'spf_verifie_le' => $t->format('c'), 'dkim_verifie_le' => $t->format('c')]);
        $garde = app(GardeChauffe::class);
        $garde->battre($t);
        $passerelle = new PasserelleLocale($serveur, new DepotSocleDb, true, 300, fn () => $t, $ws, 300, fn () => WorkspaceContext::current(), $garde);

        return app(SourceExpeditionDb::class)->sequenceurPour($ws, $passerelle, new LecteurFicheDb, 'prospection')->executer($ws, $t);
    };
    $lire = fn (string $id): array => (array) DB::table('envoi_inscriptions')->where('id', $id)->first(['statut', 'reports', 'echecs']);
    $recus = fn (): array => array_column($serveur->recus, 'destinataire');

    expect($cycle())->toEqual([Sequenceur::ENVOYE => 1, Sequenceur::REPORTE => 1])
        ->and($recus())->toBe([TFS_GMAIL])
        ->and($lire($microsoft))->toBe(['statut' => 'active', 'reports' => 0, 'echecs' => 0])
        ->and($lire($gmail)['statut'])->toBe('terminee');

    // La mesure revient : au jour ouvré suivant, le message retenu part, et lui seul ; un cycle de plus n'envoie rien.
    Carbon::setTestNow(now()->addDay());
    EspaceTemoins::routine($ws);
    Artisan::call('envoi:sante');
    AccordFeuVert::famillesMesurees($ws, now()->toDateTimeImmutable());
    expect($cycle())->toEqual([Sequenceur::ENVOYE => 1])->and($recus())->toBe([TFS_GMAIL, TFS_MICROSOFT]);
    Carbon::setTestNow(now()->addHour());
    expect($cycle())->toBe([])->and($recus())->toBe([TFS_GMAIL, TFS_MICROSOFT]);
});
