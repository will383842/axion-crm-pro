<?php

namespace App\Envoi\Sequence;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\JugementDomaines;
use App\Envoi\Gardes\DomainesReserves;
use App\Envoi\Information\DomainesInformation;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\Reglages\DepotReglages;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Expéditeur PAR ESPACE (L8-COMPO). `ParametresExpedition` étant fixé dans le constructeur du `Sequenceur`, la fabrique
 * `sequenceurPour` construit un `Sequenceur` par espace (jamais un singleton). Les faits viennent de la base :
 * identité (`DepotReglages::identite`, R14), domaine d'envoi (`envoi_domaines`) et adresse de la boîte active de l'espace
 * sur ce domaine (`envoi_boites`). Identité, domaine ou boîte manquant : refus (aucune injection possible).
 */
final class SourceExpeditionDb
{
    /** Sans l'un de ces champs de l'identité, aucun message ne se compose. */
    public const CHAMPS_OBLIGATOIRES = ['raison_sociale' => 'la raison sociale', 'adresse_postale' => 'l’adresse postale', 'bloc_information' => 'le bloc d’information (art. 14)'];

    public function __construct(private readonly DepotReglages $reglages) {}

    /** @throws RuntimeException identité, domaine ou boîte manquant */
    public function parametresPour(string $ws, ?string $flux = null): ParametresExpedition
    {
        $identite = $this->identiteComplete($ws);
        [$domaine, $expediteur] = $this->domaineEtBoite($ws, $flux);

        return new ParametresExpedition($domaine, $expediteur, trim($identite['raison_sociale'] . ' ' . $identite['forme']));
    }

    /** @throws RuntimeException */
    public function composeurPour(string $ws, ?string $flux = null): ComposeurSequenceMessage
    {
        $identite = $this->identiteComplete($ws);
        [$domaine] = $this->domaineEtBoite($ws, $flux);

        return new ComposeurSequenceMessage(new ComposeurMessage($domaine, null, SignatureDkim::Serveur), $identite);
    }

    /**
     * Compositeur d'un domaine PRÉCIS : une réponse part de la boîte qui a reçu le message, jamais du premier domaine prêt.
     *
     * @throws RuntimeException identité incomplète
     */
    public function composeurDuDomaine(string $ws, string $domaine): ComposeurSequenceMessage
    {
        return new ComposeurSequenceMessage(new ComposeurMessage($domaine, null, SignatureDkim::Serveur), $this->identiteComplete($ws));
    }

    /**
     * `$flux` non nul (L8-ORCH : « prospection ») : seul un domaine étiqueté de ce flux est retenu ; un domaine `flux` NULL ou d'un
     * autre flux est refusé (aucun expéditeur). Nul : tout domaine SAUF « reseau » (V2-36d), réservé à qui le demande.
     *
     * @throws RuntimeException
     */
    public function sequenceurPour(string $ws, ServeurEnvoi $serveur, LecteurFiche $fiches, ?string $flux = null): Sequenceur
    {
        return new Sequenceur($serveur, $fiches, $this->composeurPour($ws, $flux), $this->parametresPour($ws, $flux), choixBoite: new ChoixBoite(new DepotChauffe, $this));
    }

    /**
     * P-B : le domaine de CETTE inscription. Boîte figée ; sinon domaine commun des boîtes de la campagne ; sinon, pour une campagne sans
     * boîte, celui déjà pris par la séquence (`domaineDeLaSequence`) ; sinon `$defaut` (premier domaine prêt). `choisi` : le domaine vient
     * d'une boîte (campagne à boîtes, fil figé hors du défaut, ou domaine tenu par une autre inscription), son indisponibilité ne se compte pas.
     * Indécidable (boîte introuvable, plusieurs domaines) ou domaine de campagne hors prospection : ATTENTE, jamais un autre domaine.
     * Message d'information : celui des domaines prêts qui a le plus de place (`DomainesInformation`), jamais le seul premier.
     * Le domaine réservé aux clients reste jugé par la porte, APRÈS les oppositions.
     *
     * @return array{domaine: string, choisi: bool}
     *
     * @throws EnvoiRefuse code ATTENTE
     */
    public function domainePourInscription(string $ws, \stdClass $inscription, string $defaut, ?DateTimeImmutable $maintenant = null): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $inscription, $defaut, $maintenant): array {
            $permises = $this->boitesDeLaCampagne($ws, (string) $inscription->sequence_id);
            $domaine = $this->domaineFige($ws, $inscription);
            $faits = null;
            if ($domaine === null && ($inscription->boite_id ?? null) !== null) {
                throw new EnvoiRefuse('Boîte du fil introuvable : report.', EnvoiRefuse::ATTENTE);
            }
            $information = MessageInformation::estSequence($ws, (string) $inscription->sequence_id);
            if ($information && $domaine === null) {
                $domaine = app(DomainesInformation::class)->choisir($ws, $this, $maintenant ?? new DateTimeImmutable)
                    ?? throw new EnvoiRefuse('Aucun domaine prêt n\'a de place pour le message d\'information : report.', EnvoiRefuse::ATTENTE);
            }
            if ($permises !== null) {
                $faits = self::faitsDesBoites($ws);
                $communs = array_values(array_unique(array_map(static fn (string $id): string => isset($faits['boites'][$id]) ? self::domaineDe($faits['boites'][$id]) : '', $permises)));
                if ($domaine === null) {
                    if (count($communs) !== 1 || $communs[0] === '') {
                        throw new EnvoiRefuse('Les boîtes de la campagne ne désignent pas un seul domaine : report.', EnvoiRefuse::ATTENTE);
                    }
                    $domaine = $communs[0];
                }
            }
            // Aussi pour une boîte figée : une inscription en attente l'a posée sans rien envoyer, elle ne doit pas se mettre à compter.
            $autre = $permises === null ? $this->premiereAutreAvecBoite($ws, $inscription) : null;
            if ($autre !== null && $domaine === null) {
                $domaine = $this->domaineFige($ws, $autre) ?? throw new EnvoiRefuse('Boîte de la campagne introuvable : report.', EnvoiRefuse::ATTENTE);
            }
            $impose = $information || $permises !== null || ($autre !== null && $this->domaineFige($ws, $autre) === $domaine);
            $horsDefaut = $domaine !== null && $domaine !== mb_strtolower($defaut);
            // Un domaine venu d'une boîte doit ENCORE prospecter : sorti de ce flux (ou inconnu), rien n'en part.
            if (($impose || $horsDefaut) && ((($faits ??= self::faitsDesBoites($ws))['flux'][$domaine] ?? null) !== 'prospection')) {
                throw new EnvoiRefuse('Le domaine de l\'inscription n\'est pas un domaine de prospection : report.', EnvoiRefuse::ATTENTE);
            }

            if ($horsDefaut || $impose) {
                return ['domaine' => $horsDefaut ? $domaine : $defaut, 'choisi' => true];
            }
            // Défaut arrêté alors que d'autres domaines sont bons (mais sans boîte) : il attend sans compteur, comme un domaine choisi.
            $bons = app(JugementDomaines::class)->bons($ws);

            return ['domaine' => $defaut, 'choisi' => $bons !== [] && ! in_array($defaut, $bons, true)];
        });
    }

    /** Domaine (minuscules) de la boîte figée de l'inscription ; null : aucune boîte figée, ou boîte introuvable. */
    public function domaineFige(string $ws, \stdClass $inscription): ?string
    {
        $boite = $inscription->boite_id ?? null;
        if ($boite === null) {
            return null;
        }
        $adresse = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('id', $boite)->value('adresse'));

        return is_string($adresse) ? self::domaineDe($adresse) : null;
    }

    /**
     * Campagne sans boîte choisie : la première AUTRE inscription de la séquence qui a déjà une boîte ; son domaine vaut pour toutes (une
     * campagne = un seul domaine). Null : séquence libre, ou aucune autre boîte posée. À appeler dans le contexte d'espace.
     */
    private function premiereAutreAvecBoite(string $ws, \stdClass $inscription): ?\stdClass
    {
        return DB::table('envoi_inscriptions as i')->join('envoi_sequences as s', fn ($j) => $j->on('s.id', '=', 'i.sequence_id')->on('s.workspace_id', '=', 'i.workspace_id'))
            ->where('i.workspace_id', $ws)->where('i.sequence_id', (string) $inscription->sequence_id)->where('i.id', '<>', (string) $inscription->id)
            ->whereNotNull('s.campagne_id')->whereNotNull('i.boite_id')->orderBy('i.inscrite_le')->orderBy('i.id')->first(['i.boite_id']);
    }

    /** @return list<string>|null null = la campagne n'en liste aucune (ou séquence libre) : aucune restriction */
    public function boitesDeLaCampagne(string $ws, string $sequenceId): ?array
    {
        $liste = DB::table('envoi_sequences as s')->join('envoi_campagnes as c', fn ($j) => $j->on('c.id', '=', 's.campagne_id')->on('c.workspace_id', '=', 's.workspace_id'))
            ->where('s.workspace_id', $ws)->where('s.id', $sequenceId)->value('c.boites');
        $ids = is_string($liste) ? self::idsBoites($liste) : [];

        return $ids === [] ? null : $ids;
    }

    /** @return list<string> les identifiants d'une colonne `envoi_campagnes.boites` */
    public static function idsBoites(string $colonne): array
    {
        return array_values(array_filter(array_map('trim', explode(',', trim($colonne, '{}')))));
    }

    /**
     * Toutes les boîtes (identifiant => adresse) et tous les domaines (nom en minuscules => flux) de l'espace. À appeler dans le contexte d'espace.
     *
     * @return array{boites: array<string, string>, flux: array<string, ?string>}
     */
    public static function faitsDesBoites(string $ws): array
    {
        $boites = [];
        foreach (DB::table('envoi_boites')->where('workspace_id', $ws)->get(['id', 'adresse']) as $b) {
            $boites[(string) $b->id] = (string) $b->adresse;
        }
        $flux = [];
        foreach (DB::table('envoi_domaines')->where('workspace_id', $ws)->get(['nom', 'flux']) as $d) {
            $flux[mb_strtolower((string) $d->nom)] = $d->flux === null ? null : (string) $d->flux;
        }

        return ['boites' => $boites, 'flux' => $flux];
    }

    /**
     * P-B : des boîtes CHOISIES sont toutes d'un même domaine, de flux « prospection », non réservé aux clients. Sinon le motif (`RaisonBlocage`).
     *
     * @param  list<string>  $ids
     * @param  array{boites: array<string, string>, flux: array<string, ?string>}  $faits
     */
    public static function refusDesBoites(array $ids, array $faits): ?string
    {
        if ($ids === []) {
            return null;
        }
        $domaines = [];
        foreach ($ids as $id) {
            $adresse = $faits['boites'][mb_strtolower($id)] ?? null;
            if ($adresse === null) {
                return 'boites_introuvables';
            }
            $domaines[self::domaineDe($adresse)] = true;
        }
        if (count($domaines) !== 1) {
            return 'boites_plusieurs_domaines';
        }
        $domaine = (string) array_key_first($domaines);
        if (DomainesReserves::contient($domaine)) {
            return 'boites_domaine_reserve';
        }

        return ($faits['flux'][$domaine] ?? null) === 'prospection' ? null : 'boites_domaine_non_prospection';
    }

    private static function domaineDe(string $adresse): string
    {
        return mb_strtolower(substr((string) strrchr($adresse, '@'), 1));
    }

    /**
     * Boîtes ACTIVES de l'espace sur ce domaine (X11-B), dans l'ordre de création.
     *
     * @return list<array{id: string, adresse: string, cree_le: string}>
     */
    public function boitesActivesDuDomaine(string $ws, string $domaine): array
    {
        $suffixe = '@' . mb_strtolower($domaine);
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('etat', 'active')
            ->orderBy('cree_le')->orderBy('id')->get(['id', 'adresse', 'cree_le']));

        return array_values($lignes->filter(fn ($l): bool => str_ends_with(mb_strtolower((string) $l->adresse), $suffixe))
            ->map(fn ($l): array => ['id' => (string) $l->id, 'adresse' => (string) $l->adresse, 'cree_le' => (string) $l->cree_le])->all());
    }

    /** @return array<string, mixed> */
    private function identiteComplete(string $ws): array
    {
        $identite = $this->reglages->identite($ws);
        $manque = array_key_first(self::champsManquants($identite));
        if ($manque !== null) {
            throw new RuntimeException("Identité de l'espace incomplète ({$manque}) : aucun message ne peut être composé.");
        }

        return $identite;
    }

    /**
     * Ce qui manque à l'identité pour qu'un message parte. Seule définition : départ, validation, aperçu et suivi de campagne la lisent.
     *
     * @param  array<string, mixed>  $identite
     * @return array<string, string> champ => libellé ; vide : identité complète
     */
    public static function champsManquants(array $identite): array
    {
        return array_filter(self::CHAMPS_OBLIGATOIRES, static fn (string $champ): bool => trim((string) ($identite[$champ] ?? '')) === '', ARRAY_FILTER_USE_KEY);
    }

    /**
     * Domaines du flux qui ont une boîte active : le premier expédie, les suivants le remplaceraient. Les domaines bons d'abord (et parmi
     * eux ceux qui ont leur preuve aux témoins, {@see JugementDomaines::sansPreuve()}), ceux en défaut ensuite, ceux mis à l'écart en dernier ; à égalité, l'ordre d'ajout.
     *
     * @return list<string>
     */
    public function domainesPrets(string $ws, ?string $flux = null): array
    {
        return array_column($this->domainesEtBoites($ws, $flux), 0);
    }

    /** @return array{0: string, 1: string} [domaine d'envoi, adresse d'expéditeur] */
    private function domaineEtBoite(string $ws, ?string $flux = null): array
    {
        return $this->domainesEtBoites($ws, $flux)[0] ?? throw new RuntimeException("Aucun domaine d'envoi avec une boîte active dans l'espace : aucun expéditeur.");
    }

    /** @return list<array{0: string, 1: string}> un domaine et sa plus ancienne boîte active, dans l'ordre des domaines ; jamais un domaine réservé aux clients */
    private function domainesEtBoites(string $ws, ?string $flux): array
    {
        $lignes = WorkspaceContext::run($ws, fn (): array => [
            DB::table('envoi_domaines')->where('workspace_id', $ws)
                ->when($flux !== null, fn ($q) => $q->where('flux', $flux), fn ($q) => $q->whereRaw("flux IS DISTINCT FROM 'reseau'"))->orderBy('id')->pluck('nom')->all(),
            DB::table('envoi_boites')->where('workspace_id', $ws)->where('etat', 'active')->orderBy('cree_le')->pluck('adresse')->all(),
        ]);
        [$domaines, $boites] = $lignes;
        $prets = [];
        foreach ($domaines as $domaine) {
            if (DomainesReserves::contient((string) $domaine)) {
                continue;
            }
            foreach ($boites as $adresse) {
                if (str_ends_with(mb_strtolower((string) $adresse), '@' . mb_strtolower((string) $domaine))) {
                    $prets[] = [(string) $domaine, (string) $adresse];

                    break;
                }
            }
        }

        if (count($prets) < 2) {
            return $prets;
        }
        $jugement = app(JugementDomaines::class);
        [$defauts, $bons, $sansPreuve] = [$jugement->defauts($ws), $jugement->bons($ws), $jugement->sansPreuve($ws)];
        $rang = static fn (string $nom): int => match (true) {
            in_array($nom, $bons, true) => in_array(mb_strtolower($nom), $sansPreuve, true) ? 1 : 0,
            in_array(JugementDomaines::A_L_ECART, $defauts[$nom] ?? [], true) => 4,
            default => ($defauts[$nom] ?? []) === [] ? 2 : 3,
        };
        usort($prets, static fn (array $a, array $b): int => $rang($a[0]) <=> $rang($b[0])); // tri stable : l'ordre d'ajout reste

        return $prets;
    }
}
