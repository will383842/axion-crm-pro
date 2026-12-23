<?php

namespace App\Crm\CollecteGithub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * V4-18 — les DEUX seuls appels à GitHub : lancer un workflow (`workflow_dispatch`) et lire ses derniers runs.
 * Dépôt et branche écrits ici : aucune requête ne peut les changer.
 */
class ClientGithub
{
    public const BRANCHE = 'main';

    private const BASE = 'https://api.github.com/repos/will383842/axion-crm-pro/actions/workflows/';

    public function jetonPresent(): bool
    {
        return $this->jeton() !== '';
    }

    /** @param array<string, string> $entrees */
    public function lancer(string $cle, array $entrees): void
    {
        $this->controler($this->envoyer(fn (PendingRequest $h) => $h->post(self::BASE . $cle . '.yml/dispatches', [
            'ref' => self::BRANCHE, 'inputs' => $entrees,
        ])));
    }

    /** @return list<array{statut: string, conclusion: string|null, cree_le: string|null, branche: string|null}> */
    public function derniersRuns(string $cle): array
    {
        $reponse = $this->envoyer(fn (PendingRequest $h) => $h->get(self::BASE . $cle . '.yml/runs', ['per_page' => 5]));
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

        return is_string($jeton) ? trim($jeton) : '';
    }

    /** @param \Closure(PendingRequest): Response $appel */
    private function envoyer(\Closure $appel): Response
    {
        try {
            return $appel(Http::withToken($this->jeton())
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'axion-crm-pro'])
                ->connectTimeout(5)->timeout(10)->withoutRedirecting());
        } catch (ConnectionException) {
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
