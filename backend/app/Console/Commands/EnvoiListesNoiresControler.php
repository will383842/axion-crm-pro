<?php

namespace App\Console\Commands;

use App\Envoi\ListesNoires\DetecteurResolveurPublic;
use App\Envoi\ListesNoires\SourceRessources;
use App\Envoi\ListesNoires\StatutListe;
use App\Envoi\ListesNoires\SurveillanceListes;
use App\Envoi\RappelAttente;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class EnvoiListesNoiresControler extends Command
{
    public const SIGNATURE_PLANIFIEE = 'envoi:listes-noires:controler';

    protected $signature = self::SIGNATURE_PLANIFIEE;

    /** Posé par un passage dont la SEULE cause d'échec est le résolveur pas encore réglé, envoi éteint ; lu une fois. */
    private const SEULE_CAUSE = 'envoi:listes-noires:seul-resolveur-absent';

    protected $description = 'Contrôle les listes noires (IP, domaines d\'envoi) via le résolveur DNS dédié ; pause + alerte si listé ; code 1 si non fiable.';

    /**
     * Rappel du planificateur sur un code de sortie non nul. Sans marque fraîche (autre cause, plantage, cache en panne) : critique.
     */
    public static function signalerEchec(): void
    {
        $message = '[ENVOI] ' . self::SIGNATURE_PLANIFIEE . ' : ';
        try {
            $attendu = RappelAttente::envoiEteint() && Cache::pull(self::SEULE_CAUSE) === true;
        } catch (Throwable) {
            $attendu = false;
        }
        if ($attendu) {
            RappelAttente::avertir('listes', $message . 'contrôle pas encore possible, envoi réel éteint : ' . DetecteurResolveurPublic::EXPLICATIONS['resolveur_absent'] . ' avant la mise en service.');
        } else {
            Log::critical($message . 'contrôle des listes noires non fiable ou incomplet.');
        }
    }

    public function handle(SurveillanceListes $s, SourceRessources $source): int
    {
        // Effacée avant tout : un plantage de ce passage ne doit pas hériter de la marque d'un précédent.
        $this->marquer(false);
        $bilan = $s->controler($source);
        $n = fn (StatutListe $x): int => count(array_filter($bilan, static fn (StatutListe $v): bool => $v === $x));
        $rejets = $source->rejets();
        $this->info(sprintf('listés=%d non_fiables=%d non_listés=%d rejetés=%d', $n(StatutListe::Liste), $n(StatutListe::NonFiable), $n(StatutListe::NonListe), count($rejets)));

        // Un contrôle « non fiable » ou une entrée de configuration rejetée n'est PAS un vert :
        // le code de sortie le dit (le planificateur le relaie via onFailure).
        if ($n(StatutListe::NonFiable) > 0 || $rejets !== []) {
            $this->error('Contrôle des listes noires non fiable ou incomplet : voir le journal.');
            foreach ($s->raisonsResolveur() as $raison) {
                $this->error($raison . ' : ' . DetecteurResolveurPublic::EXPLICATIONS[$raison]);
            }

            if ($rejets === [] && $s->raisonsResolveur() === ['resolveur_absent'] && ! $s->aEchoue() && RappelAttente::envoiEteint()) {
                $this->marquer(true);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function marquer(bool $seuleCause): void
    {
        try {
            $seuleCause ? Cache::put(self::SEULE_CAUSE, true, 300) : Cache::forget(self::SEULE_CAUSE);
        } catch (Throwable) {
            // cache en panne : pas de marque, le planificateur reste critique
        }
    }
}
