<?php

/**
 * MC-04 — application d'un contact transmis par un apporteur après décision humaine (plan 14 §5). Données fictives.
 * Création · champs vides remplis · valeur présente = proposition, jamais écrasée · arbitrage requis · opposition relue par toutes
 * ses voies (charge vidée, rien d'écrit) · corbeille jamais restaurée · identifiant en conflit · journal complet par lot · espace et RLS.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\FichesProtegees;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Sites\SiteFiable;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        // Verrous levés POUR LE TEST : en vrai, le drapeau est faux et la colonne `charge` hors-portée (test « éteint » ci-dessous).
        'crm.ingest.reseau_enrichissements_enabled' => true,
        'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte',
        'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32),
        'crm.person_key.secret' => str_repeat('p', 32),
    ]);
});

function ap4Espace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Ap4', 'slug' => 'ap4-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $plus */
function ap4File(string $ws, array $plus = [], ?array $personne = []): int
{
    $charge = ['sequence' => 1768903200000, 'carnet_ref' => 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c1',
        'entreprise' => ['siren' => '123456782', 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => 'https://exemple.test', 'est_media' => false],
        'personne' => $personne === null ? null : $personne + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Directrice', 'email' => 'jeanne@exemple.test', 'telephone' => '0600000000']];

    return WorkspaceContext::run($ws, fn (): int => (int) DB::table('reseau_enrichissements')->insertGetId($plus + [
        'workspace_id' => $ws, 'event_id' => (string) Str::uuid(), 'subject_ref' => 'site:transmission:' . Str::uuid(), 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
        'type' => $personne === null ? 'entreprise' : 'entreprise_interlocuteur', 'charge' => json_encode($charge), 'candidats' => '[]', 'action_proposee' => 'creer',
        'information_tiers_version' => 'information-article-14/v5',
    ]));
}

function ap4Fiche(string $ws, array $plus = []): int
{
    return WorkspaceContext::run($ws, fn (): int => (int) DB::table('companies')->insertGetId($plus + [
        'workspace_id' => $ws, 'siren' => '123456782', 'denomination' => 'Exemple SAS', 'discovery_source' => 'test', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}',
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
    ]));
}

function ap4Candidat(int $id, string $motif = 'meme_siren'): string
{
    return json_encode([['entite' => 'entreprise', 'id' => $id, 'motif' => $motif, 'score' => 1.0, 'a_la_corbeille' => false]]);
}

/** @param array<string, mixed> $plus */
function ap4Contact(string $ws, int $entreprise, array $plus = []): int
{
    return WorkspaceContext::run($ws, fn (): int => (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => $ws, 'company_id' => $entreprise, 'last_name' => 'Exemple',
        'first_name' => 'Jeanne', 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
}

/** Entreprise au même SIREN et personne candidate. */
function ap4Candidats(int $entreprise, int ...$personnes): string
{
    return json_encode([['entite' => 'entreprise', 'id' => $entreprise, 'motif' => 'meme_siren', 'score' => 1.0, 'a_la_corbeille' => false],
        ...array_map(static fn (int $id): array => ['entite' => 'personne', 'id' => $id, 'motif' => 'meme_nom_personne', 'score' => 0.85, 'a_la_corbeille' => false], $personnes)]);
}

/** @return list<stdClass> */
function ap4Propositions(string $ws): array
{
    return WorkspaceContext::run($ws, fn (): array => DB::table('propositions_champs')->where('workspace_id', $ws)->orderBy('id')->get()->all());
}

/** Rien d'écrit nulle part, file vidée et définitive. */
function ap4ExigerOpposee(string $ws, int $enr, array $choix = []): void
{
    $avant = WorkspaceContext::run($ws, fn (): string => json_encode([DB::table('companies')->orderBy('id')->get(), DB::table('contacts')->orderBy('id')->get()]));
    expect(ap4Motif($ws, $enr, $choix))->toBe(EnrichissementRefuse::OPPOSEE);
    $ligne = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
    expect($ligne->statut)->toBe('opposee')->and($ligne->charge)->toBe('{}')->and($ligne->candidats)->toBe('[]')
        ->and(WorkspaceContext::run($ws, fn (): string => json_encode([DB::table('companies')->orderBy('id')->get(), DB::table('contacts')->orderBy('id')->get()])))->toBe($avant)
        ->and(ap4Propositions($ws))->toBe([])
        ->and(WorkspaceContext::run($ws, fn (): int => DB::table('reseau_enrichissements_journal')->count()))->toBe(0);
}

function ap4Appliquer(string $ws, int $enr, array $choix = []): string
{
    return app(AppliquerEnrichissement::class)->appliquer($ws, $enr, (string) Str::uuid(), $choix);
}

function ap4Motif(string $ws, int $enr, array $choix = []): string
{
    try {
        ap4Appliquer($ws, $enr, $choix);
    } catch (EnrichissementRefuse $e) {
        return $e->motif;
    }

    return 'aucun';
}

function ap4Lire(string $ws, string $table, array $ou): ?stdClass
{
    return WorkspaceContext::run($ws, fn () => DB::table($table)->where($ou)->first());
}

it('crée la fiche et la personne, pose la provenance, journalise, et met le site en quarantaine', function (): void {
    $ws = ap4Espace();
    $enr = ap4File($ws);
    $lot = ap4Appliquer($ws, $enr);

    $f = ap4Lire($ws, 'companies', ['siren' => '123456782']);
    expect($f->denomination)->toBe('Exemple SAS')->and($f->website)->toBe('https://exemple.test')->and($f->website_method)->toStartWith('guess')
        ->and(json_decode($f->field_origins, true)['denomination'])->toBe('apporteur');
    $c = ap4Lire($ws, 'contacts', ['last_name' => 'Exemple']);
    expect($c->email)->toBe('jeanne@exemple.test')->and($c->email_status)->toBe('unknown')->and((int) $c->company_id)->toBe((int) $f->id);
    $ligne = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
    expect($ligne->statut)->toBe('validee')->and($ligne->lot_id)->toBe($lot)->and((int) $ligne->cible_contact_id)->toBe((int) $c->id);
    $prov = ap4Lire($ws, 'contacts_provenances_tiers', ['contact_id' => $c->id]);
    expect($prov->origine)->toBe('apporteur')->and($prov->reference_externe)->toBe($ligne->subject_ref)->and((int) $prov->derniere_sequence)->toBe(1768903200000)
        ->and($prov->reference_externe)->not->toContain($ligne->apporteur_ref);
    $gestes = WorkspaceContext::run($ws, fn () => DB::table('reseau_enrichissements_journal')->where('lot_id', $lot)->pluck('geste')->all());
    expect($gestes)->toContain('fiche_creee')->toContain('provenance_ajoutee');
});

it('remplit un champ vide ; une valeur présente n\'est JAMAIS écrasée, elle devient une proposition', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['denomination' => 'Ancien Nom', 'city' => null, 'postcode' => '69000', 'field_origins' => json_encode(['postcode' => 'declared'])]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);
    // Même une case « remplacer » de l'ancienne version n'écrase plus rien.
    ap4Appliquer($ws, $enr, ['conflits' => ['denomination', 'postcode']]);

    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    expect($f->city)->toBe('Paris')->and($f->denomination)->toBe('Ancien Nom')->and($f->postcode)->toBe('69000');
    $ref = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->subject_ref;
    expect(array_map(fn ($p) => [$p->champ, $p->valeur_actuelle, $p->valeur_proposee, $p->origine, $p->reference_externe, $p->statut], ap4Propositions($ws)))->toBe([
        ['denomination', 'Ancien Nom', 'Exemple SAS', 'apporteur', $ref, 'en_attente'],
        ['postcode', '69000', '75000', 'apporteur', $ref, 'en_attente'],
    ]);
});

it('exige un arbitrage humain quand l\'action est a_arbitrer, sans rien écrire', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['siren' => null, 'foreign_id' => 'ancrage-test-1', 'city' => null]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id, 'nom_ville_fort'), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::ARBITRAGE_REQUIS)
        ->and(ap4Motif($ws, $enr, ['entreprise_id' => $id + 999]))->toBe(EnrichissementRefuse::CIBLE_INCONNUE)
        ->and(ap4Lire($ws, 'companies', ['id' => $id])->city)->toBeNull()
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_arbitrer');
    ap4Appliquer($ws, $enr, ['entreprise_id' => $id]);
    expect(ap4Lire($ws, 'companies', ['id' => $id])->city)->toBe('Paris');
});

it('interdit « Créer » quand un candidat certain existe', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);
    expect(ap4Motif($ws, $enr, ['creer_nouvelle' => true]))->toBe(EnrichissementRefuse::CREATION_INTERDITE);
});

it('relit l\'opposition dans la transaction : charge vidée, définitif, aucune fiche touchée', function (): void {
    $ws = ap4Espace();
    $enr = ap4File($ws);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::OPPOSEE);
    $ligne = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
    expect($ligne->statut)->toBe('opposee')->and($ligne->charge)->toBe('{}')
        ->and(ap4Lire($ws, 'companies', ['siren' => '123456782']))->toBeNull()
        ->and(ap4Lire($ws, 'contacts', ['last_name' => 'Exemple']))->toBeNull();
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::DEJA_DECIDEE); // jamais rouverte
});

it('ne restaure jamais une fiche à la corbeille', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['deleted_at' => now(), 'city' => null]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::FICHE_A_LA_CORBEILLE);
    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    expect($f->deleted_at)->not->toBeNull()->and($f->city)->toBeNull();
});

it('refuse un SIREN ou un e-mail différent sans rien écrire (transaction annulée)', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['siren' => '987654321', 'city' => null]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id, 'meme_domaine'), 'action_proposee' => 'mettre_a_jour'], null);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT)
        ->and(ap4Lire($ws, 'companies', ['id' => $id])->city)->toBeNull()
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider');
});

it('refuse un média et une transmission déjà décidée', function (): void {
    $ws = ap4Espace();
    $media = ap4File($ws, ['type' => 'media'], null);
    expect(ap4Motif($ws, $media))->toBe(EnrichissementRefuse::HORS_PERIMETRE);
    $enr = ap4File($ws);
    ap4Appliquer($ws, $enr);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::DEJA_DECIDEE)
        ->and(ap4Motif($ws, $enr + 999))->toBe(EnrichissementRefuse::INTROUVABLE);
});

it('garde l\'origine de CHAQUE colonne écrite sur la même fiche', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['city' => null, 'postcode' => null, 'field_origins' => json_encode(['denomination' => 'manual'])]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);
    ap4Appliquer($ws, $enr);
    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    $o = json_decode((string) $f->field_origins, true);
    expect($f->city)->toBe('Paris')->and($f->postcode)->toBe('75000')
        ->and($o['city'])->toBe('apporteur')->and($o['postcode'])->toBe('apporteur')->and($o['denomination'])->toBe('manual');
});

it('refuse un e-mail déjà porté par un autre contact, sans doublon', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws);
    WorkspaceContext::run($ws, fn () => DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $id, 'last_name' => 'Autre', 'email' => 'jeanne@exemple.test',
        'discovery_source' => 'test', 'sources' => '[]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour']);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT)
        ->and(WorkspaceContext::run($ws, fn () => DB::table('contacts')->where('workspace_id', $ws)->count()))->toBe(1);
});

it('contact rapproché sans e-mail dont l\'e-mail transmis est déjà porté par un autre contact : conflit, rien d\'écrit', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws);
    $contact = static fn (array $v): int => WorkspaceContext::run($ws, fn (): int => (int) DB::table('contacts')->insertGetId($v + ['workspace_id' => $ws, 'company_id' => $id,
        'discovery_source' => 'test', 'sources' => '[]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
    $rapproche = $contact(['last_name' => 'Exemple', 'email' => null]);
    $contact(['last_name' => 'Autre', 'email' => 'Jeanne@Exemple.test']); // casse différente : la comparaison l'ignore
    $candidats = json_encode([['entite' => 'entreprise', 'id' => $id, 'motif' => 'meme_siren', 'score' => 1.0, 'a_la_corbeille' => false],
        ['entite' => 'personne', 'id' => $rapproche, 'motif' => 'meme_nom', 'score' => 1.0, 'a_la_corbeille' => false]]);
    $enr = ap4File($ws, ['candidats' => $candidats, 'action_proposee' => 'mettre_a_jour']);

    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT);

    $c = ap4Lire($ws, 'contacts', ['id' => $rapproche]);
    expect($c->email)->toBeNull()->and($c->phone)->toBeNull()->and($c->title)->toBeNull()
        ->and(WorkspaceContext::run($ws, fn () => DB::table('contacts')->where('workspace_id', $ws)->count()))->toBe(2)
        ->and(WorkspaceContext::run($ws, fn () => DB::table('contacts_provenances_tiers')->where('workspace_id', $ws)->count()))->toBe(0)
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider');
});

it('est ÉTEINT : refus sans rien lire ni écrire si le drapeau est fermé, ou si la charge est hors-portée', function (string $cle, mixed $valeur): void {
    $ws = ap4Espace();
    $enr = ap4File($ws);
    config([$cle => $valeur]);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::FERME)
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider')
        ->and(ap4Lire($ws, 'companies', ['siren' => '123456782']))->toBeNull();
})->with([
    'drapeau fermé' => ['crm.ingest.reseau_enrichissements_enabled', false],
    'charge hors-portée' => ['crm.ingest.reseau_enrichissements_charge_classement', 'hors-portee'],
]);

it('numéro opposé, quelle que soit la liste ou l\'écriture : rien n\'est écrit', function (Closure $opposer): void {
    $ws = ap4Espace();
    $enr = ap4File($ws, [], ['email' => null]);
    WorkspaceContext::run($ws, fn () => $opposer($ws));
    ap4ExigerOpposee($ws, $enr);
})->with([
    'registre de l\'espace' => [fn (string $ws) => (new OppositionParCanal)->inscrireTelephone($ws, '+33 6 00 00 00 00', 'test', 'test')],
    'liste globale, portée vivier' => [fn (string $ws) => DB::table('opt_out')->insert(['phone' => '06 00 00 00 00', 'scope' => 'vivier', 'source' => 'test', 'reason' => 'test'])],
    'champ à deux numéros' => [fn (string $ws) => DB::table('opt_out')->insert(['phone' => '01 99 00 00 70 / 06 00 00 00 00', 'scope' => 'business', 'source' => 'test', 'reason' => 'test'])],
]);

it('clé des empreintes absente : échec fermé, rien n\'est écrit', function (): void {
    $ws = ap4Espace();
    $enr = ap4File($ws);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    expect(fn () => ap4Appliquer($ws, $enr))->toThrow(RuntimeException::class, 'CRM_OPT_OUT_PHONE_HMAC_KEY');
    expect(ap4Lire($ws, 'companies', ['siren' => '123456782']))->toBeNull()
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider');
});

it('marque « ne pas appeler » : elle suit la personne, par sa fiche ou par sa clé', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws);
    $contact = ap4Contact($ws, $id);
    WorkspaceContext::run($ws, fn () => EcartTelephone::marquerFiche($ws, $contact));
    ap4ExigerOpposee($ws, ap4File($ws, ['candidats' => ap4Candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']));

    // La même personne dans une autre entreprise, sous une adresse écrite autrement : retrouvée par sa clé.
    $ws = ap4Espace();
    $autre = ap4Contact($ws, ap4Fiche($ws, ['siren' => '987654321']), ['email' => null, 'person_key' => CleDePersonne::pour('jeanne@exemple.test')]);
    WorkspaceContext::run($ws, fn () => EcartTelephone::marquerFiche($ws, $autre));
    ap4ExigerOpposee($ws, ap4File($ws));
});

it('entreprise opposée par SIREN : rien n\'est écrit, même sans personne', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['city' => null]);
    WorkspaceContext::run($ws, fn () => app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', '123456782', 'test', 'test'));
    ap4ExigerOpposee($ws, ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null));
});

it('« créer une autre fiche » ne contourne pas le refus d\'une personne candidate', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws);
    $connue = ap4Contact($ws, $id, ['email' => 'ancienne@exemple.test']);
    $autre = ap4Contact($ws, $id, ['first_name' => 'Jeannette']);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'ancienne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    $enr = ap4File($ws, ['candidats' => ap4Candidats($id, $connue, $autre), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer']);
    ap4ExigerOpposee($ws, $enr, ['entreprise_id' => $id, 'creer_nouvelle' => true]);
});

it('personne au registre des retraits : jamais recréée', function (): void {
    $ws = ap4Espace();
    WorkspaceContext::run($ws, fn () => DB::statement('INSERT INTO contacts_retires (workspace_id, siren, cle_nom) VALUES (?, ?, contacts_retires_empreinte(?, ?))', [$ws, '123456782', 'Jeanne', 'Exemple']));
    ap4ExigerOpposee($ws, ap4File($ws));
});

it('l\'opposition est relue APRÈS les verrous et avant toute écriture', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['city' => null]);
    $contact = ap4Contact($ws, $id);
    $enr = ap4File($ws, ['candidats' => ap4Candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    // L'opposition arrive pendant la décision, au moment où la fiche de la personne vient d'être verrouillée.
    $posee = false;
    DB::listen(function ($q) use (&$posee): void {
        if (! $posee && str_contains($q->sql, 'from "contacts"') && str_contains($q->sql, 'for update')) {
            $posee = true;
            DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
        }
    });
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::OPPOSEE)->and($posee)->toBeTrue()
        ->and(ap4Lire($ws, 'companies', ['id' => $id])->city)->toBeNull()
        ->and(ap4Lire($ws, 'contacts', ['id' => $contact])->email)->toBeNull();
});

it('fiche protégée : aucun champ rempli d\'office, même vide ; il devient une proposition', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['city' => null, 'website' => null]);
    $contact = ap4Contact($ws, $id);
    WorkspaceContext::run($ws, function () use ($ws, $id): void {
        $tag = DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => FichesProtegees::TAG_FEDERATIONS, 'name' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_tag')->insert(['company_id' => $id, 'tag_id' => $tag]);
    });
    ap4Appliquer($ws, ap4File($ws, ['candidats' => ap4Candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']));

    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    $c = ap4Lire($ws, 'contacts', ['id' => $contact]);
    expect($f->city)->toBeNull()->and($f->website)->toBeNull()->and($c->email)->toBeNull()->and($c->phone)->toBeNull()->and($c->title)->toBeNull()
        ->and(array_column(ap4Propositions($ws), 'champ'))->toBe(['postcode', 'city', 'title', 'phone']);
});

it('journalise CHAQUE colonne écrite sous le même lot : de quoi tout remettre comme avant', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['city' => null, 'postcode' => '', 'website' => null]);
    $contact = ap4Contact($ws, $id, ['person_key' => 'ancienne-cle', 'phone' => null]);
    $photo = fn (): array => [(array) ap4Lire($ws, 'companies', ['id' => $id]), (array) ap4Lire($ws, 'contacts', ['id' => $contact])];
    $avant = $photo();
    $lot = ap4Appliquer($ws, ap4File($ws, ['candidats' => ap4Candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']));
    $c = ap4Lire($ws, 'contacts', ['id' => $contact]);
    expect($c->email)->toBe('jeanne@exemple.test')->and($c->person_key)->toBe(CleDePersonne::pour('jeanne@exemple.test'))->and($c->email_status)->toBe('unknown');

    // Rejoué à l'envers, le journal rend l'état d'avant, colonne par colonne (marques d'origine, dates et score dérivé mis à part).
    $rendu = $photo();
    foreach (WorkspaceContext::run($ws, fn (): array => DB::table('reseau_enrichissements_journal')->where('lot_id', $lot)->whereNotNull('champ')->orderByDesc('id')->get()->all()) as $j) {
        $n = $j->entite === 'entreprise' ? 0 : 1;
        expect($rendu[$n][$j->champ])->toBe($j->valeur_apres);
        $rendu[$n][$j->champ] = $j->valeur_avant;
    }
    $sans = array_flip(['updated_at', 'field_origins', 'field_origins_at', 'normalized_hash', 'quality_score']);
    expect(array_diff_key($rendu[0], $sans))->toBe(array_diff_key($avant[0], $sans))->and(array_diff_key($rendu[1], $sans))->toBe(array_diff_key($avant[1], $sans));
});

it('un ancien marqueur « site vérifié » ne fait pas passer le site transmis pour vérifié', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['website' => null, 'metadata' => json_encode([SiteFiable::CLE => ['statut' => SiteFiable::STATUTS_VERIFIES[0]]])]);
    ap4Appliquer($ws, ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null));
    expect(ap4Lire($ws, 'companies', ['id' => $id])->website)->toBeNull();
});

it('personne de même nom à la corbeille : refus, ni doublon ni restauration', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['city' => null]);
    $contact = ap4Contact($ws, $id, ['deleted_at' => now()]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour']);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT)
        ->and(ap4Lire($ws, 'companies', ['id' => $id])->city)->toBeNull()
        ->and(ap4Lire($ws, 'contacts', ['id' => $contact])->deleted_at)->not->toBeNull()
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider');
});

it('candidat mal formé : refus propre', function (): void {
    $ws = ap4Espace();
    expect(ap4Motif($ws, ap4File($ws, ['candidats' => json_encode([['entite' => 'entreprise']])])))->toBe(EnrichissementRefuse::HORS_PERIMETRE);
});

it('sous le rôle applicatif (RLS) : applique dans son espace, ne voit pas la file d\'un autre', function (): void {
    $ws = ap4Espace();
    $autre = ap4Espace();
    $enr = ap4File($ws);
    $enrAutre = ap4File($autre);
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        expect(ap4Motif($ws, $enrAutre))->toBe(EnrichissementRefuse::INTROUVABLE);
        ap4Appliquer($ws, $enr);
        expect(ap4Lire($ws, 'contacts', ['last_name' => 'Exemple'])->workspace_id)->toBe($ws)
            ->and(ap4Lire($autre, 'contacts', ['last_name' => 'Exemple']))->toBeNull()
            ->and(ap4Lire($autre, 'reseau_enrichissements', ['id' => $enrAutre])->statut)->toBe('a_valider');
    } finally {
        DB::statement('RESET ROLE');
    }
});
