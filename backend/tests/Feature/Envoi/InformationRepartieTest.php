<?php

/**
 * Le message d'information part de TOUS les domaines prêts, dans leurs plafonds, et non du seul premier.
 * Données FICTIVES, faux serveur, aucun réseau ; le message reste éteint hors des essais.
 */

use App\Crm\FichesProtegees;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Information\FileInformation;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi', 'rgpd');

beforeEach(function () {
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('c', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.information_active' => true, 'envoi.plafond_jour' => 300, 'envoi.plafond_global_jour' => 300,
        'notice.responsable' => 'ZZ Responsable SAS', 'notice.adresse' => '1 rue de l\'Exemple, 00000 Ville-Test', 'notice.contact' => 'donnees@zz-responsable.example.test',
        'notice.duree' => '3 ans après le dernier contact', 'notice.valide' => true]);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->travelTo($this->lundi);
    $this->ws = AuteurRegistre::espace('zz-ir');
    DB::table('workspaces')->where('id', $this->ws)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
    FonctionsEspace::regler($this->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-ir');
    app(DepotReglages::class)->enregistrerIdentite($this->ws, ['raison_sociale' => 'ZZ Expéditeur', 'forme' => 'SAS', 'adresse_postale' => '2 rue du Test', 'signature' => 'x',
        'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
});

afterEach(fn () => WorkspaceContext::clear());

/** Un domaine de prospection prêt, une boîte. @return string identifiant de la boîte */
function irDomaine(object $t, string $nom, array $plus = []): string
{
    $jour = $t->lundi->format('c');
    DB::table('envoi_domaines')->insert(['workspace_id' => $t->ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => 'prospection',
        'dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour, ...$plus]);
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $t->ws, 'adresse' => 'contact@' . $nom, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);

    return $id;
}

/** `$n` personnes gardées depuis 60 jours, jamais informées. */
function irPersonnes(object $t, int $n): void
{
    for ($i = 1; $i <= $n; $i++) {
        $adresse = "prenom.nom{$i}@client{$i}.example.test";
        $e = F::fiche($t->ws, 'ZZ ' . Str::random(6), ['country_code' => 'FR']);
        F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);
        DB::table('contacts')->insert(['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Nom-' . Str::random(6), 'email' => $adresse, 'email_status' => 'valid',
            'discovery_source' => 'annuaire-entreprises', 'sources' => '["annuaire-entreprises"]', 'created_at' => $t->lundi->modify('-60 days')->format('c')]);
    }
}

/** @return array<string, int> */
function irFile(object $t): array
{
    return WorkspaceContext::run($t->ws, fn (): array => app(FileInformation::class)->passer($t->ws, $t->lundi, true));
}

/** Un tour du séquenceur de production, garde de chauffe comprise. @return array{0: array<string, int>, 1: array<string, int>} bilan, messages partis par domaine */
function irCycle(object $t): array
{
    $partis = [];
    app(GardeChauffe::class)->battre($t->lundi);
    AccordFeuVert::famillesMesurees($t->ws, $t->lundi); // la mesure des témoins a ses propres essais
    $passerelle = new PasserelleLocale(new FauxServeurEnvoi, new DepotSocleDb, true, 300, fn () => $t->lundi, $t->ws, 300, fn () => WorkspaceContext::current(), app(GardeChauffe::class));
    $serveur = new ServeurEspion(function ($m) use ($passerelle, &$partis) {
        $r = $passerelle->injecter($m);
        if ($r->accepte) {
            $domaine = substr((string) strrchr($m->expediteur, '@'), 1);
            $partis[$domaine] = ($partis[$domaine] ?? 0) + 1;
            expect($m->corps)->toContain('@' . $domaine);
        }

        return $r;
    });
    $bilan = WorkspaceContext::run($t->ws, fn (): array => app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $serveur, new LecteurFicheDb, 'prospection')->executer($t->ws, $t->lundi));
    ksort($partis);

    return [$bilan, $partis];
}

test('le message d\'information part de tous les domaines prêts, à parts égales', function () {
    foreach (['a', 'b', 'c'] as $d) {
        irDomaine($this, "{$d}.envoi.example.test");
    }
    irPersonnes($this, 9);

    expect(irFile($this)['mis_en_file'])->toBe(9)
        ->and(irCycle($this))->toBe([['envoye' => 9], ['a.envoi.example.test' => 3, 'b.envoi.example.test' => 3, 'c.envoi.example.test' => 3]]);
});

test('un domaine qui a fait son plein est passé ; tous pleins : le message attend, sans compteur ni domaine choisi', function () {
    $a = irDomaine($this, 'a.envoi.example.test');
    $b = irDomaine($this, 'b.envoi.example.test');
    irPersonnes($this, 4);
    expect(irFile($this)['mis_en_file'])->toBe(4);
    $jour = new DateTimeImmutable('2026-11-16');
    app(DepotChauffe::class)->incrementer($this->ws, $a, $jour, 'autre', 'envoyes', 10); // sa limite du premier jour
    app(DepotChauffe::class)->incrementer($this->ws, $b, $jour, 'autre', 'envoyes', 7);

    [$bilan, $partis] = irCycle($this);
    expect($partis)->toBe(['b.envoi.example.test' => 3])->and($bilan)->toEqualCanonicalizing(['envoye' => 3, 'reporte' => 1]);
    $attend = DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('statut', 'active')->sole();
    expect((int) $attend->reports)->toBe(0)->and($attend->boite_id)->toBeNull();
});

test('le premier domaine n\'est pas en état : les autres informent quand même', function (array $defaut) {
    irDomaine($this, 'a.envoi.example.test', $defaut);
    irDomaine($this, 'b.envoi.example.test');
    irDomaine($this, 'c.envoi.example.test');
    irPersonnes($this, 4);

    expect(irFile($this)['mis_en_file'])->toBe(4)
        ->and(irCycle($this))->toBe([['envoye' => 4], ['b.envoi.example.test' => 2, 'c.envoi.example.test' => 2]]);
})->with(['DNS non vérifié' => [['spf_verifie_le' => null]], 'liste noire' => [['liste_noire' => true]], 'trop jeune' => [['achete_le' => '2026-11-10']]]);

test('aucun domaine en état : tout attend, rien ne s\'arrête', function () {
    irDomaine($this, 'a.envoi.example.test');
    irPersonnes($this, 1);
    irFile($this);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['spf_verifie_le' => null]);

    expect(irCycle($this))->toBe([['reporte' => 1], []]);
    $i = DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->sole();
    expect($i->statut)->toBe('active')->and((int) $i->reports)->toBe(0);
});

test('un domaine d\'un autre flux n\'informe jamais', function () {
    irDomaine($this, 'a.envoi.example.test', ['flux' => 'reseau']);
    irDomaine($this, 'b.envoi.example.test');
    irPersonnes($this, 2);
    irFile($this);

    expect(irCycle($this)[1])->toBe(['b.envoi.example.test' => 2]);
});

test('mise en file : jamais plus que ce que les domaines prêts peuvent porter en un jour', function () {
    irDomaine($this, 'a.envoi.example.test');
    irPersonnes($this, 12);

    expect(irFile($this))->toMatchArray(['mis_en_file' => 10, 'au_prochain_passage' => 2]);
});
