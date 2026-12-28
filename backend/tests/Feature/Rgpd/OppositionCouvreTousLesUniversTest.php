<?php

/**
 * 🔴 B15-002 (S1) — « `AntiReinsertionTest` EST VERT ET MESURE LE MAUVAIS OBJET ».
 *
 * Mesure du 2026-08-21, sur `axion_crm_test_lot11` :
 *
 *   1. `AntiReinsertionTest` porte le nom de la garde anti-reinsertion. Il ne
 *      l'exerce jamais : il appelle `DeduplicationService::addOptOut()` seul,
 *      recopie la requete du funnel de SCRAPING (`scope = 'business'`), et
 *      affirme `expect($ligne->scope)->toBe('business')`.
 *   2. Il consacre donc comme CORRECT le reglage exact qui produit B15-001 —
 *      une opposition ecrite dans le seul univers `business` pendant que la
 *      garde du vivier interroge `vivier`.
 *   3. Preuve jouee : le defaut de B15-001 a ete REMIS dans `addOptOut()`
 *      (`$scopes = ['business']`). `AntiReinsertionTest` est reste VERT,
 *      4 / 4, 9 assertions. Une garde qui ne rate pas seulement le defaut :
 *      elle le certifie.
 *
 * ── CE QUE CE FICHIER FERME, ET QUI N'ETAIT GARDE NULLE PART ────────────────
 *
 * `EffacementConsoleAntiReinsertionTest` (constat B15-001, ferme le 2026-08-20)
 * rougit bien sur ce defaut — mais il enumere les deux univers A LA MAIN
 * (`assertContains('vivier', …)`, `assertContains('business', …)`). Le jour ou
 * un troisieme univers entre dans le `CHECK` de la table, aucune des deux
 * gardes ne le verra : c'est la forme exacte du piege « liste ecrite a la
 * main » qui a laisse B15-001 ouvert pendant que son jumeau etait repare.
 *
 * Ici, RIEN n'est enumere a la main :
 *   · les univers sont LUS dans `pg_constraint` (`opt_out_scope_check`) ;
 *   · les points de lecture sont TROUVES par balayage de `app/`.
 * Deux temoins de couverture prouvent que ces deux inventaires savent rendre
 * vide — sans quoi une garde qui ne trouve rien passerait pour verte.
 *
 * Et une TROISIEME porte est mesuree, qu'aucun des deux tests n'atteint :
 * `EligibiliteCampagne::peutRecevoir($email, $scope)`, consultee juste avant
 * chaque envoi. Elle a son propre `where('scope', …)`. Une personne effacee
 * doit y etre refusee dans TOUS les univers, pas seulement dans `business`
 * (qui est la valeur par DEFAUT du parametre — donc celle que tout appelant
 * distrait obtient).
 */

use App\Crm\Taxonomy;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\EligibiliteCampagne;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Les univers d'opposition tels que LA TABLE les autorise.
 *
 * Source de verite : la contrainte de table, pas une constante PHP et pas une
 * liste recopiee dans un test. `pg_get_constraintdef()` rend
 * `CHECK ((scope = ANY (ARRAY['business'::text, 'vivier'::text])))`.
 *
 * @return list<string>
 */
function universAutorisesParLeSchema(string $table): array
{
    $ligne = DB::selectOne(
        'select pg_get_constraintdef(oid) as def from pg_constraint where conname = ?',
        [$table . '_scope_check'],
    );

    if ($ligne === null) {
        return [];
    }

    preg_match_all("/'([a-z_]+)'(?:::text)?/", (string) $ligne->def, $trouves);

    // Lot L4-C — `lettre` est une portée de CANAL, pas un UNIVERS : se
    // désabonner de la lettre ne ferme ni la base commerciale ni le vivier, et
    // un effacement pose une opposition `business` qui bloque déjà tout. On la
    // retire ICI et nulle part ailleurs, par la constante qui la déclare — une
    // portée ajoutée au CHECK sans y être déclarée comme canal reste donc
    // exigée partout, comme avant. Témoin : le test « les portées de canal
    // sont bien dans le CHECK » plus bas.
    $univers = array_values(array_diff(array_unique($trouves[1]), Taxonomy::OPT_OUT_SCOPES_CANAL, Taxonomy::OPT_OUT_SCOPES_RESEAU));
    sort($univers);

    return $univers;
}

/**
 * Les valeurs BRUTES du CHECK, canaux compris — pour le témoin qui prouve que
 * la soustraction ci-dessus retire une valeur qui existe vraiment.
 *
 * @return list<string>
 */
function porteesBrutesDuSchema(string $table): array
{
    $ligne = DB::selectOne(
        'select pg_get_constraintdef(oid) as def from pg_constraint where conname = ?',
        [$table . '_scope_check'],
    );

    if ($ligne === null) {
        return [];
    }

    preg_match_all("/'([a-z_]+)'(?:::text)?/", (string) $ligne->def, $trouves);

    $portees = array_values(array_unique($trouves[1]));
    sort($portees);

    return $portees;
}

/**
 * Les fichiers de `app/` qui interrogent une liste d'opposition EN FILTRANT
 * SUR L'UNIVERS. Balayage, jamais une liste ecrite a la main : c'est
 * precisement une liste ecrite a la main qui a laisse la porte du vivier
 * ouverte pendant que celle du site etait reparee (motif A-011).
 *
 * @return list<string>
 */
function fichiersQuiFiltrentUneOpposition(): array
{
    $racine = base_path('app');
    $trouves = [];

    $parcours = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($parcours as $fichier) {
        if (! $fichier->isFile() || $fichier->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($fichier->getPathname());

        // Le fichier nomme-t-il une table d'opposition ?
        if (preg_match("/'(opt_out|email_suppressions)'/", $source) !== 1) {
            continue;
        }

        // Et filtre-t-il sur l'univers ? On accepte les deux ecritures du
        // depot : `->where('scope', …)` et `->where($table . '.scope', …)`.
        if (preg_match("/->where\(\s*[^,\n]*scope['\"]/", $source) !== 1) {
            continue;
        }

        $trouves[] = str_replace('\\', '/', substr($fichier->getPathname(), strlen(base_path()) + 1));
    }

    sort($trouves);

    return $trouves;
}

/**
 * Les ENUMERATIONS COMPLETES des univers ecrites a la main dans `app/`.
 *
 * On ne retient qu'une liste qui nomme A LA FOIS `business` ET `vivier` : une
 * telle liste PRETEND enumerer les univers, et doit donc suivre le schema. Un
 * branchement par univers (`in_array($scope, ['both', 'business'], true)`) n'en
 * est pas une, et n'a pas a contenir les autres.
 *
 * Aucune liste de fichiers ici : c'est precisement une liste de fichiers ecrite
 * a la main qui a laisse B15-001 ouvert pendant que son jumeau etait repare.
 *
 * @return array<string, list<string>> emplacement => valeurs enumerees
 */
function enumerationsCompletesDesUnivers(): array
{
    $racine = base_path('app');
    $trouvees = [];

    $parcours = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($parcours as $fichier) {
        if (! $fichier->isFile() || $fichier->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($fichier->getPathname());
        $lignes = explode("\n", $source);

        foreach ($lignes as $numero => $ligne) {
            if (preg_match_all("/\[[^\[\]]*'business'[^\[\]]*\]/", $ligne, $listes) === 0) {
                continue;
            }

            foreach ($listes[0] as $liste) {
                if (! str_contains($liste, "'vivier'")) {
                    continue;
                }

                preg_match_all("/'([a-z_]+)'/", $liste, $valeurs);

                $chemin = str_replace('\\', '/', substr($fichier->getPathname(), strlen(base_path()) + 1));
                $trouvees[$chemin . ':' . ($numero + 1)] = array_values($valeurs[1]);
            }
        }
    }

    ksort($trouvees);

    return $trouvees;
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. LES DEUX INVENTAIRES — et la preuve qu'ils savent rendre vide
// ─────────────────────────────────────────────────────────────────────────────

test('B15-002 — les univers d’opposition sont LUS dans le schema, jamais recopies', function () {
    $univers = universAutorisesParLeSchema('opt_out');

    // Temoin de couverture : si la requete ou l'expression reguliere cassait,
    // la liste serait vide et TOUTES les boucles de ce fichier tourneraient a
    // zero tour — vertes, et aveugles. On exige donc un plancher.
    expect($univers)->not->toBeEmpty('l’inventaire des univers est vide : le balayage du schema ne mesure plus rien');
    expect(count($univers))->toBeGreaterThanOrEqual(2);

    // Le chiffre du jour, fige. S'il bouge, ce n'est pas une regression : c'est
    // une decision a porter dans `UNIVERS_OPPOSITION` et dans les trois portes.
    expect($univers)->toBe(['business', 'vivier']);
});

test('L4-C — les portées de CANAL retirées de l’inventaire des univers sont bien dans le CHECK', function () {
    // Sans ce témoin, une constante `OPT_OUT_SCOPES_CANAL` qui nommerait une
    // valeur inexistante — ou qui en avalerait une vraie — passerait inaperçue.
    $brutes = porteesBrutesDuSchema('opt_out');

    foreach (array_merge(Taxonomy::OPT_OUT_SCOPES_CANAL, Taxonomy::OPT_OUT_SCOPES_RESEAU) as $canal) {
        $this->assertContains($canal, $brutes, "la portée de canal « {$canal} » n’est pas dans opt_out_scope_check");
    }

    // Et la soustraction ne retire QUE les canaux.
    expect(array_values(array_diff($brutes, Taxonomy::OPT_OUT_SCOPES_CANAL, Taxonomy::OPT_OUT_SCOPES_RESEAU)))
        ->toBe(universAutorisesParLeSchema('opt_out'));
});

test('B15-002 — TEMOIN : le lecteur de schema rend VIDE sur une contrainte absente', function () {
    // Sans ce temoin, un lecteur qui renverrait une constante passerait le test
    // precedent en ne lisant jamais la base.
    expect(universAutorisesParLeSchema('table_qui_nexiste_pas'))->toBe([]);
});

test('B15-002 — la constante du code ne peut pas diverger du CHECK de la table', function () {
    $constante = DeduplicationService::UNIVERS_OPPOSITION;
    sort($constante);

    // `addOptOut()` boucle sur cette constante. Si un univers entrait dans le
    // CHECK sans entrer ici, un effacement laisserait sa porte ouverte — et
    // c'est exactement B15-001, un cran plus loin.
    expect($constante)->toBe(universAutorisesParLeSchema('opt_out'));
});

test('B15-002 — l’inventaire des points de lecture est BALAYE, jamais recopie', function () {
    $fichiers = fichiersQuiFiltrentUneOpposition();

    // Temoin de couverture : un balayage qui ne trouve rien doit rougir.
    expect($fichiers)->not->toBeEmpty('le balayage de `app/` ne trouve plus aucun filtre d’univers : il ne mesure plus rien');

    // Les six points mesures le 2026-08-21. Un septieme qui apparait n'est pas
    // une faute : c'est un rappel qu'il faut verifier que l'effacement couvre
    // l'univers qu'il interroge, puis remonter le chiffre ici.
    // Lot L4-C (2026-09-24) : +2. `PersonnesIngestService` lit `business`
    // (opposition générale) et `lettre` (canal) ; `Personnes\Abonnements` lit
    // `business` (éligibilité et export). Ni l'un ni l'autre ne lit le vivier,
    // qui n'a aucune personne de la lettre — et l'effacement couvre bien la
    // table `personnes` (SiteGdprService, GdprErasureService).
    // PR #261 (2026-09-29) : +1. `crm:emails:verifier` lit `email_suppressions`
    // (rebond dur seul) dans l'univers de l'espace vérifié — `vivier` pour
    // l'espace des candidats, `business` sinon — pour ne jamais ramener à
    // `valid` une adresse qui a rebondi. Il n'écrit rien dans ces tables ; la
    // liste elle-même est couverte par l'effacement (`ListeSuppression`).
    // Chantier D (2026-10-01) : +1. `Joignabilite::interditesParmi` lit
    // `opt_out` et `email_suppressions` dans l'UNIVERS DE L'ESPACE calculé
    // (`Joignabilite::universDe` : `vivier` pour l'espace des candidats,
    // `business` sinon — la règle de `crm:emails:verifier`) — la même question
    // que `EligibiliteCampagne::peutRecevoir`, posée par lot (tests d'accord et
    // d'univers). Il n'écrit rien dans ces tables.
    // Harmonisation presse (2026-09-30, #264) : +1.
    // `Presse\LienJournalisteContact` ÉCRIT l'opposition d'un journaliste en
    // portée `business` et lit `opt_out` dans cette même portée, pour ne pas
    // doubler une ligne (idempotence). L'effacement couvre `opt_out` comme
    // avant (il n'efface jamais une opposition).
    // Synchro du dossier client de la console (2026-10-25) : +1.
    // `DossierClientIngest` lit `opt_out` en portée `business` pour ne jamais
    // créer ni modifier une personne opposée (l'opposition gagne). Il n'écrit
    // rien dans cette table, et ne lit pas le vivier.
    // Téléphones FINESS des officines (2026-10-26) : +1.
    // `Pharmacies\TelephonesFiness` lit `opt_out` en portée `business` pour ne
    // jamais poser un téléphone en opposition sur une fiche. Il n'écrit rien
    // dans cette table, et ne lit pas le vivier.
    // Filet modifié : pourquoi (2026-12-24) : -1. `Pharmacies\TelephonesFiness` ne lit plus ces tables lui-même : il passe par
    // `GardeCoordonnees` et `NumeroOppose`, qui lisent davantage de listes.
    // STOP-T4-CRM (2026-11-14) : +1. `Outbound\OppositionSortante` LIT `opt_out`
    // (portée business ou vivier, passée par l'appelant) pour ne signaler au site
    // que les oppositions nées au CRM (liste blanche de sources). Il n'écrit rien
    // dans cette table et n'en efface jamais une ligne.
    // R13 (2026-11-14) : +1. `Envoi\Conformite\RegistreOppositionManuel` LIT `opt_out` en portée
    // `business` (jamais le vivier) avant d'y ajouter l'adresse inscrite à la main, pour ne pas doubler
    // une ligne existante — notamment celle née du site, dont la source garde l'anti-boucle (STOP-T4).
    // Il n'efface ni ne modifie jamais une ligne de cette table.
    // G4-API (2026-11-14) : +1. `Crm\Opposition\StatutOpposition` LIT `opt_out` et `email_suppressions`
    // en portée `business` (jamais le vivier), par lot, pour afficher « opposée » dans le CRM. Lecture
    // seule : il n'écrit, n'efface ni n'émet rien vers le site.
    // Filet modifié : pourquoi — VERDICTS-CODE-1 (2026-11-16) : +1. `Envoi\Verdicts\VerificateurInterne` LIT
    // `email_suppressions` en portée `business` (jamais le vivier), motif `hard_bounce` seul, pour classer une
    // adresse déjà rebondie `invalide/rebond_dur`. Lecture seule : il n'écrit, n'efface ni ne modifie rien ;
    // l'effacement couvre la liste elle-même (`ListeSuppression`), et la porte refuse toujours opposition et plainte.
    // Filet modifié : pourquoi — C3 (#784, 2026-11-18) : +1. `crm:personnes-rattacher-depuis-dossiers` LIT
    // `opt_out` en portée `business` (jamais le vivier) pour ne jamais lier ni solder une personne opposée
    // (même garde que C1 dans `DossierClientIngest`). Lecture seule : il n'écrit, n'efface ni ne modifie rien
    // dans cette table ; l'effacement couvre `personnes` comme avant. À blanc par défaut.
    // Filet modifié : pourquoi — V2-46/47 (#883, 2026-12-16) : +1. `Crm\Collecte\OppositionParCanal` LIT `opt_out`
    // (adresse et téléphone, même vérification que les campagnes) avant d'accepter une fiche collectée. Lecture
    // seule : il n'écrit, n'efface ni ne modifie rien dans cette table.
    // Filet modifié : pourquoi — V2-49 (#922, 2026-12-17) : +1. `Crm\Campagnes\Segments` LIT `opt_out` et
    // `email_suppressions` en portée `business` (jamais le vivier), par empreinte, pour EXCLURE d'un segment toute
    // fiche opposée sur le canal choisi. Lecture seule : il n'écrit, n'efface ni ne modifie rien dans ces tables.
    // Filet modifié : pourquoi — V3-06 : +1. `Crm\Ingest\DeclarationApporteurIngest` LIT `opt_out` (adresse et
    // téléphone, portée `business`, même requête que `DossierClientIngest`) : une personne opposée n'est ni créée ni
    // modifiée par une déclaration d'apporteur. Lecture seule : il n'écrit, n'efface ni ne modifie rien dans cette table.
    // Filet modifié : pourquoi — MC-03 : +1. `Crm\Ingest\ReseauEnrichissementIngest` LIT `opt_out` par TÉLÉPHONE seulement
    // (portée `business`) ; l'adresse et le SIREN passent par `StatutOpposition`. Une personne opposée n'est jamais mise en
    // file. Lecture seule : il n'écrit, n'efface ni ne modifie rien dans cette table.
    // Filet modifié : pourquoi — Lot 3 F5 (#982, 2026-12-22) : +1. `Crm\Fiche\CanauxContact` LIT `opt_out` en portées
    // `lettre` et `reseau`, par empreinte, pour afficher l'état de chaque canal. L'effacement n'écrit PAS ces deux portées
    // (il pose `business` et `vivier`) : le service oppose donc lui-même tous les canaux d'une personne effacée ou en
    // art. 21 (prouvé dans `CanauxContactTest`). Lecture seule : il n'écrit, n'efface ni ne modifie rien dans cette table.
    // Filet modifié : pourquoi — V2-04 (#1035, 2026-12-23) : -1. `Crm\Collecte\OppositionParCanal` ne filtre plus aucun univers :
    // son contrôle du téléphone est passé à `Crm\Collecte\NumeroOppose`, qui lit `opt_out` dans TOUTES les portées (un refus du
    // vivier ferme aussi un prospect, prouvé dans `ProspectsOppositionNumeroTest`). Plus protecteur, jamais moins.
    // Filet modifié : pourquoi — V4-03 (#1026, 2026-12-23) : +1. `Crm\EspaceApporteur\OppositionsEntreprise` LIT `opt_out`
    // (`business`, `lettre`, `reseau`) et `email_suppressions` (`business`) par la seule empreinte d'une adresse, pour écarter de
    // l'annuaire une fiche reliée à une personne opposée. L'effacement pose `business`, donc y est vu. Lecture seule : il n'écrit,
    // n'efface ni ne modifie rien dans ces tables, et ne lit pas le vivier.
    // Filet modifié : pourquoi — V2-26 (#1073, 2026-12-23) : +1. `crm:outbound-rattraper` LIT `opt_out` en portées `business`, `vivier` et
    // `reseau`, par empreinte, pour retrouver les oppositions générales d'un apporteur restées sans ligne `reseau`. L'effacement pose
    // `business` et `vivier`, donc y est vu. La commande n'écrit pas elle-même : `Outbound\OppositionSortante`, déjà inscrit, AJOUTE
    // désormais la ligne `reseau` d'une opposition générale (jamais de modification ni de suppression).
    // Filet modifié : pourquoi — MC-08 (2026-12-24) : +1. `Outbound\RattrapageTransmissions` LIT `opt_out` en portée `business`, par empreinte, pour
    // retrouver l'opposition d'une personne transmise par un apporteur que la file a manquée. L'effacement pose `business`, donc y est vu. Lecture
    // seule : il n'écrit, n'efface ni ne modifie rien dans cette table, et ne lit pas le vivier (une transmission n'y entre jamais).
    // Filet modifié : pourquoi — reprise après restauration (#1214, 2026-12-25) : +1. `Envoi\Restauration\RejeuRefus` LIT `opt_out` et
    // `email_suppressions`, dans la portée que porte la ligne reprise du journal (toutes les portées), pour ne pas doubler un refus déjà en base
    // avant de le remettre. Il ne fait qu'ajouter : il n'efface ni ne modifie aucune ligne de ces tables.
    // Filet modifié : pourquoi — effacée puis opposée (#1255, 2026-12-26) : +1. `Crm\Rgpd\MiseAEcart` LIT `opt_out` en portée `business`, par empreinte, pour
    // savoir si une adresse n'y est que par un effacement ; il AJOUTE alors une ligne qui dit le refus. L'effacement pose `business`, donc y est vu.
    // Il n'efface ni ne modifie aucune ligne de cette table, et ne lit pas le vivier.
    // Filet modifié : pourquoi — reprise des numéros (suite de #1366, 2026-12-28) : +1. `Crm\Rgpd\PreuveNumeros` LIT `opt_out` en portée `business`, par
    // empreinte, pour ne relancer que ce qui est encore opposé. L'effacement pose `business`, donc y est vu. Lecture seule.
    expect($fichiers)->toBe([
        'app/Console/Commands/CrmEmailsVerifier.php',
        'app/Console/Commands/CrmOutboundRattraper.php',
        'app/Console/Commands/CrmPersonnesRattacherDepuisDossiers.php',
        // Filet modifié : pourquoi. Nouveau point de lecture (rebonds observés), portée « business » seule, déjà couverte par
        // l'effacement. La lecture n'écrit rien ; seul « --appliquer » ajoute des rebonds durs, par ListeSuppression. Rien n'est effacé.
        'app/Console/Commands/EnvoiRebondsObserves.php',
        'app/Crm/Campagnes/Segments.php',
        'app/Crm/EspaceApporteur/OppositionsEntreprise.php',
        'app/Crm/Fiche/CanauxContact.php',
        'app/Crm/Ingest/DeclarationApporteurIngest.php',
        'app/Crm/Ingest/DossierClientIngest.php',
        'app/Crm/Ingest/PersonnesIngestService.php',
        'app/Crm/Ingest/ReseauEnrichissementIngest.php',
        'app/Crm/Ingest/SiteSyncIngestService.php',
        'app/Crm/Joignabilite/Joignabilite.php',
        'app/Crm/Opposition/StatutOpposition.php',
        'app/Crm/Outbound/OppositionSortante.php',
        'app/Crm/Outbound/RattrapageTransmissions.php',
        'app/Crm/Personnes/Abonnements.php',
        'app/Crm/Presse/LienJournalisteContact.php',
        'app/Crm/Rgpd/MiseAEcart.php',
        'app/Crm/Rgpd/PreuveNumeros.php',
        'app/Crm/Rgpd/SiteGdprService.php',
        'app/Crm/Scraping/ScrapedRecordIngestService.php',
        'app/Envoi/Conformite/RegistreOppositionManuel.php',
        'app/Envoi/Restauration/RejeuRefus.php',
        'app/Envoi/Verdicts/VerificateurInterne.php',
        'app/Services/Dedup/DeduplicationService.php',
        'app/Support/EligibiliteCampagne.php',
        'app/Support/ListeSuppression.php',
    ]);
});

test('B15-002 — TEMOIN : le balayage rend VIDE quand on lui donne un arbre sans code', function () {
    // Le meme balayage, applique a un dossier qui ne contient aucun `.php`
    // metier. S'il rendait quand meme six fichiers, il ne lirait pas le disque.
    $racine = base_path('storage/framework');
    $trouves = 0;

    if (is_dir($racine)) {
        $parcours = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($parcours as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php'
                && preg_match("/'(opt_out|email_suppressions)'/", (string) file_get_contents($fichier->getPathname())) === 1) {
                $trouves++;
            }
        }
    }

    expect($trouves)->toBe(0);
});

test('B15-002 — aucune enumeration ecrite a la main ne peut oublier un univers du schema', function () {
    $enumerations = enumerationsCompletesDesUnivers();
    $univers = universAutorisesParLeSchema('opt_out');

    expect($univers)->not->toBeEmpty();

    // Temoin de couverture : le depot en porte plusieurs — `UNIVERS_OPPOSITION`,
    // `ConsentOutboundRecorder::SCOPES`, la liste fermee du controleur du canal
    // interne. Si le balayage n'en trouve plus, il ne mesure plus rien.
    expect(count($enumerations))->toBeGreaterThanOrEqual(
        3,
        'le balayage ne trouve plus les enumerations d’univers de `app/` : il ne mesure plus rien',
    );

    foreach ($enumerations as $emplacement => $valeurs) {
        foreach ($univers as $u) {
            $this->assertContains(
                $u,
                $valeurs,
                "{$emplacement} enumere les univers et oublie « {$u} » : cette porte ne connait pas tout ce que la table autorise",
            );
        }
    }
});

test('B15-002 — TEMOIN : le balayage des enumerations ne rend rien sur un arbre sans code', function () {
    // Il lit le disque, il ne rend pas une constante. Sans ce temoin, un
    // balayage cable en dur passerait le test precedent.
    $racine = base_path('storage/framework');
    $trouvees = 0;

    if (is_dir($racine)) {
        $parcours = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($parcours as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php'
                && preg_match("/\[[^\[\]]*'business'[^\[\]]*'vivier'[^\[\]]*\]/", (string) file_get_contents($fichier->getPathname())) === 1) {
                $trouvees++;
            }
        }
    }

    expect($trouvees)->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. LE DEFAUT — un effacement doit fermer TOUTES les portes que le schema ouvre
// ─────────────────────────────────────────────────────────────────────────────

test('🔴 B15-002 — un effacement console oppose la personne dans CHAQUE univers du schema', function () {
    $courriel = 'tous.univers@example.invalid';

    app(GdprErasureService::class)->erase($courriel);

    $univers = universAutorisesParLeSchema('opt_out');
    expect($univers)->not->toBeEmpty();

    $inscrits = DB::table('opt_out')
        ->where('email_hash', hash('sha256', $courriel))
        ->pluck('scope')
        ->all();

    foreach ($univers as $u) {
        // `assertContains` et non `expect()->toContain()` : ce dernier est
        // VARIADIQUE chez Pest — un message passe en second argument
        // deviendrait une aiguille de plus, et la garde rougirait toujours.
        $this->assertContains(
            $u,
            $inscrits,
            "aucune opposition dans l'univers « {$u} » : la porte de cet univers reste ouverte apres un effacement",
        );
    }
});

test('🔴 B15-002 — apres un effacement, la porte des CAMPAGNES est fermee dans CHAQUE univers', function () {
    // La troisieme porte, qu'aucune des deux gardes existantes n'atteint.
    // `peutRecevoir()` a son propre `where('scope', …)` et son parametre vaut
    // `'business'` par DEFAUT : une campagne vivier qui oublie l'argument
    // interroge le mauvais univers, et une campagne vivier qui le passe
    // n'aurait rien vu tant que l'effacement n'ecrivait que `business`.
    $courriel = 'campagne.fermee@example.invalid';

    app(GdprErasureService::class)->erase($courriel);

    foreach (universAutorisesParLeSchema('opt_out') as $u) {
        expect(EligibiliteCampagne::peutRecevoir($courriel, $u))->toBeFalse(
            "une campagne « {$u} » peut encore ecrire a une personne effacee",
        );
    }
});

test('B15-002 — TEMOIN : une adresse jamais effacee reste joignable dans chaque univers', function () {
    // Sans ce temoin, une garde qui refuserait TOUT LE MONDE passerait les deux
    // tests ci-dessus et paraitrait avoir ferme le constat.
    app(GdprErasureService::class)->erase('quelquun@example.invalid');

    $univers = universAutorisesParLeSchema('opt_out');
    expect($univers)->not->toBeEmpty();

    foreach ($univers as $u) {
        expect(EligibiliteCampagne::peutRecevoir('quelquundautre@example.invalid', $u))->toBeTrue(
            "l’instrument refuse une adresse jamais opposee dans l’univers « {$u} » : il ne discrimine rien",
        );
    }

    expect(DB::table('opt_out')->where('email_hash', hash('sha256', 'quelquundautre@example.invalid'))->exists())
        ->toBeFalse();
});
