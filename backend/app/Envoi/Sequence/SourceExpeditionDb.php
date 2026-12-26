<?php

namespace App\Envoi\Sequence;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Gardes\DomainesReserves;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\Reglages\DepotReglages;
use App\Support\WorkspaceContext;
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
        foreach (['raison_sociale', 'adresse_postale', 'bloc_information'] as $champ) {
            if (trim((string) $identite[$champ]) === '') {
                throw new RuntimeException("Identité de l'espace incomplète ({$champ}) : aucun message ne peut être composé.");
            }
        }

        return $identite;
    }

    /**
     * Domaines du flux qui ont une boîte active, dans l'ordre : le premier expédie, les suivants le remplaceraient.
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

        return $prets;
    }
}
