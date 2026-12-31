<?php

use App\Crm\Campagnes\Segments;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Emails\VerificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\TraceLectureAdresse;
use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MesureAdressesGenerales;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Verdicts\EcrivainVerdicts;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Envoi\Verdicts\VerdictAdresse;
use App\Envoi\Verdicts\VerificateurAdresse;
use App\Envoi\Verdicts\VerificateurInterne;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use Carbon\Carbon;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\Support\FicheJoignable;
use Tests\TestCase;

/*
 * Mesure avant allumage de l'adresse générale : lecture seule, des nombres seulement, les mêmes entreprises que la préparation réelle.
 * Données fictives (`*.example.test`), verdicts simulés, aucun réseau, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 07:00:00', 'Europe/Paris'));
    config(['envoi.plafond_jour' => 20]);
    Http::preventStrayRequests();
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Mag', 'slug' => 'mag-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    config(['crm.ingest.business_workspace' => 'mag-' . substr($this->ws, 0, 8)]);
});

afterEach(function () {
    MaterialisationCampagne::$niveauTolere = 0;
    Carbon::setTestNow();
});

/** Fiche à l'adresse générale vérifiée ; `$personnes` : colonnes de chaque contact. */
function magFiche(string $ws, ?string $email, array $personnes = [], array $plus = []): int
{
    $adresse = $email === null ? [] : FicheJoignable::attributs($email, 'email_valide');
    $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, $plus + $adresse + ['workspace_id' => $ws, 'denomination' => 'Société Secrète', 'discovery_source' => 'insee',
        'field_origins' => json_encode(['email_generic' => 'site-verifie'])]));
    foreach ($personnes as $p) {
        DB::table('contacts')->insert($p + ['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . Str::random(8),
            'email' => 'prenom.' . Str::lower(Str::random(8)) . '@societe.example.test', 'email_status' => 'valid']);
    }

    return $e;
}

/** Un jeu où chaque raison d'écarter est présente une fois. @return array<string, int> */
function magJeu(string $ws): array
{
    $f = [
        'seule' => magFiche($ws, 'contact@a.example.test'),
        'annuaire' => magFiche($ws, 'info@b.example.test', [], ['field_origins' => json_encode(['email_generic' => Propositions::ORIGINE_ANNUAIRE]), 'legal_form' => '5499']),
        'morte' => magFiche($ws, 'contact@c.example.test', [['email_status' => 'invalid']]),
        'joignable' => magFiche($ws, 'contact@d.example.test', [['email' => 'anne.lue@d.example.test']]),
        'a_verifier' => magFiche($ws, 'contact@e.example.test', [['email_status' => null]]),
        'individuel' => magFiche($ws, 'contact@f.example.test', [], ['legal_form' => '1000']),
        'sante' => magFiche($ws, 'contact@g.example.test', [], ['naf' => '8621Z']),
        'etiquetee' => magFiche($ws, 'contact@h.example.test'),
        'partagee_1' => magFiche($ws, 'contact@cabinet.example.test'),
        'partagee_2' => magFiche($ws, 'contact@cabinet.example.test'),
        'opposee' => magFiche($ws, 'contact@i.example.test'),
        'servie' => magFiche($ws, 'contact@j.example.test'),
        'inconnue' => magFiche($ws, 'contact@k.example.test', [], ['field_origins' => json_encode([])]),
        'sans' => magFiche($ws, null),
    ];
    $tag = (int) DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => FichesProtegees::TAG_FEDERATIONS, 'name' => 'Fédération']);
    DB::table('company_tag')->insert(['company_id' => $f['etiquetee'], 'tag_id' => $tag, 'workspace_id' => $ws]);
    $h = ListeSuppression::empreinte('contact@i.example.test');
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => $h, 'portee' => 'business']);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $ws, 'lien_id' => $lien, 'empreinte_adresse' => $h, 'canal' => 'one_click']);
    // Déjà servie : le message unique est déjà parti (inscription terminée), posé par la vraie préparation.
    magAllumer($ws, 'true');
    magPreparer($ws, [$f['servie']]);
    DB::table('envoi_inscriptions')->where('workspace_id', $ws)->update(['statut' => 'terminee']);
    magAllumer($ws, 'false');

    return $f;
}

function magAllumer(string $ws, string $valeur): void
{
    DB::table('envoi_reglages')->updateOrInsert(['workspace_id' => $ws, 'cle' => 'envoi.repli_generique'], ['valeur' => $valeur, 'auteur' => 'fondateur']);
}

/** Campagne « programmee » sur ces fiches, puis vraie préparation. */
function magPreparer(string $ws, array $entreprises): void
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(8)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $service = app(ServiceMessagesTypes::class);
    $m = $service->creer($ws, 'Etape ' . Str::random(6), 'Objet', 'Corps ' . Str::random(6), 'le fondateur');
    $service->valider($ws, $m['id'], 1);
    $depot = app(DepotCampagnes::class);
    $cible = ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'];
    $id = $depot->creer($ws, 'Campagne ' . Str::random(6), $cible, [], 1, ['contenu' => ['cible' => $cible, 'sequence' => [['etape' => 1, 'message_id' => $m['id'], 'delai_jours' => 0]]], 'etapes_faites' => []], 'le fondateur');
    $depot->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-mag-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);
    $verificateur = new class implements VerificateurAdresse
    {
        public function source(): string
        {
            return VerificateurInterne::SOURCE;
        }

        public function verifier(string $ws, array $adresses, DateTimeImmutable $maintenant): array
        {
            $sortie = [];
            foreach ($adresses as $a) {
                [$v, $motif] = QualificationEmail::type($a) === 'generique' ? [VerdictAdresse::RISQUE, 'generique'] : [VerdictAdresse::VALIDE, 'a'];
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

test('mesure 1 : interrupteur éteint, mêmes entreprises que la préparation réelle allumée, et une raison par fiche écartée', function () {
    $f = magJeu($this->ws);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws);

    expect($m['retenues'])->toBe([$f['seule'], $f['annuaire'], $f['morte']])
        ->and($m['recevraient'])->toBe(3)
        ->and($m['formes'])->toBe(['5499' => 1, '5710' => 2])
        ->and($m['origines'])->toBe(['site' => 2, 'annuaire' => 1, 'contact' => 0])
        ->and($m['ecartees'])->toBe(['opposition' => 1, 'deja_servie' => 1, 'information_en_cours' => 0, 'entrepreneur_individuel' => 1, 'sante' => 1, 'fiche_etiquetee' => 1,
            'forme_non_admise' => 0, 'personne_joignable' => 1, 'personne_a_verifier' => 1, 'reglage_segment' => 0, 'origine_inconnue' => 1, 'adresse_non_utilisable' => 0,
            'adresse_partagee' => 2, 'autre' => 0])
        ->and($m['sans_adresse_generale'])->toBe(1)
        ->and($m['examinees'])->toBe($m['recevraient'] + array_sum($m['ecartees']));

    magAllumer($this->ws, 'true');
    magPreparer($this->ws, array_values($f));
    $inscrites = DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('repli_generique', true)->where('statut', 'active')
        ->orderBy('entreprise_id')->pluck('entreprise_id')->map(intval(...))->all();

    expect($inscrites)->toBe($m['retenues']);
});

test('mesure 2 : la commande n’écrit rien et ne rend que des libellés fixes et des nombres', function () {
    magJeu($this->ws);
    $ecritures = [];
    DB::listen(function (QueryExecuted $q) use (&$ecritures) {
        if (preg_match('/^\s*(insert|update|delete|truncate|create|alter|drop|copy|grant)\b|\b(nextval|setval)\s*\(/i', $q->sql) === 1) {
            $ecritures[] = $q->sql;
        }
    });

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(0);
    $sortie = Artisan::output();

    expect($ecritures)->toBe([])
        ->and($sortie)->toContain('| recevraient le message unique | 3 |')->toContain('| écartée : origine inconnue | 1 |')
        ->not->toContain('@')->not->toContain('Secrète')->not->toContain('example');
    foreach (array_filter(explode("\n", trim($sortie))) as $ligne) {
        expect($ligne)->toMatch('/^\| [^|@\/]+ \| [0-9]+ \|$/u');
    }
});

test('mesure 3 : `--segment=` ne compte que le segment et suit son réglage ; segment introuvable refusé', function () {
    $f = magJeu($this->ws);
    $audience = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'Segment fictif', 'refreshed_at' => now(), 'destinataires_mode' => 'generique']);
    foreach (['seule', 'joignable', 'sans'] as $k) {
        DB::table('audience_members')->insert(['workspace_id' => $this->ws, 'audience_id' => $audience, 'company_id' => $f[$k],
            'contact_id' => DB::table('contacts')->where('company_id', $f[$k])->value('id')]);
    }

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws, $audience);

    expect($m['retenues'])->toBe([$f['seule']])->and($m['ecartees']['personne_joignable'])->toBe(1)->and($m['examinees'])->toBe(2)->and($m['sans_adresse_generale'])->toBe(1)
        ->and(Artisan::call('crm:mesure:adresses-generales', ['--segment' => '999999']))->toBe(1)
        ->and(Artisan::output())->toContain('Segment introuvable.');
});

test('origine notée à la source : interrupteur éteint, personne de plus ne reçoit un message ; allumé, la fiche devient admissible', function () {
    $connue = magFiche($this->ws, 'contact@m.example.test', [], ['website' => 'https://m.example.test/', 'field_origins' => json_encode(['email_generic' => 'collected']),
        'metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie', 'url' => 'https://m.example.test/', 'preuve' => 'siren-mentions', 'le' => '2026-11-01']])]);
    $personne = magFiche($this->ws, 'contact@n.example.test', [['email' => 'anne.lue@n.example.test']]);
    $inscrites = fn (): array => DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->orderBy('entreprise_id')->get(['entreprise_id', 'repli_generique'])
        ->map(static fn (stdClass $i): array => [(int) $i->entreprise_id, (bool) $i->repli_generique])->all();

    expect(app(MesureAdressesGenerales::class)->mesurer($this->ws)['ecartees']['origine_inconnue'])->toBe(1)
        ->and(TraceLectureAdresse::noter($this->ws, $connue, ['contact@m.example.test' => 'https://m.example.test/contact'], 'mentions-legales', now()))->toBeTrue()
        ->and(RepliGenerique::ouvert($this->ws))->toBeFalse();
    magPreparer($this->ws, [$connue, $personne]);
    expect($inscrites())->toBe([[$personne, false]]);

    magAllumer($this->ws, 'true');
    magPreparer($this->ws, [$connue]);
    expect($inscrites())->toBe([[$connue, true], [$personne, false]]);
});

/** Joue `$geste` une seule fois, au milieu de la mesure (à la lecture du détail des fiches). */
function magAuMilieu(Closure $geste): void
{
    $fait = false;
    DB::listen(function (QueryExecuted $q) use (&$fait, $geste) {
        if (! $fait && str_contains($q->sql, 'a_contact_generique')) {
            $fait = true;
            $geste();
        }
    });
}

test('mesure 4 : une écriture tentée pendant la mesure est refusée par la base', function () {
    magJeu($this->ws);
    $refus = null;
    magAuMilieu(function () use (&$refus) {
        try {
            DB::table('tags')->insert(['workspace_id' => $this->ws, 'slug' => 'ecrit-pendant', 'name' => 'Ecrit']);
        } catch (Throwable $e) {
            $refus = (string) $e->getCode();

            throw $e;
        }
    });

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(1)
        ->and($refus)->toBe('25006') // read_only_sql_transaction
        ->and(DB::table('tags')->where('slug', 'ecrit-pendant')->exists())->toBeFalse();
});

test('mesure 5 : aucun réglage, cache ni file touché ; après elle, l’adresse générale reste fermée', function () {
    $f = magJeu($this->ws);
    $etat = fn (): array => [DB::table('envoi_reglages')->orderBy('workspace_id')->orderBy('cle')->get()->all(), config()->all()];
    $avant = $etat();
    Queue::fake();
    $cache = 0;
    Event::listen([KeyWritten::class, KeyForgotten::class], function () use (&$cache) {
        $cache++;
    });

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(0)
        ->and($etat())->toEqual($avant)
        ->and($cache)->toBe(0)
        ->and(RepliGenerique::ouvert($this->ws))->toBeFalse();
    Queue::assertNothingPushed();

    magPreparer($this->ws, [$f['seule']]);
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('entreprise_id', $f['seule'])->exists())->toBeFalse();
});

test('mesure 6 : une panne ne dit rien des fiches, ni à l’écran ni au journal de l’application', function () {
    magJeu($this->ws);
    $journal = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journal) {
        $journal .= $m->message . ' ' . print_r(array_map(static fn (mixed $v): string => $v instanceof Throwable ? (string) $v : (string) json_encode($v), $m->context), true);
    });
    magAuMilieu(fn () => DB::select('SELECT ?::text::int', ['contact@secret.example.test']));

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(1)
        ->and(trim(Artisan::output()))->toBe('Mesure impossible.')
        ->and($journal)->not->toContain('@')->not->toContain('secret');
});

test('mesure 7 : une lecture trop longue est arrêtée et dite comme telle', function () {
    magJeu($this->ws);
    magAuMilieu(function () {
        DB::statement("SET LOCAL statement_timeout = '20'");
        DB::select('SELECT pg_sleep(5)');
    });

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(1)
        ->and(trim(Artisan::output()))->toBe('Mesure trop longue : réessayez sur un segment, ou par tranches.');
});

test('mesure 8 : la durée totale est bornée', function () {
    magJeu($this->ws);

    expect(fn () => (new MesureAdressesGenerales(dureeMaxS: 0))->mesurer($this->ws))
        ->toThrow(SelectionRefusee::class, SelectionRefusee::lectureTropLongue()->getMessage());
});

test('mesure 9 : même résultat quand les fiches sont lues en plusieurs fois, et chaque lecture est bornée en durée', function () {
    magJeu($this->ws);
    $entiere = app(MesureAdressesGenerales::class)->mesurer($this->ws);
    $sansBorne = [];
    $bornee = false;
    DB::listen(function (QueryExecuted $q) use (&$sansBorne, &$bornee) {
        $bornee = $bornee || str_contains($q->sql, 'statement_timeout');
        if (! $bornee && preg_match('/\bfrom (companies|contacts)\b/i', $q->sql) === 1) {
            $sansBorne[] = $q->sql;
        }
    });

    expect((new MesureAdressesGenerales(parLecture: 3))->mesurer($this->ws))->toBe($entiere)
        ->and($sansBorne)->toBe([]);
});

/** Segment fictif (réglage par défaut) : une ligne par personne, ou la fiche seule si elle n'en a pas. */
function magSegment(string $ws, array $entreprises, array $reglage = []): int
{
    $audience = (int) DB::table('email_audiences')->insertGetId($reglage + ['workspace_id' => $ws, 'name' => 'Segment ' . Str::random(8), 'refreshed_at' => now()]);
    foreach ($entreprises as $e) {
        foreach (DB::table('contacts')->where('company_id', $e)->orderBy('id')->pluck('id')->all() ?: [null] as $contact) {
            DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $audience, 'company_id' => $e, 'contact_id' => $contact]);
        }
    }

    return $audience;
}

/** Inscription active de cette personne, dans la séquence d'information ou dans une autre. */
function magInscrire(string $ws, int $entreprise, bool $information, int $rang = 0): void
{
    $sequence = $information ? MessageInformation::sequence($ws) : (string) Str::uuid();
    DB::table('envoi_sequences')->insertOrIgnore(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Suite ' . Str::random(8)]);
    $contact = DB::table('contacts')->where('company_id', $entreprise)->orderBy('id')->skip($rang)->first(['id', 'email']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'entreprise_id' => $entreprise, 'contact_id' => $contact->id,
        'empreinte_adresse' => ListeSuppression::empreinte($contact->email), 'prochaine_echeance' => now(), 'version_figee' => '{}', 'statut' => 'active']);
}

/** Les raisons effectivement comptées (les zéros ôtés). */
function magRaisons(array $comptes): array
{
    return array_filter($comptes);
}

test('mesure 10 : une ou deux personnes dans le segment donnent la même raison, avec et sans segment', function () {
    $ancienne = ['created_at' => now()->subDays(60)];
    $une = magFiche($this->ws, 'contact@une.example.test', [$ancienne]);
    $deux = magFiche($this->ws, 'contact@deux.example.test', [$ancienne, $ancienne]);
    $mesure = app(MesureAdressesGenerales::class);

    foreach ([$une, $deux] as $fiche) {
        $segment = $mesure->mesurer($this->ws, magSegment($this->ws, [$fiche]));
        expect(magRaisons($segment['ecartees']))->toBe(['personne_joignable' => 1])->and($segment['examinees'])->toBe(1);
    }
    expect(magRaisons($mesure->mesurer($this->ws)['ecartees']))->toBe(['personne_joignable' => 2]);
});

test('mesure 11 : un message d’information en attente est compté à part, sauf si autre chose sert déjà l’entreprise', function () {
    $personne = [['created_at' => now()->subDays(60)]];
    $information = magFiche($this->ws, 'contact@info.example.test', $personne);
    $campagne = magFiche($this->ws, 'contact@camp.example.test', $personne);
    $lesDeux = magFiche($this->ws, 'contact@deux.example.test', [...$personne, ...$personne]);
    magInscrire($this->ws, $information, true);
    magInscrire($this->ws, $campagne, false);
    magInscrire($this->ws, $lesDeux, true);
    magInscrire($this->ws, $lesDeux, false, 1);

    expect(magRaisons(app(MesureAdressesGenerales::class)->mesurer($this->ws)['ecartees']))->toBe(['deja_servie' => 2, 'information_en_cours' => 1]);
});

test('mesure 12 : « forme non admise ou fiche hors champ » est détaillée, et le détail fait le total', function () {
    magFiche($this->ws, 'contact@a.example.test', [], ['siren' => '000000000']);
    magFiche($this->ws, 'contact@b.example.test', [], ['legal_form' => '']);
    magFiche($this->ws, 'contact@c.example.test', [], ['legal_form' => '9220']);
    magFiche($this->ws, 'contact@d.example.test', [], ['entity_nature' => null]);
    magFiche($this->ws, 'contact@e.example.test', [], ['relation_type' => 'client']);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws);

    expect($m['formes_detail'])->toBe(['hors_champ' => 1, 'nature_vide' => 1, 'siren' => 1, 'forme_vide' => 1, 'forme_refusee' => 1])
        ->and(array_sum($m['formes_detail']))->toBe($m['ecartees']['forme_non_admise']);
});

test('mesure 13 : « adresse non vérifiée ou non admise » est détaillée, et le détail fait le total', function () {
    magFiche($this->ws, 'devis@a.example.test');
    magFiche($this->ws, 'contact@gmail.com');
    magFiche($this->ws, 'contact@c.example.test', [], ['metadata' => json_encode(['email_source' => 'osm'])]);
    magFiche($this->ws, 'contact@d.example.test', [], ['website' => 'https://d.example.test', 'website_method' => 'guess']);
    magFiche($this->ws, 'contact@e.example.test', [], ['signals' => json_encode(['email_generic_verification' => [
        'statut' => VerificationEmail::INVALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte('contact@e.example.test')]])]);
    magFiche($this->ws, 'contact@f.example.test', [], ['signals' => '{}']);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws);

    expect($m['adresses_detail'])->toBe(['mot' => 1, 'grand_public' => 1, 'openstreetmap' => 1, 'site_non_prouve' => 1, 'invalide' => 1, 'jamais_verifiee' => 1, 'autre' => 0])
        ->and(array_sum($m['adresses_detail']))->toBe($m['ecartees']['adresse_non_utilisable']);
});

/** Fiche à origine inconnue, sur son site prouvé par SIREN, avec l'adresse lue sur ses mentions légales il y a soixante jours. */
function magInconnue(string $ws, string $domaine, array $plus = [], array $contact = [], bool $preuve = true): int
{
    $email = "contact@{$domaine}";
    $personne = $contact + ['email' => $email, 'discovery_source' => 'mentions-legales', 'created_at' => now()->subDays(60), 'first_name' => null, 'last_name' => 'Accueil'];

    return magFiche($ws, $email, $preuve ? [$personne] : [], $plus + ['field_origins' => '{}', 'website' => "https://{$domaine}", 'website_method' => 'guess',
        'metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie', 'url' => "https://{$domaine}", 'preuve' => 'siren-mentions', 'le' => '2026-11-01']])]);
}

test('mesure 14 : « origine inconnue » est croisée avec la preuve, le site et la vérification ; ce que la preuve admise ferait recevoir', function () {
    magFiche($this->ws, 'contact@connue.example.test');
    magInconnue($this->ws, 'prouvee.example.test');
    magInconnue($this->ws, 'jamais.example.test', ['signals' => '{}']);
    magInconnue($this->ws, 'douteux.example.test', ['metadata' => '{}']);
    magInconnue($this->ws, 'sans.example.test', [], [], false);
    $etat = fn (): array => DB::table('companies')->orderBy('id')->get()->all();
    $avant = $etat();

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws);

    expect($m['ecartees']['origine_inconnue'])->toBe(4)
        ->and(array_sum($m['inconnues']))->toBe(4)
        ->and(magRaisons($m['inconnues']))->toBe(['preuve_site_valide' => 1, 'preuve_site_jamais' => 1, 'preuve_hors_site_valide' => 1, 'sans_preuve_site_valide' => 1])
        ->and($m['recevraient'])->toBe(1)
        ->and($m['recevraient_si_preuve'])->toBe(2)
        ->and($etat())->toEqual($avant);

    $segment = app(MesureAdressesGenerales::class)->mesurer($this->ws, magSegment($this->ws, DB::table('companies')->pluck('id')->map(intval(...))->all(), ['destinataires_mode' => 'generique']));
    expect($segment['recevraient'])->toBe(1)->and($segment['recevraient_si_preuve'])->toBe(2);
});

test('mesure 15 : la commande affiche le détail, le croisement et la ligne « si la preuve gardée est admise »', function () {
    magInconnue($this->ws, 'prouvee.example.test');

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(0);
    $sortie = Artisan::output();

    expect($sortie)->toContain('| recevraient si la preuve gardée est admise | 1 |')
        ->toContain('| écartée : information en cours | 0 |')
        ->toContain('| détail forme : SIREN absent ou invalide | 0 |')
        ->toContain('| détail adresse : jamais vérifiée | 0 |')
        ->toContain('| origine inconnue : preuve gardée, site prouvé, adresse vérifiée | 1 |')
        ->not->toContain('@')->not->toContain('example');
    foreach (array_filter(explode("\n", trim($sortie))) as $ligne) {
        expect($ligne)->toMatch('/^\| [^|@\/]+ \| [0-9]+ \|$/u');
    }
});

/** Un jeu de fiches tirées au hasard (graine fixe) : origine, site, preuve, vérification, forme et personnes de toute sorte. @return list<int> */
function magJeuAuHasard(string $ws, int $graine, int $n): array
{
    mt_srand($graine);
    $tirer = static fn (array $choix): mixed => $choix[mt_rand(0, count($choix) - 1)];
    $fiches = [];
    for ($i = 0; $i < $n; $i++) {
        $domaine = "h{$graine}n" . ($i % 9 === 8 ? $i - 1 : $i) . '.example.test'; // parfois la même adresse que la fiche d'avant
        $plus = ['field_origins' => $tirer(['{}', '{}', '{}', '{"email_generic":"collected"}', '{"email_generic":"site-verifie"}', '{"email_generic":"annuaire-service-public"}', '{"email_generic":"manual"}'])];
        if (mt_rand(0, 5) === 0) {
            $plus['metadata'] = $tirer(['{}', '{"email_source":"osm"}', json_encode(['site_entreprise' => ['statut' => 'verifie', 'url' => 'https://autre.example.test', 'preuve' => 'siren-accueil']])]);
        }
        if (mt_rand(0, 6) === 0) {
            $plus['signals'] = '{}';
        }
        if (mt_rand(0, 8) === 0) {
            $plus += $tirer([['legal_form' => '1000'], ['naf' => '8621Z'], ['legal_form' => ''], ['relation_type' => 'client']]);
        }
        $fiche = magInconnue($ws, $domaine, $plus, $tirer([[], [], [], ['field_origins' => '{"email":"collected"}'], ['deleted_at' => now()], ['email_status' => 'invalid']]), mt_rand(0, 4) !== 0);
        for ($p = $tirer([0, 0, 0, 1, 2]); $p > 0; $p--) {
            DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $fiche, 'first_name' => 'Prenom', 'last_name' => "Nom{$p}", 'created_at' => now()->subDays(60),
                'email' => "prenom.nom{$p}@{$domaine}", 'email_status' => $tirer(['valid', 'invalid', 'invalid', null])]);
        }
        $fiches[] = $fiche;
    }

    return $fiches;
}

test('mesure 16 : « si la preuve gardée est admise » dit exactement ce que donnent le passage réel, puis la vraie préparation ; défaire rend la première mesure', function (int $graine) {
    $fiches = magJeuAuHasard($this->ws, $graine, 45);
    $segments = [null, magSegment($this->ws, $fiches, ['destinataires_mode' => 'generique']), magSegment($this->ws, $fiches)];
    $mesurer = fn (): array => array_map(fn (?int $s): array => app(MesureAdressesGenerales::class)->mesurer($this->ws, $s), $segments);
    $passer = fn (array $options): int => Artisan::call('crm:entreprises:origine-adresse', $options + ['--ecrire' => true, '--confirmation' => 'OUI', '--paquet' => '7']);

    $avant = $mesurer();
    expect($passer([]))->toBe(0);
    $apres = $mesurer();

    foreach ($avant as $i => $m) {
        expect($m['examinees'])->toBe($m['recevraient'] + array_sum($m['ecartees']))
            ->and(array_sum($m['inconnues']))->toBe($m['ecartees']['origine_inconnue'])
            ->and($apres[$i]['recevraient'])->toBe($m['recevraient_si_preuve'])
            ->and($apres[$i]['recevraient_si_preuve'])->toBe($m['recevraient_si_preuve'])
            ->and($apres[$i]['examinees'])->toBe($m['examinees']);
    }
    expect($avant[0]['recevraient_si_preuve'])->toBeGreaterThan($avant[0]['recevraient']); // le jeu éprouve bien quelque chose
    expect($apres[2]['recevraient'])->toBeGreaterThan(0)->and($apres[2]['seul_contact']['recevraient'])->toBeGreaterThan(0); // segment par défaut : une ligne par contact

    expect($passer(['--defaire' => true]))->toBe(0)->and($mesurer())->toEqual($avant)->and($passer([]))->toBe(0);
    magAllumer($this->ws, 'true');
    magPreparer($this->ws, $fiches);
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('repli_generique', true)->where('statut', 'active')
        ->orderBy('entreprise_id')->pluck('entreprise_id')->map(intval(...))->all())->toBe($apres[0]['retenues']);
})->with([1, 2, 3]);

/** Contact dont l'adresse est générale, saisi il y a soixante jours. */
function magGeneral(string $email, array $plus = []): array
{
    return $plus + ['email' => $email, 'first_name' => null, 'last_name' => 'Accueil ' . Str::random(8), 'created_at' => now()->subDays(60)];
}

test('mesure 17 : les entreprises dont le seul contact est l’adresse générale, et celles qui recevraient', function () {
    $seule = magFiche($this->ws, 'contact@a.example.test', [magGeneral('contact@a.example.test')]);
    $inconnue = magFiche(
        $this->ws,
        'contact@b.example.test',
        [magGeneral('contact@b.example.test', ['discovery_source' => 'mentions-legales'])],
        ['field_origins' => '{}', 'website' => 'https://b.example.test', 'website_method' => 'guess',
            'metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie', 'url' => 'https://b.example.test', 'preuve' => 'siren-mentions', 'le' => '2026-11-01']])],
    );
    $avecPersonne = magFiche($this->ws, 'contact@c.example.test', [magGeneral('contact@c.example.test'), ['created_at' => now()->subDays(60)]]);
    $sansContact = magFiche($this->ws, 'contact@d.example.test');
    $segment = magSegment($this->ws, [$seule, $inconnue, $avecPersonne, $sansContact]);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws, $segment);

    expect($m['seul_contact'])->toBe(['examinees' => 2, 'recevraient' => 1, 'recevraient_si_preuve' => 2])
        ->and($m['retenues'])->toBe([$seule, $sansContact])
        ->and($m['reglage'])->toBe('personne_sinon_generique')
        ->and($m['recevraient_si_preuve'])->toBe(3)
        ->and(app(MesureAdressesGenerales::class)->mesurer($this->ws)['seul_contact'])->toBe(['examinees' => 2, 'recevraient' => 1, 'recevraient_si_preuve' => 2])
        ->and(app(MesureAdressesGenerales::class)->mesurer($this->ws)['reglage'])->toBeNull();
});

test('mesure 18 : un réglage qui ferme l’adresse générale a sa raison, pas « autre »', function (array $reglage) {
    $seule = magFiche($this->ws, 'contact@a.example.test', [magGeneral('contact@a.example.test')]);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws, magSegment($this->ws, [$seule], $reglage));

    expect(magRaisons($m['ecartees']))->toBe(['reglage_segment' => 1])->and($m['recevraient_si_preuve'])->toBe(0);
})->with(['personnes nommées' => [['destinataires_mode' => 'nominatives']], 'fonction filtrée' => [['destinataires_fonctions' => '{"direction"}']]]);

test('mesure 19 : la commande dit le réglage, le seul contact et les jours d’envoi', function () {
    $fiches = [];
    foreach (range(1, 7) as $i) {
        $fiches[] = magFiche($this->ws, "contact@j{$i}.example.test", [magGeneral("contact@j{$i}.example.test")]);
    }
    $segment = magSegment($this->ws, $fiches);

    expect(Artisan::call('crm:mesure:adresses-generales', ['--segment' => (string) $segment]))->toBe(0);
    $sortie = Artisan::output();

    expect($sortie)->toContain('| réglage du segment : personne nommée, sinon adresse générale | 1 |')
        ->toContain('| dont le seul contact est l’adresse générale | 7 |')
        ->toContain('| dont le seul contact est l’adresse générale, recevraient | 7 |')
        ->toContain('| dont le seul contact est l’adresse générale, recevraient si la preuve est admise | 7 |')
        ->toContain('| écartée : contact à adresse générale, réglage du segment | 0 |')
        ->toContain('| plafond par jour | 3 |')
        ->toContain('| jours d’envoi au plafond actuel | 3 |')
        ->toContain('| jours d’envoi au plafond actuel, si la preuve est admise | 3 |');
    foreach (array_filter(explode("\n", trim($sortie))) as $ligne) {
        expect($ligne)->toMatch('/^\| [^|@\/]+ \| [0-9]+ \|$/u');
    }
});

test('mesure 20 : jouée par tranches, chaque ligne est partielle, et la somme des tranches est exactement la mesure entière', function (int $graine) {
    $fiches = magJeuAuHasard($this->ws, $graine, 40);
    magJeu($this->ws);
    foreach (array_slice($fiches, 0, 12) as $rang => $e) { // la même personne sur deux entreprises, dans deux tranches
        DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $e, 'first_name' => 'Double', 'last_name' => 'Nom', 'email' => 'double.n' . intdiv($rang, 2) . '@h.example.test', 'email_status' => 'valid', 'created_at' => now()->subDays(60)]);
    }
    $entiere = app(MesureAdressesGenerales::class)->mesurer($this->ws);
    $somme = null;
    foreach (range(1, 3) as $i) {
        $m = (new MesureAdressesGenerales(parLecture: 4))->mesurer($this->ws, tranche: [$i, 3]);
        expect($m['examinees'])->toBeGreaterThan(0)->toBeLessThan($entiere['examinees'])->and($m['examinees'])->toBe($m['recevraient'] + array_sum($m['ecartees']));
        if ($somme === null) {
            $somme = $m;

            continue;
        }
        foreach ($m as $cle => $v) {
            if ($cle === 'retenues') {
                $somme[$cle] = [...$somme[$cle], ...$v];
            } elseif (is_array($v)) {
                foreach ($v as $k => $n) {
                    $somme[$cle][$k] = ($somme[$cle][$k] ?? 0) + $n;
                }
            } elseif (is_int($v) && $cle !== 'plafond_jour') {
                $somme[$cle] += $v;
            }
        }
    }
    sort($somme['retenues']);
    ksort($somme['formes']);

    expect($somme)->toBe($entiere);
})->with([1, 2, 3]);

test('mesure 21 : une tranche se dit partielle sur chaque ligne, sans aucun nombre de jours', function () {
    magJeu($this->ws);

    expect(Artisan::call('crm:mesure:adresses-generales', ['--tranche' => '2/3']))->toBe(0);
    $lignes = array_values(array_filter(explode("\n", trim(Artisan::output()))));

    expect($lignes[0])->toBe('| résultat partiel, tranche 2 sur 3 : additionner les 3 tranches | 1 |')
        ->and(implode("\n", $lignes))->not->toContain('jours d’envoi')->toContain('| recevraient le message unique (tranche 2 sur 3) |')->toContain('| plafond par jour | 3 |');
    foreach (array_slice($lignes, 1) as $ligne) {
        expect($ligne)->toMatch('/^\| ([^|@\/]+ \(tranche 2 sur 3\)|plafond par jour) \| [0-9]+ \|$/u');
    }
});

test('mesure 22 : tranche mal écrite, ou demandée sur un segment : refusée, rien n’est lu', function (array $options) {
    expect(Artisan::call('crm:mesure:adresses-generales', $options))->toBe(1)->and(Artisan::output())->not->toContain('|');
})->with([
    [['--tranche' => '0/3']], [['--tranche' => '4/3']], [['--tranche' => '1/1']], [['--tranche' => '1/51']], [['--tranche' => '1']], [['--tranche' => "1/3\n"]],
    [['--tranche' => '1/3', '--segment' => '7']],
]);

test('mesure 23 : une personne écartée par la fonction ou la liste cochée : le réglage du segment, pas « autre »', function (array $reglage) {
    $e = magFiche($this->ws, 'contact@a.example.test', [['email_status' => 'invalid', 'created_at' => now()->subDays(60)]]);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws, magSegment($this->ws, [$e], $reglage));

    expect(magRaisons($m['ecartees']))->toBe(['reglage_segment' => 1]);
})->with(['fonction' => [['destinataires_fonctions' => '{"direction"}']], 'cochées' => [['destinataires_personnes_listees' => true]]]);

test('mesure 24 : type « entreprises » fermé : personne ne recevrait, et le nombre « si le type était ouvert » est dit à part', function () {
    $f = magJeu($this->ws);
    $ouvert = app(MesureAdressesGenerales::class)->mesurer($this->ws);
    FonctionsEspace::regler($this->ws, Segments::ENTREPRISES, false);

    $m = app(MesureAdressesGenerales::class)->mesurer($this->ws);

    expect($m['type_ouvert'])->toBeFalse()->and($m['recevraient'])->toBe(0)->and($m['recevraient_si_preuve'])->toBe(0)
        ->and($m['seul_contact']['recevraient'])->toBe(0)->and($m['seul_contact']['recevraient_si_preuve'])->toBe(0)
        ->and($m['si_type_ouvert'])->toBe(['recevraient' => 3, 'recevraient_si_preuve' => $ouvert['recevraient_si_preuve'],
            'seul_contact' => $ouvert['seul_contact']['recevraient'], 'seul_contact_si_preuve' => $ouvert['seul_contact']['recevraient_si_preuve']])
        ->and($m['ecartees'])->toBe($ouvert['ecartees'])
        ->and($m['examinees'])->toBe($m['si_type_ouvert']['recevraient'] + array_sum($m['ecartees']))
        ->and($ouvert['type_ouvert'])->toBeTrue()->and($ouvert['recevraient'])->toBe(3)->and($ouvert['si_type_ouvert']['recevraient'])->toBe(3);

    // La vraie préparation, interrupteur allumé et type fermé : personne, comme la mesure le dit.
    $avant = DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->count();
    magAllumer($this->ws, 'true');
    magPreparer($this->ws, array_values($f));
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->count())->toBe($avant);
});

test('mesure 25 : type fermé, la commande dit « 0 partirait » et nomme chaque nombre supposé ; type ouvert, rien ne change', function () {
    magJeu($this->ws);
    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(0)
        ->and(Artisan::output())->not->toContain('type fermé')->not->toContain('si le type était ouvert')->toContain('| recevraient le message unique | 3 |');
    FonctionsEspace::regler($this->ws, Segments::ENTREPRISES, false);

    expect(Artisan::call('crm:mesure:adresses-generales'))->toBe(0);
    $sortie = Artisan::output();

    expect($sortie)->toContain('| type fermé : 0 partirait | 0 |')
        ->toContain('| recevraient le message unique | 0 |')
        ->toContain('| si le type était ouvert, recevraient le message unique | 3 |')
        ->toContain('| si le type était ouvert, jours d’envoi au plafond actuel | 1 |')
        ->toContain('| si le type était ouvert, forme juridique 5710 | 2 |')
        ->not->toContain('| jours d’envoi')->not->toContain('| forme juridique')->not->toContain('| origine : ');
    foreach (array_filter(explode("\n", trim($sortie))) as $ligne) {
        expect($ligne)->toMatch('/^\| [^|@\/]+ \| [0-9]+ \|$/u');
    }
});
