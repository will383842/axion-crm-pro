<?php

namespace App\Jobs;

use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Sites\QuarantaineSite;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Models\Company;
use App\Services\Domain\DomainFinderService;
use App\Services\Legal\MentionsLegalesScraperService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Enrichissement RESTREINT d'une officine tenue par une PERSONNE PHYSIQUE
 * (forme juridique « 1xxx » ou `metadata.personne_physique`) : le site de l'officine et son téléphone,
 * rien d'autre. Le waterfall complet n'est pas utilisé ici : il écrit les
 * dirigeants et l'adresse de la personne.
 *
 * Réutilise `DomainFinderService` (site) et `MentionsLegalesScraperService::
 * harvestFromWebsite` (téléphone lu sur le site de l'établissement, sans
 * persistance par le service). Ne remplace jamais une valeur non vide. Officine
 * opposée (`GardeCoordonnees`) : ni cherchée, ni complétée.
 */
class EnrichirSiteOfficineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(public readonly int $companyId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [120, 900];
    }

    public function handle(DomainFinderService $domaines, MentionsLegalesScraperService $mentions): void
    {
        $espace = $this->espaceDuJob() ?? $this->espaceDepuisLaLigne('companies', $this->companyId);
        if ($espace === null) {
            Log::warning('EnrichirSiteOfficineJob: aucun espace de travail', ['company_id' => $this->companyId]);

            return;
        }
        $this->inWorkspace($espace, function () use ($domaines, $mentions): void {
            try {
                $this->enrichir($domaines, $mentions);
            } catch (\Throwable $e) {
                if (GardeCoordonnees::sansReponse($e)) {
                    // Oppositions illisibles : rien n'a été fait, la fiche doit être reprise. L'erreur d'origine l'emporte.
                    rescue(fn () => $this->retirerPassage());
                }
                throw $e;
            }
        });
    }

    private function enrichir(DomainFinderService $domaines, MentionsLegalesScraperService $mentions): void
    {
        $company = Company::find($this->companyId);
        if (! $company || FichesProtegees::estProtegee((int) $company->id)) {
            return;
        }
        if ($this->opposee($company)) {
            return;
        }
        $sources = [];
        $aucunePage = false;
        try {
            if (empty($company->website)) {
                // Cherché avec l'ENSEIGNE (Brave plafond 0) ; sans enseigne, pas de recherche :
                // jamais le nom de la personne physique.
                $enseigne = trim((string) $company->enseigne);
                $trouve = null;
                if ($enseigne !== '') {
                    $copie = clone $company;
                    $copie->denomination = $enseigne;
                    $trouve = $domaines->findAvecMethode($copie, true, true);
                }
                if ($trouve !== null && ! $this->opposee($company) && ! QuarantaineSite::siteLibererait((int) $company->id, $trouve['url'])) {
                    // Écriture conditionnelle : jamais par-dessus un site posé entre-temps.
                    $poses = DB::table('companies')->where('id', $company->id)
                        ->where(fn ($q) => $q->whereNull('website')->orWhere('website', ''))
                        ->update(['website' => $trouve['url'], 'website_method' => $trouve['methode'], 'updated_at' => now()]);
                    if ($poses > 0) {
                        $company->website = $trouve['url'];
                        $sources[] = 'domain-finder';
                    }
                }
            }
            if (empty($company->phone) && ! empty($company->website)) {
                $releve = $mentions->harvestTelephones((string) $company->website);
                if ($releve === null) {
                    // Aucune page n'a répondu (panne réseau) : la fiche n'est PAS « passée », elle sera reprise.
                    $aucunePage = true;
                } else {
                    $numero = $this->choisirTelephone($company, $releve);
                    if ($numero !== null) {
                        // Écriture conditionnelle : jamais par-dessus un numéro posé entre-temps.
                        $posees = DB::table('companies')->where('id', $company->id)
                            ->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''))
                            ->update(['phone' => $numero, 'updated_at' => now()]);
                        if ($posees > 0) {
                            $sources[] = 'site-officine';
                        }
                    }
                }
            }
        } catch (ConnectionException|RequestException $e) {
            // Erreur réseau passagère : on relance (tries/backoff) au lieu de l'avaler.
            Log::warning('EnrichirSiteOfficineJob: erreur réseau, nouvel essai', ['company_id' => $this->companyId, 'error' => $e->getMessage()]);
            throw $e;
        } catch (\Throwable $e) {
            if (GardeCoordonnees::sansReponse($e)) {
                throw $e;
            }
            Log::warning('EnrichirSiteOfficineJob failed', ['company_id' => $this->companyId, 'error' => $e->getMessage()]);
        } finally {
            // Après le téléphone, que le calcul lit aussi ; même quand la tâche va être rejouée, le site est écrit.
            if (in_array('domain-finder', $sources, true)) {
                RecalculCible::fiches([(int) $company->id], (string) $company->workspace_id);
            }
        }
        if ($aucunePage) {
            // Le marqueur de passage est posé à la mise en file : on le retire pour que la fiche soit reprise.
            $this->retirerPassage();
        }
        if ($sources !== []) {
            DB::update(
                "UPDATE companies SET metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('enrichissement_pharmacie_sources', ?::jsonb) WHERE id = ?",
                [json_encode($sources), $this->companyId],
            );
        }
    }

    private function retirerPassage(): void
    {
        DB::update("UPDATE companies SET metadata = COALESCE(metadata, '{}'::jsonb) - ? WHERE id = ?", [SelectionEnrichissement::CLE_PASSAGE, $this->companyId]);
    }

    /** @phpstan-impure les oppositions changent pendant un appel réseau */
    private function opposee(Company $company): bool
    {
        return GardeCoordonnees::ficheOpposee((string) $company->workspace_id, $company->siren, $company->email_generic);
    }

    /**
     * Premier numéro non opposé, en préférant ceux qui ne viennent pas d'une page de
     * mentions légales ; null si aucun, ou si l'officine est opposée (relue ici, juste avant l'écriture).
     *
     * @param  array{phones: list<string>, hors_mentions: list<string>}  $releve
     */
    private function choisirTelephone(Company $company, array $releve): ?string
    {
        $candidats = array_values(array_unique([...$releve['hors_mentions'], ...$releve['phones']]));

        return GardeCoordonnees::filtrer((string) $company->workspace_id, [], $candidats, $company->siren, $company->email_generic, (int) $company->id)['numeros'][0] ?? null;
    }
}
