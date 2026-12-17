<?php

/**
 * MC-04 — application d'un contact transmis par un apporteur après décision humaine (plan 14 §5). Données fictives.
 * Création · remplissage des champs vides · conflit coché / non coché · `declared` jamais remplacé · arbitrage requis ·
 * opposition relue (charge vidée, rien d'écrit) · corbeille jamais restaurée · identifiant en conflit (rien d'écrit).
 */

use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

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
        'entreprise' => ['siren' => '123456789', 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => 'https://exemple.test', 'est_media' => false],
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
        'workspace_id' => $ws, 'siren' => '123456789', 'denomination' => 'Exemple SAS', 'discovery_source' => 'test', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}',
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
    ]));
}

function ap4Candidat(int $id, string $motif = 'meme_siren'): string
{
    return json_encode([['entite' => 'entreprise', 'id' => $id, 'motif' => $motif, 'score' => 1.0, 'a_la_corbeille' => false]]);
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

    $f = ap4Lire($ws, 'companies', ['siren' => '123456789']);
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

it('remplit un champ vide, garde une valeur différente non cochée, remplace si cochée, jamais un champ déclaré', function (): void {
    $ws = ap4Espace();
    $id = ap4Fiche($ws, ['denomination' => 'Ancien Nom', 'city' => null, 'postcode' => '69000', 'field_origins' => json_encode(['postcode' => 'declared'])]);
    $enr = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);
    ap4Appliquer($ws, $enr);
    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    expect($f->city)->toBe('Paris')->and($f->denomination)->toBe('Ancien Nom')->and($f->postcode)->toBe('69000');

    $enr2 = ap4File($ws, ['candidats' => ap4Candidat($id), 'action_proposee' => 'mettre_a_jour'], null);
    $lot = ap4Appliquer($ws, $enr2, ['conflits' => ['denomination', 'postcode']]);
    $f = ap4Lire($ws, 'companies', ['id' => $id]);
    expect($f->denomination)->toBe('Exemple SAS')->and($f->postcode)->toBe('69000'); // `declared` : conservé même coché
    $j = WorkspaceContext::run($ws, fn () => DB::table('reseau_enrichissements_journal')->where('lot_id', $lot)->where('champ', 'denomination')->first());
    expect($j->geste)->toBe('champ_remplace')->and($j->valeur_avant)->toBe('Ancien Nom')->and($j->valeur_apres)->toBe('Exemple SAS');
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
        ->and(ap4Lire($ws, 'companies', ['siren' => '123456789']))->toBeNull()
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
