<?php

namespace Tests\Feature\ProspectionLinkedIn;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/*
 * Lot PONT-LINKEDIN LI-C — API de la file (HTTP réel). Les écritures sont rejouées SOUS LE PROPRIÉTAIRE ET SOUS LE RÔLE
 * APPLICATIF (`SET LOCAL ROLE`, posé après la préparation des données). Profils et adresses fictifs. Aucune requête sortante.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const LIC_BASE = '/api/v1/prospection-linkedin';
const LIC_MODES = ['proprio', 'app'];

beforeEach(function () {
    config(['prospection_linkedin.active' => true]);
    Http::preventStrayRequests();
    $this->espace = $this->espace(true);
    $this->proprio = $this->compte($this->espace, 'owner');
});

function licProspect(string $ws, string $exp, array $col = []): string
{
    static $n = 0;
    $n++;
    $id = (string) Str::uuid();
    WorkspaceContext::run($ws, static fn () => DB::table('pl_prospects')->insert(array_merge([
        'id' => $id, 'workspace_id' => $ws, 'expediteur_user_id' => $exp, 'linkedin_slug' => 'exemple-lic-' . $n . substr($id, 0, 4),
        'source' => 'recherche', 'source_le' => '2026-11-01', 'score' => 80, 'etat' => 'en_file',
    ], $col)));

    return $id;
}

function licSous(string $mode): void
{
    if ($mode === 'app') {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
}

function licVoir(string $ws, string $table, array $where = []): int
{
    DB::statement('RESET ROLE');

    return DB::table($table)->where('workspace_id', $ws)->where($where)->count();
}

function licCle(): string
{
    return 'cle-' . Str::random(20);
}

test('drapeau éteint ⇒ 404 partout, même pour le propriétaire', function () {
    config(['prospection_linkedin.active' => false]);
    $p = licProspect($this->espace->id, $this->proprio->id);
    $h = ['Idempotency-Key' => licCle()];
    $u = $this->actingAs($this->proprio);
    $u->getJson(LIC_BASE . '/file')->assertNotFound();
    $u->postJson(LIC_BASE . '/prospects', [])->assertNotFound();
    $u->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'], $h)->assertNotFound();
    $u->postJson(LIC_BASE . '/arret', [])->assertNotFound();
    $u->postJson(LIC_BASE . '/reprise', [])->assertNotFound();
    $u->postJson(LIC_BASE . '/plafonds', [])->assertNotFound();
});

test('non propriétaire ⇒ 403 ; sans session ⇒ 401', function () {
    $this->getJson(LIC_BASE . '/file')->assertUnauthorized();
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($this->espace, $role))->getJson(LIC_BASE . '/file')->assertForbidden();
        $this->actingAs($this->compte($this->espace, $role))->postJson(LIC_BASE . '/arret', ['motif' => 'arret de test fictif'])->assertForbidden();
    }
});

test('geste : sans clé 422, clé trop courte 422, double clic même clé ⇒ une ligne de journal', function () {
    foreach (LIC_MODES as $mode) {
        $p = licProspect($this->espace->id, $this->proprio->id);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'])->assertStatus(422);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => 'court'])->assertStatus(422);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'inconnu'], ['Idempotency-Key' => licCle()])->assertStatus(422);
        $cle = licCle();
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => $cle])->assertOk()->assertJsonPath('etat', 'invite');
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => $cle])->assertOk()->assertJsonPath('rejeu', true);
        expect(licVoir($this->espace->id, 'pl_journal', ['prospect_id' => $p, 'evenement' => 'invitation_faite']))->toBe(1, $mode);
    }
});

test('opposé entre la file et le clic ⇒ 409, prospect écarté, arrêt posé', function () {
    foreach (LIC_MODES as $mode) {
        $this->espace = $this->espace(true); // un espace par mode : l'arrêt posé (ajout seul) ne fuit pas
        $this->proprio = $this->compte($this->espace, 'owner');
        $p = licProspect($this->espace->id, $this->proprio->id, ['linkedin_slug' => 'exemple-oppose-' . $mode]);
        (new RegistreOppositionLinkedin)->inscrire($this->espace->id, 'exemple-oppose-' . $mode, 'opposition fictive', 'le fondateur', 'manuel');
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => licCle()])
            ->assertStatus(409)->assertJsonPath('refus', 'oppose');
        expect(licVoir($this->espace->id, 'pl_prospects', ['id' => $p, 'etat' => 'ecarte']))->toBe(1, $mode)
            ->and(licVoir($this->espace->id, 'pl_arret', ['geste' => 'arret', 'declencheur' => 'oppose_dans_file']))->toBe(1, $mode)
            ->and(licVoir($this->espace->id, 'pl_journal', ['prospect_id' => $p, 'evenement' => 'invitation_faite']))->toBe(0, $mode);
        // l'arrêt posé : le geste suivant d'un autre prospect est refusé 409 arret
        $q = licProspect($this->espace->id, $this->proprio->id);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$q}/gestes", ['geste' => 'message_fait'], ['Idempotency-Key' => licCle()])
            ->assertStatus(409)->assertJsonPath('refus', 'arret');
        DB::statement('RESET ROLE');
    }
});

test('opposition avec fiche rattachée ⇒ registre LinkedIn + registre adresse + 1 événement consent_optout', function () {
    foreach (LIC_MODES as $mode) {
        $ws = $this->espace->id;
        $email = 'rattache-' . $mode . '@zz-client.example.invalid';
        $contact = WorkspaceContext::run($ws, static function () use ($ws, $email): int {
            $societe = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Societe lic', 'created_at' => now(), 'updated_at' => now()]);

            return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $societe, 'first_name' => 'Prenom', 'last_name' => 'Nom', 'email' => $email, 'created_at' => now(), 'updated_at' => now()]);
        });
        $p = licProspect($ws, $this->proprio->id, ['contact_id' => $contact, 'linkedin_slug' => 'exemple-rattache-' . $mode]);
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk()->assertJsonPath('etat', 'ecarte');
        DB::statement('RESET ROLE');
        expect(DB::table('envoi_oppositions_linkedin')->where('empreinte', RegistreOppositionLinkedin::empreinte('exemple-rattache-' . $mode))->count())->toBe(1, $mode)
            ->and(DB::table('envoi_oppositions_registre')->where('portee', 'adresse')->where('empreinte', ListeSuppression::empreinte($email))->count())->toBe(1, $mode)
            ->and(DB::table('crm_outbound_events')->where('email_hash', ListeSuppression::empreinte($email))->where('event_type', 'consent_optout')->count())->toBe(1, $mode)
            ->and(DB::table('pl_prospects')->where('id', $p)->count())->toBe(1);
    }
});

test('opposition, même profil sur plusieurs contacts : l\'adresse de chacun est inscrite, jamais une adresse portée par quelqu\'un d\'autre', function () {
    foreach (LIC_MODES as $mode) {
        $ws = $this->espace->id;
        $slug = "exemple.multi-{$mode}";
        $lien = "https://www.linkedin.com/in/{$slug}/";
        $contact = function (string $nom, ?string $email, ?string $lien, array $fiche = []) use ($ws): int {
            $org = DB::table('companies')->insertGetId($fiche + ['workspace_id' => $ws, 'siren' => (string) random_int(900000000, 999999999), 'denomination' => "Societe {$nom}", 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $org, 'last_name' => $nom, 'email' => $email, 'linkedin_url' => $lien, 'created_at' => now(), 'updated_at' => now()]);
        };
        $adresse = fn (string $x): string => "{$x}-{$mode}@example.test";
        $contact('Un', $adresse('un'), $lien);
        $contact('Deux', $adresse('deux'), "https://fr.linkedin.com/in/{$slug}?trk=x");
        $contact('Voisin', $adresse('voisin'), "https://www.linkedin.com/in/{$slug}-autre");        // un autre profil, au début semblable
        $contact('Partage', $adresse('partage'), $lien);
        $contact('Collegue', $adresse('partage'), null);                                               // la même adresse, sans qu'on sache que c'est elle
        $contact('Boite', $adresse('boite'), $lien, ['email_generic' => $adresse('boite')]);           // l'adresse générale d'une fiche
        $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => $slug]);
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk()->assertJsonPath('etat', 'ecarte');
        DB::statement('RESET ROLE');

        $inscrite = fn (string $x): bool => DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'adresse')->where('empreinte', ListeSuppression::empreinte($adresse($x)))->exists();
        expect(array_map($inscrite, ['un', 'deux', 'voisin', 'partage', 'boite']))->toBe([true, true, false, false, false], $mode);
    }
});

/** Un contact sur sa propre fiche. */
function licContact(string $ws, string $nom, ?string $email, ?string $lien): int
{
    $org = DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => (string) random_int(900000000, 999999999), 'denomination' => "Societe {$nom}", 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $org, 'last_name' => $nom, 'email' => $email, 'linkedin_url' => $lien, 'created_at' => now(), 'updated_at' => now()]);
}

function licInscrit(string $ws, string $slug, ?string $email = null): bool
{
    return $email === null
        ? DB::table('envoi_oppositions_linkedin')->where('workspace_id', $ws)->where('empreinte', RegistreOppositionLinkedin::empreinte($slug))->exists()
        : DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'adresse')->where('empreinte', ListeSuppression::empreinte($email))->exists();
}

test('opposition : une adresse que le registre n\'accepte pas est écartée, le refus est toujours enregistré', function (string $mode, bool $relie) {
    foreach (['jérôme@example.test', 'jean@société.test', 'a@example.test, b@example.test', 'jean@'] as $i => $adresse) {
        $ws = $this->espace->id;
        $slug = "exemple-invalide-{$i}";
        $contact = licContact($ws, "Invalide {$i}", $adresse, "https://www.linkedin.com/in/{$slug}");
        licContact($ws, "Valide {$i}", "valide-{$i}@example.test", "https://www.linkedin.com/in/{$slug}/");
        $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => $slug, 'contact_id' => $relie ? $contact : null]);
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk()->assertJsonPath('etat', 'ecarte');
        DB::statement('RESET ROLE');
        expect(licInscrit($ws, $slug))->toBeTrue($adresse)->and(licInscrit($ws, $slug, "valide-{$i}@example.test"))->toBeTrue($adresse)->and(licInscrit($ws, $slug, $adresse))->toBeFalse($adresse);
    }
})->with(['app', 'proprio'])->with(['contact relié' => true, 'autre contact' => false]);

test('opposition : la recherche des adresses, ou leur inscription, échoue ⇒ le refus du profil reste enregistré, et un rejeu complète', function (string $panne) {
    $ws = $this->espace->id;
    licContact($ws, 'Panne', 'panne@example.test', 'https://www.linkedin.com/in/exemple-panne');
    $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => 'exemple-panne']);
    [$casser, $reparer] = $panne === 'recherche'
        ? ['ALTER TABLE media RENAME TO media_x', 'ALTER TABLE media_x RENAME TO media']
        : ["CREATE FUNCTION lic_panne2() RETURNS trigger AS \$f\$ BEGIN RAISE EXCEPTION 'panne'; END \$f\$ LANGUAGE plpgsql; CREATE TRIGGER lic_panne2 BEFORE INSERT ON envoi_oppositions_registre FOR EACH ROW EXECUTE FUNCTION lic_panne2()", 'DROP TRIGGER lic_panne2 ON envoi_oppositions_registre'];
    $cle = licCle();
    $opposer = fn () => $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => $cle])->assertOk()->assertJsonPath('etat', 'ecarte');

    DB::unprepared($casser);
    $opposer();
    expect(licInscrit($ws, 'exemple-panne'))->toBeTrue()->and(licInscrit($ws, '', 'panne@example.test'))->toBeFalse();
    DB::unprepared($reparer);
    $opposer();
    expect(licInscrit($ws, '', 'panne@example.test'))->toBeTrue();
})->with(['recherche', 'inscription']);

test('opposition : une adresse partagée est reconnue malgré une espace, la casse ou un alias', function () {
    foreach (['espace' => ' zoe@example.test', 'casse' => 'ZOE@Example.Test', 'insécable' => "zoe\u{00A0}@example.test", 'alias' => 'zoe+salon@example.test', 'point' => 'zoe@example.test.'] as $cas => $ecriture) {
        $x = Str::slug($cas);
        $ws = $this->espace->id;
        licContact($ws, "Zoe {$x}", "zoe-{$x}+perso@example.test", "https://www.linkedin.com/in/exemple-{$x}");
        licContact($ws, "Collegue {$x}", str_ireplace('zoe', "zoe-{$x}", $ecriture), null);
        $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => "exemple-{$x}"]);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk();
        expect(licInscrit($ws, "exemple-{$x}"))->toBeTrue($cas)->and(licInscrit($ws, '', "zoe-{$x}+perso@example.test"))->toBeFalse($cas);
    }
});

test('opposition : adresse partagée dans un champ à deux adresses, ou sous un domaine accentué en majuscules, reconnue ; une voisine ne l\'est pas', function (string $sienne, string $collegue, bool $inscrite) {
    foreach (LIC_MODES as $mode) {
        $ws = $this->espace->id;
        $x = Str::lower(Str::random(6));
        [$sienne2, $collegue2] = [str_replace('zoe', "zoe{$x}", $sienne), str_ireplace('zoe', "zoe{$x}", $collegue)];
        licContact($ws, "Zoe {$x}", $sienne2, "https://www.linkedin.com/in/exemple-{$x}");
        licContact($ws, "Collegue {$x}", $collegue2, null);
        $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => "exemple-{$x}"]);
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk();
        DB::statement('RESET ROLE');
        expect(licInscrit($ws, "exemple-{$x}"))->toBeTrue($mode)->and(licInscrit($ws, '', $sienne2))->toBe($inscrite, $mode);
    }
})->with([
    'deux adresses' => ['zoe@example.test', 'accueil@example.test, zoe@example.test', false],
    'deux adresses, espace insécable' => ['zoe@example.test', "Zoe@Example.test\u{00A0}accueil@example.test", false],
    'domaine accentué en majuscules' => ['zoe@xn--socit-esab.test', 'ZOE@SOCIÉTÉ.TEST', false],
    'témoin : une voisine dans le champ' => ['zoe@example.test', 'accueil@example.test, zoe.b@example.test', true],
    'témoin : accents retirés, un autre domaine' => ['zoe@socit.test', 'zoe@société.test', true],
]);

test('opposition : l\'adresse du contact relié est nettoyée de ses espaces, jamais collée au mot qui la précède', function (string $brute, ?string $attendue) {
    $ws = $this->espace->id;
    $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => 'exemple-espace', 'contact_id' => licContact($ws, 'Espace', $brute, null)]);
    $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk();
    expect(licInscrit($ws, 'exemple-espace'))->toBeTrue()
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->pluck('empreinte')->all())->toBe($attendue === null ? [] : [ListeSuppression::empreinte($attendue)]);
})->with([["zed\u{00A0}@example.test\u{00A0}", 'zed@example.test'], ["\u{FEFF}zed@example.test", 'zed@example.test'], ["\u{00A0}zed@example.test", 'zed@example.test'], ["Nom\u{00A0}zed@example.test", null]]);

test('opposition sans adresse connue ⇒ registre LinkedIn seul, 0 événement', function () {
    foreach (LIC_MODES as $mode) {
        $p = licProspect($this->espace->id, $this->proprio->id, ['linkedin_slug' => 'exemple-sans-adresse-' . $mode]);
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertOk();
        DB::statement('RESET ROLE');
        expect(DB::table('envoi_oppositions_linkedin')->where('empreinte', RegistreOppositionLinkedin::empreinte('exemple-sans-adresse-' . $mode))->count())->toBe(1, $mode)
            ->and(DB::table('crm_outbound_events')->count())->toBe(0);
    }
});

test('panne du registre adresse ⇒ rien d\'écrit, 503', function () {
    $ws = $this->espace->id;
    $email = 'panne@zz-client.example.invalid';
    $contact = WorkspaceContext::run($ws, static function () use ($ws, $email): int {
        $societe = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '123456782', 'denomination' => 'Societe panne', 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $societe, 'first_name' => 'Prenom', 'last_name' => 'Nom', 'email' => $email, 'created_at' => now(), 'updated_at' => now()]);
    });
    $p = licProspect($ws, $this->proprio->id, ['contact_id' => $contact, 'linkedin_slug' => 'exemple-panne']);
    DB::statement("CREATE FUNCTION lic_panne() RETURNS trigger AS \$f\$ BEGIN RAISE EXCEPTION 'panne simulee'; END \$f\$ LANGUAGE plpgsql");
    DB::statement('CREATE TRIGGER lic_panne BEFORE INSERT ON envoi_oppositions_registre FOR EACH ROW EXECUTE FUNCTION lic_panne()');
    $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'opposition'], ['Idempotency-Key' => licCle()])->assertStatus(503);
    expect(DB::table('envoi_oppositions_linkedin')->count())->toBe(0)
        ->and(DB::table('pl_prospects')->where('id', $p)->value('etat'))->toBe('en_file')
        ->and(DB::table('crm_outbound_events')->count())->toBe(0);
});

test('IDOR : prospect d\'un autre espace ⇒ 404 ; ajout, arrêt, reprise, plafonds ; file de l\'utilisateur', function () {
    $autre = $this->espace(true);
    $autreProprio = $this->compte($autre, 'owner');
    $pAutre = licProspect($autre->id, $autreProprio->id);
    $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$pAutre}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => licCle()])->assertNotFound();
    expect(DB::table('pl_prospects')->where('id', $pAutre)->value('etat'))->toBe('en_file');

    foreach (LIC_MODES as $mode) {
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . '/prospects', ['profil' => 'https://www.linkedin.com/in/exemple-ajout-' . $mode . '/', 'source' => 'recherche'])->assertCreated();
        $this->actingAs($this->proprio)->postJson(LIC_BASE . '/prospects', ['profil' => 'exemple-ajout-' . $mode, 'source' => 'recherche'])->assertOk();
        $this->actingAs($this->proprio)->postJson(LIC_BASE . '/prospects', ['profil' => 'https://www.linkedin.com/company/x/', 'source' => 'recherche'])->assertStatus(422);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . '/arret', ['motif' => 'arret volontaire de test'])->assertOk();
        $this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->assertJsonPath('arret', true)->assertJsonPath('prospects', []);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . '/reprise', [])->assertStatus(422);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . '/reprise', ['motif' => 'reprise apres verification'])->assertOk();
        $this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->assertJsonPath('arret', false);
        DB::statement('RESET ROLE');
    }
});

test('plafonds : bornes du CHECK, au-dessus des défauts seulement avec confirme', function () {
    $ok = ['invitations_jour' => 8, 'invitations_semaine' => 40, 'messages_jour' => 10, 'notes_mois' => 3, 'jours_ouvres_seulement' => true];
    $u = $this->actingAs($this->proprio);
    $u->postJson(LIC_BASE . '/plafonds', $ok)->assertOk();
    $u->postJson(LIC_BASE . '/plafonds', array_merge($ok, ['invitations_jour' => 26, 'confirme' => true]))->assertStatus(422);
    $u->postJson(LIC_BASE . '/plafonds', array_merge($ok, ['invitations_jour' => 20]))->assertStatus(422)->assertJsonPath('refus', 'confirmation_requise');
    $u->postJson(LIC_BASE . '/plafonds', array_merge($ok, ['invitations_jour' => 20, 'confirme' => true]))->assertOk();
    expect(DB::table('pl_plafonds')->count())->toBe(2);
});

test('file : un opposé n\'est jamais proposé ; registre illisible ⇒ rien proposé', function () {
    $ws = $this->espace->id;
    $pOk = licProspect($ws, $this->proprio->id, ['linkedin_slug' => 'exemple-file-ok']);
    $pOppose = licProspect($ws, $this->proprio->id, ['linkedin_slug' => 'exemple-file-oppose']);
    (new RegistreOppositionLinkedin)->inscrire($ws, 'exemple-file-oppose', 'opposition fictive', 'le fondateur', 'manuel');
    $r = $this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk();
    expect(array_column($r->json('prospects'), 'id'))->toBe([$pOk]);
    expect($r->json('prospects.0.profil'))->toBe('https://www.linkedin.com/in/exemple-file-ok/');

    DB::statement('ALTER TABLE envoi_oppositions_linkedin RENAME TO envoi_oppositions_linkedin_x');
    $r = $this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk();
    expect($r->json('prospects'))->toBe([]);
});

test('entreprise à ne pas démarcher depuis la mise en file ⇒ plus proposée, geste 409, ni écart ni arrêt', function () {
    foreach (LIC_MODES as $mode) {
        $this->espace = $this->espace(true);
        $this->proprio = $this->compte($this->espace, 'owner');
        $ws = $this->espace->id;
        $p = licProspect($ws, $this->proprio->id, ['siren' => '920000007']);
        NePasDemarcher::recevoir($ws, [['siren' => '920000007', 'siret' => null, 'fin_le' => null]]);
        licSous($mode);
        expect($this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->json('prospects'))->toBe([], $mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => licCle()])
            ->assertStatus(409)->assertJsonPath('refus', 'ne_pas_demarcher');
        expect(licVoir($ws, 'pl_prospects', ['id' => $p, 'etat' => 'en_file']))->toBe(1, $mode)->and(licVoir($ws, 'pl_arret'))->toBe(0, $mode)
            ->and(licVoir($ws, 'pl_journal', ['prospect_id' => $p, 'evenement' => 'invitation_faite']))->toBe(0, $mode);
    }
});

test('SIREN de la fiche rattachée refusé, celui du prospect libre ⇒ ni proposé ni gestes (registre, puis à ne pas démarcher)', function () {
    foreach (LIC_MODES as $mode) {
        foreach (['oppose' => '123456782', 'ne_pas_demarcher' => '930000005'] as $refus => $sirenFiche) {
            $this->espace = $this->espace(true);
            $this->proprio = $this->compte($this->espace, 'owner');
            $ws = $this->espace->id;
            $poser = function (string $slug) use ($ws, $sirenFiche): string {
                $societe = DB::table('companies')->where('workspace_id', $ws)->where('siren', $sirenFiche)->value('id')
                    ?? DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => $sirenFiche, 'denomination' => 'Societe lic', 'created_at' => now(), 'updated_at' => now()]);
                $contact = DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $societe, 'last_name' => 'Nom ' . $slug, 'created_at' => now(), 'updated_at' => now()]);

                return licProspect($ws, $this->proprio->id, ['siren' => '920000007', 'contact_id' => $contact]);
            };
            [$lu, $clique] = [$poser('lu'), $poser('clique')];
            WorkspaceContext::run($ws, fn () => $refus === 'oppose'
                ? (new RegistreOppositionManuel)->inscrire($ws, 'organisation', $sirenFiche, 'test', 'le fondateur')
                : NePasDemarcher::exclureSansFin($ws, $sirenFiche));
            licSous($mode);
            // Le geste d'abord : la lecture de la file écarte les opposés, elle masquerait ce que le geste contrôle.
            $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$clique}/gestes", ['geste' => 'invitation_faite'], ['Idempotency-Key' => licCle()])
                ->assertStatus(409)->assertJsonPath('refus', $refus);
            DB::statement('RESET ROLE');
            DB::table('pl_arret')->insert(['workspace_id' => $ws, 'expediteur_user_id' => $this->proprio->id, 'geste' => 'reprise', 'motif' => 'reprise du test fictif', 'auteur' => 'test', 'declencheur' => 'humain']);
            licSous($mode);
            expect(array_column($this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->json('prospects'), 'id'))->not->toContain($lu);
            expect(licVoir($ws, 'pl_journal', ['evenement' => 'invitation_faite']))->toBe(0, $mode);
        }
    }
});

test('aucune route ne supprime ; aucune requête sortante', function () {
    $routes = collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/prospection-linkedin'));
    expect($routes->count())->toBe(7);
    foreach ($routes as $r) {
        expect(array_intersect($r->methods(), ['DELETE', 'PUT', 'PATCH']))->toBe([]);
    }
    Http::assertNothingSent();
});

test('geste : prospect d\'un autre expéditeur du même espace ⇒ 404, rien écrit (invitation, opposition ; proprio ET app)', function () {
    $autreProprio = $this->compte($this->espace, 'owner');
    foreach (LIC_MODES as $mode) {
        foreach (['invitation_faite', 'opposition'] as $geste) {
            $p = licProspect($this->espace->id, $autreProprio->id);
            licSous($mode);
            $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => $geste], ['Idempotency-Key' => licCle()])->assertNotFound();
            expect(licVoir($this->espace->id, 'pl_journal', ['prospect_id' => $p]))->toBe(0, "{$mode}/{$geste}")
                ->and(DB::table('pl_prospects')->where('id', $p)->value('etat'))->toBe('en_file', "{$mode}/{$geste}");
            // témoin : l'expéditeur lui-même agit normalement
            licSous($mode);
            $this->actingAs($autreProprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => $geste], ['Idempotency-Key' => licCle()])->assertOk();
            DB::statement('RESET ROLE');
        }
    }
});

test('file : les plafonds en vigueur sont rendus en lecture (défauts, puis dernier réglage)', function () {
    $u = $this->actingAs($this->proprio);
    $defauts = config('prospection_linkedin.plafonds');
    $u->getJson(LIC_BASE . '/file')->assertOk()->assertJsonPath('plafonds.invitations_jour', (int) $defauts['invitations_jour'])
        ->assertJsonPath('plafonds.messages_jour', (int) $defauts['messages_jour']);
    $u->postJson(LIC_BASE . '/plafonds', ['invitations_jour' => 3, 'invitations_semaine' => 12, 'messages_jour' => 4, 'notes_mois' => 1, 'jours_ouvres_seulement' => true])->assertOk();
    $u->getJson(LIC_BASE . '/file')->assertOk()->assertJsonPath('plafonds', [
        'invitations_jour' => 3, 'invitations_semaine' => 12, 'messages_jour' => 4, 'notes_mois' => 1, 'jours_ouvres_seulement' => true,
    ]);
});

test('plus tard depuis la file : sort de la file, date de retour posée, revient à la date ; une personne opposée ne revient jamais', function () {
    Carbon::setTestNow('2026-11-10 10:00:00'); // un mardi
    foreach (LIC_MODES as $mode) {
        $this->espace = $this->espace(true);
        $this->proprio = $this->compte($this->espace, 'owner');
        $ws = $this->espace->id;
        $p = licProspect($ws, $this->proprio->id, ['linkedin_slug' => 'exemple-plus-tard-' . $mode]);
        $oppose = licProspect($ws, $this->proprio->id, ['linkedin_slug' => 'exemple-reporte-oppose-' . $mode]);
        licSous($mode);
        foreach ([$p, $oppose] as $id) {
            $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$id}/gestes", ['geste' => 'plus_tard'], ['Idempotency-Key' => licCle()])
                ->assertOk()->assertJsonPath('etat', 'plus_tard')->assertJsonPath('sans_effet', false);
        }
        expect($this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->json('prospects'))->toBe([], $mode);
        DB::statement('RESET ROLE');
        expect((string) DB::table('pl_prospects')->where('id', $p)->value('relance_le'))->toBe('2026-12-01', $mode);

        (new RegistreOppositionLinkedin)->inscrire($ws, 'exemple-reporte-oppose-' . $mode, 'opposition fictive', 'le fondateur', 'manuel');
        Carbon::setTestNow('2026-12-01 10:00:00');
        licSous($mode);
        expect(array_column($this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->json('prospects'), 'id'))->toBe([$p], $mode);
        expect(licVoir($ws, 'pl_prospects', ['id' => $oppose, 'etat' => 'ecarte']))->toBe(1, $mode);
        Carbon::setTestNow('2026-11-10 10:00:00');
    }
    Carbon::setTestNow();
});

test('plus tard après un premier contact : jamais remis dans la file des invitations', function () {
    Carbon::setTestNow('2026-11-10 10:00:00');
    $p = licProspect($this->espace->id, $this->proprio->id, ['etat' => 'message_envoye']);
    $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$p}/gestes", ['geste' => 'plus_tard'], ['Idempotency-Key' => licCle()])->assertOk();
    Carbon::setTestNow('2026-12-15 10:00:00');
    expect($this->actingAs($this->proprio)->getJson(LIC_BASE . '/file')->assertOk()->json('prospects'))->toBe([])
        ->and(DB::table('pl_prospects')->where('id', $p)->value('etat'))->toBe('plus_tard');
    Carbon::setTestNow();
});

test('en cours : les prospects après invitation, avec les seuls gestes qui ont un effet ; ni opposé, ni autre expéditeur, ni jamais contacté', function () {
    foreach (LIC_MODES as $mode) {
        $this->espace = $this->espace(true);
        $this->proprio = $this->compte($this->espace, 'owner');
        $ws = $this->espace->id;
        $invite = licProspect($ws, $this->proprio->id, ['etat' => 'invite']);
        $message = licProspect($ws, $this->proprio->id, ['etat' => 'message_envoye']);
        $rdv = licProspect($ws, $this->proprio->id, ['etat' => 'rdv']);
        $oppose = licProspect($ws, $this->proprio->id, ['etat' => 'invite', 'linkedin_slug' => 'exemple-cours-oppose-' . $mode]);
        (new RegistreOppositionLinkedin)->inscrire($ws, 'exemple-cours-oppose-' . $mode, 'opposition fictive', 'le fondateur', 'manuel');
        licProspect($ws, $this->compte($this->espace, 'owner')->id, ['etat' => 'invite']); // autre expéditeur
        licProspect($ws, $this->proprio->id, ['etat' => 'en_file']);
        licProspect($ws, $this->proprio->id, ['etat' => 'clos']);
        $jamaisContacte = licProspect($ws, $this->proprio->id);
        licSous($mode);
        $this->actingAs($this->proprio)->postJson(LIC_BASE . "/prospects/{$jamaisContacte}/gestes", ['geste' => 'plus_tard'], ['Idempotency-Key' => licCle()])->assertOk();
        $lus = collect($this->actingAs($this->proprio)->getJson(LIC_BASE . '/en-cours')->assertOk()->assertJsonPath('raison', null)->json('prospects'))->keyBy('id');
        expect($lus->keys()->sort()->values()->all())->toBe(collect([$invite, $message, $rdv])->sort()->values()->all(), $mode)
            ->and($lus[$invite]['gestes'])->toBe(['invitation_acceptee', 'message_fait', 'a_repondu', 'invitation_retiree', 'interesse', 'rdv_pris', 'non', 'hors_cible'])
            ->and($lus[$message]['gestes'])->toBe(['a_repondu', 'plus_tard', 'interesse', 'rdv_pris', 'non', 'hors_cible'])
            ->and($lus[$rdv]['gestes'])->toBe(['non', 'hors_cible'])
            ->and(licVoir($ws, 'pl_prospects', ['id' => $oppose, 'etat' => 'ecarte']))->toBe(1, $mode);
        DB::statement('RESET ROLE');
    }
});

test('en cours : sous arrêt ou « à ne pas démarcher », pas de « Message fait » ; les réponses restent notables', function () {
    $ws = $this->espace->id;
    $p = licProspect($ws, $this->proprio->id, ['etat' => 'connecte', 'siren' => '920000007']);
    NePasDemarcher::recevoir($ws, [['siren' => '920000007', 'siret' => null, 'fin_le' => null]]);
    $u = $this->actingAs($this->proprio);
    $u->getJson(LIC_BASE . '/en-cours')->assertOk()->assertJsonPath('prospects.0.ne_pas_demarcher', true)
        ->assertJsonPath('prospects.0.gestes', ['a_repondu', 'interesse', 'rdv_pris', 'non', 'hors_cible']);
    $q = licProspect($ws, $this->proprio->id, ['etat' => 'connecte']);
    $u->postJson(LIC_BASE . '/arret', ['motif' => 'arret volontaire de test'])->assertOk();
    $lus = collect($u->getJson(LIC_BASE . '/en-cours')->assertOk()->assertJsonPath('arret', true)->json('prospects'))->keyBy('id');
    expect($lus[$q]['gestes'])->toBe(['a_repondu', 'interesse', 'rdv_pris', 'non', 'hors_cible'])->and($lus->has($p))->toBeTrue();
});

test('en cours : registre illisible ⇒ personne ; module éteint 404 ; non-propriétaire 403', function () {
    licProspect($this->espace->id, $this->proprio->id, ['etat' => 'invite']);
    DB::statement('ALTER TABLE envoi_oppositions_linkedin RENAME TO envoi_oppositions_linkedin_x');
    $this->actingAs($this->proprio)->getJson(LIC_BASE . '/en-cours')->assertOk()->assertJsonPath('prospects', [])->assertJsonPath('raison', 'controle_illisible');
    DB::statement('ALTER TABLE envoi_oppositions_linkedin_x RENAME TO envoi_oppositions_linkedin');
    $this->actingAs($this->compte($this->espace, 'admin'))->getJson(LIC_BASE . '/en-cours')->assertForbidden();
    config(['prospection_linkedin.active' => false]);
    $this->actingAs($this->proprio)->getJson(LIC_BASE . '/en-cours')->assertNotFound();
});

test('en cours : des reports jamais contactés ne prennent la place d’aucune personne contactée', function () {
    $ws = $this->espace->id;
    $contactee = licProspect($ws, $this->proprio->id, ['etat' => 'invite', 'maj_le' => now()->subMonth()]);
    foreach (range(1, 201) as $i) {
        licProspect($ws, $this->proprio->id, ['etat' => 'plus_tard']);
    }
    $this->actingAs($this->proprio)->getJson(LIC_BASE . '/en-cours')->assertOk()
        ->assertJsonCount(1, 'prospects')->assertJsonPath('prospects.0.id', $contactee)->assertJsonPath('tronque', false);
});
