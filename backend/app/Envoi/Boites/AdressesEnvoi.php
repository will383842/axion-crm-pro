<?php

namespace App\Envoi\Boites;

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\CourbeChauffe;
use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\Seuils;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ENV-ECRAN-BOITES — « Adresses d'envoi » : une ligne par boîte, en LECTURE SEULE (aucun serveur d'envoi, aucune écriture).
 *
 * États, du plus grave au moins grave : `marquee_spam` (pause ouverte pour « indésirable chez un témoin », signal d'espace),
 * `bloquee` (refus 5.7.x du domaine du jour au seuil des freins), `en_pause` (boîte suspendue), `active`.
 * Les signaux de refus et de plaintes sont comptés PAR DOMAINE (le journal ne les rattache pas à une boîte) : toutes les boîtes
 * d'un domaine en partagent la lecture. Le palier est celui du domaine (la boîte n'a plus de chauffe propre).
 */
final class AdressesEnvoi
{
    /** Limite affichée par adresse et par jour (envoyés/125). La colonne `limite_jour` plafonne encore à 300 : migration à part. */
    public const LIMITE_PAR_ADRESSE = 125;

    public function __construct(private readonly DepotChauffe $depot) {}

    /**
     * @param  bool  $peutReculer  l'utilisateur a le droit de reculer (propriétaire) ; faux par défaut : fermé en cas de doute
     * @return list<array<string, mixed>>
     */
    public function lister(string $ws, DateTimeImmutable $jour, int $limite = 200, bool $peutReculer = false): array
    {
        $boites = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)
            ->orderBy('cree_le')->orderBy('id')->limit(max(1, min($limite, 200)))->get(['id', 'adresse', 'etat', 'pause_motif'])->all());
        $envoyes = WorkspaceContext::run($ws, fn () => DB::table('envoi_injections_smtp')->where('workspace_id', $ws)->where('etat', 'accepte')
            ->where('cree_le', '>=', $jour->format('Y-m-d H:i:sP'))->where('cree_le', '<', $jour->modify('+1 day')->format('Y-m-d H:i:sP')) // le même « jour » que le reste
            ->groupBy('boite_id')->selectRaw('boite_id, COUNT(*) AS n')->pluck('n', 'boite_id')->all());
        $temoin = false;
        foreach ($this->depot->pausesActives($ws, new DateTimeImmutable('now')) as $p) {
            $temoin = $temoin || (string) $p->motif === DecisionFrein::INDESIRABLE_TEMOIN;
        }

        $parDomaine = [];
        $sortie = [];
        foreach ($boites as $b) {
            $domaine = strtolower(substr(strrchr((string) $b->adresse, '@') ?: '@', 1));
            $parDomaine[$domaine] ??= $this->lectureDomaine($ws, $domaine, $jour);
            $d = $parDomaine[$domaine];
            [$etat, $motif] = $this->etat((string) $b->etat, $b->pause_motif === null ? null : (string) $b->pause_motif, $temoin, $d['refus']);
            $sortie[] = [
                'id' => (string) $b->id,
                'adresse' => (string) $b->adresse,
                'domaine' => $domaine,
                'palier' => $d['palier'],
                'envoyes_aujourdhui' => (int) ($envoyes[(string) $b->id] ?? 0),
                'limite_envoi' => self::LIMITE_PAR_ADRESSE,
                'plaintes_7j' => $d['plaintes'],
                'rebonds_durs_7j' => $d['rebonds'],
                'etat' => $etat,
                'motif' => $motif,
                'chauffe_id' => 'domaine:' . $domaine,
                'peut_reculer' => $peutReculer && $d['peut_reculer'], // la route /envoi/chauffe/{id}/reculer exige `workspaces.manage`
                'peut_pauser' => $b->etat !== 'en_pause',
            ];
        }

        return $sortie;
    }

    /** @return array{0: string, 1: ?string} */
    private function etat(string $etatBoite, ?string $motifPause, bool $temoin, int $refus): array
    {
        if ($temoin) {
            return ['marquee_spam', 'Message classé indésirable chez une boîte témoin'];
        }
        if ($refus >= Seuils::DOMAINE_REFUS_57X_MAX) {
            return ['bloquee', "Refus 5.7.x : {$refus} aujourd'hui sur le domaine"];
        }
        if ($etatBoite === 'en_pause') {
            return ['en_pause', $motifPause ?? 'pause'];
        }

        return ['active', null];
    }

    /** @return array{palier: string, peut_reculer: bool, plaintes: int, rebonds: int, refus: int} */
    private function lectureDomaine(string $ws, string $domaine, DateTimeImmutable $jour): array
    {
        $reculs = $this->depot->reculsDe($ws, BudgetChauffe::RESSOURCE_DOMAINE, $domaine, $jour);
        $effectifs = BudgetChauffe::joursEffectifs($this->depot->volumesRessource($ws, BudgetChauffe::RESSOURCE_DOMAINE, $domaine, $jour), Seuils::JOUR_EFFECTIF_PART, $reculs);
        $palier = CourbeChauffe::palierEtendu(CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $jour));
        $reculAujourdhui = false;
        foreach ($reculs as $r) {
            $reculAujourdhui = $reculAujourdhui || $r->format('Y-m-d') === $jour->format('Y-m-d');
        }
        $m = $this->depot->mesuresDomaine($ws, $domaine, $jour);

        return ['palier' => $palier, 'peut_reculer' => $palier !== 'P1' && ! $reculAujourdhui, 'plaintes' => $m['plaintes7j'], 'rebonds' => $m['rebonds7j'], 'refus' => $m['refus57x24h']];
    }
}
