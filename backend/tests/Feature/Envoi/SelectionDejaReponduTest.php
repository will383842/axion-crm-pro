<?php

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * « A déjà répondu » (réserve n6 bis) : la sélection écarte ce que le départ arrêterait, et l'adresse qui a répondu, au doute.
 * Données fictives (`*.example.test`), aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class);

function sdrEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Sdr', 'slug' => 'sdr-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** SIREN fictif à clé de contrôle valide (Luhn). */
function sdrSiren(int $base): string
{
    $b = str_pad((string) $base, 8, '0', STR_PAD_LEFT);
    $somme = 0;
    foreach (str_split($b . '0') as $i => $d) {
        $n = (int) $d * ($i % 2 === 1 ? 2 : 1);
        $somme += $n > 9 ? $n - 9 : $n;
    }

    return $b . ((10 - $somme % 10) % 10);
}

/** @return array{0: int, 1: int} [entreprise, contact] */
function sdrFiche(string $ws, string $adresse, ?int $entreprise = null): array
{
    static $n = 0;
    $entreprise ??= (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société fictive ' . ++$n, 'siren' => sdrSiren(20000000 + ++$n)]));
    $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Prenom', 'last_name' => 'Nom' . ++$n, 'email' => $adresse]);

    return [$entreprise, $contact];
}

/** Une ancienne inscription, avec au choix la trace d'un événement. */
function sdrAncienne(string $ws, int $entreprise, int $contact, string $adresse, string $statut, ?string $motif, ?string $evenement = null): void
{
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $seq, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'S', 'corps' => 'C']);
    $id = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'statut' => $statut, 'motif_arret' => $motif, 'prochaine_echeance' => now(), 'version_figee' => '{}']);
    if ($evenement !== null) {
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => $id, 'entreprise_id' => $entreprise,
            'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'evenement' => $evenement]);
    }
}

/** @param list<int> $contacts */
function sdrLot(string $mode, string $ws, array $contacts): LotDestinataires
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(8)]);
    foreach ($contacts as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'le fondateur');
    if ($mode === 'app') {
        WorkspaceContext::set($ws);
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        return (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises');
    } finally {
        if ($mode === 'app') {
            DB::statement('RESET ROLE');
        }
    }
}

test('réponse, collègue d\'un répondant, même adresse ailleurs, motif seul : écartés « deja_repondu » ; le reste est gardé', function (string $mode) {
    $ws = sdrEspace();
    // 1. A répondu (séquence terminée par la réponse).
    [$e1, $c1] = sdrFiche($ws, 'a@un.example.test');
    sdrAncienne($ws, $e1, $c1, 'a@un.example.test', 'arretee', 'reponse', 'reponse');
    // 2. Collègue du répondant : jamais écrit à lui.
    [, $c2] = sdrFiche($ws, 'b@un.example.test', $e1);
    // 3. Même adresse, portée par une autre entreprise.
    [$e3, $c3] = sdrFiche($ws, 'a@deux.example.test');
    sdrAncienne($ws, $e3, $c3, 'a@deux.example.test', 'terminee', null, 'reponse');
    [, $c4] = sdrFiche($ws, 'a@deux.example.test');
    // 5. Entreprise arrêtée, sans trace d'événement : le départ l'arrêterait, la sélection aussi.
    [$e5, $c5] = sdrFiche($ws, 'a@cinq.example.test');
    sdrAncienne($ws, $e5, $c5, 'a@cinq.example.test', 'arretee', 'entreprise_arretee');
    // 6. Ancienne séquence terminée sans réponse : joignable.
    [$e6, $c6] = sdrFiche($ws, 'a@six.example.test');
    sdrAncienne($ws, $e6, $c6, 'a@six.example.test', 'terminee', null);

    $lot = sdrLot($mode, $ws, [$c1, $c2, $c3, $c4, $c5, $c6]);

    expect(array_map(fn ($d): int => $d->contactId, $lot->destinataires))->toBe([$c6])
        ->and($lot->compteurs['deja_repondu'])->toBe(5)
        ->and($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + array_sum(array_intersect_key($lot->compteurs, array_flip(SelectionDestinataires::MOTIFS))));
})->with(['app', 'proprio']);

test('une réponse reçue dans un AUTRE espace n\'écarte personne ici', function () {
    $autre = sdrEspace();
    [$e, $c] = sdrFiche($autre, 'a@un.example.test');
    sdrAncienne($autre, $e, $c, 'a@un.example.test', 'arretee', 'reponse', 'reponse');
    $ws = sdrEspace();
    [, $ici] = sdrFiche($ws, 'a@un.example.test');

    $lot = sdrLot('app', $ws, [$ici]);

    expect($lot->compteurs['retenus'])->toBe(1)->and($lot->compteurs['deja_repondu'])->toBe(0);
});
