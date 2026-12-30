<?php

use App\Crm\Emails\QualificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\Propositions\Propositions;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Envoi\Verdicts\EcrivainVerdicts;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Envoi\Verdicts\VerdictAdresse;
use App\Envoi\Verdicts\VerificateurAdresse;
use App\Envoi\Verdicts\VerificateurInterne;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\FicheJoignable;
use Tests\TestCase;

/*
 * Lot 8b — l'adresse générale de la FICHE (`companies.email_generic`) comme destinataire sans contact : dernier remplaçant, un seul message,
 * une fois par entreprise. Données fictives (`*.example.test`), verdicts simulés, aucun réseau, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 07:00:00', 'Europe/Paris'));
    config(['envoi.plafond_jour' => 20]);
    Http::preventStrayRequests();
    $this->ws = agfEspace('true');
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
});

function agfEspace(?string $interrupteur): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Agf', 'slug' => 'agf-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    if ($interrupteur !== null) {
        DB::table('envoi_reglages')->insert(['workspace_id' => $id, 'cle' => 'envoi.repli_generique', 'valeur' => $interrupteur, 'auteur' => 'fondateur']);
    }

    return $id;
}

/** Fiche à l'adresse générale vérifiée ; `$personnes` : colonnes de chaque contact. */
function agfFiche(string $ws, ?string $email, array $personnes = [], array $plus = []): int
{
    $adresse = $email === null ? [] : FicheJoignable::attributs($email, 'email_valide');
    // Lot 8c : une adresse d'origine inconnue ne reçoit rien (le message doit dire d'où elle vient).
    $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, $plus + $adresse + ['workspace_id' => $ws, 'denomination' => 'Société fictive', 'discovery_source' => 'insee',
        'field_origins' => json_encode(['email_generic' => 'site-verifie'])]));
    foreach ($personnes as $p) {
        DB::table('contacts')->insert($p + ['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . Str::random(8),
            'email' => 'prenom.' . Str::lower(Str::random(8)) . '@societe.example.test', 'email_status' => 'valid']);
    }

    return $e;
}

function agfListe(string $ws, array $entreprises): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(8)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }

    return (string) $liste;
}

/** Campagne « programmee » à deux étapes. */
function agfCampagne(string $ws, string $reference, string $type = 'liste'): string
{
    $service = app(ServiceMessagesTypes::class);
    $etapes = [];
    foreach ([0, 3] as $i => $d) {
        $m = $service->creer($ws, 'Etape ' . ($i + 1) . ' ' . Str::random(6), 'Objet ' . ($i + 1), 'Corps ' . ($i + 1), 'le fondateur');
        $service->valider($ws, $m['id'], 1);
        $etapes[] = ['etape' => $i + 1, 'message_id' => $m['id'], 'delai_jours' => $d];
    }
    $depot = app(DepotCampagnes::class);
    $cible = ['type' => $type, 'reference' => $reference, 'libelle' => 'Cible fictive'];
    $id = $depot->creer($ws, 'Campagne fictive ' . Str::random(6), $cible, [], 2, ['contenu' => ['cible' => $cible, 'sequence' => $etapes], 'etapes_faites' => []], 'le fondateur');
    $depot->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-agf-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return $id;
}

/** @param array<string, array{string, string}> $imposes adresse => [verdict, motif] */
function agfPreparer(string $ws, string $id, array $imposes = [], ?Closure $avant = null): void
{
    $verificateur = new class($imposes, $avant) implements VerificateurAdresse
    {
        public function __construct(private readonly array $imposes, private ?Closure $avant) {}

        public function source(): string
        {
            return VerificateurInterne::SOURCE;
        }

        public function verifier(string $ws, array $adresses, DateTimeImmutable $maintenant): array
        {
            [$f, $this->avant] = [$this->avant, null];
            $f?->__invoke();
            $sortie = [];
            foreach ($adresses as $a) {
                [$v, $motif] = $this->imposes[$a] ?? (QualificationEmail::type($a) === 'generique' ? [VerdictAdresse::RISQUE, 'generique'] : [VerdictAdresse::VALIDE, 'a']);
                $sortie[ListeSuppression::empreinte($a)] = new VerdictAdresse($v, $motif, $maintenant);
            }

            return $sortie;
        }
    };
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    (new MaterialisationCampagne(
        app(DepotCampagnes::class),
        new SelectionDestinataires,
        app(ConstructionSequence::class),
        app(DepotSocle::class),
        MaterialisationCampagne::TAILLE_LOT,
        MaterialisationCampagne::LOTS_PAR_APPEL,
        new PreparationVerdicts($verificateur, app(EcrivainVerdicts::class)),
    ))
        ->materialiser($ws, $id, now()->toDateTimeImmutable());
}

function agfCompteurs(string $id): array
{
    return (array) json_decode((string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->value('compteurs'), true);
}

function agfInscriptions(string $ws): Collection
{
    return DB::table('envoi_inscriptions')->where('workspace_id', $ws)->orderBy('entreprise_id')->get();
}

/** Prépare une liste de ces fiches et rend les fiches inscrites. */
function agfInscrites(string $ws, array $entreprises, array $imposes = []): array
{
    $id = agfCampagne($ws, agfListe($ws, $entreprises));
    agfPreparer($ws, $id, $imposes);

    return agfInscriptions($ws)->pluck('entreprise_id')->map(intval(...))->all();
}

test('8b 1 : `contact@` sans personne = un inscrit, sans contact, une seule étape', function () {
    $e = agfFiche($this->ws, 'contact@a.example.test');
    $id = agfCampagne($this->ws, agfListe($this->ws, [$e]));
    agfPreparer($this->ws, $id);

    $i = agfInscriptions($this->ws);
    expect($i)->toHaveCount(1)->and($i[0]->contact_id)->toBeNull()->and((int) $i[0]->entreprise_id)->toBe($e)->and($i[0]->repli_generique)->toBeTrue()
        ->and($i[0]->empreinte_adresse)->toBe(ListeSuppression::empreinte('contact@a.example.test'))
        ->and(json_decode((string) $i[0]->version_figee, true)['etapes'])->toHaveCount(1)
        ->and(agfCompteurs($id)['retenus_repli_generique'])->toBe(1)->and(agfCompteurs($id)['retenus'])->toBe(1);
});

test('8b 2 : une personne dont l’adresse est morte laisse la place à l’adresse générale', function () {
    $invalide = agfFiche($this->ws, 'contact@b.example.test', [['email_status' => 'invalid']]);
    $sans = agfFiche($this->ws, 'contact@c.example.test', [['email' => null, 'email_status' => null]]);
    $auDns = agfFiche($this->ws, 'contact@d.example.test', [['email' => 'paul.mort@d.example.test']]);

    $inscrites = agfInscrites($this->ws, [$invalide, $sans, $auDns], ['paul.mort@d.example.test' => [VerdictAdresse::INVALIDE, 'mx']]);

    expect($inscrites)->toBe([$invalide, $sans, $auDns])->and(agfInscriptions($this->ws)->whereNotNull('contact_id'))->toHaveCount(0);
});

test('8b 3 : une personne joignable l’emporte ; une personne à vérifier fait attendre', function () {
    $joignable = agfFiche($this->ws, 'contact@e.example.test', [['email' => 'anne.lue@e.example.test']]);
    $attente = agfFiche($this->ws, 'contact@f.example.test', [['email_status' => null]]);
    $id = agfCampagne($this->ws, agfListe($this->ws, [$joignable, $attente]));
    agfPreparer($this->ws, $id);

    $i = agfInscriptions($this->ws);
    expect($i)->toHaveCount(1)->and($i[0]->contact_id)->not->toBeNull()->and($i[0]->repli_generique)->toBeFalse()
        ->and(agfCompteurs($id)['adresse_a_verifier'])->toBe(1)->and(agfCompteurs($id)['retenus_repli_generique'])->toBe(0);
});

test('8b 4 : personne opposée, en corbeille ou effacée : rien, même si elle n’a plus d’adresse joignable', function () {
    $opposee = agfFiche($this->ws, 'contact@g.example.test', [['email' => 'luc.refus@g.example.test', 'email_status' => 'invalid']]);
    $h = ListeSuppression::empreinte('luc.refus@g.example.test');
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $this->ws, 'empreinte_adresse' => $h, 'portee' => 'business']);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $this->ws, 'lien_id' => $lien, 'empreinte_adresse' => $h, 'canal' => 'one_click']);
    $corbeille = agfFiche($this->ws, 'contact@h.example.test', [['deleted_at' => now()]]);
    $effacee = agfFiche($this->ws, 'contact@i.example.test', [['deleted_at' => now(), 'email' => null, 'metadata' => json_encode(['motif' => 'demande_effacement'])]]);

    expect(agfInscrites($this->ws, [$opposee, $corbeille, $effacee]))->toBe([]);
});

test('8b 5 : adresse portée par deux fiches, ou par le contact d’une autre : rien', function () {
    $a = agfFiche($this->ws, 'contact@cabinet.example.test');
    $b = agfFiche($this->ws, 'contact@cabinet.example.test');
    $c = agfFiche($this->ws, 'contact@domiciliation.example.test');
    agfFiche($this->ws, null, [['email' => 'contact@domiciliation.example.test']]);

    expect(agfInscrites($this->ws, [$a, $b, $c]))->toBe([]);
});

test('8b 6 : les six adresses d’une personne ou d’une boîte interdite sont refusées', function () {
    $fiches = array_map(
        fn (string $local): int => agfFiche($this->ws, $local . '@' . Str::slug($local) . '.example.test'),
        ['contact.jean.dupont', 'info-marie', 'contact.dpo', 'contact-rgpd', 'info.noreply', 'contact.recrutement'],
    );

    expect(agfInscrites($this->ws, $fiches))->toBe([]);
});

test('8b 7 : adresse jamais vérifiée, grand public, tirée d’OpenStreetMap, d’un site deviné, ou fiche hors champ : rien', function () {
    $nonVerifiee = agfFiche($this->ws, null, [], ['email_generic' => 'contact@j.example.test']);
    $grandPublic = agfFiche($this->ws, 'contact@gmail.com');
    $osm = agfFiche($this->ws, 'contact@k.example.test', [], ['metadata' => json_encode(['email_source' => 'osm'])]);
    $devine = agfFiche($this->ws, 'contact@l.example.test', [], ['website' => 'https://www.l.example.test', 'website_method' => 'guess']);
    $individuel = agfFiche($this->ws, 'contact@m.example.test', [], ['legal_form' => '1000']);

    expect(agfInscrites($this->ws, [$nonVerifiee, $grandPublic, $osm, $devine, $individuel]))->toBe([]);
});

test('8b 8 : fiches fusionnées : un seul message à vie', function () {
    $garde = agfFiche($this->ws, 'contact@n.example.test');
    $absorbee = agfFiche($this->ws, 'info@o.example.test');
    agfInscrites($this->ws, [$absorbee]);
    DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->update(['statut' => 'terminee']);
    DB::table('fusions_fiches')->insert(['workspace_id' => $this->ws, 'garde_id' => $garde, 'absorbee_id' => $absorbee,
        'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()]);

    $id = agfCampagne($this->ws, agfListe($this->ws, [$garde]));
    agfPreparer($this->ws, $id);

    expect(agfInscriptions($this->ws))->toHaveCount(1);
});

test('8b 9 : deux préparations qui se croisent : une seule inscription', function () {
    $e = agfFiche($this->ws, 'contact@p.example.test');
    $premiere = agfCampagne($this->ws, agfListe($this->ws, [$e]));
    $seconde = agfCampagne($this->ws, agfListe($this->ws, [$e]));

    agfPreparer($this->ws, $premiere, [], fn () => agfPreparer($this->ws, $seconde));

    expect(agfInscriptions($this->ws))->toHaveCount(1);
});

test('8b 10 : entreprise sollicitée il y a moins de 90 jours : rien', function () {
    $e = agfFiche($this->ws, 'contact@q.example.test');
    $auteur = AuteurRegistre::pour($this->ws);
    $depart = (string) Str::uuid();
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $this->ws, 'user_id' => $auteur, 'cle_depart' => 'zz-' . $depart,
        'empreinte_destinataire' => hash('sha256', 'd'), 'empreinte_message' => hash('sha256', 'm'), 'issue' => 'parti']);
    DB::table('envoi_registre_envois')->insert(['workspace_id' => $this->ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd'),
        'parti_le' => now()->subDays(30), 'origine' => 'campagne', 'entreprise_id' => $e]);

    expect(agfInscrites($this->ws, [$e]))->toBe([]);
});

test('8b 11 : interrupteur éteint ou absent : comme aujourd’hui, l’adresse de la fiche n’est pas prise', function () {
    foreach (['false', null] as $reglage) {
        $ws = agfEspace($reglage);
        $e = agfFiche($ws, 'contact@r' . ($reglage ?? 'vide') . '.example.test');
        $id = agfCampagne($ws, agfListe($ws, [$e]));
        agfPreparer($ws, $id);

        expect(agfInscriptions($ws))->toHaveCount(0)->and(agfCompteurs($id)['sans_contact'])->toBe(1)
            ->and(agfCompteurs($id))->not->toHaveKey('retenus_repli_generique');
    }
});

function agfSegment(string $ws, array $membres, array $reglage): string
{
    $audience = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'Segment ' . Str::random(6), 'refreshed_at' => now()] + $reglage);
    foreach ($membres as [$entreprise, $contact]) {
        DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $audience, 'company_id' => $entreprise, 'contact_id' => $contact]);
    }

    return (string) $audience;
}

test('8b 12 : « adresse générale seulement » : accepté interrupteur allumé ; une personne joignable n’est jamais prise et ferme l’adresse générale', function () {
    $e = agfFiche($this->ws, 'contact@s.example.test', [['email' => 'zoe.morte@s.example.test', 'email_status' => 'invalid']]);
    $joignable = agfFiche($this->ws, 'contact@s2.example.test', [['email' => 'zoe.lue@s2.example.test']]);
    $membres = array_map(static fn (int $f): array => [$f, (int) DB::table('contacts')->where('company_id', $f)->value('id')], [$e, $joignable]);
    $id = agfCampagne($this->ws, agfSegment($this->ws, $membres, ['destinataires_mode' => 'generique']), 'audience');
    agfPreparer($this->ws, $id);

    $i = agfInscriptions($this->ws);
    expect($i)->toHaveCount(1)->and((int) $i[0]->entreprise_id)->toBe($e)->and($i[0]->contact_id)->toBeNull()->and($i[0]->repli_generique)->toBeTrue()
        ->and(agfCompteurs($id)['personne_joignable'])->toBe(1)->and(agfCompteurs($id)['sans_contact'])->toBe(0);

    $ws = agfEspace('false');
    $f = agfFiche($ws, 'contact@t.example.test');
    $eteint = agfCampagne($ws, agfSegment($ws, [[$f, null]], ['destinataires_mode' => 'generique']), 'audience');
    expect(fn () => agfPreparer($ws, $eteint))->toThrow(MaterialisationRefusee::class, 'adresse générale seulement');
});

test('8b 13 : une fonction filtrée que personne ne remplit : pas d’adresse générale', function () {
    $sansPersonne = agfFiche($this->ws, 'contact@u.example.test');
    $autre = agfFiche($this->ws, 'contact@v.example.test', [['role' => 'Comptable', 'email_status' => 'invalid']]);
    $contact = (int) DB::table('contacts')->where('company_id', $autre)->value('id');
    $id = agfCampagne($this->ws, agfSegment($this->ws, [[$sansPersonne, null], [$autre, $contact]], ['destinataires_fonctions' => '{"commercial"}']), 'audience');
    agfPreparer($this->ws, $id);

    expect(agfInscriptions($this->ws))->toHaveCount(0);
});

test('8b 14 : l’aperçu annonce exactement ce que la préparation inscrit', function () {
    $fiches = [
        agfFiche($this->ws, 'contact@w.example.test'),
        agfFiche($this->ws, 'contact@x.example.test', [['email_status' => 'invalid']]),
        agfFiche($this->ws, 'contact@y.example.test', [['email_status' => null]]),
        agfFiche($this->ws, 'info-marie@z.example.test'),
        agfFiche($this->ws, 'contact@aa.example.test', [['email' => 'lea.lue@aa.example.test']]),
    ];
    $id = agfCampagne($this->ws, agfListe($this->ws, $fiches));
    $cible = json_decode((string) DB::table('envoi_campagnes')->where('id', $id)->value('cible'), true);
    WorkspaceContext::set($this->ws);
    $apercu = app(AssistantCreation::class)->estimer($this->ws, $cible, $id);
    $exemples = app(AssistantCreation::class)->exemples($this->ws, $cible, $id, 'retenus');
    agfPreparer($this->ws, $id);

    expect($apercu['restant'])->toBe(agfInscriptions($this->ws)->count())->and($apercu['restant'])->toBe(3)
        ->and(array_values(array_filter(array_column($exemples, 'personne'))))->toHaveCount(1)
        ->and(array_filter(array_column($exemples, 'adresse')))->toHaveCount(3)
        ->and($apercu['exclusions']['adresse_a_verifier'])->toBe(agfCompteurs($id)['adresse_a_verifier']);
});

test('8b 15 : une autre adresse générale de l’entreprise a refusé : celle de la fiche n’est pas prise', function () {
    $e = agfFiche($this->ws, 'contact@bb.example.test', [['email' => 'info@bb.example.test']]);
    $h = ListeSuppression::empreinte('info@bb.example.test');
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $this->ws, 'empreinte_adresse' => $h, 'portee' => 'business']);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $this->ws, 'lien_id' => $lien, 'empreinte_adresse' => $h, 'canal' => 'one_click']);

    expect(agfInscrites($this->ws, [$e]))->toBe([]);
});

test('R31 5 : sociétés, cabinets et sociétés civiles admis ; entrepreneur individuel, santé et fiche étiquetée jamais', function (array $fiche, bool $etiquetee, bool $admise) {
    $e = agfFiche($this->ws, 'contact@formes.example.test', [], $fiche);
    if ($etiquetee) {
        DoublonsFixtures::lier($this->ws, $e, DoublonsFixtures::tag($this->ws, FichesProtegees::TAG_FEDERATIONS));
    }

    expect(agfInscrites($this->ws, [$e]))->toBe($admise ? [$e] : []);
})->with([
    'SARL' => [['legal_form' => '5499'], false, true],
    'cabinet en SELARL' => [['legal_form' => '5485', 'entity_nature' => 'cabinet', 'naf' => '69.10Z'], false, true],
    'SCP d’avocats' => [['legal_form' => '6561', 'entity_nature' => 'cabinet', 'naf' => '69.10Z'], false, true],
    'entrepreneur individuel' => [['legal_form' => '1000'], false, false],
    'santé (86)' => [['legal_form' => '5710', 'naf' => '86.21Z'], false, false],
    'médico-social (87)' => [['legal_form' => '5710', 'naf' => '87.10A'], false, false],
    'fiche étiquetée' => [['legal_form' => '5710'], true, false],
]);

/** Identité d'expéditeur et notice fictives, puis l'aperçu avant envoi de cette liste. */
function agfApercu(string $ws, array $entreprises, bool $noticeValidee = true): array
{
    config(['notice.valide' => $noticeValidee, 'notice.duree' => 'pendant trois ans au plus', 'notice.contact' => 'droits@expediteur.example.test']);
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'Expéditeur Fictif', 'forme' => 'SAS', 'adresse_postale' => '1 rue Fictive, 00000 Ville',
        'signature' => 'Signature', 'lien_rendez_vous' => null, 'bloc_information' => 'Bloc habituel.'], 'fondateur');
    $reference = agfListe($ws, $entreprises);
    $id = agfCampagne($ws, $reference);

    return app(AssistantCreation::class)->estimer($ws, ['type' => 'liste', 'reference' => $reference], $id);
}

test('aperçu 1 : le pied d’information tel qu’il partira, par origine, et le plafond par jour', function () {
    $site = agfFiche($this->ws, 'contact@ap1.example.test');
    $annuaire = agfFiche($this->ws, 'contact@ap2.example.test', [], ['field_origins' => json_encode(['email_generic' => Propositions::ORIGINE_ANNUAIRE])]);
    $nommee = agfFiche($this->ws, 'contact@ap3.example.test', [['email' => 'lea.lue@ap3.example.test']]);

    $a = agfApercu($this->ws, [$site, $annuaire, $nommee])['adresse_generale'] ?? null;

    expect($a)->not->toBeNull()->and($a['retenues'])->toBe(2)->and($a['par_jour'])->toBe(3)->and($a['pied_manquant'])->toBeFalse()->and($a['pieds'])->toHaveCount(2)
        ->and($a['pieds'][0])->toStartWith("Expéditeur Fictif SAS\n1 rue Fictive, 00000 Ville\n\nNous écrivons à l'adresse générale")->toContain('D\'où vient cette adresse : le site Internet de votre entreprise.')
        ->and($a['pieds'][1])->toContain('D\'où vient cette adresse : un annuaire public.')
        ->and($a['pieds'][0])->not->toContain('Bloc habituel');
});

test('aperçu 2 : notice non validée : le pied manque et c’est dit ; interrupteur éteint : rien de nouveau', function () {
    $e = agfFiche($this->ws, 'contact@ap4.example.test');
    $a = agfApercu($this->ws, [$e], noticeValidee: false)['adresse_generale'] ?? null;
    expect($a)->not->toBeNull()->and($a['pied_manquant'])->toBeTrue()->and($a['pieds'])->toBe([]);

    $ws = agfEspace('false');
    $f = agfFiche($ws, 'contact@ap5.example.test');
    expect(agfApercu($ws, [$f]))->not->toHaveKey('adresse_generale');
});

test('aperçu 3 : le pied montré est, au caractère près, celui que le départ compose', function () {
    $e = agfFiche($this->ws, 'contact@ap6.example.test');
    $a = agfApercu($this->ws, [$e])['adresse_generale'];
    $depart = (new ComposeurSequenceMessage(new ComposeurMessage('expediteur.example.test', null, SignatureDkim::Serveur), app(DepotReglages::class)->identite($this->ws)))
        ->pourAdresseGenerale((string) AdresseGeneraleFiche::source('site-verifie'));

    expect($depart)->toBeInstanceOf(ComposeurSequenceMessage::class)->and($a['pieds'])->toBe([$depart->mentionAttendue()]);
});
