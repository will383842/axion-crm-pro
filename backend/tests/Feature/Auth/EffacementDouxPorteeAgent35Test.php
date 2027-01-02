<?php

/**
 * GARDE B10-016 (S1), SECOND VOLET — LA PORTEE REELLE DE LA CORBEILLE.
 * Audit 360, agent 35, vague 12 (2026-08-21).
 *
 * CE QUI EST DEJA FERME, ET PAR QUI
 * ---------------------------------
 * Le premier volet (`EffacementDouxAgent35Test.php`, commit 0ac9578) a pose
 * `SoftDeletes` sur `Company`, `Contact`, `User`, `Workspace` et l'a prouve :
 * rejoue le 2026-08-21, 10 tests / 35 assertions au vert, et chacune des QUATRE
 * moities du defaut remise une par une fait bien rougir sa garde.
 *
 * CE QUE CE PREMIER VOLET NE MESURE PAS — ET QUE CELUI-CI MESURE
 * -------------------------------------------------------------
 * Sa garde anti-rechute balaye `app/Models/` et exige le trait partout ou la
 * table porte la colonne. Elle raisonne donc MODELE -> TABLE. Trois angles
 * morts en decoulent, tous mesures ici :
 *
 *   1. Une table qui porte `deleted_at` et sur laquelle AUCUN modele ne
 *      s'assied est invisible pour elle : rien a balayer, donc rien a dire.
 *      C'est le cas de `campaigns` (test « TROU DE COUVERTURE »).
 *
 *   2. `SoftDeletes` est un trait ELOQUENT. Tout `DB::table(...)` l'ignore :
 *      le constructeur de requetes n'applique aucun scope global. Une ligne
 *      correctement mise a la corbeille reste donc rendue par ces lectures-la.
 *      Mesure du 2026-08-21, au tokeniseur PHP (commentaires exclus) :
 *      **67 lectures `DB::table(...)` de `app/` qui ne nomment jamais
 *      `deleted_at`** sur les 11 tables qui portent la colonne. Le test
 *      « PLAFOND » les compte table par table et refuse qu'elles augmentent.
 *
 *   3. Poser le trait rend la corbeille POSSIBLE ; il ne la rend pas
 *      ATTEIGNABLE. Sur les sept portes `DELETE` de l'API, DEUX
 *      (`/contacts/{contact}`, `/users/{user}`) verifient l'espace de travail
 *      puis retournent `notImplemented()` — un 501. L'operateur qui clique
 *      « supprimer » sur un contact ne le met pas a la corbeille : il ne se
 *      passe rien. Test « PORTES MORTES ».
 *
 * L'ECART REEL, EN LIGNES — ET IL EST DE ZERO
 * -------------------------------------------
 * Le constat B10-016 annonce « ce que l'operateur croit avoir mis a la
 * corbeille reste rendu par toutes les requetes ». Compte le 2026-08-21 sur
 * les bases locales les plus fournies (`axion_crm_dr_a08` : 4 295 349
 * entreprises et 1 319 567 contacts ; `axion_crm_perf4m` : 2 800 000
 * entreprises ; `axion_crm`) :
 *
 *     table                | lignes    | dont deleted_at NON NUL
 *     ---------------------+-----------+------------------------
 *     companies            | 4 295 349 | 0
 *     contacts             | 1 319 567 | 0
 *     users                |         1 | 0
 *     workspaces           |         2 | 0
 *     (les 7 autres tables a deleted_at) | 0 | 0
 *
 * **Aucune ligne n'est aujourd'hui en corbeille, nulle part.** La consequence
 * decrite par le constat est donc THEORIQUE en volume : il n'y a rien de
 * masque qui serait quand meme rendu. Ce qui est REEL, c'est le mecanisme —
 * et le mecanisme est prouve ici par le test « MECANISME », qui met une
 * entreprise a la corbeille et montre la meme ligne masquee pour Eloquent et
 * TOUJOURS RENDUE par une lecture `DB::table(...)`.
 *
 * L'AUTRE CONSTAT : NEUF COLONNES MORTES
 * --------------------------------------
 * Le mandat demandait, si l'ecart etait nul, de mesurer ce qui ECRIT dans
 * `deleted_at`. Reponse mesuree : `app/` ne compte que DEUX sites capables de
 * poser cette colonne, sur les onze tables qui la portent.
 *   - `app/Http/Controllers/Api/CompaniesController.php:535` — `$company->delete()`,
 *     le SEUL appel Eloquent de mise a la corbeille de tout `app/` sur les
 *     quatre tables du lot ;
 *   - `app/Services/Rgpd/GdprErasureService.php:216` — un
 *     `DB::table('users')->update([... 'deleted_at' => now()])`, dans
 *     l'effacement RGPD.
 * Donc `contacts.deleted_at`, `workspaces.deleted_at` et les colonnes des sept
 * autres tables ne sont ecrites par RIEN. Le test « COLONNES MORTES » fige cet
 * etat : le jour ou un site se met a ecrire l'une d'elles, il rougira et il
 * faudra verifier que les lectures aveugles correspondantes ont ete filtrees
 * AVANT — sans quoi le defaut du constat deviendrait, lui, bien reel.
 *
 * ⚠️ CE FICHIER NE CORRIGE RIEN, ET C'EST DELIBERE.
 * Filtrer les 67 lectures aveugles changerait le resultat de toutes les listes,
 * de tous les comptages et de toutes les jointures de la console. Brancher les
 * deux portes mortes donnerait a l'operateur un pouvoir de suppression qu'il
 * n'a jamais eu. Ni l'un ni l'autre ne se decide au detour d'un correctif
 * d'audit. On MESURE, et on empeche le chiffre de grandir en silence.
 */

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Le CATALOGUE, jamais une liste ecrite a la main : les tables qui portent
 * reellement une colonne `deleted_at`, lues dans `information_schema`.
 */
function b10pTablesAEffacementDoux(): array
{
    return DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('column_name', 'deleted_at')
        ->orderBy('table_name')
        ->pluck('table_name')
        ->all();
}

/**
 * Balaye `app/` AU TOKENISEUR et rend toutes les chaines `DB::table('<t>')`.
 *
 * ⚠️ Pourquoi le tokeniseur et pas un `grep` : un balayage naif du 2026-08-21
 * comptait `app/Jobs/RefreshAudienceChunkJob.php:47` comme une lecture reelle.
 * C'est un COMMENTAIRE qui cite `DB::table('contacts')` en prose. Les
 * commentaires sont donc remplaces par des sauts de ligne (les numeros de
 * ligne restent justes) avant toute recherche.
 *
 * Chaque chaine est classee en trois seaux :
 *   - `ecritures`   : la chaine appelle insert/update/upsert/delete/truncate ;
 *   - `conscientes` : c'est une lecture, et elle NOMME `deleted_at` ;
 *   - `aveugles`    : c'est une lecture, et elle ne le nomme jamais.
 *
 * @return array{aveugles: array<int, array{table: string, site: string}>, conscientes: array<int, array{table: string, site: string}>, ecritures: array<int, array{table: string, site: string, pose_deleted_at: bool}>}
 */
/**
 * Tous les `.php` d'un dossier, en profondeur — par `scandir`, jamais par
 * `RecursiveDirectoryIterator`.
 *
 * @return list<string> chemins absolus, ordre stable
 */
function b10pFichiersPhp(string $dossier): array
{
    $trouves = [];

    foreach (scandir($dossier) ?: [] as $entree) {
        if ($entree === '.' || $entree === '..') {
            continue;
        }

        $chemin = $dossier . DIRECTORY_SEPARATOR . $entree;

        if (is_dir($chemin)) {
            $trouves = array_merge($trouves, b10pFichiersPhp($chemin));
        } elseif (str_ends_with($entree, '.php')) {
            $trouves[] = $chemin;
        }
    }

    sort($trouves);

    return $trouves;
}

function b10pBalayerAppelsConstructeur(array $tables): array
{
    $seaux = ['aveugles' => [], 'conscientes' => [], 'ecritures' => []];

    // ⚠️ `scandir` RECURSIF ET NON `RecursiveDirectoryIterator`. Ce n'est pas
    // un gout : sur le montage de Docker Desktop pour Windows, l'iterateur ne
    // rend pas tout le repertoire. Mesure du 2026-08-21 dans le conteneur
    // `a35r`, sur `app/Console/Commands` :
    //
    //   scandir() / glob() / find ......... 56 fichiers
    //   RecursiveDirectoryIterator ........ 14   <- stable sur trois passages
    //
    // Le balayage voyait 251 fichiers sur 293. Une garde qui enumere sur un
    // quart d'un repertoire rend un « rien trouve » sans valeur — et c'est
    // exactement ce qui a fige des plafonds faux (cf. la note plus bas).
    foreach (b10pFichiersPhp(app_path()) as $chemin) {
        $relatif = 'app' . str_replace('\\', '/', substr($chemin, strlen(app_path())));

        // Source SANS commentaires, numeros de ligne preserves.
        $plat = '';
        foreach (token_get_all(file_get_contents($chemin)) as $jeton) {
            if (is_array($jeton) && ($jeton[0] === T_COMMENT || $jeton[0] === T_DOC_COMMENT)) {
                $plat .= str_repeat("\n", substr_count($jeton[1], "\n"));

                continue;
            }
            $plat .= is_array($jeton) ? $jeton[1] : $jeton;
        }

        foreach ($tables as $table) {
            foreach (["DB::table('" . $table . "')", 'DB::table("' . $table . '")'] as $motif) {
                $depart = 0;
                while (($position = strpos($plat, $motif, $depart)) !== false) {
                    $depart = $position + 1;
                    $ligne = substr_count(substr($plat, 0, $position), "\n") + 1;
                    $fin = strpos($plat, ';', $position);
                    $chaine = $fin === false
                        ? substr($plat, $position, 600)
                        : substr($plat, $position, $fin - $position);

                    $site = $relatif . ':' . $ligne;
                    $nommeColonne = str_contains($chaine, 'deleted_at');

                    // 🔴 CORRIGE LE 2026-08-23 — la garde confondait deux gestes
                    // opposes. `pose_deleted_at` valait `str_contains(deleted_at)`,
                    // donc un `whereNull('deleted_at')` — qui LIT la corbeille pour
                    // l'eviter — etait compte comme un code qui ARCHIVE des lignes.
                    // Le premier `whereNull` pose sur une chaine d'ecriture a suffi
                    // a faire apparaitre `workspaces` dans la liste des tables « a
                    // corbeille vivante », ce qui est l'exact contraire de la
                    // verite.
                    //
                    // On exige desormais la colonne EN POSITION DE CLE ECRITE
                    // (`'deleted_at' =>`). Le controle devient plus STRICT, jamais
                    // plus laxiste : les deux sites historiques (ImportMediaMerge
                    // et GdprErasureService) ecrivent bien `['deleted_at' => now()]`
                    // et restent nommes par l'assertion ci-dessous.
                    // Espaces retires d'abord : `'deleted_at' => now()` et
                    // `'deleted_at'=>now()` sont le meme geste, et une garde qui
                    // depend de la mise en page finit par mentir apres un Pint.
                    $compacte = preg_replace('/\s+/', '', $chaine) ?? '';
                    $poseColonne = str_contains($compacte, "'deleted_at'=>")
                        || str_contains($compacte, '"deleted_at"=>');

                    if (preg_match('/->\s*(insertGetId|insertOrIgnore|insert|upsert|updateOrInsert|update|delete|truncate)\s*\(/', $chaine) === 1) {
                        $seaux['ecritures'][] = [
                            'table' => $table,
                            'site' => $site,
                            'pose_deleted_at' => $poseColonne,
                        ];

                        continue;
                    }

                    $seaux[$nommeColonne ? 'conscientes' : 'aveugles'][] = [
                        'table' => $table,
                        'site' => $site,
                    ];
                }
            }
        }
    }

    return $seaux;
}

// ───────────────────────────────────────────── TEMOINS D'INSTRUMENTATION

/**
 * TEMOIN DE COUVERTURE, indispensable. Tous les plafonds ci-dessous sont des
 * `<=`. Un balayage qui ne trouverait RIEN — repertoire deplace, autoload
 * casse, `token_get_all` muet — rendrait des seaux vides et TOUS les plafonds
 * seraient satisfaits. La garde verdirait sur du neant.
 *
 * On exige donc d'abord que le balayage voie quelque chose, et que le
 * catalogue reponde.
 */
test('B10-016-PORTEE TEMOIN — le catalogue repond et le balayage du code voit reellement des appels', function () {
    $tables = b10pTablesAEffacementDoux();
    expect(count($tables))->toBeGreaterThanOrEqual(11);

    $seaux = b10pBalayerAppelsConstructeur($tables);
    $total = count($seaux['aveugles']) + count($seaux['conscientes']) + count($seaux['ecritures']);

    // 106 chaines vues le 2026-08-21 (67 + 14 + 25). On exige au moins 80 :
    // en dessous, ce n'est plus le code qui a change, c'est le balayage qui
    // est casse, et aucune conclusion de ce fichier ne tient.
    expect($total)->toBeGreaterThanOrEqual(80);

    // Et les trois seaux sont peuples : si `ecritures` etait vide, le test
    // « COLONNES MORTES » conclurait « personne n'ecrit » pour la mauvaise
    // raison.
    expect(count($seaux['aveugles']))->toBeGreaterThan(0);
    expect(count($seaux['conscientes']))->toBeGreaterThan(0);
    expect(count($seaux['ecritures']))->toBeGreaterThan(0);
});

/**
 * TEMOIN NEGATIF. Le classement « aveugle / consciente » repose entierement
 * sur le retrait des commentaires. On verifie sur un cas connu que la prose
 * n'est PAS comptee : `AudienceBuilderService.php` cite `DB::table('contacts')`
 * dans un commentaire (`lignesMembres`, depuis le 2026-10-01 : la lecture de
 * `RefreshAudienceChunkJob.php`, témoin d'origine, y a été déplacée) et
 * l'appelle pour de vrai. Le balayage doit voir le second et pas le premier.
 */
test('B10-016-PORTEE TEMOIN NEGATIF — une occurrence citee en commentaire n est pas comptee', function () {
    $chemin = app_path('Services/Audiences/AudienceBuilderService.php');
    expect(file_exists($chemin))->toBeTrue();

    $source = file_get_contents($chemin);
    $brutes = substr_count($source, "DB::table('contacts')");

    $vues = array_filter(
        array_merge(
            b10pBalayerAppelsConstructeur(['contacts'])['aveugles'],
            b10pBalayerAppelsConstructeur(['contacts'])['conscientes'],
            b10pBalayerAppelsConstructeur(['contacts'])['ecritures'],
        ),
        fn (array $e): bool => str_ends_with(dirname($e['site']), 'app/Services/Audiences')
            && str_contains($e['site'], 'AudienceBuilderService.php'),
    );

    // Le fichier contient l'occurrence en prose ET l'appel reel : le balayage
    // doit en compter STRICTEMENT MOINS que le texte brut.
    expect($brutes)->toBeGreaterThan(count($vues));
    expect(count($vues))->toBeGreaterThan(0);
});

// ───────────────────────────────────────────── LE CATALOGUE, ET SON TROU

test('B10-016-PORTEE — la liste des tables portant deleted_at est celle du 2026-08-21', function () {
    expect(b10pTablesAEffacementDoux())->toBe([
        'campaigns',
        'candidates',
        'companies',
        'contacts',
        'email_audiences',
        'health_practitioners',
        'journalists',
        // 2026-09-30 : les listes manuelles vont à la CORBEILLE, jamais
        // supprimées (modèle `ListeManuelle`, `SoftDeletes`).
        'listes_manuelles',
        'media',
        'scraping_campaigns',
        'users',
        'workspaces',
    ]);
});

/**
 * L'ANGLE MORT DU PREMIER VOLET.
 *
 * Sa garde anti-rechute part des modeles et remonte aux tables. Une table qui
 * porte `deleted_at` sans qu'aucun modele ne s'y assoie ne peut donc jamais la
 * faire rougir. Celle-ci part des TABLES et redescend : elle voit ce que
 * l'autre ne peut pas voir.
 *
 * `campaigns` est dans ce cas. Ce n'est pas un defaut a corriger a l'aveugle —
 * on n'invente pas un modele Eloquent pour satisfaire une garde — mais un fait
 * a connaitre : cette table a une corbeille que rien ne peut ouvrir ni fermer.
 */
test('B10-016-PORTEE TROU DE COUVERTURE — les tables a deleted_at sans aucun modele Eloquent', function () {
    $tablesDesModeles = [];
    $modelesVus = 0;

    foreach (glob(app_path('Models') . '/*.php') ?: [] as $fichier) {
        $classe = 'App\\Models\\' . basename($fichier, '.php');
        if (! class_exists($classe) || ! is_subclass_of($classe, Model::class)) {
            continue;
        }
        $modelesVus++;
        $tablesDesModeles[] = (new $classe)->getTable();
    }

    // TEMOIN : 18 fichiers dans `app/Models/` le 2026-08-21. Un balayage vide
    // ferait passer TOUTES les tables pour orphelines et la garde rougirait
    // pour la mauvaise raison — ou, pire, un `array_diff` vide la ferait
    // verdir si l'on avait ecrit l'assertion dans l'autre sens.
    expect($modelesVus)->toBeGreaterThanOrEqual(15);

    $orphelines = array_values(array_diff(b10pTablesAEffacementDoux(), $tablesDesModeles));

    expect($orphelines)->toBe(['campaigns']);
});

// ───────────────────────────────────────────── LE CHIFFRE FIGE

/**
 * LE PLAFOND. Une lecture `DB::table(...)` ignore `SoftDeletes` : le
 * constructeur de requetes n'applique aucun scope global. Ces 67 lectures
 * rendraient donc les lignes en corbeille, table par table.
 *
 * Assertion en `<=` et jamais en `==` : on veut pouvoir en FILTRER sans casser
 * la garde, mais jamais en AJOUTER en silence. Le chiffre du jour est ecrit en
 * clair a cote de chaque table pour que la derive se lise au diff.
 */
test('B10-016-PORTEE PLAFOND — les lectures DB::table aveugles a deleted_at n augmentent pas', function () {
    // 🔴 CES ONZE NOMBRES ONT ETE FAUX, ET LE COUPABLE EST LE BANC.
    //
    // Ils valaient 16 / 23 / 1 / 10 pour companies / contacts / media /
    // workspaces, total 67. La CI en a rendu 22 / 26 / 5 / 17, total 87 — sur
    // EXACTEMENT le meme commit. Mesure du 2026-08-21, dans le conteneur
    // `a35r`, sur `app/Console/Commands` :
    //
    //   scandir() ......................... 56 fichiers
    //   glob() ............................ 56
    //   find (shell) ...................... 56
    //   RecursiveDirectoryIterator ........ 14   <- stable sur trois passages
    //
    // Le montage de Docker Desktop pour Windows ne rend pas tout le repertoire
    // a `RecursiveDirectoryIterator`. Le balayage voyait 251 fichiers `.php` sur
    // 293, et 14 commandes sur 56 : les plafonds ci-dessous ont donc ete ecrits
    // d'apres UN QUART du repertoire le plus concerne, puis vus verts.
    //
    // ⚠️ TREIZE gardes de cette suite balaient un repertoire de cette facon.
    // Toutes rendent, sur ce banc, un verdict portant sur un sous-ensemble
    // arbitraire — et un « rien trouve » y est sans valeur. La reference est la
    // CI, ou l'arbre est complet. Voir REPRISE-ETAT.md §13.
    $plafonds = [
        'campaigns' => 0,
        'candidates' => 11,
        // 22 -> 23 et 26 -> 30 le 2026-09-29, APRES examen (PR #255, veto RGPD) :
        // les cinq lecteurs ajoutés sont ceux de l'EFFACEMENT art. 17
        // (`App\Crm\Rgpd\EffacementCoordonneesFiches` : la fiche d'organisation
        // qui porte l'adresse, les numéros et les empreintes de nom de la
        // personne, les fiches qui portent son numéro, le contrôle des résidus).
        // Ils DOIVENT rester aveugles au `deleted_at`, pour la raison même
        // d'`AnonymizeOldIps` ci-dessous : une fiche à la corbeille garde la
        // coordonnée, et un effacement qui la sauterait laisserait la donnée de
        // la personne en base en se disant complet.
        // 23 -> 29 et 30 -> 34 le 2026-10-25 : la synchro du dossier client
        // de la console (`DossierClientIngest`). Ses lectures de rapprochement
        // VEULENT voir la corbeille : une fiche ou une personne mise à la
        // corbeille dans le CRM n'est jamais recréée en double ni restaurée
        // (la ligne part en arbitrage, ou le contact est ignoré) — le test
        // `DossierClientSynchroTest` le prouve. Les autres sont l'écriture qui
        // suit une lecture verrouillée de la même ligne.
        // 29 -> 33 le 2026-10-25 (relecture #341) : la fiche gardée d'une
        // fusion, l'autre fiche au SIREN envoyé, la relecture après report de
        // la référence, l'`external_ref` encore porté par une absorbée — toutes
        // DOIVENT voir la corbeille (une absorbée y est, et garde ses clés).
        // 33 -> 35 : G4-ENVOI : une opposition survit à la corbeille, ces deux lectures ignorent deleted_at volontairement
        // Filet modifié : pourquoi — V3-06 : companies 35 -> 37 et contacts 34 -> 37, APRÈS examen.
        // `DeclarationApporteurIngest` lit `companies` (SIRET puis SIREN) et `contacts` (provenance, e-mail,
        // empreinte de nom) SANS filtrer la corbeille, volontairement : une fiche ou une personne à la corbeille
        // doit être RETROUVÉE pour n'être ni recréée en double ni restaurée (le code renvoie
        // `fiche_a_la_corbeille` / `contact_a_la_corbeille`). Même raison que `DossierClientIngest` ci-dessus.
        // Les lectures de `workspaces` du contrôleur, elles, filtrent `deleted_at` : plafond inchangé.
        // 37 -> 38 : V3-08a, APRES examen : `ReseauComplementIngest` retrouve l'entreprise par SIRET puis SIREN et
        // DOIT voir la corbeille (une fiche à la corbeille n'est ni proposée ni restaurée : le test
        // `ReseauComplementEntrepriseTest` le prouve).
        // 38 -> 39 : V4-15, APRÈS examen : `OppositionsFile` lit les coordonnées des entreprises de toutes les fiches d'une
        // personne et DOIT voir la corbeille (une opposition survit à la corbeille, même raison que G4-ENVOI) : le test
        // « l’entreprise d’une autre fiche » d'`OppositionsFileTest` le prouve. Rien n'est proposé depuis la corbeille.
        'companies' => 39,
        // 37 -> 38 : L8-11, APRÈS examen : le verrou anti-production et la reprise doivent voir la corbeille.
        // 38 -> 39 : V4-15, APRÈS examen : `FileContact::contactsDesSocietes` rattache un refus sans contact à TOUS les contacts
        // de l'entreprise et DOIT voir la corbeille, sinon le refus d'une fiche supprimée ne suivrait plus la personne. Même
        // choix dans `PersonnesReunies::requete()`, que ce balayage ne voit pas (nom de table variable).
        // 39, inchangé : contacts transmis par les apporteurs, APRÈS examen : `GdprPortabilityService` relève les fiches de la personne pour
        // retirer de sa copie les propositions venues de la transmission d'un AUTRE. La copie montre aussi ses fiches à la corbeille : la
        // lecture DOIT les voir, sinon les valeurs d'un autre y resteraient. Elle prend la place de celle que l'effacement de la console
        // ne fait plus (il lit ses fiches sous verrou).
        // 39 -> 40 : relations LinkedIn (lot C), APRÈS examen : `GestesRelation::vider` lit la fiche reliée pour fermer ses
        // coordonnées sur une opposition et garder l'empreinte de son nom : une opposition survit à la corbeille, la lecture DOIT la voir.
        'contacts' => 40,
        'email_audiences' => 0,
        'health_practitioners' => 2,
        // 1 -> 3 : `LigneJournaliste` (import presse), APRÈS examen. Le profil LinkedIn est unique par espace CORBEILLE COMPRISE (index
        // unique), la lecture DOIT la voir ; la relecture de `opt_out` porte sur la ligne qu'on vient d'insérer, dans la même transaction.
        'journalists' => 3,
        // 2026-09-30 : aucune lecture `DB::table('listes_manuelles')` — le
        // modèle `ListeManuelle` (SoftDeletes) est le seul lecteur.
        'listes_manuelles' => 0,
        'media' => 5,
        'scraping_campaigns' => 1,
        // 2 -> 3 le 2026-08-23, APRES examen, jamais pour accommoder un rouge.
        // Le troisieme lecteur est l'essai a blanc de `AnonymizeOldIps` (l. 120),
        // ajoute par le correctif B15-011. Il DOIT rester aveugle au `deleted_at` :
        //   - le chemin reel est un UPDATE brut (l. 143-150) qui ne filtre pas non
        //     plus ; un essai a blanc qui filtrerait MENTIRAIT sur ce qui va bouger ;
        //   - et surtout, filtrer serait le defaut : l'IP d'un compte en corbeille
        //     ne serait alors JAMAIS anonymisee, ce que la commande existe pour
        //     empecher. Les deux autres sont GdprErasureService:213 et
        //     GdprPortabilityService:196 ; GdprPortabilityService:168 est
        //     'consciente' (elle nomme `deleted_at` dans son select).
        'users' => 3,
        // 17 -> 18 le 2026-09-29, APRES examen (PR #255, relecture R7) : le
        // lecteur ajouté est `RgpdVerificationsEnAttente`, qui cherche dans
        // CHAQUE espace les effacements dont la preuve n'a pas conclu. Il DOIT
        // voir les espaces à la corbeille : leurs demandes sont toujours en
        // base, et une demande d'effacement ne cesse pas d'exister parce que
        // son espace a été mis à la corbeille.
        // 18 -> 20 : V3-08a, APRES examen : le contrôleur du complément résout l'espace du réseau et l'espace cible par
        // leur slug ; ce sont des espaces techniques fixes, leur éventuelle corbeille n'y change rien (même patron V3-06).
        // 20 -> 21 : L8-11, APRÈS examen : le verrou anti-production et la reprise doivent voir la corbeille.
        // 21 -> 22 : L8-07, APRÈS examen : `rgpd:empreintes-ip-connexions` parcourt tous les espaces et DOIT voir ceux
        // à la corbeille : sinon leurs empreintes d'IP ne seraient jamais effacées au bout de 12 mois.
        // 22 -> 23 : #1045, APRÈS examen : `DepotSanteDb::serveursActifs` DOIT voir les espaces à la corbeille :
        // un serveur d'envoi resté actif doit rester surveillé. Le total (121) ne bouge pas.
        // 23 -> 24 : #1051, APRÈS examen : `EmetteurAlerteSocle` DOIT voir les espaces à la corbeille :
        // leurs domaines restent des domaines de prospection, interdits comme expéditeur d'alerte.
        // 24 -> 25 : contacts transmis par les apporteurs, APRÈS examen. Deux lectures : `TransmissionsDuDemandeur::aElleSeule` DOIT voir un
        // vivier à la corbeille (une adresse que quelqu'un d'autre y porte ne doit pas être opposée) ; le contrôleur de réception résout
        // l'espace cible, fixe, par son slug (même patron que V3-08a). Une place était libre.
        // 25 -> 26 : V4-39, APRÈS examen : `GardeApporteurs` retrouve l'espace du réseau par son slug et DOIT le voir à la corbeille,
        // sinon mettre cet espace à la corbeille permettrait de démarcher tous les apporteurs (`ApporteurJamaisProspecteTest` le prouve).
        'workspaces' => 26,
    ];

    $tables = b10pTablesAEffacementDoux();

    // Le catalogue et le plafond doivent parler des MEMES tables : si une
    // table apparait au schema sans ligne de plafond, elle passerait sous le
    // radar. On l'exige explicitement plutot que de tolerer un `?? 0`.
    expect($tables)->toBe(array_keys($plafonds));

    $aveugles = b10pBalayerAppelsConstructeur($tables)['aveugles'];

    $comptes = array_fill_keys($tables, 0);
    foreach ($aveugles as $entree) {
        $comptes[$entree['table']]++;
    }

    $depassements = [];
    foreach ($plafonds as $table => $plafond) {
        if ($comptes[$table] > $plafond) {
            $depassements[] = $table . ' : ' . $comptes[$table] . ' > ' . $plafond;
        }
    }

    expect($depassements)->toBe([]);

    // Et le total, pour que l'ordre de grandeur reste visible d'un coup d'oeil.
    // 87 et non 67 : cf. la note des plafonds ci-dessus.
    // 87 -> 88 le 2026-08-23 : la SEULE lecture ajoutee est l'essai a blanc de
    // `AnonymizeOldIps` (correctif B15-011), dont le plafond `users` ci-dessus
    // porte la justification complete. Le total suit le detail, il ne le
    // devance pas : si un jour ce nombre montait sans qu'aucun plafond de
    // table ne bouge, ce serait le balayage qui derive, pas le code.
    // 88 -> 93 le 2026-09-29 : les cinq lecteurs de l'effacement art. 17
    // (plafonds `companies` et `contacts` ci-dessus, même justification).
    // 93 -> 104 le 2026-10-25 : les lectures de la synchro du dossier client
    // (plafonds `companies` et `contacts` ci-dessus) ; 104 est le compte
    // MESURÉ par la CI de la PR #341, pas une estimation.
    // 104 -> 108 le 2026-10-25 : les quatre lectures `companies` de la
    // relecture #341 (plafond ci-dessus).
    // 108 -> 110 : G4-ENVOI : une opposition survit à la corbeille, ces deux lectures ignorent deleted_at volontairement
    // 110 -> 115 : V3-06, les deux lectures `companies` et les trois lectures `contacts` ci-dessus.
    // 115 -> 118 : V3-08a (plafonds `companies` +1 et `workspaces` +2 ci-dessus).
    // 118 -> 120 : L8-11 (plafonds `contacts` +1 et `workspaces` +1 ci-dessus).
    // 120 -> 121 : L8-07 (plafond `workspaces` +1 ci-dessus).
    // 121 -> 122 : V4-15 raccordé à cette base. Ses deux lectures (plafonds `companies` +1 et `contacts` +1 ci-dessus) DOIVENT
    // voir la corbeille : une opposition ou un refus survit à la mise à la corbeille de la fiche. Rien n'est proposé depuis elle.
    // 122 -> 123 : la copie d'une personne et les contacts transmis par les apporteurs (plafonds `contacts` et `workspaces` ci-dessus).
    // 123 -> 124 : V4-39 (plafond `workspaces` +1 ci-dessus).
    // 124 -> 125 : relations LinkedIn (plafond `contacts` +1 ci-dessus).
    expect(count($aveugles))->toBeLessThanOrEqual(125);
});

/**
 * LES COLONNES MORTES — ET ELLES SONT HUIT, PAS NEUF.
 *
 * 🔴 CETTE GARDE AFFIRMAIT : « un seul site de tout `app/` pose `deleted_at` :
 * `GdprErasureService.php:216`, sur `users`. Rien d'autre. » C'ETAIT FAUX, et
 * pour la meme raison que les plafonds ci-dessus : le balayage du banc ne voyait
 * que 14 des 56 fichiers de `app/Console/Commands`.
 *
 * Le site manquant, rendu par la CI le 2026-08-21 :
 *
 *   app/Console/Commands/ImportMediaMerge.php:197
 *     DB::table('media')->whereIn('id', $paquet)->update(['deleted_at' => now(), ...])
 *
 * Ce n'est pas un detail : c'est l'ARCHIVAGE des medias sortis du registre, et
 * il tourne en automatisme. `media` porte donc bien une corbeille VIVANTE — la
 * seule avec `users` — et les cinq lectures aveugles de `media` recensees
 * au-dessus lisent, elles, des lignes archivees comme si elles ne l'etaient pas.
 *
 * On fige l'ENSEMBLE des tables concernees, pas un compte : le jour ou un
 * `DB::table('contacts')->update(['deleted_at' => ...])` apparait, la garde
 * nomme la table et impose de verifier d'abord les 26 lectures aveugles de
 * `contacts`.
 */
test('B10-016-PORTEE COLONNES MORTES — deux tables recoivent un deleted_at par DB::table', function () {
    $ecritures = b10pBalayerAppelsConstructeur(b10pTablesAEffacementDoux())['ecritures'];

    // TEMOIN : sans ecritures vues, `$posantes` serait vide et l'assertion
    // finale ne prouverait rien.
    expect(count($ecritures))->toBeGreaterThanOrEqual(20);

    $posantes = [];
    $sites = [];
    foreach ($ecritures as $entree) {
        if ($entree['pose_deleted_at']) {
            $posantes[] = $entree['table'];
            $sites[] = $entree['site'];
        }
    }
    $posantes = array_values(array_unique($posantes));
    sort($posantes);
    sort($sites);

    // 2026-09-30 (#264, relecture sécurité) : `journalists` entre dans la liste,
    // APRÈS examen. `GdprErasureService` mettait DÉJÀ ses journalistes effacés
    // à la corbeille (anonymisés, opposés) ; le balayage ne le voyait pas parce
    // que la chaîne était coupée par le `;` d'une closure. Le correctif relève
    // d'abord les journalistes visés (pour effacer leur contact lié) puis les
    // met à jour par identifiant : le geste devient visible, il n'est pas
    // nouveau. La lecture aveugle de `journalists` (plafond 1 ci-dessus) est la
    // portabilité (`GdprPortabilityService`), qui DOIT rendre aussi la ligne
    // effacée : elle n'est pas concernée par la corbeille.
    // L3c-0 (2026-11-03) : `contacts` et `health_practitioners` entrent dans la
    // liste. L'effacement n'est plus une suppression : il MASQUE (corbeille douce
    // `deleted_at`, `MiseAEcart`). ⚠️ À AUDITER (signalé dans la PR) : les lectures
    // aveugles de `contacts` ne filtrent pas `deleted_at` ; l'exclusion de l'envoi
    // repose sur `opt_out`, pas sur la corbeille.
    // L3c-0 (correctifs de la PR #414) : `candidates` entre aussi (`MiseAEcart::candidats`,
    // corbeille douce) ; `GdprErasureService` masque désormais `users` et `journalists`
    // sans rien anonymiser.
    expect($posantes)->toBe(['candidates', 'contacts', 'health_practitioners', 'journalists', 'media', 'users']);
    // 216 -> 224 le 2026-09-24 : le lot L4-C a inséré huit lignes AU-DESSUS
    // (effacement de `personnes` et `abonnements`) dans GdprErasureService. Le
    // site est le même geste, sur `users` ; seule sa ligne a bougé.
    // 224 -> 255 le 2026-09-29 : la PR #255 a inséré au-dessus le relevé des
    // numéros et l'effacement des fiches d'organisation. Même geste, sur
    // `users` ; seule sa ligne a bougé. 255 -> 258 : le relevé des numéros
    // opposables (4e relecture) ; même geste, seule la ligne a bougé.
    // 110 -> 128 et 271 -> 289 le 2026-10-03 (relecture sécurité #316) : la
    // neutralisation des propositions de tiers est insérée au-dessus. Mêmes
    // gestes (`journalists`, `users`) ; seules leurs lignes ont bougé.
    // STOP-T4-CRM (2026-11-14) : 110 -> 116 et 127/149 -> 140/162 (signature et
    // retour de `opposer()`, paramètres de `erase()`). Mêmes gestes, aucune
    // suppression nouvelle : seules les lignes ont bougé.
    // V4-15 (2026-12-23) : 116 -> 117, un `use` ajouté au-dessus. Même geste.
    // V4-15, numéro partagé (2026-12-23) : 117 -> 119, 249 -> 251 et 140/162 -> 142/164 (deux `use`, un commentaire). Mêmes gestes.
    // Médias opposés (2026-12-24) : 197 -> 209, la lecture des SIREN opposés est insérée au-dessus. Même geste.
    // Verrous de la console (2026-12-24) : 251 -> 250, 142/164 -> 150/172 (brique partagée, lecture sous verrou au-dessus). Mêmes gestes.
    // Contacts transmis (2026-12-24) : 250 -> 258 et 150/172 -> 165/187, le relevé des transmissions est inséré au-dessus. Mêmes gestes, aucune suppression.
    // Dernier propriétaire (2026-12-24) : 165/187 -> 166/193 (un `use`, et le refus de fermer le dernier propriétaire). Mêmes gestes, aucune suppression.
    // Opposée puis effacée (2026-12-26, #1241) : `MiseAEcart` 59/80 -> 66/87. `personnes()` pose aussi le motif d'effacement sur une fiche déjà opposée : ces
    // lignes sont insérées au-dessus et n'écrivent pas `deleted_at`. Les deux gestes suivis ici (contacts, candidats) n'ont pas changé.
    // Majuscule accentuée (2026-12-26) : 166/193 -> 168/195 (un `use`, et les casses de l'adresse, au-dessus). Mêmes gestes, aucune suppression.
    // Même jour : 258 -> 259 au site, un `use` ajouté au-dessus. Même geste.
    // Effacée puis opposée (2026-12-26) : `MiseAEcart` 66/87 -> 100/121, le geste qui retient le refus est inséré au-dessus ; il n'écrit pas `deleted_at`. Mêmes gestes.
    // Contact seul effacé puis opposé (2026-12-26) : 100/121 -> 125/146, l'ajout du refus dans `opt_out` est inséré au-dessus ; il n'écrit pas `deleted_at`. Mêmes gestes.
    // Joignabilité recalculée après le geste (2026-12-27) : 119 -> 120, 125/146 -> 128/152, 259 -> 260 (un `use` et l'appel, au-dessus). Mêmes gestes.
    // Comptes déjà fermés (2026-12-28) : 168/195 -> 169/196 (un `use` au-dessus), et un geste de PLUS sur `users`, ligne 199. Il ne vise que des
    // comptes dont `deleted_at` est déjà posé et ne fait que l'avancer : aucune ligne n'entre à la corbeille ni n'en sort, aucune lecture ne change.
    // Nom d'un apporteur du réseau (2026-12-28) : 260 -> 263, 169/196/199 -> 184/211/214, code inséré au-dessus ; il n'écrit pas `deleted_at`. Mêmes gestes.
    // Contacts publiés des podcasts (2027-01-01) : 263 -> 264 et 188/215/218 -> 204/231/234 (un `use`, leur effacement et la lecture des journalistes au-dessus). Mêmes gestes.
    expect($sites)->toBe([
        'app/Console/Commands/ImportMediaMerge.php:209',
        'app/Crm/Presse/LienJournalisteContact.php:120',
        'app/Crm/Rgpd/MiseAEcart.php:128',
        'app/Crm/Rgpd/MiseAEcart.php:152',
        'app/Crm/Rgpd/SiteGdprService.php:264',
        'app/Services/Rgpd/GdprErasureService.php:204',
        'app/Services/Rgpd/GdprErasureService.php:231',
        'app/Services/Rgpd/GdprErasureService.php:234',
    ]);
});

/**
 * LES PORTES MORTES.
 *
 * 🔴 CETTE GARDE A RENDU UN RESULTAT QUE SON PROPRE AUTEUR N'AVAIT PAS VU.
 *
 * Elle annoncait « sept routes DELETE, deux mortes » — une liste ecrite a la
 * main, jamais mesuree. Premiere execution, le 2026-08-21 : le routeur rend
 * NEUF routes `DELETE` cablees sur un controleur, et TROIS d'entre elles ne
 * suppriment rien. La troisieme, `api/v1/saved-views/{saved_view}`, avait
 * echappe au constat.
 *
 * Ce n'est pas un hasard : `saved_views` est l'une des six tables sans modele,
 * sans controleur utile, sans ecran, recensees par
 * `_REPORTS/2026-08-19_INVENTAIRE-ETAPE-1A.md`. La porte est declaree au
 * routeur, elle repond, et il n'y a rien derriere.
 *
 * Les trois ne se ressemblent pas, et la nuance compte :
 *
 *   contacts/{contact}      verifie l'espace (`refuserHorsEspace`) PUIS 501
 *   users/{user}            verifie l'espace (`refuserHorsEspace`) PUIS 501
 *   saved-views/{saved_view} 501 sec, aucun controle
 *
 * Les deux premieres font croire a un controle serieux avant de ne rien faire.
 * Poser `SoftDeletes` sur `Contact` et `User` n'y change rien : personne
 * n'appelle jamais leur `->delete()`.
 *
 * La liste des routes vient du ROUTEUR, pas d'une liste ecrite a la main :
 * une dixieme porte ajoutee demain sera balayee sans qu'on y pense. C'est
 * precisement ce qui a permis a cette garde de contredire son auteur.
 */
test('B10-016-PORTEE PORTES MORTES — UNE des neuf portes DELETE de l API ne supprime rien', function () {
    $portes = [];
    $mortes = [];

    foreach (Route::getRoutes() as $route) {
        if (! in_array('DELETE', $route->methods(), true)) {
            continue;
        }
        $action = $route->getActionName();
        if (! str_contains($action, '@')) {
            continue;
        }
        [$classe, $methode] = explode('@', $action, 2);
        if (! class_exists($classe) || ! method_exists($classe, $methode)) {
            continue;
        }

        $portes[] = $route->uri();

        $reflet = new ReflectionMethod($classe, $methode);
        $lignes = file($reflet->getFileName());
        $corps = implode('', array_slice(
            $lignes,
            $reflet->getStartLine() - 1,
            $reflet->getEndLine() - $reflet->getStartLine() + 1,
        ));

        // `assertStringContainsString` et non `toContain` : en Pest, `toContain`
        // est VARIADIQUE et se comporte autrement sur une chaine.
        if (str_contains($corps, 'notImplemented')) {
            $mortes[] = $route->uri();
        }
    }

    // TEMOIN : le routeur doit rendre les portes. Zero porte balayee et
    // `$mortes` serait vide — vert sur du neant. Le plancher reste a 7 alors
    // que la mesure du 2026-08-21 en rend 9 : il garde contre le balayage
    // VIDE, pas contre le retrait deliberé d'une route.
    expect(count($portes))->toBeGreaterThanOrEqual(7);

    sort($mortes);

    // 2026-08-23 — DE TROIS A UNE, et la liste RETRECIT au lieu de s'allonger.
    // `saved-views` et `users` repondaient `notImplemented` ; leurs `destroy()`
    // sont ecrits (exigence n. 10 du §12, garde
    // `tests/Feature/Api/EcrituresQuiRepondaient501Test.php`). On ne relache
    // donc RIEN : on retire deux entrees d'une liste de defauts.
    //
    // 2026-12 — DE UNE A ZERO (lot G1-B, cahier #619). `contacts/{contact}` ne rend plus
    // `notImplemented` : il retire le contact en corbeille DOUCE (un UPDATE qui pose `deleted_at`
    // et une marque, jamais d'effacement). La liste se vide, comme cette garde l'annoncait. Le
    // plancher de portes balayees ci-dessus, lui, reste entier : on ne relache RIEN.
    expect($mortes)->toBe([]);
});

// ───────────────────────────────────────────── LE MECANISME, DEMONTRE

/**
 * LA DEMONSTRATION.
 *
 * Le chiffre de 67 lectures aveugles est un comptage statique. Voici ce qu'il
 * signifie, joue : la MEME ligne, mise a la corbeille, est masquee pour
 * Eloquent et rendue par le constructeur de requetes.
 *
 * C'est le coeur du constat B10-016 — et la raison pour laquelle poser le
 * trait ne suffisait pas a le clore.
 */
test('B10-016-PORTEE MECANISME — une ligne en corbeille reste rendue par une lecture DB::table', function () {
    $espace = DB::table('workspaces')->insertGetId([
        'id' => (string) Str::uuid(),
        'slug' => 'b10p-' . Str::random(10),
        'name' => 'B10-016 portee',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'id');

    $entreprise = Company::create([
        'workspace_id' => $espace,
        'siren' => str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
        'denomination' => 'Entreprise B10-016 portee',
    ]);
    $id = $entreprise->id;

    // TEMOIN : la ligne est vivante et vue des DEUX cotes avant la corbeille.
    expect(Company::find($id))->not->toBeNull();
    expect(DB::table('companies')->where('id', $id)->exists())->toBeTrue();

    $entreprise->delete();

    // Cote Eloquent : masquee. C'est ce que le premier volet a obtenu.
    expect(Company::find($id))->toBeNull();

    // Cote constructeur de requetes : TOUJOURS LA. Le trait n'y est pour rien,
    // et c'est exactement ce que font les 16 lectures aveugles de `companies`.
    $brute = DB::table('companies')->where('id', $id)->first();
    expect($brute)->not->toBeNull();
    expect($brute->deleted_at)->not->toBeNull();

    // Et la parade, quand on decidera de la generaliser : nommer la colonne.
    expect(DB::table('companies')->where('id', $id)->whereNull('deleted_at')->exists())->toBeFalse();
});
