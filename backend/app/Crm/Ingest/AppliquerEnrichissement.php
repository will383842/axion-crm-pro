<?php

namespace App\Crm\Ingest;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\FichesProtegees;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Opposition\OppositionsTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Propositions\PropositionImpossible;
use App\Crm\Propositions\Propositions;
use App\Crm\Rgpd\CauseEffacement;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * MC-04 — application d'un contact transmis par un apporteur, APRÈS la décision d'un humain (plan 14 §5.1-5.3).
 * ÉTEINT : il refuse tant que la réception est fermée. Seule la route de MC-06 l'appelle, et elle exige le rôle owner.
 *
 *  - Une transaction : ligne de file, entreprises candidates puis personnes connues verrouillées, OPPOSITION relue, écritures.
 *  - L'opposition se lit sur la transmission ET sur chaque personne RECONNUE, même non choisie (`reconnaitre()`) : même e-mail, même
 *    numéro, même carnet, ou même nom dans TOUTE entreprise candidate, choisie ou non, corbeille comprise. Créer « une autre fiche »
 *    ne contourne donc pas un refus. Une homonyme d'une entreprise non candidate n'est pas elle. Opposée : statut définitif, charge
 *    vidée, tout le carnet fermé, rien d'écrit. Aucune erreur de lecture n'est attrapée.
 *  - La comparaison aux fiches est REFAITE au moment du clic (`ReseauEnrichissementIngest::recomparer()`) : une fiche créée depuis la réception devient
 *    candidate. L'écran a montré autre chose : 409, l'humain revoit avant de décider.
 *  - Un carnet = une personne : ce que ses AUTRES transmissions disent d'elle (ancienne adresse, ancien numéro) compte aussi, quel
 *    que soit leur statut (`autresDuCarnet()`). Cela sert à l'opposition et à ne pas créer une seconde fiche : jamais à choisir une cible.
 *  - COMPARER PUIS ÉCRIRE : seul un champ vide et libre est rempli. Valeur différente, champ `declared`/`manual` ou fiche
 *    protégée : PROPOSITION (`Propositions`, référence = la transmission), que le propriétaire accepte ou refuse.
 *  - Sans proposition possible (identifiants, e-mail de personne, site) : SIREN/SIRET ou e-mail différents, ou déjà portés
 *    ailleurs = refus ; site différent = laissé dans la file (site vide, mais adresses d'un ancien site en quarantaine : proposition).
 *    Prénom et nom jamais modifiés.
 *  - Une COORDONNÉE fermée ne ferme pas la personne : une adresse qui a rebondi, ou un numéro que refuse un contact de l'entreprise ou l'un de ses
 *    homonymes connus par une fusion (`contacts.metadata.homonymes_fusion`), n'est ni écrite ni proposée ; le reste l'est (`permises()`).
 *  - Site : méthode `guess…`, donc non vérifié, en quarantaine (`QuarantaineSite`). E-mail : `email_status = unknown`.
 *  - MC-06 : l'humain peut corriger une valeur transmise (`valeurs`) et accepter tout de suite une proposition (`conflits_acceptes`,
 *    par `Propositions::accepter`, donc tracée). L'opposition se lit alors sur la valeur reçue ET sur la valeur corrigée.
 *  - Corbeille jamais restaurée ; média, journaliste, apporteur : refus. Aucune suppression, aucun envoi.
 *  - RETOUR ARRIÈRE (MC-05) : une ligne de journal par colonne écrite et par fiche créée, sous un même lot ; les
 *    propositions ouvertes se retrouvent par leur `reference_externe`.
 */
final class AppliquerEnrichissement
{
    public const ORIGINE = 'apporteur';

    private const TABLES = [Propositions::ENTREPRISE => 'companies', Propositions::PERSONNE => 'contacts'];

    /** Méthode de site « devinée » (préfixe `guess`) : jamais considérée comme vérifiée. */
    private const METHODE_SITE = SiteFiable::PREFIXE_DEVINE . '_apporteur';

    /** Reprises si la base a dû trancher un interblocage (la transaction entière a été annulée). */
    public const ESSAIS = 3;

    /** Une sélection multiple s'enchaîne sous un même lot pendant ce délai. */
    private const LOT_OUVERT_MINUTES = 60;

    /**
     * Clé de la `charge` : la personne telle que l'humain l'a corrigée à la validation. Lue SEULEMENT pour l'opposition (la fiche et le journal
     * peuvent ne plus porter la valeur, ou ne l'avoir jamais portée) ; jamais montrée ; vidée avec la charge. Absente : rien n'a été corrigé, ou
     * validation plus ancienne.
     */
    private const CORRIGEE = 'personne_corrigee';

    /**
     * Clé de la `charge` : {alerte, par, le}. L'humain a confirmé que c'est une autre personne malgré cette alerte. Ni nom ni coordonnée : le compte, la
     * date et le code de l'alerte. Preuve de la décision ; ni l'écran ni la copie ne la montrent.
     */
    private const CONFIRMATION = 'confirmation_humaine';

    /** Marques d'opposition posées sur la fiche elle-même (`metadata`), en plus de « ne pas appeler ». */
    private const MARQUES = ['mis_a_l_ecart_le', 'opposition_presse_le'];

    public function __construct(private readonly ReseauEnrichissementIngest $reception, private readonly Propositions $propositions) {}

    /**
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, confirme_autre_personne?: bool, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @return string identifiant du lot (une décision = un lot)
     *
     * @throws EnrichissementRefuse
     */
    public function appliquer(string $espace, int $enrichissementId, string $par, array $choix = []): string
    {
        if (! ReseauEnrichissementIngest::ouverte()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FERME);
        }
        $lot = $choix['lot'] ?? (string) Str::uuid();
        try {
            $applique = WorkspaceContext::run($espace, fn (): bool => DB::transaction(
                function () use ($espace, $enrichissementId, $par, $choix, $lot): bool {
                    try {
                        return $this->dansTransaction($espace, $enrichissementId, $par, $choix, $lot);
                    } catch (Throwable $e) {
                        throw EcartTelephone::interblocage($e) ?? $e; // sinon, il ne serait pas rejoué
                    }
                },
                self::ESSAIS,
            ));
        } catch (QueryException $e) {
            // Unicité (SIREN, ou même nom dans la même entreprise, corbeille comprise) : tout est annulé, jamais de doublon.
            throw $e->getCode() === '23505' ? new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT) : $e;
        }
        if (! $applique) {
            throw new EnrichissementRefuse(EnrichissementRefuse::OPPOSEE);
        }

        return $lot;
    }

    /**
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, confirme_autre_personne?: bool, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @return bool faux : opposée (l'état de la file est écrit, aucune fiche ne l'est)
     */
    private function dansTransaction(string $espace, int $id, string $par, array $choix, string $lot): bool
    {
        // Une décision à la fois par espace : aucun index n'interdit deux personnes à la même adresse.
        ReseauEnrichissementIngest::verrouiller($espace);
        $ligne = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first();
        if (! $ligne instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        if (! in_array($ligne->statut, ['a_valider', 'a_arbitrer'], true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::DEJA_DECIDEE);
        }
        // Refaite au moment du clic, sous le verrou : si elle ne dit plus ce que l'écran a montré, l'empreinte diffère et rien n'est écrit.
        // Sans empreinte, personne n'a rien vu : seules comptent les fiches de la réception, et une fiche arrivée depuis fait refuser (doublon).
        $ligne = isset($choix['empreinte']) ? $this->reception->recomparer($espace, $ligne) : $ligne;
        if (isset($choix['lot'])) {
            $this->verifierLot($espace, $lot, $par);
        }
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $e = is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : [];
        $recue = $p = is_array($charge['personne'] ?? null) ? $charge['personne'] : null;
        // Les valeurs corrigées par l'humain remplacent celles reçues, qui restent dans la file.
        $corrigees = $choix['valeurs'] ?? [];
        $e = $e === [] ? [] : array_replace($e, $corrigees['entreprise'] ?? []);
        $p = $p === null ? null : array_replace($p, $corrigees['personne'] ?? []);
        if ($p === null && (($corrigees['personne'] ?? []) !== [] || ($choix['sans_completer'] ?? false))) {
            throw new EnrichissementRefuse(EnrichissementRefuse::PERSONNE_ABSENTE);
        }
        $candidats = self::candidats($ligne->candidats);
        if ($ligne->type === 'media' || ! empty($e['est_media']) || $e === [] || $candidats === null || ($p !== null && self::texte($p, 'nom') === null)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::HORS_PERIMETRE); // `last_name` NOT NULL : un nom n'est jamais fabriqué
        }

        // Une ressemblance ajoutée à la comparaison refaite est quelqu'un d'autre, sauf si l'humain la désigne : son refus d'adresse ne vaut que pour elle.
        // Un numéro partagé reste lu comme tel (`parNumero`) : un refus qui porte sur le numéro vaut pour les deux.
        $autrui = array_diff($ligne->ressemblances ?? [], [$choix['contact_id'] ?? 0]);
        $siens = ['personne' => array_diff_key($candidats['personne'], array_flip($autrui))] + $candidats;

        // La transmission seule d'abord : opposée, elle est vidée sans attendre qu'un humain ait arbitré.
        // Corrigée, elle se contrôle sous ses deux écritures : retirer une adresse opposée ne contourne pas le refus.
        $carnet = self::texte($charge, 'carnet_ref');
        $versions = $p === null ? [] : ($p === $recue ? [$p] : [$recue ?? [], $p]);
        $transmises = array_map(self::enPersonne(...), $versions);
        $corrigee = $p === $recue ? null : $p;
        $siren = ReseauEnrichissementIngest::siren($e);
        $ferme = $carnet !== null && $this->reception->carnetOppose($espace, $carnet);
        $effacement = $carnet === null ? null : $this->reception->effacementDuCarnet($espace, $carnet, $versions, $id);
        $effacee = $effacement === 'elle';
        if ($ferme || $effacee || $this->opposee($espace, [$siren], $transmises)) {
            return $this->ecarter($espace, $id, $carnet, ! $ferme && CauseEffacement::seule($espace, [$siren], $transmises, $effacee), corrigee: $corrigee);
        }

        // Verrous dans l'ordre du reste du CRM : les propositions en attente (l'écran des propositions verrouille proposition puis fiche),
        // les entreprises candidates, choisies ou non, corbeille comprise, puis les personnes. Par numéro.
        $this->verrouillerPropositions($espace, $candidats);
        $entreprises = $candidats['entreprise'] === [] ? [] : DB::table('companies')->where('workspace_id', $espace)
            ->whereIn('id', array_keys($candidats['entreprise']))->orderBy('id')->lockForUpdate()->get(['*', 'deleted_at'])->keyBy('id')->all();
        $autres = $carnet === null ? [] : $this->autresDuCarnet($espace, $id, $carnet, $versions);
        $ecritures = array_map(static fn (array $v, stdClass $t): array => ['transmise' => $t, 'personne' => $v, 'candidats' => $siens], $versions, $transmises);
        $connues = $this->reconnaitre($espace, $ecritures, $autres, array_keys($entreprises));
        $anciennes = [...array_column($autres, 'transmise'), ...self::pourOpposition($connues ?? [])];
        if ($connues === null || $this->personneOpposee($espace, [...$versions, ...array_column($autres, 'personne')], $transmises, $anciennes)
            || array_filter($versions, fn (array $v): bool => $this->retiree($espace, $siren, $entreprises, $v)) !== [] || $this->autreRetiree($espace, $autres, $entreprises)) {
            return $this->ecarter($espace, $id, $carnet, CauseEffacement::seule($espace, [$siren], [...$transmises, ...$anciennes]), $anciennes, $corrigee);
        }
        // Quelqu'un a demandé son effacement dans ce carnet, sous un autre nom : est-ce la même personne ? Seul un humain peut dire que non.
        if ($effacement === 'autre' && ($choix['confirme_autre_personne'] ?? false) !== true) {
            throw new EnrichissementRefuse(EnrichissementRefuse::EFFACEMENT_DANS_LE_CARNET);
        }
        // Ce que l'écran a montré, relu sous les verrous : si quoi que ce soit a bougé, l'humain revoit avant de décider.
        $aBouge = isset($choix['empreinte']) && ! hash_equals(EmpreinteSituation::de($espace, $ligne), $choix['empreinte']);
        try {
            $entreprise = $this->entrepriseCible($espace, $ligne, $choix, $candidats['entreprise'], $entreprises);
        } catch (EnrichissementRefuse $refus) {
            throw $aBouge ? new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE) : $refus;
        }
        if ($entreprise !== null && $this->opposee($espace, [$entreprise->siren], [])) {
            return $this->ecarter($espace, $id, $carnet, corrigee: $corrigee);
        }
        if ($aBouge) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        $contact = $this->contactCible($choix, array_keys($candidats['personne']), $connues, $autrui);
        if ($p !== null && $contact === null) {
            self::refuserSecondeFiche($connues, $entreprise === null ? null : (int) $entreprise->id);
        }
        $acceptes = $choix['conflits_acceptes'] ?? [];
        $sansCompleter = $choix['sans_completer'] ?? false;
        if ((($acceptes['entreprise'] ?? []) !== [] && ($entreprise === null || $sansCompleter)) || (($acceptes['personne'] ?? []) !== [] && $contact === null)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CHAMP_SANS_CONFLIT);
        }

        $env = ['espace' => $espace, 'enr' => $id, 'lot' => $lot, 'par' => $par, 'reference' => (string) $ligne->subject_ref, 'acceptes' => $acceptes];
        if ($entreprise === null) {
            $entrepriseId = $this->creerEntreprise($env, $e);
        } else {
            $entrepriseId = (int) $entreprise->id;
            if (! $sansCompleter) { // « rattacher » : la personne seule, l'entreprise n'est pas touchée
                $this->completerEntreprise($env, $entreprise, $e);
            }
        }
        $contactId = null;
        if ($p !== null) {
            $permises = self::permises($espace, $entrepriseId, $p);
            $contactId = $contact === null ? $this->creerPersonne($env, $entrepriseId, $p, $permises) : $this->completerPersonne($env, $entrepriseId, $contact, $p, $permises);
            $this->provenance($env, $contactId, isset($charge['sequence']) ? (int) $charge['sequence'] : null, $ligne->information_tiers_version);
        }
        // Gardé avec la décision : ce que l'humain a corrigé, et l'alerte qu'il a levée. L'alerte n'existe ici que si elle a été confirmée.
        $decision = ($p === $recue ? [] : [self::CORRIGEE => $p])
            + ($effacement === 'autre' ? [self::CONFIRMATION => ['alerte' => EnrichissementRefuse::EFFACEMENT_DANS_LE_CARNET, 'par' => $par, 'le' => now()->toIso8601String()]] : []);
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->update([
            'statut' => 'validee', 'candidats' => self::sansPersonnes((string) $ligne->candidats, $autrui), 'action_proposee' => $ligne->action_proposee, 'cible_entreprise_id' => $entrepriseId, 'cible_contact_id' => $contactId, 'lot_id' => $lot,
            'decidee_par' => $par, 'decidee_le' => now(), 'updated_at' => now(),
        ] + ($decision === [] ? [] : ['charge' => json_encode($decision + $charge, JSON_THROW_ON_ERROR)]));

        return true;
    }

    /** Un lot ne se prolonge que par le compte qui l'a commencé, dans l'heure, et jamais une fois annulé. */
    private function verifierLot(string $espace, string $lot, string $par): void
    {
        $lignes = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('lot_id', $lot)->get(['statut', 'decidee_par', 'decidee_le']);
        foreach ($lignes as $l) {
            if ($l->statut !== 'validee' || $l->decidee_par !== $par || now()->subMinutes(self::LOT_OUVERT_MINUTES)->gt((string) $l->decidee_le)) {
                throw new EnrichissementRefuse(EnrichissementRefuse::LOT_INVALIDE);
            }
        }
        if ($lignes->isEmpty()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::LOT_INVALIDE);
        }
    }

    // ── L'opposition ────────────────────────────────────────────────────────

    /**
     * Adresse, SIREN, numéro (toutes écritures, toutes listes) ou marque « ne pas appeler » : un seul refus écarte la transmission.
     *
     * @param  list<?string>  $sirens
     * @param  list<stdClass>  $personnes  id, email, phone, person_key, metadata
     * @param  ?OppositionsTelephone  $lues  numéros opposés déjà lus ({@see self::refusConnu()}) ; sans elle, tout se lit maintenant
     */
    public function opposee(string $espace, array $sirens, array $personnes, ?OppositionsTelephone $lues = null): bool
    {
        foreach (array_unique(array_filter($sirens)) as $siren) {
            if ($this->reception->estOppose($espace, null, null, $siren)) {
                return true;
            }
        }
        // Reçue puis corrigée, ou transmise plusieurs fois : les mêmes coordonnées ne se contrôlent qu'une fois.
        $personnes = array_values(array_combine(array_map(static fn (stdClass $x): string => serialize([$x->id, $x->email, $x->phone, $x->person_key, $x->metadata ?? null]), $personnes), $personnes));
        foreach ($personnes as $x) {
            // Numéros déjà lus : {@see NumeroOppose}, plus bas, y cherche les mêmes écritures, et davantage.
            if (self::marqueeOpposee($x) || $this->reception->estOppose($espace, $x->email, $lues === null ? $x->phone : null) || EcartTelephone::marquee($espace, (int) $x->id, [$x->person_key])) {
                return true;
            }
        }
        $numeros = array_values(array_filter(array_map(static fn (stdClass $x): string => trim((string) $x->phone), $personnes), static fn (string $n): bool => $n !== ''));

        return $numeros !== [] && NumeroOppose::lesquels($espace, $numeros, lues: $lues) !== [];
    }

    /**
     * La personne est-elle opposée, elle, et non un collègue ? Un numéro qu'elle n'a PLUS (absent de `$actuelles`) et qu'un collègue d'un autre nom a
     * refusé ferme ce numéro : il reste au registre, plus rien ne l'écrira. Il ne ferme pas la personne ({@see EcartTelephone::refusDUnAutre()}).
     *
     * @param  list<array<string, mixed>>  $versions  ses noms et adresses, tels que transmis
     * @param  list<stdClass>  $actuelles  ce qu'on sait d'elle aujourd'hui : un refus y compte toujours
     * @param  list<stdClass>  $anciennes  ses autres coordonnées, et les fiches que ses anciens numéros font trouver
     */
    public function personneOpposee(string $espace, array $versions, array $actuelles, array $anciennes, ?OppositionsTelephone $lues = null): bool
    {
        if (! $this->opposee($espace, [], [...$actuelles, ...$anciennes], $lues)) {
            return false;
        }
        $chiffres = static fn (?string $n): array => ListeSuppression::variantesTelephone((string) $n);
        $gardes = array_merge([], ...array_map(static fn (stdClass $x): array => $chiffres($x->phone), $actuelles));
        $elle = PersonneDuRefus::parNoms(
            array_map(static fn (array $v): string => trim((string) ($v['prenom'] ?? '') . ' ' . (string) ($v['nom'] ?? '')), $versions),
            array_map(static fn (array $v): ?string => self::email($v), $versions),
        );
        $collegue = [];
        foreach ($anciennes as $i => $x) {
            // Une fiche qui est la sienne, ou qui porte une adresse, compte en entier ; ici, seulement une coordonnée sans fiche, ou la fiche d'un collègue.
            $n = trim((string) $x->phone);
            if ($n === '' || ((int) $x->id !== 0 && ! ($x->collegue ?? false)) || array_intersect($chiffres($n), $gardes) !== []) {
                continue;
            }
            if ($collegue[$n] ??= EcartTelephone::refusDUnAutre($espace, $n, $elle, $lues)) {
                $anciennes[$i] = (object) (['id' => 0, 'phone' => null] + (array) $x);
            }
        }

        return $this->opposee($espace, [], [...$actuelles, ...$anciennes], $lues);
    }

    /**
     * MC-18, avant de vider une ligne : quelqu'un de ce carnet est-il refusé, par ses transmissions, leur journal ou sa fiche ? Les règles de la validation
     * ({@see self::dansTransaction()}), sans transmission à décider : ce qu'elle refuserait aujourd'hui grâce à ce carnet. LECTURE SEULE, sans verrou.
     *
     * @param  ?OppositionsTelephone  $lues  les numéros opposés, lus une fois pour un lot : à l'appelant de vérifier qu'aucun refus n'est arrivé depuis
     */
    public function refusConnu(string $espace, string $carnet, ?OppositionsTelephone $lues = null): bool
    {
        $autres = $this->autresDuCarnet($espace, 0, $carnet, []);
        $connues = $this->reconnaitre($espace, [], $autres, [], verrou: false);

        return $connues === null || array_filter($connues, static fn (stdClass $c): bool => $c->aRecreer && $c->deleted_at !== null) !== []
            || $this->personneOpposee($espace, array_column($autres, 'personne'), array_column($autres, 'transmise'), self::pourOpposition($connues), $lues)
            || $this->autreRetiree($espace, $autres, []);
    }

    /** Mise à l'écart, opposition de presse ou effacement, notés sur la fiche. */
    private static function marqueeOpposee(stdClass $x): bool
    {
        $m = json_decode((string) ($x->metadata ?? ''), true);

        return is_array($m) && (array_intersect(self::MARQUES, array_keys($m)) !== [] || ($m['motif'] ?? null) === MiseAEcart::MOTIF_EFFACEMENT);
    }

    /**
     * La personne transmise, sous la forme que lit `opposee()`.
     *
     * @param  ?array<string, mixed>  $p
     */
    public static function enPersonne(?array $p): stdClass
    {
        return (object) ['id' => 0, 'email' => self::email($p), 'phone' => self::texte($p, 'telephone'), 'person_key' => CleDePersonne::pour(self::email($p))];
    }

    /**
     * La personne d'une transmission : telle que reçue, puis telle que corrigée à la validation s'il y a lieu.
     *
     * @param  array<string, mixed>  $charge
     * @return list<array<string, mixed>>
     */
    public static function personnes(array $charge): array
    {
        return array_values(array_filter([$charge['personne'] ?? null, $charge[self::CORRIGEE] ?? null], is_array(...)));
    }

    /**
     * Ce que les autres transmissions du même carnet disent de la personne, quel que soit leur statut (refusée et annulée comprises).
     * Une charge vidée ne porte plus de carnet : c'est alors la marque du carnet fermé qui compte.
     * La personne CORRIGÉE par l'humain compte comme une version de plus, même quand le lot a été annulé depuis. Le journal aussi : valeurs écrites
     * ou proposées, et valeur qu'une acceptation a remplacée.
     * Une version mise à l'écart par un EFFACEMENT, sous un autre nom que ceux-ci, ne dit rien d'elle : ni ses valeurs, ni sa fiche, ni leur journal.
     *
     * @param  list<array<string, mixed>>  $elle  la personne à décider, sous ses versions
     * @return list<array{transmise: stdClass, personne: array<string, mixed>, siren: ?string, cible: ?int, validee: bool, creee: bool, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>
     */
    private function autresDuCarnet(string $espace, int $id, string $carnet, array $elle): array
    {
        $autres = [];
        $lignes = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', '!=', $id)->whereRaw("charge->>'carnet_ref' = ?", [$carnet])
            ->orderBy('id')->get(['id', 'statut', 'charge', 'candidats', 'cible_contact_id']);
        $journal = $lignes->isEmpty() ? collect() : DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->whereIn('enrichissement_id', $lignes->pluck('id')->all())
            ->where('entite', Propositions::PERSONNE)->where('geste', '!=', 'annulation')->orderBy('id')->get(['enrichissement_id', 'geste', 'champ', 'valeur_avant', 'valeur_apres', 'origine_avant']);
        $proposees = DB::table('propositions_champs')->where('workspace_id', $espace)
            ->whereIn('id', $journal->map(static fn (stdClass $j): ?int => JournalEnrichissement::proposition($j)['id'] ?? null)->filter()->all())->pluck('valeur_proposee', 'id');
        foreach ($lignes as $l) {
            $charge = json_decode((string) $l->charge, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($charge['personne'] ?? null)) {
                continue;
            }
            $versions = self::personnes($charge);
            $dAutrui = TransmissionsDuDemandeur::ecartees($charge, $elle)['autres'];
            $appliqueeAAutrui = in_array(count($versions) - 1, $dAutrui, true);
            $versions = array_values(array_diff_key($versions, array_flip($dAutrui)));
            $sien = $appliqueeAAutrui ? collect() : $journal->where('enrichissement_id', $l->id);
            foreach ($sien->whereIn('champ', ['email', 'phone']) as $j) {
                foreach ([$j->valeur_apres ?? $proposees[JournalEnrichissement::proposition($j)['id'] ?? 0] ?? null, $j->valeur_avant] as $valeur) {
                    $corrigee = array_replace($charge['personne'], [$j->champ === 'email' ? 'email' : 'telephone' => $valeur]);
                    if (trim((string) $valeur) !== '' && $valeur !== Propositions::EFFACE && ! in_array($corrigee, $versions, true)) {
                        $versions[] = $corrigee;
                    }
                }
            }
            foreach ($versions as $v) {
                $autres[] = ['transmise' => self::enPersonne($v), 'personne' => $v,
                    'siren' => ReseauEnrichissementIngest::siren(is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : []),
                    'cible' => $l->cible_contact_id === null || $appliqueeAAutrui ? null : (int) $l->cible_contact_id, 'validee' => $l->statut === 'validee' && ! $appliqueeAAutrui, 'creee' => $sien->contains('geste', 'fiche_creee'),
                    'candidats' => self::candidats($l->candidats) ?? ['entreprise' => [], 'personne' => []]];
            }
        }

        return $autres;
    }

    /**
     * Les fiches (verrouillées, corbeille comprise) de la personne : candidates de la réception, même nom normalisé dans une entreprise
     * candidate, même e-mail ou même clé, même numéro, ou cible d'une transmission du même carnet. Même nom ailleurs : une homonyme,
     * jamais rendue. `null` : la fiche vue à une réception, ou créée par ce carnet, n'existe plus : retirée.
     *
     * Corrigée par l'humain, la personne se cherche sous ses DEUX écritures (nom, adresse, numéro) : corriger ne cache pas une fiche.
     *
     * @param  list<array{transmise: stdClass, personne: array<string, mixed>, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>  $ecritures  la transmission à décider : reçue, et corrigée s'il y a lieu
     * @param  list<array{transmise: stdClass, personne: array<string, mixed>, siren: ?string, cible: ?int, validee: bool, creee: bool, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>  $autres
     * @param  list<int>  $entreprises  candidates de la transmission à décider
     * @return ?array<int, stdClass> `parNumero` vrai : seul le numéro la relie · `memePersonne` vrai : même nom, ou même carnet ·
     *                               `aRecreer` vrai : la décision créerait une seconde fiche à côté d'elle
     */
    private function reconnaitre(string $espace, array $ecritures, array $autres, array $entreprises, bool $verrou = true): ?array
    {
        $cibles = array_values(array_filter(array_column($autres, 'cible')));
        $validees = array_values(array_filter(array_column(array_filter($autres, static fn (array $a): bool => $a['validee']), 'cible')));
        $creees = array_filter(array_column(array_filter($autres, static fn (array $a): bool => $a['creee']), 'cible'));
        $sures = $elle = $cibles;
        $ids = $noms = $idsActuels = $nomsActuels = $lues = [];
        foreach ([...$ecritures, ...$autres] as $i => $x) {
            $nom = self::nom($x['personne']['prenom'] ?? null, $x['personne']['nom'] ?? null);
            $proches = array_values(array_unique([...$entreprises, ...array_keys($x['candidats']['entreprise'])]));
            $vues = $lues[serialize([$x['transmise'], $nom, $proches])] ??= $this->fichesDe($espace, $x['transmise'], $nom, $proches);
            $sures = [...$sures, ...array_keys($x['candidats']['personne']), ...$vues['sures']];
            $ids = [...$ids, ...$vues['parNumero']];
            $noms[] = $nom;
            // Le CRM ne supprime jamais une fiche de personne, sauf pour la retirer. Un nom seulement voisin peut être quelqu'un d'autre.
            $elle = [...$elle, ...array_keys(array_filter($x['candidats']['personne'], static fn (string $motif): bool => $motif !== RapprochementApporteur::NOM_PERSONNE_PROCHE))];
            if ($i < count($ecritures)) { // ce que la transmission à décider trouve seule
                $nomsActuels[] = $nom;
                $idsActuels = [...$idsActuels, ...array_keys($x['candidats']['personne']), ...$vues['sures'], ...$vues['parNumero']];
            }
        }
        $ids = array_values(array_unique([...$sures, ...$ids]));
        $fiches = $ids === [] ? [] : DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $ids)->orderBy('id')->when($verrou, static fn (Builder $q): Builder => $q->lockForUpdate())->get(['*', 'deleted_at'])->keyBy('id')->all();
        if (array_diff($elle, array_keys($fiches)) !== []) {
            return null;
        }
        foreach ($fiches as $id => $fiche) {
            $nom = self::nom($fiche->first_name, $fiche->last_name);
            $fiche->parNumero = ! in_array($id, $sures, true);
            $fiche->memePersonne = in_array($id, $cibles, true) || in_array($nom, $noms, true);
            // Lot annulé : à la corbeille, sa fiche ne retient plus la personne ; gardée vivante (corrigée depuis, autre chose rattachée), c'est elle.
            $fiche->aRecreer = in_array($id, $validees, true) || ($fiche->deleted_at === null && in_array($id, $creees, true)) || (in_array($id, $idsActuels, true) && in_array($nom, $nomsActuels, true));
        }

        return $fiches;
    }

    /**
     * @param  list<int>  $entreprises
     * @return array{sures: list<int>, parNumero: list<int>}
     */
    private function fichesDe(string $espace, stdClass $transmise, string $nom, array $entreprises): array
    {
        $parNom = $entreprises === [] ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)->whereIn('company_id', $entreprises)->get(['id', 'first_name', 'last_name', 'deleted_at'])
            ->filter(static fn (stdClass $c): bool => self::nom($c->first_name, $c->last_name) === $nom)->all());
        $formes = $transmise->email === null ? [] : FormesAdresse::variantes($transmise->email);
        $parAdresse = $formes === [] ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)
            ->whereRaw('email IN (' . implode(', ', array_fill(0, count($formes), '?::citext')) . ')', $formes)->get(['id', 'deleted_at'])->all());
        $parCle = $transmise->person_key === null ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)->where('person_key', $transmise->person_key)->get(['id', 'deleted_at'])->all());
        $chiffres = $transmise->phone === null ? [] : ListeSuppression::variantesTelephone($transmise->phone);
        $parNumero = $chiffres === [] ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)->whereNotNull('phone')
            ->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($chiffres), '?')) . ')', $chiffres)->get(['id', 'deleted_at'])->all());

        return ['sures' => [...$parNom, ...$parAdresse, ...$parCle], 'parNumero' => $parNumero];
    }

    /**
     * Un numéro partagé (standard) par un collègue d'un AUTRE nom : son refus d'adresse ne vaut que pour lui, son refus d'être appelé
     * vaut pour le numéro.
     *
     * @param  array<int, stdClass>  $connues
     * @return list<stdClass>
     */
    private static function pourOpposition(array $connues): array
    {
        return array_values(array_map(static fn (stdClass $c): stdClass => $c->parNumero && ! $c->memePersonne
            ? (object) ['id' => $c->id, 'email' => null, 'phone' => $c->phone, 'person_key' => null, 'collegue' => true]
            : $c, $connues));
    }

    /**
     * Jamais une seconde fiche de la même personne : ni à côté d'une fiche à la corbeille (retirée à la main, doublon), ni à côté d'une fiche
     * vivante de l'entreprise choisie, même si une correction de nom ou d'adresse les fait paraître différentes. Rien n'est fermé.
     *
     * @param  array<int, stdClass>  $connues
     */
    private static function refuserSecondeFiche(array $connues, ?int $entreprise): void
    {
        foreach ($connues as $c) {
            if ($c->aRecreer && ($c->deleted_at !== null || (int) $c->company_id === $entreprise)) {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT, $c->deleted_at === null ? null : EnrichissementRefuse::A_LA_CORBEILLE);
            }
        }
    }

    /**
     * @param  array<int, stdClass>  $fiches
     * @return list<int>
     */
    private static function numeros(array $fiches): array
    {
        return array_values(array_map(static fn (stdClass $c): int => (int) $c->id, $fiches));
    }

    private static function nom(mixed $prenom, mixed $nom): string
    {
        return RapprochementApporteur::normaliserNom(trim((is_string($prenom) ? $prenom : '') . ' ' . (is_string($nom) ? $nom : '')));
    }

    /**
     * Registre des retraits (nom + organisme) : une personne retirée ne revient jamais, dans aucune des entreprises candidates, par leur
     * SIREN comme par leur ancre. Pas de réponse = retirée (échec fermé).
     *
     * @param  array<int, stdClass>  $entreprises
     * @param  ?array<string, mixed>  $p
     */
    private function retiree(string $espace, ?string $siren, array $entreprises, ?array $p): bool
    {
        if ($p === null) {
            return false;
        }
        $nom = [self::texte($p, 'prenom') ?? '', self::texte($p, 'nom')];
        $lire = static fn (string $appel, array $avec): bool => (DB::selectOne("SELECT {$appel} AS e", [$espace, ...$avec, ...$nom])->e ?? true) !== false;
        foreach (array_unique(array_filter([$siren, ...array_map(static fn (stdClass $f): ?string => $f->siren, array_values($entreprises))])) as $s) {
            if ($lire('contacts_retires_contient(?::uuid, ?, ?, ?)', [$s])) {
                return true;
            }
        }
        foreach ($entreprises as $f) {
            if (! empty($f->foreign_id) && $lire('contacts_retires_contient_ancre(?::uuid, ?, ?, ?, ?)', [$f->country_code, $f->foreign_id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le registre des retraits, sous le nom et l'organisme que donnaient les autres transmissions du carnet.
     *
     * @param  list<array{transmise: stdClass, personne: array<string, mixed>, siren: ?string, cible: ?int, validee: bool, creee: bool, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>  $autres
     * @param  array<int, stdClass>  $entreprises
     */
    private function autreRetiree(string $espace, array $autres, array $entreprises): bool
    {
        foreach ($autres as $a) {
            $ids = array_keys($a['candidats']['entreprise']);
            $siennes = $ids === [] ? [] : DB::table('companies')->where('workspace_id', $espace)->whereIn('id', $ids)->get(['id', 'siren', 'country_code', 'foreign_id', 'deleted_at'])->keyBy('id')->all();
            if (self::texte($a['personne'], 'nom') !== null && $this->retiree($espace, $a['siren'], $entreprises + $siennes, $a['personne'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rien de nominatif n'est gardé, ni ici ni sur les autres transmissions du carnet ; le déclencheur de la table rend l'état définitif.
     * Un effacement, lui, ne vide jamais : cette ligne seule est écartée, l'écran ne la montre plus.
     *
     * @param  list<stdClass>  $connues  ce qu'on sait de la personne hors de ce carnet
     * @param  ?array<string, mixed>  $corrigee  la personne telle que l'humain vient de la corriger : elle relie aussi, comme si la correction avait été validée avant
     */
    public function ecarter(string $espace, int $id, ?string $carnet, bool $effacement = false, array $connues = [], ?array $corrigee = null): bool
    {
        if ($effacement) {
            DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)
                ->update(['statut' => 'opposee', 'lot_id' => $carnet === null ? null : ReseauEnrichissementIngest::empreinteEffacement($carnet), 'updated_at' => now()]);

            return false;
        }
        if ($corrigee !== null) { // le temps de cette transaction : vidée avec le reste
            DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE workspace_id = ? AND id = ?', [json_encode([self::CORRIGEE => $corrigee], JSON_THROW_ON_ERROR), $espace, $id]);
        }
        $reste = TransmissionsDuDemandeur::avantDeVider($espace, $carnet, $id, $connues);
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->update(['statut' => 'opposee', 'charge' => json_encode((object) $reste, JSON_THROW_ON_ERROR), 'candidats' => '[]',
            'lot_id' => $carnet === null ? null : ReseauEnrichissementIngest::empreinteCarnet($carnet), 'updated_at' => now()]);
        if ($carnet !== null) {
            $this->reception->ecarterCarnet($espace, $carnet);
        }

        return false;
    }

    // ── Les cibles ──────────────────────────────────────────────────────────

    /**
     * Candidats par entité (id => motif) ; `null` si l'un est mal formé ou d'une entité hors périmètre.
     *
     * @return ?array{entreprise: array<int, string>, personne: array<int, string>}
     */
    public static function candidats(mixed $brut): ?array
    {
        $lus = ['entreprise' => [], 'personne' => []];
        foreach (json_decode((string) $brut, true, 512, JSON_THROW_ON_ERROR) as $c) {
            $entite = is_array($c) ? ($c['entite'] ?? null) : null;
            if (! in_array($entite, ['entreprise', 'personne'], true) || ! is_int($c['id'] ?? null) || ! is_string($c['motif'] ?? null)) {
                return null;
            }
            $lus[$entite][$c['id']] = $c['motif'];
        }

        return $lus;
    }

    /**
     * Gardés avec la décision, les candidats disent qui est cette personne aux transmissions suivantes du carnet : jamais quelqu'un d'autre.
     *
     * @param  array<int>  $autrui
     */
    private static function sansPersonnes(string $candidats, array $autrui): string
    {
        return $autrui === [] ? $candidats : json_encode(array_values(array_filter(
            json_decode($candidats, true, 512, JSON_THROW_ON_ERROR),
            static fn (array $c): bool => $c['entite'] !== 'personne' || ! in_array($c['id'], $autrui, true),
        )), JSON_THROW_ON_ERROR);
    }

    /** @param  array{entreprise: array<int, string>, personne: array<int, string>}  $candidats */
    private function verrouillerPropositions(string $espace, array $candidats): void
    {
        if ($candidats['entreprise'] === [] && $candidats['personne'] === []) {
            return;
        }
        DB::table('propositions_champs')->where('workspace_id', $espace)->where('statut', 'en_attente')->where(static function (Builder $q) use ($candidats): void {
            foreach ($candidats as $entite => $ids) {
                $q->orWhere(static fn (Builder $w): Builder => $w->where('entite', $entite)->whereIn('entite_id', array_keys($ids)));
            }
        })->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Fiche visée : choisie, ou l'unique candidate, ou création (`null` ; jamais si un candidat est certain, à la corbeille, ou refuse
     * toute prospection).
     *
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, confirme_autre_personne?: bool, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @param  array<int, string>  $candidats
     * @param  array<int, stdClass>  $fiches  les mêmes, verrouillées
     */
    private function entrepriseCible(string $espace, stdClass $ligne, array $choix, array $candidats, array $fiches): ?stdClass
    {
        $id = $choix['entreprise_id'] ?? null;
        if ($id === null) {
            if ($candidats === []) {
                // « Mettre à jour » ne crée jamais : c'est un autre choix, que l'humain doit faire.
                return ($choix['mettre_a_jour'] ?? false) ? throw new EnrichissementRefuse(EnrichissementRefuse::AUCUNE_CANDIDATE) : null;
            }
            if (($choix['creer_nouvelle'] ?? false) === true) {
                $refus = match (true) {
                    array_filter($fiches, static fn (stdClass $f): bool => $f->deleted_at !== null) !== [] => EnrichissementRefuse::A_LA_CORBEILLE,
                    $this->opposee($espace, array_values(array_map(static fn (stdClass $f): ?string => $f->siren, $fiches)), []) => EnrichissementRefuse::ENTREPRISE_OPPOSEE,
                    $ligne->action_proposee !== 'a_arbitrer' || array_intersect($candidats, [RapprochementApporteur::MEME_SIRET, RapprochementApporteur::MEME_SIREN]) !== [] => '',
                    default => null,
                };
                if ($refus !== null) {
                    throw new EnrichissementRefuse(EnrichissementRefuse::CREATION_INTERDITE, $refus ?: null);
                }

                return null;
            }
            if ($ligne->action_proposee !== 'mettre_a_jour' || count($candidats) !== 1) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }
            $id = array_key_first($candidats);
        } elseif (! isset($candidats[$id])) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }

        return self::vivante($fiches[$id] ?? null);
    }

    /**
     * Personne déjà connue : choisie parmi les candidates, ou l'unique candidate ; `null` = à créer.
     *
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, confirme_autre_personne?: bool, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @param  list<int>  $ids
     * @param  array<int, stdClass>  $connues
     * @param  array<int>  $autrui  ressemblances : jamais prises d'office, l'humain les désigne
     */
    private function contactCible(array $choix, array $ids, array $connues, array $autrui): ?stdClass
    {
        $id = $choix['contact_id'] ?? null;
        if ($id === null) {
            if ($ids === [] || ($choix['creer_nouvelle'] ?? false) === true) {
                return null;
            }
            if (count($ids) !== 1 || in_array($ids[0], $autrui, true)) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }
            $id = $ids[0];
        }

        return self::vivante(in_array($id, $ids, true) ? $connues[$id] ?? null : null);
    }

    private static function vivante(mixed $fiche): stdClass
    {
        if (! $fiche instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }
        if ($fiche->deleted_at !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FICHE_A_LA_CORBEILLE);
        }

        return $fiche;
    }

    // ── Les écritures ───────────────────────────────────────────────────────

    /**
     * Ce qu'on peut écrire de ses coordonnées dans cette entreprise, relu MAINTENANT ({@see GardeCoordonnees::filtrer()}). La personne, elle, vient d'être
     * jugée : ici, on ne ferme qu'une adresse ou un numéro, et on ne marque personne. Oppositions illisibles : l'exception remonte, rien n'est écrit.
     *
     * @param  ?int  $entreprise  null : l'entreprise n'existe pas encore, aucun collègue n'y refuse rien
     * @param  array<string, mixed>  $p
     * @return array{email: ?string, telephone: ?string}
     */
    public static function permises(string $espace, ?int $entreprise, array $p): array
    {
        [$email, $telephone] = [self::email($p), self::texte($p, 'telephone')];
        $r = GardeCoordonnees::filtrer($espace, $email === null ? [] : [$email], $telephone === null ? [] : [$telephone], null, null, $entreprise);

        return ['email' => $r['adresses'][0] ?? null, 'telephone' => $r['numeros'][0] ?? null];
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, mixed>  $e
     */
    private function creerEntreprise(array $env, array $e): int
    {
        $identifiants = ['siren' => ReseauEnrichissementIngest::siren($e), 'siret' => self::texte($e, 'siret')];
        if ($identifiants['siren'] === null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SIREN_REQUIS); // `companies_identity_anchor_check` : jamais d'ancre fabriquée
        }
        foreach ($identifiants as $colonne => $valeur) {
            $this->libre($env['espace'], $colonne, $valeur);
        }
        $site = self::site($e);
        $valeurs = array_filter(self::valeursEntreprise($e) + ['website' => $site], static fn (?string $v): bool => $v !== null);
        $id = (int) DB::table('companies')->insertGetId([
            'workspace_id' => $env['espace'], 'discovery_source' => self::ORIGINE, 'quality_score' => 0, 'relation_type' => 'prospect',
            'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'website_method' => $site === null ? null : self::METHODE_SITE,
            'created_at' => now(), 'updated_at' => now(),
        ] + $identifiants + $valeurs + OriginesDesChamps::marquer(null, null, array_keys($valeurs), self::ORIGINE, now()->toIso8601String()));
        JournalEnrichissement::ecrire($env, Propositions::ENTREPRISE, $id, 'fiche_creee', null, null, JournalEnrichissement::empreindre($identifiants + $valeurs));

        return $id;
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, mixed>  $e
     */
    private function completerEntreprise(array $env, stdClass $fiche, array $e): void
    {
        $siren = ReseauEnrichissementIngest::siren($e);
        if (self::sirenIncoherent($fiche, $siren)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
        }
        foreach (['siren' => $siren, 'siret' => self::texte($e, 'siret')] as $colonne => $valeur) {
            $actuelle = trim((string) $fiche->{$colonne});
            if ($valeur === null || $actuelle === $valeur) {
                continue;
            }
            if ($actuelle !== '') {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
            }
            $this->libre($env['espace'], $colonne, $valeur, (int) $fiche->id);
            if (! self::protege($fiche, $colonne, (int) $fiche->id)) {
                $this->remplir($env, Propositions::ENTREPRISE, $fiche, $colonne, $valeur);
            }
        }
        $this->completer($env, Propositions::ENTREPRISE, $fiche, self::valeursEntreprise($e), (int) $fiche->id);
        // Un ancien marqueur « site vérifié » ferait passer ce site pour vérifié : il reste alors dans la file.
        $site = self::site($e);
        if ($site !== null && trim((string) $fiche->website) === '' && ! self::protege($fiche, 'website', (int) $fiche->id) && ! SiteFiable::marqueurVerifie($fiche->metadata)) {
            if (QuarantaineSite::siteLibererait((int) $fiche->id, $site)) {
                // Rien n'est écrit, rien n'est perdu : le propriétaire décide, et un site accepté ainsi reste non vérifié.
                $issue = $this->propositions->proposerAutomatisme($env['espace'], Propositions::ENTREPRISE, (int) $fiche->id, 'website', $site, self::ORIGINE, $env['reference']);
                if (in_array($issue, [Propositions::PROPOSEE, Propositions::DEJA_PROPOSEE], true)) {
                    $this->lier($env, Propositions::ENTREPRISE, (int) $fiche->id, 'website', $site, $issue === Propositions::PROPOSEE);
                }

                return;
            }
            $this->remplir($env, Propositions::ENTREPRISE, $fiche, 'website', $site, ['website_method' => self::METHODE_SITE]);
            RecalculCible::fiches([(int) $fiche->id], $env['espace']);
        }
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, mixed>  $p
     * @param  array{email: ?string, telephone: ?string}  $permises
     */
    private function creerPersonne(array $env, int $entrepriseId, array $p, array $permises): int
    {
        $email = self::email($p);
        $this->emailLibre($env['espace'], $email, 0);
        $valeurs = array_filter(['first_name' => self::texte($p, 'prenom'), 'last_name' => self::texte($p, 'nom'), 'email' => $permises['email'],
            'phone' => $permises['telephone'], 'title' => self::texte($p, 'fonction')], static fn (?string $v): bool => $v !== null);
        $id = (int) DB::table('contacts')->insertGetId([
            'workspace_id' => $env['espace'], 'company_id' => $entrepriseId, 'discovery_source' => self::ORIGINE, 'sources' => '["apporteur"]',
            'legal_basis' => 'legitimate_interest_b2b', 'email_status' => $permises['email'] === null ? null : 'unknown',
            'person_key' => CleDePersonne::pour($email), // même si l'adresse est fermée : c'est par sa clé qu'une opposition retrouvera la fiche
            'created_at' => now(), 'updated_at' => now(),
        ] + $valeurs + OriginesDesChamps::marquer(null, null, array_keys($valeurs), self::ORIGINE, now()->toIso8601String()));
        JournalEnrichissement::ecrire($env, Propositions::PERSONNE, $id, 'fiche_creee', null, null, JournalEnrichissement::empreindre($valeurs));

        return $id;
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, mixed>  $p
     * @param  array{email: ?string, telephone: ?string}  $permises
     */
    private function completerPersonne(array $env, int $entrepriseId, stdClass $contact, array $p, array $permises): int
    {
        if ((int) $contact->company_id !== $entrepriseId) {
            throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
        }
        $email = self::email($p);
        $actuelle = mb_strtolower(trim((string) $contact->email));
        if ($email !== null && $email !== $actuelle) {
            if ($actuelle !== '') {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT); // un autre e-mail = peut-être une autre personne
            }
            $this->emailLibre($env['espace'], $email, (int) $contact->id);
            if ($permises['email'] !== null && ! self::protege($contact, 'email', $entrepriseId)) {
                // La clé de personne suit l'adresse, comme partout ailleurs.
                $this->remplir($env, Propositions::PERSONNE, $contact, 'email', $email, array_filter(['email_status' => 'unknown', 'person_key' => CleDePersonne::pour($email)]));
            }
        }
        $this->completer($env, Propositions::PERSONNE, $contact, ['title' => self::texte($p, 'fonction'), 'phone' => $permises['telephone']], $entrepriseId);

        return (int) $contact->id;
    }

    /**
     * Champ vide et libre : rempli. Sinon `Propositions` décide (identique : rien ; différent ou protégé : proposition).
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, ?string>  $valeurs  colonne => valeur de l'apporteur
     */
    private function completer(array $env, string $entite, stdClass $fiche, array $valeurs, int $entrepriseId): void
    {
        foreach ($valeurs as $colonne => $valeur) {
            if ($valeur !== null && trim((string) $fiche->{$colonne}) === '' && ! self::protege($fiche, $colonne, $entrepriseId)) {
                $this->remplir($env, $entite, $fiche, $colonne, $valeur);
                $issue = Propositions::REMPLI;
            } else {
                $issue = $this->propositions->proposer($env['espace'], $entite, (int) $fiche->id, $colonne, $valeur, self::ORIGINE, $env['reference']);
            }
            $proposition = in_array($issue, [Propositions::PROPOSEE, Propositions::DEJA_PROPOSEE], true) ? $this->lier($env, $entite, (int) $fiche->id, $colonne, (string) $valeur, $issue === Propositions::PROPOSEE) : null;
            if (in_array($colonne, $env['acceptes'][$entite] ?? [], true)) {
                if ($proposition === null) {
                    throw new EnrichissementRefuse(EnrichissementRefuse::CHAMP_SANS_CONFLIT);
                }
                $this->accepterProposition($env, $entite, $fiche, $colonne, (string) $valeur, $proposition);
            }
        }
    }

    /**
     * Note au journal la proposition que cette validation vient d'ouvrir, ou qu'elle a trouvée déjà ouverte : annuler le lot ne refermera
     * que les siennes.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     */
    private function lier(array $env, string $entite, int $id, string $colonne, string $valeur, bool $ouverte): int
    {
        $proposition = DB::table('propositions_champs')->where('workspace_id', $env['espace'])->where('entite', $entite)->where('entite_id', $id)
            ->where('champ', $colonne)->where('statut', 'en_attente')->whereRaw('md5(valeur_proposee) = md5(?)', [$valeur])->value('id');
        if ($proposition === null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        JournalEnrichissement::lierProposition($env, $entite, $id, $colonne, (int) $proposition, $ouverte);

        return (int) $proposition;
    }

    /**
     * L'humain accepte tout de suite la proposition qui vient de s'ouvrir : même règle et même trace que l'écran des propositions, et une
     * ligne de journal pour que le lot puisse la remonter. La fiche est verrouillée, et l'empreinte de l'écran vient d'être vérifiée.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     */
    private function accepterProposition(array $env, string $entite, stdClass $fiche, string $colonne, string $valeur, int $proposition): void
    {
        $lire = static fn (): ?stdClass => DB::table(self::TABLES[$entite])->where('workspace_id', $env['espace'])->where('id', $fiche->id)->first(['*', 'deleted_at']);
        $actuelle = $lire();
        $humain = User::query()->find($env['par']);
        if ($actuelle === null || ! $humain instanceof User) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        $avant = $actuelle->{$colonne} === null ? null : (string) $actuelle->{$colonne};
        $origine = JournalEnrichissement::origine($actuelle, $colonne);
        try {
            $this->propositions->accepter($env['espace'], $proposition, $humain, Propositions::empreinte($entite, $actuelle, $colonne));
        } catch (PropositionImpossible) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        JournalEnrichissement::ecrire($env, $entite, (int) $fiche->id, trim((string) $avant) === '' ? 'champ_rempli' : 'champ_remplace', $colonne, $avant, $valeur, $origine);
        $apres = $lire();
        foreach ([$colonne, 'field_origins', 'field_origins_at'] as $c) {
            $fiche->{$c} = $apres?->{$c};
        }
    }

    /**
     * Remplit une colonne ENCORE vide (relue par la requête elle-même), pose son origine, et journalise chaque colonne touchée.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, string>  $avec  colonnes qui suivent la première
     */
    private function remplir(array $env, string $entite, stdClass $fiche, string $colonne, string $valeur, array $avec = []): void
    {
        // Les écrans lisent `city_name` avant `city` : renseignée, elle suit la ville écrite.
        $commune = $colonne === 'city' ? trim((string) ($fiche->city_name ?? '')) : '';
        if ($commune !== '' && $commune !== mb_substr($valeur, 0, 120)) {
            $avec['city_name'] = mb_substr($valeur, 0, 120);
        }
        $origine = JournalEnrichissement::origine($fiche, $colonne);
        $marques = OriginesDesChamps::marquer($fiche->field_origins, $fiche->field_origins_at, [$colonne], self::ORIGINE, now()->toIso8601String());
        $ecrites = DB::table(self::TABLES[$entite])->where('workspace_id', $env['espace'])->where('id', $fiche->id)
            ->whereRaw("COALESCE(btrim({$colonne}::text), '') = ''")->update([$colonne => $valeur, 'updated_at' => now()] + $avec + $marques);
        if ($ecrites !== 1) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        foreach ([$colonne => $valeur] + $avec as $c => $v) {
            $avant = $fiche->{$c} === null ? null : (string) $fiche->{$c};
            JournalEnrichissement::ecrire($env, $entite, (int) $fiche->id, trim((string) $avant) === '' ? 'champ_rempli' : 'champ_remplace', $c, $avant, $v, $c === $colonne ? $origine : null);
            $fiche->{$c} = $v;
        }
        // L'écriture suivante repart de l'état déjà marqué, sinon seule la dernière colonne garderait son origine.
        $fiche->field_origins = $marques['field_origins'];
        $fiche->field_origins_at = $marques['field_origins_at'] ?? $fiche->field_origins_at;
    }

    /** @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env */
    private function provenance(array $env, int $contactId, ?int $sequence, ?string $version): void
    {
        $nee = DB::table('contacts_provenances_tiers')->insertOrIgnore([
            'workspace_id' => $env['espace'], 'contact_id' => $contactId, 'origine' => self::ORIGINE, 'reference_externe' => $env['reference'],
            'information_tiers_version' => $version, 'derniere_sequence' => $sequence, 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($nee > 0) {
            JournalEnrichissement::ecrire($env, Propositions::PERSONNE, $contactId, 'provenance_ajoutee');
        }
    }

    // ── Les règles ──────────────────────────────────────────────────────────

    /** Une fiche connue par son seul SIRET : son SIREN en est les 9 premiers chiffres, jamais un autre. */
    public static function sirenIncoherent(stdClass $fiche, ?string $siren): bool
    {
        $siret = trim((string) $fiche->siret);

        return $siren !== null && $siret !== '' && trim((string) $fiche->siren) === '' && ! str_starts_with($siret, $siren);
    }

    /**
     * Champ `declared`/`manual`, ou fiche protégée : rien d'office, même vide.
     * `$ficheProtegee` : déjà lu par l'appelant ; `null` : lu ici.
     */
    public static function protege(stdClass $fiche, string $colonne, int $entrepriseId, ?bool $ficheProtegee = null): bool
    {
        return Propositions::declare($fiche, $colonne) || ($ficheProtegee ?? FichesProtegees::estProtegee($entrepriseId));
    }

    /** SIREN/SIRET déjà porté par une autre fiche de l'espace, corbeille comprise : refus. */
    private function libre(string $espace, string $colonne, ?string $valeur, int $sauf = 0): void
    {
        $porteuse = $valeur === null ? null : DB::table('companies')->where('workspace_id', $espace)->where($colonne, $valeur)->where('id', '!=', $sauf)->first(['id', 'deleted_at']);
        if ($porteuse !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT, $porteuse->deleted_at === null ? null : EnrichissementRefuse::A_LA_CORBEILLE);
        }
    }

    /** E-mail déjà porté par une autre personne de l'espace, corbeille comprise : refus, jamais de doublon. */
    private function emailLibre(string $espace, ?string $email, int $sauf): void
    {
        // Une fiche vivante d'abord : c'est elle qui explique le refus.
        $porteuse = $email === null ? null : DB::table('contacts')->where('workspace_id', $espace)->whereRaw('email = ?::citext', [$email])->where('id', '!=', $sauf)->orderByRaw('deleted_at IS NOT NULL')->first(['id', 'deleted_at']);
        if ($porteuse !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT, $porteuse->deleted_at === null ? null : EnrichissementRefuse::A_LA_CORBEILLE);
        }
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array<string, ?string>
     */
    private static function valeursEntreprise(array $e): array
    {
        return ['denomination' => self::texte($e, 'denomination'), 'postcode' => self::texte($e, 'code_postal'), 'city' => self::texte($e, 'ville')];
    }

    /** @param  array<string, mixed>  $e */
    private static function site(array $e): ?string
    {
        $s = self::texte($e, 'site_web');

        return $s !== null && preg_match('#^https?://#i', $s) === 1 ? $s : null;
    }

    /** @param  ?array<string, mixed>  $p */
    private static function email(?array $p): ?string
    {
        $email = self::texte($p, 'email');

        return $email === null ? null : mb_strtolower($email);
    }

    /** @param  ?array<string, mixed>  $source */
    private static function texte(?array $source, string $cle): ?string
    {
        $v = $source[$cle] ?? null;

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
