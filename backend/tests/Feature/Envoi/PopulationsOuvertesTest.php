<?php

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\DestinataireReseau;
use App\Envoi\Campagnes\LotApporteurs;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\PopulationsDemandees;
use App\Envoi\Campagnes\SelectionApporteurs;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-36 — populations ouvertes (D6, K-quater) : « tous les contacts », « un segment », « tous les apporteurs », « tout le monde ».
 * Chaque destinataire part par SON flux et garde ses exclusions ; les prospects apporteurs collectés restent exclus (D9).
 * LECTURE SEULE, aucun envoi. Données fictives (*.example.test).
 */
uses(TestCase::class, RefreshDatabase::class);

function poEspace(string $slug = 'po'): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Po', 'slug' => $slug . '-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function poFiche(string $ws, string $email, ?string $siren = null): int
{
    static $n = 0;
    $n++;
    $co = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => $siren ?? '55555555' . $n % 10, 'denomination' => 'Société fictive ' . $n]);

    return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $n, 'email' => $email]);
}

function poLotTous(string $ws, ?Closure $lecteur = null): LotDestinataires
{
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous les contacts'], [], 1, [], 'le responsable');

    return (new SelectionDestinataires($lecteur))->lot($ws, $campagne, 'entreprises');
}

/** @return list<int> */
function poContacts(LotDestinataires $l): array
{
    $ids = array_map(static fn (Destinataire $d): int => $d->contactId, $l->destinataires);
    sort($ids);

    return $ids;
}

function poTousPasOpposes(): Closure
{
    return static fn (string $ws, array $lignes): array => array_map(static fn (array $l): array => ['opposee' => false, 'motifs' => []], $lignes);
}

test('V2-36 « tous les contacts » : toutes les fiches de l\'espace, jamais celles d\'un autre espace', function () {
    $ws = poEspace();
    $autre = poEspace();
    $a = poFiche($ws, 'a@po1.example.test');
    $b = poFiche($ws, 'b@po2.example.test');
    poFiche($autre, 'x@po3.example.test');

    $lot = poLotTous($ws, poTousPasOpposes());

    expect(poContacts($lot))->toBe([$a, $b])->and($lot->compteurs['membres'])->toBe(2)->and($lot->destinataires[0]->population)->toBe('entreprises');
});

test('V2-36 « tous les contacts » garde l\'opposition : STOP prospection et opposition du lecteur', function () {
    $ws = poEspace();
    $libre = poFiche($ws, 'libre@po4.example.test');
    $stop = poFiche($ws, 'stop@po5.example.test');
    $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte('stop@po5.example.test'), 'portee' => 'business']);
    DB::table('envoi_oppositions')->insert(['workspace_id' => $ws, 'lien_id' => $lien, 'empreinte_adresse' => ListeSuppression::empreinte('stop@po5.example.test'), 'canal' => 'one_click']);

    $lot = poLotTous($ws);

    expect(poContacts($lot))->toBe([$libre])->and($lot->compteurs['opposition'])->toBe(1)->and(in_array($stop, poContacts($lot), true))->toBeFalse();
});

test('V2-36 « tous les contacts » : opposition absente de la réponse du lecteur = opposée (fermé)', function () {
    $ws = poEspace();
    poFiche($ws, 'a@po6.example.test');

    $lot = poLotTous($ws, static fn (string $w, array $l): array => []);

    expect($lot->destinataires)->toBe([])->and($lot->compteurs['opposition'])->toBe(1);
});

test('V2-36 « tous les contacts » garde « ne pas démarcher » (entreprise)', function () {
    $ws = poEspace();
    $libre = poFiche($ws, 'a@po7.example.test', '111111118');
    poFiche($ws, 'b@po8.example.test', '222222226');
    NePasDemarcher::recevoir($ws, [['siren' => '222222226', 'siret' => null, 'fin_le' => null]]);

    $lot = poLotTous($ws, poTousPasOpposes());

    expect(poContacts($lot))->toBe([$libre])->and($lot->compteurs['ne_pas_demarcher'])->toBe(1);
});

test('V2-36 « tous les contacts » garde la demande RGPD en cours et le déjà-inscrit', function () {
    $ws = poEspace();
    $libre = poFiche($ws, 'a@po9.example.test');
    poFiche($ws, 'rgpd@po10.example.test');
    $inscrit = poFiche($ws, 'seq@po11.example.test');
    DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'rgpd@po10.example.test']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);
    $co = (int) DB::table('contacts')->where('id', $inscrit)->value('company_id');
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $inscrit, 'entreprise_id' => $co,
        'empreinte_adresse' => ListeSuppression::empreinte('seq@po11.example.test'), 'statut' => 'active', 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);

    $lot = poLotTous($ws, poTousPasOpposes());

    expect(poContacts($lot))->toBe([$libre])->and($lot->compteurs['rgpd_en_cours'])->toBe(1)->and($lot->compteurs['deja_en_sequence'])->toBe(1);
});

test('V2-36 les prospects apporteurs collectés (D9) ne sont jamais dans « tous les contacts »', function () {
    $ws = poEspace();
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/b', 'moteur' => 'http', 'nom' => 'Prospect fictif']);
    $contact = poFiche($ws, 'a@po12.example.test');

    $lot = poLotTous($ws, poTousPasOpposes());

    expect(poContacts($lot))->toBe([$contact])->and($lot->compteurs['membres'])->toBe(1);
});

test('V2-36 « tous les contacts » : curseur, et type inconnu toujours refusé', function () {
    $ws = poEspace();
    poFiche($ws, 'a@po13.example.test');
    poFiche($ws, 'b@po14.example.test');
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'tous', 'reference' => 'tous', 'libelle' => 'Tous'], [], 1, [], 'le responsable');

    $page = (new SelectionDestinataires(poTousPasOpposes()))->lot($ws, $campagne, 'entreprises', 0, 1);

    expect($page->curseurSuivant)->not->toBeNull()->and(count($page->destinataires))->toBe(1);
    expect(fn () => (new SelectionDestinataires)->lot($ws, $campagne, 'personnes'))->toThrow(SelectionRefusee::class);
});

/* ---- Apporteurs (flux reseau, Q2) ---- */

function poReseau(): string
{
    return poEspace('reseau');
}

function poApporteur(string $reseau, array $plus = []): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($reseau);
    DB::table('reseau_apporteurs')->insert($plus + ['id' => $id, 'workspace_id' => $reseau, 'reference_externe' => 'ref-' . substr($id, 0, 12), 'type' => 'particulier',
        'statut' => 'actif', 'contrat_signe_le' => now()->subMonth()->toDateString()]);

    return $id;
}

function poSourceAdresses(array $parId): Closure
{
    return static fn (array $ids): array => array_intersect_key($parId, array_flip($ids));
}

function poLotApporteurs(string $reseau, array $adresses, ?Closure $lecteur = null): LotApporteurs
{
    return (new SelectionApporteurs(poSourceAdresses($adresses), $lecteur ?? poTousPasOpposes()))->lot($reseau);
}

test('V2-36 « tous les apporteurs » : seulement ceux AU CONTRAT (actif, signé, non échu)', function () {
    $r = poReseau();
    $ok = poApporteur($r);
    $sansFin = poApporteur($r, ['contrat_fin_le' => now()->addMonth()->toDateString()]);
    $attente = poApporteur($r, ['statut' => 'en_attente']);
    $suspendu = poApporteur($r, ['statut' => 'suspendu']);
    $termine = poApporteur($r, ['statut' => 'termine']);
    $echu = poApporteur($r, ['contrat_fin_le' => now()->subDay()->toDateString()]);
    $futur = poApporteur($r, ['contrat_signe_le' => now()->addDay()->toDateString()]);
    $nonSigne = poApporteur($r, ['contrat_signe_le' => null]);
    $adresses = [];
    foreach ([$ok, $sansFin, $attente, $suspendu, $termine, $echu, $futur, $nonSigne] as $i => $id) {
        $adresses[$id] = "app{$i}@po-r.example.test";
    }

    $lot = poLotApporteurs($r, $adresses);

    $ids = array_map(static fn (DestinataireReseau $d): string => $d->apporteurId, $lot->destinataires);
    sort($ids);
    $attendu = [$ok, $sansFin];
    sort($attendu);
    expect($ids)->toBe($attendu)->and($lot->compteurs['hors_contrat'])->toBe(6)->and($lot->compteurs['membres'])->toBe(8)->and($lot->destinataires[0]->population)->toBe('reseau');
});

test('V2-36 « tous les apporteurs » garde l\'opposition, dont le STOP de la lettre réseau (portée reseau)', function () {
    $r = poReseau();
    $libre = poApporteur($r);
    $stop = poApporteur($r);
    DB::table('opt_out')->insert(['scope' => 'reseau', 'source' => 'site', 'email_hash' => ListeSuppression::empreinte('stop@po-r2.example.test'), 'reason' => 'user_request']);

    $lot = poLotApporteurs($r, [$libre => 'libre@po-r2.example.test', $stop => 'stop@po-r2.example.test'], null);
    $reel = (new SelectionApporteurs(poSourceAdresses([$libre => 'libre@po-r2.example.test', $stop => 'stop@po-r2.example.test'])))->lot($r);

    expect(count($lot->destinataires))->toBe(2) // lecteur de test permissif
        ->and(array_map(static fn ($d) => $d->apporteurId, $reel->destinataires))->toBe([$libre])
        ->and($reel->compteurs['opposition'])->toBe(1);
});

test('V2-36 « tous les apporteurs » : lecteur muet = opposé (fermé) ; RGPD en cours et déjà-inscrit exclus', function () {
    $r = poReseau();
    $a = poApporteur($r);
    $b = poApporteur($r);
    $c = poApporteur($r);
    $muet = poLotApporteurs($r, [$a => 'a@po-r3.example.test'], static fn (string $w, array $l): array => []);
    expect($muet->destinataires)->toBe([])->and($muet->compteurs['opposition'])->toBe(1);

    DB::table('rgpd_requests')->insert(['workspace_id' => $r, 'type' => 'opposition', 'status' => 'processing', 'subject_email' => 'b@po-r3.example.test']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $r, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $r, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $c, 'contact_id' => null, 'entreprise_id' => null,
        'empreinte_adresse' => ListeSuppression::empreinte('c@po-r3.example.test'), 'statut' => 'active', 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);

    $lot = poLotApporteurs($r, [$a => 'a@po-r3.example.test', $b => 'b@po-r3.example.test', $c => 'c@po-r3.example.test']);

    expect(array_map(static fn ($d) => $d->apporteurId, $lot->destinataires))->toBe([$a])
        ->and($lot->compteurs['rgpd_en_cours'])->toBe(1)->and($lot->compteurs['deja_en_sequence'])->toBe(1);
});

test('V2-36 « tous les apporteurs » : sans source d\'adresses, refus fermé ; adresse manquante ou doublon comptés', function () {
    $r = poReseau();
    $a = poApporteur($r);
    $b = poApporteur($r);
    $c = poApporteur($r);
    expect(fn () => (new SelectionApporteurs)->lot($r))->toThrow(SelectionRefusee::class, 'Aucune source');

    $lot = poLotApporteurs($r, [$a => 'meme@po-r4.example.test', $b => ' MEME@po-r4.example.test']); // $c : aucune adresse

    expect(count($lot->destinataires))->toBe(1)->and($lot->compteurs['doublon'])->toBe(1)->and($lot->compteurs['sans_adresse'])->toBe(1)
        ->and($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + array_sum(array_intersect_key($lot->compteurs, array_flip(SelectionApporteurs::MOTIFS))));
});

test('V2-36 les prospects apporteurs collectés ne reçoivent pas la lettre du réseau (D9)', function () {
    $r = poReseau();
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $r, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $r, 'site_id' => $site, 'url' => 'https://exemple.test/p/1', 'moteur' => 'http']);
    $a = poApporteur($r);

    $lot = poLotApporteurs($r, [$a => 'a@po-r5.example.test']);

    expect($lot->compteurs['membres'])->toBe(1)->and(count($lot->destinataires))->toBe(1);
});

/* ---- Flux et « tout le monde » ---- */

test('V2-36 chaque population a SON flux ; inconnue = refus', function () {
    expect(PopulationsDemandees::flux('tous_les_contacts'))->toBe(['prospection'])
        ->and(PopulationsDemandees::flux('segment'))->toBe(['prospection'])
        ->and(PopulationsDemandees::flux('tous_les_apporteurs'))->toBe(['reseau'])
        ->and(PopulationsDemandees::flux('tout_le_monde'))->toBe(['prospection', 'reseau']);
    expect(fn () => PopulationsDemandees::flux('prospects_apporteurs'))->toThrow(SelectionRefusee::class);
});

test('V2-36 « tout le monde » : une adresse d\'apporteur ne reçoit que la lettre réseau, comptée en doublon côté prospection', function () {
    $ws = poEspace();
    $r = poReseau();
    $contactSeul = poFiche($ws, 'seul@po-r6.example.test');
    poFiche($ws, 'apporteur@po-r6.example.test');
    $a = poApporteur($r);

    $prospection = poLotTous($ws, poTousPasOpposes());
    $reseau = poLotApporteurs($r, [$a => 'Apporteur@po-r6.example.test']);
    $net = PopulationsDemandees::sansDoublonInterFlux($prospection, $reseau);

    expect(poContacts($net))->toBe([$contactSeul])->and($net->compteurs['doublon'])->toBe(1)->and($net->compteurs['retenus'])->toBe(1)
        ->and(count($reseau->destinataires))->toBe(1);
});

/* ---- Correctifs de relecture (#952) ---- */

test('V2-36 « tous les apporteurs » SANS contexte d\'espace (job, commande) : RGPD en cours et déjà-inscrit excluent, sous RLS réelle', function () {
    $r = poReseau();
    $libre = poApporteur($r);
    $rgpd = poApporteur($r);
    $inscrit = poApporteur($r);
    DB::table('rgpd_requests')->insert(['workspace_id' => $r, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'rgpd@po-r6.example.test']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $r, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $r, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $inscrit, 'contact_id' => null, 'entreprise_id' => null,
        'empreinte_adresse' => ListeSuppression::empreinte('ins@po-r6.example.test'), 'statut' => 'active', 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);

    DB::statement('SET LOCAL ROLE axion_app'); // rôle non-propriétaire : ENABLE + FORCE ROW LEVEL SECURITY s'appliquent
    WorkspaceContext::clear(); // l'appelant (job, commande) n'a posé aucun contexte
    try {
        $lot = poLotApporteurs($r, [$libre => 'libre@po-r6.example.test', $rgpd => 'rgpd@po-r6.example.test', $inscrit => 'ins@po-r6.example.test']);
    } finally {
        DB::statement('RESET ROLE');
    }

    expect(array_map(static fn ($d) => $d->apporteurId, $lot->destinataires))->toBe([$libre])
        ->and($lot->compteurs['rgpd_en_cours'])->toBe(1)->and($lot->compteurs['deja_en_sequence'])->toBe(1)
        ->and(WorkspaceContext::current())->toBeNull(); // le contexte de l'appelant est restauré
});

test('V2-36 le contrat OpenAPI et les types front connaissent la cible « tous »', function () {
    $yaml = (string) file_get_contents(base_path('openapi/envoi/commun.yaml'));
    expect($yaml)->toMatch('/enum: \[liste, audience, etiquette, carnet, tous\]/');
    foreach (['commun', 'campagnes', 'creation'] as $f) {
        expect((string) file_get_contents(base_path("../frontend/src/features/envoi/api/{$f}.d.ts")))->toContain('TypeCible: "liste" | "audience" | "etiquette" | "carnet" | "tous";');
    }
});
