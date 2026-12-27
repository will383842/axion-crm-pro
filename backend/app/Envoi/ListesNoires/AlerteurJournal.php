<?php

namespace App\Envoi\ListesNoires;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\RappelAttente;
use Illuminate\Support\Facades\Log;

final class AlerteurJournal implements Alerteur
{
    public function __construct(private readonly DepotSocle $depot) {}

    public function alerter(Ressource $r, string $zone, string $reponse): void
    {
        Log::critical('[ENVOI] ' . $r->type . ' ' . $r->valeur . ' listé sur ' . $zone . ' : pause appliquée.');
        $this->depot->journaliser($r->workspaceId, 'liste_noire_pause', 'systeme', ['type' => $r->type, 'ressource' => $r->valeur, 'zone' => $zone, 'reponse' => $reponse]);
    }

    public function alerterNonFiable(Ressource $r, string $raison): void
    {
        $explication = isset(DetecteurResolveurPublic::EXPLICATIONS[$raison]) ? ' : ' . DetecteurResolveurPublic::EXPLICATIONS[$raison] : '';
        // Attente prévue (domaine pas encore en service, envoi éteint) : un avertissement par jour. La trace en base ne change pas.
        if ($raison === 'resolveur_absent' && $r->type === Ressource::DOMAINE && RappelAttente::envoiEteint()
            && RappelAttente::jamaisMisEnService($r->workspaceId, $r->valeur)) {
            RappelAttente::avertir('listes:' . $r->workspaceId . ':' . $r->valeur, '[ENVOI] domaine ' . $r->valeur . ' jamais mis en service, envoi réel éteint : listes noires non contrôlées' . $explication . '.');
        } else {
            Log::critical('[ENVOI] ' . $r->type . ' ' . $r->valeur . ' : contrôle des listes noires NON FIABLE (' . $raison . $explication . ') ; bloqué au-delà du délai de tolérance.');
        }
        $this->depot->journaliser($r->workspaceId, 'liste_noire_non_fiable', 'systeme', ['type' => $r->type, 'ressource' => $r->valeur, 'raison' => $raison]);
    }
}
