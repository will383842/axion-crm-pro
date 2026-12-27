<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Sequence\MemeEntreprise;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * « A déjà répondu » au niveau de l'entreprise : après une fusion de fiches, un collègue reste retenu comme avant. Les inscriptions et
 * leurs traces gardent l'entreprise d'alors. Données fictives, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

function efdContact(string $ws, int $entreprise, string $prenom, string $adresse): int
{
    $id = F::contact($ws, $entreprise, $prenom, 'ZZ' . Str::random(6));
    DB::table('contacts')->where('id', $id)->update(['email' => $adresse]);

    return $id;
}

function efdInscription(string $ws, int $entreprise, int $contact, string $adresse, string $statut, ?string $evenement = null): string
{
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Sequence ZZ']);
    $id = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $id, 'workspace_id' => $ws, 'sequence_id' => $sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'statut' => $statut, 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    if ($evenement !== null) {
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'entreprise_id' => $entreprise,
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'evenement' => $evenement]);
    }

    return $id;
}

/** La personne a répondu dans `$absorbee`, puis les fiches sont fusionnées (chaîne : absorbée → milieu → gardée). @return array{0: string, 1: int, 2: int} [espace, gardée, collègue] */
function efdMonde(bool $reponduSurLaGardee = false): array
{
    $ws = F::espace();
    WorkspaceContext::set($ws);
    [$gardee, $milieu, $absorbee] = [F::sansSiren($ws, 'ZZ Jumelle'), F::sansSiren($ws, 'ZZ Jumelle'), F::sansSiren($ws, 'ZZ Jumelle')];
    $depart = $reponduSurLaGardee ? $gardee : $absorbee;
    $repondant = efdContact($ws, $depart, 'Alex', 'alex@exemple.test');
    $collegue = efdContact($ws, $reponduSurLaGardee ? $absorbee : $depart, 'Noe', 'noe@exemple.test');
    efdInscription($ws, $depart, $repondant, 'alex@exemple.test', 'terminee', 'reponse');
    foreach ([[$milieu, $absorbee], [$gardee, $milieu]] as [$g, $a]) {
        app(FusionFiches::class)->fusionner($ws, $g, $a, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    }
    expect((int) DB::table('contacts')->where('id', $collegue)->value('company_id'))->toBe($gardee);

    return [$ws, $gardee, $collegue];
}

test('sélection : le collègue reste écarté après la fusion', function (bool $surLaGardee) {
    [$ws, , $collegue] = efdMonde($surLaGardee);
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ZZ']);
    DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'contact_id' => $collegue, 'origine' => 'coche']);
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne ZZ', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible ZZ'], [], 1, [], 'le fondateur');

    $lot = app(SelectionDestinataires::class)->lot($ws, (string) $campagne, 'entreprises', 0, 200);

    expect($lot->compteurs['deja_repondu'])->toBe(1)->and($lot->compteurs['retenus'])->toBe(0);
})->with(['répondu dans l\'absorbée' => false, 'répondu dans la gardée' => true]);

test('départ : la relance d\'un collègue inscrit sous la fiche gardée est retenue', function () {
    [$ws, $gardee, $collegue] = efdMonde();
    $inscription = efdInscription($ws, $gardee, $collegue, 'noe@exemple.test', 'active');

    $sequenceur = (new ReflectionClass(Sequenceur::class))->newInstanceWithoutConstructor();
    $arretee = (new ReflectionMethod(Sequenceur::class, 'entrepriseArretee'))->invoke($sequenceur, $ws, $gardee, $inscription);

    expect($arretee)->toBeTrue();
});

test('famille : une fusion annulée ne compte plus', function () {
    $ws = F::espace();
    WorkspaceContext::set($ws);
    [$gardee, $absorbee] = [F::sansSiren($ws, 'ZZ Jumelle'), F::sansSiren($ws, 'ZZ Jumelle')];
    app(FusionFiches::class)->fusionner($ws, $gardee, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    expect(MemeEntreprise::de($ws, $gardee))->toEqualCanonicalizing([$gardee, $absorbee]);

    $fusion = (int) DB::table('fusions_fiches')->where('workspace_id', $ws)->where('absorbee_id', $absorbee)->value('id');
    app(FusionFiches::class)->annuler($ws, $fusion);

    expect(MemeEntreprise::de($ws, $gardee))->toBe([$gardee])->and(MemeEntreprise::de($ws, $absorbee))->toBe([$absorbee]);
});

test('famille : un cycle s\'arrête, un autre espace n\'est jamais lu', function () {
    $ws = F::espace();
    WorkspaceContext::set($ws);
    [$a, $b] = [F::sansSiren($ws, 'ZZ Jumelle'), F::sansSiren($ws, 'ZZ Jumelle')];
    app(FusionFiches::class)->fusionner($ws, $a, $b, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    $ligne = (array) DB::table('fusions_fiches')->where('workspace_id', $ws)->where('absorbee_id', $b)->first();
    unset($ligne['id']);
    DB::table('fusions_fiches')->insert(['garde_id' => $b, 'absorbee_id' => $a] + $ligne);

    expect(MemeEntreprise::de($ws, $a))->toEqualCanonicalizing([$a, $b]);

    $autre = F::espace('zz-autre');
    WorkspaceContext::set($autre);
    expect(MemeEntreprise::de($autre, $a))->toBe([$a]);
});
