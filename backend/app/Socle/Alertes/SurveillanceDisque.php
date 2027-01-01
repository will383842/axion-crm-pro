<?php

namespace App\Socle\Alertes;

use App\Crm\Sites\GardeDisque;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prévient AVANT que le disque du serveur soit plein : à 80 %, puis à 90 % (cloche et courriel). Lecture seule : rien n'est effacé.
 *
 * Vu du conteneur, `/` donne la place du disque qui porte Docker : celui de la base et des images. Une alerte par palier, redite
 * chaque jour tant que le palier tient ; le compte repart de zéro sous 75 %. Un courriel qui n'est pas parti est retenté au passage
 * suivant, sans faire sonner la cloche une seconde fois.
 */
final class SurveillanceDisque
{
    public const PALIERS = [90, 80];

    private const REMISE_A_ZERO = 75.0;

    private const REDITE_HEURES = 24;

    private const MARQUE = 'alertes:disque';

    public function __construct(private readonly GardeDisque $disque, private readonly Alerte $alerte) {}

    /** @return ?float la part utilisée, en pourcent ; null si le disque est illisible */
    public function passer(): ?float
    {
        $utilise = $this->disque->pourcentUtilise();
        if ($utilise === null) {
            return null;
        }
        $marque = self::lireMarque();
        if ($utilise < self::REMISE_A_ZERO) {
            if ($marque !== null) {
                self::ecrireMarque(null);
            }

            return $utilise;
        }
        foreach (self::PALIERS as $palier) {
            if ($utilise >= $palier) {
                $this->prevenir($palier, $utilise, $marque);
                break;
            }
        }

        return $utilise;
    }

    /** @param  ?array{palier: int, depuis: int, parti: bool}  $marque */
    private function prevenir(int $palier, float $utilise, ?array $marque): void
    {
        $echue = $marque !== null && $marque['depuis'] <= now()->subHours(self::REDITE_HEURES)->getTimestamp();
        if ($marque === null || $echue || $marque['palier'] < $palier) {
            $marque = ['palier' => $palier, 'depuis' => now()->getTimestamp(), 'parti' => false];
        } elseif ($marque['parti'] || $marque['palier'] > $palier) {
            return;
        }
        // Posée avant l'alerte : si le courriel échoue, la cloche ne sonne pas de nouveau au passage suivant.
        self::ecrireMarque($marque);

        $avant = WorkspaceContext::current();
        try {
            $marque['parti'] = $this->alerte->envoyerJusquAuCourriel(
                "Serveur : le disque est utilisé à plus de {$palier} %",
                sprintf('Le disque du serveur est utilisé à %d %%. Plein, il empêche la base d’enregistrer et les sauvegardes de se faire. ', (int) floor($utilise))
                    . 'Faites de la place, ou agrandissez le disque, avant d’y arriver. Rien n’a été effacé.',
                'socle',
                $palier >= 90 ? 'critique' : 'attention',
                null,
                ['palier' => $palier],
                now()->setTimestamp($marque['depuis']),
            );
        } finally {
            WorkspaceContext::set($avant);
        }
        if ($marque['parti']) {
            self::ecrireMarque($marque);
        }
    }

    /** @return ?array{palier: int, depuis: int, parti: bool} */
    private static function lireMarque(): ?array
    {
        try {
            $m = Cache::get(self::MARQUE);
        } catch (Throwable $e) {
            Log::warning('Disque : marque d’alerte illisible.', ['exception' => $e::class]);

            return null;
        }

        return is_array($m) && is_int($m['palier'] ?? null) && is_int($m['depuis'] ?? null) && is_bool($m['parti'] ?? null)
            ? ['palier' => $m['palier'], 'depuis' => $m['depuis'], 'parti' => $m['parti']]
            : null;
    }

    /** @param  ?array{palier: int, depuis: int, parti: bool}  $marque */
    private static function ecrireMarque(?array $marque): void
    {
        // Un disque presque plein peut aussi empêcher le cache d'écrire : l'alerte part quand même.
        try {
            $marque === null ? Cache::forget(self::MARQUE) : Cache::put(self::MARQUE, $marque, now()->addDays(8));
        } catch (Throwable $e) {
            Log::warning('Disque : marque d’alerte non écrite.', ['exception' => $e::class]);
        }
    }
}
