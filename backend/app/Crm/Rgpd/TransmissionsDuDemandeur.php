<?php

namespace App\Crm\Rgpd;

use App\Crm\Emails\QualificationEmail;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\LecturesDuReleve;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Outbound\TransmissionsDeLaPersonne;
use App\Crm\Propositions\Propositions;
use App\Crm\Taxonomy;
use App\Services\Dedup\DeduplicationService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Copie (art. 15 et 20) et effacement (art. 17) : la personne est cherchée AUSSI dans les contacts transmis par les apporteurs (décision du 24/12/2026).
 * Une seule classe pour les deux droits et les deux portes (console, site) : ce qu'on sait mettre à l'écart, on sait le montrer.
 *
 * QUI : {@see TransmissionsDeLaPersonne} trouve ses transmissions (reçues, corrigées, validées, refusées, annulées, remplacées). Puis, version par
 * version, seule compte celle qui porte SON nom, celui qu'on lui connaît à l'adresse demandée. Une transmission corrigée d'un nom à un autre est donc à
 * deux personnes, et chacune ne lit et n'écarte que sa version. Rattachée par erreur à la fiche d'une autre, elle n'est pas à l'autre.
 *
 * AU DOUTE (adresse que plusieurs noms partagent, carnet dont le nom a changé, nom et adresse corrigés ensemble) : rien n'est montré ni marqué. Le nombre est rendu (`a_verifier`), pour
 * qu'un humain regarde.
 *
 * EFFACER, ici comme partout au CRM ({@see MiseAEcart}) : mettre à l'écart, sans rien supprimer ni vider. La ligne porte une marque dans sa `charge`
 * ({@see self::MARQUE}) et l'écran ne la montre plus ; encore en file, elle passe à `opposee`. Son carnet lui est fermé, à elle et à son nom seulement
 * ({@see ReseauEnrichissementIngest::effacementDuCarnet()}). Rien ne la videra plus tard non plus ({@see CauseEffacement}). Le journal, en ajout seul, n'est pas
 * touché : il est caché par la marque.
 *
 * S'OPPOSER (art. 21) passe par le même relevé : ses fiches, ses numéros et ses autres adresses, qu'une transmission seule relie parfois à elle (l'adresse a
 * rebondi, ou un humain l'a corrigée).
 *
 * @phpstan-type Sienne array{id: int, ref: string, statut: string, charge: array<string, mixed>, versions: array<int, array<string, mixed>>, partagee: bool, appliquee: bool, cible: ?int, recu_le: string, information: ?string}
 * @phpstan-type Releve array{siennes: list<Sienne>, a_verifier: int, a_verifier_ids: list<int>, fiches: list<int>, telephones: list<string>, adresses: list<string>, douteuses: list<string>, cles_nom: list<string>, noms: list<string>, partages: list<string>}
 */
final class TransmissionsDuDemandeur
{
    /** @var array<string, Releve> */
    private array $releves = [];

    /** Clé de la `charge` : {le, motif, versions}. `versions` : 0 reçue, 1 corrigée ; l'autre version peut être celle d'une autre personne. */
    public const MARQUE = 'mise_a_l_ecart';

    /**
     * Seule clé de la `charge` d'une ligne refusée à l'arrivée à cause d'un effacement : l'empreinte, à la clé de l'application et propre au carnet, du nom de
     * la personne. Ni le nom, ni rien qui le laisse deviner.
     */
    private const NOM_EFFACE = 'nom_efface';

    /**
     * Sur la demande d'opposition (`metadata`), quand une transmission de la personne est vidée, ou refusée à l'arrivée, avant le traitement : ce que cette ligne
     * ne dira plus. Des oui ou non : ni nom, ni coordonnée.
     */
    private const TRANSMISSION_VIDEE = 'transmission_videe';

    private const AUTRE_NOM = 'autre_nom_a_l_adresse';

    /** Clé de la `charge` d'une ligne vidée : voir {@see self::fichesDAutrui()}. */
    private const FICHES_D_AUTRUI = 'fiches_d_un_autre_nom';

    private const EN_FILE = ['a_valider', 'a_arbitrer', 'remplacee'];

    /** Colonnes du journal qui portent une donnée de la personne, et non un repère interne. */
    private const CHAMPS = ['first_name', 'last_name', 'title', 'email', 'phone'];

    private const PERSONNE = ['prenom', 'nom', 'fonction', 'email', 'telephone'];

    /** @param  bool  $opposition  vrai pour une opposition : une ligne douteuse à l'une de ses autres adresses ne relie plus rien à elle ({@see self::sansDoute()}) */
    public function __construct(private readonly bool $opposition = false) {}

    // ── La copie ────────────────────────────────────────────────────────────

    /**
     * Tout ce que les transmissions de CET espace disent d'elle. Ni l'apporteur, ni les références, ni la décision : `opposee` reste entre serveurs.
     *
     * @return array{lignes: list<array<string, mixed>>, a_verifier: int}
     */
    public function copie(string $espace, string $email, ?string $personKey = null): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $email, $personKey): array {
            [$siennes, $aVerifier, $elle] = $this->trouver($espace, $email, $personKey);
            $fiches = $this->sesFiches($espace, $siennes, $elle);
            $modifications = $this->modifications($espace, $siennes, [...array_keys($fiches), ...self::fiches($elle)]);
            $propositions = $this->propositions($espace, $siennes);

            return ['a_verifier' => $aVerifier, 'lignes' => array_map(static fn (array $s): array => [
                'origine' => AppliquerEnrichissement::ORIGINE, 'recu_le' => $s['recu_le'], 'information_tiers_version' => $s['information'],
                'entreprise' => $s['charge']['entreprise']['denomination'] ?? null, 'recue' => self::donnees($s['versions'][0] ?? null), 'corrigee' => self::donnees($s['versions'][1] ?? null),
                // Corrigée sous un autre nom : l'autre version n'est peut-être pas la sienne. On le dit, sans la montrer.
                'autre_version_non_montree' => $s['partagee'], 'fiche' => $s['appliquee'] ? $fiches[$s['cible']] ?? null : null,
                'modifications' => $modifications[$s['id']] ?? [], 'propositions' => $s['appliquee'] ? $propositions[$s['ref']] ?? [] : [],
            ], $siennes)];
        });
    }

    /**
     * Parmi les propositions ouvertes sur ces fiches, celles qui viennent d'une transmission qui n'est pas la sienne : elles ne lui sont pas montrées.
     *
     * @param  list<int>  $fiches
     * @return list<int>
     */
    public function propositionsDAutrui(string $espace, array $fiches, string $email): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $fiches, $email): array {
            $recues = $fiches === [] ? [] : DB::table('propositions_champs')->where('workspace_id', $espace)->where('entite', Propositions::PERSONNE)->whereIn('entite_id', $fiches)
                ->where('origine', AppliquerEnrichissement::ORIGINE)->whereIn('reference_externe', DB::table('reseau_enrichissements')->where('workspace_id', $espace)->select('subject_ref'))
                ->pluck('reference_externe', 'id')->all();
            $siennes = $recues === [] ? [] : array_column(array_filter($this->trouver($espace, $email, null)[0], static fn (array $s): bool => $s['appliquee']), 'ref');

            return array_map('intval', array_keys(array_filter($recues, static fn (mixed $ref): bool => ! in_array($ref, $siennes, true))));
        });
    }

    // ── L'effacement ────────────────────────────────────────────────────────

    /**
     * Une décision et un effacement ne se croisent pas : même verrou que la réception et la validation, pris AVANT toute fiche. Seulement là où il y a
     * des transmissions, et toujours dans le même ordre.
     *
     * @param  list<string>  $espaces
     */
    public function verrouiller(array $espaces): void
    {
        sort($espaces);
        foreach ($espaces as $espace) {
            WorkspaceContext::run($espace, static function () use ($espace): void {
                if (DB::table('reseau_enrichissements')->where('workspace_id', $espace)->exists()) {
                    ReseauEnrichissementIngest::verrouiller($espace);
                }
            });
        }
    }

    /**
     * À relever AVANT de masquer quoi que ce soit : ses transmissions, et les numéros et le nom qu'elles lui donnent (anti-réinsertion).
     * Un numéro qu'une autre transmission donne à un autre nom n'est pas rendu, ni une adresse qu'un autre nom porte aussi, dans N'IMPORTE QUEL espace :
     * une adresse opposée l'est partout. `douteuses` : ces adresses, à compter sans dire où ; jamais opposées, et elles ne font marquer personne.
     * `partages` : ces numéros.
     *
     * @return Releve
     */
    private function lire(string $espace, string $email, ?string $personKey = null): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $email, $personKey): array {
            [$siennes, $aVerifier, $elle, $lignesAVerifier] = $this->trouver($espace, $email, $personKey);
            $siennesFiches = $this->sesFiches($espace, $siennes, $elle);
            $valeurs = static fn (string $cle, array $siennes, array $fiches): array => array_unique(array_filter(array_map(static fn (array $v): string => trim((string) ($v[$cle] ?? '')), [...array_merge([], ...array_column($siennes, 'versions')), ...array_values($fiches)])));
            $autresAdresses = array_values(array_diff(array_unique(array_map(static fn (string $a): string => mb_strtolower($a), $valeurs('email', $siennes, $siennesFiches))), [mb_strtolower(trim($email))]));
            $adresses = array_values(array_filter($autresAdresses, static fn (string $a): bool => self::aElleSeule($a, $elle)));
            $noms = $elle->noms();
            if ($this->opposition) {
                $siennes = self::sansDoute($siennes, mb_strtolower(trim($email)), array_diff($autresAdresses, $adresses), $elle);
                $siennesFiches = $this->sesFiches($espace, $siennes, $elle);
                $noms = array_values(array_filter($noms, $elle->sonNomEntier(...))) ?: $noms;
            }
            $fiches = array_keys($siennesFiches);
            $numeros = $valeurs('telephone', $siennes, $siennesFiches);
            $partages = array_values(array_filter($numeros, static fn (string $n): bool => self::donneAUnAutre($espace, $n, $elle->noms())));

            return ['siennes' => $siennes, 'a_verifier' => $aVerifier, 'a_verifier_ids' => $lignesAVerifier, 'fiches' => $fiches, 'telephones' => array_values(array_diff($numeros, $partages)), 'partages' => $partages,
                'adresses' => $adresses, 'douteuses' => array_values(array_diff($autresAdresses, $adresses)),
                'cles_nom' => $fiches === [] ? [] : array_values(array_map('strval', DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $fiches)
                    ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->selectRaw('DISTINCT ' . EffacementCoordonneesFiches::CLE_NOM . ' AS cle')->pluck('cle')->all())),
                'noms' => $noms];
        });
    }

    /**
     * La file de cet espace donne-t-elle ce numéro à quelqu'un d'autre, sous chacun de ses noms ?
     *
     * @param  list<string>  $noms
     */
    private static function donneAUnAutre(string $espace, string $numero, array $noms): bool
    {
        return array_filter($noms, static fn (string $nom): bool => ! (new TransmissionsDeLaPersonne)->autreNomAuNumero($espace, [$numero], $nom)) === [];
    }

    /**
     * Sans les transmissions que seule une adresse liée rattache à elle, quand leur nom ne suffit pas (initiale, un seul mot) : ces lignes sont le doute compté
     * dans `douteuses`. Un même carnet, ou l'adresse demandée, suffit à les garder.
     *
     * @param  list<Sienne>  $siennes
     * @param  array<int, string>  $douteuses
     * @return list<Sienne>
     */
    private static function sansDoute(array $siennes, string $email, array $douteuses, PersonneDuRefus $elle): array
    {
        $a = static fn (array $s, array $adresses): bool => array_filter($s['versions'], static fn (array $v): bool => in_array(mb_strtolower(trim((string) ($v['email'] ?? ''))), $adresses, true)) !== [];
        $carnets = array_filter(array_map(static fn (array $s): ?string => $a($s, [$email]) ? $s['charge']['carnet_ref'] ?? null : null, $siennes));

        return array_values(array_filter($siennes, static fn (array $s): bool => $a($s, [$email]) || in_array($s['charge']['carnet_ref'] ?? '', $carnets, true) || ! $a($s, $douteuses)
            || array_filter($s['versions'], static fn (array $v): bool => array_filter(self::parNom($v)->noms(), $elle->sonNomEntier(...)) !== []) !== []));
    }

    /**
     * {@see self::lire()}, joint à ce que cet objet a déjà relevé dans cet espace : attendre un verrou, ou recommencer après un interblocage, change ce
     * qu'on lit, et ce qui a été vu à elle le reste. À créer HORS de la transaction rejouée. Une adresse qui n'est plus rendue n'est pas opposée : elle est à vérifier.
     *
     * @return Releve
     */
    public function relever(string $espace, string $email, ?string $personKey = null): array
    {
        $lu = LecturesDuReleve::pendant(fn (): array => $this->lire($espace, $email, $personKey));
        $vu = $this->releves[$espace] ?? null;
        if ($vu !== null) {
            $lu['siennes'] = array_values(array_column($lu['siennes'], null, 'id') + array_column($vu['siennes'], null, 'id'));
            $lu['a_verifier'] = max($lu['a_verifier'], $vu['a_verifier']);
            $lu['douteuses'] = array_values(array_unique([...$lu['douteuses'], ...$vu['douteuses'], ...array_diff($vu['adresses'], $lu['adresses'])]));
            $lu['adresses'] = array_values(array_diff($lu['adresses'], $lu['douteuses']));
            $lu['fiches'] = array_values(array_unique([...$lu['fiches'], ...$vu['fiches']]));
            foreach (['a_verifier_ids', 'telephones', 'cles_nom', 'noms', 'partages'] as $cle) {
                $lu[$cle] = array_values(array_unique([...$lu[$cle], ...$vu[$cle]]));
            }
        }

        return $this->releves[$espace] = $lu;
    }

    /** @return array<string, Releve> par espace, ce que {@see self::relever()} a trouvé */
    public function releves(): array
    {
        return $this->releves;
    }

    /**
     * Met à l'écart ce que {@see self::relever()} a trouvé : ses transmissions, les propositions qu'elles ont ouvertes, et la fiche qu'elles ont créée ou
     * complétée à son nom (elle peut porter une autre adresse). Dans la transaction de l'appelant. Rejouable.
     *
     * @param  array{siennes: list<Sienne>, a_verifier: int, fiches: list<int>, ...}  $releve
     * @return array{transmissions: int, contacts: int, propositions: int}
     */
    public function ecarter(string $espace, array $releve, string $motif): array
    {
        if ($releve['a_verifier'] > 0) { // aucune coordonnée au journal
            Log::warning('rgpd.transmissions_a_verifier', ['workspace_id' => $espace, 'transmissions' => $releve['a_verifier'], 'motif' => $motif]);
        }

        return WorkspaceContext::run($espace, function () use ($espace, $releve, $motif): array {
            $n = 0;
            foreach ($releve['siennes'] as $s) {
                $marque = is_array($s['charge'][self::MARQUE] ?? null) ? $s['charge'][self::MARQUE] : ['le' => now()->toDateString(), 'motif' => $motif, 'versions' => []];
                $versions = array_values(array_unique([...(array) ($marque['versions'] ?? []), ...array_keys($s['versions'])]));
                sort($versions);
                if ($versions === ($marque['versions'] ?? null)) {
                    continue;
                }
                $carnet = $s['charge']['carnet_ref'] ?? null;
                $n += DB::update(
                    'UPDATE reseau_enrichissements SET charge = charge || jsonb_build_object(?::text, ?::jsonb), updated_at = now() WHERE workspace_id = ? AND id = ?',
                    [self::MARQUE, json_encode(['versions' => $versions] + $marque, JSON_THROW_ON_ERROR), $espace, $s['id']],
                );
                DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $s['id'])->whereIn('statut', self::EN_FILE)
                    ->update(['statut' => 'opposee'] + (is_string($carnet) ? ['lot_id' => ReseauEnrichissementIngest::empreinteEffacement($carnet)] : []));
            }
            $refs = array_column(array_filter($releve['siennes'], static fn (array $s): bool => $s['appliquee']), 'ref');

            return ['transmissions' => $n, 'contacts' => MiseAEcart::contacts($releve['fiches'], $motif), 'propositions' => $refs === [] ? 0 : DB::affectingStatement(
                "INSERT INTO propositions_champs_ecartees (proposition_id, workspace_id, motif)
                 SELECT id, workspace_id, 'demande_effacement' FROM propositions_champs WHERE workspace_id = ?::uuid AND entite = 'personne' AND reference_externe IN (SELECT jsonb_array_elements_text(?::jsonb))
                 ON CONFLICT (proposition_id) DO NOTHING",
                [$espace, json_encode($refs, JSON_THROW_ON_ERROR)],
            )];
        });
    }

    /**
     * Ses numéros connus des seules transmissions : ses fiches qui les portent refusent aussi les appels. Son nom est donné : jamais celles d'un autre.
     *
     * @param  array{telephones: list<string>, noms: list<string>, douteuses: list<string>, ...}  $releve
     * @param  ?string  $videe  l'espace d'une transmission qu'on va vider : rien ne repassera après. Ces numéros entrent aussi au registre, et toute erreur est relancée
     * @param  bool  $doute  avec `$videe` : on ne sait plus qui s'oppose à cette adresse, ces numéros restent ouverts
     * @return list<string> numéros que cette transmission seule donnait, et laissés ouverts : quelqu'un d'autre les porte, ou c'est un standard
     */
    public function fermerSesNumeros(string $email, array $releve, ?string $videe = null, bool $doute = false): array
    {
        $laisses = [];
        if ($releve['telephones'] !== [] && $releve['noms'] !== []) {
            $elle = PersonneDuRefus::parNoms($releve['noms'], [$email])->sansSuivre($releve['douteuses']);
            $horsFiches = EcartTelephone::marquerPorteurs($releve['telephones'], null, $elle, aInscrire: $videe !== null, videe: $videe);
            if ($doute) {
                return array_map('strval', array_keys($horsFiches));
            }
            $aDAutres = self::auxCandidatsOuMedias($email, $releve['noms'], array_values(array_diff(array_map('strval', array_keys(array_filter($horsFiches))), $elle->numeros()))); // ceux qu'une fiche à elle porte ailleurs sont à elle
            foreach ($horsFiches as $numero => $seul) { // la ligne vidée, plus rien ne le garderait : opposé partout, comme quand la demande est traitée avant
                if ($seul && ! in_array((string) $numero, $aDAutres, true)
                    && array_filter(EffacementCoordonneesFiches::espaces(), static fn (string $ws): bool => self::donneAUnAutre($ws, (string) $numero, $releve['noms'])) === []) {
                    app(DeduplicationService::class)->addOptOut(null, (string) $numero, source: OppositionSortante::SOURCE_ADRESSE_LIEE, reason: 'gdpr_art21', marquer: false);
                } else {
                    $laisses[] = (string) $numero;
                }
            }
        }

        return $laisses;
    }

    /**
     * Ceux de ces numéros que porte un candidat d'un autre nom, ou un média, dans n'importe quel espace, vivier compris. Refusés, ils le seraient pour eux aussi.
     * Sauf un numéro lu sur une fiche à elle, où qu'elle soit : il est à elle, donc toujours refusé.
     *
     * @param  list<string>  $noms  les siens
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public static function auxCandidatsOuMedias(string $email, array $noms, array $numeros): array
    {
        if ($numeros === []) {
            return [];
        }
        $elle = PersonneDuRefus::parNoms($noms, [$email]);
        $portes = [];
        foreach ([...EffacementCoordonneesFiches::espaces(), ...self::vivier()] as $ws) {
            $reste = array_values(array_diff($numeros, $portes));
            $portes = $reste === [] ? $portes : [...$portes, ...WorkspaceContext::run($ws, static fn (): array => $elle->autresCandidatsOuMedias($ws, $reste))];
        }

        if ($portes === []) {
            return []; // le cas ordinaire : pas une lecture de plus
        }
        $candidatures = array_filter(self::candidatures($email), static fn (stdClass $c): bool => $elle->sonNomEntier((string) $c->nom));
        $siens = [...self::numerosDeSesFiches($email), ...array_merge([], ...array_map(static fn (stdClass $c): array => PersonneDuRefus::numerosDe((string) $c->phone), $candidatures))];

        return array_values(array_filter($portes, static fn (string $n): bool => array_intersect(PersonneDuRefus::numerosDe($n), $siens) === []));
    }

    /**
     * Les numéros de ses fiches à cette adresse (contacts, corbeille comprise, et `personnes`), lus DANS chaque espace, vivier compris : sous le rôle de
     * l'application, une lecture faite hors d'un espace ne le voit pas.
     *
     * @return list<string> sous une seule écriture
     */
    private static function numerosDeSesFiches(string $email): array
    {
        $lus = array_map(static fn (string $ws): array => WorkspaceContext::run($ws, static fn (): array => EffacementCoordonneesFiches::telephonesDesContacts($email, $ws)), [...EffacementCoordonneesFiches::espaces(), ...self::vivier()]);

        return array_values(array_unique(array_merge([], ...array_map(PersonneDuRefus::numerosDe(...), array_merge([], ...$lus)))));
    }

    /**
     * Les candidatures à cette adresse, ou à la clé qui en vient, corbeille comprise : à elle si elles portent son nom.
     *
     * @return list<stdClass> `repere`, `phone`, `nom`, `created_at`
     */
    public static function candidatures(string $email): array
    {
        return array_merge([], ...array_map(static fn (string $ws): array => WorkspaceContext::run($ws, static fn (): array => array_values(DB::select(
            "SELECT 'candidature:' || id AS repere, phone, created_at, " . PersonneDuRefus::nomSql("concat_ws(' ', first_name, last_name)") . ' AS nom FROM candidates WHERE workspace_id = ? AND (email = ANY(?::citext[]) OR person_key = ?)',
            [$ws, FormesAdresse::cassesSql($email), CleDePersonne::pour($email)],
        ))), self::vivier()));
    }

    /**
     * Fiches presse et candidatures à son adresse : à elle si elles portent son nom entier ; sous un autre nom, une initiale ou sans nom, c'est un doute.
     *
     * Ses transmissions donnent son nom. Sinon, on ne sait pas qui parle : dès que deux noms différents sont connus à l'adresse, où que ce soit et même sur une
     * fiche sans numéro, tout est un doute. Aucune lecture s'il n'y a aucun numéro à juger.
     *
     * Une de ses transmissions a disparu depuis sa demande : si un autre nom était alors connu à l'adresse, tout est un doute ; sinon, seulement les fiches créées
     * après la demande.
     *
     * L'adresse était déjà opposée, ou une personne y est déjà à l'écart : des transmissions ont pu y disparaître sans demande où le noter. Tout est un doute,
     * sauf la fiche à son nom dont sa propre transmission donne aussi le numéro.
     *
     * @param  list<string>  $noms  ceux que ses transmissions lui donnent
     * @param  list<stdClass>  $lignes  `repere`, `phone`, `nom`, `created_at`
     * @param  list<string>  $transmis  les numéros que ses transmissions donnent, sous une seule écriture
     * @param  array{depuis: ?string, autre_nom: bool, ecartee: bool}  $traces  de tous les espaces, voir {@see self::traces()}
     * @return array{siens: list<string>, douteux: list<string>} leurs numéros, tels qu'écrits
     */
    public static function autresFiches(string $email, array $noms, array $lignes, array $transmis, array $traces): array
    {
        $r = ['siens' => [], 'douteux' => []];
        $aJuger = array_filter($lignes, static fn (stdClass $l): bool => trim((string) $l->phone) !== '');
        if ($aJuger === []) {
            return $r;
        }
        $dejaOpposee = $traces['ecartee'] || DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte($email))->where('reason', 'gdpr_art21')->exists();
        $elle = $traces['autre_nom'] || ($dejaOpposee && $noms === []) ? null : ($noms === [] ? self::seulNomALAdresse($email, array_map(static fn (stdClass $l): string => (string) $l->nom, $lignes)) : PersonneDuRefus::parNoms($noms, []));
        if ($elle !== null && self::unAutreDejaConnu(array_map(static fn (stdClass $l): string => (string) $l->repere, $lignes))) {
            $elle = null;
        }
        foreach ($aJuger as $l) {
            $tropRecente = $traces['depuis'] !== null && ($l->created_at === null || Carbon::parse($l->created_at)->greaterThan(Carbon::parse($traces['depuis'])));
            $doute = $tropRecente || ($dejaOpposee && array_intersect(PersonneDuRefus::numerosDe((string) $l->phone), $transmis) === []);
            $r[! $doute && $elle?->sonNomEntier((string) $l->nom) === true ? 'siens' : 'douteux'][] = (string) $l->phone;
        }

        return $r;
    }

    /**
     * Ce qu'un espace retient des transmissions disparues de cette adresse, en une ligne : sur ses demandes, depuis quand et si un autre nom était connu ; et si
     * une personne y est mise à l'écart (des transmissions ont pu y disparaître sans demande où le noter). À lire DANS chaque espace, vivier compris.
     *
     * @return array{0: string, 1: list<string>} colonnes `depuis`, `autre_nom`, `ecartee`
     */
    public static function traces(string $espace, string $email): array
    {
        return ["SELECT min(requested_at) FILTER (WHERE metadata @> ?::jsonb) AS depuis, COALESCE(bool_or(metadata @> ?::jsonb), false) AS autre_nom,
                EXISTS (SELECT 1 FROM personnes WHERE workspace_id = ? AND email_hash = ? AND opposition_at IS NOT NULL) AS ecartee
            FROM rgpd_requests WHERE workspace_id = ? AND type = 'opposition' AND subject_email = ANY(?::citext[]) AND status NOT IN ('rejected', 'expired')",
            [self::marque(self::TRANSMISSION_VIDEE), self::marque(self::AUTRE_NOM), $espace, ListeSuppression::empreinte($email), $espace, FormesAdresse::cassesSql($email)]];
    }

    private static function marque(string $cle): string
    {
        return json_encode([$cle => true], JSON_THROW_ON_ERROR);
    }

    /**
     * Une ligne vidée désigne-t-elle l'une de ces fiches de l'adresse comme portant un AUTRE nom que le sien ({@see self::fichesDAutrui()}) ? Deux personnes y
     * étaient donc connues : tout y est un doute.
     *
     * @param  list<string>  $reperes
     */
    private static function unAutreDejaConnu(array $reperes): bool
    {
        foreach (EffacementCoordonneesFiches::espaces() as $ws) {
            if (WorkspaceContext::run($ws, static fn (): array => DB::select(
                'SELECT 1 FROM reseau_enrichissements WHERE workspace_id = ? AND jsonb_exists_any(charge -> ?::text, ?::text[]) LIMIT 1',
                [$ws, self::FICHES_D_AUTRUI, '{' . implode(',', $reperes) . '}'],
            )) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Une ligne va être vidée à une adresse qui n'est pas opposée : aucune demande n'y retiendra rien. Elle garde donc le numéro interne des fiches presse et
     * candidatures de cette adresse qui portent un autre nom que le sien : si la personne s'y oppose plus tard, on saura qu'elles ne sont peut-être pas à elle.
     * Ni nom, ni coordonnée. Reçue sous un nom puis corrigée, une ligne ne compte que sous le nom corrigé, comme si elle n'était pas vidée ({@see self::nomsA()}).
     *
     * @param  list<list<string>>  $lignes  par ligne, ses noms à cette adresse
     * @return list<string> « presse:12 », « candidature:5 »
     */
    private static function fichesDAutrui(string $adresse, array $lignes): array
    {
        if (array_filter($lignes) === []) {
            return []; // une adresse que la ligne ne porte pas
        }
        $nom = PersonneDuRefus::nomSql("concat_ws(' ', first_name, last_name)");
        $lire = static fn (string $ws, string $sql, array $valeurs): array => WorkspaceContext::run($ws, static fn (): array => DB::select($sql, $valeurs));
        [$fiches, $casses] = [self::candidatures($adresse), FormesAdresse::cassesSql($adresse)];
        foreach (EffacementCoordonneesFiches::espaces() as $ws) {
            array_push($fiches, ...$lire($ws, "SELECT 'presse:' || id AS repere, {$nom} AS nom FROM journalists WHERE workspace_id = ? AND (email = ANY(?::citext[]) OR contact_id IN (SELECT id FROM contacts WHERE workspace_id = ? AND email = ANY(?::citext[])))
                AND (deleted_at IS NULL OR deleted_at IS NOT NULL)", [$ws, $casses, $ws, $casses]));
        }
        $autre = static fn (stdClass $f, array $noms): bool => $noms !== [] && array_filter($noms, static fn (string $n): bool => ! PersonneDuRefus::nomsDifferents($n, (string) $f->nom)) === [];
        $dAutrui = array_filter($fiches, static fn (stdClass $f): bool => array_filter($lignes, static fn (array $noms): bool => $autre($f, $noms)) !== []);

        return array_values(array_unique(array_map(static fn (stdClass $f): string => (string) $f->repere, $dAutrui)));
    }

    /**
     * Pour une ligne qu'on vide à l'échéance de sa durée : {@see self::fichesDAutrui()} à chacune de ses adresses, sous chacun de ses noms, en plus des repères
     * qu'elle garde déjà. Vide, la clé est absente.
     *
     * @param  array<string, mixed>  $charge
     * @return array<string, list<string>>
     */
    public static function fichesDUnAutreNom(array $charge): array
    {
        $personnes = AppliquerEnrichissement::personnes($charge);
        $reperes = (array) ($charge[self::FICHES_D_AUTRUI] ?? []);
        foreach (array_unique(array_filter(array_map(self::adresse(...), $personnes))) as $adresse) {
            array_push($reperes, ...self::fichesDAutrui($adresse, [self::nomsA($adresse, $personnes)]));
        }
        $reperes = array_values(array_unique($reperes));

        return $reperes === [] ? [] : [self::FICHES_D_AUTRUI => $reperes];
    }

    /** @param  array<string, mixed>  $personne */
    private static function adresse(array $personne): string
    {
        return mb_strtolower(trim((string) ($personne['email'] ?? '')));
    }

    /**
     * @param  list<array<string, mixed>>  $personnes  les versions d'une même ligne
     * @return list<string> son nom à cette adresse, dans la dernière version qui en porte un : le nom reçu, une fois corrigé, est peut-être celui d'un autre
     */
    private static function nomsA(string $adresse, array $personnes): array
    {
        return array_slice(array_merge([], ...array_map(static fn (array $p): array => self::adresse($p) === $adresse ? self::parNom($p)->noms() : [], $personnes)), -1);
    }

    /**
     * Une transmission a disparu avant le traitement quand deux noms étaient connus à l'adresse : celle qui reste est peut-être à l'autre personne, les numéros
     * qu'elle seule donne sont un doute. Pas ceux d'une fiche à cette adresse (contact, `personnes`), dans n'importe quel espace.
     *
     * @param  list<string>  $transmis  les numéros des transmissions
     * @return list<string> les douteux, sous une seule écriture
     */
    public static function transmisDouteux(string $email, array $transmis, bool $autreNom): array
    {
        return $transmis === [] || ! $autreNom ? [] : array_values(array_diff($transmis, self::numerosDeSesFiches($email)));
    }

    /**
     * La personne de cette adresse, si un seul nom y est connu : contacts, presse, `personnes`, file, candidatures, vivier compris. Null si deux y répondent.
     *
     * @param  list<string>  $noms  ceux qu'on tient d'ailleurs : ses fiches presse, la transmission qui va disparaître
     */
    private static function seulNomALAdresse(string $email, array $noms): ?PersonneDuRefus
    {
        [$cle, $casses] = [CleDePersonne::pour($email), FormesAdresse::cassesSql($email)];
        $elle = LecturesDuReleve::pendant(static fn (): PersonneDuRefus => (new TransmissionsDeLaPersonne)->entiere(PersonneDuRefus::parAdresse($email, $cle), [])); // ne lit ni les candidatures, ni le vivier
        $nom = PersonneDuRefus::nomSql("concat_ws(' ', first_name, last_name)") . ' AS nom';
        foreach (self::vivier() as $ws) { // les deux tables en une lecture
            array_push($noms, ...array_map(static fn (stdClass $l): string => (string) $l->nom, WorkspaceContext::run($ws, static fn (): array => DB::select(
                "SELECT {$nom} FROM personnes WHERE workspace_id = ? AND (email = ANY(?::citext[]) OR email_hash = ? OR person_key = ?) UNION SELECT {$nom} FROM candidates WHERE workspace_id = ? AND (email = ANY(?::citext[]) OR person_key = ?)",
                [$ws, $casses, ListeSuppression::empreinte($email), $cle, $ws, $casses, $cle],
            ))));
        }
        $noms = array_values(array_unique(array_filter([...$elle->noms(), ...$noms], static fn (string $n): bool => trim($n) !== '')));
        foreach ($noms as $a) {
            if ($elle->ambigue() || array_filter($noms, static fn (string $b): bool => PersonneDuRefus::nomsDifferents($a, $b)) !== []) {
                return null;
            }
        }

        return PersonneDuRefus::parNoms($noms, []);
    }

    /** @return list<string> l'espace du vivier, que `espaces()` ne rend pas ; corbeille comprise */
    public static function vivier(): array
    {
        return array_values(array_map('strval', DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)
            ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->pluck('id')->all()));
    }

    // ── L'opposition (art. 21) ──────────────────────────────────────────────

    /**
     * Ferme ce que ses transmissions relient à elle : ses autres adresses, si personne d'autre ne les porte, et ses fiches, qui refusent les appels.
     *
     * @param  Releve  $releve
     * @return list<string> voir {@see self::fermerSesNumeros()}
     */
    public function opposer(string $espace, string $email, array $releve, string $source, string $reason, bool $avantDeVider = false, bool $doute = false): array
    {
        foreach ($releve['adresses'] as $adresse) {
            app(DeduplicationService::class)->addOptOut($adresse, null, source: $source, reason: $reason, scopes: DeduplicationService::UNIVERS_OPPOSITION);
        }
        $releve['fiches'] === [] || WorkspaceContext::run($espace, static function () use ($espace, $releve): void {
            foreach ($releve['fiches'] as $fiche) {
                EcartTelephone::marquerFiche($espace, $fiche);
            }
        });

        return $this->fermerSesNumeros($email, $releve, $avantDeVider ? $espace : null, $doute);
    }

    /**
     * Ses transmissions encore en file, relevées par {@see self::relever()}, sont mises de côté : opposées, donc plus montrées ni validables, et GARDÉES
     * ENTIÈRES. Une ligne douteuse attend un humain. Dans la transaction de l'opposition, sous ses verrous. Rejouable.
     *
     * Le carnet est fermé, comme à tout refus ({@see ReseauEnrichissementIngest::carnetOppose()}). Sauf si la ligne en file d'un autre nom, ou d'on ne sait qui,
     * s'y trouve : la fermeture la refuserait aussi. Le carnet n'est alors fermé qu'à elle, à son nom, par la même marque que pour un effacement.
     */
    public function mettreDeCote(): void
    {
        foreach (array_filter($this->releves, static fn (array $r): bool => $r['siennes'] !== []) as $espace => $releve) {
            WorkspaceContext::run((string) $espace, static function () use ($espace, $releve): void {
                $enFile = static fn (): Builder => DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('statut', self::EN_FILE);
                $siennes = array_column($releve['siennes'], 'id');
                foreach ($releve['siennes'] as $s) {
                    $carnet = is_string($s['charge']['carnet_ref'] ?? null) ? $s['charge']['carnet_ref'] : null;
                    $partage = $carnet !== null && $enFile()->whereNotIn('id', $siennes)->whereRaw("charge->>'carnet_ref' = ?", [$carnet])->whereRaw("jsonb_typeof(charge->'personne') = 'object'")->exists();
                    $marque = json_encode([self::MARQUE => ['le' => now()->toDateString(), 'motif' => 'opposition', 'versions' => array_keys($s['versions'])]], JSON_THROW_ON_ERROR);
                    $enFile()->where('id', $s['id'])->update(['statut' => 'opposee', 'updated_at' => now()]
                        + ($carnet === null ? [] : ['lot_id' => $partage ? ReseauEnrichissementIngest::empreinteEffacement($carnet) : ReseauEnrichissementIngest::empreinteCarnet($carnet)])
                        + ($partage ? ['charge' => DB::raw('charge || ' . DB::getPdo()->quote($marque) . '::jsonb')] : []));
                }
            });
        }
    }

    /**
     * AVANT de vider des transmissions : après, plus rien ne dit ce qu'elles reliaient à la personne qui s'oppose. Sa demande compte dès son dépôt, et c'est
     * elle qui fait vider ; on fait donc ici, avec ces lignes, ce que son traitement ne pourra plus faire. Rien n'est gardé de plus.
     *
     * Seulement pour une opposition de la PERSONNE (art. 21) : ni pour une désinscription, ni pour un refus de son entreprise, ni pour un effacement. Au doute,
     * rien n'est marqué : le nombre va au journal. Une panne remonte et annule tout : la ligne n'est pas vidée, l'essai suivant refait le geste.
     *
     * @param  ?int  $ligne  la transmission qu'on décide
     * @param  list<stdClass>  $connues  ce qu'on sait d'elle par ailleurs (`email`)
     * @param  ?array<string, mixed>  $arrivee  la personne d'une transmission refusée à l'arrivée : elle n'est pas en base, et n'y sera pas
     * @return array<string, list<string>> ce que la `charge` de la ligne vidée garde, presque toujours rien : voir {@see self::fichesDAutrui()}
     */
    public static function avantDeVider(string $espace, ?string $carnet, ?int $ligne, array $connues = [], ?array $arrivee = null): array
    {
        $charges = DB::table('reseau_enrichissements')->where('workspace_id', $espace)
            ->where(static fn (Builder $q): Builder => $q->where('id', $ligne)->orWhereRaw("charge->>'carnet_ref' = ?", [$carnet]))->pluck('charge')->all();
        $lignes = [$arrivee === null ? [] : [$arrivee], ...array_map(static fn (mixed $c): array => AppliquerEnrichissement::personnes(json_decode((string) $c, true, 512, JSON_THROW_ON_ERROR)), $charges)];
        $personnes = array_merge(...$lignes);
        $adresses = array_values(array_unique(array_filter(array_map(static fn (mixed $a): string => mb_strtolower(trim((string) $a)), [...array_column($personnes, 'email'), ...array_column($connues, 'email')]))));
        sort($adresses);
        $statuts = (new StatutOpposition)->pourLignes($espace, array_map(static fn (string $a): array => ['email' => $a, 'siren' => null], $adresses), sansRebondsDurs: true, sansEffacements: true);
        $dAutrui = [];
        $comptes = []; // un numéro laissé ouvert ne compte qu'une fois, même donné par deux chemins ou à deux adresses
        foreach ($adresses as $i => $adresse) {
            if (! in_array('art21', $statuts[$i]['motifs'], true)) {
                array_push($dAutrui, ...self::fichesDAutrui($adresse, array_values(array_map(static fn (array $l): array => self::nomsA($adresse, $l), $lignes))));

                continue;
            }
            $t = new self(opposition: true);
            [$releve, $autreNom, $aUnAutre] = LecturesDuReleve::pendant(static function () use ($t, $espace, $adresse, $arrivee, $personnes): array {
                $releve = $t->relever($espace, $adresse);
                $noms = array_map(static fn (array $p): array => self::parNom($p)->noms(), $personnes);
                $autreNom = self::seulNomALAdresse($adresse, array_merge([], ...$noms)) === null;
                if ($arrivee === null || mb_strtolower(trim((string) ($arrivee['email'] ?? ''))) !== $adresse) {
                    return [$releve, $autreNom, false];
                }
                // Les transmissions relevées sont celles d'un autre nom que la personne qui arrive : laquelle des deux s'oppose, on ne le sait pas.
                $aUnAutre = $releve['siennes'] !== [] && array_filter($releve['noms'], static fn (string $n): bool => PersonneDuRefus::nomsDifferents($n, $noms[0][0] ?? '')) !== []; // `$personnes` commence par elle

                return [self::avecArrivee($releve, $adresse, $arrivee), $autreNom, $aUnAutre];
            });
            // Noter d'abord : toujours. Une désinscription ou une plainte ferme aussi l'adresse : d'autres ont pu y être refusés avant, sans trace.
            $doute = self::noterVidage($espace, $adresse, $autreNom) || $aUnAutre || array_diff($statuts[$i]['motifs'], ['art21']) !== [];
            $laisses = $t->opposer($espace, $adresse, $releve, OppositionSortante::SOURCE_ADRESSE_LIEE, 'gdpr_art21', avantDeVider: true, doute: $doute);
            $ouverts = array_diff(array_unique([...$laisses, ...array_merge([], ...array_map(PersonneDuRefus::numerosDe(...), $releve['partages']))]), $comptes);
            $comptes = [...$comptes, ...$ouverts];
            $aVerifier = $releve['a_verifier'] + count($releve['douteuses']) + count($ouverts);
            if ($aVerifier > 0) { // aucune coordonnée au journal
                Log::warning('rgpd.transmissions_a_verifier', ['workspace_id' => $espace, 'transmissions' => $aVerifier, 'motif' => 'gdpr_art21']);
            }
        }

        return $dAutrui === [] ? [] : [self::FICHES_D_AUTRUI => array_values(array_unique($dAutrui))];
    }

    /**
     * Le traitement ne verra plus cette ligne : la demande retient qu'elle a existé, et si un autre nom était alors connu à l'adresse.
     *
     * @return bool une transmission y avait peut-être déjà disparu, et son nom avec elle : celle-ci est peut-être à une autre personne, on ne sait plus qui s'oppose
     */
    private static function noterVidage(string $espace, string $adresse, bool $autreNom): bool
    {
        $marques = [self::TRANSMISSION_VIDEE => true] + ($autreNom ? [self::AUTRE_NOM => true] : []);
        // Une demande sans détail peut porter « [] », qui ne garderait pas la clé.
        $notees = DB::select(
            "WITH d AS (SELECT id, metadata @> ?::jsonb OR EXISTS (SELECT 1 FROM opt_out o WHERE o.email_hash = ? AND o.created_at <= rgpd_requests.created_at)
                OR EXISTS (SELECT 1 FROM personnes p WHERE p.workspace_id = rgpd_requests.workspace_id AND p.email_hash = ? AND p.opposition_at <= rgpd_requests.created_at) AS deja FROM rgpd_requests WHERE workspace_id = ? AND type = 'opposition' AND subject_email = ANY(?::citext[]) AND status NOT IN ('rejected', 'expired') ORDER BY id FOR UPDATE)
            UPDATE rgpd_requests r SET metadata = CASE WHEN jsonb_typeof(r.metadata) = 'object' THEN r.metadata ELSE '{}'::jsonb END || ?::jsonb FROM d WHERE r.id = d.id RETURNING d.deja",
            [self::marque(self::TRANSMISSION_VIDEE), ListeSuppression::empreinte($adresse), ListeSuppression::empreinte($adresse), $espace, FormesAdresse::cassesSql($adresse), json_encode($marques, JSON_THROW_ON_ERROR)],
        );

        // Ou l'adresse était déjà fermée avant la demande, quelle qu'en soit la raison : elle ne dit rien de ce qui y a disparu plus tôt.
        // Sans demande où le noter (adresse liée, demande d'un autre espace, personne mise à l'écart), rien ne dit si une autre a déjà disparu : un doute.
        return $notees === [] || in_array(true, array_column($notees, 'deja'), true);
    }

    /**
     * Le numéro et le nom qu'apporte une transmission refusée à l'arrivée, à l'adresse opposée ; sauf si on y connaît quelqu'un d'autre.
     *
     * @param  Releve  $releve
     * @param  array<string, mixed>  $arrivee
     * @return Releve
     */
    private static function avecArrivee(array $releve, string $adresse, array $arrivee): array
    {
        $nom = self::parNom($arrivee);
        $qui = (new TransmissionsDeLaPersonne)->entiere(PersonneDuRefus::parAdresse($adresse, CleDePersonne::pour($adresse)), []);
        if (! $nom->nommee() || $qui->ambigue() || array_filter($qui->noms(), static fn (string $n): bool => $nom->autreNom($n)) !== []) {
            return ['a_verifier' => $releve['a_verifier'] + 1] + $releve;
        }
        $telephone = trim((string) ($arrivee['telephone'] ?? ''));

        return ['noms' => array_values(array_unique([...$releve['noms'], ...$nom->noms()])),
            'telephones' => array_values(array_unique([...$releve['telephones'], ...($telephone === '' ? [] : [$telephone])]))] + $releve;
    }

    /**
     * Les versions mises à l'écart de cette transmission, selon qu'elles portent l'un des noms de cette personne ou celui d'une autre.
     *
     * @param  array<string, mixed>  $charge
     * @param  list<array<string, mixed>>  $personne  sous ses versions
     * @return array{siennes: list<int>, autres: list<int>}
     */
    public static function ecartees(array $charge, array $personne): array
    {
        $r = ['siennes' => [], 'autres' => []];
        $versions = array_filter(AppliquerEnrichissement::personnes($charge), static fn (int $rang): bool => self::estEcartee($charge, $rang), ARRAY_FILTER_USE_KEY);
        $elle = $versions === [] ? null : PersonneDuRefus::parNoms(array_map(static fn (array $p): string => trim((string) ($p['prenom'] ?? '') . ' ' . (string) ($p['nom'] ?? '')), $personne), []);
        foreach ($versions as $rang => $v) {
            $autre = array_filter(self::parNom($v)->noms(), static fn (string $n): bool => $elle?->autreNom($n) === true) !== [];
            $r[$autre ? 'autres' : 'siennes'][] = $rang;
        }

        return $r;
    }

    /** @param  array<string, mixed>  $p  prenom, nom */
    public static function parNom(array $p): PersonneDuRefus
    {
        return PersonneDuRefus::parNoms([trim((string) ($p['prenom'] ?? '') . ' ' . (string) ($p['nom'] ?? ''))], []);
    }

    /**
     * @param  array<string, mixed>  $personne
     * @param  bool  $sur  faux : on ne sait pas si c'est elle qui a demandé l'effacement ; le même nom sera alors signalé, pas refusé
     * @return array<string, string|true>
     */
    public static function traceDuNom(string $carnet, array $personne, bool $sur): array
    {
        return [self::NOM_EFFACE => self::empreinteDuNom($carnet, $personne)] + ($sur ? [] : ['doute' => true]);
    }

    /**
     * Cette ligne d'un effacement est-elle à cette personne, à son nom ? Mise à l'écart, elle le dit en clair ; vide, par son empreinte : le même nom, dans
     * les deux ordres, sans accent ; une initiale ou une autre orthographe ne se reconnaît pas.
     *
     * @param  array<string, mixed>  $charge
     * @param  list<array<string, mixed>>  $personne  sous ses versions
     */
    public static function estLeNomEfface(array $charge, string $carnet, array $personne): bool
    {
        if (self::ecartees($charge, $personne)['siennes'] !== []) {
            return true;
        }

        return is_string($charge[self::NOM_EFFACE] ?? null) && ! isset($charge['doute'])
            && array_filter($personne, static fn (array $p): bool => hash_equals($charge[self::NOM_EFFACE], self::empreinteDuNom($carnet, $p))) !== [];
    }

    /** @param  array<string, mixed>  $p */
    private static function empreinteDuNom(string $carnet, array $p): string
    {
        return hash_hmac('sha256', 'effacement|' . $carnet . '|' . (self::parNom($p)->noms()[0] ?? ''), (string) config('app.key'));
    }

    // ── Ce que l'écran peut encore montrer ──────────────────────────────────

    /**
     * Cette version (0 reçue, 1 corrigée ; `null` : celle qui a été appliquée) est-elle à l'écart ?
     *
     * @param  array<string, mixed>  $charge
     */
    public static function estEcartee(array $charge, ?int $version): bool
    {
        $ecartees = is_array($charge[self::MARQUE] ?? null) ? (array) ($charge[self::MARQUE]['versions'] ?? []) : [];

        return in_array($version ?? count(AppliquerEnrichissement::personnes($charge)) - 1, $ecartees, true);
    }

    /**
     * Personne d'autre ne porte-t-elle cette adresse, dans aucun espace, vivier compris ? Un oui ou un non, rien de ce qui a été lu.
     *
     * Règle du 24/12/2026 : une ligne douteuse (sans nom, un nom seul ou à une initiale, l'adresse générique d'une entreprise ou d'un média) suffit à dire non.
     */
    private static function aElleSeule(string $adresse, PersonneDuRefus $elle): bool
    {
        if (QualificationEmail::type($adresse) === 'generique') {
            return false;
        }
        [$lecture, $casses] = [new TransmissionsDeLaPersonne, FormesAdresse::casses($adresse)];
        $lues = [];
        foreach (EffacementCoordonneesFiches::espaces() as $ws) {
            array_push($lues, ...$lecture->nomsALAdresseMeme($ws, $adresse, $elle));
            if (WorkspaceContext::run($ws, static fn (): bool => DB::table('companies')->where('workspace_id', $ws)->whereIn('email_generic', $casses)->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->exists()
                || DB::table('media')->where('workspace_id', $ws)->whereIn('email', $casses)->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->exists())) {
                return false;
            }
        }
        $qui = $lecture->entiere(PersonneDuRefus::parAdresse($adresse, CleDePersonne::pour($adresse)), []);
        $noms = $qui->noms();
        foreach (self::vivier() as $vivier) {
            foreach (WorkspaceContext::run($vivier, static fn (): array => DB::table('candidates')->where('workspace_id', $vivier)->whereIn('email', $casses)->get(['first_name', 'last_name', 'deleted_at'])->all()) as $c) {
                $lues[] = self::parNom(['prenom' => $c->first_name, 'nom' => $c->last_name])->noms()[0] ?? '';
            }
        }

        return ! $qui->ambigue() && array_filter($lues, static fn (string $nom): bool => ! $elle->sonNomEntier($nom)) === []
            && array_filter($noms, static fn (string $nom): bool => $elle->autreNom($nom)) === [];
    }

    // ── La recherche ────────────────────────────────────────────────────────

    /** @return array{0: list<Sienne>, 1: int, 2: PersonneDuRefus, 3: list<int>} ses transmissions, le nombre de celles qu'un humain doit regarder, elle, et leurs numéros */
    private function trouver(string $espace, string $email, ?string $personKey): array
    {
        $email = mb_strtolower(trim($email));
        $cle = $personKey ?? CleDePersonne::pour($email);
        if (! DB::table('reseau_enrichissements')->where('workspace_id', $espace)->exists()) {
            return [[], 0, PersonneDuRefus::parAdresse($email, $cle), []]; // canal jamais ouvert : rien à chercher
        }
        $lecture = new TransmissionsDeLaPersonne;
        // Son nom : celui qu'on lui connaît à l'adresse demandée, AVANT de suivre carnets et fiches, qui peuvent porter celui d'un autre.
        $elle = $lecture->entiere(PersonneDuRefus::parAdresse($email, $cle), [], $espace);
        // Cherchée partout, comme pour l'avis au site : lui seul se souvient d'une autre personne de cette adresse dont la ligne a été vidée. Seules les
        // lignes de CET espace sont ensuite lues.
        $trouvees = $lecture->chercher(PersonneDuRefus::parAdresse($email, $cle));
        $noms = $lecture->nomsParVersion($espace, array_map('strval', array_keys($trouvees)));
        $siennes = [];
        $aVerifier = [];
        foreach ($noms === [] ? [] : DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('id', array_keys($noms))->orderBy('id')
            ->get(['id', 'subject_ref', 'statut', 'charge', 'cible_contact_id', 'recu_le', 'information_tiers_version']) as $l) {
            $charge = json_decode((string) $l->charge, true, 512, JSON_THROW_ON_ERROR);
            $personnes = AppliquerEnrichissement::personnes($charge);
            if ($personnes === []) {
                continue; // vidée, ou entreprise seule : plus rien d'elle
            }
            $versions = $trouvees[$l->subject_ref]['doute'] || $elle->ambigue() ? [] : array_filter($personnes, static fn (int $rang): bool => self::sonNom($elle, $noms[(int) $l->id][$rang] ?? ''), ARRAY_FILTER_USE_KEY);
            if ($versions === []) {
                $aVerifier[] = (int) $l->id;

                continue;
            }
            // Nom ET adresse corrigés ensemble : l'autre version, et la fiche, sont peut-être aussi les siennes. Un humain regarde.
            if (! isset($versions[count($personnes) - 1])) {
                $aVerifier[] = (int) $l->id;
            }
            $siennes[] = ['id' => (int) $l->id, 'ref' => (string) $l->subject_ref, 'statut' => (string) $l->statut, 'charge' => $charge, 'versions' => $versions, 'partagee' => count($versions) < count($personnes),
                'appliquee' => isset($versions[count($personnes) - 1]), 'cible' => $l->cible_contact_id === null ? null : (int) $l->cible_contact_id, 'recu_le' => (string) $l->recu_le, 'information' => $l->information_tiers_version];
        }

        return [$siennes, count($aVerifier), $elle, $aVerifier];
    }

    private static function sonNom(PersonneDuRefus $elle, string $nom): bool
    {
        return trim($nom) !== '' && $elle->nommee() && ! $elle->autreNom($nom);
    }

    /** @return list<int> ses fiches contact (une ligne de la file a un identifiant négatif) */
    private static function fiches(PersonneDuRefus $elle): array
    {
        return array_values(array_filter($elle->ids(), static fn (int $id): bool => $id > 0));
    }

    /**
     * Les fiches que ses transmissions ont créées ou complétées, et qui portent son nom. Corbeille comprise.
     *
     * @param  list<Sienne>  $siennes
     * @return array<int, array<string, ?string>>
     */
    private function sesFiches(string $espace, array $siennes, PersonneDuRefus $elle): array
    {
        $cibles = array_values(array_unique(array_filter(array_map(static fn (array $s): int => $s['appliquee'] ? (int) $s['cible'] : 0, $siennes))));
        $ids = array_map(static fn (stdClass $f): int => (int) $f->id, array_filter(
            $cibles === [] ? [] : PersonneDuRefus::lire($espace, 'id = ANY(?::bigint[])', ['{' . implode(',', $cibles) . '}']),
            static fn (stdClass $f): bool => self::sonNom($elle, (string) $f->nom),
        ));

        return $ids === [] ? [] : array_map(
            static fn (stdClass $f): array => ['prenom' => $f->first_name, 'nom' => $f->last_name, 'fonction' => $f->title, 'email' => $f->email, 'telephone' => $f->phone],
            DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $ids)->get(['id', ...self::CHAMPS, 'deleted_at'])->keyBy('id')->all(),
        );
    }

    /**
     * Ce que le journal garde d'elle : la valeur écrite, si la version appliquée est la sienne ; la valeur d'avant, si la fiche est la sienne et que cette
     * valeur n'y venait pas de la transmission d'un autre.
     *
     * @param  list<Sienne>  $siennes
     * @param  list<int>  $fiches
     * @return array<int, list<array{champ: string, valeur_avant: ?string, valeur_apres: ?string, le: string}>> par transmission
     */
    private function modifications(string $espace, array $siennes, array $fiches): array
    {
        $appliquees = array_column(array_filter($siennes, static fn (array $s): bool => $s['appliquee']), 'id', 'id');
        $cibles = array_values(array_filter(array_column($siennes, 'cible')));
        $lignes = $cibles === [] ? [] : DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('entite', Propositions::PERSONNE)->whereIn('entite_id', $cibles)
            ->whereIn('champ', self::CHAMPS)->where('geste', '!=', 'rattachement')->orderBy('id')->get(['enrichissement_id', 'entite_id', 'geste', 'champ', 'valeur_avant', 'valeur_apres', 'le'])->all();
        $dAutrui = [];
        foreach ($lignes as $j) {
            if ($j->geste !== 'annulation' && ! isset($appliquees[(int) $j->enrichissement_id]) && $j->valeur_apres !== null) {
                $dAutrui["{$j->entite_id}|{$j->champ}|{$j->valeur_apres}"] = true;
            }
        }
        $r = [];
        foreach ($lignes as $j) {
            $enr = (int) $j->enrichissement_id;
            $deLaFiche = static fn (?string $v): ?string => in_array((int) $j->entite_id, $fiches, true) && ! isset($dAutrui["{$j->entite_id}|{$j->champ}|{$v}"]) ? $v : null;
            // Une annulation fait le chemin inverse : la valeur transmise est « avant », celle de la fiche « après ».
            [$avant, $apres] = $j->geste === 'annulation' ? [$j->valeur_avant, $deLaFiche($j->valeur_apres)] : [$deLaFiche($j->valeur_avant), $j->valeur_apres];
            if (isset($appliquees[$enr]) && ($avant !== null || $apres !== null)) {
                $r[$enr][] = ['champ' => (string) $j->champ, 'valeur_avant' => $avant, 'valeur_apres' => $apres, 'le' => (string) $j->le];
            }
        }

        return $r;
    }

    /**
     * @param  list<Sienne>  $siennes
     * @return array<string, list<array{champ: string, valeur_proposee: string}>> par référence
     */
    private function propositions(string $espace, array $siennes): array
    {
        $r = [];
        foreach ($siennes === [] ? [] : DB::table('propositions_champs')->where('workspace_id', $espace)->where('entite', Propositions::PERSONNE)->whereIn('reference_externe', array_column($siennes, 'ref'))
            ->orderBy('id')->get(['reference_externe', 'champ', 'valeur_proposee']) as $p) {
            $r[(string) $p->reference_externe][] = ['champ' => (string) $p->champ, 'valeur_proposee' => (string) $p->valeur_proposee];
        }

        return $r;
    }

    /**
     * @param  ?array<string, mixed>  $personne
     * @return ?array<string, mixed>
     */
    private static function donnees(?array $personne): ?array
    {
        return $personne === null ? null : array_replace(array_fill_keys(self::PERSONNE, null), array_intersect_key($personne, array_flip(self::PERSONNE)));
    }
}
