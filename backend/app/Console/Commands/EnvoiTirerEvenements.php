<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\SequenceServeurPerdue;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Serveur\TirageEvenements;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tire les événements de chaque serveur d'envoi actif (ENV-L1-EVT). Inerte tant que ENVOI_REEL_ACTIF et ENVOI_K1_ACTIF ne
 * sont pas tous deux vrais ; n'envoie aucun message. `--reprendre`, après vérification humaine, vide le retard
 * puis relance un tirage arrêté ; en cas d'échec il reste arrêté.
 */
class EnvoiTirerEvenements extends Command
{
    protected $signature = 'envoi:tirer-evenements
        {workspace? : identifiant du workspace (tous les espaces si absent)}
        {--reprendre= : source dont le tirage arrêté est à relancer (workspace obligatoire ; ne lève pas « Tout arrêter »)}';

    protected $description = 'Tire les événements du serveur d’envoi (livrés, rebonds, reports)';

    /** Échecs continus avant alerte : bien avant les 72 h au-delà desquelles la passerelle refuse la suite. */
    private const PANNE_MINUTES = 60;

    /** Une alerte qui dure est rappelée à ce rythme. */
    private const RAPPEL_MINUTES = 60;

    public function handle(TirageEvenements $tirage, ClientServeurEnvoiHmac $client, ToutArreter $arret, DepotSocle $depot, Alerte $alerte): int
    {
        $ws = $this->argument('workspace') === null ? null : (string) $this->argument('workspace');
        $reprendre = $this->option('reprendre');
        if ($reprendre !== null && $ws === null) {
            $this->error('--reprendre exige le workspace.');

            return self::FAILURE;
        }
        if (config('envoi.reel_actif') !== true || config('envoi.k1_actif') !== true) {
            $this->info('Tirage éteint (ENVOI_REEL_ACTIF et ENVOI_K1_ACTIF).');

            return $reprendre !== null ? self::FAILURE : self::SUCCESS;
        }
        // Échec fermé : sans clé d'empreinte, rien n'est tiré (le curseur n'avance pas, rien n'est perdu).
        if (strlen((string) config('envoi.cle_empreinte_personnes')) < CoffreClesPersonnes::CLE_EMPREINTE_MIN) {
            $alerte->envoyer('Tirage des événements arrêté', 'ENVOI_CLE_EMPREINTE_PERSONNES absente ou trop courte.', 'envoi', 'critique');
            $this->error('ENVOI_CLE_EMPREINTE_PERSONNES absente ou trop courte : aucun tirage.');

            return self::FAILURE;
        }
        if ($reprendre !== null) {
            // L'état « arrêté » est relu SOUS le verrou : une reprise qui vient de finir n'est pas refaite.
            $code = TirageEvenements::sousVerrou((string) $ws, (string) $reprendre, fn (): int => $this->reprendre($tirage, (string) $ws, (string) $reprendre));
            if ($code === null) {
                $this->error('Une reprise de cette source est déjà en cours pour cet espace : rien n’a été fait. Attendre sa fin.');
            }

            return $code ?? self::FAILURE;
        }
        if (app(TemoinBase::class)->ferme() !== null) { // lu avant le rattrapage, un retour serait rangé sans son message d'origine, donc sans effet
            $this->warn('Tirage en attente : base restaurée ou jamais constatée (envoi:restauration-rattraper).');

            return self::SUCCESS;
        }
        $total = 0;
        $echecs = 0;
        foreach ($ws !== null ? [$ws] : $this->tousLesEspaces() as $espace) {
            foreach ($this->sources($espace) as $source) {
                try {
                    if (! $client->tirageArrete($espace, $source)) {
                        $total += $tirage->tirer($espace, $source);
                        $this->oublier('echec', $espace, $source);

                        continue;
                    }
                } catch (SequenceServeurPerdue $e) {
                    $this->perteDeSequence($client, $arret, $alerte, $espace, $source, $e);
                } catch (\Throwable $e) {
                    // Jamais le message de l'exception (il peut porter du SQL et des valeurs) : la classe seulement.
                    Log::error('[ENVOI] tirage des événements en échec.', ['workspace' => $espace, 'source' => $source, 'exception' => $e::class]);
                    $this->signalerPanne($alerte, $espace, $source, $e);
                }
                $echecs++;
                $this->tenirArret($client, $arret, $depot, $alerte, $espace, $source);
            }
        }
        $this->info($total . ' événement(s) nouveau(x).');

        return $echecs > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function perteDeSequence(ClientServeurEnvoiHmac $client, ToutArreter $arret, Alerte $alerte, string $ws, string $source, SequenceServeurPerdue $e): void
    {
        $alerte->envoyer('Événements du serveur d’envoi perdus : envois arrêtés (' . TirageEvenements::ou($ws, $source) . ')', "Motif : {$e->motif}.", 'envoi', 'critique');
        try {
            // Arrêter AVANT de bloquer le tirage : si l'arrêt échoue, le passage suivant le retente.
            $arret->armer($ws, 'envoi:tirer-evenements');
            $client->arreterTirage($ws, $source, $e->motif);
        } catch (\Throwable $x) {
            Log::error('[ENVOI] arrêt après perte de séquence en échec.', ['workspace' => $ws, 'source' => $source, 'exception' => $x::class]);
        }
    }

    /**
     * Tirage arrêté (époque, curseur ou séquence) = aucun retour lu : les envois de l'espace restent arrêtés eux aussi, et
     * l'alerte est rappelée. Rejoué à chaque passage : un armement manqué, ou levé avant la reprise du tirage, est refait.
     */
    private function tenirArret(ClientServeurEnvoiHmac $client, ToutArreter $arret, DepotSocle $depot, Alerte $alerte, string $ws, string $source): void
    {
        try {
            if (! $client->tirageArrete($ws, $source)) {
                return;
            }
            if ($this->rappelDu('arret', $ws, $source)) {
                $alerte->envoyer('Tirage des événements arrêté (' . TirageEvenements::ou($ws, $source) . ')', 'Aucun rebond n’est plus lu, les envois sont arrêtés. Vérifier le serveur, puis envoi:tirer-evenements <espace> --reprendre=<source>, puis envoi:reprendre.', 'envoi', 'critique');
            }
            if (! $depot->toutArreter($ws)) {
                $arret->armer($ws, 'envoi:tirer-evenements');
            }
        } catch (\Throwable $e) {
            Log::error('[ENVOI] arrêt des envois en échec (retenté au prochain passage).', ['workspace' => $ws, 'source' => $source, 'exception' => $e::class]);
        }
    }

    private function signalerPanne(Alerte $alerte, string $ws, string $source, \Throwable $e): void
    {
        $ou = TirageEvenements::ou($ws, $source);
        if ($e instanceof ServeurEnvoiRefuse && $e->estConfiguration()) { // n'attend pas : ne se répare pas tout seul
            if ($this->rappelDu('configuration', $ws, $source)) {
                $alerte->envoyer("Tirage des événements mal configuré ({$ou})", $e->getMessage(), 'envoi', 'critique');
            }

            return;
        }
        if ($this->minutesDEchec($ws, $source) >= self::PANNE_MINUTES && $this->rappelDu('panne', $ws, $source)) {
            $alerte->envoyer("Tirage des événements en panne ({$ou})", 'Aucun tirage réussi depuis plus d’une heure (serveur injoignable, certificat ou base ?). Au-delà de 72 h, les envois seront arrêtés.', 'envoi', 'critique');
        }
    }

    /** Minutes depuis le premier échec de la série en cours. Cache muet : la panne est tenue pour durable (alerter à tort plutôt que se taire). */
    private function minutesDEchec(string $ws, string $source): int
    {
        try {
            $cle = self::cle('echec', $ws, $source);
            Cache::add($cle, now()->getTimestamp(), now()->addDays(7));

            return intdiv(now()->getTimestamp() - (int) Cache::get($cle, now()->getTimestamp()), 60);
        } catch (\Throwable) {
            return self::PANNE_MINUTES;
        }
    }

    private function rappelDu(string $sujet, string $ws, string $source): bool
    {
        try {
            return Cache::add(self::cle($sujet, $ws, $source), 1, now()->addMinutes(self::RAPPEL_MINUTES));
        } catch (\Throwable) {
            return true;
        }
    }

    private function oublier(string $sujet, string $ws, string $source): void
    {
        try {
            Cache::forget(self::cle($sujet, $ws, $source));
        } catch (\Throwable) {
            // Au pire une alerte de trop.
        }
    }

    private static function cle(string $sujet, string $ws, string $source): string
    {
        return "envoi:tirage:{$sujet}:{$ws}:{$source}";
    }

    private function reprendre(TirageEvenements $tirage, string $ws, string $source): int
    {
        $arretee = fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->whereNotNull('tirage_bloque_le');
        if (! WorkspaceContext::run($ws, fn (): bool => $arretee()->exists())) {
            $this->info('Aucun tirage arrêté pour cette source.');

            return self::SUCCESS;
        }
        try {
            $bilan = $tirage->rattraper($ws, $source);
        } catch (\Throwable $e) {
            Log::error('[ENVOI] rattrapage des événements en échec.', ['workspace' => $ws, 'source' => $source, 'exception' => $e::class]);
            $this->error('Rattrapage incomplet, le tirage RESTE arrêté : ' . ($e instanceof ServeurEnvoiRefuse || $e instanceof SequenceServeurPerdue ? $e->getMessage() : $e::class));

            return self::FAILURE;
        }
        // Débloqué seulement ici, une fois TOUT le retard rangé : le passage suivant repart d'un curseur récent.
        WorkspaceContext::run($ws, fn (): int => $arretee()->update(['tirage_bloque_le' => null, 'tirage_bloque_motif' => null]));
        $this->oublier('echec', $ws, $source);
        $this->oublier('arret', $ws, $source);
        Log::warning('[ENVOI] tirage des événements relancé à la main.', ['workspace' => $ws, 'source' => $source] + $bilan);
        $this->info("Tirage relancé : {$bilan['nouveaux']} événement(s) rattrapé(s), {$bilan['perdus']} perdu(s). « Tout arrêter » reste à lever (envoi:reprendre).");

        return self::SUCCESS;
    }

    /** @return list<string> sources actives, tirage arrêté compris */
    private function sources(string $ws): array
    {
        return WorkspaceContext::run($ws, fn (): array => array_values(array_map('strval', DB::table('envoi_serveurs')
            ->where('workspace_id', $ws)->where('actif', true)->orderBy('source')->pluck('source')->all())));
    }

    /** @return list<string> */
    private function tousLesEspaces(): array
    {
        return WorkspaceContext::runWithoutScope(
            'envoi:tirer-evenements : parcourt tous les espaces (lecture des identifiants seulement)',
            fn (): array => array_values(array_map('strval', DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all())),
        );
    }
}
