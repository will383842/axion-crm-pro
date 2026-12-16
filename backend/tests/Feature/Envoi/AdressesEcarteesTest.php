<?php

namespace Tests\Feature\Envoi;

use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** Fiche fictive de l'espace ; adresse en .example.test. @return array{0:int,1:string} [id contact, adresse] */
function ficheEcartee(string $ws, string $nom): array
{
    $adresse = strtolower($nom) . '@societe.example.test';
    $co = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Société fictive']);
    $ct = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => $nom, 'email' => $adresse]);

    return [$ct, $adresse];
}

function suppression(string $adresse, string $raison): void
{
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email' => $adresse, 'email_hash' => ListeSuppression::empreinte($adresse), 'reason' => $raison, 'source' => 'test']);
}

test('liste : rebond définitif, plainte, opposition et STOP, chacun avec son motif et le lien vers la fiche', function () {
    $espace = $this->espace(true);
    [$c1, $a1] = ficheEcartee($espace->id, 'Rebond');
    [$c2, $a2] = ficheEcartee($espace->id, 'Plainte');
    [$c3, $a3] = ficheEcartee($espace->id, 'Opposee');
    [$c5, $a5] = ficheEcartee($espace->id, 'Stop');
    [, $a4] = ficheEcartee($espace->id, 'Saine');
    DB::table('opt_out')->insert(['email' => $a5, 'email_hash' => ListeSuppression::empreinte($a5), 'source' => 'desinscription_lien', 'reason' => 'unsubscribe', 'scope' => 'business']);
    suppression($a1, 'hard_bounce');
    suppression($a2, 'complaint');
    DB::table('opt_out')->insert(['email' => $a3, 'email_hash' => ListeSuppression::empreinte($a3), 'source' => 'test', 'reason' => 'gdpr_art21', 'scope' => 'business']);

    $r = $this->actingAs($this->compte($espace, 'owner'))->getJson('/api/v1/envoi/adresses-ecartees')->assertOk();

    $motifs = collect($r->json('data'))->pluck('motif', 'contact_id')->all();
    ksort($motifs);
    $attendu = [$c1 => 'rebond_definitif', $c2 => 'plainte', $c3 => 'opposition', $c5 => 'stop'];
    ksort($attendu);
    expect($motifs)->toBe($attendu)
        ->and($r->json('meta.total'))->toBe(4)
        ->and(json_encode($r->json()))->not->toContain($a4);
    expect($this->resolutions)->toBe(0);
});

test('filtre par motif et recherche', function () {
    $espace = $this->espace(true);
    [, $a1] = ficheEcartee($espace->id, 'Rebond');
    [, $a2] = ficheEcartee($espace->id, 'Plainte');
    suppression($a1, 'hard_bounce');
    suppression($a2, 'complaint');
    $owner = $this->compte($espace, 'owner');

    $r = $this->actingAs($owner)->getJson('/api/v1/envoi/adresses-ecartees?motif=plainte')->assertOk();
    expect($r->json('data'))->toHaveCount(1)->and($r->json('data.0.motif'))->toBe('plainte');
    $this->actingAs($owner)->getJson('/api/v1/envoi/adresses-ecartees?q=rebond')->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($owner)->getJson('/api/v1/envoi/adresses-ecartees?motif=inconnu')->assertStatus(422);
});

test('cloisonnement : une adresse écartée d’un autre espace n’apparaît pas', function () {
    $a = $this->espace(true);
    $b = $this->espace(true);
    [, $adresse] = ficheEcartee($b->id, 'AutreEspace');
    suppression($adresse, 'hard_bounce');

    $this->actingAs($this->compte($a, 'owner'))->getJson('/api/v1/envoi/adresses-ecartees')->assertOk()->assertJsonCount(0, 'data');
});

test('lecture seule : rien n’est supprimé, aucune route d’écriture', function () {
    $espace = $this->espace(true);
    [, $adresse] = ficheEcartee($espace->id, 'Rebond');
    suppression($adresse, 'hard_bounce');
    $owner = $this->compte($espace, 'owner');

    $this->actingAs($owner)->getJson('/api/v1/envoi/adresses-ecartees')->assertOk();
    $this->actingAs($owner)->postJson('/api/v1/envoi/adresses-ecartees', [])->assertStatus(405);
    $this->actingAs($owner)->deleteJson('/api/v1/envoi/adresses-ecartees')->assertStatus(405);

    expect(DB::table('email_suppressions')->count())->toBe(1);
});

test('permissions : opérateur et lecteur 403 ; espace sans le produit envoi 404', function () {
    $espace = $this->espace(true);
    foreach (['operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($espace, $role))->getJson('/api/v1/envoi/adresses-ecartees')->assertForbidden();
    }
    $this->actingAs($this->compte($espace, 'admin'))->getJson('/api/v1/envoi/adresses-ecartees')->assertOk();
    $this->actingAs($this->compte($this->espace(false), 'owner'))->getJson('/api/v1/envoi/adresses-ecartees')->assertNotFound();
});

test('adresse masquée sans le droit de voir les coordonnées', function () {
    $espace = $this->espace(true);
    [, $adresse] = ficheEcartee($espace->id, 'Rebond');
    suppression($adresse, 'hard_bounce');

    $r = $this->actingAs($this->compte($espace, 'admin'))->getJson('/api/v1/envoi/adresses-ecartees')->assertOk();

    expect($r->json('data.0.adresse_masquee'))->not->toBe($adresse)->and($r->json('data.0'))->toHaveKey('adresse');
});

test('opposition posée sur la personne ou demandée par RGPD : écartée, et pas celle d’un autre espace', function () {
    $espace = $this->espace(true);
    $autre = $this->espace(true);
    [$c1, $a1] = ficheEcartee($espace->id, 'PersonneOpp');
    [$c2, $a2] = ficheEcartee($espace->id, 'DemandeOpp');
    [, $a3] = ficheEcartee($espace->id, 'DemandeRejetee');
    [, $a4] = ficheEcartee($espace->id, 'Voisine');
    DB::table('personnes')->insert([
        'workspace_id' => $espace->id, 'person_key' => 'cle-test-1', 'email' => $a1, 'email_hash' => ListeSuppression::empreinte($a1),
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b', 'opposition_at' => now(),
    ]);
    DB::table('personnes')->insert([
        'workspace_id' => $autre->id, 'person_key' => 'cle-test-4', 'email' => $a4, 'email_hash' => ListeSuppression::empreinte($a4),
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b', 'opposition_at' => now(),
    ]);
    DB::table('rgpd_requests')->insert(['workspace_id' => $espace->id, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $a2]);
    DB::table('rgpd_requests')->insert(['workspace_id' => $espace->id, 'type' => 'opposition', 'status' => 'rejected', 'subject_email' => $a3]);

    $r = $this->actingAs($this->compte($espace, 'owner'))->getJson('/api/v1/envoi/adresses-ecartees')->assertOk();

    expect(collect($r->json('data'))->pluck('motif', 'contact_id')->all())->toBe([$c2 => 'opposition', $c1 => 'opposition'] + [])
        ->and($r->json('resume.opposition'))->toBe(2);
});
