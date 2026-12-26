<?php

/**
 * Recette V3-V4, n1 : après un STOP, un refus ou une opposition, l'écran dit ce que le serveur décide. Fiche, liste, annuaire et presse lisent
 * le verdict que l'appel et le rappel reçoivent. Lectures et gestes joués sous `axion_app`. Données fictives.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as Banc;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const AAR_MAIL = 'lea@refus-fictif.test';
const AAR_TEL = '+33100000051';

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-aar');
    $this->cle = hash('sha256', 'zz-aar');
    $this->fiche = F::fiche($this->ws, 'ZZ Refus', ['siren' => '123456782']);
    $this->contact = F::contact($this->ws, $this->fiche, 'Lea', 'ZZREFUS', ['person_key' => $this->cle, 'email' => AAR_MAIL, 'phone' => AAR_TEL]);
    $this->temoin = F::contact($this->ws, F::fiche($this->ws, 'ZZ Temoin'), 'Tom', 'ZZTEMOIN', ['person_key' => hash('sha256', 'zz-tem'), 'email' => 'tom@temoin-fictif.test', 'phone' => '+33100000052']);
    $this->compte = Banc::compte($this->ws);
});

function aarAppeler(User $compte, string $methode, string $chemin, array $corps = []): TestResponse
{
    setPermissionsTeamId($compte->current_workspace_id);

    return Banc::sousRls(fn () => test()->actingAs($compte)->json($methode, "/api/v1/{$chemin}", $corps));
}

/** @return array<string, string> le même téléphone, vu par chaque écran */
function aarVu(object $t, ?int $contact = null, ?string $cle = null): array
{
    [$contact, $cle] = [$contact ?? $t->contact, $cle ?? $t->cle];
    $fiche = aarAppeler($t->compte, 'GET', "crm/persons/{$cle}/timeline")->assertOk()->json('fiche');
    $canaux = array_column(aarAppeler($t->compte, 'GET', "crm/persons/{$cle}/canaux")->assertOk()->json('canaux'), 'etat', 'canal');
    $annuaire = collect(aarAppeler($t->compte, 'GET', 'crm/contacts-hub?temperature=tous')->assertOk()->json('data'))->flatMap(fn (array $c): array => $c['contacts'])->firstWhere('id', $contact);

    return [
        'fiche' => $fiche['etat_telephone'], 'canal' => $canaux['appel'], 'sms' => $canaux['sms'], 'canal de la fiche' => array_column($fiche['canaux'], 'etat', 'canal')['appel'],
        'liste' => collect(aarAppeler($t->compte, 'GET', 'contacts')->assertOk()->json('data'))->firstWhere('id', $contact)['etat_telephone'] ?? 'absent',
        'annuaire' => $annuaire['etat_telephone'] ?? 'absent',
    ];
}

function aarRefuser(object $t, string $cas): void
{
    $h = ListeSuppression::empreinte(AAR_MAIL);
    $opt = fn (string $portee, string $raison) => DB::table('opt_out')->insert(['email_hash' => $h, 'scope' => $portee, 'source' => 'test', 'reason' => $raison, 'created_at' => now()]);
    match ($cas) {
        'STOP par lien ou par réponse' => DB::table('envoi_oppositions')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => $h, 'canal' => 'releve',
            'lien_id' => DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $t->ws, 'empreinte_adresse' => $h, 'portee' => 'business'])]),
        'désinscription' => $opt('business', 'unsubscribe'),
        'droit d’opposition' => $opt('business', 'gdpr_art21'),
        'lettre' => $opt('lettre', 'stop'),
        'plainte' => DB::table('email_suppressions')->insert(['email_hash' => $h, 'scope' => 'business', 'reason' => ListeSuppression::PLAINTE, 'source' => 'test', 'first_seen_at' => now(), 'last_seen_at' => now()]),
        'demande en cours' => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => AAR_MAIL, 'requested_at' => now()]),
        'entreprise' => (new RegistreOppositionManuel)->inscrire($t->ws, 'organisation', '123456782', 'test', 'zz'),
        'numéro' => app(OppositionParCanal::class)->inscrireTelephone($t->ws, AAR_TEL, 'test', 'zz'),
        'ancienne adresse' => [
            F::contact($t->ws, $t->fiche, 'Lea', 'ZZREFUS-BIS', ['person_key' => $t->cle, 'email' => 'lea@nouvelle-fictive.test', 'phone' => AAR_TEL]),
            DB::table('contacts')->where('id', $t->contact)->update(['deleted_at' => now()]), $opt('business', 'unsubscribe'),
        ],
        'personne opposée, sans registre' => DB::table('personnes')->insert(['workspace_id' => $t->ws, 'person_key' => $t->cle, 'email' => 'autre@refus-fictif.test', 'email_hash' => hash('sha256', 'autre@refus-fictif.test'),
            'email_nature' => 'pro', 'premiere_source' => 'zz', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => now()]),
    };
}

test('aucun refus : tout est ouvert, l’appel se note (témoin)', function () {
    expect(array_unique(array_values(aarVu($this))))->toBe(['ouvert']);
    aarAppeler($this->compte, 'POST', "crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel'])->assertCreated();
});

test('refusée : aucun écran ne dit « ouvert », l’appel et le rappel sont refusés avec la raison, le voisin reste joignable', function (string $cas) {
    aarRefuser($this, $cas);
    $contact = (int) DB::table('contacts')->where('person_key', $this->cle)->whereNull('deleted_at')->max('id');

    expect(array_unique(array_values(aarVu($this, $contact))))->toBe(['oppose'])
        ->and(array_unique(array_values(aarVu($this, $this->temoin, hash('sha256', 'zz-tem')))))->toBe(['ouvert']);
    $motif = aarAppeler($this->compte, 'GET', "crm/persons/{$this->cle}/timeline")->json('fiche.motif_telephone');
    expect($motif)->toBe($cas === 'numéro' ? 'personne' : 'opposition');
    foreach (['appels' => ['compte_rendu' => 'Appel'], 'rappel' => ['le' => '2027-01-12']] as $geste => $corps) {
        $r = aarAppeler($this->compte, 'POST', "crm/persons/{$this->cle}/{$geste}", $corps);
        expect($r->status())->toBe($cas === 'numéro' ? 409 : 404)->and($r->json('message'))->toContain('aucun appel ni rappel possible')->not->toContain('introuvable');
    }
    expect(DB::table('activities')->count())->toBe(0);
})->with(['STOP par lien ou par réponse', 'désinscription', 'droit d’opposition', 'lettre', 'plainte', 'demande en cours', 'entreprise', 'numéro', 'ancienne adresse', 'personne opposée, sans registre']);

test('passée d’une entreprise exclue à une autre : elle reste joignable, l’appel se note', function (bool $ancienneFicheRetiree) {
    aarRefuser($this, 'entreprise');
    expect(aarVu($this)['fiche'])->toBe('oppose');
    $nouvelle = F::contact($this->ws, F::fiche($this->ws, 'ZZ Nouvelle', ['siren' => '223456781']), 'Lea', 'ZZREFUS', ['person_key' => $this->cle, 'email' => 'lea@nouvelle-fictive.test', 'phone' => '+33100000053']);
    if ($ancienneFicheRetiree) {
        DB::table('contacts')->where('id', $this->contact)->update(['deleted_at' => now()]);
    }
    expect(array_unique(array_values(aarVu($this, $nouvelle))))->toBe(['ouvert']);
    aarAppeler($this->compte, 'POST', "crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel'])->assertCreated();
})->with(['ancienne fiche à la corbeille' => true, 'ancienne fiche encore là' => false]);

test('la fiche ne lit qu’une fois le verdict de l’appel, et le dit deux fois pareil', function () {
    aarRefuser($this, 'désinscription');
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures): void {
        $lectures += (int) str_contains($q->sql, 'max(id) FILTER (WHERE vivante)'); // la lecture des oppositions d'EtatAppel
    });
    $fiche = aarAppeler($this->compte, 'GET', "crm/persons/{$this->cle}/timeline")->assertOk()->json('fiche');
    expect($lectures)->toBe(1)->and($fiche['etat_telephone'])->toBe('oppose')->and(array_column($fiche['canaux'], 'etat', 'canal')['appel'])->toBe('oppose');
});

test('un rebond ne ferme que l’adresse ; le motif du refus se lit sous « Appel »', function () {
    DB::table('email_suppressions')->insert(['email_hash' => ListeSuppression::empreinte(AAR_MAIL), 'scope' => 'business', 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    expect(array_unique(array_values(aarVu($this))))->toBe(['ouvert']);

    aarRefuser($this, 'STOP par lien ou par réponse');
    $canaux = array_column(aarAppeler($this->compte, 'GET', "crm/persons/{$this->cle}/canaux")->json('canaux'), 'motifs', 'canal');
    expect($canaux['appel'])->toContain('stop')->not->toContain('registre')->not->toContain('liste_refus')->and($canaux['sms'])->toBe($canaux['appel']);
});

test('fiche sans clé de personne : son propre STOP la ferme aussi dans les listes', function () {
    DB::table('contacts')->where('id', $this->contact)->update(['person_key' => null]);
    $lire = fn (): array => collect(aarAppeler($this->compte, 'GET', 'contacts')->assertOk()->json('data'))->pluck('etat_telephone', 'id')->all();
    expect($lire())->toEqual([$this->contact => 'ouvert', $this->temoin => 'ouvert']);
    aarRefuser($this, 'STOP par lien ou par réponse');
    expect($lire())->toEqual([$this->contact => 'oppose', $this->temoin => 'ouvert']);
});

test('registres illisibles : « inconnu » partout, jamais « ouvert », et l’appel est refusé', function () {
    DB::unprepared('ALTER TABLE envoi_oppositions RENAME TO envoi_oppositions_zz');
    try {
        $fiche = aarAppeler($this->compte, 'GET', "crm/persons/{$this->cle}/timeline")->assertOk()->json('fiche');
        $r = aarAppeler($this->compte, 'POST', "crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel']);
    } finally {
        DB::unprepared('ALTER TABLE envoi_oppositions_zz RENAME TO envoi_oppositions');
    }
    expect($fiche['etat_telephone'])->toBe('inconnu')->and(array_column($fiche['canaux'], 'etat', 'canal')['appel'])->toBe('inconnu')
        ->and($r->status())->toBeIn([404, 409])->and(DB::table('activities')->count())->toBe(0);
});

test('presse : un journaliste qui a dit STOP n’est plus à appeler', function () {
    $j = fn (string $prenom, string $mail): int => (int) DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'first_name' => $prenom, 'last_name' => 'ZZ', 'email' => $mail, 'phone' => '+3310000006' . strlen($prenom), 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    [$oppose, $temoin] = [$j('Lea', AAR_MAIL), $j('Thomas', 'thomas@presse-fictive.test')];
    aarRefuser($this, 'STOP par lien ou par réponse');

    $etats = collect(aarAppeler($this->compte, 'GET', 'journalists')->assertOk()->json('data'))->pluck('etat_telephone', 'id')->all();
    expect($etats)->toEqual([$oppose => 'oppose', $temoin => 'ouvert'])
        ->and(aarAppeler($this->compte, 'GET', "journalists/{$oppose}")->assertOk()->json('data.etat_telephone'))->toBe('oppose');
});
