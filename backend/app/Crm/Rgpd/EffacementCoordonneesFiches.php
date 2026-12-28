<?php

namespace App\Crm\Rgpd;

use App\Crm\Ingest\PersonnesIngestService;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Taxonomy;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * EFFACEMENT (art. 17) DES COORDONNÉES D'UNE PERSONNE LÀ OÙ LES FICHES
 * D'ORGANISATION LES PORTENT — une seule définition, pour les deux portes
 * d'effacement (`GdprErasureService`, console ; `SiteGdprService`, site), et
 * pour l'export des articles 15 et 20.
 *
 * ── Le trou qu'on ferme (relecture de la PR #255, 2026-09-29) ───────────────
 *
 * Les deux services effaçaient les `contacts` PAR ADRESSE, et rien d'autre du
 * côté des organisations. Or l'adresse ou le mobile d'une personne vivent aussi
 * dans `companies.email_generic`, `companies.phone`,
 * `companies.signals.contact_channels` (e-mails, téléphones, `details`) et sur
 * des fiches personnes qui portent son numéro sans son adresse.
 *
 * ── Deux temps (relecture P1) ───────────────────────────────────────────────
 *
 * 1. Le temps SYNCHRONE — la demande attend, et le site coupe à 10 s
 *    (`axionia/src/server/crm-sync/config.ts`). Relevé, effacement, export
 *    n'y emploient QUE des recherches servies par un index (migration
 *    `2026_09_29_000002`, garde `EffacementServiParDesIndexTest`) :
 *      - `contacts.email` (égalité)            → `idx_contacts_email` ;
 *      - `contacts (workspace_id, person_key)` → `idx_contacts_workspace_person_key` ;
 *      - chiffres de `contacts.phone`          → `idx_contacts_telephone_chiffres` ;
 *      - `lower(companies.email_generic)`      → `idx_companies_email_generic_minuscules` ;
 *      - chiffres de `companies.phone`         → `idx_companies_telephone_chiffres` ;
 *      - e-mails des canaux                    → `idx_companies_canaux_emails` (GIN) ;
 *      - chiffres des téléphones des canaux    → `idx_companies_canaux_telephones` (GIN).
 *    Chaque requête répète l'expression ET le prédicat partiel de son index
 *    à l'identique : sinon le planificateur ne s'en sert pas.
 * 2. Le temps DIFFÉRÉ — `App\Jobs\VerifierEffacementRgpd` : la preuve
 *    (`residus()`, qui lit TOUT : texte de `signals` et `metadata`, notes
 *    libres), en lecture seule (`constater()`) : la timeline n'est plus effacée.
 *    Il met la demande à jour et journalise.
 *
 * ── Quel numéro est celui de la PERSONNE (relectures S3, E2) ────────────────
 *
 * Le numéro inscrit sur la fiche d'une personne est souvent le STANDARD de son
 * organisation. Un numéro n'est PERSONNEL — effacé partout — que s'il n'est
 * porté par AUCUNE autre personne, et qu'il est un portable (06/07) ou n'est le
 * standard d'aucune fiche d'organisation : ni `companies.phone`, ni un
 * téléphone de ses canaux. Il n'est OPPOSÉ (`opt_out.phone`, opposition
 * GLOBALE) que s'il est personnel dans CHAQUE espace où on le trouve
 * (`opposables()`) : jamais par union.
 *
 * ── Fiches PROTÉGÉES ────────────────────────────────────────────────────────
 *
 * Mettre une coordonnée à NULL est un UPDATE : le verrou de la base ne vise que
 * la suppression de la fiche. C'est la promesse de `FichesProtegees` : « la
 * protection ne fait JAMAIS obstacle au droit d'une personne ».
 */
final class EffacementCoordonneesFiches
{
    /** Empreinte du nom d'une fiche personne, NON salée : comparée dans la même requête, jamais stockée. */
    public const CLE_NOM = "encode(digest(normalize_name(coalesce(first_name, '') || '_' || last_name), 'sha256'), 'hex')";

    /** Au-delà, un numéro partagé par tant d'entreprises n'est plus une liste à relire : `coupee` le dit. */
    private const ENTREPRISES_MAX = 50;

    /** Lues en base, au plus : les entreprises de ses fiches y sont aussi, et ne portent pas toutes le numéro. */
    private const ENTREPRISES_LUES = 200;

    /**
     * Prédicat des deux index partiels des canaux. `jsonb_exists` et non
     * l'opérateur `?`, que PDO prendrait pour un paramètre.
     */
    private const AVEC_CANAUX = "jsonb_exists(signals, 'contact_channels')";

    // ── Relevé de la personne ───────────────────────────────────────────────

    /**
     * Les téléphones portés par les fiches personnes de cette adresse ou de
     * cette clé de personne — à relever AVANT de les supprimer.
     *
     * @return list<string>
     */
    public static function telephonesDesContacts(string $email, ?string $workspaceId = null, ?string $personKey = null): array
    {
        $requete = self::contactsDeLaPersonne($email, $personKey, $workspaceId);
        if ($requete === null) {
            return [];
        }

        // Fiche demande : le téléphone déclaré dans une demande vit sur la
        // PERSONNE (`personnes.phone`), pas sur un contact. Il compte comme
        // celui d'un contact pour la mise à l'écart et l'anti-réinsertion.
        $telephones = array_merge(
            array_map('strval', $requete->whereNotNull('phone')->pluck('phone')->all()),
            self::telephonesDesPersonnes($email, $personKey, $workspaceId),
        );

        return array_values(array_unique(array_filter(
            $telephones,
            static fn (string $t): bool => trim($t) !== '',
        )));
    }

    /**
     * Les téléphones déclarés par les PERSONNES de cette adresse (en clair, ou
     * par son empreinte quand la personne n'a pas gardé l'adresse) ou de cette
     * clé de personne. Vide tant que la migration n'est pas passée.
     *
     * @return list<string>
     */
    private static function telephonesDesPersonnes(string $email, ?string $personKey, ?string $workspaceId): array
    {
        if (! PersonnesIngestService::colonnesDemandePresentes()) {
            return [];
        }

        $email = mb_strtolower(trim($email));
        $personKey = $personKey !== null && trim($personKey) !== '' ? $personKey : null;
        if ($email === '' && $personKey === null) {
            return [];
        }

        $requete = DB::table('personnes')->whereNotNull('phone')->where(function (Builder $q) use ($email, $personKey): void {
            if ($email !== '') {
                $q->orWhereIn('email', FormesAdresse::casses($email))->orWhere('email_hash', hash('sha256', $email));
            }
            if ($personKey !== null) {
                $q->orWhere('person_key', $personKey);
            }
        });
        if ($workspaceId !== null) {
            $requete->where('workspace_id', $workspaceId);
        }

        return array_values(array_map('strval', $requete->pluck('phone')->all()));
    }

    /**
     * Les empreintes de NOM des fiches personnes de cette adresse ou de cette
     * clé de personne : elles reconnaissent un doublon de la même personne.
     *
     * @return list<string>
     */
    public static function clesNomDesContacts(string $email, ?string $workspaceId = null, ?string $personKey = null): array
    {
        $requete = self::contactsDeLaPersonne($email, $personKey, $workspaceId);
        if ($requete === null) {
            return [];
        }

        return array_values(array_unique(array_map('strval', $requete
            ->selectRaw(self::CLE_NOM . ' AS cle')
            ->pluck('cle')
            ->all())));
    }

    /**
     * Parmi ces numéros, ceux qui sont ceux de la PERSONNE dans cet espace
     * (cf. en-tête, S3 et E2).
     *
     * @param  list<string>  $telephones
     * @param  list<string>  $clesNom
     * @return list<string>
     */
    public static function numerosPersonnels(array $telephones, string $email, array $clesNom, ?string $workspaceId = null): array
    {
        $email = mb_strtolower(trim($email));
        $personnels = [];
        foreach (self::numeroParNumero($telephones) as $telephone) {
            $variantes = self::variantes([$telephone]);
            if ($variantes === []) {
                continue;
            }

            // Porté par une AUTRE personne (ni cette adresse, ni ce nom) ?
            $autres = self::contactsAuNumero($variantes, $workspaceId)
                ->where(function (Builder $q) use ($email): void {
                    $q->whereNull('email')->orWhereNotIn('email', FormesAdresse::casses($email));
                });
            if ($clesNom !== []) {
                $autres->whereRaw('NOT (' . self::CLE_NOM . ' IN (' . self::marques($clesNom) . '))', $clesNom);
            }
            if (self::existe($autres)) {
                continue;
            }

            if (self::numeroDUnePersonne($telephone, $workspaceId)) {
                $personnels[] = $telephone;
            }
        }

        return $personnels;
    }

    /** Ce numéro peut-il être celui d'une personne : un portable, ou un numéro qui n'est le standard d'aucune organisation ? */
    public static function numeroDUnePersonne(string $telephone, ?string $workspaceId = null): bool
    {
        $variantes = self::variantes([$telephone]);
        if ($variantes === []) {
            return false; // trop court : il viserait n'importe qui
        }
        foreach ($variantes as $v) {
            if (preg_match('/^0[67]\d{8}$/', $v) === 1) {
                return true;
            }
        }

        // Le STANDARD d'une organisation : son téléphone, ou un téléphone
        // de ses canaux (E2) — les deux disent « joindre l'organisation ».
        return ! self::existe(self::fichesAuNumero($variantes, $workspaceId))
            && ! self::existe(self::fichesAuxCanaux([], $variantes, $workspaceId));
    }

    /**
     * Les entreprises de cet espace dont c'est le téléphone, ou un téléphone de leurs canaux.
     *
     * @return list<int>
     */
    public static function entreprisesAuNumero(string $telephone, string $workspaceId): array
    {
        $variantes = self::variantes([$telephone]);

        return $variantes === [] ? [] : array_values(array_unique(array_map('intval', [
            ...self::fichesAuNumero($variantes, $workspaceId)->pluck('id')->all(),
            ...self::fichesAuxCanaux([], $variantes, $workspaceId)->pluck('id')->all(),
        ])));
    }

    /**
     * V4-15 — un champ qui porte plusieurs numéros (« 01 99 00 00 72 - 70 ») est jugé numéro par numéro : l'un peut être un standard et
     * l'autre non, et l'inscription à `opt_out` ôte espaces et tirets, ce qui les collerait.
     *
     * @param  list<string>  $telephones
     * @return list<string>
     */
    private static function numeroParNumero(array $telephones): array
    {
        return array_values(array_unique(array_merge([], ...array_map(NumerosDuChamp::separes(...), $telephones))));
    }

    /**
     * Ceux de ces numéros qu'on TROUVE dans cet espace : sur une fiche
     * personne, une fiche d'organisation ou ses canaux.
     *
     * @param  list<string>  $telephones
     * @return list<string>
     */
    public static function presents(array $telephones, ?string $workspaceId = null): array
    {
        $presents = [];
        foreach (self::numeroParNumero($telephones) as $telephone) {
            $variantes = self::variantes([$telephone]);
            if ($variantes === []) {
                continue;
            }
            if (self::existe(self::contactsAuNumero($variantes, $workspaceId))
                || self::existe(self::fichesAuNumero($variantes, $workspaceId))
                || self::existe(self::fichesAuxCanaux([], $variantes, $workspaceId))) {
                $presents[] = $telephone;
            }
        }

        return $presents;
    }

    // ── Effacement (synchrone, indexé) ──────────────────────────────────────

    /**
     * Efface dans UN espace (ou partout si `$workspaceId` est null et que le
     * rôle voit tout). `presents` est relevé AVANT l'effacement.
     *
     * @param  list<string>  $telephones  tous les numéros relevés pour la personne
     * @param  list<string>  $clesNom
     * @return array{bilan: array<string, int>, personnels: list<string>, presents: list<string>}
     */
    public static function effacer(string $email, array $telephones, array $clesNom = [], ?string $workspaceId = null): array
    {
        throw new LogicException('EffacementCoordonneesFiches::effacer() est INTERDIT : aucune suppression de données de personne (ADR contrat v3, § 6). Utiliser MiseAEcart (masquage réversible).');
    }

    /**
     * Efface dans CHAQUE espace business, dans son contexte (RLS). Le relevé
     * de la personne (numéros, empreintes de nom) est complété espace par
     * espace : sous RLS, le relevé fait hors contexte ne voyait rien.
     *
     * `opposables` : les numéros personnels dans CHAQUE espace où on les
     * trouve — les seuls qu'une opposition globale peut viser (E2).
     *
     * @param  list<string>  $telephones
     * @param  list<string>  $clesNom
     * @return array{bilan: array<string, int>, personnels: list<string>, opposables: list<string>}
     */
    public static function effacerPartout(string $email, array $telephones, array $clesNom): array
    {
        throw new LogicException('EffacementCoordonneesFiches::effacerPartout() est INTERDIT : aucune suppression de données de personne (ADR contrat v3, § 6). Utiliser releverPartout() puis MiseAEcart.');
    }

    /**
     * L3c-0 — relevé SANS RIEN MODIFIER : ce que `effacerPartout()` calculait
     * (numéros personnels, numéros opposables) sans plus rien effacer. Sert à
     * l'anti-réinsertion par téléphone (`opt_out`).
     *
     * @param  list<string>  $telephones
     * @param  list<string>  $clesNom
     * @return array{personnels: list<string>, opposables: list<string>}
     */
    public static function releverPartout(string $email, array $telephones, array $clesNom): array
    {
        $email = mb_strtolower(trim($email));
        $personnels = [];
        $parEspace = [];
        foreach (self::espaces() as $espace) {
            $resultat = WorkspaceContext::run($espace, static function () use ($email, $telephones, $clesNom, $espace): array {
                $tels = array_values(array_unique(array_merge($telephones, self::telephonesDesContacts($email, $espace))));
                $cles = array_values(array_unique(array_merge($clesNom, self::clesNomDesContacts($email, $espace))));

                return [
                    'personnels' => self::numerosPersonnels($tels, $email, $cles, $espace),
                    'presents' => self::presents($tels, $espace),
                ];
            });
            $personnels = array_merge($personnels, $resultat['personnels']);
            $parEspace[] = $resultat;
        }
        $personnels = array_values(array_unique($personnels));

        return ['personnels' => $personnels, 'opposables' => self::opposables($personnels, $parEspace)];
    }

    /**
     * Les numéros personnels dans TOUS les espaces où on les trouve, et
     * aucun autre : pas d'union (E2). Un numéro personnel ici mais standard
     * là-bas n'est pas opposé — l'opposition fermerait le standard.
     *
     * @param  list<string>  $personnels
     * @param  list<array{personnels: list<string>, presents: list<string>}>  $parEspace
     * @return list<string>
     */
    public static function opposables(array $personnels, array $parEspace): array
    {
        return array_values(array_filter($personnels, static function (string $numero) use ($parEspace): bool {
            foreach ($parEspace as $espace) {
                if (in_array($numero, $espace['presents'], true) && ! in_array($numero, $espace['personnels'], true)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * `opposables()` pour une porte qui n'a effacé que dans UN espace (le
     * site) : les autres espaces sont relevés tels quels, chacun dans son
     * contexte.
     *
     * @param  list<string>  $personnels  personnels dans l'espace effacé
     * @param  list<string>  $clesNom
     * @return list<string>
     */
    public static function opposablesPartout(string $email, array $personnels, array $clesNom, string $espaceEfface): array
    {
        $parEspace = [];
        foreach (self::espaces() as $espace) {
            if ($espace === $espaceEfface) {
                continue;
            }
            $parEspace[] = WorkspaceContext::run($espace, static function () use ($email, $personnels, $clesNom, $espace): array {
                $cles = array_values(array_unique(array_merge($clesNom, self::clesNomDesContacts($email, $espace))));

                return [
                    'presents' => self::presents($personnels, $espace),
                    'personnels' => self::numerosPersonnels($personnels, $email, $cles, $espace),
                ];
            });
        }

        return self::opposables($personnels, $parEspace);
    }

    // ── Export (articles 15 et 20, synchrone, indexé) ───────────────────────

    /**
     * Les fiches d'organisation qui portent l'adresse ou un numéro PERSONNEL
     * de la personne — et, pour chacune, SEULEMENT les valeurs de la personne
     * et leur emplacement (relecture S1). L'e-mail générique ou le standard
     * d'une fiche trouvée par ses canaux appartiennent à un TIERS : ils ne
     * sortent pas (art. 15 § 4).
     *
     * V4-15 — un champ qui porte plusieurs numéros est lu numéro par numéro, et seul celui de la personne sort. Il se retrouve quand
     * l'une de ses fiches porte le même champ, ou sur l'entreprise d'une de ses fiches : le chercher partout lirait toute la table.
     *
     * @param  list<string>  $telephonesPersonnels
     * @return list<array{id: int, denomination: ?string, emplacements: list<array{emplacement: string, valeur: string}>}>
     */
    public static function fichesPortant(string $email, array $telephonesPersonnels = [], ?string $workspaceId = null, ?string $personKey = null): array
    {
        $email = mb_strtolower(trim($email));
        $variantes = self::variantes($telephonesPersonnels);
        $adresses = $email !== '' ? FormesAdresse::casses($email) : [];
        if ($adresses === [] && $variantes === []) {
            return [];
        }

        // Trois recherches indexées, réunies par identifiant (un OR entre
        // elles empêcherait chacune de servir son index).
        $ids = [];
        $cherchees = $variantes;
        if ($email !== '') {
            $ids = array_merge($ids, self::fichesALAdresse($email, $workspaceId)->pluck('id')->all());
        }
        if ($variantes !== []) {
            $doubles = array_filter(self::telephonesDesContacts($email, $workspaceId, $personKey), static fn (string $t): bool => self::numerosVises($t, $variantes) !== []);
            $cherchees = array_values(array_unique([...$variantes, ...self::variantes(array_values($doubles))]));
            $ids = array_merge(
                $ids,
                self::fichesAuNumero($cherchees, $workspaceId)->pluck('id')->all(),
                self::contactsDeLaPersonne($email, $personKey, $workspaceId)?->pluck('company_id')->all() ?? [],
            );
        }
        $ids = array_merge($ids, self::fichesAuxCanaux($adresses, $cherchees, $workspaceId)->pluck('id')->all());
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        $resultat = [];
        foreach (DB::table('companies')->whereIn('id', $ids)->orderBy('id')->get(['id', 'denomination', 'email_generic', 'phone', 'signals']) as $f) {
            $emplacements = [];
            if ($email !== '' && is_string($f->email_generic) && mb_strtolower(trim($f->email_generic)) === $email) {
                $emplacements[] = ['emplacement' => 'companies.email_generic', 'valeur' => $email];
            }
            foreach (is_string($f->phone) ? self::numerosVises($f->phone, $variantes) : [] as $numero) {
                $emplacements[] = ['emplacement' => 'companies.phone', 'valeur' => $numero];
            }
            $signals = json_decode((string) $f->signals, true);
            $canaux = is_array($signals) && is_array($signals['contact_channels'] ?? null) ? $signals['contact_channels'] : [];
            foreach (is_array($canaux['emails'] ?? null) ? $canaux['emails'] : [] as $e) {
                if (is_string($e) && $email !== '' && mb_strtolower(trim($e)) === $email) {
                    $emplacements[] = ['emplacement' => 'companies.signals.contact_channels.emails', 'valeur' => $email];
                }
            }
            foreach (is_array($canaux['phones'] ?? null) ? $canaux['phones'] : [] as $t) {
                foreach (is_string($t) ? self::numerosVises($t, $variantes) : [] as $numero) {
                    $emplacements[] = ['emplacement' => 'companies.signals.contact_channels.phones', 'valeur' => $numero];
                }
            }
            if ($emplacements !== []) {
                $resultat[] = ['id' => (int) $f->id, 'denomination' => $f->denomination, 'emplacements' => $emplacements];
            }
        }

        return $resultat;
    }

    /**
     * Les fiches ENTREPRISE de cet espace (hors corbeille) qui portent encore l'un de ces numéros, standard compris : c'est un humain qui décide de le
     * retirer. Le numéro lui-même n'est pas rendu. `coupee` : il y en a d'autres. À appeler HORS de la transaction d'une opposition : la recherche peut échouer.
     *
     * @param  list<string>  $telephones  tous ceux de la personne
     * @return array{total: int, coupee: bool, lignes: list<array{id: int, nom: ?string}>}
     */
    public static function entreprisesAuxNumeros(string $email, array $telephones, string $espace): array
    {
        // Chaque numéro d'un champ double, et le champ entier : il peut être écrit ainsi sur l'entreprise aussi.
        $variantes = self::variantes(self::numeroParNumero($telephones));
        $cherchees = array_values(array_unique([...$variantes, ...self::variantes($telephones)]));
        if ($variantes === []) {
            return ['total' => 0, 'coupee' => false, 'lignes' => []];
        }
        [$lues, $lignes] = WorkspaceContext::run($espace, static function () use ($email, $variantes, $cherchees, $espace): array {
            // Une seule lecture ; UNION et non OR : chaque recherche garde son index. Les entreprises de ses fiches sont relues numéro par numéro.
            $ids = self::fichesAuNumero($cherchees, $espace)->select('id')->union(self::fichesAuxCanaux([], $cherchees, $espace)->select('id'));
            $siennes = self::contactsDeLaPersonne($email, null, $espace);
            $siennes === null || $ids->union($siennes->select('company_id'));
            $lignes = [];
            $fiches = DB::table('companies')->where('workspace_id', $espace)->whereNull('deleted_at')->whereIn('id', $ids)->orderBy('id')->limit(self::ENTREPRISES_LUES)->get(['id', 'denomination', 'phone', 'signals']);
            foreach ($fiches as $f) {
                $canaux = json_decode((string) $f->signals, true)['contact_channels']['phones'] ?? [];
                foreach (array_filter([$f->phone, ...(is_array($canaux) ? $canaux : [])], is_string(...)) as $champ) {
                    if (self::numerosVises($champ, $variantes) !== []) {
                        $lignes[] = ['id' => (int) $f->id, 'nom' => $f->denomination];
                        break;
                    }
                }
            }

            return [$fiches->count(), $lignes];
        });

        return ['total' => count($lignes), 'coupee' => $lues === self::ENTREPRISES_LUES || count($lignes) > self::ENTREPRISES_MAX, 'lignes' => array_slice($lignes, 0, self::ENTREPRISES_MAX)];
    }

    /**
     * `fichesPortant()` dans CHAQUE espace, dans son contexte (relecture E3),
     * avec le relevé des numéros personnels de l'espace. `perimetre` avoue,
     * si le rôle courant est soumis à la RLS, que le RESTE de l'export (tables
     * lues sans contexte) n'a pas pu tout voir : l'export ne revient jamais
     * vide sans le dire.
     *
     * `$seulDans` : un seul espace, pour le dossier d'une demande reçue dans cet espace.
     *
     * @return array{fiches: list<array{id: int, denomination: ?string, emplacements: list<array{emplacement: string, valeur: string}>}>, perimetre: string}
     */
    public static function fichesPortantPartout(string $email, ?string $seulDans = null): array
    {
        $fiches = [];
        foreach ($seulDans === null ? self::espaces() : [$seulDans] as $espace) {
            $trouvees = WorkspaceContext::run($espace, static function () use ($email, $espace): array {
                $personnels = self::numerosPersonnels(
                    self::telephonesDesContacts($email, $espace),
                    $email,
                    self::clesNomDesContacts($email, $espace),
                    $espace,
                );

                return self::fichesPortant($email, $personnels, $espace);
            });
            $fiches = array_merge($fiches, $trouvees);
        }

        return ['fiches' => $fiches, 'perimetre' => $seulDans !== null ? 'espace_courant' : (self::roleVoitTout() ? 'complet' : 'non_verifie_sous_rls')];
    }

    // ── Preuve (DIFFÉRÉE : `App\Jobs\VerifierEffacementRgpd`) ───────────────

    /**
     * Ce qui reste de l'adresse et des numéros PERSONNELS, par emplacement,
     * dans un espace. Vide : rien. Des parcours complets : JAMAIS sur le
     * chemin synchrone (P1).
     *
     * Plus large que l'effacement (texte entier de `signals` et `metadata`,
     * notes libres de Will), et indépendante de sa normalisation (S4) : les
     * numéros sont cherchés par `motifsTelephones()`, qui exige leurs
     * FRONTIÈRES (E1).
     *
     * @param  list<string>  $telephonesPersonnels
     * @return array<string, int>
     */
    public static function residus(string $email, array $telephonesPersonnels, ?string $workspaceId = null): array
    {
        $email = mb_strtolower(trim($email));
        $motifs = self::motifsTelephones($telephonesPersonnels);
        $residus = [];

        // Les zones où chercher, et la colonne (ou le texte) à lire.
        $zones = [
            'contacts.email' => ['contacts', 'email::text'],
            'contacts.phone' => ['contacts', 'phone'],
            'companies.email_generic' => ['companies', 'email_generic'],
            'companies.phone' => ['companies', 'phone'],
            'companies.signals' => ['companies', 'signals::text'],
            'companies.metadata' => ['companies', 'metadata::text'],
            'federations.partenariat_note' => ['federations', 'partenariat_note'],
            'events.demarche_note' => ['events', 'demarche_note'],
        ];

        // L3c-0 : un contact MASQUÉ (corbeille douce, mis à l'écart) est gardé
        // exprès et n'est plus un résidu : il n'apparaît plus nulle part.
        $lire = static fn (string $table): Builder => $table === 'contacts'
            ? self::table($table, $workspaceId)->whereNull('deleted_at')
            : self::table($table, $workspaceId);

        foreach ($zones as $nom => [$table, $colonne]) {
            $n = 0;
            if ($email !== '' && ! in_array($nom, ['contacts.phone', 'companies.phone'], true)) {
                $candidats = $lire($table)
                    ->whereRaw("coalesce({$colonne}, '') ILIKE ?", ['%' . self::echapperLike($email) . '%'])
                    ->selectRaw("{$colonne} AS texte")
                    ->pluck('texte')
                    ->all();
                foreach ($candidats as $texte) {
                    if (str_contains(mb_strtolower((string) $texte), $email)) {
                        $n++;
                    }
                }
            }
            if ($nom !== 'contacts.email' && $nom !== 'companies.email_generic') {
                foreach ($motifs as $motif) {
                    $n += $lire($table)
                        ->whereRaw("coalesce({$colonne}, '') ~ ?", [$motif])
                        ->count();
                }
            }
            if ($n > 0) {
                $residus[$nom] = $n;
            }
        }

        return $residus;
    }

    /**
     * `residus()` dans chaque espace, et, si le rôle courant est soumis à la
     * RLS, l'aveu que le reste de l'effacement n'a pas pu tout voir.
     *
     * @param  list<string>  $telephonesPersonnels
     * @return array<string, int>
     */
    public static function residusPartout(string $email, array $telephonesPersonnels): array
    {
        $residus = [];
        foreach (self::espaces() as $espace) {
            $trouves = WorkspaceContext::run($espace, static fn (): array => self::residus($email, $telephonesPersonnels, $espace));
            foreach ($trouves as $cle => $n) {
                $residus[$cle] = ($residus[$cle] ?? 0) + $n;
            }
        }
        if (! self::roleVoitTout()) {
            // Les tables que ce fichier ne parcourt pas espace par espace
            // (candidats, courriels…) ont été effacées SANS contexte : sous
            // RLS, elles n'ont rien vu. On ne dit pas « complet ».
            $residus['perimetre_non_verifie_sous_rls'] = 1;
        }

        return $residus;
    }

    /** Le rôle de la connexion voit-il toutes les lignes (propriétaire, BYPASSRLS) ? */
    public static function roleVoitTout(): bool
    {
        $role = DB::selectOne('SELECT (rolsuper OR rolbypassrls) AS voit FROM pg_roles WHERE rolname = current_user');

        return $role !== null && (bool) $role->voit;
    }

    /**
     * Les espaces business (le vivier ne porte pas de fiches d'organisation),
     * corbeille comprise : leurs données sont toujours en base.
     *
     * @return list<string>
     */
    public static function espaces(): array
    {
        return array_values(array_map('strval', DB::table('workspaces')
            ->where('slug', '!=', Taxonomy::VIVIER_WORKSPACE_SLUG)
            ->pluck('id')
            ->all()));
    }

    /**
     * Retire l'adresse et les numéros des canaux d'une fiche. Les autres
     * valeurs sont gardées dans leur ordre.
     *
     * @param  array<mixed>  $canaux
     * @param  list<string>  $variantes
     * @return array<mixed>
     */
    public static function nettoyerCanaux(array $canaux, string $email, array $variantes): array
    {
        if ($email !== '' && is_array($canaux['emails'] ?? null)) {
            $canaux['emails'] = array_values(array_filter(
                $canaux['emails'],
                static fn (mixed $e): bool => ! is_string($e) || mb_strtolower(trim($e)) !== $email,
            ));
        }
        if ($email !== '' && is_array($canaux['details'] ?? null)) {
            foreach (array_keys($canaux['details']) as $cle) {
                if (mb_strtolower(trim((string) $cle)) === $email) {
                    unset($canaux['details'][$cle]);
                }
            }
        }
        if ($variantes !== [] && is_array($canaux['phones'] ?? null)) {
            $canaux['phones'] = array_values(array_filter(
                $canaux['phones'],
                static fn (mixed $t): bool => ! is_string($t) || ! self::telephoneVise($t, $variantes),
            ));
        }

        return $canaux;
    }

    /**
     * Les expressions régulières (POSIX, Postgres) qui reconnaissent un numéro
     * dans un texte (relecture E1) : SES chiffres, un séparateur au plus entre
     * deux (espace, point, tiret, parenthèse), et ses FRONTIÈRES — pas de
     * chiffre juste avant ni juste après. Un SIREN suivi d'une date ne forme
     * donc plus « le numéro » par hasard ; « 06.00.00.00.42 (poste 3) », si.
     *
     * @param  list<string>  $telephones
     * @return list<string>
     */
    public static function motifsTelephones(array $telephones): array
    {
        $sep = '[ .()-]?';
        $motifs = [];
        foreach ($telephones as $t) {
            $chiffres = (string) preg_replace('/\D/', '', $t);
            if (strlen($chiffres) < 9) {
                continue;
            }
            if (preg_match('/^(?:0033|33|0)0?([1-9]\d{8})$/', $chiffres, $m) === 1) {
                // Français : 06…, +33 6…, 33 6…, 0033 6…, +33 (0)6…
                $abonne = $m[1];
                $prefixe = '(\+?33[ .]?(\(0\))?|0033[ .]?(\(0\))?|0)';
                $motifs[] = '(^|[^0-9])' . $prefixe . $sep . implode($sep, str_split($abonne)) . '([^0-9]|$)';
            } else {
                $motifs[] = '(^|[^0-9])' . implode($sep, str_split($chiffres)) . '([^0-9]|$)';
            }
        }

        return array_values(array_unique($motifs));
    }

    // ── Internes : chaque recherche ci-dessous est servie par un index ──────

    private static function contactsDeLaPersonne(string $email, ?string $personKey, ?string $workspaceId): ?Builder
    {
        $email = mb_strtolower(trim($email));
        $personKey = $personKey !== null && trim($personKey) !== '' ? $personKey : null;
        if ($email === '' && $personKey === null) {
            return null;
        }

        // Par clé de personne OU par adresse — comme la suppression (S5).
        // `idx_contacts_email`, `idx_contacts_workspace_person_key`.
        $requete = DB::table('contacts')->where(function (Builder $q) use ($email, $personKey): void {
            if ($email !== '') {
                $q->orWhereIn('email', FormesAdresse::casses($email));
            }
            if ($personKey !== null) {
                $q->orWhere('person_key', $personKey);
            }
        });
        if ($workspaceId !== null) {
            $requete->where('workspace_id', $workspaceId);
        }

        return $requete;
    }

    /** `idx_companies_email_generic_minuscules`. */
    private static function fichesALAdresse(string $email, ?string $workspaceId): Builder
    {
        return self::table('companies', $workspaceId)
            ->whereNotNull('email_generic')
            ->whereIn(DB::raw('lower(email_generic)'), FormesAdresse::casses($email));
    }

    /**
     * `idx_companies_telephone_chiffres`.
     *
     * @param  list<string>  $variantes
     */
    private static function fichesAuNumero(array $variantes, ?string $workspaceId): Builder
    {
        return self::table('companies', $workspaceId)
            ->whereNotNull('phone')
            ->whereRaw(self::chiffres('phone') . ' IN (' . self::marques($variantes) . ')', $variantes);
    }

    /**
     * Les fiches personnes qui portent l'un de ces numéros. Corbeille
     * comprise, VOLONTAIREMENT : une fiche à la corbeille garde la coordonnée.
     * `idx_contacts_telephone_chiffres`.
     *
     * @param  list<string>  $variantes
     */
    private static function contactsAuNumero(array $variantes, ?string $workspaceId): Builder
    {
        return self::table('contacts', $workspaceId)
            ->whereNotNull('phone')
            ->whereRaw(self::chiffres('phone') . ' IN (' . self::marques($variantes) . ')', $variantes);
    }

    /**
     * Les fiches dont les CANAUX portent l'une de ces adresses ou l'un de ces
     * numéros — égalité exacte, par les fonctions des deux index GIN
     * (`idx_companies_canaux_emails`, `idx_companies_canaux_telephones`).
     *
     * @param  list<string>  $adresses  en minuscules
     * @param  list<string>  $variantes
     */
    private static function fichesAuxCanaux(array $adresses, array $variantes, ?string $workspaceId): Builder
    {
        return self::table('companies', $workspaceId)
            ->whereRaw(self::AVEC_CANAUX)
            ->where(function (Builder $q) use ($adresses, $variantes): void {
                if ($adresses !== []) {
                    $q->orWhereRaw('canaux_emails(signals) && ARRAY[' . self::marques($adresses) . ']::text[]', $adresses);
                }
                if ($variantes !== []) {
                    $q->orWhereRaw('canaux_telephones(signals) && ARRAY[' . self::marques($variantes) . ']::text[]', $variantes);
                }
                if ($adresses === [] && $variantes === []) {
                    $q->whereRaw('false');
                }
            });
    }

    /**
     * « Au moins une ligne ? » par un COMPTE, jamais par `exists()`. Un
     * `EXISTS` porte un `LIMIT 1` : le planificateur peut alors préférer
     * parcourir l'index de l'ESPACE en espérant tomber vite sur une ligne —
     * c'est-à-dire lire tout l'espace quand le numéro n'y est pas (mesuré
     * en CI, garde `EffacementServiParDesIndexTest`). Les lignes comptées
     * sont une poignée : le compte passe par l'index de la recherche.
     */
    private static function existe(Builder $requete): bool
    {
        return $requete->count() > 0;
    }

    private static function table(string $table, ?string $workspaceId): Builder
    {
        $requete = DB::table($table);
        if ($workspaceId !== null) {
            $requete->where('workspace_id', $workspaceId);
        }

        return $requete;
    }

    /**
     * @param  list<string>  $telephones
     * @return list<string>
     */
    private static function variantes(array $telephones): array
    {
        $variantes = [];
        foreach ($telephones as $t) {
            foreach (ListeSuppression::variantesTelephone($t) as $v) {
                // Un numéro trop court (« 15 », « 3949 ») viserait n'importe qui.
                if (strlen($v) >= 9) {
                    $variantes[$v] = true;
                }
            }
        }

        // `strval` : PHP convertit une clé « 33612345678 » en entier.
        return array_map('strval', array_keys($variantes));
    }

    /**
     * Les numéros de ce champ qui sont visés : le champ tel quel s'il n'en porte qu'un, sinon chacun de ceux qui le sont.
     *
     * @param  list<string>  $variantes
     * @return list<string>
     */
    private static function numerosVises(string $champ, array $variantes): array
    {
        return array_values(array_filter(NumerosDuChamp::separes($champ), static fn (string $n): bool => self::telephoneVise($n, $variantes)));
    }

    /** @param  list<string>  $variantes */
    private static function telephoneVise(string $telephone, array $variantes): bool
    {
        foreach (ListeSuppression::variantesTelephone($telephone) as $v) {
            if (in_array($v, $variantes, true)) {
                return true;
            }
        }

        return false;
    }

    /** L'expression EXACTE des deux index de chiffres. */
    private static function chiffres(string $colonne): string
    {
        return "regexp_replace({$colonne}, '[^0-9]', '', 'g')";
    }

    /** @param  list<string>  $valeurs */
    private static function marques(array $valeurs): string
    {
        return implode(', ', array_fill(0, count($valeurs), '?'));
    }

    private static function echapperLike(string $valeur): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valeur);
    }
}
