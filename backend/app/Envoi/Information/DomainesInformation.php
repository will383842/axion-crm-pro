<?php

namespace App\Envoi\Information;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\FeuVert\JugementDomaines;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\JourEnvoi;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Providers\Envoi\OrchestrationServiceProvider;
use App\Support\WorkspaceContext;
use DateTimeImmutable;

/**
 * Le message d'information part de TOUS les domaines prêts : chacun est donné au domaine qui a le plus de place aujourd'hui. Un domaine prêt a une
 * boîte active, le flux de la prospection, et passe les contrôles de l'expéditeur de la porte (DNS du jour, âge, listes noires, pause).
 * Mêmes limites que la porte (`GardeChauffe::limites`, plafond d'IP), qui reste seule juge au départ. LECTURE SEULE.
 */
final class DomainesInformation
{
    public function __construct(private readonly GardeChauffe $garde, private readonly DepotChauffe $chauffe, private readonly DepotIps $ips, private readonly JugementDomaines $jugement) {}

    /** Le domaine (minuscules) qui a le plus de place, le premier à égalité ; null : aucun domaine en état, ou plus de place aujourd'hui. */
    public function choisir(string $ws, SourceExpeditionDb $source, DateTimeImmutable $maintenant): ?string
    {
        $places = array_filter(array_map(static fn (array $d): int => $d['reste'], $this->enEtat($ws, $source, $maintenant)), static fn (int $n): bool => $n > 0);

        return $places === [] ? null : (string) array_search(max($places), $places, true);
    }

    /**
     * Les domaines en état, dans l'ordre de l'espace.
     *
     * @return array<string, array{jour: int, reste: int}> domaine => ce qu'il porte en un jour, et ce qu'il lui reste aujourd'hui
     */
    public function enEtat(string $ws, SourceExpeditionDb $source, DateTimeImmutable $maintenant): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $source, $maintenant): array {
            $jour = JourEnvoi::de($maintenant);
            $freins = $this->garde->freinsDesLimites($ws, $maintenant);
            $refuses = $this->jugement->refuses($ws);
            $sortie = [];
            foreach ($source->domainesPrets($ws, OrchestrationServiceProvider::FLUX) as $nom) {
                $domaine = mb_strtolower($nom);
                if (in_array($domaine, $refuses, true) || EnvoiAutorise::expediteurSeul(new DemandeEnvoi($ws, '', [], null, null, $domaine, null, null, null), $maintenant) !== null
                    || $this->chauffe->domaineEnPause($ws, $domaine) !== null) {
                    continue;
                }
                $boites = 0;
                $restent = 0;
                $limite = null;
                foreach ($source->boitesActivesDuDomaine($ws, $domaine) as $b) {
                    $l = $this->garde->limites($ws, $b['id'], $b['adresse'], $jour, $freins['humain'], $freins['part']);
                    $boites += $l['boite'];
                    $restent += max(0, $l['boite'] - $this->chauffe->envoyesBoite($ws, $b['id'], $jour));
                    $limite = min($limite ?? $l['domaine'], $l['domaine']);
                }
                $limite ??= 0;
                $reste = min($restent, $limite - $this->chauffe->envoyesDomaine($ws, $domaine, $jour));
                $ip = $this->ips->ipDuDomaine($ws, $domaine);
                $plafondIp = $ip === null ? null : $this->garde->limiteIp($ws, $ip, $jour, $freins['part']);
                if ($ip !== null && $plafondIp !== null) {
                    $reste = min($reste, $plafondIp - $this->chauffe->envoyesIp($ws, $ip, $jour));
                }
                $sortie[$domaine] = ['jour' => min($boites, $limite), 'reste' => max(0, $reste)];
            }

            return $sortie;
        });
    }
}
