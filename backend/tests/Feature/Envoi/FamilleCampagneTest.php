<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Envoi\Campagnes\BilanCampagne;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SuiviFamille;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\GardeDepart;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * Famille de campagne (« la même campagne, pour les nouveaux ») et délai entre deux campagnes différentes. Chaque comportement est joué
 * par la vraie préparation ; un envoi passé est écrit au registre. Données fictives (`*.example.test`). Aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

function famEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Famille', 'slug' => 'fam-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param  array<string, mixed>  $contact  @return int contact */
function famContact(string $ws, int $entreprise, array $contact = []): int
{
    return (int) DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Prenom',
        'last_name' => 'Nom' . Str::random(8), 'email' => 'p.' . Str::lower(Str::random(10)) . '@societe.example.test', 'email_status' => 'valid']);
}

/** Une entreprise ordinaire d'une personne. @return array{int, int} [entreprise, contact] */
function famFiche(string $ws, array $contact = []): array
{
    $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'discovery_source' => 'insee']));

    return [$e, famContact($ws, $e, $contact)];
}

/** @param  list<int>  $entreprises */
function famListe(string $ws, array $entreprises): int
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }

    return $liste;
}

/** @param  list<array<string, mixed>>  $membres */
function famSegment(string $ws, array $membres): int
{
    $audience = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'Segment ' . Str::random(6), 'refreshed_at' => now()]);
    DB::table('audience_members')->insert(array_map(static fn (array $m): array => ['audience_id' => $audience, 'workspace_id' => $ws, 'company_id' => $m[0], 'contact_id' => $m[1]], $membres));

    return $audience;
}

/** Deux étapes au texte unique : « déjà reçu CE message » ne joue jamais à la place de la famille. */
function famEtapes(string $ws): array
{
    $s = app(ServiceMessagesTypes::class);
    $texte = Str::random(8);

    return array_map(static function (int $rang) use ($s, $ws, $texte): array {
        $m = $s->creer($ws, "Etape {$rang} {$texte}", "Objet {$rang} {$texte}", "Corps {$rang} {$texte}", 'le fondateur');
        $s->valider($ws, $m['id'], 1);

        return ['etape' => $rang, 'message_id' => $m['id'], 'delai_jours' => $rang === 1 ? 0 : 3];
    }, [1, 2]);
}

function famProgrammer(string $id): void
{
    $ws = (string) DB::table('envoi_campagnes')->where('id', $id)->value('workspace_id');
    app(DepotCampagnes::class)->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-fam-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);
}

function famCampagne(string $ws, string $type, int $reference): string
{
    $etapes = famEtapes($ws);
    $id = app(DepotCampagnes::class)->creer(
        $ws,
        'Campagne fictive',
        ['type' => $type, 'reference' => (string) $reference, 'libelle' => 'Cible fictive'],
        [],
        count($etapes),
        ['contenu' => ['sequence' => $etapes], 'etapes_faites' => []],
        'le fondateur',
    );
    famProgrammer($id);

    return $id;
}

/** La copie, avec un autre texte (« texte corrigé ») et une autre cible, puis programmée. */
function famCopie(string $ws, string $source, ?string $type = null, ?int $reference = null, bool $meme = true): string
{
    $copie = app(GestesCampagne::class)->dupliquer($ws, $source, ['nom' => 'Copie ' . Str::random(6), 'garder_cible' => true, 'garder_messages' => false, 'meme_campagne' => $meme], 'le fondateur', null);
    $etapes = famEtapes($ws);
    $changes = ['saisie' => ['contenu' => ['sequence' => $etapes], 'etapes_faites' => []], 'nb_etapes' => count($etapes)];
    if ($type !== null) {
        $changes['cible'] = ['type' => $type, 'reference' => (string) $reference, 'libelle' => 'Cible fictive'];
    }
    app(DepotCampagnes::class)->modifier($ws, (string) $copie->id, 1, $changes);
    DB::table('envoi_campagnes')->where('id', $copie->id)->update(['version' => DB::raw('version + 1'), 'statut' => 'a_valider']);
    DB::table('envoi_campagnes')->where('id', $copie->id)->update(['version' => DB::raw('version + 1'), 'statut' => 'programmee']);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $copie->id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return (string) $copie->id;
}

/** Prépare la campagne et rend les contacts inscrits. @return list<int> */
function famPreparer(string $ws, string $id): array
{
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    $service = new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class));
    $service->materialiser($ws, $id, new DateTimeImmutable('2026-11-16 07:00', new DateTimeZone('Europe/Paris')));
    $sequence = (string) DB::table('envoi_campagnes')->where('id', $id)->value('sequence_id');

    return DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->orderBy('contact_id')->pluck('contact_id')->map(static fn ($v): int => (int) $v)->all();
}

/** @return array<string, mixed> */
function famCompteurs(string $id): array
{
    return (array) json_decode((string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->value('compteurs'), true);
}

/** Le premier message de chaque inscrit est parti à cette date : une ligne au registre, l'inscription est finie. */
function famPartir(string $ws, string $id, string $le): void
{
    $auteur = AuteurRegistre::pour($ws);
    $sequence = (string) DB::table('envoi_campagnes')->where('id', $id)->value('sequence_id');
    foreach (DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->get() as $i) {
        $depart = (string) Str::uuid();
        DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws, 'user_id' => $auteur, 'cle_depart' => 'zz-' . $depart,
            'empreinte_destinataire' => hash('sha256', 'd' . $depart), 'empreinte_message' => hash('sha256', 'm' . $depart), 'issue' => 'parti']);
        DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd' . $depart),
            'parti_le' => $le, 'origine' => 'campagne', 'entreprise_id' => $i->entreprise_id, 'contact_id' => $i->contact_id,
            'campagne_id' => $id, 'sequence_id' => $sequence, 'inscription_id' => $i->id, 'etape' => 1]);
    }
    DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->update(['statut' => 'terminee']);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 07:00:00', 'Europe/Paris'));
    config(['envoi.plafond_jour' => 20]);
    $this->ws = famEspace();
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
});

test('famille 1 : la même campagne au texte corrigé, sur une liste qui a grossi : seuls les nouveaux partent, même des mois après', function () {
    [$a, $ca] = famFiche($this->ws);
    [$b, $cb] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a, $b]));
    expect(famPreparer($this->ws, $source))->toBe([$ca, $cb]);
    famPartir($this->ws, $source, '2025-01-10 10:00:00+01');
    [$n, $cn] = famFiche($this->ws);

    $copie = famCopie($this->ws, $source, 'liste', famListe($this->ws, [$a, $b, $n]));

    expect(famPreparer($this->ws, $copie))->toBe([$cn])
        ->and(famCompteurs($copie)['deja_recu_campagne'])->toBe(2)->and(famCompteurs($copie)['membres'])->toBe(3);
});

test('famille 2 : collègue remplaçante : l\'entreprise a déjà reçu la campagne, personne ne prend la place', function () {
    [$a, $ca] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famPreparer($this->ws, $source);
    famPartir($this->ws, $source, '2025-01-10 10:00:00+01');
    DB::table('contacts')->where('id', $ca)->update(['deleted_at' => now()]);
    famContact($this->ws, $a);

    $copie = famCopie($this->ws, $source);

    expect(famPreparer($this->ws, $copie))->toBe([])->and(famCompteurs($copie)['deja_recu_campagne'])->toBe(1);
});

test('famille 3 : la personne a changé d\'adresse, ou a une seconde fiche ailleurs : elle ne reçoit pas de nouveau, sa collègue d\'ailleurs oui', function () {
    [$a, $ca] = famFiche($this->ws, ['person_key' => 'zz-personne-1']);
    [$b, $cb] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a, $b]));
    famPreparer($this->ws, $source);
    famPartir($this->ws, $source, '2025-01-10 10:00:00+01');
    // `b` : même personne, nouvelle adresse ET nouvelle entreprise ; `a` : la même personne sous une autre fiche, avec une collègue.
    [$x, $autre] = famFiche($this->ws, ['person_key' => 'zz-personne-1']);
    $collegue = famContact($this->ws, $x);
    [$y] = famFiche($this->ws);
    DB::table('contacts')->where('company_id', $y)->update(['deleted_at' => now()]);
    DB::table('contacts')->where('id', $cb)->update(['company_id' => $y, 'email' => 'nouvelle.adresse@societe.example.test']);

    $copie = famCopie($this->ws, $source, 'liste', famListe($this->ws, [$x, $y]));

    expect(famPreparer($this->ws, $copie))->toBe([$collegue])->and(famCompteurs($copie)['deja_recu_campagne'])->toBe(1)->and($autre)->not->toBe($collegue);
});

test('famille 4 : fiches fusionnées : la fiche gardée a déjà reçu', function () {
    [$absorbee] = famFiche($this->ws);
    [$gardee] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$absorbee]));
    famPreparer($this->ws, $source);
    famPartir($this->ws, $source, '2025-01-10 10:00:00+01');
    DB::table('companies')->where('id', $absorbee)->update(['siren' => null, 'foreign_id' => 'zz-' . $absorbee]);
    WorkspaceContext::run($this->ws, fn () => app(FusionFiches::class)->fusionner($this->ws, $gardee, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));

    $copie = famCopie($this->ws, $source, 'liste', famListe($this->ws, [$gardee]));

    expect(famPreparer($this->ws, $copie))->toBe([])->and(famCompteurs($copie)['deja_recu_campagne'])->toBe(1);
});

test('famille 5 : « dupliquer » garde la famille d\'origine, même de copie en copie ; « une autre campagne » en ouvre une neuve', function () {
    [$a] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    $famille = static fn (string $id): ?string => DB::table('envoi_campagnes')->where('id', $id)->value('famille_id');

    $copie = famCopie($this->ws, $source);
    $copieDeCopie = famCopie($this->ws, $copie);
    $autre = famCopie($this->ws, $source, meme: false);

    expect($famille($source))->toBeNull()->and($famille($copie))->toBe($source)->and($famille($copieDeCopie))->toBe($source)->and($famille($autre))->toBeNull();
});

test('famille 6 : collègue NON visée active dans une autre campagne : la personne visée n\'est pas inscrite', function () {
    [$a, $premier] = famFiche($this->ws);
    $second = famContact($this->ws, $a);
    $source = famCampagne($this->ws, 'audience', famSegment($this->ws, [[$a, $premier]]));
    expect(famPreparer($this->ws, $source))->toBe([$premier]);

    $autre = famCampagne($this->ws, 'audience', famSegment($this->ws, [[$a, $second]]));

    expect(famPreparer($this->ws, $autre))->toBe([])->and(famCompteurs($autre)['deja_en_sequence'])->toBe(1);
});

test('famille 7 : deux campagnes préparées l\'une pendant l\'autre : au dernier contrôle, l\'entreprise n\'est inscrite qu\'une fois', function () {
    [$a, $premier] = famFiche($this->ws);
    $second = famContact($this->ws, $a);
    $une = famCampagne($this->ws, 'audience', famSegment($this->ws, [[$a, $premier]]));
    $deux = famCampagne($this->ws, 'audience', famSegment($this->ws, [[$a, $second]]));
    $armee = new ArrayObject(['oui' => true]);
    DB::beforeExecuting(function (string $sql) use ($armee, $deux): void {
        // La seconde préparation passe entre la sélection et l'écriture de la première.
        if ($armee['oui'] && str_starts_with(ltrim($sql), 'SELECT statut, sequence_id, envoi_prevu_le, cible')) {
            $armee['oui'] = false;
            famPreparer((string) DB::table('envoi_campagnes')->where('id', $deux)->value('workspace_id'), $deux);
        }
    });

    famPreparer($this->ws, $une);

    $inscrits = DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('entreprise_id', $a)->pluck('empreinte_adresse');
    expect($inscrits)->toHaveCount(1)->and(trim((string) $inscrits[0]))->toBe(ListeSuppression::empreinte((string) DB::table('contacts')->where('id', $second)->value('email')))
        ->and(famCompteurs($une)['deja_en_sequence'])->toBe(1)->and(famCompteurs($une)['retenus'])->toBe(0);
});

/** Une autre campagne a écrit à ces fiches il y a `$jours` jours ; rend la nouvelle campagne, autre texte, sur les mêmes entreprises. */
function famDejaEcrit(string $ws, array $entreprises, int $jours): string
{
    $liste = famListe($ws, $entreprises);
    $ancienne = famCampagne($ws, 'liste', $liste);
    famPreparer($ws, $ancienne);
    famPartir($ws, $ancienne, now()->subDays($jours)->toIso8601String());

    return famCampagne($ws, 'liste', $liste);
}

function famRegler(string $ws, string $cle, string $valeur): void
{
    DB::table('envoi_reglages')->insert(['workspace_id' => $ws, 'cle' => $cle, 'valeur' => $valeur, 'auteur' => 'le fondateur']);
}

test('délai 1 : 90 jours par défaut entre deux campagnes, avec la date à laquelle l\'entreprise redevient possible', function (int $jours, int $inscrits) {
    [$a] = famFiche($this->ws);

    $nouvelle = famDejaEcrit($this->ws, [$a], $jours);

    expect(famPreparer($this->ws, $nouvelle))->toHaveCount($inscrits)->and(famCompteurs($nouvelle)['sollicitee_recemment'])->toBe(1 - $inscrits)
        ->and(famCompteurs($nouvelle)['redevient_possible_le'] ?? null)->toBe($inscrits === 1 ? null : (int) now('Europe/Paris')->addDays(90 - $jours)->format('Ymd'));
})->with([[1, 0], [89, 0], [91, 1]]);

test('délai 2 : réglable de 0 à 365 ; une valeur illisible vaut 90 ; le délai de recontact relevé à l\'écran compte aussi', function (array $reglages, int $jours, int $inscrits) {
    [$a] = famFiche($this->ws);
    foreach ($reglages as $cle => $valeur) {
        famRegler($this->ws, $cle, $valeur);
    }

    expect(famPreparer($this->ws, famDejaEcrit($this->ws, [$a], $jours)))->toHaveCount($inscrits);
})->with([
    'raccourci à 30' => [['envoi.delai_entreprise_jours' => '30', 'envoi.delai_personne_jours' => '30'], 45, 1],
    'éteint' => [['envoi.delai_entreprise_jours' => '0', 'envoi.delai_personne_jours' => '0'], 1, 1],
    'allongé à 365' => [['envoi.delai_entreprise_jours' => '365'], 200, 0],
    'illisible' => [['envoi.delai_entreprise_jours' => 'abc', 'envoi.delai_personne_jours' => '-5'], 89, 0],
    'hors bornes' => [['envoi.delai_entreprise_jours' => '4000', 'envoi.delai_personne_jours' => '4000'], 91, 1],
    'écran : 180 jours' => [['regles.delai_recontact_jours' => '180'], 120, 0],
]);

test('délai 3 : la personne sollicitée sous une autre fiche attend aussi, sa collègue peut être prise', function () {
    [$a] = famFiche($this->ws, ['person_key' => 'zz-personne-2']);
    $ancienne = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famPreparer($this->ws, $ancienne);
    famPartir($this->ws, $ancienne, now()->subDays(10)->toIso8601String());
    [$b] = famFiche($this->ws, ['person_key' => 'zz-personne-2']);
    $collegue = famContact($this->ws, $b);

    $nouvelle = famCampagne($this->ws, 'liste', famListe($this->ws, [$b]));

    expect(famPreparer($this->ws, $nouvelle))->toBe([$collegue]);
});

test('délai 4 : jours du calendrier de Paris : le 90e jour, dès le matin, l\'entreprise est possible, et c\'est la date annoncée', function (string $parti, int $inscrits, ?int $possible) {
    [$a] = famFiche($this->ws);
    $liste = famListe($this->ws, [$a]);
    $ancienne = famCampagne($this->ws, 'liste', $liste);
    famPreparer($this->ws, $ancienne);
    famPartir($this->ws, $ancienne, $parti);

    $nouvelle = famCampagne($this->ws, 'liste', $liste);

    expect(famPreparer($this->ws, $nouvelle))->toHaveCount($inscrits)->and(famCompteurs($nouvelle)['redevient_possible_le'] ?? null)->toBe($possible);
})->with([ // on prépare le 16/11/2026 à 7 h ; le 18/08 est 90 jours plus tôt, à l'heure d'été
    'parti le 18/08 à 16 h' => ['2026-08-18 16:00:00+02', 1, null],
    'parti le 19/08 à 0 h 30 (encore le 18 en temps universel)' => ['2026-08-18 22:30:00+00', 0, 20261117],
    'parti le 18/08 à 23 h 30' => ['2026-08-18 21:30:00+00', 1, null],
]);

test('délai 5 : l\'entreprise et la personne attendent chacune leur délai : la date annoncée est la plus tardive des deux', function () {
    famRegler($this->ws, 'envoi.delai_entreprise_jours', '30');
    famRegler($this->ws, 'envoi.delai_personne_jours', '120');
    [$a] = famFiche($this->ws);

    $nouvelle = famDejaEcrit($this->ws, [$a], 10);

    expect(famPreparer($this->ws, $nouvelle))->toBe([])->and(famCompteurs($nouvelle)['redevient_possible_le'])->toBe((int) now('Europe/Paris')->addDays(110)->format('Ymd'));
});

test('famille 9 : aucun réglage ne lève la règle : délais à zéro et « déjà reçu » décoché, la même campagne n\'écrit pas deux fois', function () {
    famRegler($this->ws, 'envoi.delai_entreprise_jours', '0');
    famRegler($this->ws, 'envoi.delai_personne_jours', '0');
    [$a] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famPreparer($this->ws, $source);
    famPartir($this->ws, $source, now()->subDay()->toIso8601String());

    $copie = famCopie($this->ws, $source);
    DB::table('envoi_campagnes')->where('id', $copie)->update(['saisie' => DB::raw("saisie || '{\"exclure_deja_recus\": false}'::jsonb"), 'version' => DB::raw('version + 1')]);

    expect(famPreparer($this->ws, $copie))->toBe([])->and(famCompteurs($copie)['deja_recu_campagne'])->toBe(1);
});

test('famille 10 : une adresse rejetée compte comme une sollicitation : ni la même campagne, ni une autre avant le délai', function () {
    [$a, $ca] = famFiche($this->ws);
    famContact($this->ws, $a);
    $liste = famListe($this->ws, [$a]);
    $source = famCampagne($this->ws, 'liste', $liste);
    expect(famPreparer($this->ws, $source))->toBe([$ca]);
    famPartir($this->ws, $source, now()->subDays(10)->toIso8601String());
    DB::table('envoi_inscriptions')->where('contact_id', $ca)->update(['statut' => 'arretee', 'motif_arret' => 'rebond_dur', 'arretee_le' => now()]);

    $copie = famCopie($this->ws, $source);
    $autre = famCampagne($this->ws, 'liste', $liste);

    expect(famPreparer($this->ws, $copie))->toBe([])->and(famCompteurs($copie)['deja_recu_campagne'])->toBe(1)
        ->and(famPreparer($this->ws, $autre))->toBe([])->and(famCompteurs($autre)['sollicitee_recemment'])->toBe(1);
});

test('famille 11 : la famille se pose à la création : le rôle applicatif ne peut ni la changer ni la vider ensuite', function (?string $valeur) {
    [$a] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    $copie = famCopie($this->ws, $source);
    $role = '"' . config('database.connections.pgsql_app.username') . '"';

    $refus = null;
    WorkspaceContext::run($this->ws, function () use ($role, $copie, $valeur, &$refus): void {
        DB::statement('SET ROLE ' . $role);
        try {
            DB::transaction(fn () => DB::table('envoi_campagnes')->where('id', $copie)->update(['famille_id' => $valeur]));
        } catch (QueryException $e) {
            $refus = $e->getCode();
        } finally {
            DB::statement('RESET ROLE');
        }
    });

    expect($refus)->toBe('42501')->and(DB::table('envoi_campagnes')->where('id', $copie)->value('famille_id'))->toBe($source);
})->with(['autre famille' => ['11111111-1111-4111-8111-111111111111'], 'vide' => [null]]);

test('famille 12 : arrêtée au départ pour le délai, l\'entreprise est reprise par un passage suivant de la même campagne', function () {
    [$a, $ca] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famPreparer($this->ws, $source);
    DB::table('envoi_inscriptions')->where('contact_id', $ca)->update(['statut' => 'arretee', 'motif_arret' => 'garde:sollicitee_recemment', 'arretee_le' => now()]);

    expect(famPreparer($this->ws, famCopie($this->ws, $source)))->toBe([$ca]);
});

test('famille 13 : une campagne d\'un autre espace ne compte pas, même désignée comme famille', function () {
    $ailleurs = famEspace();
    [$x] = famFiche($ailleurs);
    $etrangere = famCampagne($ailleurs, 'liste', famListe($ailleurs, [$x]));
    famPreparer($ailleurs, $etrangere);
    famPartir($ailleurs, $etrangere, now()->subDay()->toIso8601String());
    [$a, $ca] = famFiche($this->ws);

    $ici = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    DB::table('envoi_campagnes')->where('id', $ici)->update(['famille_id' => $etrangere, 'version' => DB::raw('version + 1')]);

    expect(famPreparer($this->ws, $ici))->toBe([$ca])
        ->and(fn () => app(GestesCampagne::class)->dupliquer($this->ws, $etrangere, ['nom' => 'Copie', 'garder_cible' => true, 'garder_messages' => false], 'x', null))->toThrow(CampagneRefusee::class);
});

test('famille 8 : deux campagnes préparées EN MÊME TEMPS (processus réels) : chaque entreprise n\'est inscrite que dans une', function () {
    Carbon::setTestNow(); // les processus lisent la vraie horloge
    $db = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $db->table('workspaces')->insert(['id' => $ws, 'slug' => 'zz-fam-' . substr($ws, 0, 6), 'name' => 'Concurrence familles', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    try {
        $sequence = [];
        foreach ([1, 2] as $rang) {
            $m = (string) Str::uuid();
            $db->table('envoi_modeles')->insert(['id' => $m, 'workspace_id' => $ws, 'nom' => 'M' . $rang, 'cree_par' => 'r']);
            $db->table('envoi_modele_versions')->insert(['workspace_id' => $ws, 'modele_id' => $m, 'numero' => 1, 'objet' => 'Objet ' . $rang, 'corps' => 'Corps ' . $rang, 'auteur' => 'r']);
            $db->table('envoi_modeles')->where('id', $m)->update(['statut' => 'a_relire']);
            $db->table('envoi_modeles')->where('id', $m)->update(['statut' => 'valide', 'version_validee' => 1]);
            $sequence[] = ['etape' => $rang, 'message_id' => $m, 'delai_jours' => $rang - 1];
        }
        $liste = (int) $db->table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste']);
        for ($i = 1; $i <= 12; $i++) {
            $e = (int) $db->table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => O::siren(), 'denomination' => 'Société fictive', 'discovery_source' => 'insee', 'entity_nature' => 'entreprise', 'legal_form' => '5710']);
            $db->table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $i, 'email' => "prenom.nomf{$i}.{$e}@societe.example.test", 'email_status' => 'valid']);
            $db->table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
        }
        $db->table('fonctions_espace')->insert(['espace_id' => $ws, 'fonction' => 'segment.entreprises', 'ouverte' => true]);
        $campagnes = [];
        foreach ([1, 2] as $n) {
            $campagnes[$n] = $camp = (string) Str::uuid();
            $db->table('envoi_campagnes')->insert(['id' => $camp, 'workspace_id' => $ws, 'nom' => 'Campagne ' . $n, 'cible' => json_encode(['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'l']),
                'nb_etapes' => 2, 'saisie' => json_encode(['contenu' => ['sequence' => $sequence], 'etapes_faites' => []]), 'cree_par' => 'r']);
            foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $v) {
                $db->table('envoi_campagnes')->where('id', $camp)->update(['statut' => $statut, 'version' => $v]);
            }
            $db->table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $camp, 'transition' => 'a_valider>programmee', 'auteur' => 'r', 'motif' => 'x',
                'cle_idempotence' => 'cle-fam-' . $n . substr($ws, 0, 6), 'cree_le' => $db->raw("now() - interval '10 minutes'")]);
        }
        $lancer = static function (string $camp, float $depart) use ($ws): array {
            $p = proc_open([PHP_BINARY, base_path('tests/Support/materialisation-concurrente.php'), $ws, $camp, sprintf('%.4F', $depart)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);

            return [$p, $tubes];
        };
        $finir = static function (array $lance): int {
            stream_get_contents($lance[1][1]);
            stream_get_contents($lance[1][2]);

            return proc_close($lance[0]);
        };
        $depart = microtime(true) + 4;
        foreach (array_map(static fn (string $c): array => $lancer($c, $depart), $campagnes) as $lance) {
            expect($finir($lance))->toBeIn([0, 3]);
        }
        foreach ($campagnes as $camp) { // un perdant (« concurrence ») reprend seul
            for ($i = 0; $i < 6 && $db->table('envoi_campagnes_materialisations')->where('campagne_id', $camp)->value('etat') !== 'terminee'; $i++) {
                expect($finir($lancer($camp, 0.0)))->toBeIn([0, 3]);
            }
            expect($db->table('envoi_campagnes_materialisations')->where('campagne_id', $camp)->value('etat'))->toBe('terminee');
        }
        $inscrites = $db->table('envoi_inscriptions')->where('workspace_id', $ws)->pluck('entreprise_id')->all();
        expect($inscrites)->toHaveCount(12)->and(array_unique($inscrites))->toHaveCount(12);
    } finally {
        try {
            $db->statement("SET session_replication_role = 'replica'");
            foreach (['envoi_inscriptions', 'envoi_campagnes_materialisations', 'envoi_campagnes_cibles_figees', 'envoi_sequences_gestes', 'envoi_sequence_etapes', 'envoi_campagnes_journal', 'listes_manuelles_membres'] as $t) {
                $db->table($t)->where('workspace_id', $ws)->delete();
            }
            $db->table('envoi_campagnes')->where('workspace_id', $ws)->update(['sequence_id' => null]);
            $db->table('envoi_sequences')->where('workspace_id', $ws)->delete();
            $db->table('envoi_campagnes')->where('workspace_id', $ws)->delete();
            $db->table('envoi_modeles')->where('workspace_id', $ws)->update(['version_validee' => null, 'statut' => 'brouillon']);
            foreach (['envoi_modele_versions', 'envoi_modeles', 'listes_manuelles', 'contacts', 'companies'] as $t) {
                $db->table($t)->where('workspace_id', $ws)->delete();
            }
            $db->table('fonctions_espace')->where('espace_id', $ws)->delete();
            $db->table('workspaces')->where('id', $ws)->delete();
        } finally {
            $db->statement("SET session_replication_role = 'origin'");
        }
    }
});

/** @param  list<string>  $campagnes */
function famExclure(string $id, array $campagnes): void
{
    $saisie = json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('saisie'), true);
    DB::table('envoi_campagnes')->where('id', $id)->update(['saisie' => json_encode(['exclure_campagnes' => $campagnes] + $saisie), 'version' => DB::raw('version + 1')]);
}

test('exclure 1 : « ceux qui ont reçu cette autre campagne » sont écartés, sa copie comprise, même sans aucun délai', function () {
    DB::table('envoi_reglages')->insert([
        ['workspace_id' => $this->ws, 'cle' => 'envoi.delai_entreprise_jours', 'valeur' => '0', 'auteur' => 'test'],
        ['workspace_id' => $this->ws, 'cle' => 'envoi.delai_personne_jours', 'valeur' => '0', 'auteur' => 'test'],
    ]);
    [$a] = famFiche($this->ws);
    [$b] = famFiche($this->ws);
    [$n, $cn] = famFiche($this->ws);
    $exclue = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famPreparer($this->ws, $exclue);
    famPartir($this->ws, $exclue, '2025-01-10 10:00:00+01');
    $copie = famCopie($this->ws, $exclue, 'liste', famListe($this->ws, [$b]));
    famPreparer($this->ws, $copie);
    famPartir($this->ws, $copie, '2025-02-10 10:00:00+01');

    $neuve = famCampagne($this->ws, 'liste', famListe($this->ws, [$a, $b, $n]));
    famExclure($neuve, [$exclue]);

    expect(famPreparer($this->ws, $neuve))->toBe([$cn])
        ->and(famCompteurs($neuve)['campagne_exclue'])->toBe(2);
});

test('exclure 2 : au premier départ aussi, un message de la campagne exclue parti depuis la préparation arrête l\'inscription', function () {
    DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => 'envoi.delai_entreprise_jours', 'valeur' => '0', 'auteur' => 'test']);
    [$a, $ca] = famFiche($this->ws);
    $exclue = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famPreparer($this->ws, $exclue);
    DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->update(['statut' => 'terminee']);
    $neuve = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famExclure($neuve, [$exclue]);
    expect(famPreparer($this->ws, $neuve))->toBe([$ca]);
    $sequence = (string) DB::table('envoi_campagnes')->where('id', $neuve)->value('sequence_id');
    $inscription = (string) DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->value('id');
    $garde = fn (): ?string => WorkspaceContext::run($this->ws, fn () => DB::transaction(fn () => app(GardeDepart::class)->premierContact($this->ws, $sequence, $inscription, $a, $ca, new DateTimeImmutable('2026-11-16 09:00 Europe/Paris'))));
    expect($garde())->toBeNull();

    famPartir($this->ws, $exclue, '2026-11-16 08:00:00+01');

    expect($garde())->toBe('campagne_exclue');
});

test('exclure 4 : une campagne exclue introuvable, ou d\'un autre espace, n\'empêche ni l\'aperçu, ni la préparation, ni le départ', function () {
    $ailleurs = famEspace();
    [$x] = famFiche($ailleurs);
    $etrangere = famCampagne($ailleurs, 'liste', famListe($ailleurs, [$x]));
    famPreparer($ailleurs, $etrangere);
    famPartir($ailleurs, $etrangere, '2025-01-10 10:00:00+01');
    [$a, $ca] = famFiche($this->ws);
    $id = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    famExclure($id, [(string) Str::uuid(), $etrangere]);

    expect(famApercu($this->ws, $id)['restant'])->toBe(1)->and(famPreparer($this->ws, $id))->toBe([$ca]);
    $sequence = (string) DB::table('envoi_campagnes')->where('id', $id)->value('sequence_id');
    $inscription = (string) DB::table('envoi_inscriptions')->where('sequence_id', $sequence)->value('id');
    expect(WorkspaceContext::run($this->ws, fn () => DB::transaction(fn () => app(GardeDepart::class)->premierContact($this->ws, $sequence, $inscription, $a, $ca, new DateTimeImmutable('2026-11-16 09:00 Europe/Paris')))))->toBeNull();
});

test('exclure 3 : « dupliquer » avec la même cible garde les campagnes exclues', function () {
    [$a] = famFiche($this->ws);
    $source = famCampagne($this->ws, 'liste', famListe($this->ws, [$a]));
    $autre = (string) Str::uuid();
    famExclure($source, [$autre]);
    $g = app(GestesCampagne::class);
    $copie = fn (bool $garde): array => json_decode((string) $g->dupliquer($this->ws, $source, ['nom' => 'C ' . Str::random(6), 'garder_cible' => $garde, 'garder_messages' => false], 'le fondateur', null)->saisie, true);

    expect($copie(true)['exclure_campagnes'])->toBe([$autre])->and($copie(false))->not->toHaveKey('exclure_campagnes');
});

/** La préparation réelle et l'aperçu de l'assistant sur la même campagne : compteurs comparables, motif par motif. */
function famApercu(string $ws, string $id): array
{
    $c = DB::table('envoi_campagnes')->where('id', $id)->first();

    return app(AssistantCreation::class)->estimer($ws, (array) json_decode((string) $c->cible, true), $id);
}

/** @return array<string, int> motifs non nuls, sous-comptes hors somme exclus */
function famMotifs(array $compteurs): array
{
    $motifs = array_filter(
        array_intersect_key($compteurs, array_flip([...SelectionDestinataires::MOTIFS, 'adresse_invalide', 'adresse_risquee', 'adresse_a_verifier', 'deja_recu'])),
        static fn (mixed $n): bool => $n > 0,
    );
    ksort($motifs);

    return $motifs;
}

test('aperçu fidèle : retenus à l\'aperçu = inscrits à la préparation, motif par motif', function (string $type) {
    $ws = $this->ws;
    [$bonne] = famFiche($ws);
    [$autreBonne] = famFiche($ws);
    famContact($ws, $autreBonne); // collègue : une seule fois par entreprise
    [$recente] = famFiche($ws);
    [$passee] = famFiche($ws);
    [$exclue] = famFiche($ws);
    [$sansAdresse] = famFiche($ws, ['email' => null]);
    [$aVerifier] = famFiche($ws, ['email_status' => null]);
    [$invalide] = famFiche($ws, ['email_status' => 'invalid']);
    [$cliente] = famFiche($ws);
    DB::table('companies')->where('id', $cliente)->update(['lifecycle_stage' => 'client']);
    $sansContact = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société sans personne', 'discovery_source' => 'insee']));
    [$dejaRecu, $contactRecu] = famFiche($ws);

    // Une autre campagne, hier : délai non écoulé. Une autre encore, ancienne, que l'on exclut.
    $hier = famCampagne($ws, 'liste', famListe($ws, [$recente]));
    famPreparer($ws, $hier);
    famPartir($ws, $hier, '2026-11-13 10:00:00+01');
    $vieille = famCampagne($ws, 'liste', famListe($ws, [$exclue]));
    famPreparer($ws, $vieille);
    famPartir($ws, $vieille, '2025-01-10 10:00:00+01');

    $toutes = [$bonne, $autreBonne, $recente, $passee, $exclue, $sansAdresse, $aVerifier, $invalide, $cliente, $sansContact, $dejaRecu];
    $id = famCampagne($ws, 'liste', famListe($ws, $toutes));
    famExclure($id, [$vieille]);
    if ($type === 'tous') {
        DB::table('envoi_campagnes')->where('id', $id)->update(['cible' => json_encode(['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous']), 'version' => DB::raw('version + 1')]);
    }
    // « Déjà reçu ce message » : un départ au registre du même texte vers cette adresse.
    $message = json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('saisie'), true)['contenu']['sequence'][0]['message_id'];
    $v = DB::table('envoi_modele_versions')->where('modele_id', $message)->first();
    $depart = (string) Str::uuid();
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws, 'user_id' => AuteurRegistre::pour($ws), 'cle_depart' => 'zz-' . $depart,
        'empreinte_destinataire' => EmpreinteRegistre::calculer($ws, (string) DB::table('contacts')->where('id', $contactRecu)->value('email')),
        'empreinte_message' => Sequenceur::empreinteMessage((string) $v->objet, (string) $v->corps), 'issue' => 'parti']);

    $apercu = famApercu($ws, $id);
    $inscrits = famPreparer($ws, $id);

    expect($apercu['restant'])->toBe(count($inscrits))
        ->and(famMotifs($apercu['exclusions']))->toBe(famMotifs(famCompteurs($id)))
        ->and(famMotifs($apercu['exclusions']))->toHaveKeys(['campagne_exclue', 'sollicitee_recemment', 'sans_contact', 'adresse_a_verifier', 'deja_recu', 'client'])
        ->and($apercu['total'])->toBe(famCompteurs($id)['membres'])
        ->and($apercu['complet'])->toBeTrue();
})->with(['liste', 'tous']);

/** Une entreprise ordinaire et ses personnes. @param list<array<string, mixed>> $personnes @return array{int, list<int>} */
function famSociete(string $ws, array $personnes, array $fiche = []): array
{
    $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, $fiche + ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'discovery_source' => 'insee']));

    return [$e, array_map(static fn (array $p): int => famContact($ws, $e, $p), $personnes)];
}

/**
 * Le jeu dur : 50 entreprises, 120 personnes, une copie de la même campagne, une campagne exclue, un délai de 90 jours. Aucune donnée réelle.
 *
 * @return array{entreprises: list<int>, membres: list<array{int, int|null}>, source: string, exclue: string, dejaRecu: int}
 */
function famJeuDur(string $ws): array
{
    $p = static fn (array $plus = []): array => ['role' => 'Gérant'] + $plus;
    $commercial = ['role' => 'Commercial'];
    $lot = static fn (int $n, array $personnes, array $fiche = []): array => array_map(static fn (): array => famSociete($ws, $personnes, $fiche), range(1, $n));
    $adresse = static fn (int $contact): string => (string) DB::table('contacts')->where('id', $contact)->value('email');
    $verdict = static fn (int $contact, string $v, ?string $motif): bool => DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $ws,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse($contact)), 'verdict' => $v, 'motif' => $motif, 'verifie_le' => now()->subDay(), 'source' => 'test']);

    $source = $lot(4, [$p(), $commercial, $p()]);
    $exclues = $lot(3, [$p(), $commercial, $p()]);
    $recentes = $lot(3, [$p(), $commercial, $p()]);
    $anciennes = $lot(2, [$p(), $commercial, $p()]);
    $bonnes = $lot(8, [$p(), $commercial, $p()]);
    $opposees = $lot(3, [$p(), $commercial, $p()]);
    $sirens = $lot(1, [$p(), $p(), $p()]);
    $rebonds = $lot(2, [$p(), $commercial]);
    $nonVerifiees = [...$lot(2, [$p(['email_status' => null])]), ...$lot(2, [$p(['email_status' => null]), $commercial])];
    $invalides = [...$lot(1, [$p(['email_status' => 'invalid'])]), ...$lot(1, [$p(['email_status' => 'invalid']), $p(['email_status' => null]), $commercial])];
    $risquees = [...$lot(1, [$p()]), ...$lot(1, [$p(), $commercial])];
    $sansMotif = $lot(1, [$p()]); // verdict écrit avant que son motif ne soit gardé
    $jumelles = $lot(4, [$p(), $commercial]);
    $personne = $lot(1, [$p(['person_key' => 'zz-jeu-1']), $commercial]);
    $sante = $lot(3, [$p(), $commercial, $p()], ['naf' => '86.10Z']);
    $divers = [
        famSociete($ws, [$p()], ['lifecycle_stage' => 'client']), famSociete($ws, []), famSociete($ws, [$p(['email' => null])]),
        famSociete($ws, [$p(['email' => 'contact@zz-generique.example.test'])]), famSociete($ws, [$p(), $commercial, $p()]), famSociete($ws, [$p(), $commercial, $p()]),
    ];
    $dejaRecu = famSociete($ws, [$p(), $commercial]);

    foreach ($opposees as $i => [, $c]) {
        ListeSuppression::inscrire($adresse($c[$i]), 'complaint', 'test');
    }
    app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', (string) DB::table('companies')->where('id', $sirens[0][0])->value('siren'), 'test', 'test');
    foreach ($rebonds as [, $c]) {
        ListeSuppression::inscrire($adresse($c[0]), 'hard_bounce', 'test');
    }
    foreach ($risquees as [, $c]) {
        $verdict($c[0], 'risque', 'role_technique');
    }
    $verdict($sansMotif[0][1][0], 'invalide', null);
    // Fiches jumelles : la première personne porte la même adresse, écrite autrement une fois sur deux.
    DB::table('contacts')->where('id', $jumelles[1][1][0])->update(['email' => $adresse($jumelles[0][1][0])]);
    DB::table('contacts')->where('id', $jumelles[3][1][1])->update(['email' => $adresse($jumelles[2][1][0])]);
    DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'subject_email' => $adresse($divers[4][1][0]), 'type' => 'access', 'status' => 'pending']);

    $ids = static fn (array $societes): array => array_column($societes, 0);
    $passer = static function (array $societes, string $le) use ($ws, $ids): string {
        $c = famCampagne($ws, 'liste', famListe($ws, $ids($societes)));
        famPreparer($ws, $c);
        famPartir($ws, $c, $le);

        return $c;
    };
    $idSource = $passer($source, '2025-01-10 10:00:00+01');
    $idExclue = $passer($exclues, '2025-02-10 10:00:00+01');
    $passer($recentes, now()->subDays(89)->toIso8601String());
    $passer($anciennes, now()->subDays(91)->toIso8601String());
    // La même personne, sollicitée hier sous une autre fiche, hors de la cible.
    $passer([famSociete($ws, [$p(['person_key' => 'zz-jeu-1'])])], now()->subDay()->toIso8601String());
    famPreparer($ws, famCampagne($ws, 'liste', famListe($ws, [$divers[5][0]]))); // en cours ailleurs

    $toutes = [...$bonnes, ...$source, ...$exclues, ...$recentes, ...$anciennes, ...$opposees, ...$sirens, ...$rebonds, ...$nonVerifiees, ...$invalides,
        ...$risquees, ...$sansMotif, ...$jumelles, ...$personne, ...$sante, ...$divers, $dejaRecu];
    usort($toutes, static fn (array $a, array $b): int => $a[0] % 7 <=> $b[0] % 7 ?: $a[0] <=> $b[0]); // jamais rangées par cas
    $membres = [];
    foreach ($toutes as [$e, $c]) {
        array_push($membres, ...($c === [] ? [[$e, null]] : array_map(static fn (int $k): array => [$e, $k], $c)));
    }

    return ['entreprises' => $ids($toutes), 'membres' => $membres, 'source' => $idSource, 'exclue' => $idExclue, 'dejaRecu' => $dejaRecu[1][1]];
}

/** Une copie « pour les nouveaux » de la première campagne, sur cette cible, avec la campagne exclue et un départ du même texte au registre. */
function famCopieDure(string $ws, array $jeu, string $type, string $reference): string
{
    $id = famCopie($ws, $jeu['source']);
    famExclure($id, [$jeu['exclue']]);
    DB::table('envoi_campagnes')->where('id', $id)->update(['cible' => json_encode(['type' => $type, 'reference' => $reference, 'libelle' => 'Cible fictive']), 'version' => DB::raw('version + 1')]);
    $message = json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('saisie'), true)['contenu']['sequence'][0]['message_id'];
    $v = DB::table('envoi_modele_versions')->where('modele_id', $message)->first();
    $depart = (string) Str::uuid();
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $ws, 'user_id' => AuteurRegistre::pour($ws), 'cle_depart' => 'zz-' . $depart,
        'empreinte_destinataire' => EmpreinteRegistre::calculer($ws, (string) DB::table('contacts')->where('id', $jeu['dejaRecu'])->value('email')),
        'empreinte_message' => Sequenceur::empreinteMessage((string) $v->objet, (string) $v->corps), 'issue' => 'parti']);

    return $id;
}

/** Prépare jusqu'au bout, par lots de `$taille`. */
function famPreparerParLots(string $ws, string $id, int $taille): void
{
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    (new MaterialisationCampagne(app(DepotCampagnes::class), new SelectionDestinataires, app(ConstructionSequence::class), app(DepotSocle::class), $taille, 200))
        ->materialiser($ws, $id, new DateTimeImmutable('2026-11-16 07:00', new DateTimeZone('Europe/Paris')));
    expect(DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->value('etat'))->toBe('terminee');
}

test('aperçu fidèle, jeu dur (50 entreprises, 120 personnes) : retenus = inscrits, motif par motif', function (string $type, int $taille) {
    $ws = $this->ws;
    $jeu = famJeuDur($ws);
    expect($jeu['entreprises'])->toHaveCount(50)->and(array_filter(array_column($jeu['membres'], 1)))->toHaveCount(120);
    $reference = match ($type) {
        'liste' => (string) famListe($ws, $jeu['entreprises']),
        'tous' => 'tous',
        default => (string) famSegment($ws, $jeu['membres']),
    };
    if ($type === 'segment par fonction') {
        DB::table('email_audiences')->where('id', $reference)->update(['destinataires_fonctions' => '{Commercial}']);
    }
    $id = famCopieDure($ws, $jeu, str_starts_with($type, 'segment') ? 'audience' : $type, $reference);

    $apercu = famApercu($ws, $id);
    famPreparerParLots($ws, $id, $taille);
    $faits = famCompteurs($id);

    expect(famMotifs($apercu['exclusions']))->toBe(famMotifs($faits))
        ->and($apercu['restant'])->toBe($faits['inscrits'])
        ->and($apercu['total'])->toBe($faits['membres'])->and($apercu['complet'])->toBeTrue()
        ->and(array_sum(famMotifs($apercu['exclusions'])) + $apercu['restant'])->toBe($apercu['total']);
    if ($type !== 'segment par fonction') {
        expect(famMotifs($apercu['exclusions']))->toHaveKeys(['opposition', 'deja_recu_campagne', 'campagne_exclue', 'sollicitee_recemment', 'deja_recu', 'doublon',
            'adresse_a_verifier', 'adresse_risquee', 'adresse_invalide', 'hors_segment', 'client', 'deja_en_sequence'])
            ->and($apercu['restant'])->toBeGreaterThan(15);
    }
})->with(['liste', 'segment', 'segment par fonction', 'tous'])->with(['un seul lot' => [200], 'lots de 7' => [7]]);

test('aperçu fidèle, jeu dur, une fiche seule : même verdict et même motif, fiche par fiche', function () {
    $ws = $this->ws;
    $jeu = famJeuDur($ws);
    $ecarts = [];
    foreach ($jeu['entreprises'] as $e) {
        DB::beginTransaction();
        $id = famCopieDure($ws, $jeu, 'carnet', (string) $e);
        $apercu = famApercu($ws, $id);
        famPreparerParLots($ws, $id, 200);
        $faits = famCompteurs($id);
        if ($apercu['restant'] !== $faits['inscrits'] || famMotifs($apercu['exclusions']) !== famMotifs($faits)) {
            $ecarts[$e] = [$apercu['restant'], famMotifs($apercu['exclusions']), $faits['inscrits'], famMotifs($faits)];
        }
        DB::rollBack();
    }

    expect($ecarts)->toBe([]);
});

test('jeu dur, d\'un passage au suivant : nouvelles entreprises annoncées = retenus à l\'aperçu = inscrits, motif par motif, et le bilan tombe juste', function (string $type, int $taille) {
    $ws = $this->ws;
    $jeu = famJeuDur($ws);
    // Premier passage sur une entreprise sur deux ; la cible grossit ensuite jusqu'aux 50.
    $debut = array_values(array_filter($jeu['entreprises'], static fn (int $e): bool => $e % 2 === 0));
    $reference = $type === 'liste' ? famListe($ws, $debut) : famSegment($ws, array_values(array_filter($jeu['membres'], static fn (array $m): bool => $m[0] % 2 === 0)));
    $premier = famCopieDure($ws, $jeu, $type === 'liste' ? 'liste' : 'audience', (string) $reference);
    famPreparerParLots($ws, $premier, $taille);
    expect(famCompteurs($premier)['inscrits'])->toBeGreaterThan(5);
    famPartir($ws, $premier, now()->subHour()->toIso8601String());
    if ($type === 'liste') {
        DB::table('listes_manuelles_membres')->insert(array_map(
            static fn (int $e): array => ['workspace_id' => $ws, 'liste_id' => $reference, 'company_id' => $e, 'origine' => 'coche'],
            array_values(array_diff($jeu['entreprises'], $debut)),
        ));
    } else { // recalcul de nuit : toutes les lignes sont réécrites
        DB::table('audience_members')->where('audience_id', $reference)->delete();
        DB::table('audience_members')->insert(array_map(static fn (array $m): array => ['audience_id' => $reference, 'workspace_id' => $ws, 'company_id' => $m[0], 'contact_id' => $m[1]], $jeu['membres']));
    }

    $annonce = (new SuiviFamille)->nouveaux($ws, $premier);
    // « Envoyer aux nouveaux » : la même campagne, la même cible, les mêmes messages, les mêmes exclusions.
    $suivant = (string) app(GestesCampagne::class)->dupliquer($ws, $premier, ['nom' => 'Passage suivant', 'garder_cible' => true, 'garder_messages' => true, 'meme_campagne' => true], 'le fondateur', null)->id;
    famProgrammer($suivant);
    $apercu = famApercu($ws, $suivant);
    famPreparerParLots($ws, $suivant, $taille);
    $faits = famCompteurs($suivant);
    $bilan = BilanCampagne::depuis($faits, 'terminee', 0);

    expect($annonce['complet'])->toBeTrue()->and($apercu['complet'])->toBeTrue()
        ->and([$annonce['nombre'], $apercu['restant']])->toBe([$faits['inscrits'], $faits['inscrits']])
        ->and(famMotifs($apercu['exclusions']))->toBe(famMotifs($faits))
        ->and($faits['inscrits'])->toBeGreaterThan(5)
        ->and($bilan['vises'])->toBe($bilan['retenus'] + $bilan['ecartes'])
        ->and(array_sum(array_column($bilan['motifs'], 'nombre')))->toBe($bilan['ecartes'])
        ->and(array_column($bilan['motifs'], 'cle'))->not->toContain('autre');
})->with(['liste', 'segment'])->with(['un seul lot' => [200], 'lots de 7' => [7]]);
