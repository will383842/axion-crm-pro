<?php

namespace App\Console\Commands;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\FichesProtegees;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\FiltreMetier;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\TelephoneSiteVerifie;
use App\Crm\Sites\VerificationSite;
use App\Crm\Taxonomy;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\EligibiliteCampagne;
use App\Support\WorkspaceContext;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use stdClass;
use Throwable;

/**
 * LE TÉLÉPHONE AFFICHÉ SUR LES SITES VÉRIFIÉS, PAR LOTS (V3-16). Règles :
 * `TelephoneSiteVerifie`. Modèle : `crm:entreprises:email-site-verifie` —
 * mêmes pages (preuve et au plus 2 « contact »), même lecteur (robots.txt,
 * garde SSRF, redirections revérifiées), même verrou, même fenêtre, curseur
 * persistant propre à ce traitement.
 *
 * ── L'ÉCRITURE ───────────────────────────────────────────────────────────
 *
 *   - `phone` VIDE, non déclaré, fiche non protégée → écrit, avec
 *     `field_origins.phone` = `site-verifie` et la trace
 *     `signals.telephone_site_verifie` (page et date, jamais le numéro) ;
 *   - sinon → PROPOSITION (`Propositions::proposerAutomatisme`), fiche INTACTE.
 *     Rien si la fiche porte déjà l'un des numéros du site.
 *
 * Jamais un numéro opposé : `NumeroOppose` (opt_out toutes portées, registres
 * des oppositions), contact de la fiche qui refuse les appels ; ni rien sur une
 * fiche dont le téléphone est opposé, ou dont l'adresse est opposée ou sur la
 * liste de suppression (même règle que `ContactsOsmSiret`). Sans clé
 * d'empreinte, on ne peut pas le savoir : refus de démarrer.
 *
 * Interrupteur `CRM_RECHERCHE_SITE_ACTIVE` (éteint par défaut) : sans lui,
 * seul `--dry-run` est possible (sites lus, RIEN n'est écrit). `GardeDisque`
 * avant chaque paquet (code 4). Rapport chiffré : ni numéro ni domaine.
 *
 * ⛔ Pas au calendrier : lancement à la main.
 */
class CrmEntreprisesTelephoneSiteVerifie extends Command
{
    protected $signature = 'crm:entreprises:telephone-site-verifie
                            {--dry-run : Essai à blanc : les sites sont lus, rien n\'est écrit (ni numéro, ni proposition, ni curseur)}
                            {--metier= : Seulement les fiches de ce métier (clé, ex. experts-comptables) ; curseur propre au métier}
                            {--limite= : Ne traiter que N fiches au plus}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris (19:00 au plus sans --forcer)}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--depuis-debut : Repartir du début (le curseur revient à 0)}
                            {--paquet=40 : Fiches par paquet et par transaction (1 à 200)}
                            {--concurrence=3 : Requêtes HTTP simultanées au plus (1 à 6)}
                            {--delai-domaine-ms=1500 : Attente minimale entre deux requêtes d\'un même domaine (1000 à 60000)}
                            {--timeout=5 : Délai d\'attente d\'une requête, en secondes (1 à 10)}';

    protected $description = 'Relève le téléphone affiché sur les sites vérifiés (SIREN prouvé), par lots, avec reprise au curseur. N\'écrase rien.';

    /** Le verrou de `crm:entreprises:verifier-sites` : un seul traitement lourd de sites à la fois. */
    private const VERROU = 'crm:entreprises:verifier-sites:';

    /** Libellés du rapport, dans l'ordre d'affichage. */
    private const LIBELLES = [
        'fiches_lues' => 'fiches lues',
        'personnes' => 'ignorées (entreprise individuelle ou forme inconnue : donnée personnelle)',
        'sites_lus' => 'sites lus',
        'pages_lues' => 'pages lues (preuve et contact)',
        'numeros' => 'numéros retenables trouvés',
        'rejet_surtaxe' => 'rejetés : surtaxé',
        'rejet_hebergeur' => 'rejetés : hébergeur du site',
        'rejet_tiers' => 'rejetés : prestataire ou autorité',
        'rejet_fax' => 'rejetés : fax',
        'rejet_exemple' => 'rejetés : exemple',
        'rejet_opposition' => 'rejetés : opposition',
        'ecrits' => 'numéros écrits',
        'conflits' => 'conflits → propositions',
        'deja_proposees' => 'conflits déjà proposés',
        'identiques' => 'identiques à la valeur en place',
        'sans_numero' => 'fiches sans numéro retenu',
        'redirections' => 'pages refusées (redirection hors domaine)',
        'robots' => 'pages ignorées (robots.txt)',
        'injoignables' => 'pages injoignables',
        'marqueur_autre_site' => 'ignorées (marqueur d\'un autre site)',
        'plateformes' => 'ignorées (site sur une plateforme partagée)',
        'ecartes' => 'écartées (fiche modifiée pendant la lecture)',
        'erreurs' => 'erreurs',
        'paquets' => 'paquets validés',
    ];

    /** @var array<string, int> */
    private array $bilan = [];

    private string $workspaceId = '';

    private bool $dryRun = false;

    private Propositions $propositions;

    public function handle(Propositions $propositions): int
    {
        $this->propositions = $propositions;
        $this->dryRun = (bool) $this->option('dry-run');
        if (! FiltreMetier::valide($this->option('metier'))) {
            return $this->refus(FiltreMetier::REFUS);
        }
        $limite = $this->entier('limite', 1, PHP_INT_MAX);
        $paquet = $this->entier('paquet', 1, 200);
        $concurrence = $this->entier('concurrence', 1, 6);
        $delai = $this->entier('delai-domaine-ms', 1000, 60000);
        $timeout = $this->entier('timeout', 1, 10);
        $jusqua = $this->option('jusqua');
        if ($limite === false || ! is_int($paquet) || ! is_int($concurrence) || ! is_int($delai) || ! is_int($timeout)
            || ($jusqua !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $jusqua) !== 1)) {
            return $this->refus('Options invalides (--limite ≥ 1, --paquet 1 à 200, --concurrence 1 à 6, --delai-domaine-ms 1000 à 60000, --timeout 1 à 10, --jusqua HH:MM).');
        }
        if (! $this->dryRun && ! (bool) config('crm.enrichissement.recherche_site_active', false)) {
            return $this->refus('Refus d\'écrire : interrupteur éteint (CRM_RECHERCHE_SITE_ACTIVE=false). Seul --dry-run est possible.');
        }
        try {
            EmpreinteTelephone::exigerCle();
        } catch (Throwable $e) {
            return $this->refus('Refus de démarrer, oppositions illisibles. ' . $e->getMessage());
        }
        $maintenant = Carbon::now(VerificationSite::FUSEAU);
        $forcer = (bool) $this->option('forcer');
        if (! $forcer && ($raison = VerificationSite::horsFenetre($maintenant)) !== null) {
            return $this->refus("Refus de démarrer : hors fenêtre ({$raison}). --forcer pour un essai.");
        }
        $fin = $this->heureDArret($maintenant, $jusqua === null ? null : (string) $jusqua, $forcer);
        $workspaceId = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))
            ->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            return $this->refus('Espace business introuvable.');
        }
        $this->workspaceId = (string) $workspaceId;

        return WorkspaceContext::run($this->workspaceId, function () use ($limite, $paquet, $concurrence, $delai, $timeout, $fin): int {
            $verrou = self::VERROU . $this->workspaceId;
            if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [$verrou])->ok) {
                return $this->refus('Un autre traitement des sites est en cours (vérification ou relevé) : refus.');
            }
            try {
                return $this->parcourir($limite, $paquet, new LecturePageAccueil($concurrence, $timeout, $delai, static function (int $ms): void {
                    if ($ms > 0) {
                        Sleep::usleep($ms * 1000);
                    }
                }, CrmEntreprisesVerifierSites::USER_AGENT), $fin);
            } finally {
                DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
            }
        });
    }

    private function parcourir(?int $limite, int $paquet, LecturePageAccueil $lecteur, ?CarbonInterface $fin): int
    {
        $metier = $this->option('metier');
        $cle = TelephoneSiteVerifie::TRAITEMENT . FiltreMetier::suffixeCurseur($metier);
        $disque = app()->bound(GardeDisque::class) ? app(GardeDisque::class) : GardeDisque::depuisConfig();
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
        $debut = (bool) $this->option('depuis-debut');
        if ($debut && ! $this->dryRun) {
            CurseurTraitement::remettreAZero($this->workspaceId, $cle);
        }
        $depart = $curseur = $debut ? 0 : (CurseurTraitement::lire($this->workspaceId, $cle) ?? 0);
        $plafond = (int) (DB::selectOne('SELECT max(id) AS m FROM companies WHERE workspace_id = ?', [$this->workspaceId])->m ?? 0);
        $avant = $this->compterFiches($depart, $plafond);
        $code = self::SUCCESS;
        try {
            while (true) {
                if ($fin !== null && Carbon::now(VerificationSite::FUSEAU)->greaterThanOrEqualTo($fin)) {
                    $this->warn('Arrêt à l\'heure demandée : reprise au curseur au prochain lancement.');
                    break;
                }
                if ($disque->doitArreter()) {
                    $this->error('Arrêt : disque utilisé à plus de ' . GardeDisque::SEUIL_POURCENT . ' % (ou illisible).');
                    Log::warning('crm:entreprises:telephone-site-verifie arrêt disque');
                    $code = GardeDisque::CODE_SORTIE;
                    break;
                }
                $combien = $limite === null ? $paquet : min($paquet, $limite - $this->bilan['fiches_lues']);
                if ($combien <= 0) {
                    break;
                }
                [$sql, $liaisons] = TelephoneSiteVerifie::selectionSql($this->workspaceId, $curseur, $combien, $metier);
                $fiches = array_values(DB::select($sql, $liaisons));
                if ($fiches === []) {
                    $this->line('Parcours terminé (--depuis-debut pour le reprendre).');
                    break;
                }
                $this->traiterPaquet($fiches, $lecteur, $cle);
                $curseur = (int) $fiches[count($fiches) - 1]->id;
            }
        } catch (Throwable $e) {
            $this->error('INTERROMPU : ' . $e::class . ". Les paquets validés restent ; reprise au curseur (fiche {$curseur}).");
            Log::error('crm:entreprises:telephone-site-verifie interrompu', ['exception' => $e::class, 'curseur' => $curseur]);
            $code = self::FAILURE;
        }
        $apres = $this->compterFiches($depart, $plafond);

        Log::info('crm.entreprises.telephone_site_verifie', $this->bilan + [
            'dry_run' => $this->dryRun, 'metier' => $metier, 'curseur' => $curseur, 'lignes_avant' => $avant['toutes'], 'lignes_apres' => $apres['toutes'],
        ]);
        $this->info($this->dryRun
            ? '[À BLANC] les sites ont été lus, rien n\'a été écrit (ni numéro, ni proposition, ni curseur) : les compteurs disent ce qui l\'aurait été.'
            : 'Relevé appliqué.');
        $this->table(['compteur', 'nombre'], array_map(fn (string $k, string $l): array => [$l, $this->bilan[$k]], array_keys(self::LIBELLES), self::LIBELLES));
        $this->line("Curseur : fiche {$depart} → fiche {$curseur}" . ($metier !== null ? " (métier {$metier})" : '') . '.');
        if ($avant !== $apres) {
            $this->error("Comptage des fiches DIFFÉRENT : {$avant['toutes']} avant, {$apres['toutes']} après ({$avant['vivantes']} → {$apres['vivantes']} vivantes). Ce traitement n'en crée ni n'en supprime : à examiner.");

            return self::FAILURE;
        }
        $this->line("Comptage des fiches : identique ({$avant['toutes']} avant, {$apres['toutes']} après ; {$apres['vivantes']} vivantes).");

        return $code;
    }

    /** @param  list<stdClass>  $fiches */
    private function traiterPaquet(array $fiches, LecturePageAccueil $lecteur, string $cle): void
    {
        $delta = [];
        // 1. Réseau et oppositions HORS transaction.
        $aLire = array_values(array_filter($fiches, function (stdClass $f) use (&$delta): bool {
            $this->compter($delta, 'fiches_lues');

            return $this->preparer($f, $delta);
        }));
        $this->lirePages($aLire, $lecteur, $delta);
        foreach ($aLire as $f) {
            $f->choisi = null;
            try {
                $f->choisi = $f->lu ? $this->choisir($f, $delta) : null;
            } catch (Throwable $e) {
                Log::warning('crm:entreprises:telephone-site-verifie choix en erreur', ['fiche' => (int) $f->id, 'exception' => $e::class]);
                $this->compter($delta, 'erreurs');
            }
        }

        // 2. Une transaction par paquet, curseur compris. À blanc : ni écriture ni transaction.
        if (! $this->dryRun) {
            DB::beginTransaction();
        }
        try {
            foreach ($aLire as $f) {
                if ($f->choisi === null) {
                    continue;
                }
                try {
                    $this->compter($delta, $this->decider($f, $f->choisi));
                } catch (Throwable $e) {
                    Log::warning('crm:entreprises:telephone-site-verifie écriture en erreur', ['fiche' => (int) $f->id, 'exception' => $e::class]);
                    $this->compter($delta, 'erreurs');
                }
            }
            if (! $this->dryRun) {
                CurseurTraitement::ecrire($this->workspaceId, $cle, (int) $fiches[count($fiches) - 1]->id);
                DB::commit();
            }
        } catch (Throwable $e) {
            if (! $this->dryRun) {
                DB::rollBack();
            }

            throw $e;
        }
        foreach ($delta as $k => $n) {
            $this->bilan[$k] += $n;
        }
        $this->bilan['paquets']++;
    }

    /**
     * La fiche est-elle à lire ? Pose `cible`, `preuve`, `numeros` et `lu`.
     *
     * @param  array<string, int>  $delta
     */
    private function preparer(stdClass $f, array &$delta): bool
    {
        $metadata = json_decode((string) $f->metadata, true);
        $metadata = is_array($metadata) ? $metadata : [];
        $f->metadata = null;
        $f->cible = LecturePageAccueil::cible((string) $f->website);
        $f->preuve = EmailSiteVerifie::PREUVE_SOURCE_FIABLE;
        $f->numeros = [];
        $f->lu = false;
        // Le numéro d'une personne n'est jamais relevé : ses pages ne sont pas demandées.
        $ignoree = SelectionEnrichissement::estPersonnePhysique($metadata, $f->legal_form) ? 'personnes' : null;
        if ($ignoree === null && SiteFiable::marqueurVerifie($metadata)) {
            // Le marqueur doit parler de CE site : un site changé depuis n'a pas été prouvé.
            $marqueur = $metadata[SiteFiable::CLE];
            $f->preuve = is_string($marqueur['preuve'] ?? null) ? $marqueur['preuve'] : VerificationSite::PREUVE_MENTIONS;
            if ($f->cible === null || ! VerificationSite::memeSite((string) ($marqueur['url'] ?? ''), $f->cible)) {
                $ignoree = 'marqueur_autre_site';
            }
        }
        $ignoree ??= $f->cible === null ? 'injoignables' : (EmailSiteVerifie::estPlateforme($f->cible) ? 'plateformes' : null);
        if ($ignoree !== null) {
            $this->compter($delta, $ignoree);
        }

        return $ignoree === null;
    }

    /**
     * L'accueil, puis la page de preuve et les pages contact, par rangs : au
     * plus une page par fiche et par appel (mémoire bornée).
     *
     * @param  list<stdClass>  $fiches
     * @param  array<string, int>  $delta
     */
    private function lirePages(array $fiches, LecturePageAccueil $lecteur, array &$delta): void
    {
        $accueils = $this->lire(array_map(static fn (stdClass $f): string => $f->cible, $fiches), $lecteur);
        $rangs = array_fill(0, 1 + EmailSiteVerifie::PAGES_CONTACT_MAX, []);
        foreach ($fiches as $f) {
            $lu = $accueils[$f->cible] ?? null;
            if (! $this->pageRecevable($lu, $f->cible, $delta)) {
                continue;
            }
            $f->lu = true;
            $this->compter($delta, 'sites_lus');
            $finale = (string) ($lu['finale'] ?? $f->cible);
            $base = VerificationSite::memeSite($finale, $f->cible) ? $finale : $f->cible;
            $corps = (string) ($lu['corps'] ?? '');
            $preuve = EmailSiteVerifie::pagePreuve($f->preuve, VerificationSite::lienMentions($corps, $base), $base);
            if ($preuve === null) {
                $this->recolter($f, $corps, $f->cible, false, $delta); // l'accueil EST la page de preuve
            } else {
                $rangs[0][] = [$f, $preuve];
            }
            foreach (EmailSiteVerifie::liensContact($corps, $base, $preuve) as $i => $contact) {
                $rangs[$i + 1][] = [$f, $contact];
            }
        }
        unset($accueils);
        foreach ($rangs as $rang => $pages) {
            $lus = $this->lire(array_map(static fn (array $p): string => $p[1], $pages), $lecteur);
            foreach ($pages as [$f, $url]) {
                $lu = $lus[$url] ?? null;
                if ($this->pageRecevable($lu, $f->cible, $delta)) {
                    $this->recolter($f, (string) ($lu['corps'] ?? ''), $url, $rang === 0, $delta);
                }
            }
            unset($lus);
        }
    }

    /**
     * Lue (2xx), et ARRIVÉE sur le domaine du site.
     *
     * @param  array<string, mixed>|null  $lu
     * @param  array<string, int>  $delta
     */
    private function pageRecevable(?array $lu, string $cible, array &$delta): bool
    {
        $statut = $lu['statut'] ?? null;
        $refus = match (true) {
            $statut === LecturePageAccueil::STATUT_ROBOTS => 'robots',
            $statut !== LecturePageAccueil::STATUT_LU => 'injoignables',
            VerificationSite::motifArrivee($cible, (string) ($lu['finale'] ?? '')) !== null => 'redirections',
            default => null,
        };
        if ($refus !== null) {
            $this->compter($delta, $refus);
        }

        return $refus === null;
    }

    /**
     * Les numéros d'une page, jugés. Un rejet l'emporte sur toute autre page.
     *
     * @param  array<string, int>  $delta
     */
    private function recolter(stdClass $f, string $corps, string $url, bool $mentions, array &$delta): void
    {
        $this->compter($delta, 'pages_lues');
        foreach (TelephoneSiteVerifie::numeros($corps, $mentions) as $numero => $motif) {
            $f->numeros[$numero] ??= ['url' => $url, 'motif' => null];
            $f->numeros[$numero]['motif'] ??= $motif;
        }
    }

    /**
     * Le numéro à retenir, ou null. Null aussi si la fiche porte déjà l'un des
     * numéros du site, ou si elle-même est opposée.
     *
     * @param  array<string, int>  $delta
     */
    private function choisir(stdClass $f, array &$delta): ?string
    {
        $gardes = [];
        foreach ($f->numeros as $numero => $n) {
            $n['motif'] === null ? $gardes[] = (string) $numero : $this->compter($delta, 'rejet_' . $n['motif']);
        }
        if ($gardes === []) {
            $this->compter($delta, 'sans_numero');

            return null;
        }
        $delta['numeros'] = ($delta['numeros'] ?? 0) + count($gardes);
        $actuel = trim((string) $f->phone);
        if ($actuel !== '' && in_array(NormaliseurTelephone::normaliser($actuel), $gardes, true)) {
            $this->compter($delta, 'identiques');

            return null;
        }
        $opposes = $this->opposes((int) $f->id, $actuel === '' ? $gardes : [...$gardes, $actuel]);
        $email = trim((string) $f->email_generic);
        $ficheOpposee = in_array($actuel, $opposes, true) || ($email !== '' && ! EligibiliteCampagne::peutRecevoir($email));
        $libres = $ficheOpposee ? [] : array_values(array_diff($gardes, $opposes));
        $delta['rejet_opposition'] = ($delta['rejet_opposition'] ?? 0) + count($gardes) - count($libres);
        if ($libres === []) {
            $this->compter($delta, 'sans_numero');

            return null;
        }

        return TelephoneSiteVerifie::parPreference($libres)[0];
    }

    /**
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private function opposes(int $companyId, array $numeros): array
    {
        $opposes = NumeroOppose::lesquels($this->workspaceId, $numeros);
        // Un contact de la fiche qui refuse les appels (`EcartTelephone`), corbeille COMPRISE (deleted_at ignoré exprès) : un refus reste un refus.
        $refus = DB::table('contacts')->where('workspace_id', $this->workspaceId)->where('company_id', $companyId)
            ->whereNotNull('phone')->whereRaw("metadata ->> 'telephone_ecarte_le' IS NOT NULL")->pluck('phone')
            ->map(static fn (mixed $p): ?string => NormaliseurTelephone::normaliser((string) $p))->filter()->all();
        foreach ($numeros as $numero) {
            if (in_array(NormaliseurTelephone::normaliser($numero), $refus, true)) {
                $opposes[] = $numero;
            }
        }

        return array_values(array_unique($opposes));
    }

    /** Écrit (champ vide) ou propose (sinon). Rend le compteur à incrémenter. */
    private function decider(stdClass $f, string $numero): string
    {
        $page = (string) $f->numeros[$numero]['url'];
        if (trim((string) $f->phone) === '' && ! in_array($f->origine_phone, Taxonomy::FIELD_ORIGINS_PROTEGEES, true)
            && ! FichesProtegees::estProtegee((int) $f->id)) {
            $n = $this->dryRun
                ? (int) DB::selectOne('SELECT count(*) AS n FROM companies WHERE ' . TelephoneSiteVerifie::gardeEcritureSql(), $this->gardeLiaisons($f))->n
                : DB::transaction(fn (): int => $this->ecrire($f, $numero, $page));

            return $n > 0 ? 'ecrits' : 'ecartes';
        }
        if ($this->dryRun) {
            return Propositions::dejaEnAttente($this->workspaceId, Propositions::ENTREPRISE, (int) $f->id, 'phone', $numero) ? 'deja_proposees' : 'conflits';
        }

        return match ($this->propositions->proposerAutomatisme(
            $this->workspaceId,
            Propositions::ENTREPRISE,
            (int) $f->id,
            'phone',
            $numero,
            Propositions::ORIGINE_SITE_VERIFIE,
            $page,
        )) {
            Propositions::PROPOSEE => 'conflits',
            Propositions::DEJA_PROPOSEE => 'deja_proposees',
            Propositions::IDENTIQUE => 'identiques',
            default => 'erreurs',
        };
    }

    private function ecrire(stdClass $f, string $numero, string $page): int
    {
        $trace = ['url' => $page, 'le' => Carbon::now(VerificationSite::FUSEAU)->toDateString(), 'preuve_site' => $f->preuve, 'v' => TelephoneSiteVerifie::VERSION];
        // Une colonne JSON qui n'est pas un objet (« [] ») ne garderait pas la clé ajoutée.
        $objet = static fn (string $c): string => "CASE WHEN jsonb_typeof({$c}) = 'object' THEN {$c} ELSE '{}'::jsonb END";

        return DB::update(
            'UPDATE companies
                SET phone = ?,
                    field_origins = ' . $objet('field_origins') . " || jsonb_build_object('phone', ?::text),
                    signals = " . $objet('signals') . ' || jsonb_build_object(?::text, ?::jsonb),
                    updated_at = now()
              WHERE ' . TelephoneSiteVerifie::gardeEcritureSql(),
            [
                $numero, Propositions::ORIGINE_SITE_VERIFIE, TelephoneSiteVerifie::CLE_SIGNAL,
                json_encode($trace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), ...$this->gardeLiaisons($f),
            ],
        );
    }

    /** @return list<int|string> */
    private function gardeLiaisons(stdClass $f): array
    {
        return [(int) $f->id, $this->workspaceId, (string) $f->website];
    }

    /**
     * Une lecture groupée qui lève est refaite adresse par adresse.
     *
     * @param  list<string>  $cibles
     * @return array<string, array<string, mixed>>
     */
    private function lire(array $cibles, LecturePageAccueil $lecteur): array
    {
        $cibles = array_values(array_unique($cibles));
        if ($cibles === []) {
            return [];
        }
        try {
            return $lecteur->lire($cibles, true);
        } catch (Throwable $e) {
            Log::warning('crm:entreprises:telephone-site-verifie lecture groupée en erreur, relecture une à une', ['exception' => $e::class]);
        }
        $lus = [];
        foreach ($cibles as $cible) {
            try {
                $lus += $lecteur->lire([$cible], true);
            } catch (Throwable $e) {
                Log::warning('crm:entreprises:telephone-site-verifie adresse en erreur', ['exception' => $e::class]);
            }
        }

        return $lus;
    }

    /** L'heure d'arrêt (Paris) : celle demandée, au plus la fin de fenêtre sans --forcer. */
    private function heureDArret(CarbonInterface $maintenant, ?string $jusqua, bool $forcer): ?CarbonInterface
    {
        $finFenetre = $maintenant->copy()->setTimeFromTimeString(VerificationSite::HEURE_FIN);
        if ($jusqua === null) {
            return $forcer ? null : $finFenetre;
        }
        $demandee = $maintenant->copy()->setTimeFromTimeString($jusqua);
        if ($forcer && $demandee->lessThanOrEqualTo($maintenant)) {
            $demandee = $demandee->addDay();
        }

        return ! $forcer && $demandee->greaterThan($finFenetre) ? $finFenetre : $demandee;
    }

    /**
     * Les fiches de la plage parcourue : toutes, corbeille comprise, et les
     * vivantes. Aucun des deux nombres ne doit bouger.
     *
     * @return array{toutes: int, vivantes: int}
     */
    private function compterFiches(int $depart, int $plafond): array
    {
        $n = DB::table('companies')->where('workspace_id', $this->workspaceId)->where('id', '>', $depart)->where('id', '<=', $plafond)
            ->selectRaw('count(*) AS toutes, count(*) FILTER (WHERE deleted_at IS NULL) AS vivantes')->first();

        return ['toutes' => (int) ($n->toutes ?? 0), 'vivantes' => (int) ($n->vivantes ?? 0)];
    }

    /** @param  array<string, int>  $delta */
    private function compter(array &$delta, string $cle): void
    {
        $delta[$cle] = ($delta[$cle] ?? 0) + 1;
    }

    private function refus(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    /** Entier dans [$min, $max] ; null si absent ; false si invalide. */
    private function entier(string $nom, int $min, int $max): int|false|null
    {
        $valeur = $this->option($nom);
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if (! is_string($valeur) || preg_match('/^\d{1,18}$/', $valeur) !== 1) {
            return false;
        }
        $n = (int) $valeur;

        return $n >= $min && $n <= $max ? $n : false;
    }
}
