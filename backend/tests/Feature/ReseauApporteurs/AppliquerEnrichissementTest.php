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
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Ingest\SituationEnrichissement;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Propositions\Propositions;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        // Drapeau ouvert POUR LE TEST : en vrai, il est faux (test « éteint » ci-dessous).
        'crm.ingest.reseau_enrichissements_enabled' => true,
        'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte',
        'crm.ingest.reseau_enrichissements_journal_classement' => 'couverte',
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
    'journal hors-portée' => ['crm.ingest.reseau_enrichissements_journal_classement', 'hors-portee'],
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
    // État déjà calculé : le recalcul qui suit le site le confirme, sans rien écrire d'autre (il n'est pas une colonne du lot).
    $etat = ['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE];
    $id = ap4Fiche($ws, ['city' => null, 'postcode' => '', 'website' => null] + $etat);
    $contact = ap4Contact($ws, $id, ['person_key' => 'ancienne-cle', 'phone' => null] + $etat);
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

// ── LE TABLEAU : moyen de reconnaître la personne × état × décision. Vraie réception, puis décision. ──

const AP4_CARNET = 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c1';

/** Passe par la VRAIE réception (rapprochement compris) ; rend le numéro de la ligne en file. */
function ap4Recevoir(string $ws, array $personne = [], array $entreprise = [], string $carnet = AP4_CARNET, int $sequence = 1768903200000): int
{
    $id = (string) Str::uuid();
    WorkspaceContext::run($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, [
        'event_id' => $id, 'event_type' => 'reseau_enrichissement_contact', 'schema_version' => 1, 'occurred_at' => '2026-12-17T10:00:00Z', 'sequence' => $sequence,
        'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => $carnet, 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
        'entreprise' => $entreprise + ['siren' => '123456782', 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => null, 'est_media' => false],
        'personne' => $personne + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Directrice', 'email' => 'jeanne@exemple.test', 'telephone' => '0600000000'],
        'attestation_art13' => true, 'information_art14' => ['version' => 'information-article-14/v5'],
    ]));

    return (int) ap4Lire($ws, 'reseau_enrichissements', ['event_id' => $id])->id;
}

/** Une entreprise sans rapport avec la transmission : jamais candidate. */
function ap4Ailleurs(string $ws): int
{
    return ap4Fiche($ws, ['siren' => '987654321', 'denomination' => 'Sans Rapport', 'postcode' => '13000', 'city' => 'Marseille']);
}

/**
 * La personne DÉJÀ connue. Une seule chose la relie à la transmission ; le refus portera sur une AUTRE de ses coordonnées.
 *
 * @return array{contact: int, entreprise: int, candidate: bool}
 */
function ap4Connue(string $ws, string $moyen): array
{
    $probable = ['siren' => null, 'foreign_id' => 'ancre-test-1', 'country_code' => 'FR', 'postcode' => '75000', 'city' => 'Paris'];
    $entreprise = match ($moyen) {
        'nom, entreprise choisie' => ap4Fiche($ws, ['postcode' => '75000']),
        'nom, entreprise probable' => ap4Fiche($ws, $probable),
        'nom, entreprise à la corbeille' => ap4Fiche($ws, $probable + ['deleted_at' => now()]),
        default => ap4Ailleurs($ws),
    };
    $contact = ap4Contact($ws, $entreprise, match ($moyen) {
        'même e-mail' => ['first_name' => 'Autre', 'last_name' => 'Nom', 'email' => 'Jeanne@Exemple.test', 'phone' => '06 99 99 99 99'],
        'même numéro' => ['email' => 'ancienne@exemple.test', 'phone' => '+33 6 00 00 00 00'],
        'même carnet' => ['first_name' => 'Autre', 'last_name' => 'Nom', 'email' => 'ancienne@exemple.test', 'phone' => '06 99 99 99 99'],
        default => ['first_name' => 'JEANNE', 'last_name' => 'exemple', 'email' => 'ancienne@exemple.test', 'phone' => '06 99 99 99 99'],
    });
    if ($moyen === 'même carnet') {
        ap4File($ws, ['statut' => 'validee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now(), 'cible_entreprise_id' => $entreprise, 'cible_contact_id' => $contact]);
    }

    return ['contact' => $contact, 'entreprise' => $entreprise, 'candidate' => str_starts_with($moyen, 'nom')];
}

/** @param array{contact: int, entreprise: int, candidate: bool} $c */
function ap4Refuser(string $ws, string $etat, array $c, bool $registre): void
{
    WorkspaceContext::run($ws, function () use ($ws, $etat, $c, $registre): void {
        if ($etat === 'opposée') {
            DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'ancienne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
            DB::table('opt_out')->insert(['phone' => '0699999999', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
        } elseif ($etat === 'ne pas appeler') {
            EcartTelephone::marquerFiche($ws, $c['contact']);
        } elseif ($registre) {
            // Retirée pour de bon : la fiche n'existe plus, seul le registre (nom + organisme, SIREN ou ancre) s'en souvient.
            DB::statement('INSERT INTO contacts_retires (workspace_id, siren, country_code, foreign_id, cle_nom)
                SELECT c.workspace_id, e.siren, e.country_code, e.foreign_id, contacts_retires_empreinte(c.first_name, c.last_name) FROM contacts c JOIN companies e ON e.id = c.company_id WHERE c.id = ?', [$c['contact']]);
            DB::table('contacts')->where('id', $c['contact'])->delete();
        } else {
            MiseAEcart::contacts([$c['contact']], MiseAEcart::MOTIF_EFFACEMENT); // effacement demandé : corbeille et marque
        }
    });
}

/** @return array<string, mixed> le choix de l'humain */
function ap4Choix(string $decision, array $c, ?int $base): array
{
    return match ($decision) {
        'créer' => ['creer_nouvelle' => true],
        'mettre à jour' => [],
        'rattacher' => $c['candidate'] ? ['entreprise_id' => $c['entreprise'], 'contact_id' => $c['contact']] : ['entreprise_id' => $base],
    };
}

const AP4_MOYENS = ['même e-mail', 'même numéro', 'nom, entreprise choisie', 'nom, entreprise probable', 'nom, entreprise à la corbeille', 'même carnet'];
const AP4_DECISIONS = ['créer', 'mettre à jour', 'rattacher'];

it('TABLEAU : personne opposée ou retirée, jamais recréée ni enrichie, quelle que soit la décision', function (string $moyen, string $etat, string $quand): void {
    foreach (AP4_DECISIONS as $decision) {
        $ws = ap4Espace();
        $c = ap4Connue($ws, $moyen);
        // Hors candidate : l'entreprise transmise existe déjà (à compléter), sauf pour « créer » où elle est nouvelle.
        $base = $c['candidate'] || $decision === 'créer' ? null : ap4Fiche($ws, ['city' => null]);
        $registre = $c['candidate'] || $moyen === 'même carnet';
        if ($quand === 'avant la réception') {
            ap4Refuser($ws, $etat, $c, $registre);
        }
        $enr = ap4Recevoir($ws);
        if ($quand !== 'avant la réception') {
            expect(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBeIn(['a_valider', 'a_arbitrer']);
            ap4Refuser($ws, $etat, $c, $registre);
        }

        $photo = fn (): string => WorkspaceContext::run($ws, fn (): string => json_encode([DB::table('companies')->orderBy('id')->get(), DB::table('contacts')->orderBy('id')->get()]));
        $avant = $photo();
        $enFile = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
        $motif = ap4Motif($ws, $enr, ap4Choix($decision, $c, $base));
        $ligne = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
        // Opposée dès la réception : la ligne est déjà fermée (`deja_decidee`). Sinon la décision la ferme, et la vide ; sauf après un EFFACEMENT, qui ne vide
        // jamais (décision du 24/12/2026).
        $efface = $etat === 'retirée' && ! $registre;
        expect([$decision, $motif, $ligne->statut, $ligne->charge, $ligne->candidats])->toBeIn([
            [$decision, EnrichissementRefuse::OPPOSEE, 'opposee', $efface ? $enFile->charge : '{}', $efface ? $enFile->candidats : '[]'], [$decision, EnrichissementRefuse::DEJA_DECIDEE, 'opposee', '{}', '[]'],
        ])->and($photo())->toBe($avant)->and(ap4Propositions($ws))->toBe([])
            ->and(WorkspaceContext::run($ws, fn (): int => DB::table('reseau_enrichissements_journal')->count() + DB::table('contacts_provenances_tiers')->count()))->toBe(0);
        DB::table('opt_out')->delete(); // liste globale : l'espace suivant repart de zéro
    }
})->with(AP4_MOYENS)->with(['opposée', 'ne pas appeler', 'retirée'])->with(['avant la réception', 'entre réception et décision']);

it('TABLEAU, témoin : sans refus, les mêmes personnes connues ne ferment jamais la transmission', function (string $moyen, array $attendus): void {
    foreach (AP4_DECISIONS as $n => $decision) {
        $ws = ap4Espace();
        $c = ap4Connue($ws, $moyen);
        $base = $c['candidate'] || $decision === 'créer' ? null : ap4Fiche($ws, ['city' => null]);
        $enr = ap4Recevoir($ws);
        expect([$decision, ap4Motif($ws, $enr, ap4Choix($decision, $c, $base))])->toBe([$decision, $attendus[$n]])
            ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->not->toBe('opposee');
    }
})->with([
    ['même e-mail', [EnrichissementRefuse::CONFLIT_IDENTIFIANT, EnrichissementRefuse::ARBITRAGE_REQUIS, EnrichissementRefuse::ARBITRAGE_REQUIS]],
    ['même numéro', ['aucun', 'aucun', 'aucun']],
    ['nom, entreprise choisie', [EnrichissementRefuse::CREATION_INTERDITE, EnrichissementRefuse::CONFLIT_IDENTIFIANT, EnrichissementRefuse::CONFLIT_IDENTIFIANT]],
    ['nom, entreprise probable', ['aucun', EnrichissementRefuse::ARBITRAGE_REQUIS, EnrichissementRefuse::CIBLE_INCONNUE]],
    ['nom, entreprise à la corbeille', [EnrichissementRefuse::CREATION_INTERDITE, EnrichissementRefuse::ARBITRAGE_REQUIS, EnrichissementRefuse::FICHE_A_LA_CORBEILLE]],
    ['même carnet', ['aucun', 'aucun', 'aucun']],
]);

it('TABLEAU : une homonyme refusée dans une AUTRE entreprise, non candidate, ne bloque personne', function (string $etat): void {
    foreach (AP4_DECISIONS as $decision) {
        $ws = ap4Espace();
        $ailleurs = ap4Ailleurs($ws);
        $c = ['contact' => ap4Contact($ws, $ailleurs, ['email' => 'ancienne@exemple.test', 'phone' => '0699999999']), 'entreprise' => $ailleurs, 'candidate' => false];
        $base = $decision === 'créer' ? null : ap4Fiche($ws, ['city' => null]);
        ap4Refuser($ws, $etat, $c, true);
        $enr = ap4Recevoir($ws);
        expect([$decision, ap4Motif($ws, $enr, ap4Choix($decision, $c, $base))])->toBe([$decision, 'aucun'])
            ->and(ap4Lire($ws, 'contacts', ['email' => 'jeanne@exemple.test'])->last_name)->toBe('Exemple');
        DB::table('opt_out')->delete();
    }
})->with(['opposée', 'ne pas appeler', 'retirée']);

it('numéro partagé avec un collègue d\'un autre nom : son refus d\'adresse ne vaut que pour lui, son refus d\'appel vaut pour le numéro', function (): void {
    foreach (['opposée' => 'aucun', 'ne pas appeler' => EnrichissementRefuse::OPPOSEE] as $etat => $attendu) {
        $ws = ap4Espace();
        $ailleurs = ap4Ailleurs($ws);
        $c = ['contact' => ap4Contact($ws, $ailleurs, ['first_name' => 'Paul', 'last_name' => 'Autre', 'email' => 'ancienne@exemple.test', 'phone' => '0600000000']), 'entreprise' => $ailleurs, 'candidate' => false];
        ap4Refuser($ws, $etat, $c, false);
        expect(ap4Motif($ws, ap4Recevoir($ws)))->toBe($attendu);
        DB::table('opt_out')->delete();
    }
});

it('opposition trouvée à la décision : tout le carnet est fermé, et ce qui arrive ensuite aussi', function (): void {
    $ws = ap4Espace();
    $ancienne = ap4File($ws, ['statut' => 'remplacee']);
    $enr = ap4File($ws);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::OPPOSEE);
    // Fermée par la DÉCISION elle-même, sans attendre une nouvelle réception.
    expect(ap4Lire($ws, 'reseau_enrichissements', ['id' => $ancienne])->statut)->toBe('opposee');
    $suivante = ap4Recevoir($ws, ['nom' => 'Autrement', 'email' => 'nouvelle@exemple.test', 'telephone' => null]);
    foreach ([$ancienne, $enr, $suivante] as $id) {
        $l = ap4Lire($ws, 'reseau_enrichissements', ['id' => $id]);
        expect([$l->statut, $l->charge, $l->candidats])->toBe(['opposee', '{}', '[]']);
    }
});

it('personne entrée dans le CRM APRÈS la réception (inconnue des candidats), puis refusée : reconnue à la décision', function (string $moyen): void {
    foreach (AP4_DECISIONS as $decision) {
        $ws = ap4Espace();
        $base = $decision === 'créer' ? null : ap4Fiche($ws, ['city' => null]);
        $enr = ap4Recevoir($ws);
        $c = ap4Connue($ws, $moyen);
        ap4Refuser($ws, 'opposée', $c, false);
        ap4ExigerOpposee($ws, $enr, ap4Choix($decision, $c, $base));
        DB::table('opt_out')->delete();
    }
})->with(['même e-mail', 'même numéro']);

it('personne reconnue à la réception (même e-mail), puis supprimée pour de bon avant la décision : jamais recréée', function (): void {
    foreach (AP4_DECISIONS as $decision) {
        $ws = ap4Espace();
        $c = ap4Connue($ws, 'même e-mail');
        $base = $decision === 'créer' ? null : ap4Fiche($ws, ['city' => null]);
        $enr = ap4Recevoir($ws);
        ap4Refuser($ws, 'retirée', $c, true);
        ap4ExigerOpposee($ws, $enr, ap4Choix($decision, $c, $base));
    }
});

it('« créer une autre fiche » : refusé, sans rien fermer, si une entreprise candidate est à la corbeille, ou refuse elle-même toute prospection', function (Closure $preparer): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, $preparer($ws) + ['denomination' => 'Exemple SAS', 'postcode' => '75000', 'city' => 'Paris']);
    $enr = ap4Recevoir($ws, [], ['siren' => null]);
    expect(ap4Motif($ws, $enr, ['creer_nouvelle' => true]))->toBe(EnrichissementRefuse::CREATION_INTERDITE)
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_arbitrer')
        ->and(WorkspaceContext::run($ws, fn (): array => DB::table('companies')->pluck('id')->all()))->toBe([$id]);
})->with([
    'corbeille' => [fn (string $ws): array => ['siren' => null, 'foreign_id' => 'ancre-test-3', 'deleted_at' => now()]],
    'organisation opposée' => [function (string $ws): array {
        WorkspaceContext::run($ws, fn () => app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', '732829320', 'test', 'test'));

        return ['siren' => '732829320'];
    }],
]);

it('« créer une autre fiche » : une personne de même nom retirée à la main (corbeille) d\'une entreprise probable n\'est pas recréée', function (): void {
    $ws = ap4Espace();
    $c = ap4Connue($ws, 'nom, entreprise probable');
    $enr = ap4Recevoir($ws);
    WorkspaceContext::run($ws, fn () => DB::table('contacts')->where('id', $c['contact'])->update(['deleted_at' => now()]));
    expect(ap4Motif($ws, $enr, ['creer_nouvelle' => true]))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT)
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_arbitrer')
        ->and(ap4Lire($ws, 'contacts', ['email' => 'jeanne@exemple.test']))->toBeNull();
});

it('refuse un SIREN qui n\'est pas celui du SIRET de la fiche ; l\'accepte s\'il lui correspond', function (string $siret, string $motif, ?string $siren): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['siren' => null, 'siret' => $siret, 'foreign_id' => 'ancre-test-2', 'city' => null]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id, 'meme_domaine'), 'action_proposee' => 'mettre_a_jour'], null);
    expect(ap4Motif($ws, $enr))->toBe($motif);
    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    expect($f->siren)->toBe($siren)->and($f->siret)->toBe($siret)->and($f->city)->toBe($siren === null ? null : 'Paris');
})->with([
    'autre SIREN' => ['98765432100017', EnrichissementRefuse::CONFLIT_IDENTIFIANT, null],
    'même SIREN' => ['12345678200010', 'aucun', '123456782'],
]);

it('créer une entreprise sans SIREN ni SIRET : refus explicite avant toute écriture, la ligne reste en file ; la rattacher reste possible', function (): void {
    $ws = ap4Espace();
    $enr = ap4Recevoir($ws, [], ['siren' => null]);
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::SIREN_REQUIS)
        ->and(ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('a_valider')
        ->and(WorkspaceContext::run($ws, fn (): int => DB::table('companies')->count() + DB::table('contacts')->count() + DB::table('reseau_enrichissements_journal')->count()))->toBe(0);

    // Le SIRET seul suffit, et une fiche déjà connue n'a pas besoin d'un SIREN transmis.
    ap4Appliquer($ws, ap4Recevoir($ws, [], ['siren' => null, 'siret' => '12345678200010']));
    expect(ap4Lire($ws, 'companies', ['siren' => '123456782'])->siret)->toBe('12345678200010');
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['postcode' => '75000', 'city' => 'Paris']);
    ap4Appliquer($ws, ap4Recevoir($ws, [], ['siren' => null]), ['entreprise_id' => $id]);
    expect((int) ap4Lire($ws, 'contacts', ['workspace_id' => $ws, 'email' => 'jeanne@exemple.test'])->company_id)->toBe($id);
});

// ── LE TABLEAU DU CARNET : nombre de transmissions × statut des précédentes × moment du refus × voie × coordonnée visée. ──
// Chaque transmission donne une AUTRE adresse, un AUTRE numéro et un AUTRE employeur : seul le carnet relie la personne à ses anciennes coordonnées.

const AP4_STATUTS = ['a_valider', 'a_arbitrer', 'remplacee', 'refusee', 'annulee', 'validee', 'opposee'];
const AP4_VOIES = ['adresse', 'téléphone', 'effacement', 'ne pas appeler'];
const AP4_EMPLOYEURS = [['123456782', 'Exemple SAS', '75000', 'Paris'], ['732829320', 'Modele Industrie', '13000', 'Marseille'], ['552100554', 'Fictive Conseil', '59000', 'Lille']];

/** @return array{email: string, telephone: string} */
function ap4Coordonnees(int $n): array
{
    return ['email' => "adresse{$n}@exemple.test", 'telephone' => '060000000' . $n];
}

/** La n-ième transmission du carnet, par la vraie réception. */
function ap4Transmettre(string $ws, int $n, bool $memeEmployeur = false): int
{
    [$siren, $nom, $cp, $ville] = AP4_EMPLOYEURS[$memeEmployeur ? 0 : $n - 1];

    return ap4Recevoir($ws, ap4Coordonnees($n), ['siren' => $siren, 'denomination' => $nom, 'code_postal' => $cp, 'ville' => $ville], AP4_CARNET, 1768903200000 + $n);
}

/** Mène une transmission à l'état voulu, par la vraie décision quand elle existe. Une ligne déjà opposée le reste. */
function ap4Mener(string $ws, int $enr, string $statut): void
{
    if (ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut === 'opposee') {
        return;
    }
    if (in_array($statut, ['validee', 'annulee'], true)) {
        if (ap4Motif($ws, $enr) === EnrichissementRefuse::OPPOSEE || $statut === 'validee') {
            return;
        }
        $l = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
        WorkspaceContext::run($ws, function () use ($l): void { // « Annuler ce lot » (MC-05) : les fiches créées vont à la corbeille
            DB::table('contacts')->where('id', $l->cible_contact_id)->update(['deleted_at' => now()]);
            DB::table('companies')->where('id', $l->cible_entreprise_id)->update(['deleted_at' => now()]);
        });
    }
    if ($statut === 'opposee') {
        WorkspaceContext::run($ws, fn () => app(ReseauEnrichissementIngest::class)->ecarterCarnet($ws, AP4_CARNET));
    } elseif ($statut !== 'remplacee') { // `remplacee` : la réception suivante s'en charge
        WorkspaceContext::run($ws, fn () => DB::table('reseau_enrichissements')->where('id', $enr)
            ->update(['statut' => $statut] + ($statut === 'refusee' ? ['decidee_par' => (string) Str::uuid(), 'decidee_le' => now()] : [])));
    }
}

/** La personne refuse, par une seule voie et une seule de ses coordonnées. */
function ap4RefuserPar(string $ws, string $voie, int $n): void
{
    $c = ap4Coordonnees($n);
    if ($voie === 'adresse') {
        DB::table('opt_out')->insert(['email_hash' => hash('sha256', $c['email']), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    } elseif ($voie === 'téléphone') {
        DB::table('opt_out')->insert(['phone' => $c['telephone'], 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    } else {
        // Le refus est noté sur la fiche qui porte cette adresse : celle née du carnet, sinon une fiche d'une autre source, sous un autre nom.
        $fiche = WorkspaceContext::run($ws, fn () => DB::table('contacts')->where('workspace_id', $ws)->where('email', $c['email'])->value('id'));
        $fiche ??= ap4Contact($ws, ap4Ailleurs($ws), ['first_name' => 'Autre', 'last_name' => 'Nom', 'email' => $c['email'], 'person_key' => CleDePersonne::pour($c['email'])]);
        $marquees = WorkspaceContext::run($ws, fn (): int => $voie === 'effacement' ? MiseAEcart::contacts([(int) $fiche], MiseAEcart::MOTIF_EFFACEMENT) : (int) EcartTelephone::marquerFiche($ws, (int) $fiche));
        if ($marquees === 0) { // fiche déjà à la corbeille (lot annulé) : l'effacement ne la marque pas, seule l'adresse inscrite dans tous les cas en garde trace
            expect($voie)->toBe('effacement');
            ap4RefuserPar($ws, 'adresse', $n);
        }
    }
}

/**
 * Joue le carnet entier et rend la dernière transmission, à décider.
 *
 * @param  list<string>  $statuts  des transmissions précédentes
 * @param  ?int  $moment  nombre de transmissions déjà reçues quand arrive `$geste`
 */
function ap4Carnet(string $ws, array $statuts, ?int $moment = null, ?Closure $geste = null, bool $memeEmployeur = false): int
{
    $enr = 0;
    $lignes = [];
    foreach ([...$statuts, null] as $i => $statut) {
        if ($moment === $i && $geste !== null) {
            $geste();
        }
        $enr = $lignes[] = ap4Transmettre($ws, $i + 1, $memeEmployeur);
        if ($statut !== null) {
            ap4Mener($ws, $enr, $statut);
        }
    }
    // La réception suivante a remplacé celles qui attendaient : le tableau veut aussi les voir encore en attente.
    foreach ($statuts as $i => $statut) {
        if (in_array($statut, ['a_valider', 'a_arbitrer'], true)) {
            ap4Mener($ws, $lignes[$i], $statut);
        }
    }
    if ($moment === count($statuts) + 1 && $geste !== null) {
        $geste();
    }

    return $enr;
}

/** @return list<list<string>> tous les enchaînements de statuts des transmissions précédentes */
function ap4Enchainements(int $precedentes, array $statuts): array
{
    return $precedentes === 0 ? [[]] : array_merge([], ...array_map(static fn (array $debut): array => array_map(static fn (string $s): array => [...$debut, $s], $statuts), ap4Enchainements($precedentes - 1, $statuts)));
}

it('TABLEAU DU CARNET : opposée par une ancienne ou la nouvelle coordonnée, la personne n\'est jamais créée ni enrichie', function (int $transmissions, string $voie): void {
    $photo = fn (string $ws): string => WorkspaceContext::run($ws, fn (): string => json_encode(array_map(static fn (string $t): array => DB::table($t)->where('workspace_id', $ws)->orderBy('id')->get()->all(), ['companies', 'contacts', 'contacts_provenances_tiers', 'reseau_enrichissements_journal', 'propositions_champs'])));
    $fautes = [];
    $cas = 0;
    foreach (ap4Enchainements($transmissions - 1, AP4_STATUTS) as $statuts) {
        foreach (range(0, $transmissions) as $moment) {
            foreach (array_unique([1, $transmissions]) as $visee) {
                // Trois transmissions : chaque case (statuts × moment × coordonnée) est jouée par une voie, à tour de rôle.
                $tour = array_search($statuts[0] ?? '', AP4_STATUTS, true) + array_search($statuts[1] ?? '', AP4_STATUTS, true) + $moment + $visee;
                if ($transmissions === 3 && AP4_VOIES[$tour % 4] !== $voie) {
                    continue;
                }
                foreach ($transmissions === 3 ? [false] : [false, true] as $memeEmployeur) {
                    $ws = ap4Espace();
                    $enr = ap4Carnet($ws, $statuts, $moment, fn () => ap4RefuserPar($ws, $voie, $visee), $memeEmployeur);
                    $avant = $photo($ws);
                    $enFile = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
                    // Un effacement seul ferme sans vider (décision du 24/12/2026) ; une adresse inscrite aux oppositions, elle, vide.
                    $garde = $voie === 'effacement' && $enFile->statut !== 'opposee' && ! DB::table('opt_out')->exists();
                    $attendu = ['opposee', $garde ? $enFile->charge : '{}', $garde ? $enFile->candidats : '[]'];
                    $motif = ap4Motif($ws, $enr);
                    $l = ap4Lire($ws, 'reseau_enrichissements', ['id' => $enr]);
                    if (! in_array($motif, [EnrichissementRefuse::OPPOSEE, EnrichissementRefuse::DEJA_DECIDEE], true) || [$l->statut, $l->charge, $l->candidats] !== $attendu || $photo($ws) !== $avant) {
                        $fautes[] = implode(' > ', [...$statuts, "refus après {$moment}", "coordonnée {$visee}", $memeEmployeur ? 'même employeur' : 'autre employeur', $motif, $l->statut]);
                    }
                    $cas++;
                    DB::table('opt_out')->delete(); // liste globale : l'espace suivant repart de zéro
                }
            }
        }
    }
    expect($fautes)->toBe([])->and($cas)->toBeGreaterThanOrEqual([1 => 4, 2 => 84, 3 => 90][$transmissions]);
})->with([1, 2, 3])->with(AP4_VOIES);

it('TABLEAU DU CARNET, témoin : sans refus, avec une homonyme refusée ailleurs, ou un autre carnet opposé, la personne est créée', function (int $transmissions, string $temoin): void {
    $fautes = [];
    foreach (ap4Enchainements($transmissions - 1, array_values(array_diff(AP4_STATUTS, ['opposee']))) as $statuts) {
        foreach ($temoin === 'sans refus' ? [null] : [0, $transmissions] as $moment) {
            $ws = ap4Espace();
            $enr = ap4Carnet($ws, $statuts, $moment, function () use ($ws, $temoin): void {
                if ($temoin === 'homonyme') {
                    $c = ['contact' => ap4Contact($ws, ap4Ailleurs($ws), ['email' => 'ancienne@exemple.test', 'phone' => '0699999999'])];
                    ap4Refuser($ws, 'opposée', $c, false);
                    ap4Refuser($ws, 'ne pas appeler', $c, false);
                } else {
                    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'autre@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
                    $autre = ap4Recevoir($ws, ['email' => 'autre@exemple.test', 'telephone' => '0611111111'], ['siren' => '542065479', 'denomination' => 'Autre Maison', 'code_postal' => '33000', 'ville' => 'Bordeaux'], 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c2');
                    expect(ap4Lire($ws, 'reseau_enrichissements', ['id' => $autre])->statut)->toBe('opposee');
                }
            });
            $motif = ap4Motif($ws, $enr);
            if ($motif !== 'aucun' || ap4Lire($ws, 'contacts', ['workspace_id' => $ws, 'email' => ap4Coordonnees($transmissions)['email']]) === null) {
                $fautes[] = implode(' > ', [...$statuts, 'geste après ' . ($moment ?? '-'), $motif]);
            }
            DB::table('opt_out')->delete();
        }
    }
    expect($fautes)->toBe([]);
})->with([1, 2, 3])->with(['sans refus', 'homonyme', 'autre carnet']);

it('carnet : la personne est aussi reconnue par ce que ses autres transmissions avaient trouvé, ou par le registre des retraits', function (Closure $preparer): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['siren' => null, 'foreign_id' => 'ancre-test-1', 'country_code' => 'FR', 'postcode' => '75000', 'city' => 'Paris']);
    $contact = ap4Contact($ws, $id, ['email' => 'ancienne@exemple.test', 'phone' => '0699999999']);
    ap4Transmettre($ws, 1); // même nom, entreprise probable : la seconde transmission, chez un autre employeur, ne la voit plus
    WorkspaceContext::run($ws, fn () => $preparer($ws, ['contact' => $contact]));
    ap4ExigerOpposee($ws, ap4Transmettre($ws, 2));
})->with([
    'opposée par une troisième adresse' => [fn (string $ws, array $c) => ap4Refuser($ws, 'opposée', $c, false)],
    'ne pas appeler' => [fn (string $ws, array $c) => ap4Refuser($ws, 'ne pas appeler', $c, false)],
    'retirée pour de bon' => [fn (string $ws, array $c) => ap4Refuser($ws, 'retirée', $c, true)],
]);

it('carnet : fiche née d\'un lot annulé, puis effacée à la demande de la personne sous une adresse corrigée entre-temps : jamais recréée', function (): void {
    $ws = ap4Espace();
    $enr = ap4Carnet($ws, ['annulee'], 1, fn () => WorkspaceContext::run($ws, function (): void {
        $fiche = (int) DB::table('contacts')->value('id');
        DB::table('contacts')->where('id', $fiche)->update(['email' => 'corrigee@exemple.test', 'phone' => null, 'person_key' => null, 'metadata' => json_encode(['motif' => MiseAEcart::MOTIF_EFFACEMENT])]);
    }));
    expect(ap4Motif($ws, $enr))->toBe(EnrichissementRefuse::OPPOSEE)
        ->and(ap4Lire($ws, 'contacts', ['email' => ap4Coordonnees(2)['email']]))->toBeNull();
});

it('carnet : une transmission sans personne, ou l\'ancien numéro d\'un standard partagé', function (): void {
    // L'entreprise seule, après le refus de la personne du même carnet : tout le carnet est fermé.
    $ws = ap4Espace();
    ap4Transmettre($ws, 1);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', ap4Coordonnees(1)['email']), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    ap4ExigerOpposee($ws, ap4File($ws, [], null));
    DB::table('opt_out')->delete();

    // Un collègue d'un autre nom partageait l'ancien numéro : son refus d'adresse ne vaut que pour lui.
    $ws = ap4Espace();
    $collegue = ap4Contact($ws, ap4Ailleurs($ws), ['first_name' => 'Paul', 'last_name' => 'Autre', 'email' => 'ancienne@exemple.test', 'phone' => ap4Coordonnees(1)['telephone']]);
    ap4Refuser($ws, 'opposée', ['contact' => $collegue], false);
    expect(ap4Motif($ws, ap4Carnet($ws, ['refusee'])))->toBe('aucun');
});

it('joignabilité : le site d’un apporteur, écrit sur une fiche connue, demande un seul recalcul ; site déjà là ou validation annulée, aucun', function (?string $connu, bool $annulee, bool $attendu): void {
    Queue::fake([RecalculerJoignabiliteJob::class]);
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['website' => $connu]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);

    DB::beginTransaction();
    ap4Appliquer($ws, $enr);
    $site = ap4Lire($ws, 'companies', ['id' => $id])->website;
    Queue::assertNotPushed(RecalculerJoignabiliteJob::class);
    $annulee ? DB::rollBack() : DB::commit();

    expect($site)->toBe($connu ?? 'https://exemple.test')
        ->and(Queue::pushed(RecalculerJoignabiliteJob::class)->map(static fn (RecalculerJoignabiliteJob $j): array => [$j->espaceCible, $j->genre, $j->valeurs])->all())
        ->toBe($attendu ? [[$ws, 'fiches', [(string) $id]]] : []);
})->with([
    'site écrit' => [null, false, true],
    'site déjà là' => ['https://zz-connu.test', false, false],
    'validation annulée' => [null, true, false],
]);

it('site vidé, fiche encore marquée devinée : le site de l’apporteur devient une proposition ; acceptée, la personne reste en quarantaine', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['website' => null, 'website_method' => 'guess']);
    ap4Contact($ws, $id, ['last_name' => 'Ancienne', 'email' => 'ancienne@zz-ancien.test', 'discovery_source' => 'mentions-legales']);
    $quarantaine = fn (): int => WorkspaceContext::run($ws, fn (): int => DB::table('contacts')->join('companies', 'companies.id', '=', 'contacts.company_id')
        ->where('companies.id', $id)->whereNull('contacts.deleted_at')->whereRaw(QuarantaineSite::personneSql('contacts', 'companies'))->count());
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);
    $ligne = WorkspaceContext::run($ws, fn (): array => app(SituationEnrichissement::class)->detail($ws, $enr));

    $lot = ap4Appliquer($ws, $enr);

    $p = array_values(array_filter(ap4Propositions($ws), static fn (stdClass $p): bool => $p->champ === 'website'));
    expect(ap4Lire($ws, 'companies', ['id' => $id])->website)->toBeNull()->and($p)->toHaveCount(1)
        ->and($p[0]->valeur_proposee)->toBe('https://exemple.test')->and($p[0]->statut)->toBe('en_attente')->and($p[0]->origine)->toBe('apporteur')
        ->and(WorkspaceContext::run($ws, fn (): bool => DB::table('reseau_enrichissements_journal')->where('lot_id', $lot)->where('champ', 'website')->exists()))->toBeTrue()
        ->and(json_encode($ligne))->toContain('"champ":"entreprise.site_web","avant":null,"origine_avant":null,"transmis":"https:\\/\\/exemple.test","apres":null,"effet":"laisse"')
        ->and($quarantaine())->toBe(1);

    $par = User::create(['id' => (string) Str::uuid(), 'email' => 'zz@example.test', 'name' => 'ZZ', 'password_hash' => 'x', 'current_workspace_id' => $ws]);
    WorkspaceContext::run($ws, fn () => app(Propositions::class)->accepter($ws, (int) $p[0]->id, $par, Propositions::empreinte(Propositions::ENTREPRISE, DB::table('companies')->where('id', $id)->first(), 'website')));
    expect(ap4Lire($ws, 'companies', ['id' => $id])->website)->toBe('https://exemple.test')->and($quarantaine())->toBe(1);
});
