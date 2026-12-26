<?php

namespace App\Crm\Campagnes;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\FichesProtegees;
use App\Socle\Espace\FonctionsEspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * LES SEGMENTS QU'UNE CAMPAGNE PEUT VISER — liste FERMÉE (2026-09-27) :
 * le CRM n'extrait que les segments qu'il CONNAÎT (`CONNUS`).
 *
 * Un seul mécanisme d'extraction pour tout le CRM, mais chaque catégorie de
 * contacts s'ouvre par une DÉCISION de Will, jamais par défaut :
 *
 *  - `organisateurs-evenements` : OUVERT (décision du 27/09) — les fiches de
 *    `FichesProtegees` venues des événements. Les lever de leur protection
 *    pour CE chemin est précisément la décision explicite que
 *    `FichesProtegees` exige.
 *  - `federations` : OUVERT (décision du 28/09, « ouvert dès l'import ») — les
 *    fédérations, ordres, chambres, syndicats. Les organismes de pertinence
 *    FAIBLE en sont écartés par défaut (décision du 28/09 : « petits
 *    organismes sans salarié ni site… exclus des campagnes par défaut ») ;
 *    `--avec-pertinence-faible` les réintègre, en connaissance de cause.
 *    Les SYNDICATS DE SALARIÉS en sont écartés aussi par défaut (décision de
 *    Will du 28/09) : l'appartenance syndicale est une donnée de l'article 9
 *    du RGPD. Base retenue pour les viser, sur option explicite
 *    (`--avec-syndicats-salaries`) : art. 9.2.e — coordonnées rendues
 *    manifestement publiques par les responsables syndicaux, message lié à
 *    leur fonction. Une fiche sans classement connu n'est jamais visée.
 *  - `presse` : OUVERT (décision de Will du 01/10/2026 ; défini le 30/09) —
 *    les médias et journalistes harmonisés (`crm:presse:harmoniser`,
 *    `crm:presse:importer`), désignés par leur tag de provenance protégé.
 *    Deux portes : `crm:campagne:destinataires presse` et l'audience presse
 *    (critère `segment eq presse`). Et, par elles, une adresse ne part que si sa PROVENANCE est fiable
 *    (`AdressePresseFiable` : jamais une adresse tirée d'un site DEVINÉ non
 *    vérifié, jamais un journaliste sans la porte `email_redaction`).
 *    Ouvrir la presse ne la fait entrer dans AUCUN autre chemin : audiences
 *    ordinaires, listes manuelles, export, waterfall, autres segments l'écartent
 *    toujours (`GardePresse`) — un journaliste n'entre que par SON segment.
 *  - prospects INSEE : FERMÉS tant que Will ne les ouvre pas (volume, chauffe
 *    d'IP).
 *  - vivier candidats, personnes de la lettre : JAMAIS — les premiers ne sont
 *    pas des prospects, les seconds partent du site sur leur propre liste.
 *
 * L'OUVERTURE se règle sans déployer de code : `config('crm.segments_ouverts')`
 * (`CRM_SEGMENTS_OUVERTS`, liste séparée par des virgules ; absente ou vide =
 * `OUVERTS_PAR_DEFAUT`, `aucun` = tout fermé). Refermer la presse :
 * `CRM_SEGMENTS_OUVERTS=organisateurs-evenements,federations`.
 *
 * PAR ESPACE (lot S6, drapeau `crm.segments_par_espace`, éteint par défaut) :
 * allumé, l'ouverture se lit dans `fonctions_espace` ; un nouvel espace a tout
 * FERMÉ, l'espace d'Axion garde l'état d'aujourd'hui (posé par la migration).
 * Retour arrière : éteindre le drapeau (`CRM_SEGMENTS_PAR_ESPACE=false`).
 *
 * Aucune ligne de ce fichier n'envoie quoi que ce soit : le CRM PRÉPARE la
 * liste et ENREGISTRE les retours ; l'envoi appartient à l'outil de Will.
 */
final class Segments
{
    public const ORGANISATEURS_EVENEMENTS = 'organisateurs-evenements';

    public const FEDERATIONS = 'federations';

    /** Médias et journalistes — OUVERT par défaut (décision de Will du 01/10/2026). */
    public const PRESSE = 'presse';

    /** Tous les segments que le CRM sait extraire. @var list<string> */
    public const CONNUS = [self::ORGANISATEURS_EVENEMENTS, self::FEDERATIONS, self::PRESSE];

    /**
     * Les entreprises ordinaires (`EntrepriseOrdinaire`), sans étiquette de segment. VOLONTAIREMENT HORS de `CONNUS` : il
     * serait sinon ouvert par défaut. Seule la ligne de l'espace (`fonctions_espace`) l'ouvre ; sans ligne, fermé.
     */
    public const ENTREPRISES = 'entreprises';

    /** Ouverts quand `crm.segments_ouverts` n'est pas réglé. @var list<string> */
    public const OUVERTS_PAR_DEFAUT = self::CONNUS;

    /** Valeur de `crm.segments_ouverts` qui ferme TOUS les segments. */
    public const AUCUN = 'aucun';

    /**
     * Les segments OUVERTS.
     *
     * Deux modes, selon le drapeau `crm.segments_par_espace` (ÉTEINT par défaut) :
     *  - éteint : le réglage GLOBAL `crm.segments_ouverts` fait foi (comportement
     *    d'avant le lot S6) ;
     *  - allumé : le réglage PAR ESPACE (`fonctions_espace`) fait foi, et un
     *    espace sans réglage — ou l'absence d'espace — a TOUT FERMÉ.
     *
     * Une valeur inconnue est ignorée : une faute de frappe ne peut que
     * FERMER, jamais ouvrir un segment que le CRM ne connaît pas.
     *
     * @param  string|null  $espaceId  espace visé ; null = espace courant (contexte)
     * @return list<string>
     */
    public static function ouverts(?string $espaceId = null): array
    {
        if (config('crm.segments_par_espace') === true) {
            $espaceId ??= WorkspaceContext::current();
            if ($espaceId === null || $espaceId === '') {
                return [];
            }

            // `CONNUS` seulement : les appelants désignent ces segments par leur étiquette (`tag`).
            return array_values(array_intersect(FonctionsEspace::segmentsOuverts($espaceId), self::CONNUS));
        }

        return self::ouvertsGlobalement();
    }

    /**
     * Les segments ouverts d'après le réglage GLOBAL (`crm.segments_ouverts`).
     *
     * @return list<string>
     */
    public static function ouvertsGlobalement(): array
    {
        $brut = config('crm.segments_ouverts');
        if (is_array($brut)) {
            $valeurs = array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $brut);
        } else {
            $texte = is_string($brut) ? trim($brut) : '';
            if ($texte === '') {
                return self::OUVERTS_PAR_DEFAUT;
            }
            $valeurs = array_map('trim', explode(',', $texte));
        }

        return array_values(array_filter(self::CONNUS, static fn (string $s): bool => in_array($s, $valeurs, true)));
    }

    public static function ouvert(string $segment, ?string $espaceId = null): bool
    {
        return in_array($segment, self::ouverts($espaceId), true);
    }

    /**
     * Le tag qui désigne les fiches d'un segment — désigné par son NOM.
     *
     * Jusqu'au 2026-09-29, le segment « organisateurs » était « le premier tag
     * de `FichesProtegees::TAGS` » : ajouter une catégorie protégée en tête de
     * liste aurait fait viser à la campagne des fiches que Will n'avait pas
     * ouvertes (constat P2 de l'audit du 28/09).
     */
    public static function tag(string $segment): string
    {
        return match ($segment) {
            self::ORGANISATEURS_EVENEMENTS => FichesProtegees::TAG_ORGANISATEURS,
            self::FEDERATIONS => FichesProtegees::TAG_FEDERATIONS,
            self::PRESSE => FichesProtegees::TAG_PRESSE,
            default => throw new InvalidArgumentException("Segment inconnu : « {$segment} »."),
        };
    }

    /** Le tag qui désigne les fiches du segment « organisateurs ». */
    public static function tagOrganisateurs(): string
    {
        return self::tag(self::ORGANISATEURS_EVENEMENTS);
    }

    /**
     * V2-49 — critère « canal disponible » d'un segment de contacts (commerciaux collectés). Liste FERMÉE.
     * `sms` est PRÉPARÉ pour plus tard : accepté comme critère, aucun compte SMS, aucune action d'envoi.
     *
     * @var list<string>
     */
    public const CANAUX_CRITERE = OppositionParCanal::CANAUX;

    /** Canaux préparés seulement (rien ne part par eux). @var list<string> */
    public const CANAUX_PREPARES = ['sms'];

    /** Valide le critère « canal » ; hors liste : 422. */
    public static function canalCritere(mixed $canal): string
    {
        if (! is_string($canal) || ! in_array($canal, self::CANAUX_CRITERE, true)) {
            throw ValidationException::withMessages(['canal' => 'Canal inconnu : choisir email, sms ou appel.']);
        }

        return $canal;
    }

    public static function canalPrepare(string $canal): bool
    {
        return in_array($canal, self::CANAUX_PREPARES, true);
    }

    /**
     * Parmi ces fiches, celles qui peuvent figurer dans un segment de contacts pour ce canal. Lecture seule, FERMÉ en cas de doute.
     * Exclues : fiche inconnue ou d'un autre espace, effacée, opposée, fusionnée dans une autre ; canal absent de `canaux_disponibles` ;
     * canal opposé AUJOURD'HUI (registre, opt_out, liste de suppression, registre manuel par adresse, oppositions de la fiche ; e-mail : par empreinte seulement, domaine et organisation relus à l'envoi) : `canaux_disponibles` est une liste dérivée, périmée
     * dès qu'une opposition arrive ailleurs, elle ne suffit donc jamais (ADR « canaux_disponibles ne suffit jamais »).
     *
     * @param  list<string>  $ids
     * @return list<string> sous-ensemble de `$ids`, même ordre
     */
    public static function contactsEligibles(string $espaceId, string $canal, array $ids): array
    {
        self::canalCritere($canal);
        if ($ids === []) {
            return [];
        }
        // Fermé en cas de doute : un identifiant qui n'est pas un UUID n'est jamais une fiche (et ne doit pas faire lever 22P02).
        $valides = array_values(array_filter($ids, static fn (string $id): bool => Str::isUuid($id)));
        if ($valides === []) {
            return [];
        }
        $fiches = DB::table('commerciaux_collectes')->where('workspace_id', $espaceId)->whereIn('id', $valides)
            ->get(['id', 'telephone', 'email_empreinte', 'canaux_disponibles', 'oppose_le', 'efface_le', 'fusionnee_dans'])->keyBy('id');
        $opposition = new OppositionParCanal;
        $retenues = [];
        foreach ($ids as $id) {
            $f = $fiches->get($id);
            if ($f === null || $f->oppose_le !== null || $f->efface_le !== null || $f->fusionnee_dans !== null) {
                continue;
            }
            if (! in_array($canal, self::tableauPostgres($f->canaux_disponibles), true)) {
                continue;
            }
            if (! $opposition->peutContacter($espaceId, $canal, null, $f->telephone, $id)) {
                continue;
            }
            if ($canal === 'email' && is_string($f->email_empreinte) && $f->email_empreinte !== ''
                && self::emailOpposeParEmpreinte($espaceId, $f->email_empreinte)) {
                continue;
            }
            $retenues[] = $id;
        }

        return $retenues;
    }

    /**
     * Un segment de contacts ne contient jamais un opposé : si l'une des fiches ne peut pas y figurer, le segment est refusé (422).
     *
     * @param  list<string>  $ids
     */
    public static function refuserSiOpposes(string $espaceId, string $canal, array $ids): void
    {
        $refusees = array_values(array_diff($ids, self::contactsEligibles($espaceId, $canal, $ids)));
        if ($refusees !== []) {
            throw ValidationException::withMessages(['contacts' => count($refusees) . ' fiche(s) opposée(s), effacée(s) ou sans ce canal : segment refusé.']);
        }
    }

    /**
     * Opposition e-mail relue PAR EMPREINTE (sha256 de l'adresse normalisée, même format partout) : registre durable V2-01, opt_out,
     * liste de suppression, registre manuel (portée « adresse »). Limite : l'adresse en clair n'est pas stockée, donc les portées
     * « domaine » et « organisation » du registre manuel ne sont pas relues ici ; l'envoi les revérifie (`peutContacter`).
     */
    public static function emailOpposeParEmpreinte(string $espaceId, string $empreinte): bool
    {
        if ((bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, NULL, NULL, ?) AS o', [$espaceId, $empreinte])->o) {
            return true;
        }

        return DB::table('opt_out')->where('scope', 'business')->where('email_hash', $empreinte)->exists()
            || DB::table('email_suppressions')->where('scope', 'business')->where('email_hash', $empreinte)->exists()
            || DB::table('envoi_oppositions_registre')->where('workspace_id', $espaceId)->where('portee', 'adresse')->where('empreinte', $empreinte)->exists();
    }

    /** @return list<string> */
    private static function tableauPostgres(mixed $brut): array
    {
        $texte = is_string($brut) ? trim($brut, '{}') : '';

        return $texte === '' ? [] : explode(',', $texte);
    }
}
