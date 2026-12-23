<?php

namespace App\Http\Controllers\Internal;

use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\EspaceApporteur\DemandeRecherche;
use App\Crm\EspaceApporteur\RequeteAnnuaireRefusee;
use App\Support\EspaceApporteur\DebitEspace;
use App\Support\EspaceApporteur\DureeAppel;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * V4-03 — annuaire de l'espace apporteur : `POST entreprises/recherche` et `POST entreprises/fiche`, derrière le canal
 * signé (`VerificateurCanalEspace` : mode off = 404). Le SIRET voyage dans le CORPS, jamais dans l'URL.
 *
 * Chaque appel authentifié est écrit dans `espace_apporteur_journal` (V4-01), sans apporteur, SIRET ni filtre en clair ;
 * journal impossible = 503, rien n'est rendu. `X-Request-Id` porte l'identifiant tiré au sort pour l'appel.
 */
final class EspaceAnnuaireController
{
    /** Délai plancher d'un 404 : une fiche écartée, plus longue à juger, ne se distingue pas d'une fiche inconnue. */
    private const PLANCHER_404_MS = 250;

    public function __construct(private readonly Annuaire $annuaire) {}

    public function recherche(Request $request): JsonResponse|Response
    {
        return $this->servir('recherche', function (string $ws) use ($request): array {
            $demande = DemandeRecherche::lire($request->getContent());
            $reponse = $this->annuaire->rechercher($ws, $demande);

            return [$reponse, ['page' => $demande->page, 'nb_resultats' => count($reponse['entreprises']), 'empreinte_filtres' => $demande->empreinte()]];
        });
    }

    public function fiche(Request $request): JsonResponse|Response
    {
        return $this->servir('fiche', function (string $ws) use ($request): array {
            $fiche = $this->annuaire->fiche($ws, DemandeRecherche::lireSiret($request->getContent()));

            return [$fiche, ['nb_resultats' => $fiche === null ? 0 : 1]];
        });
    }

    /** @param  callable(string): array{array<string, mixed>|null, array<string, mixed>}  $lire  réponse null = 404 vide */
    private function servir(string $geste, callable $lire): JsonResponse|Response
    {
        $debut = hrtime(true);
        $id = (string) Str::uuid();
        $ws = null;
        $trace = [];
        try {
            $ws = self::espace();
            $attente = DebitEspace::attente(static fn (Carbon $depuis): int => self::dejaServis($ws, $depuis));
            if ($attente > 0) {
                $reponse = self::erreur('debit_depasse', 429)->withHeaders(['Retry-After' => (string) $attente]);
            } else {
                [$corps, $trace] = DureeAppel::borner(static fn (): array => WorkspaceContext::run($ws, static fn (): array => DB::transaction(static fn (): array => $lire($ws))));
                $reponse = $corps === null ? new Response('', 404) : new JsonResponse($corps);
            }
        } catch (RequeteAnnuaireRefusee $e) {
            $reponse = self::erreur($e->erreur, 400);
        } catch (Throwable $e) {
            $reponse = self::panne($e);
        }

        try {
            $ligne = ['geste' => $geste, 'requete_id' => $id, 'statut' => $reponse->getStatusCode(), 'duree_ms' => intdiv(hrtime(true) - $debut, 1_000_000),
                'cree_le' => Carbon::now('UTC')->format('Y-m-d H:i:s.uP')] + $trace;
            self::journaliser($ws, $ligne);
        } catch (Throwable $e) {
            $reponse = self::panne($e);
        }
        $reponse->headers->set('X-Request-Id', $id);
        $reponse->headers->set('Cache-Control', 'no-store, private');
        if ($reponse->getStatusCode() === 404) {
            Sleep::usleep(max(1, self::PLANCHER_404_MS * 1000 - intdiv(hrtime(true) - $debut, 1000)));
        }

        return $reponse;
    }

    private static function espace(): string
    {
        $ws = DB::table('workspaces')->whereNull('deleted_at')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->value('id');

        return is_string($ws) ? $ws : throw new RuntimeException('Espace de travail introuvable.');
    }

    /** Appels admis depuis cet instant. Un 429 n'a rien lu : il ne compte pas. */
    private static function dejaServis(string $ws, Carbon $depuis): int
    {
        return WorkspaceContext::run($ws, static fn (): int => DB::table('espace_apporteur_journal')->where('workspace_id', $ws)
            ->where('cree_le', '>=', $depuis->format('Y-m-d H:i:sP'))->where('statut', '<>', 429)->count());
    }

    /** @param  array<string, mixed>  $ligne */
    private static function journaliser(?string $ws, array $ligne): void
    {
        if ($ws === null) {
            throw new RuntimeException('Journal de l’annuaire : aucun espace.');
        }
        WorkspaceContext::run($ws, static fn (): bool => DB::transaction(static fn (): bool => DB::table('espace_apporteur_journal')->insert(['workspace_id' => $ws] + $ligne)));
    }

    /** 503. Jamais le message de l'exception au journal : une erreur SQL y recopie les valeurs liées (dont le SIRET). */
    private static function panne(Throwable $e): JsonResponse
    {
        Log::error('annuaire espace apporteur : ' . $e::class . ' (code ' . $e->getCode() . ')');

        return self::erreur('indisponible', 503);
    }

    private static function erreur(string $code, int $statut): JsonResponse
    {
        return new JsonResponse(['erreur' => $code], $statut);
    }
}
