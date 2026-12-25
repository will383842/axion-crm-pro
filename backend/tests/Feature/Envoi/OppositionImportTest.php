<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Conformite\ImportOppositions;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Exceptions\DelaiRequeteDepassee;
use App\Http\Controllers\Api\EnvoiOppositionImportController;
use App\Http\Middleware\AuditHashChainLogger;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\EspaceValide;

/**
 * P1-LN-B — POST /envoi/opposition/import (D8) : simulation puis confirmation, corps JSON, propriétaire seul.
 * Données fictives (*.example.test). Le CSV n'est jamais écrit sur disque ni dans un journal.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const IMP_URI = '/api/v1/envoi/opposition/import';

beforeEach(function () {
    $this->espace = $this->espace(true);
    $this->proprio = $this->compte($this->espace, 'owner');
});

/** @return array<string,mixed> */
function impSimuler(object $t, string $csv, int $statut = 200): array
{
    return $t->actingAs($t->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => $csv])->assertStatus($statut)->json();
}

function impConfirmer(object $t, string $csv, ?string $jeton): TestResponse
{
    return $t->actingAs($t->proprio)->postJson(IMP_URI, ['etape' => 'confirmation', 'contenu' => $csv, 'jeton' => $jeton]);
}

function impRegistre(object $t): int
{
    return DB::table('envoi_oppositions_registre')->where('workspace_id', $t->espace->id)->count();
}

/** @return list<string> tous les fichiers et dossiers sous $racine (parcours récursif) */
function impArbre(string $racine): array
{
    $liste = [];
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            $liste[] = $f->getPathname();
        }
    } catch (\Throwable) {
    }

    return $liste;
}

function impEvenements(): int
{
    return DB::table('crm_outbound_events')->where('event_type', 'consent_optout')->count();
}

test('propriétaire seul ; 401 sans session ; 403 pour les autres rôles', function () {
    $corps = ['etape' => 'simulation', 'contenu' => "a@clients.example.test\n"];
    $this->postJson(IMP_URI, $corps)->assertUnauthorized();
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($this->espace, $role))->postJson(IMP_URI, $corps)->assertForbidden();
    }
});

test('simulation : compte sans écrire, sans adresse dans la réponse, jeton rendu', function () {
    $csv = "alice@clients.example.test\nsociete.example.invalid\nbob@gmail.com\n=cmd@clients.example.test\n";
    $r = impSimuler($this, $csv);
    expect($r['etape'])->toBe('simulation')->and($r['valides'])->toBe(3)->and($r['deja_presentes'])->toBe(0)
        ->and($r['refusees'])->toHaveCount(1)->and($r['refusees'][0]['ligne'])->toBe(4)
        ->and($r['refusees'][0]['motif'])->toBe('caractère de tête refusé')->and($r['jeton'])->toBeString();
    $brut = json_encode($r);
    expect($brut)->not->toContain('alice')->not->toContain('@')->not->toContain('clients.example');
    expect(impRegistre($this))->toBe(0)->and(DB::table('envoi_oppositions_imports')->where('workspace_id', $this->espace->id)->count())->toBe(0);
});

test('lignes refusées avec numéro et motif : = + - @ tabulation CR, domaine grand public', function () {
    $csv = "=a@x.example.test\n+b@x.example.test\n-c@x.example.test\n@d.example.test\n\te@x.example.test\n\rf@x.example.test\ngmail.com\nok@x.example.test\n";
    $r = impSimuler($this, $csv);
    expect(array_column($r['refusees'], 'ligne'))->toBe([1, 2, 3, 4, 5, 6, 7])->and($r['valides'])->toBe(1);
    expect($r['refusees'][6]['motif'])->toContain('grand public');
    foreach ($r['refusees'] as $l) {
        expect($l['motif'])->not->toContain('@')->not->toContain('x.example');
    }
});

test('5 001 lignes ou plus d’un Mo ⇒ 422', function () {
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => str_repeat("a@c.example.test\n", 5001)])->assertStatus(422);
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => str_repeat('x', 1048577)])->assertStatus(422);
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => str_repeat("a@c.example.test\n", 5000)])->assertOk();
});

test('multipart refusé : le contrôleur ne lit jamais de fichier', function () {
    $src = (string) file_get_contents(app_path('Http/Controllers/Api/EnvoiOppositionImportController.php'));
    expect($src)->not->toContain('->file(')->not->toContain('allFiles')->not->toContain('Storage::')->not->toContain('file_put_contents');
});

test('confirmation sans jeton, jeton inconnu, jeton d’un autre utilisateur ⇒ 409, rien d’écrit', function () {
    $csv = "a@clients.example.test\n";
    impConfirmer($this, $csv, null)->assertStatus(409);
    impConfirmer($this, $csv, (string) Str::uuid())->assertStatus(409);
    $jeton = impSimuler($this, $csv)['jeton'];
    $autre = $this->compte($this->espace, 'owner');
    $this->actingAs($autre)->postJson(IMP_URI, ['etape' => 'confirmation', 'contenu' => $csv, 'jeton' => $jeton])->assertStatus(409);
    expect(impRegistre($this))->toBe(0);
});

test('contenu différent ⇒ 409, rien d’écrit', function () {
    $jeton = impSimuler($this, "a@clients.example.test\n")['jeton'];
    impConfirmer($this, "b@clients.example.test\n", $jeton)->assertStatus(409);
    expect(impRegistre($this))->toBe(0);
});

test('contenu modifié d’un seul octet (casse, blanc final, saut de ligne) ⇒ 409 : l’empreinte est celle du texte brut', function () {
    $csv = "a@clients.example.test\n";
    foreach (["A@clients.example.test\n", 'a@clients.example.test', "a@clients.example.test\n\n", " a@clients.example.test\n", "a@clients.example.test \n"] as $variante) {
        $jeton = impSimuler($this, $csv)['jeton'];
        impConfirmer($this, $variante, $jeton)->assertStatus(409);
    }
    expect(impRegistre($this))->toBe(0);
    $jeton = impSimuler($this, $csv)['jeton'];
    impConfirmer($this, $csv, $jeton)->assertOk();
});

test('fichier commençant par des lignes vides : la ligne refusée garde son vrai numéro (pas de rognage du champ contenu)', function () {
    $r = impSimuler($this, "\n\n=a@x.example.test\nok@x.example.test\n");
    expect($r['refusees'])->toHaveCount(1)->and($r['refusees'][0]['ligne'])->toBe(3)->and($r['valides'])->toBe(1);
});

test('tabulation en tête de la ligne 1 ⇒ refusée (jamais rognée en silence)', function () {
    $r = impSimuler($this, "\te@x.example.test\nok@x.example.test\n");
    expect(array_column($r['refusees'], 'ligne'))->toBe([1])->and($r['valides'])->toBe(1);
});

test('1 048 577 octets finissant par un saut de ligne ⇒ 422 (le plafond ne se contourne pas d’un octet)', function () {
    $contenu = str_repeat('x', 1048576) . "\n";
    expect(strlen($contenu))->toBe(1048577);
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => $contenu])->assertStatus(422);
});

test('valeur entre guillemets commençant par = ⇒ refusée', function () {
    $r = impSimuler($this, "\"=a@x.example.test\"\nok@x.example.test\n");
    expect(array_column($r['refusees'], 'ligne'))->toBe([1])->and($r['valides'])->toBe(1);
});

test('refus avant le contrôleur (403) : payload_hash ne dépend ni du contenu ni du jeton (pas d’oracle par dictionnaire)', function () {
    $csv = "seule@clients.example.test\n";
    $this->actingAs($this->compte($this->espace, 'admin'))->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => $csv])->assertForbidden();
    $l = DB::table('audit_logs')->where('path', 'like', '%opposition/import%')->first();
    expect($l)->not->toBeNull();
    expect($l->payload_hash)->not->toBe(AuditHashChainLogger::empreinteDuCorps(['etape' => 'simulation', 'contenu' => $csv]));
    expect($l->payload_hash)->toBe(AuditHashChainLogger::empreinteDuCorps(['etape' => 'simulation']));
});

test('422 : une ligne d’audit propre est écrite (statut, sans contenu ni adresse)', function () {
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => str_repeat('secretx', 200000)])->assertStatus(422);
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'nimporte', 'contenu' => 'secretx'])->assertStatus(422);
    $lignes = DB::table('audit_logs')->where('path', 'like', '%opposition/import%')->get();
    expect($lignes)->toHaveCount(2);
    foreach ($lignes as $l) {
        expect($l->status_code)->toBe(422)->and(json_encode($l))->not->toContain('secret');
    }
});

test('jeton expiré (15 min) ⇒ 409', function () {
    $jeton = impSimuler($this, "a@clients.example.test\n")['jeton'];
    Cache::forget(ImportOppositions::PREFIXE_CLE . $jeton);
    impConfirmer($this, "a@clients.example.test\n", $jeton)->assertStatus(409);
});

test('confirmation : écrit registre, email_suppressions, opt_out, import_id, motif sans @ ; jeton à usage unique', function () {
    $csv = "alice@clients.example.test\nALICE@clients.example.test\nsociete.example.invalid\n";
    $jeton = impSimuler($this, $csv)['jeton'];
    $r = impConfirmer($this, $csv, $jeton)->assertOk()->json();
    expect($r['etape'])->toBe('confirmation')->and($r['valides'])->toBe(2)->and($r['deja_presentes'])->toBe(1)->and($r['import_id'])->toBeString();
    expect(json_encode($r))->not->toContain('alice');
    $lignes = DB::table('envoi_oppositions_registre')->where('workspace_id', $this->espace->id)->get();
    expect($lignes)->toHaveCount(2);
    foreach ($lignes as $l) {
        expect($l->import_id)->toBe($r['import_id'])->and($l->source)->toBe('manuel')->and($l->motif)->toBe('import ' . $r['import_id'])->and($l->motif)->not->toContain('@');
    }
    $emp = ListeSuppression::empreinte('alice@clients.example.test');
    expect(DB::table('email_suppressions')->where('email_hash', $emp)->exists())->toBeTrue()
        ->and(DB::table('opt_out')->where('email_hash', $emp)->exists())->toBeTrue();
    $imp = DB::table('envoi_oppositions_imports')->first();
    expect($imp->nb_adresses)->toBe(1)->and($imp->nb_domaines)->toBe(1);
    impConfirmer($this, $csv, $jeton)->assertStatus(409); // jeton consommé
    expect(impRegistre($this))->toBe(2);
});

test('déjà présentes : aucune ligne en double', function () {
    (new RegistreOppositionManuel)->inscrire($this->espace->id, 'domaine', 'societe.example.invalid', 'test', 'u');
    $csv = "societe.example.invalid\nnouveau@clients.example.test\n";
    $r = impSimuler($this, $csv);
    expect($r['valides'])->toBe(1)->and($r['deja_presentes'])->toBe(1);
    impConfirmer($this, $csv, $r['jeton'])->assertOk();
    expect(impRegistre($this))->toBe(2);
});

test('aucune ligne audit_logs ne porte l’empreinte du corps ; la ligne propre ne contient ni contenu, ni jeton, ni adresse', function () {
    $csv = "seule@clients.example.test\n";
    $corpsS = ['etape' => 'simulation', 'contenu' => $csv];
    $jeton = impSimuler($this, $csv)['jeton'];
    $corpsC = ['etape' => 'confirmation', 'contenu' => $csv, 'jeton' => $jeton];
    impConfirmer($this, $csv, $jeton)->assertOk();
    $interdits = [AuditHashChainLogger::empreinteDuCorps($corpsS), AuditHashChainLogger::empreinteDuCorps($corpsC)];
    $lignes = DB::table('audit_logs')->where('path', 'like', '%opposition/import%')->get();
    expect($lignes)->toHaveCount(2);
    foreach ($lignes as $l) {
        expect($interdits)->not->toContain($l->payload_hash);
        expect(json_encode($l))->not->toContain('seule')->not->toContain($jeton)->not->toContain('contenu')->not->toContain('@');
    }
});

test('le CSV n’est écrit ni sur disque ni dans un journal (aucun niveau, message ou contexte)', function () {
    $avant = [impArbre(sys_get_temp_dir()), impArbre(storage_path())];
    // Écoute réelle de TOUT message journalisé, quel que soit le niveau et le canal (Log::spy() ne contrôlait qu'un niveau).
    $journalises = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journalises) {
        $journalises[] = $m->level . ' ' . $m->message . ' ' . json_encode($m->context);
    });
    $csv = "secret-unique@clients.example.test\n";
    $jeton = impSimuler($this, $csv)['jeton'];
    // le cache ne garde jamais le contenu : lu juste après la simulation (avant l'oubli du jeton à la confirmation)
    expect(json_encode(Cache::get(ImportOppositions::PREFIXE_CLE . $jeton)))->toContain('empreinte')->not->toContain('secret-unique');
    impConfirmer($this, $csv, $jeton)->assertOk();
    $apres = [impArbre(sys_get_temp_dir()), impArbre(storage_path())];
    foreach ($avant as $i => $a) {
        expect(array_values(array_diff($apres[$i], $a)))->toBe([]);
    }
    foreach ($journalises as $ligne) {
        expect($ligne)->not->toContain('secret-unique');
    }
    foreach (glob(storage_path('logs/*.log')) ?: [] as $f) {
        expect((string) file_get_contents($f))->not->toContain('secret-unique');
    }
});

test('tout ou rien : une erreur en cours d’écriture annule tout, y compris la ligne d’import (le jeton reste utilisable)', function () {
    $csv = "a@clients.example.test\nb@clients.example.test\n";
    $jeton = impSimuler($this, $csv)['jeton'];
    DB::unprepared("CREATE OR REPLACE FUNCTION zz_echec() RETURNS trigger AS \$f\$ BEGIN IF NEW.source = 'registre_manuel' THEN RAISE EXCEPTION 'echec voulu'; END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER zz_echec BEFORE INSERT ON email_suppressions FOR EACH ROW EXECUTE FUNCTION zz_echec()');
    $this->withoutExceptionHandling();
    $leve = false;
    try {
        impConfirmer($this, $csv, $jeton);
    } catch (\Throwable) {
        $leve = true;
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS zz_echec ON email_suppressions');
    }
    $emp = [ListeSuppression::empreinte('a@clients.example.test'), ListeSuppression::empreinte('b@clients.example.test')];
    expect(DB::table('opt_out')->whereIn('email_hash', $emp)->count())->toBe(0)->and(DB::table('email_suppressions')->whereIn('email_hash', $emp)->count())->toBe(0);
    expect(DB::table('audit_logs')->where('path', 'like', '%opposition/import%')->where('status_code', 500)->count())->toBe(1);
    expect($leve)->toBeTrue()->and(impRegistre($this))->toBe(0)->and(DB::table('envoi_oppositions_imports')->where('workspace_id', $this->espace->id)->count())->toBe(0)->and(impEvenements())->toBe(0);
});

test('événements sortants : un par adresse nouvelle, aucun pour une adresse venue du site, émis après le COMMIT, sans verrou restant', function () {
    $venue = 'site@clients.example.test';
    DB::table('opt_out')->insert(['email' => null, 'email_hash' => ListeSuppression::empreinte($venue), 'scope' => 'business', 'source' => 'site-sync:x', 'created_at' => now()]);
    $csv = "{$venue}\nnouvelle@clients.example.test\nsociete.example.invalid\n";
    $jeton = impSimuler($this, $csv)['jeton'];
    $avant = impEvenements();
    impConfirmer($this, $csv, $jeton)->assertOk();
    expect(impEvenements() - $avant)->toBe(1);
    expect(DB::table('crm_outbound_events')->where('email_hash', ListeSuppression::empreinte($venue))->exists())->toBeFalse();
    expect(DB::table('crm_outbound_events')->where('email_hash', ListeSuppression::empreinte('nouvelle@clients.example.test'))->count())->toBe(1);
});

test('l’écriture de lot n’appelle jamais signalerSansBloquer', function () {
    $src = (string) file_get_contents(app_path('Envoi/Conformite/RegistreOppositionManuel.php'));
    preg_match('/function inscrireLot.*?\n    }\n/s', $src, $m);
    expect($m)->not->toBe([])->and($m[0])->not->toContain('signaler')->not->toContain('prevenirLeSite');
});

test('import de 5 000 lignes : 5 000 événements sortants, aucune erreur avalée', function () {
    $csv = '';
    for ($i = 0; $i < 5000; $i++) {
        $csv .= "p{$i}@clients.example.test\n";
    }
    $jeton = impSimuler($this, $csv)['jeton'];
    $avant = impEvenements();
    $r = impConfirmer($this, $csv, $jeton)->assertOk()->json();
    expect($r['valides'])->toBe(5000)->and(impEvenements() - $avant)->toBe(5000);
});

test('deux confirmations avec le même jeton : une connexion déjà passée ⇒ la seconde reçoit 409 (unicité en base)', function () {
    // Espace validé (auto-commit) par une AUTRE connexion, comme PlafondConcurrenceTest : la ligne d'import de la
    // première confirmation y est visible de toutes les connexions ; la seconde viole l'unicité (workspace, jeton).
    $owner = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $owner->table('workspaces')->insert(['id' => $ws, 'name' => 'Conc', 'slug' => 'conc-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    // Une ligne d'import oubliée serait lue par « confirmation : écrit registre… », qui prend la première de la table. APRÈS l'annulation de la
    // transaction du test : si la seconde confirmation passait, cette transaction tiendrait l'espace, et le nettoyage l'attendrait sans fin.
    $this->beforeApplicationDestroyed(static fn () => EspaceValide::retirer($ws));
    $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $ws]);
    $csv = "a@clients.example.test\n";
    $jeton = (string) Str::uuid();
    $owner->table('envoi_oppositions_imports')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $ws, 'auteur' => 'u1', 'empreinte_fichier' => hash('sha256', $csv), 'jeton_simulation' => $jeton,
    ]);
    $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', '']);
    Cache::put(ImportOppositions::PREFIXE_CLE . $jeton, ['utilisateur' => 'u2', 'espace' => $ws, 'empreinte' => hash('sha256', $csv)], 900);
    $import = app(ImportOppositions::class);
    $statut = null;
    $message = '';
    try {
        WorkspaceContext::run($ws, fn () => $import->confirmer($ws, 'u2', $csv, $jeton));
    } catch (HttpException $e) {
        $statut = $e->getStatusCode();
        $message = $e->getMessage();
    }
    // La violation provient bien de la contrainte d'unicité Postgres (SQLSTATE 23505) sur le jeton.
    // Table en FORCE RLS : l'insertion témoin doit se faire sous l'espace (sinon elle échouerait pour une autre raison).
    $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $ws]);
    $sqlstate = null;
    $contrainte = '';
    try {
        $owner->table('envoi_oppositions_imports')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $ws, 'auteur' => 'u3', 'empreinte_fichier' => hash('sha256', 'autre'), 'jeton_simulation' => $jeton,
        ]);
    } catch (QueryException $e) {
        $sqlstate = $e->errorInfo[0] ?? null;
        $contrainte = $e->getMessage();
    } finally {
        $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', '']);
    }
    // Même contrainte que celle dont confirmer() tire son 409 (il teste le nom de l'index dans l'exception levée).
    expect($sqlstate)->toBe('23505')->and($contrainte)->toContain('envoi_oppositions_imports_jeton_unique');
    // 409 venu de l'INSERTION (unicité en base), pas du contrôle de simulation/empreinte
    expect($statut)->toBe(409)->and($message)->toContain('Ce jeton a déjà servi')->not->toContain('Simulation absente');
    expect($owner->table('envoi_oppositions_registre')->where('workspace_id', $ws)->count())->toBe(0);
});

test('caractère de tête : un VT (\\x0B) ou NUL placé avant = est refusé, même s’il serait retiré ensuite par normaliser()', function () {
    $r = impSimuler($this, "\x0B=cmd@x.example.test\n\0+b@x.example.test\n \x0Bd@x.example.test\n\fe@x.example.test\nok@x.example.test\n");
    // Lignes 3 et 4 : le premier caractère non-espace est un VT / un saut de page SUIVI d'une lettre : seul le contrôle sur la valeur brute les refuse.
    expect(array_column($r['refusees'], 'ligne'))->toBe([1, 2, 3, 4])->and($r['valides'])->toBe(1);
});

/** Provoque une violation d'unicité qui N'EST PAS celle du jeton (index de test sur l'empreinte du fichier). */
function impViolationAutre(object $t, string $csv): string
{
    $jeton = impSimuler($t, $csv)['jeton'];
    DB::unprepared('CREATE UNIQUE INDEX zz_autre_unique ON envoi_oppositions_imports (empreinte_fichier)');
    DB::table('envoi_oppositions_imports')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $t->espace->id, 'auteur' => 'u0', 'empreinte_fichier' => hash('sha256', $csv),
        'jeton_simulation' => (string) Str::uuid(),
    ]);

    return $jeton;
}

test('une violation d’unicité d’une autre origine n’est pas traduite en « jeton déjà servi » (relancée, 500)', function () {
    $csv = "autre@clients.example.test\n";
    $jeton = impViolationAutre($this, $csv);
    $r = impConfirmer($this, $csv, $jeton);
    expect($r->getStatusCode())->toBe(500)->and((string) $r->getContent())->not->toContain('jeton déjà servi')->not->toContain('Ce jeton a déjà servi');
    expect(impRegistre($this))->toBe(0);
});

test('une exception en base ne met aucune empreinte ni valeur de la requête dans le journal', function () {
    $journalises = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journalises) {
        $journalises[] = $m->level . ' ' . $m->message . ' ' . json_encode($m->context) . ' ' . ($m->context['exception'] ?? '');
    });
    $csv = "secret-base@clients.example.test\n";
    $jeton = impViolationAutre($this, $csv);
    $interdits = [hash('sha256', $csv), $jeton, 'secret-base', ListeSuppression::empreinte('secret-base@clients.example.test')];
    impConfirmer($this, $csv, $jeton);
    // échec en inscrireLot (trigger) : même exigence
    $csv2 = "secret-lot@clients.example.test\n";
    $jeton2 = impSimuler($this, $csv2)['jeton'];
    DB::unprepared("CREATE OR REPLACE FUNCTION zz_echec() RETURNS trigger AS \$f\$ BEGIN IF NEW.source = 'registre_manuel' THEN RAISE EXCEPTION 'echec voulu'; END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER zz_echec BEFORE INSERT ON email_suppressions FOR EACH ROW EXECUTE FUNCTION zz_echec()');
    impConfirmer($this, $csv2, $jeton2);
    DB::unprepared('DROP TRIGGER IF EXISTS zz_echec ON email_suppressions');
    $interdits = array_merge($interdits, [hash('sha256', $csv2), $jeton2, 'secret-lot', ListeSuppression::empreinte('secret-lot@clients.example.test')]);
    expect($journalises)->not->toBe([]);
    foreach ($journalises as $ligne) {
        foreach ($interdits as $x) {
            expect($ligne)->not->toContain($x);
        }
    }
});

test('route d’import : limiteur dédié, 429 au-delà de 30 requêtes par minute et par compte', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => "a{$i}@clients.example.test\n"])->assertOk();
    }
    $this->actingAs($this->proprio)->postJson(IMP_URI, ['etape' => 'simulation', 'contenu' => "z@clients.example.test\n"])->assertStatus(429);
});

/** Déclencheur sur l'insertion du registre : lève un vrai SQLSTATE (57014 = délai dépassé) ou une erreur ordinaire. */
function impDeclencheurRegistre(string $corps): void
{
    // Le déclencheur est retiré par l'appelant (finally) : voir impRetirerDeclencheurRegistre().
    DB::unprepared("CREATE OR REPLACE FUNCTION zz_echec_c() RETURNS trigger AS \$f\$ BEGIN {$corps} END \$f\$ LANGUAGE plpgsql");
    DB::unprepared('DROP TRIGGER IF EXISTS zz_echec_c ON envoi_oppositions_registre');
    DB::unprepared('CREATE TRIGGER zz_echec_c BEFORE INSERT ON envoi_oppositions_registre FOR EACH ROW EXECUTE FUNCTION zz_echec_c()');
}

function impRetirerDeclencheurRegistre(): void
{
    DB::unprepared('DROP TRIGGER IF EXISTS zz_echec_c ON envoi_oppositions_registre');
    DB::unprepared('DROP FUNCTION IF EXISTS zz_echec_c()');
}

const IMP_DELAI = "RAISE EXCEPTION 'canceling statement due to statement timeout secret-valeur' USING ERRCODE = '57014';";

test('un délai SQL dépassé (57014) pendant l’import reste un 503 « requête trop longue », sans valeur dans la réponse ni dans les journaux', function () {
    $journalises = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journalises) {
        $trace = [];
        $e = $m->context['exception'] ?? null;
        while ($e instanceof \Throwable) {
            $trace[] = get_class($e) . ' ' . $e->getMessage() . ' ' . $e->getCode();
            $e = $e->getPrevious();
        }
        $ctx = $m->context;
        unset($ctx['exception']);
        $journalises[] = $m->level . ' ' . $m->message . ' ' . json_encode($ctx) . ' ' . implode(' | ', $trace);
    });
    $csv = "secret-valeur@clients.example.test\n";
    $jeton = impSimuler($this, $csv)['jeton'];
    impDeclencheurRegistre(IMP_DELAI);
    try {
        $r = impConfirmer($this, $csv, $jeton);
    } finally {
        impRetirerDeclencheurRegistre();
    }

    $r->assertStatus(503)->assertJsonPath('error', 'requete_trop_longue');
    // Les VRAIES valeurs liées du SQL : empreinte de l'adresse, adresse, hash du fichier, jeton.
    $interdits = ['secret-valeur', ListeSuppression::empreinte('secret-valeur@clients.example.test'), hash('sha256', $csv), $jeton, 'SQL:', 'insert into'];
    foreach ($interdits as $x) {
        expect((string) $r->getContent())->not->toContain($x);
        foreach ($journalises as $ligne) {
            expect($ligne)->not->toContain($x);
        }
    }
    expect(impRegistre($this))->toBe(0);
});

test('délai dépassé dans inscrireLot : l’audit enregistre 503 (comme la réponse), avec le message propre à l’import', function () {
    $csv = "delai-audit@clients.example.test\n";
    $jeton = impSimuler($this, $csv)['jeton'];
    impDeclencheurRegistre(IMP_DELAI);
    try {
        $r = impConfirmer($this, $csv, $jeton);
    } finally {
        impRetirerDeclencheurRegistre();
    }
    $r->assertStatus(503)->assertJsonPath('error', 'requete_trop_longue')->assertJsonPath('message', EnvoiOppositionImportController::MESSAGE_DELAI);
    expect((string) $r->json('message'))->not->toContain('recherche');
    $lignes = DB::table('audit_logs')->where('path', 'like', '%opposition/import%')->where('path', 'like', '%confirmation%')->get();
    expect($lignes->pluck('status_code')->all())->toBe([503]);
    expect(json_encode($lignes))->not->toContain('delai-audit')->not->toContain('secret-valeur');
});

test('inscrireLot ne relance jamais la QueryException : exception dédiée de délai, sans SQL ni précédente ; les autres sont masquées', function () {
    $entrees = [['portee' => 'adresse', 'valeur' => 'secret-lot@clients.example.test']];
    $registre = app(RegistreOppositionManuel::class);
    $appel = fn () => WorkspaceContext::run($this->espace->id, fn () => DB::transaction(fn () => $registre->inscrireLot($this->espace->id, (string) Str::uuid(), $entrees, 'm', 'a')));

    try {
        impDeclencheurRegistre(IMP_DELAI);
        try {
            $appel();
            $this->fail('attendu');
        } catch (DelaiRequeteDepassee $e) {
            expect($e->getPrevious())->toBeNull()->and($e->getMessage())->not->toContain('secret')->not->toContain('SQL');
        }

        impDeclencheurRegistre("RAISE EXCEPTION 'echec voulu secret-lot';");
        try {
            $appel();
            $this->fail('attendu');
        } catch (\RuntimeException $e) {
            expect($e->getMessage())->not->toContain('secret')->and($e)->not->toBeInstanceOf(QueryException::class)->not->toBeInstanceOf(DelaiRequeteDepassee::class);
        }
    } finally {
        impRetirerDeclencheurRegistre();
    }
});
