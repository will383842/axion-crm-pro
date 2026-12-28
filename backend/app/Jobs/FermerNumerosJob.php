<?php

namespace App\Jobs;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Exceptions\ErreurDeLaBase;
use App\Jobs\Concerns\RunsInWorkspace;
use App\Services\Rgpd\GdprErasureService;
use App\Socle\Alertes\Alerte;
use App\Support\CodeErreurSql;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Opposition générale reçue du site : ferme les numéros de la personne et met de côté ses transmissions en attente ({@see GdprErasureService::opposerDepuisLeSite()}).
 *
 * L'adresse, elle, est déjà opposée, validée seule avant cette tâche. À part, parce que la recherche par numéro relit les fiches de l'espace (l'index ne sert
 * pas sous l'isolation par espace) : plusieurs secondes, et le site n'attend que dix. Rejouable. La charge porte l'adresse : elle est chiffrée.
 */
class FermerNumerosJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace;

    public int $tries = 4;

    public int $timeout = 540;

    public function __construct(public readonly string $email) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 300, 1800];
    }

    public function handle(GdprErasureService $oppositions): void
    {
        EmpreinteTelephone::exigerCle(); // absente, rien ne s'inscrirait : la tâche échoue, et se verra
        try {
            $this->inWorkspace($this->espaceDuJob(), fn () => $oppositions->opposerDepuisLeSite($this->email));
        } catch (QueryException $e) { // son message cite l'adresse, et `failed_jobs` le garderait
            throw new ErreurDeLaBase('Opposition du site : numéros non fermés (' . $e::class . ').', CodeErreurSql::de($e));
        }
    }

    /** Dernier essai perdu : l'alerte va au journal, à la cloche et au courriel. La tâche reste dans `failed_jobs`, à relancer. */
    public function failed(?Throwable $erreur): void
    {
        app(Alerte::class)->envoyer(
            'Opposition du site : numéros de téléphone non fermés',
            'L’adresse de la personne est bien opposée, mais ses numéros n’ont pas pu être fermés. Il faut relancer la tâche en échec.',
            contexte: ['workspace_id' => $this->espaceDuJob(), 'empreinte' => substr(hash('sha256', $this->email), 0, 12), 'exception' => $erreur === null ? null : $erreur::class],
        );
    }
}
