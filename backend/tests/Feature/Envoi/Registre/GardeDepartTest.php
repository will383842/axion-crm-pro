<?php

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\GardeDepart;
use App\Envoi\Registre\LectureRegistre;
use App\Envoi\Registre\MasquageRegistre;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/* Envoi M2 — garde de départ : un message déjà reçu par la personne est refusé. Données fictives, aucun envoi réel. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const GD_PERSONNE = 'destinataire@exemple.test';

beforeEach(function () {
    config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']);
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
});

/** Un départ enregistré au registre ; renvoie l'identifiant du contenu. */
function gdParti(Workspace $ws, string $auteur, string $personne, string $message): string
{
    $coffre = app(CoffreClesPersonnes::class);
    $depart = (string) Str::uuid();
    $contenu = (string) Str::uuid();
    $emp = EmpreinteRegistre::calculer($ws->id, $personne);
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws->id, 'user_id' => $auteur, 'cle_depart' => 'cle-' . $depart,
        'empreinte_destinataire' => $emp, 'empreinte_message' => $message]);
    DB::table('envoi_contenus_envoyes')->insert(['id' => $contenu, 'workspace_id' => $ws->id, 'depart_id' => $depart,
        'objet_chiffre' => $coffre->chiffrer($ws->id, $personne, 'Objet'), 'texte_chiffre' => $coffre->chiffrer($ws->id, $personne, 'Texte')]);
    DB::table('envoi_registre_envois')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws->id, 'depart_id' => $depart,
        'empreinte_destinataire' => $emp, 'contenu_id' => $contenu, 'origine' => 'campagne']);

    return $contenu;
}

test('LectureRegistre::dejaRecu : vrai pour la même personne et le même message, faux sinon', function () {
    gdParti($this->ws, $this->owner->id, GD_PERSONNE, hash('sha256', 'm1'));
    $lecture = app(LectureRegistre::class);

    expect($lecture->dejaRecu($this->ws->id, GD_PERSONNE, hash('sha256', 'm1')))->toBeTrue()
        ->and($lecture->dejaRecu($this->ws->id, ' Destinataire@Exemple.test ', hash('sha256', 'm1')))->toBeTrue()   // adresse normalisée
        ->and($lecture->dejaRecu($this->ws->id, GD_PERSONNE, hash('sha256', 'autre')))->toBeFalse()
        ->and($lecture->dejaRecu($this->ws->id, 'autre@exemple.test', hash('sha256', 'm1')))->toBeFalse();
});

test('un contenu masqué compte toujours comme reçu', function () {
    $c = gdParti($this->ws, $this->owner->id, GD_PERSONNE, hash('sha256', 'm1'));
    app(MasquageRegistre::class)->masquer($this->ws->id, $c, $this->owner->id, 'demande de la personne');

    expect(app(LectureRegistre::class)->dejaRecu($this->ws->id, GD_PERSONNE, hash('sha256', 'm1')))->toBeTrue()
        ->and(fn () => app(GardeDepart::class)->verifier($this->ws->id, GD_PERSONNE, hash('sha256', 'm1')))->toThrow(EnvoiRefuse::class);
});

test('un message jamais reçu passe la garde', function () {
    gdParti($this->ws, $this->owner->id, GD_PERSONNE, hash('sha256', 'm1'));

    app(GardeDepart::class)->verifier($this->ws->id, GD_PERSONNE, hash('sha256', 'm2'));
    expect(true)->toBeTrue();
});

test('le refus est définitif (pas une attente) et ne dépend pas de l\'espace voisin', function () {
    gdParti($this->ws, $this->owner->id, GD_PERSONNE, hash('sha256', 'm1'));
    $autre = $this->espace(true);

    try {
        app(GardeDepart::class)->verifier($this->ws->id, GD_PERSONNE, hash('sha256', 'm1'));
        $this->fail('refus attendu');
    } catch (EnvoiRefuse $e) {
        expect($e->estAttente())->toBeFalse()
            ->and($e->estOpposition())->toBeFalse()   // un doublon n'est JAMAIS une opposition
            ->and($e->estDejaRecu())->toBeTrue()
            ->and($e->getCode())->toBe(EnvoiRefuse::DEJA_RECU)
            ->and($e->getMessage())->not->toContain(GD_PERSONNE);
    }
    app(GardeDepart::class)->verifier($autre->id, GD_PERSONNE, hash('sha256', 'm1'));   // autre espace : rien reçu
    expect(true)->toBeTrue();
});

test('la garde ne lit que le registre : aucune écriture, aucun déchiffrement journalisé, envoi réel éteint', function () {
    gdParti($this->ws, $this->owner->id, GD_PERSONNE, hash('sha256', 'm1'));
    try {
        app(GardeDepart::class)->verifier($this->ws->id, GD_PERSONNE, hash('sha256', 'm1'));
    } catch (EnvoiRefuse) {
    }

    expect(DB::table('envoi_lectures_contenu')->count())->toBe(0)
        ->and(config('envoi.reel_actif'))->toBeFalse();
});

test('garde fermée : une empreinte vide ou mal formée est refusée, jamais autorisée', function (string $empreinte) {
    gdParti($this->ws, $this->owner->id, GD_PERSONNE, hash('sha256', 'm1'));

    expect(fn () => app(GardeDepart::class)->verifier($this->ws->id, GD_PERSONNE, $empreinte))->toThrow(EnvoiRefuse::class);
    try {
        app(GardeDepart::class)->verifier($this->ws->id, GD_PERSONNE, $empreinte);
    } catch (EnvoiRefuse $e) {
        expect($e->estAttente())->toBeFalse()->and($e->estOpposition())->toBeFalse()->and($e->getCode())->toBe(EnvoiRefuse::EMPREINTE_INVALIDE);
    }
})->with(['vide' => [''], 'courte' => ['abc123'], 'non hexadécimale' => [str_repeat('z', 64)], 'trop longue' => [str_repeat('a', 65)], 'majuscules' => [strtoupper(hash('sha256', 'm1'))]]);

test('LectureRegistre::dejaRecu refuse aussi une empreinte invalide (fermé par défaut)', function () {
    expect(fn () => app(LectureRegistre::class)->dejaRecu($this->ws->id, GD_PERSONNE, ''))->toThrow(EnvoiRefuse::class);
});
