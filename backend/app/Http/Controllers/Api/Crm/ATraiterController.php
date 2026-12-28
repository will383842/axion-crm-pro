<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Console\FilesATraiter;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * COMPTEURS « À TRAITER » DU MENU — audit UX du 02/10/2026, lot 8.
 *
 * `GET /v1/crm/a-traiter/compteurs` → `{ doublons: int|null, a_rattacher:
 * int|null, relances: int|null, propositions: int|null }`.
 *
 * `relances` (03/10/2026, nouvel accueil) : les événements dont la date de
 * relance est arrivée — l'onglet « Relances à faire » de l'écran Événements
 * (`/evenements?relance=a_faire`), même constructeur
 * (`FilesATraiter::relancesEvenements`). Il n'a pas de pastille dans le
 * menu ; l'accueil l'affiche dans son bloc « À faire ».
 *
 * `propositions` (N13, 03/10/2026) : les valeurs venues d'un tiers en attente
 * de décision (`FilesATraiter::propositions`, écran « Propositions à
 * valider »). Rôle owner SEULEMENT : le compteur est calculé avec les autres
 * (le cache est par espace), puis remis à `null` pour tout autre rôle — il ne
 * leur dit même pas qu'il y a des propositions.
 *
 * ── TROIS RÈGLES ────────────────────────────────────────────────────────────
 *
 * 1. **Le chiffre du menu = le total de l'écran.** Chaque compteur compte la
 *    file que l'écran affiche, construite par le MÊME code
 *    (`App\Crm\Console\FilesATraiter`) : « Doublons à vérifier » =
 *    `meta.total` de `/doublons` sans filtre de motif ; « Personnes à
 *    rattacher » = `meta.total` de `/crm/arbitrage`.
 *
 * 2. **Un compteur en échec vaut `null`, jamais 0.** Zéro dirait « rien à
 *    traiter » — c'est-à-dire exactement le contraire de « on ne sait pas ».
 *    Le menu n'affiche alors pas de pastille. Chaque compteur se défend seul :
 *    une file en panne n'emporte pas l'autre (patron du `DashboardController`).
 *    Il en va de même d'une file qui n'existe pas dans l'univers courant : le
 *    vivier n'a pas d'arbitrage (même règle que `ArbitrageController`), son
 *    compteur est `null`, pas 0. La réponse la nomme alors dans `sans_objet`
 *    (clé absente ailleurs) : l'écran ne la confond plus avec une panne.
 *
 * 3. **Court et borné.** La route porte `delai-sql:3` : une pastille qui
 *    attendrait plus de trois secondes ne sert à rien, et un menu affiché sur
 *    tous les écrans ne doit jamais voler le processeur aux écrans eux-mêmes.
 *    La réponse est mise en cache 60 s PAR ESPACE (la clé porte son
 *    identifiant : deux espaces ne partagent jamais un compteur) — le front
 *    redemande toutes les 60 s, onglet visible seulement. Un échec est mis en
 *    cache comme le reste : une requête qui vient de dépasser son délai ne
 *    doit pas être relancée à chaque écran. Les gestes qui vident une file
 *    (fusionner, écarter une paire, rattacher, écarter un événement) oublient
 *    ce cache (`oublier()`), pour que la pastille suive l'écran. Ce n'est
 *    pas une garantie : un calcul lancé par un autre écran JUSTE AVANT le
 *    geste peut réécrire l'ancien chiffre après l'oubli — la pastille reste
 *    alors au plus 60 s sur l'ancien total (durée du cache), jamais plus.
 *
 * Les journaux ne portent que la CLASSE de l'exception et son code SQLSTATE :
 * le message d'une `QueryException` recopie le SQL avec ses valeurs
 * (identifiants d'espace et de fiches), qui n'ont rien à faire dans un
 * journal.
 *
 * Chaque compteur tourne dans un point de sauvegarde (`DB::transaction`) :
 * hors transaction (la production), c'est une transaction de lecture sans
 * effet ; dans une transaction englobante, l'échec d'un compteur n'avorte pas
 * la transaction entière — le compteur suivant peut encore répondre.
 */
class ATraiterController extends ConsoleController
{
    public const CACHE_SECONDES = 60;

    /** Files qui n'existent pas dans le vivier : compteur `null` sans panne, annoncé dans `sans_objet`. */
    private const SANS_OBJET_VIVIER = ['a_rattacher', 'propositions'];

    public static function cle(string $espace): string
    {
        // `v2` (03/10/2026) : la charge utile gagne `relances` ; `v3` (N13) :
        // `propositions` ; `v5` : `contacts_a_valider`.
        return 'crm:a-traiter:compteurs:v5:' . $espace;
    }

    /**
     * Oublie les compteurs de l'espace — appelé après un geste qui vide une
     * file (fusionner, écarter, rattacher) : sans lui, la pastille resterait
     * jusqu'à 60 s sur l'ancien chiffre alors que l'écran vient de changer.
     * Un cache indisponible n'empêche jamais le geste lui-même.
     */
    public static function oublier(string $espace): void
    {
        try {
            Cache::forget(self::cle($espace));
        } catch (\Throwable $e) {
            Log::warning('a-traiter: cache non vidé', self::contexteErreur($e));
        }
    }

    public function compteurs(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $espace = $this->espaceCourantOuNull();

        // Sans espace : on ne sait rien, et on ne compte surtout pas « tout ».
        if ($espace === null) {
            return $this->ok(self::inconnus());
        }

        $vivier = ConsoleAccess::currentIsVivier($user);
        $calcul = fn (): array => $this->calculer($espace, $vivier);

        try {
            /** @var mixed $charge */
            $charge = Cache::remember(self::cle($espace), self::CACHE_SECONDES, $calcul);
        } catch (\Throwable $e) {
            // Cache indisponible : on calcule sans lui plutôt que de priver le
            // menu de ses pastilles.
            Log::warning('a-traiter: cache indisponible', self::contexteErreur($e));
            $charge = $calcul();
        }

        $charge = is_array($charge) ? array_merge(self::inconnus(), $charge) : self::inconnus();
        if (! ProvenanceTiers::lisiblePar($user)) {
            $charge['propositions'] = null;
            // Seul le propriétaire décide d'une demande d'effacement.
            $charge['demandes_rgpd'] = null;
        }
        // « Contacts à valider » : propriétaire et module allumé, comme l'écran. Sinon la clé n'est pas envoyée : ce n'est pas une panne.
        if ($vivier || ! ProvenanceTiers::lisiblePar($user) || ! ReseauEnrichissementIngest::ouverte()) {
            unset($charge['contacts_a_valider']);
        }
        if ($vivier) {
            $charge['sans_objet'] = self::SANS_OBJET_VIVIER;
        }

        return $this->ok($charge);
    }

    /** @return array{doublons: int|null, a_rattacher: int|null, relances: int|null, propositions: int|null, demandes_rgpd: int|null, contacts_a_valider: int|null} */
    private function calculer(string $espace, bool $vivier): array
    {
        return WorkspaceContext::run($espace, fn (): array => [
            'doublons' => $this->compter('doublons', FilesATraiter::doublons(...), $espace),
            'a_rattacher' => $vivier ? null : $this->compter('a_rattacher', FilesATraiter::aRattacher(...), $espace),
            'relances' => $this->compter('relances', FilesATraiter::relancesEvenements(...), $espace),
            'propositions' => $vivier ? null : $this->compter('propositions', FilesATraiter::propositions(...), $espace),
            // L3c-0 : demandes d'effacement en attente de la décision de Will.
            'demandes_rgpd' => $this->compter(
                'demandes_rgpd',
                static fn (string $e): Builder => DB::table('rgpd_requests')
                    ->where('workspace_id', $e)->where('type', 'erasure')->whereIn('status', ['pending', 'processing']),
                $espace,
            ),
            // Même file que l'écran sans filtre (`ReseauAValiderController::index`).
            'contacts_a_valider' => $vivier || ! ReseauEnrichissementIngest::ouverte() ? null : $this->compter(
                'contacts_a_valider',
                static fn (string $e): Builder => DB::table('reseau_enrichissements')->where('workspace_id', $e)->whereIn('statut', ['a_valider', 'a_arbitrer']),
                $espace,
            ),
        ]);
    }

    /** @param  callable(string): Builder  $file */
    private function compter(string $nom, callable $file, string $espace): ?int
    {
        try {
            return DB::transaction(static fn (): int => $file($espace)->count());
        } catch (\Throwable $e) {
            Log::warning('a-traiter: compteur indisponible', ['compteur' => $nom] + self::contexteErreur($e));

            return null;
        }
    }

    /**
     * Ce qu'on journalise d'un échec : la classe et le SQLSTATE, JAMAIS le
     * message (il contient le SQL et ses valeurs).
     *
     * @return array{exception: class-string, sqlstate: string|null}
     */
    private static function contexteErreur(\Throwable $e): array
    {
        $sqlstate = null;
        if ($e instanceof QueryException) {
            $etat = $e->errorInfo[0] ?? $e->getCode();
            $sqlstate = is_scalar($etat) && (string) $etat !== '' ? (string) $etat : null;
        }

        return ['exception' => $e::class, 'sqlstate' => $sqlstate];
    }

    /** @return array{doublons: null, a_rattacher: null, relances: null, propositions: null, demandes_rgpd: null} */
    private static function inconnus(): array
    {
        return ['doublons' => null, 'a_rattacher' => null, 'relances' => null, 'propositions' => null, 'demandes_rgpd' => null];
    }
}
