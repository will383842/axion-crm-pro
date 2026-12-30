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

/**
 * Une réponse gardée (`envoi_reponses`), sans aucune trace d'inscription. `$gestes` : [geste, classement, auteur, contact relié ou null].
 *
 * @param  list<array{0: string, 1: string, 2: string, 3?: int}>  $gestes
 */
function sdrReponse(string $ws, string $adresse, string $classe, array $gestes): void
{
    static $n = 0;
    $n++;
    $evenement = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws, 'boite' => 'boite-fictive', 'uid_validity' => 1, 'uid' => $n, 'empreinte_message' => hash('sha256', "sdr{$n}"),
        'classe' => $classe, 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte($adresse), 'recu_le' => now()]);
    $reponse = DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws, 'evenement_id' => $evenement, 'objet_chiffre' => 'x', 'extrait_chiffre' => 'x', 'expediteur_chiffre' => 'x',
        'empreinte_expediteur' => ListeSuppression::empreinte($adresse), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYears(5)->toDateString()]);
    foreach ($gestes as $g) {
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws, 'reponse_id' => $reponse, 'geste' => $g[0], 'classement' => $g[1], 'confiance' => 70, 'auteur' => $g[2], 'contact_id' => $g[3] ?? null]);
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
        ->and($lot->compteurs['deja_repondu'])->toBe(4)->and($lot->compteurs['entreprise_deja_couverte'])->toBe(1) // une unité par entreprise
        ->and(sdrLot($mode, $ws, [$c2])->compteurs['deja_repondu'])->toBe(1) // le collègue, seul dans la cible : écarté aussi
        ->and($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + array_sum(array_intersect_key($lot->compteurs, array_flip(SelectionDestinataires::MOTIFS))));
})->with(['app', 'proprio']);

const SDR_RECUE = ['classement', 'a_rattacher', 'classificateur'];
const SDR_ABSENCE_AUTO = ['classement', 'absence', 'classificateur'];

test('réponse gardée sans trace d\'inscription : la personne et ses collègues sont écartés', function (string $mode) {
    $ws = sdrEspace();
    // 1. Séquence finie, puis une réponse dont l'envoi n'a pas été reconnu ; la personne a depuis une autre adresse dans sa fiche.
    [$e1, $c1] = sdrFiche($ws, 'nouvelle@un.example.test');
    sdrAncienne($ws, $e1, $c1, 'a@un.example.test', 'terminee', null);
    sdrReponse($ws, 'a@un.example.test', 'reponse_humaine', [SDR_RECUE, ['classement', 'refus', 'humain']]);
    [, $c2] = sdrFiche($ws, 'b@un.example.test', $e1);
    // 3. Jamais inscrite : elle a écrit d'elle-même.
    [$e3, $c3] = sdrFiche($ws, 'a@trois.example.test');
    sdrReponse($ws, 'a@trois.example.test', 'hostile', [['classement', 'refus', 'classificateur']]);
    [, $c4] = sdrFiche($ws, 'b@trois.example.test', $e3);
    // 5. Réponse venue d'une adresse sans fiche, reliée à la main à une personne.
    [$e5, $c5] = sdrFiche($ws, 'a@cinq.example.test');
    sdrReponse($ws, 'perso@ailleurs.example.test', 'reponse_humaine', [SDR_RECUE, ['fiche', 'a_rattacher', 'humain', $c5]]);
    [, $c6] = sdrFiche($ws, 'b@cinq.example.test', $e5);
    [, $temoin] = sdrFiche($ws, 'a@temoin.example.test');

    $lot = sdrLot($mode, $ws, [$c1, $c2, $c3, $c4, $c5, $c6, $temoin]);

    expect(array_map(fn ($d): int => $d->contactId, $lot->destinataires))->toBe([$temoin])->and($lot->compteurs['deja_repondu'])->toBe(3)
        ->and($lot->compteurs['entreprise_deja_couverte'])->toBe(3); // une unité par entreprise
    foreach ([$c2, $c4, $c6] as $seul) { // chaque collègue, seul dans la cible : écarté aussi
        expect(sdrLot($mode, $ws, [$seul])->compteurs['deja_repondu'])->toBe(1);
    }
})->with(['app', 'proprio']);

test('réponse venue d\'une autre adresse : la fiche qui porte cette adresse est écartée', function (string $mode) {
    $ws = sdrEspace();
    [$e1, $c1] = sdrFiche($ws, 'a@un.example.test');
    sdrAncienne($ws, $e1, $c1, 'a@un.example.test', 'terminee', null, 'reponse');
    sdrReponse($ws, 'autre@deux.example.test', 'reponse_humaine', [SDR_RECUE]);
    [, $c2] = sdrFiche($ws, ' Autre@deux.example.test');

    $lot = sdrLot($mode, $ws, [$c1, $c2]);

    expect($lot->compteurs['retenus'])->toBe(0)->and($lot->compteurs['deja_repondu'])->toBe(2);
})->with(['app', 'proprio']);

test('même contact, adresse ET entreprise changées depuis sa réponse : écarté', function (string $mode, string $statut, ?string $motif, ?string $evenement) {
    $ws = sdrEspace();
    [$ancienne] = sdrFiche($ws, 'z@ancienne.example.test');
    [, $c] = sdrFiche($ws, 'a@nouvelle.example.test');
    sdrAncienne($ws, $ancienne, $c, 'a@ancienne.example.test', $statut, $motif, $evenement);
    if ($motif === null && $evenement === null) {
        sdrReponse($ws, 'a@ancienne.example.test', 'reponse_humaine', [SDR_RECUE]);
    }

    $lot = sdrLot($mode, $ws, [$c]);

    expect($lot->compteurs['retenus'])->toBe(0)->and($lot->compteurs['deja_repondu'])->toBe(1);
})->with(['app', 'proprio'])->with([
    'trace' => ['terminee', null, 'reponse'], 'motif seul' => ['arretee', 'reponse', null], 'réponse sans trace' => ['terminee', null, null],
]);

test('une absence n\'écarte personne ; une annulation remet la règle de base ; au doute, écarté', function (string $mode, string $classe, array $gestes, bool $ecarte) {
    $ws = sdrEspace();
    [$e, $c] = sdrFiche($ws, 'a@un.example.test');
    sdrAncienne($ws, $e, $c, 'a@un.example.test', 'terminee', null);
    [, $collegue] = sdrFiche($ws, 'b@un.example.test', $e);
    sdrReponse($ws, 'a@un.example.test', $classe, array_map(fn (array $g): array => $g[0] === 'fiche' ? [...$g, $c] : $g, $gestes));

    foreach ([$c, $collegue] as $seul) { // chacun seul dans la cible : une entreprise ne reçoit qu'une fois
        $lot = sdrLot($mode, $ws, [$seul]);

        expect($lot->compteurs['deja_repondu'])->toBe($ecarte ? 1 : 0)->and($lot->compteurs['retenus'])->toBe($ecarte ? 0 : 1);
    }
})->with(['app', 'proprio'])->with([
    'absence automatique' => ['auto_reponse', [SDR_ABSENCE_AUTO], false],
    'absence automatique, reliée à la fiche' => ['auto_reponse', [SDR_ABSENCE_AUTO, ['fiche', 'absence', 'humain']], false],
    'absence automatique sans classement' => ['auto_reponse', [], false],
    'classée absence par un humain' => ['reponse_humaine', [SDR_RECUE, ['classement', 'absence', 'humain']], false],
    'refus écrit, repéré par les règles' => ['auto_reponse', [SDR_ABSENCE_AUTO, ['classement', 'refus', 'classificateur']], true],
    'absence automatique reclassée par un humain' => ['auto_reponse', [SDR_ABSENCE_AUTO, ['classement', 'question', 'humain']], true],
    'ce reclassement annulé : absence' => ['auto_reponse', [SDR_ABSENCE_AUTO, ['classement', 'question', 'humain'], ['annulation', 'question', 'humain']], false],
    'absence humaine annulée : écarté' => ['reponse_humaine', [SDR_RECUE, ['classement', 'absence', 'humain'], ['annulation', 'absence', 'humain']], true],
    'réponse sans classement' => ['reponse_humaine', [], true],
    'filtre anti-spam, personne n\'a répondu' => ['validation_demandee', [SDR_RECUE], false],
]);

test('une réponse reçue dans un AUTRE espace n\'écarte personne ici', function (string $mode) {
    $autre = sdrEspace();
    [$e, $c] = sdrFiche($autre, 'a@un.example.test');
    sdrAncienne($autre, $e, $c, 'a@un.example.test', 'arretee', 'reponse', 'reponse');
    $ws = sdrEspace();
    [, $ici] = sdrFiche($ws, 'a@un.example.test');
    [$e2, $relie] = sdrFiche($ws, 'a@deux.example.test');
    // Lignes de l'autre espace qui visent les numéros d'ici : seul le filtre d'espace les écarte.
    sdrAncienne($autre, $e2, $relie, 'a@deux.example.test', 'arretee', 'reponse', 'reponse');
    sdrReponse($autre, 'a@deux.example.test', 'reponse_humaine', [SDR_RECUE, ['fiche', 'a_rattacher', 'humain', $relie]]);
    // L'inverse : l'adresse a répondu ici, mais son inscription (mêmes numéros) est là-bas.
    sdrAncienne($autre, $e2, $relie, 'a@trois.example.test', 'terminee', null);
    sdrReponse($ws, 'a@trois.example.test', 'reponse_humaine', [SDR_RECUE]);
    // Ici, une inscription sans réponse : l'adresse n'a répondu que là-bas.
    sdrAncienne($ws, $e2, $relie, 'a@deux.example.test', 'terminee', null);

    $lot = sdrLot($mode, $ws, [$ici, $relie]);

    expect($lot->compteurs['retenus'])->toBe(2)->and($lot->compteurs['deja_repondu'])->toBe(0);
})->with(['app', 'proprio']);
