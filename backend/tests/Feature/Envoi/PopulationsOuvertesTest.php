<?php

use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\DestinataireReseau;
use App\Envoi\Campagnes\LotApporteurs;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\PopulationsDemandees;
use App\Envoi\Campagnes\SelectionApporteurs;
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

function popEspace(string $slug = 'po'): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Po', 'slug' => $slug . '-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function popFiche(string $ws, string $email, ?string $siren = null): int
{
    static $n = 0;
    $n++;
    $co = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => $siren ?? '55555555' . $n % 10, 'denomination' => 'Société fictive ' . $n]);

    return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Nom' . $n, 'email' => $email]);
}

/** Lot « prospection » bâti à la main (une ligne par fiche de l'espace) : cette PR ne dépend pas du type de cible « tous ». */
function popLotTous(string $ws): LotDestinataires
{
    $lignes = DB::table('contacts')->where('workspace_id', $ws)->orderBy('id')->get(['id', 'company_id', 'email']);
    $dests = $lignes->map(static fn (object $c): Destinataire => new Destinataire('entreprises', (int) $c->id, (int) $c->company_id, null, ListeSuppression::empreinte((string) $c->email)))->all();

    return new LotDestinataires($dests, ['membres' => count($dests), 'retenus' => count($dests), 'doublon' => 0], null);
}

/** @return list<int> */
function popContacts(LotDestinataires $l): array
{
    $ids = array_map(static fn (Destinataire $d): int => $d->contactId, $l->destinataires);
    sort($ids);

    return $ids;
}

function popTousPasOpposes(): Closure
{
    return static fn (string $ws, array $lignes): array => array_map(static fn (array $l): array => ['opposee' => false, 'motifs' => []], $lignes);
}

/* ---- Apporteurs (flux reseau, Q2) ---- */

function popReseau(): string
{
    return popEspace('reseau');
}

function popApporteur(string $reseau, array $plus = []): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($reseau);
    DB::table('reseau_apporteurs')->insert($plus + ['id' => $id, 'workspace_id' => $reseau, 'reference_externe' => 'ref-' . substr($id, 0, 12), 'type' => 'particulier',
        'statut' => 'actif', 'contrat_signe_le' => now()->subMonth()->toDateString()]);

    return $id;
}

function popSourceAdresses(array $parId): Closure
{
    return static fn (array $ids): array => array_intersect_key($parId, array_flip($ids));
}

function popLotApporteurs(string $reseau, array $adresses, ?Closure $lecteur = null): LotApporteurs
{
    return (new SelectionApporteurs(popSourceAdresses($adresses), $lecteur ?? popTousPasOpposes()))->lot($reseau);
}

test('V2-36 « tous les apporteurs » : seulement ceux AU CONTRAT (actif, signé, non échu)', function () {
    $r = popReseau();
    $ok = popApporteur($r);
    $sansFin = popApporteur($r, ['contrat_fin_le' => now()->addMonth()->toDateString()]);
    $attente = popApporteur($r, ['statut' => 'en_attente']);
    $suspendu = popApporteur($r, ['statut' => 'suspendu']);
    $termine = popApporteur($r, ['statut' => 'termine']);
    $echu = popApporteur($r, ['contrat_fin_le' => now()->subDay()->toDateString()]);
    $futur = popApporteur($r, ['contrat_signe_le' => now()->addDay()->toDateString()]);
    $nonSigne = popApporteur($r, ['contrat_signe_le' => null]);
    $adresses = [];
    foreach ([$ok, $sansFin, $attente, $suspendu, $termine, $echu, $futur, $nonSigne] as $i => $id) {
        $adresses[$id] = "app{$i}@po-r.example.test";
    }

    $lot = popLotApporteurs($r, $adresses);

    $ids = array_map(static fn (DestinataireReseau $d): string => $d->apporteurId, $lot->destinataires);
    sort($ids);
    $attendu = [$ok, $sansFin];
    sort($attendu);
    expect($ids)->toBe($attendu)->and($lot->compteurs['hors_contrat'])->toBe(6)->and($lot->compteurs['membres'])->toBe(8)->and($lot->destinataires[0]->population)->toBe('reseau');
});

test('V2-36 « tous les apporteurs » garde l\'opposition, dont le STOP de la lettre réseau (portée reseau)', function () {
    $r = popReseau();
    $libre = popApporteur($r);
    $stop = popApporteur($r);
    DB::table('opt_out')->insert(['scope' => 'reseau', 'source' => 'site', 'email_hash' => ListeSuppression::empreinte('stop@po-r2.example.test'), 'reason' => 'user_request']);

    $lot = popLotApporteurs($r, [$libre => 'libre@po-r2.example.test', $stop => 'stop@po-r2.example.test'], null);
    $reel = (new SelectionApporteurs(popSourceAdresses([$libre => 'libre@po-r2.example.test', $stop => 'stop@po-r2.example.test'])))->lot($r);

    expect(count($lot->destinataires))->toBe(2) // lecteur de test permissif
        ->and(array_map(static fn ($d) => $d->apporteurId, $reel->destinataires))->toBe([$libre])
        ->and($reel->compteurs['opposition'])->toBe(1);
});

test('V2-36 « tous les apporteurs » : lecteur muet = opposé (fermé) ; RGPD en cours et déjà-inscrit exclus', function () {
    $r = popReseau();
    $a = popApporteur($r);
    $b = popApporteur($r);
    $c = popApporteur($r);
    $muet = popLotApporteurs($r, [$a => 'a@po-r3.example.test'], static fn (string $w, array $l): array => []);
    expect($muet->destinataires)->toBe([])->and($muet->compteurs['opposition'])->toBe(1);

    DB::table('rgpd_requests')->insert(['workspace_id' => $r, 'type' => 'opposition', 'status' => 'processing', 'subject_email' => 'b@po-r3.example.test']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $r, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $r, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $c, 'contact_id' => null, 'entreprise_id' => null,
        'empreinte_adresse' => ListeSuppression::empreinte('c@po-r3.example.test'), 'statut' => 'active', 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);

    $lot = popLotApporteurs($r, [$a => 'a@po-r3.example.test', $b => 'b@po-r3.example.test', $c => 'c@po-r3.example.test']);

    expect(array_map(static fn ($d) => $d->apporteurId, $lot->destinataires))->toBe([$a])
        ->and($lot->compteurs['rgpd_en_cours'])->toBe(1)->and($lot->compteurs['deja_en_sequence'])->toBe(1);
});

test('V2-36 « tous les apporteurs » : sans source d\'adresses, refus fermé ; adresse manquante ou doublon comptés', function () {
    $r = popReseau();
    $a = popApporteur($r);
    $b = popApporteur($r);
    $c = popApporteur($r);
    expect(fn () => (new SelectionApporteurs)->lot($r))->toThrow(SelectionRefusee::class, 'Aucune source');

    $lot = popLotApporteurs($r, [$a => 'meme@po-r4.example.test', $b => ' MEME@po-r4.example.test']); // $c : aucune adresse

    expect(count($lot->destinataires))->toBe(1)->and($lot->compteurs['doublon'])->toBe(1)->and($lot->compteurs['sans_adresse'])->toBe(1)
        ->and($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + array_sum(array_intersect_key($lot->compteurs, array_flip(SelectionApporteurs::MOTIFS))));
});

test('V2-36 les prospects apporteurs collectés ne reçoivent pas la lettre du réseau (D9)', function () {
    $r = popReseau();
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $r, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $r, 'site_id' => $site, 'url' => 'https://exemple.test/p/1', 'moteur' => 'http']);
    $a = popApporteur($r);

    $lot = popLotApporteurs($r, [$a => 'a@po-r5.example.test']);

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
    $ws = popEspace();
    $r = popReseau();
    $contactSeul = popFiche($ws, 'seul@po-r6.example.test');
    popFiche($ws, 'apporteur@po-r6.example.test');
    $a = popApporteur($r);

    $prospection = popLotTous($ws);
    $reseau = popLotApporteurs($r, [$a => 'Apporteur@po-r6.example.test']);
    $net = PopulationsDemandees::sansDoublonInterFlux($prospection, $reseau);

    expect(popContacts($net))->toBe([$contactSeul])->and($net->compteurs['doublon'])->toBe(1)->and($net->compteurs['retenus'])->toBe(1)
        ->and(count($reseau->destinataires))->toBe(1);
});

/* ---- Correctifs de relecture (#952) ---- */

test('V2-36 « tous les apporteurs » SANS contexte d\'espace (job, commande) : RGPD en cours et déjà-inscrit excluent, sous RLS réelle', function () {
    $r = popReseau();
    $libre = popApporteur($r);
    $rgpd = popApporteur($r);
    $inscrit = popApporteur($r);
    DB::table('rgpd_requests')->insert(['workspace_id' => $r, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'rgpd@po-r6.example.test']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $r, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $r, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $inscrit, 'contact_id' => null, 'entreprise_id' => null,
        'empreinte_adresse' => ListeSuppression::empreinte('ins@po-r6.example.test'), 'statut' => 'active', 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);

    DB::statement('SET LOCAL ROLE axion_app'); // rôle non-propriétaire : ENABLE + FORCE ROW LEVEL SECURITY s'appliquent
    WorkspaceContext::clear(); // l'appelant (job, commande) n'a posé aucun contexte
    try {
        $lot = popLotApporteurs($r, [$libre => 'libre@po-r6.example.test', $rgpd => 'rgpd@po-r6.example.test', $inscrit => 'ins@po-r6.example.test']);
    } finally {
        DB::statement('RESET ROLE');
    }

    expect(array_map(static fn ($d) => $d->apporteurId, $lot->destinataires))->toBe([$libre])
        ->and($lot->compteurs['rgpd_en_cours'])->toBe(1)->and($lot->compteurs['deja_en_sequence'])->toBe(1)
        ->and(WorkspaceContext::current())->toBeNull(); // le contexte de l'appelant est restauré
});
