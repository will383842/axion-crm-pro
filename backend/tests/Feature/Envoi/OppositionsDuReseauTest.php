<?php

use App\Crm\Opposition\OppositionsDuReseau;
use App\Envoi\Campagnes\LotApporteurs;
use App\Envoi\Campagnes\SelectionApporteurs;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * R1-C — les oppositions d'un apporteur se lisent dans l'espace réseau ET dans l'espace commercial. LECTURE SEULE.
 * La sélection est jouée sous le rôle applicatif (sécurité par lignes active). Données fictives (*.example.test).
 */
uses(TestCase::class, RefreshDatabase::class);

function odrEspace(string $slug): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Odr', 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @return array{0: string, 1: string} espace réseau, espace commercial (désigné par la configuration) */
function odrEspaces(): array
{
    $suffixe = substr((string) Str::uuid(), 0, 8);
    config(['crm.ingest.business_workspace' => 'commercial-' . $suffixe]);

    return [odrEspace('reseau-' . $suffixe), odrEspace('commercial-' . $suffixe)];
}

function odrApporteur(string $reseau): string
{
    $id = (string) Str::uuid();
    DB::table('reseau_apporteurs')->insert(['id' => $id, 'workspace_id' => $reseau, 'reference_externe' => 'ref-' . substr($id, 0, 12), 'type' => 'particulier',
        'statut' => 'actif', 'contrat_signe_le' => now()->subMonth()->toDateString()]);

    return $id;
}

function odrSousRoleApplicatif(Closure $geste): mixed
{
    DB::statement('SET LOCAL ROLE axion_app');
    try {
        return $geste();
    } finally {
        // Une erreur SQL attendue est annulée par le point de reprise de la sélection : la transaction reste utilisable.
        DB::statement('RESET ROLE');
    }
}

/** @param array<string, string> $adresses */
function odrLot(string $reseau, array $adresses, ?Closure $lecteur = null): LotApporteurs
{
    $source = static fn (array $ids): array => array_intersect_key($adresses, array_flip($ids));

    return odrSousRoleApplicatif(static fn (): LotApporteurs => (new SelectionApporteurs($source, $lecteur))->lot($reseau));
}

/** @return list<string> */
function odrRetenus(LotApporteurs $lot): array
{
    expect($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + array_sum(array_intersect_key($lot->compteurs, array_flip(SelectionApporteurs::MOTIFS))));

    return array_map(static fn ($d) => $d->apporteurId, $lot->destinataires);
}

function odrInscriptionPassee(string $reseau, string $apporteur, string $adresse): void
{
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $reseau, 'nom' => 'Séquence fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $reseau, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $apporteur,
        'contact_id' => null, 'entreprise_id' => null, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'statut' => 'terminee',
        'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);
}

function odrContact(string $ws, string $adresse, string $profil): void
{
    $co = (int) DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Société fictive']);
    DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $co, 'first_name' => 'Prenom', 'last_name' => 'Fictif', 'email' => $adresse, 'linkedin_url' => $profil]);
}

function odrContexte(): string
{
    return (string) DB::selectOne("SELECT current_setting('app.current_workspace_id', true) AS v")->v;
}

function odrRefus(Closure $geste): SelectionRefusee
{
    try {
        $geste();
    } catch (SelectionRefusee $e) {
        return $e;
    }
    throw new RuntimeException('Aucun refus : le lot a été rendu.');
}

test('art21_en_cours_dans_l_espace_commercial_ecarte', function () {
    [$r, $c] = odrEspaces();
    $libre = odrApporteur($r);
    $art21 = odrApporteur($r);
    $acces = odrApporteur($r);
    DB::table('rgpd_requests')->insert(['workspace_id' => $c, 'type' => 'opposition', 'status' => 'processing', 'subject_email' => 'art21@odr.example.test']);
    DB::table('rgpd_requests')->insert(['workspace_id' => $c, 'type' => 'access', 'status' => 'pending', 'subject_email' => 'acces@odr.example.test']);

    $lot = odrLot($r, [$libre => 'libre@odr.example.test', $art21 => 'art21@odr.example.test', $acces => 'acces@odr.example.test']);

    expect(odrRetenus($lot))->toBe([$libre])->and($lot->compteurs['opposition'])->toBe(1)->and($lot->compteurs['rgpd_en_cours'])->toBe(1);
});

test('registre_manuel_domaine_et_siren_ecarte', function () {
    [$r, $c] = odrEspaces();
    $libre = odrApporteur($r);
    $domaine = odrApporteur($r);
    foreach (['domaine' => 'refuse.example.test', 'organisation' => '123456782'] as $portee => $valeur) {
        DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $c, 'portee' => $portee, 'empreinte' => RegistreOppositionManuel::empreinte($valeur),
            'valeur' => $valeur, 'motif' => 'essai', 'source' => 'manuel', 'auteur' => 'essai']);
    }

    $lot = odrLot($r, [$libre => 'libre@odr.example.test', $domaine => 'a@refuse.example.test']);
    // Le SIREN n'arrive pas encore par la sélection (R1-D) : la lecture des deux espaces le juge déjà.
    [$x, $y] = [(string) Str::uuid(), (string) Str::uuid()];
    $parSiren = odrSousRoleApplicatif(static fn (): array => (new OppositionsDuReseau)->lire($r, [
        $x => ['email' => 'x@odr.example.test', 'siren' => '123456782'],
        $y => ['email' => 'y@odr.example.test', 'siren' => null],
    ]));

    expect(odrRetenus($lot))->toBe([$libre])->and($lot->compteurs['opposition'])->toBe(1)
        ->and($parSiren['opposees'])->toBe([$x => true, $y => false]);
});

test('espace_commercial_introuvable_refuse_le_lot', function () {
    [$r, $c] = odrEspaces();
    $a = odrApporteur($r);
    DB::table('workspaces')->where('id', $c)->update(['deleted_at' => now()]);
    expect(odrRefus(fn () => odrLot($r, [$a => 'a@odr.example.test']))->motif)->toBe('lecture_opposition_impossible');

    config(['crm.ingest.business_workspace' => 'absent']);
    expect(odrRefus(fn () => odrLot($r, [$a => 'a@odr.example.test']))->motif)->toBe('lecture_opposition_impossible');
});

test('contexte_absent_refuse_le_lot', function (string $valeur) {
    [$r] = odrEspaces();
    $a = odrApporteur($r);
    // Le contexte disparaît (ou change) pendant la lecture : la base ne dit rien, elle rend zéro ligne.
    $lecteur = static function (string $ws, array $lignes) use ($valeur): array {
        DB::select("SELECT set_config('app.current_workspace_id', ?, false)", [$valeur]);

        return array_map(static fn (array $l): array => ['opposee' => false, 'motifs' => []], $lignes);
    };

    expect(odrRefus(fn () => odrLot($r, [$a => 'a@odr.example.test'], $lecteur))->motif)->toBe('lecture_opposition_impossible');
})->with(['absent' => '', 'autre espace' => '00000000-0000-4000-8000-000000000000']);

test('espace_commercial_egal_reseau_refuse', function () {
    [$r] = odrEspaces();
    $a = odrApporteur($r);
    config(['crm.ingest.business_workspace' => (string) DB::table('workspaces')->where('id', $r)->whereNull('deleted_at')->value('slug')]);

    expect(odrRefus(fn () => odrLot($r, [$a => 'a@odr.example.test']))->motif)->toBe('lecture_opposition_impossible');
});

test('exception_contexte_restaure', function () {
    [$r] = odrEspaces();
    $a = odrApporteur($r);
    $avant = (string) Str::uuid(); // posé en base seulement, sans que PHP le sache
    WorkspaceContext::clear();
    DB::select("SELECT set_config('app.current_workspace_id', ?, false)", [$avant]);

    odrLot($r, [$a => 'a@odr.example.test']);
    expect(odrContexte())->toBe($avant);

    odrRefus(fn () => odrLot($r, [$a => 'a@odr.example.test'], static fn () => throw new RuntimeException('panne')));
    expect(odrContexte())->toBe($avant);

    odrRefus(fn () => odrLot($r, [$a => 'a@odr.example.test'], static fn () => DB::select('SELECT 1 FROM table_absente_odr')));
    expect(odrContexte())->toBe($avant);
});

test('stop_puis_changement_d_adresse_toujours_oppose', function () {
    [$r, $c] = odrEspaces();
    $libre = odrApporteur($r);
    $stop = odrApporteur($r);
    $art21 = odrApporteur($r);
    $rgpd = odrApporteur($r);
    $rebond = odrApporteur($r);
    foreach ([$libre, $stop, $art21, $rgpd, $rebond] as $i => $id) {
        odrInscriptionPassee($r, $id, "ancienne{$i}@odr.example.test");
    }
    DB::table('opt_out')->insert(['scope' => 'reseau', 'source' => 'site', 'email_hash' => ListeSuppression::empreinte('ancienne1@odr.example.test'), 'reason' => 'user_request']);
    DB::table('rgpd_requests')->insert(['workspace_id' => $c, 'type' => 'opposition', 'status' => 'done', 'subject_email' => 'ancienne2@odr.example.test']);
    DB::table('rgpd_requests')->insert(['workspace_id' => $c, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => 'ancienne3@odr.example.test']);
    // Un rebond sur l'ancienne adresse ne dit rien de la volonté de la personne : la nouvelle reste ouverte.
    ListeSuppression::inscrire('ancienne4@odr.example.test', ListeSuppression::FERMENT_L_ADRESSE_SEULE[0], 'essai');

    $lot = odrLot($r, [$libre => 'n0@odr.example.test', $stop => 'n1@odr.example.test', $art21 => 'n2@odr.example.test', $rgpd => 'n3@odr.example.test', $rebond => 'n4@odr.example.test']);

    $retenus = odrRetenus($lot);
    sort($retenus);
    $attendus = [$libre, $rebond];
    sort($attendus);
    expect($retenus)->toBe($attendus)->and($lot->compteurs['opposition'])->toBe(2)->and($lot->compteurs['rgpd_en_cours'])->toBe(1);
});

test('refus_linkedin_commercial_ecarte', function () {
    [$r, $c] = odrEspaces();
    $libre = odrApporteur($r);
    $refus = odrApporteur($r);
    $ancien = odrApporteur($r);
    $presse = odrApporteur($r);
    odrContact($c, 'refus+pro@odr.example.test', 'https://www.linkedin.com/in/profil-fictif-un');
    odrContact($c, 'avant@odr.example.test', 'https://www.linkedin.com/in/profil-fictif-deux');
    odrContact($c, 'libre@odr.example.test', 'https://www.linkedin.com/in/profil-fictif-libre');
    DB::table('journalists')->insert(['workspace_id' => $r, 'last_name' => 'Fictif', 'email' => 'presse@odr.example.test', 'linkedin_slug' => 'profil-fictif-trois']);
    odrInscriptionPassee($r, $ancien, 'avant@odr.example.test');
    $registre = new RegistreOppositionLinkedin;
    foreach (['un', 'deux', 'trois'] as $n) {
        $registre->inscrire($c, "https://www.linkedin.com/in/profil-fictif-{$n}", 'refus fictif', 'essai', 'manuel');
    }

    $lot = odrLot($r, [$libre => 'libre@odr.example.test', $refus => 'refus@odr.example.test', $ancien => 'apres@odr.example.test', $presse => 'presse@odr.example.test']);

    expect(odrRetenus($lot))->toBe([$libre])->and($lot->compteurs['opposition'])->toBe(3);
});

test('erreur_sql_sans_adresse', function () {
    [$r] = odrEspaces();
    $a = odrApporteur($r);
    $lecteur = static fn () => DB::select('SELECT 1 FROM table_absente_odr WHERE adresse = ?', ['secret@odr.example.test']);

    $refus = odrRefus(fn () => odrLot($r, [$a => 'secret@odr.example.test'], $lecteur));

    expect($refus->motif)->toBe('lecture_opposition_impossible')->and($refus->getPrevious())->toBeNull()
        ->and((string) $refus)->not->toContain('secret@odr');
});

test('aucune_ecriture', function () {
    [$r, $c] = odrEspaces();
    $a = odrApporteur($r);
    odrInscriptionPassee($r, $a, 'avant@odr.example.test');
    DB::table('opt_out')->insert(['scope' => 'reseau', 'source' => 'site', 'email_hash' => ListeSuppression::empreinte('avant@odr.example.test'), 'reason' => 'user_request']);
    odrContact($c, 'a@odr.example.test', 'https://www.linkedin.com/in/profil-fictif-quatre');
    $tables = ['opt_out', 'email_suppressions', 'envoi_oppositions', 'envoi_oppositions_registre', 'envoi_oppositions_linkedin', 'rgpd_requests', 'envoi_inscriptions', 'contacts', 'reseau_apporteurs'];
    $compter = static fn (): array => array_map(static fn (string $t): int => (int) DB::selectOne("SELECT count(*) AS n FROM {$t}")->n, $tables);
    $avant = $compter();
    $requetes = [];
    DB::listen(static function ($q) use (&$requetes): void {
        $requetes[] = $q->sql;
    });

    odrLot($r, [$a => 'a@odr.example.test']);

    expect($requetes)->not->toBe([])
        ->and(preg_grep('/^\s*(insert|update|delete|truncate|merge)\b|\bfor (update|share)\b/i', $requetes))->toBe([])
        ->and($compter())->toBe($avant);
});
