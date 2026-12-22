<?php

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Registre\MasquageRegistre;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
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
});

/** Un envoi chiffré dans le registre ; renvoie l'identifiant du contenu. */
function lmrEnvoi(Workspace $ws, User $auteur, string $origine = 'campagne', string $personne = LMR_PERSONNE): string
{
    $coffre = app(CoffreClesPersonnes::class);
    $depart = (string) Str::uuid();
    $contenu = (string) Str::uuid();
    $emp = ListeSuppression::empreinte($personne);
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws->id, 'user_id' => $auteur->id, 'cle_depart' => 'cle-' . $depart,
        'empreinte_destinataire' => $emp, 'empreinte_message' => hash('sha256', $depart)]);
    DB::table('envoi_contenus_envoyes')->insert(['id' => $contenu, 'workspace_id' => $ws->id, 'depart_id' => $depart,
        'objet_chiffre' => $coffre->chiffrer($ws->id, $personne, 'Objet de test'), 'texte_chiffre' => $coffre->chiffrer($ws->id, $personne, LMR_TEXTE)]);
    DB::table('envoi_registre_envois')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws->id, 'depart_id' => $depart,
        'empreinte_destinataire' => $emp, 'contenu_id' => $contenu, 'origine' => $origine]);

    return $contenu;
}

function lmrLire(object $t, User $qui, string $contenu, string $motif = 'relecture')
{
    return $t->actingAs($qui)->getJson('/api/v1/envoi/registre/contenus/' . $contenu . '?' . http_build_query(['personne' => LMR_PERSONNE, 'motif' => $motif]));
}

test('403 sans contacts.view_pii, aucune ligne de journal', function () {
    $c = lmrEnvoi($this->ws, $this->operateur);
    lmrLire($this, $this->lecteur, $c)->assertForbidden();
    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0);
});

test('le propriétaire ne voit que l\'objet d\'une boîte externe, l\'auteur voit tout', function () {
    $c = lmrEnvoi($this->ws, $this->operateur, 'boite_externe');
    lmrLire($this, $this->owner, $c)->assertOk()->assertJsonPath('data.objet', 'Objet de test')->assertJsonPath('data.texte', null);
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
    $url = '/api/v1/envoi/registre/export?personne=' . urlencode(LMR_PERSONNE);
    $this->actingAs($this->lecteur)->getJson($url)->assertForbidden();
    $this->actingAs($this->owner)->getJson('/api/v1/envoi/registre/export')->assertStatus(422);
    $r = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($r->json('data'))->toHaveCount(2)
        ->and(ContratOpenApiEnvoi::ecartsReponse('registre.yaml', '/envoi/registre/export', 'get', 200, $r->json()))->toBe([])
        ->and(collect($r->json('data'))->pluck('objet')->all())->toBe(['Objet de test', 'Objet de test']);
    $lu = lmrLire($this, $this->owner, lmrEnvoi($this->ws, $this->operateur))->assertOk()->json();
    expect(ContratOpenApiEnvoi::ecartsReponse('registre.yaml', '/envoi/registre/contenus/{id}', 'get', 200, $lu))->toBe([]);
});

test('architecture : aucun déchiffrement ni lecture du texte chiffré hors LectureRegistre', function () {
    $hors = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        $nom = str_replace('\\', '/', (string) $f);
        $src = $f->getExtension() === 'php' ? (string) file_get_contents((string) $f) : '';
        $coffre = str_contains($src, 'CoffreClesPersonnes') && str_contains($src, '->dechiffrer(');
        $table = str_contains($src, 'envoi_contenus_envoyes') && ! str_ends_with($nom, 'Envoi/Registre/MasquageRegistre.php');
        if (($coffre || $table)
            && ! str_ends_with($nom, 'Envoi/Registre/LectureRegistre.php') && ! str_ends_with($nom, 'Envoi/Chiffrement/CoffreClesPersonnes.php')) {
            $hors[] = $nom;
        }
    }
    expect($hors)->toBe([])->and(file_exists(app_path('Envoi/Registre/LectureRegistre.php')))->toBeTrue();
});
