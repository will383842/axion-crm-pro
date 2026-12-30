<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Sollicitations\DerniereSollicitation;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Information\MessageInformation;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/* « Déjà contactée : quelle campagne, quand, quel résultat » : un seul lecteur. Données fictives, aucun envoi. */
uses(TestCase::class, RefreshDatabase::class);

/** @return array{ws: string, auteur: string} */
function dsoMonde(): array
{
    $ws = F::espace();

    return ['ws' => $ws, 'auteur' => AuteurRegistre::pour($ws)];
}

/** @return array{0: int, 1: int} [entreprise, contact] */
function dsoFiche(array $m, ?int $entreprise = null): array
{
    $entreprise ??= F::sansSiren($m['ws'], 'ZZ ' . Str::random(8));

    return [$entreprise, F::contact($m['ws'], $entreprise, 'Alex', 'ZZ' . Str::random(8))];
}

/** Séquence d'une campagne (nom) ou séquence seule. @return array{sequence: string, campagne: ?string} */
function dsoSequence(array $m, ?string $campagne = null, ?string $id = null): array
{
    $reference = $campagne === null ? null : (string) app(DepotCampagnes::class)->creer($m['ws'], $campagne, ['type' => 'liste', 'reference' => '1', 'libelle' => 'Cible ZZ'], [], 1, [], 'le fondateur');
    foreach ($reference === null ? [] : [2 => 'a_valider', 3 => 'programmee'] as $version => $statut) {
        DB::table('envoi_campagnes')->where('id', $reference)->update(['statut' => $statut, 'version' => $version]);
    }
    $id ??= (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $id, 'workspace_id' => $m['ws'], 'nom' => 'Sequence ZZ', 'campagne_id' => $reference]);

    return ['sequence' => $id, 'campagne' => $reference];
}

/** @param  array{0: int, 1: int}  $fiche */
function dsoInscription(array $m, array $seq, array $fiche, ?string $motif = null, ?string $evenement = null, ?string $arreteeLe = null): string
{
    $id = (string) Str::uuid();
    $empreinte = hash('sha256', $id);
    DB::table('envoi_inscriptions')->insert([
        'id' => $id, 'workspace_id' => $m['ws'], 'sequence_id' => $seq['sequence'], 'entreprise_id' => $fiche[0], 'contact_id' => $fiche[1],
        'empreinte_adresse' => $empreinte, 'statut' => $motif === null ? 'terminee' : 'arretee', 'motif_arret' => $motif,
        'arretee_le' => $arreteeLe, 'prochaine_echeance' => now(), 'version_figee' => '{}',
    ]);
    if ($evenement !== null) {
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $m['ws'], 'inscription_id' => $id, 'entreprise_id' => $fiche[0],
            'empreinte_adresse' => $empreinte, 'evenement' => $evenement]);
    }

    return $id;
}

/** @param  array{0: int, 1: int}  $fiche */
function dsoParti(array $m, array $seq, array $fiche, string $inscription, string $le, int $etape = 1, ?string $origine = null): void
{
    $depart = (string) Str::uuid();
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $m['ws'], 'user_id' => $m['auteur'], 'cle_depart' => 'zz-' . $depart,
        'empreinte_destinataire' => hash('sha256', 'd' . $depart), 'empreinte_message' => hash('sha256', 'm' . $depart), 'issue' => 'parti']);
    DB::table('envoi_registre_envois')->insert(['workspace_id' => $m['ws'], 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd' . $depart),
        'parti_le' => $le, 'origine' => $origine ?? ($seq['campagne'] === null ? 'sequence' : 'campagne'), 'entreprise_id' => $fiche[0], 'contact_id' => $fiche[1],
        'campagne_id' => $seq['campagne'], 'sequence_id' => $seq['sequence'], 'inscription_id' => $inscription, 'etape' => $etape]);
}

/** Une inscription servie : le cas ordinaire. */
function dsoServie(array $m, array $seq, array $fiche, string $le, ?string $motif = null, ?string $evenement = null): string
{
    $inscription = dsoInscription($m, $seq, $fiche, $motif, $evenement);
    dsoParti($m, $seq, $fiche, $inscription, $le);

    return $inscription;
}

function dsoLecteur(): DerniereSollicitation
{
    return app(DerniereSollicitation::class);
}

test('la plus récente gagne : date, campagne, étape et « parti » ; une fiche jamais sollicitée est absente', function () {
    $m = dsoMonde();
    $fiche = dsoFiche($m);
    $jamais = dsoFiche($m);
    dsoServie($m, dsoSequence($m, 'Campagne ancienne ZZ'), $fiche, '2026-09-01 10:00:00+00');
    $recente = dsoSequence($m, 'Campagne récente ZZ');
    $inscription = dsoServie($m, $recente, $fiche, '2026-11-01 10:00:00+00');
    dsoParti($m, $recente, $fiche, $inscription, '2026-11-05 10:00:00+00', 2);

    $attendu = ['date' => '2026-11-05T10:00:00+00:00', 'campagne_id' => $recente['campagne'], 'campagne' => 'Campagne récente ZZ', 'etape' => 2, 'resultat' => 'parti'];

    expect(dsoLecteur()->pourEntreprises($m['ws'], [$fiche[0], $jamais[0]]))->toBe([$fiche[0] => $attendu])
        ->and(dsoLecteur()->pourContacts($m['ws'], [$fiche[1], $jamais[1]]))->toBe([$fiche[1] => $attendu]);
});

test('résultat : répondu, refusé, opposé', function (?string $motif, ?string $evenement, string $attendu) {
    $m = dsoMonde();
    $fiche = dsoFiche($m);
    dsoServie($m, dsoSequence($m, 'Campagne ZZ'), $fiche, '2026-11-01 10:00:00+00', $motif, $evenement);

    expect(dsoLecteur()->pourEntreprises($m['ws'], [$fiche[0]])[$fiche[0]]['resultat'])->toBe($attendu)
        ->and(dsoLecteur()->pourContacts($m['ws'], [$fiche[1]])[$fiche[1]]['resultat'])->toBe($attendu);
})->with([
    'réponse (motif)' => ['reponse', null, 'repondu'],
    'réponse (trace, inscription finie)' => [null, 'reponse', 'repondu'],
    'rebond dur' => ['rebond_dur', null, 'refuse'],
    'stop' => [null, 'stop', 'oppose'],
    'opposition constatée au départ' => ['garde:opposition', null, 'oppose'],
    'opposition après une réponse' => ['reponse', 'opposition', 'oppose'],
]);

test('le résultat de l\'entreprise vient de tous ses collègues de la même campagne ; celui d\'une personne reste le sien', function () {
    $m = dsoMonde();
    $premier = dsoFiche($m);
    $collegue = dsoFiche($m, $premier[0]);
    $seq = dsoSequence($m, 'Campagne ZZ');
    dsoServie($m, $seq, $premier, '2026-11-02 10:00:00+00', 'entreprise_arretee');
    dsoServie($m, $seq, $collegue, '2026-11-01 10:00:00+00', 'reponse');

    expect(dsoLecteur()->pourEntreprises($m['ws'], [$premier[0]])[$premier[0]]['resultat'])->toBe('repondu')
        ->and(dsoLecteur()->pourContacts($m['ws'], [$premier[1]])[$premier[1]]['resultat'])->toBe('parti');
});

test('un départ au sort incertain compte, à sa date d\'arrêt, même sans ligne au registre', function () {
    $m = dsoMonde();
    $fiche = dsoFiche($m);
    $seq = dsoSequence($m, 'Campagne ZZ');
    dsoInscription($m, $seq, $fiche, 'issue_incertaine', null, '2026-11-09 08:00:00+00');

    $lu = dsoLecteur()->pourEntreprises($m['ws'], [$fiche[0]])[$fiche[0]];

    expect($lu)->toBe(['date' => '2026-11-09T08:00:00+00:00', 'campagne_id' => $seq['campagne'], 'campagne' => 'Campagne ZZ', 'etape' => 1, 'resultat' => 'parti'])
        ->and(dsoLecteur()->pourContacts($m['ws'], [$fiche[1]])[$fiche[1]])->toBe($lu);
});

test('une séquence sans campagne compte, sous son nom', function () {
    $m = dsoMonde();
    $fiche = dsoFiche($m);
    dsoServie($m, dsoSequence($m), $fiche, '2026-11-01 10:00:00+00');

    $lu = dsoLecteur()->pourEntreprises($m['ws'], [$fiche[0]])[$fiche[0]];

    expect($lu['campagne_id'])->toBeNull()->and($lu['campagne'])->toBe('Sequence ZZ');
});

test('ne comptent pas : envoi à la main, presse, boîte externe, message d\'information', function () {
    $m = dsoMonde();
    $fiche = dsoFiche($m);
    $seq = dsoSequence($m);
    $inscription = dsoInscription($m, $seq, $fiche);
    foreach (['individuel', 'presse', 'boite_externe'] as $origine) {
        dsoParti($m, $seq, $fiche, $inscription, '2026-11-01 10:00:00+00', 1, $origine);
    }
    $information = dsoSequence($m, null, MessageInformation::sequence($m['ws']));
    dsoServie($m, $information, $fiche, '2026-11-02 10:00:00+00');
    $autre = dsoFiche($m);
    dsoInscription($m, $information, $autre, 'issue_incertaine', null, '2026-11-02 10:00:00+00');

    expect(dsoLecteur()->pourEntreprises($m['ws'], [$fiche[0], $autre[0]]))->toBe([])
        ->and(dsoLecteur()->pourContacts($m['ws'], [$fiche[1], $autre[1]]))->toBe([]);
});

test('fiches fusionnées : la fiche gardée voit les envois et la réponse faits sous la fiche absorbée ; une fusion annulée ne compte plus', function () {
    $m = dsoMonde();
    WorkspaceContext::set($m['ws']); // la fusion exige le contexte d'espace
    $gardee = F::sansSiren($m['ws'], 'ZZ Jumelle');
    $absorbee = dsoFiche($m, F::sansSiren($m['ws'], 'ZZ Jumelle'));
    dsoServie($m, dsoSequence($m, 'Campagne ZZ'), $absorbee, '2026-11-01 10:00:00+00', 'reponse');
    app(FusionFiches::class)->fusionner($m['ws'], $gardee, $absorbee[0], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);

    $lu = dsoLecteur()->pourEntreprises($m['ws'], [$gardee, $absorbee[0]]);
    expect(array_keys($lu))->toEqualCanonicalizing([$gardee, $absorbee[0]])->and($lu[$gardee]['resultat'])->toBe('repondu');

    DB::table('fusions_fiches')->where('workspace_id', $m['ws'])->update(['annulee_at' => now()]);
    expect(array_keys(dsoLecteur()->pourEntreprises($m['ws'], [$gardee, $absorbee[0]])))->toBe([$absorbee[0]]);
});

test('deux espaces étanches, sous le rôle applicatif', function () {
    $a = dsoMonde();
    $b = dsoMonde();
    $fiche = dsoFiche($a);
    dsoServie($a, dsoSequence($a, 'Campagne ZZ'), $fiche, '2026-11-01 10:00:00+00');
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');

    $chezA = dsoLecteur()->pourEntreprises($a['ws'], [$fiche[0]]);
    $chezB = [dsoLecteur()->pourEntreprises($b['ws'], [$fiche[0]]), dsoLecteur()->pourContacts($b['ws'], [$fiche[1]])];
    DB::statement('RESET ROLE');

    expect($chezA)->toHaveKey($fiche[0])->and($chezB)->toBe([[], []]);
});

test('25 fiches = une seule requête de lecture ; au-delà de 500, un paquet de plus ; liste vide, aucune', function () {
    $m = dsoMonde();
    $seq = dsoSequence($m, 'Campagne ZZ');
    $fiches = [];
    for ($i = 0; $i < 25; $i++) {
        $fiches[] = $fiche = dsoFiche($m);
        dsoServie($m, $seq, $fiche, '2026-11-01 10:00:00+00');
    }
    $lectures = [];
    DB::listen(function ($requete) use (&$lectures) {
        if (str_contains($requete->sql, 'envoi_')) {
            $lectures[] = $requete->sql;
        }
    });

    expect(dsoLecteur()->pourEntreprises($m['ws'], array_column($fiches, 0)))->toHaveCount(25)->and($lectures)->toHaveCount(1);
    expect(dsoLecteur()->pourContacts($m['ws'], array_column($fiches, 1)))->toHaveCount(25)->and($lectures)->toHaveCount(2);
    dsoLecteur()->pourEntreprises($m['ws'], range(1, 501));
    expect($lectures)->toHaveCount(4);
    expect(dsoLecteur()->pourEntreprises($m['ws'], []))->toBe([])->and($lectures)->toHaveCount(4);
});

test('la lecture par entreprise passe par l\'index du registre', function () {
    $m = dsoMonde();
    $fiche = dsoFiche($m);
    dsoServie($m, dsoSequence($m, 'Campagne ZZ'), $fiche, '2026-11-01 10:00:00+00');
    $vue = null;
    DB::listen(function ($requete) use (&$vue) {
        if (str_contains($requete->sql, 'envoi_registre_envois')) {
            $vue = [$requete->sql, $requete->bindings];
        }
    });
    dsoLecteur()->pourEntreprises($m['ws'], [$fiche[0]]);
    DB::statement('SET LOCAL enable_seqscan = off');

    $plan = implode("\n", array_map(static fn (stdClass $l): string => (string) $l->{'QUERY PLAN'}, DB::select('EXPLAIN ' . $vue[0], $vue[1])));

    expect($plan)->toContain('idx_envoi_registre_entreprise');
});

test('deux campagnes parties à la même seconde : toujours la même est rendue, quel que soit l\'ordre d\'écriture', function () {
    $m = dsoMonde();
    $petite = dsoSequence($m, 'Campagne A ZZ', '10000000-0000-4000-8000-000000000001');
    $grande = dsoSequence($m, 'Campagne B ZZ', 'f0000000-0000-4000-8000-000000000002');
    [$une, $deux] = [dsoFiche($m), dsoFiche($m)];
    foreach ([[$petite, $une], [$grande, $une], [$grande, $deux], [$petite, $deux]] as [$seq, $fiche]) {
        dsoServie($m, $seq, $fiche, '2026-11-01 10:00:00+00');
    }

    expect(array_column(dsoLecteur()->pourEntreprises($m['ws'], [$une[0], $deux[0]]), 'campagne'))->toBe(['Campagne B ZZ', 'Campagne B ZZ'])
        ->and(array_column(dsoLecteur()->pourContacts($m['ws'], [$une[1], $deux[1]]), 'campagne'))->toBe(['Campagne B ZZ', 'Campagne B ZZ']);
});

test('une opposition ou une réponse reçue APRÈS le dernier message compte, même écrite en réponse à une campagne plus ancienne', function (string $evenement, string $attendu) {
    $m = dsoMonde();
    $premier = dsoFiche($m);
    $collegue = dsoFiche($m, $premier[0]);
    dsoServie($m, dsoSequence($m, 'Campagne ancienne ZZ'), $premier, '2026-09-01 10:00:00+00', null, $evenement); // reçu maintenant
    dsoServie($m, dsoSequence($m, 'Campagne récente ZZ'), $collegue, '2026-09-15 10:00:00+00', 'entreprise_arretee');

    $lu = dsoLecteur()->pourEntreprises($m['ws'], [$premier[0]])[$premier[0]];

    expect($lu['campagne'])->toBe('Campagne récente ZZ')->and($lu['resultat'])->toBe($attendu);
})->with([['opposition', 'oppose'], ['reponse', 'repondu'], 'le refus d\'une autre adresse ne dit rien du dernier message' => ['rebond_dur', 'parti']]);

test('un STOP plus ancien que le dernier message n\'est pas prêté à la campagne suivante, servie à un collègue', function () {
    $m = dsoMonde();
    $premier = dsoFiche($m);
    $collegue = dsoFiche($m, $premier[0]);
    dsoServie($m, dsoSequence($m, 'Campagne ancienne ZZ'), $premier, '2026-09-01 10:00:00+00', null, 'stop');
    dsoServie($m, dsoSequence($m, 'Campagne récente ZZ'), $collegue, now()->addDay()->toIso8601String());

    expect(dsoLecteur()->pourEntreprises($m['ws'], [$premier[0]])[$premier[0]]['resultat'])->toBe('parti');
});

test('la même personne sous deux fiches (même clé) : chacune voit le message reçu par l\'autre, dans son espace seulement', function () {
    $m = dsoMonde();
    $servie = dsoFiche($m);
    $jumelle = dsoFiche($m);
    $autre = dsoMonde();
    $ailleurs = dsoFiche($autre);
    DB::table('contacts')->whereIn('id', [$servie[1], $jumelle[1], $ailleurs[1]])->update(['person_key' => str_repeat('b', 64)]);
    dsoServie($m, dsoSequence($m, 'Campagne ZZ'), $servie, '2026-11-01 10:00:00+00', 'reponse');

    $lu = dsoLecteur()->pourContacts($m['ws'], [$servie[1], $jumelle[1]]);

    expect($lu)->toHaveCount(2)->and($lu[$jumelle[1]])->toBe($lu[$servie[1]])->and($lu[$jumelle[1]]['resultat'])->toBe('repondu')
        ->and(dsoLecteur()->pourContacts($autre['ws'], [$ailleurs[1], $servie[1]]))->toBe([]);
});
