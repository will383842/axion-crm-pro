<?php

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\LectureRegistre;
use App\Envoi\Registre\MasquageRegistre;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;

/* Envoi M2 PR-6 — lecture du registre, masquage, export d'accès. Données fictives (exemple.test), aucun envoi réel. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const LMR_PERSONNE = 'destinataire@exemple.test';
const LMR_TEXTE = "Bonjour,\nVoici l'offre.\nSe désinscrire : https://app.exemple.test/desinscription/jeton123\nList-Unsubscribe: <https://app.exemple.test/desinscription/jeton123>\nCordialement";

beforeEach(function () {
    config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']);
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    $this->operateur = $this->compte($this->ws, 'operator');
    $this->lecteur = $this->compte($this->ws, 'viewer');
    $this->admin = $this->compte($this->ws, 'admin');
});

/** Un envoi chiffré dans le registre ; renvoie l'identifiant du contenu. */
function lmrEnvoi(Workspace $ws, User $auteur, string $origine = 'campagne', string $personne = LMR_PERSONNE, ?string $objetBrut = null, ?string $empreinte = null): string
{
    $coffre = app(CoffreClesPersonnes::class);
    $depart = (string) Str::uuid();
    $contenu = (string) Str::uuid();
    $emp = $empreinte ?? EmpreinteRegistre::calculer($ws->id, $personne);
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws->id, 'user_id' => $auteur->id, 'cle_depart' => 'cle-' . $depart,
        'empreinte_destinataire' => $emp, 'empreinte_message' => hash('sha256', $depart)]);
    DB::table('envoi_contenus_envoyes')->insert(['id' => $contenu, 'workspace_id' => $ws->id, 'depart_id' => $depart,
        'objet_chiffre' => $objetBrut ?? $coffre->chiffrer($ws->id, $personne, 'Objet de test'), 'texte_chiffre' => $coffre->chiffrer($ws->id, $personne, LMR_TEXTE)]);
    DB::table('envoi_registre_envois')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws->id, 'depart_id' => $depart,
        'empreinte_destinataire' => $emp, 'contenu_id' => $contenu, 'origine' => $origine]);

    return $contenu;
}

function lmrLire(object $t, User $qui, string $contenu, string $motif = 'relecture', string $personne = LMR_PERSONNE)
{
    return $t->actingAs($qui)->postJson('/api/v1/envoi/registre/contenus/' . $contenu . '/lecture', ['personne' => $personne, 'motif' => $motif]);
}

function lmrExporter(object $t, User $qui, array $corps = ['personne' => LMR_PERSONNE])
{
    return $t->actingAs($qui)->postJson('/api/v1/envoi/registre/export', $corps);
}

/** Vrai si la base refuse l'écriture (point de sauvegarde : la transaction du test reste utilisable). */
function lmrRefuse(Closure $f): bool
{
    DB::statement('SAVEPOINT lmr');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT lmr');

        return false;
    } catch (QueryException) {
        DB::statement('ROLLBACK TO SAVEPOINT lmr');

        return true;
    }
}

test('403 sans contacts.view_pii, aucune ligne de journal', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    lmrLire($this, $this->lecteur, $c)->assertForbidden();
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('boîte externe : l\'objet et le texte pour son seul titulaire, la ligne sans objet pour le propriétaire, sans déchiffrement', function () {
    $c = lmrEnvoi($this->ws, $this->operateur, 'boite_externe');
    lmrLire($this, $this->owner, $c)->assertOk()->assertJsonPath('data.statut', 'masque')->assertJsonPath('data.message', LectureRegistre::RESERVE)
        ->assertJsonPath('data.objet', null)->assertJsonPath('data.texte', null);
    lmrLire($this, $this->owner, $c, 'relecture', 'autre@exemple.test')->assertNotFound();
    lmrLire($this, $this->admin, $c)->assertForbidden();
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
    lmrLire($this, $this->operateur, $c)->assertOk()->assertJsonPath('data.texte', fn ($t) => str_contains((string) $t, 'Voici l\'offre'));
    lmrLire($this, $this->lecteur, $c)->assertForbidden();
});

test('une ligne de journal par lecture, sans le texte, motif obligatoire', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    lmrLire($this, $this->operateur, $c, '')->assertStatus(422);
    lmrLire($this, $this->operateur, $c, 'contrôle qualité')->assertOk();
    lmrLire($this, $this->owner, $c)->assertOk();
    $lignes = DB::table('envoi_lectures_contenu')->orderBy('lu_le')->get();
    expect($lignes)->toHaveCount(2)
        ->and($lignes[0]->user_id)->toBe($this->operateur->id)->and($lignes[0]->contenu_id)->toBe($c)->and($lignes[0]->motif)->toBe('contrôle qualité')
        ->and(json_encode($lignes))->not->toContain('Voici')->not->toContain('Objet de test');
});

test('liens de désinscription et en-tête List-Unsubscribe retirés du texte renvoyé', function () {
    $texte = (string) lmrLire($this, $this->operateur, lmrEnvoi($this->ws, $this->operateur))->assertOk()->json('data.texte');
    expect($texte)->toContain('Voici l\'offre')->toContain('Cordialement')
        ->not->toContain('desinscription')->not->toContain('List-Unsubscribe');
});

test('contenu masqué illisible : « contenu masqué », jamais déchiffré, jamais journalisé', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    expect(app(MasquageRegistre::class)->masquer($this->ws->id, $c, $this->owner->id, 'demande de la personne'))->toBeTrue()
        ->and(app(MasquageRegistre::class)->masquer($this->ws->id, $c, $this->owner->id, 'deuxième fois'))->toBeFalse()
        ->and(fn () => app(MasquageRegistre::class)->masquer($this->ws->id, $c, $this->owner->id, ' '))->toThrow(InvalidArgumentException::class);
    lmrLire($this, $this->operateur, $c)->assertOk()->assertJsonPath('data.statut', 'masque')
        ->assertJsonPath('data.message', 'contenu masqué')->assertJsonPath('data.texte', null)->assertJsonPath('data.objet', null);
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0)
        ->and(DB::table('envoi_contenus_envoyes')->where('id', $c)->value('masque_motif'))->toBe('demande de la personne');
});

test('export d\'accès conforme à l\'openapi, limité à la personne, droits par ligne', function () {
    lmrEnvoi($this->ws, $this->operateur);
    lmrEnvoi($this->ws, $this->operateur, 'boite_externe');
    lmrEnvoi($this->ws, $this->operateur, 'campagne', 'autre@exemple.test');
    lmrExporter($this, $this->lecteur)->assertForbidden();
    lmrExporter($this, $this->owner, [])->assertStatus(422);
    $r = lmrExporter($this, $this->owner)->assertOk();
    expect($r->json('data'))->toHaveCount(2)
        ->and(ContratOpenApiEnvoi::ecartsReponse('registre.yaml', '/envoi/registre/export', 'post', 200, $r->json()))->toBe([])
        ->and(collect($r->json('data'))->pluck('objet', 'origine')->all())->toBe(['campagne' => 'Objet de test', 'boite_externe' => null])
        ->and(collect($r->json('data'))->pluck('statut', 'origine')->all())->toBe(['campagne' => 'ok', 'boite_externe' => 'sans_droit']);
    $lu = lmrLire($this, $this->owner, lmrEnvoi($this->ws, $this->operateur))->assertOk()->json();
    expect(ContratOpenApiEnvoi::ecartsReponse('registre.yaml', '/envoi/registre/contenus/{id}/lecture', 'post', 200, $lu))->toBe([]);
});

test('architecture : aucun déchiffrement ni lecture du texte chiffré hors LectureRegistre', function () {
    $hors = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        $nom = str_replace('\\', '/', (string) $f);
        $src = $f->getExtension() === 'php' ? (string) file_get_contents((string) $f) : '';
        $coffre = str_contains($src, 'CoffreClesPersonnes') && str_contains($src, '->dechiffrer(');
        // PR-8 : le séquenceur ÉCRIT le contenu chiffré ; toute autre mention de la table chez lui (lecture, mise à jour) reste interdite.
        $src = str_ends_with($nom, 'Envoi/Sequence/Sequenceur.php') ? str_replace("DB::table('envoi_contenus_envoyes')->insert([", '', $src) : $src;
        $table = str_contains($src, 'envoi_contenus_envoyes') && ! str_ends_with($nom, 'Envoi/Registre/MasquageRegistre.php');
        if (($coffre || $table)
            && ! str_ends_with($nom, 'Envoi/Registre/LectureRegistre.php') && ! str_ends_with($nom, 'Envoi/Chiffrement/CoffreClesPersonnes.php')) {
            $hors[] = $nom;
        }
    }
    expect($hors)->toBe([])->and(file_exists(app_path('Envoi/Registre/LectureRegistre.php')))->toBeTrue();
});

test('l\'adresse et le motif ne sont lus que dans le corps : en query string ils sont ignorés (422)', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    $this->actingAs($this->operateur)->postJson('/api/v1/envoi/registre/contenus/' . $c . '/lecture?' . http_build_query(['personne' => LMR_PERSONNE, 'motif' => 'relecture']))->assertStatus(422);
    $this->actingAs($this->owner)->postJson('/api/v1/envoi/registre/export?' . http_build_query(['personne' => LMR_PERSONNE]))->assertStatus(422);
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('isolation entre espaces : un contenu d\'un autre espace donne 404 et l\'export ne voit rien de l\'autre espace', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    $autre = $this->espace(true);
    $ownerB = $this->compte($autre, 'owner');
    lmrLire($this, $ownerB, $c)->assertNotFound();
    expect(lmrExporter($this, $ownerB)->assertOk()->json('data'))->toBe([])
        ->and(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('personne qui ne correspond pas : 404 sans aucune ligne de journal (pour qui a le droit)', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    lmrLire($this, $this->operateur, $c, 'relecture', 'une-autre@exemple.test')->assertNotFound();
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('sans droit, la réponse ne dépend pas de l\'adresse proposée : 403 pour la bonne comme pour la mauvaise (aucun test d\'adresse possible)', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    lmrLire($this, $this->lecteur, $c, 'relecture', LMR_PERSONNE)->assertForbidden();
    lmrLire($this, $this->lecteur, $c, 'relecture', 'une-autre@exemple.test')->assertForbidden();
    lmrLire($this, $this->lecteur, (string) Str::uuid(), 'relecture', LMR_PERSONNE)->assertNotFound();
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('clé détruite : statut cle_detruite, aucun texte, aucune ligne de journal des lectures', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    expect(app(CoffreClesPersonnes::class)->detruire($this->ws->id, LMR_PERSONNE, 'decision-fictive-2026', $this->owner->id))->toBe(1);
    lmrLire($this, $this->operateur, $c)->assertOk()->assertJsonPath('data.statut', 'cle_detruite')->assertJsonPath('data.texte', null)->assertJsonPath('data.objet', null);
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('chiffré illisible : statut illisible (pas de 500), aucune ligne de journal ; l\'export continue pour les autres lignes', function () {
    $mauvais = lmrEnvoi($this->ws, $this->operateur, 'campagne', LMR_PERSONNE, 'pas-du-base64!');
    lmrEnvoi($this->ws, $this->operateur);
    lmrLire($this, $this->operateur, $mauvais)->assertOk()->assertJsonPath('data.statut', 'illisible')->assertJsonPath('data.texte', null);
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
    $r = lmrExporter($this, $this->owner)->assertOk();
    expect(collect($r->json('data'))->pluck('statut')->sort()->values()->all())->toBe(['illisible', 'ok'])
        ->and(ContratOpenApiEnvoi::ecartsReponse('registre.yaml', '/envoi/registre/export', 'post', 200, $r->json()))->toBe([])
        ->and(DB::table('envoi_lectures_contenu')->count())->toBe(1);
});

test('l\'export ne lit que l\'objet : toutes les lignes du journal ont la portée « objet », même avec le droit sur le texte', function () {
    lmrEnvoi($this->ws, $this->operateur);                    // campagne : le propriétaire a le droit sur le texte
    lmrEnvoi($this->ws, $this->owner, 'boite_externe');       // sa propre boîte : objet lu
    lmrEnvoi($this->ws, $this->operateur, 'boite_externe');   // la boîte d'un autre : rien n'est déchiffré, donc rien au journal
    lmrExporter($this, $this->owner)->assertOk();
    expect(DB::table('envoi_lectures_contenu')->pluck('portee')->all())->toBe(['objet', 'objet']);
    lmrLire($this, $this->owner, lmrEnvoi($this->ws, $this->operateur))->assertOk();   // une lecture unitaire garde sa portée complète
    expect(DB::table('envoi_lectures_contenu')->where('portee', 'objet_texte')->count())->toBe(1);
});

test('boîte externe lue par un admin qui n\'en est pas l\'auteur (contacts.view_pii sans workspaces.manage) : 403', function () {
    setPermissionsTeamId($this->ws->id);
    expect($this->admin->can('contacts.view_pii'))->toBeTrue()->and($this->admin->can('workspaces.manage'))->toBeFalse();
    $c = lmrEnvoi($this->ws, $this->operateur, 'boite_externe');
    lmrLire($this, $this->admin, $c)->assertForbidden();
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('masquage : une ligne au journal des commandes (qui, quel contenu), sans le motif en clair', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    app(MasquageRegistre::class)->masquer($this->ws->id, $c, $this->owner->id, 'demande très particulière');
    app(MasquageRegistre::class)->masquer($this->ws->id, $c, $this->owner->id, 'deuxième fois');   // déjà masqué : rien de plus
    $lignes = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws->id)->where('commande', 'masquage_contenu_registre')->get();
    expect($lignes)->toHaveCount(1)->and(json_encode($lignes))->toContain($c)->not->toContain('très particulière');
});

test('base : un masquage exige un auteur connu et un motif de 1 à 200 caractères (CHECK + clé étrangère)', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    $masquer = fn (array $v) => fn () => WorkspaceContext::run($this->ws->id, fn () => DB::table('envoi_contenus_envoyes')->where('id', $c)->update(['masque_le' => now()] + $v));
    expect(lmrRefuse($masquer([])))->toBeTrue()                                                                          // ni auteur ni motif
        ->and(lmrRefuse($masquer(['masque_par' => $this->owner->id])))->toBeTrue()                                       // pas de motif
        ->and(lmrRefuse($masquer(['masque_par' => $this->owner->id, 'masque_motif' => '   '])))->toBeTrue()              // motif vide
        ->and(lmrRefuse($masquer(['masque_par' => $this->owner->id, 'masque_motif' => str_repeat('x', 201)])))->toBeTrue() // trop long
        ->and(lmrRefuse($masquer(['masque_par' => (string) Str::uuid(), 'masque_motif' => 'ok'])))->toBeTrue()            // auteur inconnu
        ->and(lmrRefuse($masquer(['masque_par' => $this->owner->id, 'masque_motif' => 'ok'])))->toBeFalse();
});

test('liens de désinscription en HTML : l\'ancre entière (adresse et texte du lien) est retirée', function () {
    $nettoye = LectureRegistre::nettoyer("Bonjour\n<a href=\"https://app.exemple.test/desinscription/jeton123\">Se désinscrire</a>\n<a href='https://app.exemple.test/unsubscribe?t=1'>Unsubscribe</a>\nCordialement");
    expect($nettoye)->toContain('Bonjour')->toContain('Cordialement')
        ->not->toContain('Se désinscrire')->not->toContain('Unsubscribe')->not->toContain('jeton123')->not->toContain('<a ');
});

test('empreinte HMAC : une ligne écrite avec le sha256 nu de l\'adresse n\'est ni lue (404) ni exportée', function () {
    $c = lmrEnvoi($this->ws, $this->operateur, 'campagne', LMR_PERSONNE, null, ListeSuppression::empreinte(LMR_PERSONNE));
    lmrLire($this, $this->owner, $c)->assertNotFound();
    expect(lmrExporter($this, $this->owner)->assertOk()->json('data'))->toBe([])
        ->and(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('empreinte HMAC : la ligne écrite avec EmpreinteRegistre de l\'espace est lue et exportée', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    expect(DB::table('envoi_registre_envois')->where('contenu_id', $c)->value('empreinte_destinataire'))
        ->toBe(EmpreinteRegistre::calculer($this->ws->id, LMR_PERSONNE));
    lmrLire($this, $this->owner, $c)->assertOk()->assertJsonPath('data.statut', 'ok');
    expect(lmrExporter($this, $this->owner)->assertOk()->json('data'))->toHaveCount(1);
});

test('rejouer 000500 après 000600 : le rôle applicatif garde UPDATE sur masque_le, masque_par et masque_motif (verdict #978, point 4)', function () {
    $role = (string) config('database.connections.pgsql_app.username');
    (require database_path('migrations/2026_12_22_000500_envoi_registre.php'))->up();
    $droit = fn (string $col) => DB::selectOne("SELECT has_column_privilege(?, 'envoi_contenus_envoyes', ?, 'UPDATE') AS u", [$role, $col])->u;
    expect($droit('masque_le'))->toBeTrue()->and($droit('masque_par'))->toBeTrue()->and($droit('masque_motif'))->toBeTrue()
        ->and($droit('texte_chiffre'))->toBeFalse();
});

test('sans clé d\'empreinte configurée : 500 fermé (lecture et export), rien déchiffré ni journalisé', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    config(['envoi.cle_empreinte_personnes' => '']);
    $r = lmrLire($this, $this->operateur, $c);
    $r->assertStatus(500);
    expect($r->getContent())->not->toContain('Voici')->not->toContain('Objet de test');
    lmrExporter($this, $this->operateur)->assertStatus(500);
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});
