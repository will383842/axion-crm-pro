<?php

namespace App\Crm\Collecte;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * V1-27 — VUE DES SYSTÈMES DE COLLECTE (lecture seule, aucune écriture, aucune donnée personnelle).
 *
 * Une entrée par système du registre `RegistreCollectes` : état de l'exécuteur, dernier passage (journal V1-21),
 * prochain passage (calculé depuis le planificateur), « fermé par drapeau », compteurs du menu. Réponse en cache court,
 * par espace (les passages sont cloisonnés par espace).
 */
final class VueSystemes
{
    /** Durée du cache court, en secondes. */
    public const CACHE_S = 30;

    /**
     * Systèmes dont une porte est fermée par un drapeau de configuration (clé du système => clé de config).
     * Drapeau faux = fermé.
     *
     * @var array<string, string>
     */
    public const DRAPEAUX = [
        'google_places' => 'crm.enrichissement.payant_actif',
        'prospection' => 'crm.enrichissement.annuaires_actifs',
    ];

    /** Nombre de passages rendus par la liste d'un système. */
    public const PASSAGES_MAX = 20;

    public function __construct(private readonly RegistreCollectes $registre) {}

    /**
     * @return array{data: list<array<string, mixed>>, menu: array<string, int>}
     */
    public function systemes(string $espace, ?DateTimeInterface $maintenant = null): array
    {
        $maintenant ??= new DateTimeImmutable;

        return Cache::remember('collecte:vue:' . $espace, self::CACHE_S, fn (): array => $this->construire($espace, $maintenant));
    }

    /**
     * @return array<string, mixed>
     */
    public function systeme(string $espace, string $cle, ?DateTimeInterface $maintenant = null): array
    {
        RegistreCollectes::exiger($cle);
        foreach ($this->systemes($espace, $maintenant)['data'] as $entree) {
            if ($entree['cle'] === $cle) {
                return $entree;
            }
        }

        return [];
    }

    /**
     * Les 20 derniers passages d'un système, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public function passages(string $espace, string $cle): array
    {
        RegistreCollectes::exiger($cle);
        $lignes = DB::select(
            'SELECT id, mode, moteur, declencheur, debut_le, fin_le, issue, compteurs, motif_arret
               FROM collecte_passages WHERE workspace_id = ? AND systeme = ? ORDER BY debut_le DESC LIMIT ' . self::PASSAGES_MAX,
            [$espace, $cle],
        );

        $rendu = [];
        foreach ($lignes as $objet) {
            $l = (array) $objet;
            $compteurs = is_string($l['compteurs'] ?? null) ? json_decode($l['compteurs'], true) : null;
            $rendu[] = [
                'id' => $l['id'],
                'mode' => $l['mode'],
                'moteur' => $l['moteur'],
                'declencheur' => $l['declencheur'],
                'debut_le' => self::iso($l['debut_le']),
                'fin_le' => self::iso($l['fin_le']),
                'issue' => $l['issue'],
                'compteurs' => is_array($compteurs) && $compteurs !== [] ? $compteurs : new \stdClass,
                'motif_arret' => $l['motif_arret'],
            ];
        }

        return $rendu;
    }

    /** @return array{data: list<array<string, mixed>>, menu: array<string, int>} */
    private function construire(string $espace, DateTimeInterface $maintenant): array
    {
        // Une panne de lecture ne se déguise pas en « jamais lancé » : l'erreur remonte (500, écran d'erreur).
        $derniers = [];
        foreach (DB::select(
            'SELECT DISTINCT ON (systeme) systeme, debut_le, fin_le, issue, mode FROM collecte_passages
              WHERE workspace_id = ? ORDER BY systeme, debut_le DESC',
            [$espace],
        ) as $l) {
            $derniers[$l->systeme] = $l;
        }

        $data = [];
        $menu = ['systemes' => 0, 'en_marche' => 0, 'anomalies' => 0, 'fermes' => 0];
        foreach ($this->registre->etats($maintenant) as $etat) {
            $cle = $etat['systeme'];
            $dernier = $derniers[$cle] ?? null;
            $ferme = isset(self::DRAPEAUX[$cle]) && ! (bool) config(self::DRAPEAUX[$cle]);
            $anomalie = $dernier !== null && in_array($dernier->issue, ['echec', 'arrete_recette_cassee', 'arrete_refus_site'], true);
            $data[] = [
                'cle' => $cle,
                'libelle' => $etat['libelle'],
                'executeur' => $etat['executeur'],
                'etat' => $etat['etat'],
                'dernier_contact' => $etat['dernier_contact'],
                'version' => $etat['version'],
                'ferme_par_drapeau' => $ferme,
                'anomalie' => $anomalie,
                'dernier_passage' => $dernier === null ? null : [
                    'debut_le' => self::iso($dernier->debut_le),
                    'fin_le' => self::iso($dernier->fin_le),
                    'issue' => $dernier->issue,
                    'mode' => $dernier->mode,
                ],
                'prochain_passage' => $this->prochainPassage($cle, $maintenant),
            ];
            $menu['systemes']++;
            $menu['en_marche'] += $etat['etat'] === RegistreCollectes::ETAT_EN_MARCHE ? 1 : 0;
            $menu['anomalies'] += $anomalie ? 1 : 0;
            $menu['fermes'] += $ferme ? 1 : 0;
        }

        return ['data' => $data, 'menu' => $menu];
    }

    /** Prochain passage planifié (le plus proche des commandes du système), ou null si rien n'est planifié. */
    public function prochainPassage(string $cle, DateTimeInterface $maintenant): ?string
    {
        $commandes = RegistreCollectes::SYSTEMES[$cle]['commandes'] ?? [];
        $meilleur = null;
        // Hors console (requête web), routes/console.php n'est pas chargé : on l'amorce (idempotent), comme ListeFeuVert.
        app(ConsoleKernel::class)->bootstrap();
        /** @var Event $evenement */
        foreach (app(Schedule::class)->events() as $evenement) {
            $texte = (string) $evenement->command;
            foreach ($commandes as $commande) {
                if (preg_match('/(?:^|\s)' . preg_quote($commande, '/') . '(?:\s|$)/', $texte) !== 1) {
                    continue;
                }
                try {
                    $suivant = (new CronExpression($evenement->expression))->getNextRunDate($maintenant, 0, false, $evenement->timezone instanceof \DateTimeZone ? $evenement->timezone->getName() : ($evenement->timezone ?: null));
                } catch (Throwable) {
                    continue;
                }
                $suivant = DateTimeImmutable::createFromInterface($suivant);
                if ($meilleur === null || $suivant < $meilleur) {
                    $meilleur = $suivant;
                }
            }
        }

        return $meilleur?->format(DATE_ATOM);
    }

    private static function iso(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }

        return (new DateTimeImmutable((string) $valeur))->format(DATE_ATOM);
    }
}
