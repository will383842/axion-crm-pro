<?php

namespace App\Crm\CollecteGithub;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * V4-18 — les DEUX seuls appels à GitHub : lancer un workflow (`workflow_dispatch`) et lire ses derniers runs.
 * Dépôt et branche écrits ici : aucune requête ne peut les changer.
 */
class ClientGithub
{
    public const BRANCHE = 'main';

    private const BASE = 'https://api.github.com/repos/will383842/axion-crm-pro/actions/workflows/';

    /** Runs relus avant un lancement : assez pour qu'un run actif ne soit pas masqué par des runs annulés depuis. */
    private const RUNS_LUS = 20;

    /** Lectures courtes : l'écran les enchaîne et abandonne à 30 s. */
    private const DELAI_LECTURE_S = 4;

    private const DELAI_LANCEMENT_S = 10;

    public function jetonPresent(): bool
    {
        return $this->jeton() !== '';
    }

    /** @param array<string, string> $entrees */
    public function lancer(string $cle, array $entrees): void
    {
        $this->controler($this->envoyer(fn (PendingRequest $h) => $h->post(self::BASE . $cle . '.yml/dispatches', [
            'ref' => self::BRANCHE, 'inputs' => $entrees,
        ]), self::DELAI_LANCEMENT_S));
    }

    /** @return list<array{statut: string, conclusion: string|null, cree_le: string|null, branche: string|null}> */
    public function derniersRuns(string $cle): array
    {
        $reponse = $this->envoyer(fn (PendingRequest $h) => $h->get(self::BASE . $cle . '.yml/runs', ['per_page' => self::RUNS_LUS]), self::DELAI_LECTURE_S);
        $this->controler($reponse);
        $runs = $reponse->json('workflow_runs');
        if (! is_array($runs)) {
            throw new ErreurGithub('github_indisponible');
        }
        $texte = static fn (mixed $v): ?string => is_string($v) ? $v : null;

        return array_values(array_map(static fn (mixed $r): array => [
            'statut' => $texte(data_get($r, 'status')) ?? 'inconnu',
            'conclusion' => $texte(data_get($r, 'conclusion')),
            'cree_le' => $texte(data_get($r, 'created_at')),
            'branche' => $texte(data_get($r, 'head_branch')),
        ], $runs));
    }

    private function jeton(): string
    {
        $jeton = config('collecte_github.jeton');
        $jeton = is_string($jeton) ? trim($jeton) : '';

        // Mal formé = absent : il ne doit jamais atteindre le client HTTP.
        return preg_match('/\A[A-Za-z0-9_-]{10,255}\z/', $jeton) === 1 ? $jeton : '';
    }

    /** @param \Closure(PendingRequest): Response $appel */
    private function envoyer(\Closure $appel, int $delai): Response
    {
        try {
            return $appel(Http::withToken($this->jeton())
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'axion-crm-pro'])
                ->connectTimeout(3)->timeout($delai)->withoutRedirecting());
        } catch (Throwable) {
            // Tout échec du client, attendu ou non : code neutre, sans l'exception d'origine (elle peut citer la requête).
            throw new ErreurGithub('github_indisponible');
        }
    }

    private function controler(Response $r): void
    {
        if (! $r->successful()) {
            throw ErreurGithub::deStatut($r->status(), $r->header('x-ratelimit-remaining') === '0' || $r->header('retry-after') !== '');
        }
    }
}
