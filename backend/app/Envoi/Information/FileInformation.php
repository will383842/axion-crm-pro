<?php

namespace App\Envoi\Information;

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\Fiche;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\RefusSequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Providers\Envoi\OrchestrationServiceProvider;
use App\Socle\Alertes\Alerte;
use App\Socle\Produits\ProduitsEspace;
use App\Support\ListeSuppression;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Met en file les messages d'information d'un espace, ou compte SEULEMENT qui serait informé. N'envoie rien : une inscription part ensuite par le
 * séquenceur, sous toutes ses gardes. Ne rend que des nombres : ni nom, ni adresse, ni identifiant de personne.
 */
final class FileInformation
{
    private const LOT = 200;

    /** Contact transmis sans e-mail : jours avant l'alerte, pour l'informer autrement avant la fin du mois. */
    public const ALERTE_TRANSMIS_JOURS = 25;

    /** @var array<string, true> adresses déjà comptées par ce passage à blanc, tous espaces confondus */
    private array $vues = [];

    public function __construct(
        private readonly EligibiliteInformation $eligibilite,
        private readonly DepotSocle $socle,
        private readonly SourceExpeditionDb $source,
        private readonly Alerte $alerte,
        private readonly DomainesInformation $domaines,
    ) {}

    /** @var array{0: string, 1: ?string} domaine et entité qui jugent ce passage */
    private array $expediteur = ['', null];

    /** Ce que les domaines en état portent en un jour ; null : aucun en état, la porte dit pourquoi. */
    private ?int $jourDesDomaines = null;

    /**
     * À appeler sous le contexte de l'espace.
     *
     * @return array<string, int> `mis_en_file` ou `seraient_informes`, `dans_les_temps`, `sans_email`, `transmis_sans_email_j25`, puis `ferme:<motif>` (définitif
     *                            en l'état) et `en_attente:<motif>` (réglage de l'espace, ou adresse pas encore contrôlée)
     *
     * @throws RuntimeException interrupteur éteint, notice pas prête ou produit Envoi absent (jamais à blanc)
     */
    public function passer(string $ws, DateTimeImmutable $maintenant, bool $appliquer): array
    {
        if ($appliquer && ! (MessageInformation::ouvert() && ProduitsEspace::actif($ws, 'envoi'))) {
            throw new RuntimeException('Message d\'information éteint, notice non validée ou incomplète, ou produit Envoi absent : rien n\'est mis en file.');
        }
        $this->preparerExpediteur($ws, $maintenant);
        $fait = $appliquer ? 'mis_en_file' : 'seraient_informes';
        $bilan = [$fait => 0, ...$this->compter($ws, $maintenant)];
        $place = $appliquer ? $this->place($ws) : PHP_INT_MAX;
        $curseur = 0;
        do {
            $ids = $this->candidats($ws, $maintenant, $curseur);
            $lot = $this->apporteursDuLot($ws, $ids);
            foreach ($ids as $id) {
                $curseur = $id;
                $issue = $this->juger($ws, $id, $maintenant, $appliquer, $lot);
                if ($issue === null && $place <= 0) {
                    $issue = 'au_prochain_passage';
                } elseif ($issue === null && $appliquer) {
                    $issue = $this->inscrire($ws, $id, $maintenant);
                }
                $issue ??= $fait;
                $place -= $issue === $fait ? 1 : 0;
                $bilan[$issue] = ($bilan[$issue] ?? 0) + 1;
            }
        } while (count($ids) === self::LOT);
        if ($appliquer && $bilan['transmis_sans_email_j25'] > 0) {
            $this->alerte->envoyer('Contacts transmis sans e-mail : à informer avant un mois', $bilan['transmis_sans_email_j25'] . ' contact(s) transmis depuis ' . self::ALERTE_TRANSMIS_JOURS
                . ' jours ou plus n\'ont pas d\'adresse e-mail et n\'ont pas été informés. Ils restent hors campagnes : les informer autrement.', 'envoi', 'attention', null, ['workspace_id' => $ws]);
        }

        return $bilan;
    }

    /**
     * La liste des apporteurs, lue une fois pour les adresses du lot. Vaut pour la mise en file seulement : le départ la relit.
     *
     * @param  list<int>  $ids
     * @return array{lues: array<string, true>, connues: array<string, true>, incomplete: bool}
     */
    private function apporteursDuLot(string $ws, array $ids): array
    {
        $adresses = array_values(array_unique(array_map(static fn (mixed $a): string => (string) $a, DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', $ids)->pluck('email')->all())));

        return ['lues' => array_fill_keys($adresses, true), ...GardeApporteurs::lire($adresses)];
    }

    /**
     * Null : tout est ouvert. Sinon le compteur où ranger cette personne.
     *
     * @param  array{lues: array<string, true>, connues: array<string, true>, incomplete: bool}  $lot
     */
    private function juger(string $ws, int $contactId, DateTimeImmutable $maintenant, bool $appliquer, array $lot): ?string
    {
        $f = (new LecteurFicheDb)->lire($ws, $contactId);
        if ($f === null) {
            return 'ferme:fiche_introuvable';
        }
        $motif = $this->eligibilite->examiner($ws, $f, $maintenant)['motif'];
        if ($motif !== null) {
            return 'ferme:' . $motif;
        }
        $demande = $this->demande($ws, $f);
        $apporteurs = isset($lot['lues'][$f->email]) ? $lot : null; // adresse absente du lot : la porte relit
        $refus = EnvoiAutorise::verifier($demande, $maintenant, $apporteurs)->refus;
        if ($refus === EnvoiAutorise::VERDICT_ABSENT) {
            if (! $appliquer) {
                $refus = null; // à blanc, aucun contrôle réseau : l'adresse sera contrôlée à la mise en file
                $motif = 'en_attente:adresse_a_controler';
            } else {
                app(PreparationVerdicts::class)->pourContacts($ws, [$contactId], $maintenant);
                $refus = EnvoiAutorise::verifier($demande, $maintenant, $apporteurs)->refus;
            }
        }
        if ($refus !== null) {
            return (RefusSequenceur::temporaire($refus) ? 'en_attente:' : 'ferme:') . $refus;
        }
        if (! $appliquer) {
            $empreinte = ListeSuppression::empreinte($f->email);
            if (isset($this->vues[$empreinte])) {
                return 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE;
            }
            $this->vues[$empreinte] = true;
        }

        return $motif;
    }

    private function inscrire(string $ws, int $contactId, DateTimeImmutable $maintenant): ?string
    {
        return DB::transaction(function () use ($ws, $contactId, $maintenant): ?string {
            $f = (new LecteurFicheDb)->lire($ws, $contactId);
            if ($f === null) {
                return 'ferme:fiche_introuvable';
            }
            EligibiliteInformation::verrouiller($f->email);
            if ($this->eligibilite->dejaDestinataire($ws, $f)) {
                return 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE;
            }
            $sequence = MessageInformation::sequence($ws);
            DB::table('envoi_sequences')->insertOrIgnore(['id' => $sequence, 'workspace_id' => $ws, 'nom' => MessageInformation::NOM_SEQUENCE]);
            // Pour la lecture seulement : le séquenceur écrit toujours le texte du code. Constant, il sert aussi d'empreinte au registre des départs.
            DB::table('envoi_sequence_etapes')->insertOrIgnore(['workspace_id' => $ws, 'sequence_id' => $sequence, 'rang' => 1, 'sujet' => MessageInformation::OBJET, 'corps' => MessageInformation::GABARIT]);
            AttenteInformation::mettreDeCote($ws, $contactId, ListeSuppression::empreinte($f->email), $maintenant);
            try {
                $id = (new Inscriptions(new LecteurFicheDb))->inscrire($ws, $sequence, $contactId, $maintenant);
            } catch (InvalidArgumentException) {
                return 'en_attente:autre_sequence_active';
            }

            // Une inscription retenue ne reprend pas si l'adresse est active ailleurs : rien n'est en file, aucune place n'est prise.
            return DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $id)->value('statut') === 'active' ? null : 'en_attente:autre_sequence_active';
        });
    }

    /** Jamais plus d'une journée de plafond en attente, ni plus que ce que les domaines en état portent en un jour. */
    private function place(string $ws): int
    {
        $enFile = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('sequence_id', MessageInformation::sequence($ws))->where('statut', 'active')->count();

        return min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws), $this->jourDesDomaines ?? PHP_INT_MAX) - $enFile;
    }

    /** Un domaine en état suffit pour mettre en file : le défaut du premier ne retient personne. Le domaine du départ est choisi au départ. */
    private function preparerExpediteur(string $ws, DateTimeImmutable $maintenant): void
    {
        $enEtat = $this->domaines->enEtat($ws, $this->source, $maintenant);
        $this->jourDesDomaines = $enEtat === [] ? null : array_sum(array_column($enEtat, 'jour'));
        try {
            $p = $this->source->parametresPour($ws, OrchestrationServiceProvider::FLUX);
            $this->expediteur = [array_key_first($enEtat) ?? $p->domaine, $p->entiteLegale];
        } catch (RuntimeException) {
            $this->expediteur = ['', null]; // aucun expéditeur : la porte répond « domaine inconnu », en attente
        }
    }

    private function demande(string $ws, Fiche $f): DemandeEnvoi
    {
        [$domaine, $entite] = $this->expediteur;

        return new DemandeEnvoi($ws, $f->email, $f->occurrences, $f->pays, $f->siren, $domaine, $entite, $f->collecteeLe, $f->premiereInfoLe, $f->segment, information: true);
    }

    /** @return list<int> fiches avec adresse, jamais informées, gardées trop longtemps ou transmises par un tiers */
    private function candidats(string $ws, DateTimeImmutable $maintenant, int $apres): array
    {
        return array_values(array_map(static fn (\stdClass $l): int => (int) $l->id, DB::select(
            'SELECT c.id FROM contacts c WHERE c.workspace_id = ? AND c.id > ? AND ' . self::JAMAIS_INFORME . ' AND ' . self::AVEC_EMAIL
            . ' AND (c.created_at < ? OR ' . ProvenanceTiers::transmisSql('c') . ') ORDER BY c.id LIMIT ' . self::LOT,
            [$ws, $apres, self::limite($maintenant)],
        )));
    }

    private const JAMAIS_INFORME = 'c.deleted_at IS NULL AND c.first_info_at IS NULL';

    private const AVEC_EMAIL = "btrim(coalesce(c.email::text, '')) <> ''";

    /** @return array{dans_les_temps: int, sans_email: int, transmis_sans_email_j25: int} */
    private function compter(string $ws, DateTimeImmutable $maintenant): array
    {
        $tiers = ProvenanceTiers::transmisSql('c');
        $l = (array) DB::selectOne(
            'SELECT count(*) FILTER (WHERE ' . self::AVEC_EMAIL . " AND c.created_at >= ? AND NOT {$tiers}) AS dans_les_temps,
                    count(*) FILTER (WHERE NOT " . self::AVEC_EMAIL . " AND (c.created_at < ? OR {$tiers})) AS sans_email,
                    count(*) FILTER (WHERE NOT " . self::AVEC_EMAIL . ' AND EXISTS (SELECT 1 FROM contacts_provenances_tiers p WHERE p.contact_id = c.id AND p.recu_le <= ?)) AS j25
               FROM contacts c WHERE c.workspace_id = ? AND ' . self::JAMAIS_INFORME,
            [self::limite($maintenant), self::limite($maintenant), $maintenant->modify('-' . self::ALERTE_TRANSMIS_JOURS . ' days')->format('c'), $ws],
        );

        return ['dans_les_temps' => (int) $l['dans_les_temps'], 'sans_email' => (int) $l['sans_email'], 'transmis_sans_email_j25' => (int) $l['j25']];
    }

    /** Même frontière que `EnvoiAutorise::informationTardive` : collecté avant cet instant, le 30e jour est atteint. */
    private static function limite(DateTimeImmutable $maintenant): string
    {
        return $maintenant->setTime(0, 0)->modify('-' . (EnvoiAutorise::ART14_LIMITE_JOURS - 1) . ' days')->format('c');
    }
}
