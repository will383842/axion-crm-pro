<?php

/**
 * Demande de validation d'expéditeur, de la relève à l'écran : relances en attente, reprise, abandon, droits, cloisonnement, journal.
 * Données FICTIVES (`.example.test`), lecteur en mémoire, aucun réseau : le lien n'est ouvert par personne ici.
 */

use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Imap\BilanReleve;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Reponses\ValidationsExpediteur;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures as F;

uses(BaseRoutesEnvoi::class);

const DVR_LIEN = 'https://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d';

/** Une personne écrite une fois (étape 1), relance due le 02/12 : [inscription, adresse, injection, messageId]. */
function dvrEcrite(string $ws, string $boite, string $nom, string $statut = 'active'): array
{
    return WorkspaceContext::run($ws, function () use ($ws, $boite, $nom, $statut): array {
        $adresse = "{$nom}@client.example.test";
        $entreprise = F::fiche($ws, 'ZZ ' . $nom);
        $contact = F::contact($ws, $entreprise, 'Zoe', $nom, ['email' => $adresse]);
        [$injection, $sequence, $id, $mid] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), "envoi-{$nom}@zz.example.test"];
        DB::table('envoi_injections_smtp')->insert(['workspace_id' => $ws, 'boite_id' => $boite, 'id_injection' => $injection, 'cle_idempotence' => 'zz-' . $injection]);
        DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $ws, 'message_id_empreinte' => hash('sha256', 'mid:' . $mid), 'id_injection' => $injection, 'empreinte_destinataire' => ListeSuppression::empreinte($adresse)]);
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'ZZ', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        $etape = fn (int $rang, int $delai): array => ['rang' => $rang, 'delai_jours_ouvres' => $delai, 'sujet' => 'S', 'corps' => 'C'];
        DB::table('envoi_inscriptions')->insert([
            'id' => $id, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'etape_courante' => 2, 'statut' => $statut, 'prochaine_echeance' => '2026-12-02T10:00:00+01:00',
            'version_figee' => json_encode(['fenetre' => ['debut' => 9, 'fin' => 17], 'etapes' => [$etape(1, 0), $etape(2, 2)]]),
        ]);
        DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'etape' => 1, 'statut' => 'envoye', 'message_id' => $mid, 'id_injection' => $injection]);

        return [$id, $adresse, $injection, $mid];
    });
}

function dvrBoite(string $ws): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => 'zz-' . substr($id, 0, 8) . '@envoi.example.test', 'hote' => 'smtp.example.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'zz']));

    return $id;
}

/** @param array<string, mixed> $s */
function dvrReleve(object $t, string $ws, string $boite, int $uid, ?string $mid, array $s = []): BilanReleve
{
    $s += ['de' => 'noreply@mailinblack.com', 'sujet' => 'Votre message est en attente de validation', 'corps' => 'Pour que votre message soit remis : ' . DVR_LIEN];
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->definirUidValidity($boite, 9);
    $lecteur->deposer($boite, new MessageBrut($uid, "retour-{$uid}@filtre.example.test", $mid, [], $s['de'], new DateTimeImmutable('2026-12-01 10:00:00 UTC'), $s['sujet'], $s['corps']));

    return (new ReleveImap($lecteur, app(RegistreMessagesEnvoyes::class), app(RecepteurRetours::class)))->relever($ws, $boite);
}

function dvrInscription(string $ws, string $id): stdClass
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_inscriptions')->where('id', $id)->first());
}

/** Ce que le séquenceur ferait de cette inscription à cet instant (la porte d'envoi est un leurre : elle lève si on l'atteint). */
function dvrSequenceur(string $ws, string $quand): array
{
    $serveur = Mockery::mock(ServeurEnvoi::class);
    $s = new Sequenceur($serveur, new LecteurFicheDb, Mockery::mock(ComposeurSequence::class), new ParametresExpedition('envoi.example.test', 'zz@envoi.example.test', 'ZZ SAS'));

    return WorkspaceContext::run($ws, fn () => $s->executer($ws, new DateTimeImmutable($quand)));
}

beforeEach(function () {
    Http::preventStrayRequests();
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire); // jamais de DNS
    Carbon::setTestNow('2026-12-02 11:00:00 Europe/Paris');
    $this->espaceA = $this->espace(true);
    $this->a = (string) $this->espaceA->id;
    $this->boite = dvrBoite($this->a);
    $this->owner = $this->compte($this->espaceA, 'owner');
    $this->liste = fn (?User $u = null) => $this->actingAs($u ?? $this->owner)->getJson('/api/v1/envoi/validations');
    $this->geste = fn (int $id, string $g, ?User $u = null) => $this->actingAs($u ?? $this->owner)->postJson("/api/v1/envoi/validations/{$id}/{$g}");
});

afterEach(function () {
    Carbon::setTestNow();
});

test('relances en attente, ni réponse, ni rebond, ni plainte, ni frein ; la ligne est à valider', function () {
    [$id, $adresse,, $mid] = dvrEcrite($this->a, $this->boite, 'attente');
    $bilan = dvrReleve($this, $this->a, $this->boite, 1, $mid);

    expect($bilan->parClasse)->toBe([ClasseRetour::ValidationDemandee->value => 1])
        ->and(dvrInscription($this->a, $id))->statut->toBe('active')->motif_arret->toBeNull()
        ->and(dvrSequenceur($this->a, '2026-12-03 10:00:00 Europe/Paris'))->toBe([])
        ->and(WorkspaceContext::run($this->a, fn () => [
            ServiceReponses::nonTraitees($this->a), DB::table('envoi_inscriptions_evenements')->count(), DB::table('envoi_pauses')->count(),
            DB::table('envoi_oppositions')->count(), DB::table('email_suppressions')->count(),
        ]))->toBe([0, 0, 0, 0, 0]);

    ($this->liste)()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0', [
        'id' => ValidationsExpediteur::enAttente($this->a, $id), 'entreprise' => 'ZZ attente', 'adresse' => $adresse,
        'boite' => WorkspaceContext::run($this->a, fn () => DB::table('envoi_boites')->value('adresse')),
        'recue_le' => '2026-12-01T10:00:00Z', 'filtre' => 'Mailinblack', 'lien' => DVR_LIEN, 'domaine' => 'app.mailinblack.com',
        'texte' => 'Pour que votre message soit remis : ' . DVR_LIEN,
    ]);
    foreach (['a_traiter', 'a_rattacher', 'traitees'] as $file) {
        $this->getJson('/api/v1/envoi/reponses?file=' . $file)->assertOk()->assertJsonCount(0, 'data');
    }
    // Le lien porte un jeton : chiffré en base, jamais en clair.
    expect(WorkspaceContext::run($this->a, fn () => DB::table('envoi_validations')->value('lien_chiffre')))->not->toContain('mailinblack');
});

test('« C’est validé » : les relances reprennent, après le délai prévu, et le geste est au journal', function () {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'valide');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    $v = ValidationsExpediteur::enAttente($this->a, $id);

    ($this->geste)($v, 'valider')->assertOk()->assertExactJson(['decision' => 'valide', 'relances_reprises' => true]);
    ($this->geste)($v, 'valider')->assertOk(); // rejeu : rien de plus
    ($this->geste)($v, 'abandonner')->assertStatus(409);

    $ins = dvrInscription($this->a, $id);
    expect($ins->statut)->toBe('active')
        ->and((new DateTimeImmutable($ins->prochaine_echeance))->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d'))->toBe('2026-12-04') // 2 jours ouvrés après la validation
        ->and(ValidationsExpediteur::enAttente($this->a, $id))->toBeNull()
        ->and(dvrSequenceur($this->a, '2026-12-04 12:00:00 Europe/Paris'))->not->toBe([])
        ->and(WorkspaceContext::run($this->a, fn () => DB::table('business_events')->where('action', 'envoi.validation.valide')->where('actor_user_id', $this->owner->id)->count()))->toBe(1);
    ($this->liste)()->assertJsonCount(0, 'data');
});

test('« Abandonner » : la personne sort de la séquence, rien n’est effacé, aucune opposition', function () {
    [$id, $adresse,, $mid] = dvrEcrite($this->a, $this->boite, 'abandon');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);

    ($this->geste)(ValidationsExpediteur::enAttente($this->a, $id), 'abandonner')->assertOk()->assertJson(['decision' => 'abandonne']);

    expect(dvrInscription($this->a, $id))->statut->toBe('arretee')->motif_arret->toBe('validation_abandonnee')
        ->and(ListeSuppression::estSupprimee($adresse))->toBeFalse()
        ->and(WorkspaceContext::run($this->a, fn () => [DB::table('envoi_validations')->count(), DB::table('envoi_evenements')->count(), DB::table('envoi_messages')->count()]))->toBe([1, 1, 1])
        ->and(WorkspaceContext::run($this->a, fn () => DB::table('business_events')->where('action', 'envoi.validation.abandonne')->count()))->toBe(1);
    ($this->liste)()->assertJsonCount(0, 'data');
});

test('un STOP écrit ensuite par la personne l’emporte : arrêt, et plus rien à valider', function () {
    [$id, $adresse,, $mid] = dvrEcrite($this->a, $this->boite, 'stopensuite');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    $v = ValidationsExpediteur::enAttente($this->a, $id);
    dvrReleve($this, $this->a, $this->boite, 2, $mid, ['de' => $adresse, 'sujet' => 'Re: S', 'corps' => 'STOP']);

    expect(dvrInscription($this->a, $id))->statut->toBe('arretee')->motif_arret->toBe('opposition');
    ($this->liste)()->assertJsonCount(0, 'data');
    ($this->geste)($v, 'valider')->assertOk()->assertJson(['relances_reprises' => false]); // un écran ouvert avant le STOP ne rouvre rien
    expect(dvrInscription($this->a, $id)->statut)->toBe('arretee');
});

test('deux demandes pour la même personne : une seule ligne ; séquence déjà finie : à valider quand même', function () {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'double');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    dvrReleve($this, $this->a, $this->boite, 2, $mid);
    [$finie,,, $midFinie] = dvrEcrite($this->a, $this->boite, 'finie', 'terminee');
    dvrReleve($this, $this->a, $this->boite, 3, $midFinie);

    ($this->liste)()->assertJsonCount(2, 'data');
    ($this->geste)(ValidationsExpediteur::enAttente($this->a, $finie), 'abandonner')->assertOk();
    expect(dvrInscription($this->a, $finie)->statut)->toBe('terminee')->and(dvrInscription($this->a, $id)->statut)->toBe('active');
});

test('une demande arrivée sur une inscription DÉJÀ arrêtée reste visible, et ne rouvre rien', function () {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'dejaarretee');
    WorkspaceContext::run($this->a, fn () => DB::table('envoi_inscriptions')->where('id', $id)->update(['statut' => 'arretee', 'motif_arret' => 'campagne_terminee', 'arretee_le' => now()->subDay()]));
    dvrReleve($this, $this->a, $this->boite, 1, $mid);

    ($this->liste)()->assertJsonCount(1, 'data');
    ($this->geste)(ValidationsExpediteur::enAttente($this->a, $id), 'valider')->assertOk()->assertJson(['relances_reprises' => false]);
    expect(dvrInscription($this->a, $id)->statut)->toBe('arretee');
});

test('« C’est une réponse de la personne » : séquence arrêtée, message dans la file, classable « stop »', function () {
    [$id, $adresse,, $mid] = dvrEcrite($this->a, $this->boite, 'humaine');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    $v = ValidationsExpediteur::enAttente($this->a, $id);

    ($this->geste)($v, 'reponse')->assertOk()->assertExactJson(['decision' => 'reponse', 'relances_reprises' => false]);
    ($this->geste)($v, 'reponse')->assertOk(); // rejeu
    ($this->geste)($v, 'valider')->assertStatus(409);

    expect(dvrInscription($this->a, $id))->statut->toBe('arretee')->motif_arret->toBe('reponse')
        ->and(ServiceReponses::nonTraitees($this->a))->toBe(1)
        ->and(ListeSuppression::estSupprimee($adresse))->toBeFalse()
        ->and(WorkspaceContext::run($this->a, fn () => DB::table('business_events')->where('action', 'envoi.validation.reponse')->count()))->toBe(1);
    ($this->liste)()->assertJsonCount(0, 'data');
    $rep = $this->getJson('/api/v1/envoi/reponses?file=a_traiter')->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
    $this->postJson("/api/v1/envoi/reponses/{$rep}/classer", ['classement' => 'stop'])->assertOk();
    expect(ListeSuppression::estSupprimee($adresse))->toBeTrue();
});

test('un refus écrit par une personne arrête sa séquence, comme avant', function () {
    [$id, $adresse,, $mid] = dvrEcrite($this->a, $this->boite, 'refus');
    dvrReleve($this, $this->a, $this->boite, 1, $mid, ['de' => $adresse, 'sujet' => 'Re: S', 'corps' => "Nous ne sommes pas intéressés.\n-- \nAuthentifiez-vous pour que votre message me parvienne : " . DVR_LIEN]);
    expect(dvrInscription($this->a, $id))->statut->toBe('arretee')->motif_arret->toBe('reponse');
    ($this->liste)()->assertJsonCount(0, 'data');
});

test('un lien devenu illisible ne casse pas la liste', function () {
    [,,, $mid] = dvrEcrite($this->a, $this->boite, 'illisible');
    DB::unprepared("CREATE OR REPLACE FUNCTION zz_casse() RETURNS trigger AS \$f\$ BEGIN NEW.lien_chiffre := 'casse'; RETURN NEW; END \$f\$ LANGUAGE plpgsql; CREATE TRIGGER zz_casse BEFORE INSERT ON envoi_validations FOR EACH ROW EXECUTE FUNCTION zz_casse();");
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    ($this->liste)()->assertOk()->assertJsonPath('data.0.lien', null);
});

test('sans envoi reconnu, le classement d’avant est gardé : rien à valider, le message reste « à rattacher »', function () {
    $bilan = dvrReleve($this, $this->a, $this->boite, 1, 'inconnu@zz.example.test');
    expect($bilan->parClasse)->not->toHaveKey('validation_demandee')->and($bilan->aRattacher)->toBe(1)
        ->and(WorkspaceContext::run($this->a, fn () => DB::table('envoi_reponses')->count()))->toBe(1);
    ($this->liste)()->assertJsonCount(0, 'data');
});

test('un filtre connu dont le lien n’est pas https : relances en attente, aucun lien donné', function () {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'nonhttps');
    dvrReleve($this, $this->a, $this->boite, 1, $mid, ['corps' => 'Validez votre message : http://app.mailinblack.com/v/9f8e7d6c5b4a3f2e1d']);
    ($this->liste)()->assertJsonPath('data.0.lien', null)->assertJsonPath('data.0.domaine', null);
    expect(ValidationsExpediteur::enAttente($this->a, $id))->not->toBeNull();
});

test('cloisonnement : un autre espace ne voit ni ne touche rien, à l’écran comme en base', function () {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'voisin');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    $v = ValidationsExpediteur::enAttente($this->a, $id);
    $b = $this->espace(true);
    $autre = $this->compte($b, 'owner');

    ($this->liste)($autre)->assertOk()->assertJsonCount(0, 'data');
    ($this->geste)($v, 'valider', $autre)->assertNotFound();
    ($this->geste)($v, 'abandonner', $autre)->assertNotFound();
    ($this->geste)($v, 'reponse', $autre)->assertNotFound();
    expect(ValidationsExpediteur::enAttente($this->a, $id))->toBe($v)->and(dvrInscription($this->a, $id)->statut)->toBe('active');

    WorkspaceContext::set((string) $b->id);
    DB::statement('SET ROLE "' . config('database.connections.pgsql_app.username') . '"');
    $vues = DB::table('envoi_validations')->count();
    DB::statement('RESET ROLE');
    expect($vues)->toBe(0);
});

test('droits : ceux des campagnes (lecture admin, gestes propriétaire)', function () {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'droits');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    $v = ValidationsExpediteur::enAttente($this->a, $id);
    $admin = $this->compte($this->espaceA, 'admin');
    $lecteur = $this->compte($this->espaceA, 'viewer');

    ($this->liste)($admin)->assertOk();
    ($this->liste)($lecteur)->assertForbidden();
    foreach ([$admin, $lecteur] as $u) {
        ($this->geste)($v, 'valider', $u)->assertForbidden();
        ($this->geste)($v, 'abandonner', $u)->assertForbidden();
        ($this->geste)($v, 'reponse', $u)->assertForbidden();
    }
    ($this->geste)(999999, 'valider')->assertNotFound();
});

test('en base : une décision ne se change pas, une demande ne s’efface pas', function (Closure $f) {
    [$id,,, $mid] = dvrEcrite($this->a, $this->boite, 'base');
    dvrReleve($this, $this->a, $this->boite, 1, $mid);
    ($this->geste)(ValidationsExpediteur::enAttente($this->a, $id), 'valider')->assertOk();
    expect(fn () => DB::transaction(fn () => WorkspaceContext::run($this->a, $f)))->toThrow(QueryException::class);
})->with([
    'décision' => [fn () => DB::table('envoi_validations')->update(['decision' => 'abandonne'])],
    'suppression' => [fn () => DB::table('envoi_validations')->delete()],
]);

test('interdit : aucun code de ce lot n’ouvre un lien', function () {
    foreach (['Imap/DemandeValidation.php', 'Reponses/ValidationsExpediteur.php'] as $f) {
        expect(file_get_contents(app_path('Envoi/' . $f)))->not->toMatch('/Http::|curl_|file_get_contents|fopen|Guzzle|get_headers|fsockopen/');
    }
});
