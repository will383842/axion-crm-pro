<?php

namespace App\Envoi\Orchestration;

use App\Envoi\Desinscription\ArretParEntreprise;
use App\Envoi\Desinscription\ArretParEntrepriseAbsent;
use App\Envoi\Desinscription\RetraitEnvoisEnFile;
use App\Envoi\Desinscription\RetraitEnvoisEnFileAbsent;
use App\Envoi\Restauration\TemoinBase;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Prédicat de la porte « envoi réel », extrait à l'identique de la fermeture de EnvoiServiceProvider (garde M2) :
 * le drapeau est actif ET le retrait des envois en file est branché ET l'arrêt par entreprise est branché.
 * S'y ajoute la garde de restauration : la base est bien celle constatée saine (`TemoinBase`), lue en dernier (drapeau éteint : zéro accès base).
 */
final class PorteEnvoiReelle
{
    public function __construct(private readonly Container $app) {}

    public function ouverte(): bool
    {
        return (bool) config('envoi.reel_actif')
            && ! ($this->resoudre(RetraitEnvoisEnFile::class) instanceof RetraitEnvoisEnFileAbsent)
            && ! ($this->resoudre(ArretParEntreprise::class) instanceof ArretParEntrepriseAbsent)
            && $this->baseConstatee();
    }

    /**
     * Peut-on demander une PAUSE au serveur ? L'interrupteur suffit : ni le témoin de restauration ni aucune autre condition d'envoi ne doit
     * empêcher d'arrêter.
     */
    public function arretPossible(): bool
    {
        return (bool) config('envoi.reel_actif');
    }

    private function baseConstatee(): bool
    {
        $raison = $this->app->make(TemoinBase::class)->ferme();
        if ($raison !== null && Cache::add('envoi:restauration:ferme', 1, 3600)) { // une alerte par heure
            Log::critical('envoi.restauration_non_rattrapee : envoi fermé, lancer envoi:restauration-rattraper (docs/envoi/runbook-restauration.md).', ['raison' => $raison]);
        }

        return $raison === null;
    }

    /** Type volontairement opaque : la liaison réelle dépend du conteneur, pas de la valeur par défaut que voit l'analyse statique. */
    private function resoudre(string $classe): mixed
    {
        return $this->app->make($classe);
    }
}
