<?php

namespace App\Crm\Collecte\Moteur;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Sleep;

/**
 * V1-39 — la politesse d'un passage sur UN site, réglée par site : délai, concurrence, plage horaire, plafond par
 * jour et par passage. Délai réel = le plus long du réglage et du Crawl-delay de robots.txt. Arrêt avec motif sur
 * 403, 429 ou défi (captcha, page de vérification). Plafond du jour atteint : reprise le lendemain à l'ouverture.
 * Rien n'est écrit en base : le compte du jour est donné par l'appelant, l'état est rendu par `etat()`.
 */
final class Rythme
{
    /**
     * Marques propres à une page de DÉFI (20 000 premiers octets). Jamais un simple captcha de formulaire de
     * contact (`g-recaptcha`) ni le script de détection que certains hébergeurs posent sur toute page.
     */
    private const DEFIS = ['cf_chl_opt', 'cf-chl-', 'captcha-delivery.com', 'px-captcha', '_incapsula_resource', '<title>just a moment...</title>', 'checking your browser before accessing'];

    /** @var array{delai_ms: int, concurrence: int, debut_min: int, fin_min: int, jours: list<int>, plafond_jour: int, plafond_passage: int, fuseau: string} */
    private array $r;

    private ?string $arret = null;

    private ?CarbonImmutable $reprise = null;

    private int $passage = 0;

    private int $fenetre = 0;

    /** @var Closure(int): void */
    private Closure $dormir;

    /**
     * @param  array<string, mixed>  $reglages  réglages du site (valeurs bornées ici)
     * @param  (Closure(int): void)|null  $dormir  attente en millisecondes (remplaçable en test)
     * @param  (Closure(): ?string)|null  $controle  appelé après l'attente, juste avant CHAQUE connexion : un motif non nul arrête le passage
     */
    public function __construct(array $reglages, private int $faitsAujourdhui = 0, ?Closure $dormir = null, private readonly ?Closure $controle = null)
    {
        $entier = static fn (string $cle, int $defaut, int $min, int $max): int => max($min, min($max, is_int($reglages[$cle] ?? null) ? $reglages[$cle] : $defaut));
        $fuseau = is_string($reglages['fuseau'] ?? null) && in_array($reglages['fuseau'], timezone_identifiers_list(), true) ? $reglages['fuseau'] : 'Europe/Paris';
        $this->r = [
            'delai_ms' => $entier('delai_ms', 2000, 500, 120_000),
            'concurrence' => $entier('concurrence', 1, 1, 4),
            // Plage en MINUTES depuis minuit (`debut_min`/`fin_min`) ; à défaut, les heures entières `heure_debut`/`heure_fin`.
            'debut_min' => $entier('debut_min', $entier('heure_debut', 0, 0, 23) * 60, 0, 1439),
            'fin_min' => $entier('fin_min', $entier('heure_fin', 24, 1, 24) * 60, 1, 1440),
            'jours' => self::jours($reglages['jours'] ?? null),
            'plafond_jour' => $entier('plafond_jour', 1000, 1, 50_000),
            'plafond_passage' => $entier('plafond_passage', 200, 1, 10_000),
            'fuseau' => $fuseau,
        ];
        $this->dormir = $dormir ?? static function (int $ms): void {
            Sleep::usleep($ms * 1000); // vraie attente, sauf `Sleep::fake()` dans un test
        };
    }

    /**
     * Jours ouverts (1 = lundi … 7 = dimanche) ; vide ou invalide : tous.
     *
     * @return list<int>
     */
    private static function jours(mixed $v): array
    {
        $l = [];
        foreach (is_array($v) ? $v : [] as $j) {
            is_int($j) && $j >= 1 && $j <= 7 && ! in_array($j, $l, true) && $l[] = $j;
        }
        sort($l);

        return $l === [] ? [1, 2, 3, 4, 5, 6, 7] : $l;
    }

    /** Le délai entre deux fenêtres : le plus long du réglage et du Crawl-delay (secondes). */
    public function delaiMs(float $crawlDelay): int
    {
        return max($this->r['delai_ms'], (int) ceil(max(0.0, $crawlDelay) * 1000));
    }

    /**
     * Une requête au rythme du site. Rend la réponse du transport, ou un refus `arret:<motif>` sans requête.
     *
     * @param  'html'|'json'|'xml'|'texte'  $type
     * @return array{code: int, corps: string, finale: string, refus: ?string, entetes: array<string, string>}
     */
    public function lire(Transport $t, string $url, string $type = 'html'): array
    {
        if (! $this->peutDemander()) {
            return ['code' => 0, 'corps' => '', 'finale' => $url, 'refus' => 'arret:' . $this->arret, 'entetes' => []];
        }
        $reponse = $t->obtenir($url, $type, fn (string $u): ?string => $this->avantRequete($t, $u));
        $motif = self::motifArret($reponse['code'], $reponse['corps'], $reponse['entetes']);
        if ($this->arret === null) {
            $this->arret = $motif ?? (in_array($reponse['refus'], ['budget', 'robots_acces', 'robots_delai'], true) ? $reponse['refus'] : null);
        }

        return $reponse;
    }

    /**
     * Avant CHAQUE connexion (robots.txt, redirections et page : toutes comptent) : plafonds, plage horaire, puis
     * l'attente. Avec un Crawl-delay, il s'impose entre DEUX requêtes (la concurrence ne fait pas de rafale). Jamais
     * d'attente au-delà du budget de temps restant : arrêt `budget`. Rend le motif d'arrêt, ou null.
     */
    private function avantRequete(Transport $t, string $url): ?string
    {
        if (! $this->peutDemander()) {
            return $this->arret;
        }
        $crawl = $t->crawlDelayConnu($url) ?? 0.0;
        if ($this->passage > 0 && $this->fenetre >= ($crawl > 0 ? 1 : $this->r['concurrence'])) {
            $ms = $this->delaiMs($crawl);
            if ($ms / 1000 >= $t->reste()) {
                return $this->arret = 'budget';
            }
            ($this->dormir)($ms);
            $this->fenetre = 0;
        }
        if ($this->controle !== null && ($motif = ($this->controle)()) !== null) {
            return $this->arret = $motif;
        }
        $this->passage++;
        $this->faitsAujourdhui++;
        $this->fenetre++;

        return null;
    }

    /** Plage horaire (à la minute), jours, plafonds et arrêt : peut-on encore demander une page maintenant ? */
    public function peutDemander(): bool
    {
        if ($this->arret !== null) {
            return false;
        }
        $maintenant = CarbonImmutable::now($this->r['fuseau']);
        $m = $maintenant->hour * 60 + $maintenant->minute;
        ['debut_min' => $debut, 'fin_min' => $fin, 'jours' => $jours] = $this->r;
        // Plage qui passe minuit (22 h à 6 h) : ouverte le soir ET au petit matin (ce petit matin dépend de la VEILLE).
        $passeMinuit = $debut > $fin;
        $jour = $maintenant->dayOfWeekIso;
        $veille = $jour === 1 ? 7 : $jour - 1;
        $ouvert = $passeMinuit
            ? (($m >= $debut && in_array($jour, $jours, true)) || ($m < $fin && in_array($veille, $jours, true)))
            : ($m >= $debut && $m < $fin && in_array($jour, $jours, true));
        if (! $ouvert) {
            $this->arret = 'hors_plage';
            $this->reprise = $this->prochaineOuverture($maintenant, false);
        } elseif ($this->faitsAujourdhui >= $this->r['plafond_jour']) {
            $this->arret = 'plafond_jour';
            $this->reprise = $passeMinuit && $m < $fin ? $maintenant->startOfDay()->addDay() : $this->prochaineOuverture($maintenant, true);
        } elseif ($this->passage >= $this->r['plafond_passage']) {
            $this->arret = 'plafond_passage';
        }

        return $this->arret === null;
    }

    /** Prochaine ouverture sur un jour ouvert, strictement dans le futur (`$demain` : pas aujourd'hui). */
    private function prochaineOuverture(CarbonImmutable $maintenant, bool $demain): CarbonImmutable
    {
        for ($i = $demain ? 1 : 0; $i <= 8; $i++) {
            $c = $maintenant->startOfDay()->addDays($i)->addMinutes($this->r['debut_min']);
            if ($c > $maintenant && in_array($c->dayOfWeekIso, $this->r['jours'], true)) {
                return $c;
            }
        }

        return $maintenant->startOfDay()->addDay()->addMinutes($this->r['debut_min']);
    }

    /**
     * 403, 429 ou défi : motif d'arrêt (null : on continue).
     *
     * @param  array<string, string>  $entetes
     */
    public static function motifArret(int $code, string $corps, array $entetes = []): ?string
    {
        if ($code === 403 || $code === 429) {
            return 'http_' . $code;
        }
        if (($entetes['cf-mitigated'] ?? '') === 'challenge') {
            return 'defi';
        }
        $debut = strtolower(substr($corps, 0, 20_000));
        foreach (self::DEFIS as $marque) {
            if (str_contains($debut, $marque)) {
                return 'defi';
            }
        }

        return null;
    }

    /** @return array{arret: ?string, reprise: ?string, passage: int, aujourdhui: int, concurrence: int} */
    public function etat(): array
    {
        return ['arret' => $this->arret, 'reprise' => $this->reprise?->utc()->toIso8601String(), 'passage' => $this->passage, 'aujourdhui' => $this->faitsAujourdhui, 'concurrence' => $this->r['concurrence']];
    }
}
