<?php

namespace Tests\Feature\Envoi;

use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures as F;

/**
 * Lot 3 F11 — `GET /envoi/reponses?contact_id=` : ne rend que les réponses d'un contact, par les TROIS chemins de rattachement
 * (id d'injection de l'événement, dernier rattachement manuel, geste « fiche »). Fixtures fictives (exemple.test).
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

/** Un contact de l'espace (le filtre est un `contact_id`). */
function f11Contact(Workspace $ws): array
{
    $entreprise = F::fiche($ws->id, 'ZZ Entreprise ' . Str::random(4));

    return [F::contact($ws->id, $entreprise, 'Zoe', 'Martin'), $entreprise];
}

/** Message envoyé d'une inscription du contact ; rend l'id d'injection. */
function f11Injection(Workspace $ws, int $contact, int $entreprise): string
{
    $inj = (string) DB::table('envoi_injections_locales')->insertGetId(
        ['workspace_id' => $ws->id, 'cle_idempotence' => 'zz-f11-' . Str::uuid(), 'adaptateur' => 'faux'],
        'id_injection',
    );
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws->id, 'nom' => 'Sequence ZZ']);
    $ins = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $ins, 'workspace_id' => $ws->id, 'sequence_id' => $seq, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte(Str::random(10) . '@exemple.test'), 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    DB::table('envoi_messages')->insert(['workspace_id' => $ws->id, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<' . Str::uuid() . '@exemple.test>', 'id_injection' => $inj]);

    return $inj;
}

/** Réponse stockée (événement + textes chiffrés + classement) ; rend [réponse, événement]. */
function f11Reponse(Workspace $ws, ?string $injection = null): array
{
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws->id, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => $injection === null ? 'a_rattacher' : 'rattache', 'id_injection' => $injection,
        'empreinte_expediteur' => ListeSuppression::empreinte('zoe@exemple.test'), 'recu_le' => now()]);
    $rep = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws->id, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'),
        'extrait_chiffre' => Crypt::encryptString('Texte'), 'expediteur_chiffre' => Crypt::encryptString('zoe@exemple.test'),
        'empreinte_expediteur' => ListeSuppression::empreinte('zoe@exemple.test'), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws->id, 'reponse_id' => $rep, 'geste' => 'classement', 'classement' => 'question',
        'auteur' => 'classificateur', 'confiance' => 80]);

    return [$rep, (int) $evt];
}

function f11Ids($reponse): array
{
    $ids = array_map('intval', array_column($reponse->json('data'), 'id'));
    sort($ids);

    return $ids;
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->admin = $this->compte($this->ws, 'admin');
    [$this->contact, $this->entreprise] = f11Contact($this->ws);
    [$this->autreContact, $this->autreEntreprise] = f11Contact($this->ws);
});

/** Trois réponses du contact (un chemin chacune), deux qui n'en sont pas. @return array{0: list<int>, 1: list<int>} [les siennes, les autres] */
function f11Monde($t): array
{
    return WorkspaceContext::run($t->ws->id, function () use ($t): array {
        [$parInjection] = f11Reponse($t->ws, f11Injection($t->ws, $t->contact, $t->entreprise));
        $inj2 = f11Injection($t->ws, $t->contact, $t->entreprise);
        [$parRattachement, $evt] = f11Reponse($t->ws);
        DB::table('envoi_rattachements')->insert(['workspace_id' => $t->ws->id, 'evenement_id' => $evt, 'id_injection' => $inj2,
            'empreinte_destinataire' => str_repeat('a', 64), 'decide_par' => 'humain']);
        [$parFiche] = f11Reponse($t->ws);
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $t->ws->id, 'reponse_id' => $parFiche, 'geste' => 'fiche', 'classement' => 'question',
            'auteur' => 'humain', 'confiance' => 100, 'contact_id' => $t->contact]);
        [$dUnAutre] = f11Reponse($t->ws, f11Injection($t->ws, $t->autreContact, $t->autreEntreprise));
        [$sansRattachement] = f11Reponse($t->ws);
        $siennes = [$parInjection, $parRattachement, $parFiche];
        sort($siennes);
        $autres = [$dUnAutre, $sansRattachement];
        sort($autres);

        return [$siennes, $autres];
    });
}

test('F11 contact_id ne rend que ses réponses, par les trois chemins de rattachement', function () {
    [$siennes] = f11Monde($this);
    $r = $this->actingAs($this->admin)->getJson("/api/v1/envoi/reponses?file=a_traiter&contact_id={$this->contact}")->assertOk();
    expect(f11Ids($r))->toBe($siennes)->and($r->json('meta.total'))->toBe(3)->and($r->json('par_file.a_traiter'))->toBe(3);
    // Les réponses de l'autre contact : une seule, par injection.
    $b = $this->actingAs($this->admin)->getJson("/api/v1/envoi/reponses?file=a_traiter&contact_id={$this->autreContact}")->assertOk();
    expect($b->json('data'))->toHaveCount(1);
});

test('F11 sans filtre, toutes les réponses restent rendues (comportement inchangé)', function () {
    [$siennes, $autres] = f11Monde($this);
    $tout = $this->actingAs($this->admin)->getJson('/api/v1/envoi/reponses?par_page=100')->assertOk();
    $a_traiter = f11Ids($tout);
    $a_rattacher = f11Ids($this->actingAs($this->admin)->getJson('/api/v1/envoi/reponses?file=a_rattacher&par_page=100')->assertOk());
    $attendu = array_merge($siennes, $autres);
    sort($attendu);
    $vus = array_merge($a_traiter, $a_rattacher);
    sort($vus);
    expect($vus)->toBe($attendu);
});

test('F11 un contact_id d’un autre espace rend une liste vide', function () {
    f11Monde($this);
    $autreEspace = $this->espace(true);
    [$etranger] = f11Contact($autreEspace);
    foreach (['a_traiter', 'a_rattacher', 'traitees'] as $file) {
        $r = $this->actingAs($this->admin)->getJson("/api/v1/envoi/reponses?file={$file}&contact_id={$etranger}")->assertOk();
        expect($r->json('data'))->toBe([])->and($r->json('meta.total'))->toBe(0);
    }
});

test('F11 contact_id non numérique, vide ou nul : 422', function () {
    foreach (['abc', '', '0', '-3', '1.5', '99999999999999999999'] as $valeur) {
        $this->actingAs($this->admin)->getJson('/api/v1/envoi/reponses?contact_id=' . urlencode($valeur))->assertStatus(422);
    }
});

test('F11 sans users.manage : 403, filtre ou non', function () {
    $this->actingAs($this->compte($this->ws, 'viewer'))->getJson("/api/v1/envoi/reponses?contact_id={$this->contact}")->assertForbidden();
});
