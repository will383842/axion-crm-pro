<?php

namespace App\Envoi\Campagnes;

use App\Crm\Campagnes\Segments;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\PhrasePauses;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\JugementDomaines;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Gardes\DomainesReserves;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\JourEnvoi;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Services\Audiences\SuiviCalcul;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * B8-A — « campagne bloquée, pourquoi ». LECTURE SEULE : aucune écriture, aucun geste. À appeler DANS un `WorkspaceContext::run`.
 * Une campagne `programmee`, `en_cours` ou `en_pause` reçoit au plus UNE raison, la première vraie dans cet ordre fermé :
 * reglage_non_applique, preparation_bloquee, aucun_destinataire, segment_incomplet, frein_arret_general, frein_pause_automatique, domaine_non_regle, domaine_reserve_clients, sequence_en_pause, cible_indisponible, domaine_trop_recent, identite_incomplete, type_entreprises_ferme, reports_passerelle, envois_reportes.
 * Tout autre statut : null. Un nombre CONSTANT de requêtes par page (matérialisations, derniers gestes, freins : une lecture chacun).
 * Aucune adresse, aucun nom de personne dans les messages.
 */
final class RaisonBlocage
{
    public const STATUTS = ['programmee', 'en_cours', 'en_pause'];

    /** Le transport applique les boîtes choisies par campagne (P-B : la campagne part de leur domaine). Lu par les capacités de l'assistant. */
    public const BOITES_APPLIQUEES = true;

    /**
     * Le transport applique-t-il AUSSI le plafond du jour choisi par campagne ? Faux : un plafond saisi est refusé (`reglage_non_applique`).
     * Lue par `reglageNonApplique` (donc par la matérialisation) ET par `GET /envoi/creation/contexte` (capacités de l'assistant).
     */
    public const REGLAGES_APPLIQUES = false;

    public const REPRISE_SEULE = ' La campagne attend et reprendra seule quand le segment sera complet.';

    private const MESSAGES_MOTIF = [
        'cible_introuvable' => 'La cible de la campagne est introuvable : choisissez une autre cible.',
        'reglage_generique_seul' => 'Le segment demande « l’adresse générale seulement » : les campagnes n’écrivent pas encore à ces adresses. Choisissez un autre réglage dans le segment, la préparation reprendra seule.',
        'cible_non_supportee' => 'Ce type de cible n’est pas pris en charge pour l’envoi.',
        'population_non_ouverte' => 'La population visée n’est pas encore ouverte à l’envoi.',
        'filtre_origine_inactif' => 'Le filtre par réseau d’origine n’est pas actif pour cet espace.',
        'jours_non_applicables' => 'Les jours d’envoi choisis ne sont pas encore appliqués par l’envoi.',
        'objet_b_non_applicable' => 'Le test A/B de l’objet n’est pas encore appliqué par l’envoi.',
        'etapes_invalides' => 'Les étapes de la séquence ne sont pas valides.',
        'sequence_incoherente' => 'La séquence de la campagne est incohérente.',
        'espace_non_emetteur' => 'Cet espace n’est pas encore autorisé à émettre.',
        'boites_introuvables' => 'Une boîte choisie est introuvable ou en pause.',
        'boites_plusieurs_domaines' => 'Les boîtes choisies sont sur plusieurs domaines : une campagne part d’un seul domaine.',
        'boites_domaine_non_prospection' => 'Le domaine des boîtes choisies n’est pas un domaine de prospection.',
        'boites_domaine_reserve' => 'Le domaine des boîtes choisies est réservé aux clients : aucune prospection n’en part.',
    ];

    private const MESSAGES_REPORT = [
        EnvoiAutorise::DOMAINE_DNS_NON_VERIFIE => 'le contrôle DNS du jour du domaine d’envoi n’est pas fait ou n’est pas vert',
        EnvoiAutorise::DOMAINE_LISTE_NOIRE => 'le domaine d’envoi est sur une liste noire ou en pause',
        EnvoiAutorise::IP_LISTE_NOIRE => 'une adresse IP d’envoi est sur une liste noire',
        EnvoiAutorise::DOMAINE_INCONNU => 'le domaine d’envoi n’est pas déclaré',
        EnvoiAutorise::DOMAINE_AUTRE_FLUX => 'le domaine d’envoi n’est pas un domaine de prospection',
        EnvoiAutorise::ENTITE_ABSENTE => 'l’entité légale de l’expéditeur manque',
        EnvoiAutorise::SEGMENT_FERME => 'ce type de public n’est pas ouvert à la prospection',
        EnvoiAutorise::VERDICT_ABSENT => 'les adresses ne sont pas encore vérifiées',
    ];

    /** Motifs de report qui attendent un geste : la retenue ne se lève pas avec le temps. */
    private const REPORTS_A_CORRIGER = [
        EnvoiAutorise::DOMAINE_LISTE_NOIRE, EnvoiAutorise::IP_LISTE_NOIRE, EnvoiAutorise::DOMAINE_INCONNU,
        EnvoiAutorise::DOMAINE_AUTRE_FLUX, EnvoiAutorise::ENTITE_ABSENTE, EnvoiAutorise::SEGMENT_FERME,
    ];

    /** Interrupteur de code lu par une méthode (et non par une constante dans un `if`) : passe à vrai quand le transport applique boîtes et plafond. */
    public static function reglagesAppliques(): bool
    {
        return self::REGLAGES_APPLIQUES;
    }

    /** Prédicat UNIQUE (partagé avec `MaterialisationCampagne`) : plafond du jour renseigné. Les boîtes ne bloquent plus (P-B). */
    public static function reglageNonApplique(\stdClass $c): bool
    {
        if (self::reglagesAppliques()) {
            return false;
        }
        $contenu = json_decode((string) $c->saisie, true)['contenu'] ?? [];

        return is_array($contenu) && ($contenu['plafond_jour'] ?? null) !== null;
    }

    /**
     * @param  list<\stdClass>  $campagnes  lignes `envoi_campagnes` (id, statut, cible, boites, saisie, sequence_id) d'UN seul espace
     * @return array<string, array{code: string, message: string}|null> identifiant => blocage
     */
    public function pour(string $ws, array $campagnes): array
    {
        $sortie = [];
        $concernees = array_values(array_filter($campagnes, static fn (\stdClass $c): bool => in_array($c->statut, self::STATUTS, true)));
        foreach ($campagnes as $c) {
            $sortie[$c->id] = null;
        }
        if ($concernees === []) {
            return $sortie;
        }
        $ids = array_map(static fn (\stdClass $c): string => (string) $c->id, $concernees);
        $mat = [];
        foreach (DB::select(
            // La préparation ET, pour chaque boîte choisie, son adresse et le flux de son domaine : une seule requête (P-B).
            "SELECT c.id AS campagne_id, m.etat, m.motif, m.compteurs->>'inscrits' AS inscrits, m.compteurs->>'adresse_a_verifier' AS a_verifier,
                    EXISTS (SELECT 1 FROM email_audiences a WHERE a.workspace_id = c.workspace_id AND a.id::text = c.cible->>'reference' AND c.cible->>'type' = 'audience'
                               AND a.destinataires_mode = 'generique') AS generique_seul,
                    (SELECT json_agg(json_build_array(x.id, b.adresse, d.nom, d.flux)) FROM unnest(c.boites) AS x(id)
                       LEFT JOIN envoi_boites b ON b.workspace_id = c.workspace_id AND b.id = x.id
                       LEFT JOIN envoi_domaines d ON d.workspace_id = c.workspace_id AND lower(d.nom) = lower(split_part(b.adresse::text, '@', 2))) AS boites,
                    (SELECT json_agg(json_build_array(lower(d.nom), d.flux, d.achete_le,
                            EXISTS (SELECT 1 FROM envoi_boites b WHERE b.workspace_id = d.workspace_id AND b.etat = 'active' AND lower(split_part(b.adresse::text, '@', 2)) = lower(d.nom))) ORDER BY d.id)
                       FROM envoi_domaines d WHERE d.workspace_id = c.workspace_id) AS domaines,
                    (SELECT lower(split_part(b.adresse::text, '@', 2)) FROM envoi_inscriptions i JOIN envoi_boites b ON b.workspace_id = i.workspace_id AND b.id = i.boite_id
                      WHERE i.workspace_id = c.workspace_id AND i.sequence_id = c.sequence_id ORDER BY i.inscrite_le, i.id LIMIT 1) AS domaine_sequence,
                    (SELECT json_build_array(x.refus, i.prochaine_echeance) FROM envoi_inscriptions i JOIN envoi_messages x ON x.workspace_id = i.workspace_id AND x.inscription_id = i.id AND x.etape = i.etape_courante
                      WHERE i.workspace_id = c.workspace_id AND i.sequence_id = c.sequence_id AND i.statut = 'active' AND x.statut = 'reporte'
                        AND NOT EXISTS (SELECT 1 FROM envoi_inscriptions j JOIN envoi_messages y ON y.workspace_id = j.workspace_id AND y.inscription_id = j.id
                                         WHERE j.workspace_id = c.workspace_id AND j.sequence_id = c.sequence_id AND y.statut = 'envoye'
                                           AND (y.maj_le AT TIME ZONE 'Europe/Paris')::date >= (x.maj_le AT TIME ZONE 'Europe/Paris')::date)
                      ORDER BY x.maj_le DESC, x.id LIMIT 1) AS report,
                    -- Retenues au doute sur la cible (`Sequenceur`), si rien n'est parti depuis : le dernier départ est lu UNE fois, pas par inscription.
                    (SELECT CASE WHEN count(*) > 0 THEN json_build_array(count(*), min(i.prochaine_echeance)) END FROM envoi_inscriptions i
                      WHERE i.workspace_id = c.workspace_id AND i.sequence_id = c.sequence_id AND i.statut = 'active' AND i.derniere_erreur = ?
                        AND ((SELECT max(y.maj_le) FROM envoi_inscriptions j JOIN envoi_messages y ON y.workspace_id = j.workspace_id AND y.inscription_id = j.id
                               WHERE j.workspace_id = c.workspace_id AND j.sequence_id = c.sequence_id AND y.statut = 'envoye') >= i.derniere_erreur_le) IS NOT TRUE) AS cible_indisponible,
                    -- Type « entreprises » fermé MAINTENANT : personnes sans étiquette de segment qui l'attendent, même si d'autres messages sont partis le même jour.
                    (SELECT count(DISTINCT i.id) FROM envoi_inscriptions i JOIN envoi_messages x ON x.workspace_id = i.workspace_id AND x.inscription_id = i.id
                      WHERE i.workspace_id = c.workspace_id AND i.sequence_id = c.sequence_id AND i.statut = 'active' AND x.statut = 'reporte' AND x.refus = ?
                        AND NOT EXISTS (SELECT 1 FROM fonctions_espace f WHERE f.espace_id = c.workspace_id AND f.fonction = ? AND f.ouverte)
                        AND NOT EXISTS (SELECT 1 FROM company_tag ct JOIN tags t ON t.id = ct.tag_id
                                         WHERE ct.company_id = i.entreprise_id AND t.workspace_id = i.workspace_id AND lower(t.slug) = ANY(?::text[]))) AS type_ferme
               FROM envoi_campagnes c LEFT JOIN envoi_campagnes_materialisations m ON m.workspace_id = c.workspace_id AND m.campagne_id = c.id
              WHERE c.workspace_id = ? AND c.id IN (" . self::marques($ids) . ')',
            [AppartenanceCible::MOTIF_ILLISIBLE, EnvoiAutorise::SEGMENT_FERME, 'segment.' . Segments::ENTREPRISES,
                '{' . implode(',', array_map(static fn (string $s): string => '"' . mb_strtolower(Segments::tag($s)) . '"', Segments::CONNUS)) . '}', $ws, ...$ids],
        ) as $m) {
            $mat[$m->campagne_id] = $m;
        }
        $sequences = array_values(array_unique(array_map(
            static fn (\stdClass $c): string => (string) $c->sequence_id,
            array_filter($concernees, static fn (\stdClass $c): bool => $c->statut === 'en_cours' && $c->sequence_id !== null),
        )));
        $dernier = [];
        if ($sequences !== []) {
            foreach (DB::select(
                'SELECT DISTINCT ON (sequence_id) sequence_id, geste FROM envoi_sequences_gestes WHERE workspace_id = ? AND sequence_id IN (' . self::marques($sequences) . ') ORDER BY sequence_id, cree_le DESC, id DESC',
                [$ws, ...$sequences],
            ) as $g) {
                $dernier[$g->sequence_id] = $g->geste;
            }
        }
        $segments = [];
        foreach ($concernees as $c) {
            $cible = json_decode((string) $c->cible, true);
            $ref = is_array($cible) && ($cible['type'] ?? null) === 'audience' ? (string) ($cible['reference'] ?? '') : '';
            if (($mat[$c->id] ?? null)?->etat !== 'terminee' && ctype_digit($ref) && strlen($ref) < 18) {
                $segments[$c->id] = (int) $ref;
            }
        }
        $incomplets = SuiviCalcul::incomplets($ws, array_values(array_unique($segments)));
        $freins = null;   // lus une seule fois, et seulement si une campagne en a besoin
        foreach ($concernees as $c) {
            $m = $mat[$c->id] ?? null;
            if (self::reglageNonApplique($c)) {
                $sortie[$c->id] = ['code' => 'reglage_non_applique', 'message' => 'Plafond par jour saisi : l’envoi ne sait pas encore l’appliquer. Renvoyez la campagne à valider et recréez-la sans lui.'];

                continue;
            }
            if ($m?->etat === 'bloquee') {
                $sortie[$c->id] = ['code' => 'preparation_bloquee', 'message' => self::messagePreparation($m->motif)];

                continue;
            }
            if ($m?->etat === 'terminee' && (int) $m->inscrits === 0) {
                $sortie[$c->id] = ['code' => 'aucun_destinataire', 'message' => (int) $m->a_verifier > 0
                    ? 'La préparation est terminée mais aucun destinataire n’est retenu. ' . (int) $m->a_verifier . ' adresse(s) à vérifier : faites-les vérifier (commande crm:emails:verifier), puis dupliquez la campagne pour les reprendre.'
                    : 'La préparation est terminée mais aucun destinataire n’est retenu : élargissez la cible.'];

                continue;
            }
            if ($m?->etat !== 'terminee' && ! self::exclusionsLisibles($c)) {
                $sortie[$c->id] = ['code' => 'preparation_bloquee', 'message' => ExclusionsLibres::MESSAGE . ' Rien n’est préparé : dupliquez la campagne et corrigez la copie.'];

                continue;
            }
            if ($m?->etat !== 'terminee' && ($motif = self::refusDesBoites($m?->boites)) !== null) {
                $sortie[$c->id] = ['code' => 'preparation_bloquee', 'message' => self::messagePreparation($motif)];

                continue;
            }
            if ($m?->etat !== 'terminee' && $m?->generique_seul) {
                $sortie[$c->id] = ['code' => 'preparation_bloquee', 'message' => self::messagePreparation('reglage_generique_seul')];

                continue;
            }
            if (isset($segments[$c->id], $incomplets[$segments[$c->id]])) {
                $sortie[$c->id] = ['code' => 'segment_incomplet', 'message' => $incomplets[$segments[$c->id]] . self::REPRISE_SEULE];

                continue;
            }
            $freins ??= $this->freins($ws);
            if ($freins['arret_general']) {
                $sortie[$c->id] = ['code' => 'frein_arret_general', 'message' => 'L’arrêt général est armé pour cet espace : rien ne part tant qu’il n’est pas levé.'];
            } elseif ($freins['pause_automatique']) {
                $sortie[$c->id] = ['code' => 'frein_pause_automatique', 'message' => $freins['absence_seule'] ? 'Le mode absence est actif : rien ne part tant qu’il n’est pas levé, dans les réglages d’envoi.' : ($freins['globale']
                    ? 'Une pause automatique est active (réputation ou chauffe) : rien ne part tant qu’elle n’est pas levée.'
                    : 'Une pause automatique est active pour une partie des messageries : leurs messages attendent, et aucune campagne ne peut être lancée ni reprise tant qu’elle n’est pas levée.') . $freins['pauses']];
            } elseif ($freins['domaines'] !== []) {
                $sortie[$c->id] = ['code' => 'domaine_non_regle', 'message' => self::messageDomaines($freins['domaines'])];
            } elseif ($m !== null && ($arrete = self::domaineArrete($m, $freins)) !== null) {
                $sortie[$c->id] = ['code' => 'domaine_non_regle', 'message' => $arrete];
            } elseif ($freins['tous_reserves']) {
                $sortie[$c->id] = ['code' => EnvoiAutorise::DOMAINE_RESERVE_CLIENTS, 'message' => 'Tous vos domaines de prospection sont réservés aux clients : rien ne part, les destinataires attendent. Ajoutez un domaine de prospection (Envoi, Domaines) ou changez le réglage.'];
            } elseif ($c->statut === 'en_cours' && ($dernier[(string) $c->sequence_id] ?? null) === 'pause') {
                $sortie[$c->id] = ['code' => 'sequence_en_pause', 'message' => 'La séquence de la campagne est en pause : reprenez la campagne pour relancer les envois.'];
            } elseif ($m !== null && $c->statut === 'en_cours' && $m->cible_indisponible !== null) {
                $sortie[$c->id] = ['code' => AppartenanceCible::MOTIF_ILLISIBLE, 'message' => self::messageCible((string) $m->cible_indisponible)];
            } elseif ($m !== null && ($jeune = self::domaineTropRecent($m)) !== null) {
                $sortie[$c->id] = ['code' => 'domaine_trop_recent', 'message' => $jeune];
            } elseif ($freins['identite'] !== []) {
                $sortie[$c->id] = ['code' => 'identite_incomplete', 'message' => 'Il manque ' . implode(', ', $freins['identite'])
                    . ' : rien ne part, les destinataires attendent. Complétez la page « Identité de l’expéditeur » (Envoi, Réglages).'];
            } elseif ($m !== null && $c->statut === 'en_cours' && (int) $m->type_ferme > 0 && config('envoi.reel_actif')) {
                $sortie[$c->id] = ['code' => 'type_entreprises_ferme', 'message' => self::messageTypeFerme((int) $m->type_ferme)];
            } elseif ($m !== null && $c->statut === 'en_cours' && $m->report !== null && config('envoi.reel_actif')) {
                // Envoi réel fermé : l'écran le dit déjà, ce n'est pas un report qui retient la campagne.
                $sortie[$c->id] = self::raisonDuReport((string) $m->report, $ws);
            }
        }

        return $sortie;
    }

    /** Le domaine dont la campagne partira (boîtes, sinon séquence, sinon premier domaine prêt) a-t-il moins que l'âge exigé par la porte ? */
    private static function domaineTropRecent(\stdClass $m): ?string
    {
        $domaines = (array) json_decode((string) $m->domaines, true);
        $boite = ((array) json_decode((string) $m->boites, true))[0] ?? null;
        $nom = $boite !== null ? ($boite[2] === null ? null : mb_strtolower((string) $boite[2])) : $m->domaine_sequence;
        if ($nom === null) {
            foreach ($domaines as [$candidat, $flux, , $avecBoite]) {
                if ($flux === 'prospection' && $avecBoite && ! DomainesReserves::contient((string) $candidat)) {
                    $nom = $candidat;
                    break;
                }
            }
        }
        foreach ($domaines as [$candidat, , $acheteLe]) {
            if ($candidat !== $nom) {
                continue;
            }
            $pret = CarbonImmutable::parse((string) $acheteLe, 'Europe/Paris')->startOfDay()->addDays(EnvoiAutorise::DOMAINE_AGE_MIN_JOURS);

            return CarbonImmutable::now('Europe/Paris') >= $pret ? null : 'Le domaine ' . $candidat . ' est trop récent pour écrire (moins de ' . EnvoiAutorise::DOMAINE_AGE_MIN_JOURS
                . ' jours) : il sera prêt le ' . $pret->format('d/m/Y') . '. Les destinataires attendent jusque-là, aucun n’est abandonné.';
        }

        return null;
    }

    /**
     * @param  string  $report  JSON `[motif, prochaine échéance]` du dernier message reporté, sans aucun départ ce jour-là ni depuis
     * @return array{code: string, message: string}
     */
    private static function raisonDuReport(string $report, string $ws): array
    {
        [$motif, $echeance] = (array) json_decode($report, true) + [null, null];
        $motif = (string) $motif;
        $essai = $echeance === null ? '' : self::nouvelEssai((string) $echeance);
        if ($motif === 'reporte_par_la_passerelle') {
            return ['code' => 'reports_passerelle', 'message' => 'Le serveur d’envoi a reporté les derniers messages (plafond du jour, chauffe, pause ou boîte occupée) et rien n’est parti depuis.' . $essai];
        }
        if ($motif === EnvoiAutorise::EXCLUSIONS_INCOMPLETES) {
            // Seul l'espace principal ou du réseau apprend qu'il s'agit des apporteurs.
            $liste = ApporteursDuDemandeur::lisibleDepuis($ws) ? 'la liste des apporteurs est incomplète, le site n’a pas transmis toutes les empreintes' : 'une liste d’exclusion est incomplète';

            return ['code' => 'envois_reportes', 'message' => 'Les derniers messages sont reportés et rien n’est parti depuis : ' . $liste . '. La campagne reprendra seule quand la liste sera complète.' . $essai];
        }
        // Les attentes de la porte écrivent une phrase (« Aucune boîte active… ») ; un code inconnu ne s'affiche jamais.
        $phrase = ! isset(self::MESSAGES_REPORT[$motif]) && str_contains($motif, ' ') && ! str_contains($motif, '@');
        $raison = self::MESSAGES_REPORT[$motif] ?? ($phrase ? rtrim(str_replace(' : report.', '', $motif), '.') : 'une protection de l’envoi les retient');
        $suite = match (true) {
            $phrase, in_array($motif, self::REPORTS_A_CORRIGER, true) => ' Cette retenue ne se lèvera pas seule : corrigez ce point pour que l’envoi reprenne.',
            $motif === EnvoiAutorise::DOMAINE_DNS_NON_VERIFIE => ' Si le contrôle n’est pas vert, cette retenue ne se lèvera pas seule : corrigez le DNS.',
            default => '',
        };

        return ['code' => 'envois_reportes', 'message' => 'Les derniers messages sont reportés et rien n’est parti depuis : ' . $raison . '.' . $suite . $essai];
    }

    /** @param  string  $retenues  JSON `[nombre de personnes retenues, premier essai]` : toute la campagne (cible illisible) ou quelques personnes (doute) */
    private static function messageCible(string $retenues): string
    {
        [$n, $echeance] = (array) json_decode($retenues, true) + [0, ''];

        return $n . ((int) $n > 1 ? ' personnes attendent' : ' personne attend') . ' : la présence dans la cible n’est pas certaine. Personne n’est arrêté. À vérifier : la liste, le segment, l’étiquette ou la fiche visée (à la corbeille, en calcul ou vide), ou une fusion de fiches récente.'
            . self::nouvelEssai((string) $echeance);
    }

    private static function messageTypeFerme(int $n): string
    {
        return 'Le type « entreprises » est fermé : ' . $n . ($n > 1 ? ' personnes attendent' : ' personne attend')
            . ', sans être abandonnée' . ($n > 1 ? 's' : '') . '. La campagne reprendra seule pour elles à sa réouverture : demandez-la au responsable du serveur.';
    }

    private static function nouvelEssai(string $echeance): string
    {
        return ' Nouvel essai le ' . CarbonImmutable::parse($echeance)->setTimezone('Europe/Paris')->format('d/m à H\hi') . '.';
    }

    /** @param  ?string  $lues  JSON `[[id, adresse, domaine, flux], …]` des boîtes choisies ; null : aucune */
    private static function refusDesBoites(?string $lues): ?string
    {
        $ids = [];
        $faits = ['boites' => [], 'flux' => []];
        foreach ((array) json_decode((string) $lues, true) as [$id, $adresse, $domaine, $flux]) {
            $ids[] = (string) $id;
            if ($adresse !== null) {
                $faits['boites'][(string) $id] = (string) $adresse;
            }
            if ($domaine !== null) {
                $faits['flux'][mb_strtolower((string) $domaine)] = $flux === null ? null : (string) $flux;
            }
        }

        return SourceExpeditionDb::refusDesBoites($ids, $faits);
    }

    private static function exclusionsLisibles(\stdClass $c): bool
    {
        try {
            ExclusionsLibres::deSaisie(json_decode((string) $c->saisie, true));

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** Phrase selon le motif ; un motif inconnu reçoit une phrase générique, sans code. */
    public static function messagePreparation(?string $motif): string
    {
        return self::MESSAGES_MOTIF[(string) $motif] ?? 'La préparation de la campagne est bloquée.';
    }

    /** @return array{arret_general: bool, pause_automatique: bool, absence_seule: bool, globale: bool, pauses: string, domaines: list<string>, defauts: array<string, non-empty-list<key-of<JugementDomaines::PHRASES>>>, autres: bool, premier: ?string, tous_reserves: bool, identite: array<string, string>} */
    private function freins(string $ws): array
    {
        $pauses = app(DepotChauffe::class)->pausesActives($ws, new DateTimeImmutable('now'));
        $prospection = DB::table('envoi_domaines')->where('workspace_id', $ws)->where('flux', 'prospection')->pluck('nom');

        // Un domaine bon : seuls les domaines en défaut retiennent leurs campagnes. Aucun : tout l'espace attend, comme le lit le feu vert.
        // Envoi réel fermé : ce n'est pas un domaine qui retient, rien n'est lu.
        $jugement = app(JugementDomaines::class);
        $reel = (bool) config('envoi.reel_actif');
        $seuls = $reel && $jugement->bons($ws) !== [];
        $defauts = $seuls ? array_filter($jugement->defauts($ws)) : [];
        $sansPreuve = $seuls ? $jugement->sansPreuve($ws) : [];
        foreach ($sansPreuve as $nom) {
            $defauts[$nom][] = JugementDomaines::SANS_ESSAI;
        }

        return [
            'arret_general' => app(DepotSocle::class)->toutArreter($ws),
            'pause_automatique' => $pauses !== [],
            'globale' => array_filter($pauses, static fn (object $p): bool => $p->portee === 'global') !== [],
            'pauses' => PhrasePauses::decrire($pauses),
            'absence_seule' => array_filter($pauses, static fn (object $p): bool => $p->motif !== 'absence') === [],
            'domaines' => $reel && ! $seuls ? self::domainesNonRegles($ws, $jugement->aLEcart($ws)) : [],
            'defauts' => $defauts,
            'autres' => $seuls && array_diff(array_map(mb_strtolower(...), $jugement->bons($ws)), $sansPreuve) !== [],
            'premier' => $seuls ? (app(SourceExpeditionDb::class)->domainesPrets($ws, 'prospection')[0] ?? null) : null,
            'identite' => $reel ? SourceExpeditionDb::champsManquants(app(DepotReglages::class)->identite($ws)) : [],
            'tous_reserves' => $prospection->isNotEmpty() && $prospection->every(static fn (mixed $nom): bool => DomainesReserves::contient((string) $nom)),
        ];
    }

    /**
     * Aucun domaine bon : ceux qui arrêtent l'envoi de TOUT l'espace : jamais contrôlés, dernier contrôle DNS en échec, en pause ou trop vieux, comme le lit
     * `ListeFeuVert::motifsDeNePasContinuer` (un domaine à adaptateur réel : contrôle du jour).
     *
     * @param  list<string>  $ecart  mis à l'écart : ne retiennent rien
     * @return list<string>
     */
    private static function domainesNonRegles(string $ws, array $ecart): array
    {
        $jour = JourEnvoi::de()->format('Y-m-d');
        $non = [];
        foreach (DB::select(
            'SELECT COALESCE(d.nom, c.domaine) AS nom, d.adaptateur, c.pret AND NOT c.pause AS vert, c.controle_le FROM (SELECT nom, adaptateur FROM envoi_domaines WHERE workspace_id = ?) d
               FULL JOIN (SELECT DISTINCT ON (domaine) domaine, pret, pause, controle_le FROM envoi_controles_dns WHERE workspace_id = ? ORDER BY domaine, controle_le DESC, id DESC) c ON c.domaine = d.nom ORDER BY 1',
            [$ws, $ws],
        ) as $l) {
            $le = $l->controle_le === null ? null : CarbonImmutable::parse((string) $l->controle_le);
            // Contrôlé mais plus dans l'espace (adaptateur nul) : le feu vert lit encore son dernier contrôle, sans regarder sa date.
            $recent = $l->adaptateur === null || $le !== null && ($l->adaptateur === 'faux' ? $le->diffInSeconds(CarbonImmutable::now()) <= ListeFeuVert::CONTINUER_DNS_SECONDES
                : JourEnvoi::de($le->toDateTimeImmutable())->format('Y-m-d') === $jour);
            if ((! $recent || ! $l->vert) && ! in_array(mb_strtolower((string) $l->nom), $ecart, true)) {
                $non[] = (string) $l->nom;
            }
        }

        return $non;
    }

    /** @param  array{defauts: array<string, non-empty-list<key-of<JugementDomaines::PHRASES>>>, autres: bool, premier: ?string}  $freins */
    private static function domaineArrete(\stdClass $m, array $freins): ?string
    {
        $boite = ((array) json_decode((string) $m->boites, true))[0] ?? null;
        $nom = $boite !== null ? $boite[2] : ($m->domaine_sequence ?? $freins['premier']);
        $defaut = $freins['defauts'][mb_strtolower((string) $nom)][0] ?? null;

        return $defaut === null ? null : 'Cette campagne attend : son domaine ' . mb_strimwidth((string) $nom, 0, 50, '…') . ' est arrêté : ' . JugementDomaines::PHRASES[$defaut]
            . '. Aucun destinataire n’est abandonné. ' . ($freins['autres'] ? 'Les autres domaines continuent (voir Santé des envois).' : 'Voir Santé des envois.');
    }

    /** @param  non-empty-list<string>  $noms */
    private static function messageDomaines(array $noms): string
    {
        $cites = implode(', ', array_map(static fn (string $n): string => mb_strimwidth($n, 0, 50, '…'), array_slice($noms, 0, 2))) . (count($noms) > 2 ? ' et ' . (count($noms) - 2) . ' autre(s)' : '');

        return (count($noms) > 1 ? "Les domaines {$cites} ne sont pas réglés : ils arrêtent" : "Le domaine {$cites} n’est pas réglé : il arrête") . ' l’envoi de tout l’espace. Terminez ses réglages DNS, puis relancez le contrôle (Envoi, Domaines).';
    }

    /** @param  list<string>  $valeurs */
    private static function marques(array $valeurs): string
    {
        return implode(',', array_fill(0, count($valeurs), '?'));
    }
}
