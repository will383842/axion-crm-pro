<?php

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * La cible d'une campagne est gardée UNE fois, même si sa préparation est lancée par plusieurs processus réels au même instant ; et si elle ne peut
 * pas être gardée, personne n'est inscrit : la préparation reprend au passage suivant. Données fictives. Aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

/** Une campagne programmée sur une liste de `$n` entreprises. */
function cfcCampagne(string $ws, int $n): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    for ($i = 0; $i < $n; $i++) {
        $e = (int) DB::table('companies')->insertGetId(O::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Société ' . Str::random(6), 'discovery_source' => 'insee']));
        DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => 'Nom' . Str::random(8),
            'email' => 'p.' . Str::lower(Str::random(10)) . '@societe.example.test', 'email_status' => 'valid']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $s = app(ServiceMessagesTypes::class);
    $texte = Str::random(8);
    $m = $s->creer($ws, "Message {$texte}", "Objet {$texte}", "Corps {$texte}", 'le fondateur');
    $s->valider($ws, $m['id'], 1);
    $id = app(DepotCampagnes::class)->creer(
        $ws,
        'Campagne fictive',
        ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'],
        [],
        1,
        ['contenu' => ['sequence' => [['etape' => 1, 'message_id' => $m['id'], 'delai_jours' => 0]]], 'etapes_faites' => []],
        'le fondateur',
    );
    app(DepotCampagnes::class)->transitionner($ws, $id, 'a_valider', 1, 'le fondateur', 'test', 'cle-cfc-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'le fondateur',
        'motif' => 'test', 'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return $id;
}

/** Tout ce que l'essai a validé dans cet espace, gardes d'ajout seul suspendues pour cette session. */
function cfcRetirer(string $ws): void
{
    AuteurRegistre::retirer($ws);
    $o = DB::connection('pgsql_owner');
    $o->unprepared('SET session_replication_role = replica');
    try {
        foreach ($o->select("SELECT c.table_name AS t FROM information_schema.columns c JOIN information_schema.tables b USING (table_schema, table_name)
            WHERE c.table_schema = 'public' AND c.column_name = 'workspace_id' AND b.table_type = 'BASE TABLE'") as $l) {
            $o->table($l->t)->where('workspace_id', $ws)->delete();
        }
        $o->table('fonctions_espace')->where('espace_id', $ws)->delete();
        $o->table('workspaces')->where('id', $ws)->delete();
    } finally {
        $o->unprepared('SET session_replication_role = DEFAULT');
    }
}

test('quatre préparations de la même campagne AU MÊME INSTANT (processus réels), puis une reprise : une seule cible gardée, chacun inscrit une fois', function () {
    $habituelle = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner'); // hors de la transaction de l'essai : les processus doivent voir ces lignes
    $ws = '';
    try {
        $ws = AuteurRegistre::espace('zz-cfc');
        $id = WorkspaceContext::run($ws, fn (): string => cfcCampagne($ws, 6));
        $jouer = static function (int $n) use ($ws, $id): array {
            $instant = sprintf('%.4F', microtime(true) + 2.5);
            $lances = array_map(static function () use ($ws, $id, $instant): array {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/preparation-concurrente.php'), $ws, $id, '2026-11-16T07:00:00+01:00', $instant], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);

                return [$p, $tubes];
            }, range(1, $n));

            return array_map(static function (array $l): string {
                $sortie = stream_get_contents($l[1][1]) . stream_get_contents($l[1][2]);
                proc_close($l[0]);

                return $sortie;
            }, $lances);
        };

        $resultats = $jouer(4);
        expect(array_values(array_diff($resultats, ['prete', 'concurrence'])))->toBe([])->and($resultats)->toContain('prete');
        expect($jouer(1))->toBe(['prete']);
        $figees = DB::table('envoi_campagnes_cibles_figees')->where('workspace_id', $ws)->get();
        expect($figees)->toHaveCount(1)->and((int) $figees[0]->membres)->toBe(6)
            ->and(DB::table('envoi_campagnes_materialisations')->where('workspace_id', $ws)->pluck('etat')->all())->toBe(['terminee'])
            ->and(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->count())->toBe(6)
            ->and(DB::table('envoi_sequences')->where('workspace_id', $ws)->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($habituelle);
        if ($ws !== '') {
            cfcRetirer($ws);
        }
    }
});

test('la cible ne peut pas être gardée : personne n\'est inscrit, rien n\'est marqué préparé, et la préparation reprend dès que c\'est possible', function () {
    $ws = AuteurRegistre::espace('zz-cfp');
    config(['envoi.plafond_jour' => 20]);
    $id = WorkspaceContext::run($ws, fn (): string => cfcCampagne($ws, 2));
    $preparer = static function () use ($ws, $id): void {
        MaterialisationCampagne::$niveauTolere = DB::transactionLevel() + 1;
        try { // un point de sauvegarde : l'échec attendu ne casse pas la transaction de l'essai
            DB::transaction(static fn () => app(MaterialisationCampagne::class)->materialiser($ws, $id, new DateTimeImmutable('2026-11-16T07:00:00+01:00')));
        } finally {
            MaterialisationCampagne::$niveauTolere = 0;
        }
    };
    DB::statement('ALTER TABLE envoi_campagnes_cibles_figees ADD CONSTRAINT zz_panne CHECK (false) NOT VALID');
    expect($preparer)->toThrow(MaterialisationRefusee::class);
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->count())->toBe(0)
        ->and(DB::table('envoi_campagnes_materialisations')->where('workspace_id', $ws)->count())->toBe(0);

    DB::statement('ALTER TABLE envoi_campagnes_cibles_figees DROP CONSTRAINT zz_panne');
    $preparer();
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->count())->toBe(2)
        ->and(DB::table('envoi_campagnes_cibles_figees')->where('workspace_id', $ws)->count())->toBe(1);
});
