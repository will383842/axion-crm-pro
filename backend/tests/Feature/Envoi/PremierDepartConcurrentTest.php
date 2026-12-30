<?php

use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * Deux premiers messages vers la même entreprise, au même instant, dans deux processus réels : un seul part. Données fictives, validées pour
 * de bon puis retirées ; faux serveur, aucun réseau.
 */
uses(TestCase::class, RefreshDatabase::class);

const PDC_DOMAINE = 'zz-pdc.example.invalid';

/** Une campagne en cours, d'une étape, sur une liste de cette entreprise. @return string sa séquence */
function pdcSequence(string $ws, int $entreprise): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $entreprise, 'origine' => 'coche']);
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible'], [], 1, [], 'banc');
    foreach ([2 => 'a_valider', 3 => 'programmee'] as $version => $statut) {
        DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Séquence', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $campagne]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet ' . $sequence, 'corps' => 'Corps']);

    return $sequence;
}

/** Tout ce que l'essai a validé dans cet espace, et la place prise ce jour-là au compteur commun ; gardes d'ajout seul suspendues pour cette session. */
function pdcRetirer(string $ws, string $jour): void
{
    AuteurRegistre::retirer($ws);
    $o = DB::connection('pgsql_owner');
    $o->unprepared('SET session_replication_role = replica');
    try {
        $o->table('company_tag')->whereIn('company_id', $o->table('companies')->where('workspace_id', $ws)->select('id'))->delete();
        foreach ($o->select("SELECT c.table_name AS t FROM information_schema.columns c JOIN information_schema.tables b USING (table_schema, table_name)
            WHERE c.table_schema = 'public' AND c.column_name = 'workspace_id' AND b.table_type = 'BASE TABLE'") as $l) {
            $o->table($l->t)->where('workspace_id', $ws)->delete();
        }
        $o->table('fonctions_espace')->where('espace_id', $ws)->delete();
        $o->table('workspaces')->where('id', $ws)->delete();
        $o->table('envoi_compteur_global')->where('jour', $jour)->delete(); // sans espace : la boucle ne le voit pas
    } finally {
        $o->unprepared('SET session_replication_role = DEFAULT');
    }
}

test('deux campagnes servent la même entreprise AU MÊME INSTANT (processus réels) : un seul message part, l\'autre inscription attend puis s\'arrête', function () {
    $lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $avant = $lundi->modify('-3 days')->format('c');
    $habituelle = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner'); // hors de la transaction de l'essai : les processus doivent voir ces lignes
    $ws = '';
    $places = fn (): array => DB::table('envoi_compteur_global')->orderBy('jour')->pluck('n', 'jour')->all();
    $placesAvant = $places();
    try {
        $ws = AuteurRegistre::espace('zz-pdc');
        FonctionsEspace::regler($ws, 'federations', true);
        (new DepotSocleDb)->eteindreTemoins($ws, 'banc');
        $ins = WorkspaceContext::run($ws, function () use ($ws, $lundi, $avant): array {
            DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => PDC_DOMAINE, 'achete_le' => '2026-01-01',
                'dmarc_verifie_le' => $lundi->format('c'), 'spf_verifie_le' => $lundi->format('c'), 'dkim_verifie_le' => $lundi->format('c')]);
            $entreprise = F::fiche($ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $avant]);
            F::lier($ws, $entreprise, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));

            return array_map(function (string $nom) use ($ws, $entreprise, $avant, $lundi): string {
                $email = $nom . '@zz-pdc-client.example.invalid';
                $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $entreprise, 'last_name' => $nom, 'email' => $email,
                    'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
                DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide',
                    'verifie_le' => $avant, 'source' => 'test']);

                return (new Inscriptions(new LecteurFicheDb))->inscrire($ws, pdcSequence($ws, $entreprise), $contact, $lundi);
            }, ['une', 'deux']);
        });
        $jouer = static function (string $quand, string ...$inscriptions) use ($ws): array {
            $instant = sprintf('%.4F', microtime(true) + 3);
            $lances = array_map(static function (string $i) use ($ws, $quand, $instant): array {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/premier-depart-concurrent.php'), $ws, $i, PDC_DOMAINE, $quand, $instant], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);

                return [$p, $tubes];
            }, $inscriptions);

            return array_map(static function (array $l): string {
                $sortie = stream_get_contents($l[1][1]) . stream_get_contents($l[1][2]);
                proc_close($l[0]);

                return $sortie;
            }, $lances);
        };

        $resultats = $jouer($lundi->format('c'), ...$ins);
        sort($resultats);

        expect($resultats)->toBe([Sequenceur::DEJA, Sequenceur::ENVOYE])
            ->and(DB::table('envoi_registre_envois')->where('workspace_id', $ws)->count())->toBe(1);
        $reste = (string) DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('statut', 'active')->value('id');
        expect($jouer($lundi->modify('+2 hours')->format('c'), $reste))->toBe([Sequenceur::ARRETEE])
            ->and(DB::table('envoi_inscriptions')->where('id', $reste)->value('motif_arret'))->toBe('garde:sollicitee_recemment')
            ->and(DB::table('envoi_registre_envois')->where('workspace_id', $ws)->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($habituelle);
        if ($ws !== '') {
            pdcRetirer($ws, $lundi->format('Y-m-d'));
        }
    }
    // Compteur commun à tous les espaces : une place oubliée fait croire aux fichiers joués ensuite que cette base a déjà envoyé.
    expect($places())->toBe($placesAvant);
});
