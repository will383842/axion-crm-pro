<?php

namespace Tests\Feature\Envoi;

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Envoi\Reponses\ServiceReponses;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures as F;

/**
 * Réponse rattachée à la main, pas encore classée : la tuile la compte comme la liste, et les relances vers la personne attendent.
 * Données fictives (exemple.test), aucun envoi.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

/** @return array{0: string, 1: string} [inscription, injection du message déjà parti] */
function ramInscription(Workspace $ws, int $contact, int $entreprise, string $adresse, string $statut = 'active'): array
{
    $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws->id, 'cle_idempotence' => 'zz-' . Str::uuid(), 'adaptateur' => 'faux'], 'id_injection');
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws->id, 'nom' => 'Sequence ZZ']);
    $id = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $id, 'workspace_id' => $ws->id, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'statut' => $statut, 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    DB::table('envoi_messages')->insert(['workspace_id' => $ws->id, 'inscription_id' => $id, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<' . Str::uuid() . '@exemple.test>', 'id_injection' => $injection]);

    return [$id, $injection];
}

/** Une réponse d'une adresse inconnue, pas encore rattachée. */
function ramReponse(Workspace $ws, string $de, string $classement = 'question'): int
{
    $evenement = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws->id, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => 'a_rattacher',
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recu_le' => now()]);
    $id = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws->id, 'evenement_id' => $evenement, 'objet_chiffre' => Crypt::encryptString('Objet'),
        'extrait_chiffre' => Crypt::encryptString('Texte'), 'expediteur_chiffre' => Crypt::encryptString($de),
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws->id, 'reponse_id' => $id, 'geste' => 'classement', 'classement' => $classement,
        'auteur' => 'classificateur', 'confiance' => 70]);

    return $id;
}

function ramEtat(string $inscription): array
{
    $i = DB::table('envoi_inscriptions')->where('id', $inscription)->first(['statut', 'motif_arret']);

    return [$i->statut, $i->motif_arret];
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->admin = $this->compte($this->ws, 'admin');
    WorkspaceContext::set($this->ws->id);
    $this->entreprise = F::fiche($this->ws->id, 'ZZ Entreprise');
    $this->contact = F::contact($this->ws->id, $this->entreprise, 'Zoe', 'Martin');
    DB::table('contacts')->where('id', $this->contact)->update(['email' => 'zoe@exemple.test']);
    $this->collegue = F::contact($this->ws->id, $this->entreprise, 'Noe', 'Durand');
    $this->service = app(ServiceReponses::class);
});

test('la tuile « réponses à traiter » compte comme la liste, rattachement à la main compris', function () {
    [, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test', 'terminee');
    $rattachee = ramReponse($this->ws, 'perso@ailleurs.test');
    $traitee = ramReponse($this->ws, 'autre@ailleurs.test');
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws->id, 'reponse_id' => $traitee, 'geste' => 'classement', 'classement' => 'question', 'auteur' => 'humain', 'confiance' => 100]);
    ramReponse($this->ws, 'inconnue@ailleurs.test');
    expect($this->service->rattacher($this->ws->id, (string) $this->admin->id, $rattachee, $injection)[0])->toBe('ok');

    $liste = $this->actingAs($this->admin)->getJson("/api/v1/envoi/reponses?file=a_traiter&contact_id={$this->contact}")->assertOk();
    $tuile = $this->actingAs($this->admin)->getJson('/api/v1/envoi/compteurs')->assertOk();

    expect($liste->json('par_file.a_traiter'))->toBe(1)->and($tuile->json('reponses_a_traiter'))->toBe(1);
});

test('rattachée à un envoi à la main : les relances de la personne et de son collègue s’arrêtent, sans classement', function () {
    [$sienne, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test');
    [$deux] = ramInscription($this->ws, $this->collegue, $this->entreprise, 'noe@exemple.test');
    $reponse = ramReponse($this->ws, 'perso@ailleurs.test');

    expect($this->service->rattacher($this->ws->id, (string) $this->admin->id, $reponse, $injection)[0])->toBe('ok')
        ->and(ramEtat($sienne))->toBe(['arretee', 'reponse'])
        ->and(ramEtat($deux))->toBe(['arretee', 'entreprise_arretee']);
});

test('rattachée après la fin de la séquence : la réponse est tracée sur l’envoi d’origine', function () {
    [$sienne, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test', 'terminee');
    $this->service->rattacher($this->ws->id, (string) $this->admin->id, ramReponse($this->ws, 'perso@ailleurs.test'), $injection);

    expect(DB::table('envoi_inscriptions_evenements')->where('inscription_id', $sienne)->pluck('evenement')->all())->toBe(['reponse']);
});

test('reliée à la main à la fiche d’une personne : ses relances s’arrêtent, même à une autre adresse', function () {
    [$sienne] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe.ancienne@exemple.test');
    $reponse = ramReponse($this->ws, 'zoe@exemple.test');

    expect($this->service->creerFiche($this->ws->id, (string) $this->admin->id, $reponse, 'Zoe', 'Martin', 'ZZ Entreprise', 'test')[0])->toBe('ok')
        ->and(ramEtat($sienne))->toBe(['arretee', 'reponse']);
});

test('nouvelle personne reliée à la main : les relances de ses collègues s’arrêtent, sans les dire « ont répondu »', function () {
    [$collegue] = ramInscription($this->ws, $this->collegue, $this->entreprise, 'noe@exemple.test');
    $autre = F::fiche($this->ws->id, 'ZZ Ailleurs');
    [$ailleurs] = ramInscription($this->ws, F::contact($this->ws->id, $autre, 'Lea', 'Petit'), $autre, 'lea@exemple.test');

    $this->service->creerFiche($this->ws->id, (string) $this->admin->id, ramReponse($this->ws, 'nouvelle@exemple.test'), 'Ines', 'Leroy', 'ZZ Entreprise', 'test');

    expect(ramEtat($collegue))->toBe(['arretee', 'entreprise_arretee'])->and(ramEtat($ailleurs))->toBe(['active', null])
        ->and(DB::table('envoi_inscriptions_evenements')->where('inscription_id', $collegue)->count())->toBe(0);
});

test('une absence rattachée à la main repousse la relance, sans l’arrêter', function () {
    [$sienne, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test');
    $this->service->rattacher($this->ws->id, (string) $this->admin->id, ramReponse($this->ws, 'perso@ailleurs.test', 'absence'), $injection);

    expect(ramEtat($sienne))->toBe(['active', null])
        ->and(DB::table('envoi_inscriptions')->where('id', $sienne)->where('prochaine_echeance', '>', now()->addDays(6))->exists())->toBeTrue();
});

/** Geste d'un collègue posé pendant qu'on attend le verrou de la réponse : entre la première lecture et l'écriture. */
function ramPendantLeVerrou(Workspace $ws, int $reponse, string $classement): void
{
    $fait = false;
    DB::listen(function ($requete) use ($ws, $reponse, $classement, &$fait): void {
        if (! $fait && str_contains($requete->sql, 'pg_advisory_xact_lock')) {
            $fait = true;
            DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws->id, 'reponse_id' => $reponse, 'geste' => 'classement',
                'classement' => $classement, 'auteur' => 'humain', 'confiance' => 100]);
        }
    });
}

function ramEcheance(string $inscription): string
{
    return (string) DB::table('envoi_inscriptions')->where('id', $inscription)->value('prochaine_echeance');
}

test('absence reliée à la fiche puis reclassée : la personne inscrite sous une autre adresse est arrêtée', function (string $classement) {
    [$sienne] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe.ancienne@exemple.test');
    $reponse = ramReponse($this->ws, 'zoe@exemple.test', 'absence');
    $this->service->creerFiche($this->ws->id, (string) $this->admin->id, $reponse, 'Zoe', 'Martin', 'ZZ Entreprise', 'test');
    expect(ramEtat($sienne))->toBe(['active', null]);

    $this->service->classer($this->ws->id, (string) $this->admin->id, $reponse, $classement);

    expect(ramEtat($sienne))->toBe(['arretee', 'reponse']);
})->with(['refus', 'question']);

test('absence d’une personne neuve puis « refus » : les relances des collègues s’arrêtent', function () {
    [$collegue] = ramInscription($this->ws, $this->collegue, $this->entreprise, 'noe@exemple.test');
    $reponse = ramReponse($this->ws, 'nouvelle@exemple.test', 'absence');
    $this->service->creerFiche($this->ws->id, (string) $this->admin->id, $reponse, 'Ines', 'Leroy', 'ZZ Entreprise', 'test');
    expect(ramEtat($collegue))->toBe(['active', null]);

    $this->service->classer($this->ws->id, (string) $this->admin->id, $reponse, 'refus');

    expect(ramEtat($collegue))->toBe(['arretee', 'entreprise_arretee']);
});

test('absence d’une adresse personnelle rattachée à un envoi, puis « stop » : l’inscription s’arrête, le collègue n’est pas opposé', function () {
    [$sienne, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test');
    [$deux] = ramInscription($this->ws, $this->collegue, $this->entreprise, 'noe@exemple.test');
    $reponse = ramReponse($this->ws, 'perso@ailleurs.test', 'absence');
    $this->service->rattacher($this->ws->id, (string) $this->admin->id, $reponse, $injection);

    $this->service->classer($this->ws->id, (string) $this->admin->id, $reponse, 'stop');

    expect(ramEtat($sienne)[0])->toBe('arretee')->and(ramEtat($deux)[0])->toBe('arretee')
        ->and(ListeSuppression::estSupprimee('perso@ailleurs.test'))->toBeTrue()
        ->and(ListeSuppression::estSupprimee('noe@exemple.test'))->toBeFalse();
});

test('rattacher pendant qu’un collègue classe « refus » : on suit le classement relu sous le verrou', function () {
    [$sienne, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test');
    $reponse = ramReponse($this->ws, 'perso@ailleurs.test', 'absence');
    ramPendantLeVerrou($this->ws, $reponse, 'refus');

    expect($this->service->rattacher($this->ws->id, (string) $this->admin->id, $reponse, $injection)[0])->toBe('ok')
        ->and(ramEtat($sienne))->toBe(['arretee', 'reponse']);
});

test('absence annulée après rattachement : au doute, les relances sont retenues', function () {
    [$sienne, $injection] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test');
    $reponse = ramReponse($this->ws, 'perso@ailleurs.test');
    $this->service->classer($this->ws->id, (string) $this->admin->id, $reponse, 'absence');
    $this->service->rattacher($this->ws->id, (string) $this->admin->id, $reponse, $injection);
    expect(ramEtat($sienne))->toBe(['active', null]);

    expect($this->service->annuler($this->ws->id, (string) $this->admin->id, $reponse)[0])->toBe('ok')
        ->and(ramEtat($sienne))->toBe(['arretee', 'reponse']);
});

test('rejouer « absence » ne repousse pas de nouveau l’échéance', function (string $geste) {
    [$sienne] = ramInscription($this->ws, $this->contact, $this->entreprise, 'zoe@exemple.test');
    $reponse = ramReponse($this->ws, 'zoe@exemple.test', 'absence');
    $jouer = fn () => $geste === 'classer'
        ? $this->service->classer($this->ws->id, (string) $this->admin->id, $reponse, 'absence')
        : $this->service->creerFiche($this->ws->id, (string) $this->admin->id, $reponse, 'Zoe', 'Martin', 'ZZ Entreprise', 'test');
    $jouer();
    // Des jours ont passé : l'échéance repoussée est maintenant proche.
    DB::table('envoi_inscriptions')->where('id', $sienne)->update(['prochaine_echeance' => now()->addDays(2)]);
    $avant = ramEcheance($sienne);

    $jouer();

    expect(ramEcheance($sienne))->toBe($avant);
})->with(['classer', 'creerFiche']);

test('collègue inscrit sous une fiche absorbée : arrêté par la personne reliée à la fiche gardée', function () {
    $absorbee = F::sansSiren($this->ws->id, 'ZZ Entreprise bis');
    app(FusionFiches::class)->fusionner($this->ws->id, $this->entreprise, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    [$ancienne] = ramInscription($this->ws, $this->collegue, $absorbee, 'noe@exemple.test');

    $this->service->creerFiche($this->ws->id, (string) $this->admin->id, ramReponse($this->ws, 'nouvelle@exemple.test'), 'Ines', 'Leroy', 'ZZ Entreprise', 'test');

    expect(ramEtat($ancienne))->toBe(['arretee', 'entreprise_arretee']);
});
