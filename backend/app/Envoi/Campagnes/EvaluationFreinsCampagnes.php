<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Exceptions\CampagneRefusee;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Frein par campagne : évalue les campagnes « en_cours » d'UN espace et met en pause les fautives. Aucun autre effet possible.
 * Une campagne en erreur n'empêche pas les suivantes ; les erreurs sont rendues à l'appelant (classe seulement), qui alerte.
 */
final class EvaluationFreinsCampagnes
{
    public function __construct(
        private readonly MesuresFreinCampagne $mesures,
        private readonly GestesCampagne $gestes,
        private readonly Alerte $alerte,
    ) {}

    /** @return array{pauses: array<string, string>, echecs: list<class-string<\Throwable>>} pauses : campagne => motif */
    public function evaluer(string $ws): array
    {
        // Sous le rôle applicatif, un contexte oublié rendrait zéro ligne : un frein muet qui semble marcher.
        $ids = WorkspaceContext::run($ws, fn (): array => array_values(array_map('strval', DB::table('envoi_campagnes')
            ->where('workspace_id', $ws)->where('statut', 'en_cours')->orderBy('id')->pluck('id')->all())));
        $pauses = [];
        $echecs = [];
        $rater = function (string $campagne, \Throwable $e) use ($ws, &$echecs): void {
            $echecs[] = $e::class;
            Log::error('[ENVOI] frein par campagne : campagne en erreur.', ['workspace' => $ws, 'campagne' => $campagne, 'exception' => $e::class]);
        };
        foreach (array_chunk($ids, MesuresFreinCampagne::LOT) as $lot) {
            foreach ($this->mesurerLot($ws, $lot, $rater) as $id => $m) {
                try {
                    $motif = $m['statut'] === 'en_cours' ? FreinsCampagne::decider($m) : null;
                    if ($motif !== null && $this->pauser($ws, $id, $m['version'], $motif)) {
                        $pauses[$id] = $motif;
                        $this->alerter($ws, $id, $motif);
                    }
                } catch (\Throwable $e) {
                    $rater($id, $e);
                }
            }
        }

        return ['pauses' => $pauses, 'echecs' => $echecs];
    }

    /**
     * Un lot en échec est rejoué campagne par campagne.
     *
     * @param  list<string>  $lot
     * @param  \Closure(string, \Throwable): void  $rater
     * @return array<string, array{statut: string, version: int, personnes_premier: int, personnes_recues: int, ecart_rebonds: ?int, ecart_oppositions: ?int, ecart_plaintes: ?int}>
     */
    private function mesurerLot(string $ws, array $lot, \Closure $rater): array
    {
        try {
            return WorkspaceContext::run($ws, fn (): array => $this->mesures->mesurer($ws, $lot));
        } catch (\Throwable) {
            $sortie = [];
            foreach ($lot as $id) {
                try {
                    $sortie += WorkspaceContext::run($ws, fn (): array => $this->mesures->mesurer($ws, [$id]));
                } catch (\Throwable $e) {
                    $rater($id, $e);
                }
            }

            return $sortie;
        }
    }

    /** Verrou occupé : un nouvel essai, puis l'échec remonte. */
    private function pauser(string $ws, string $id, int $version, string $motif): bool
    {
        try {
            return $this->gestes->pauserParFrein($ws, $id, $version, $motif);
        } catch (CampagneRefusee $e) {
            if ($e->codeErreur !== 'concurrence') {
                throw $e;
            }

            return $this->gestes->pauserParFrein($ws, $id, $version, $motif);
        }
    }

    /** Après la transaction. Identifiant et lien seulement : le nom de la campagne est un texte libre, il ne part pas par e-mail. */
    private function alerter(string $ws, string $id, string $motif): void
    {
        $corps = FreinsCampagne::lire($motif)['message'] ?? '';
        try {
            $n = WorkspaceContext::run($ws, fn (): int => (int) DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $id)
                ->selectRaw(LectureCampagnes::PAUSES_FREIN_SQL . ' AS n')->value('n'));
            $corps .= " Déjà mise en pause {$n} fois par le frein.";
        } catch (\Throwable $e) {
            Log::error('[ENVOI] frein par campagne : décompte des pauses illisible.', ['campagne' => $id, 'exception' => $e::class]);
        }
        $this->alerte->envoyer('Campagne mise en pause par le frein : ' . $id, $corps, 'envoi', 'critique', '/envoi/campagnes/' . $id);
    }
}
