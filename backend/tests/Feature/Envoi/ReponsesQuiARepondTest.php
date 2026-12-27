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
use Tests\Support\LienCampagneSequence;

/**
 * Réserve R4 — une réponse d'une personne d'une campagne dit son nom, son organisation et la campagne, sans rattachement à la main.
 * Données fictives (exemple.test).
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

/** Campagne programmée et sa séquence. @return array{0: string, 1: string} [campagne, séquence] */
function quiCampagne(string $ws, string $nom): array
{
    $c = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $c, 'workspace_id' => $ws, 'nom' => $nom, 'cible' => json_encode(['type' => 'liste', 'reference' => 'liste-fictive', 'libelle' => 'Liste fictive']),
        'boites' => '{' . (string) Str::uuid() . '}', 'nb_etapes' => 1, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => $s, 'version' => ++$v]);
    }

    return [$c, (string) LienCampagneSequence::poser(DB::connection(), $ws, $c, $v, 1)['sequence']];
}

/** Message envoyé à la personne dans la séquence ; rend l'id d'injection. */
function quiEnvoi(string $ws, string $sequence, int $contact, int $entreprise, string $adresse, bool $repli = false): string
{
    $inj = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws, 'cle_idempotence' => 'zz-qui-' . Str::uuid(), 'adaptateur' => 'faux'], 'id_injection');
    if ($repli) {
        DB::table('envoi_reglages')->insert(['workspace_id' => $ws, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'essai']);
    }
    $ins = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $ins, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'repli_generique' => $repli, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'prochaine_echeance' => now(), 'version_figee' => $repli ? json_encode(['etapes' => [['rang' => 1]]]) : '{}']);
    DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<' . Str::uuid() . '@exemple.test>', 'id_injection' => $inj]);

    return $inj;
}

function quiReponse(string $ws, string $de, ?string $injection): int
{
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => $injection === null ? 'a_rattacher' : 'rattache', 'id_injection' => $injection,
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recu_le' => now()]);
    $rep = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'),
        'extrait_chiffre' => Crypt::encryptString('Texte'), 'expediteur_chiffre' => Crypt::encryptString($de),
        'empreinte_expediteur' => ListeSuppression::empreinte($de), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws, 'reponse_id' => $rep, 'geste' => 'classement', 'classement' => 'question',
        'auteur' => 'classificateur', 'confiance' => 80]);

    return $rep;
}

/** @return array{0: int, 1: int} [contact, entreprise] */
function quiPersonne(Workspace $ws, string $prenom, string $nom, string $organisation): array
{
    $entreprise = F::fiche($ws->id, $organisation);

    return [F::contact($ws->id, $entreprise, $prenom, $nom), $entreprise];
}

/** La ligne de la liste et la fiche détaillée de la réponse. @return array{0: array<string, mixed>, 1: array<string, mixed>} */
function quiLire($t, int $id): array
{
    $liste = $t->actingAs($t->admin)->getJson('/api/v1/envoi/reponses?file=a_traiter&par_page=100')->assertOk()->json('data');
    $ligne = collect($liste)->firstWhere('id', (string) $id);
    expect($ligne)->not->toBeNull();

    return [$ligne, $t->actingAs($t->admin)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()->json('reponse')];
}

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->admin = $this->compte($this->ws, 'admin');
});

test('R4 la personne inscrite qui répond est nommée, avec son organisation et la campagne', function () {
    [$id, $campagne] = WorkspaceContext::run($this->ws->id, function (): array {
        [$contact, $entreprise] = quiPersonne($this->ws, 'Zoe', 'Martin', 'ZZ Atelier');
        [$campagne, $sequence] = quiCampagne($this->ws->id, 'Campagne fictive');

        return [quiReponse($this->ws->id, 'zoe@exemple.test', quiEnvoi($this->ws->id, $sequence, $contact, $entreprise, 'zoe@exemple.test')), $campagne];
    });
    foreach (quiLire($this, $id) as $r) {
        expect($r)->toMatchArray(['prenom' => 'Zoe', 'nom' => 'Martin', 'organisation' => 'ZZ Atelier', 'campagne_id' => $campagne, 'campagne_nom' => 'Campagne fictive', 'destinataire_id' => null]);
    }
});

test('R4 une autre adresse dans la conversation : la campagne, sans prêter le nom du destinataire', function () {
    $id = WorkspaceContext::run($this->ws->id, function (): int {
        [$contact, $entreprise] = quiPersonne($this->ws, 'Zoe', 'Martin', 'ZZ Atelier');
        [, $sequence] = quiCampagne($this->ws->id, 'Campagne fictive');

        return quiReponse($this->ws->id, 'collegue@exemple.test', quiEnvoi($this->ws->id, $sequence, $contact, $entreprise, 'zoe@exemple.test'));
    });
    foreach (quiLire($this, $id) as $r) {
        expect($r)->toMatchArray(['prenom' => null, 'nom' => null, 'organisation' => null, 'campagne_nom' => 'Campagne fictive']);
    }
});

test('R4 l’adresse générale d’une entreprise : organisation et campagne, pas de nom de personne', function () {
    $id = WorkspaceContext::run($this->ws->id, function (): int {
        [$contact, $entreprise] = quiPersonne($this->ws, 'Zoe', 'Martin', 'ZZ Atelier');
        [, $sequence] = quiCampagne($this->ws->id, 'Campagne fictive');

        return quiReponse($this->ws->id, 'contact@exemple.test', quiEnvoi($this->ws->id, $sequence, $contact, $entreprise, 'contact@exemple.test', repli: true));
    });
    foreach (quiLire($this, $id) as $r) {
        expect($r)->toMatchArray(['prenom' => null, 'nom' => null, 'organisation' => 'ZZ Atelier', 'campagne_nom' => 'Campagne fictive']);
    }
});

test('R4 même adresse dans deux campagnes sans message désigné : on ne devine pas la campagne', function () {
    $id = WorkspaceContext::run($this->ws->id, function (): int {
        [$contact, $entreprise] = quiPersonne($this->ws, 'Zoe', 'Martin', 'ZZ Atelier');
        foreach (['Campagne un', 'Campagne deux'] as $nom) {
            [, $sequence] = quiCampagne($this->ws->id, $nom);
            quiEnvoi($this->ws->id, $sequence, $contact, $entreprise, 'zoe@exemple.test');
            // La séquence se termine : la même adresse peut alors être inscrite à la suivante.
            DB::table('envoi_inscriptions')->where('workspace_id', $this->ws->id)->update(['statut' => 'terminee']);
        }
        $rep = quiReponse($this->ws->id, 'zoe@exemple.test', null);
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws->id, 'reponse_id' => $rep, 'geste' => 'classement', 'classement' => 'question',
            'auteur' => 'humain', 'confiance' => 100]);

        return $rep;
    });
    $r = $this->actingAs($this->admin)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()->json('reponse');
    expect($r)->toMatchArray(['prenom' => 'Zoe', 'organisation' => 'ZZ Atelier', 'campagne_id' => null, 'campagne_nom' => null]);
});

test('R4 une personne effacée n’est jamais nommée, même reliée à la main, et son nom n’est pas remplacé', function () {
    [$seule, $reliee] = WorkspaceContext::run($this->ws->id, function (): array {
        [$zoe, $atelier] = quiPersonne($this->ws, 'Zoe', 'Martin', 'ZZ Atelier');
        [$effacee, $ailleurs] = quiPersonne($this->ws, 'Lea', 'Durand', 'ZZ Ailleurs');
        [, $sequence] = quiCampagne($this->ws->id, 'Campagne fictive');
        $injection = quiEnvoi($this->ws->id, $sequence, $zoe, $atelier, 'zoe@exemple.test');
        $seule = quiReponse($this->ws->id, 'zoe@exemple.test', $injection);
        $reliee = quiReponse($this->ws->id, 'zoe@exemple.test', $injection);
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws->id, 'reponse_id' => $reliee, 'geste' => 'fiche', 'classement' => 'question',
            'contact_id' => $effacee, 'auteur' => 'humain', 'confiance' => 100]);
        DB::table('contacts')->where('workspace_id', $this->ws->id)->whereIn('id', [$zoe, $effacee])->update(['deleted_at' => now()]);

        return [$seule, $reliee];
    });
    foreach (quiLire($this, $seule) as $r) {
        expect($r)->toMatchArray(['prenom' => null, 'nom' => null, 'organisation' => 'ZZ Atelier']);
    }
    foreach (quiLire($this, $reliee) as $r) {
        expect($r)->toMatchArray(['prenom' => null, 'nom' => null, 'organisation' => 'ZZ Ailleurs']);
    }
});

test('R4 rien d’un autre espace n’est lu', function () {
    $autre = $this->espace(true);
    WorkspaceContext::run($autre->id, function () use ($autre): void {
        [$contact, $entreprise] = quiPersonne($autre, 'Zoe', 'Martin', 'ZZ Ailleurs');
        [, $sequence] = quiCampagne($autre->id, 'Campagne ailleurs');
        quiEnvoi($autre->id, $sequence, $contact, $entreprise, 'zoe@exemple.test');
    });
    $id = WorkspaceContext::run($this->ws->id, fn (): int => quiReponse($this->ws->id, 'zoe@exemple.test', null));
    $r = $this->actingAs($this->admin)->getJson("/api/v1/envoi/reponses/{$id}")->assertOk()->json('reponse');
    expect($r)->toMatchArray(['prenom' => null, 'nom' => null, 'organisation' => null, 'campagne_nom' => null]);
});
