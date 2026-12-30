<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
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
