<?php

namespace App\Envoi\Dns;

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\RappelAttente;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Contrôle DNS quotidien de tous les domaines d'envoi. Lit le DNS, écrit des ajouts, n'envoie rien. */
final class ControleDnsCommande extends Command
{
    public const SIGNATURE_PLANIFIEE = 'envoi:controle-dns';

    protected $signature = self::SIGNATURE_PLANIFIEE;

    protected $description = 'Envoi : contrôle quotidien de cohérence DNS des domaines d\'envoi';

    public function handle(): int
    {
        $dns = app()->bound(ResolveurDns::class) ? app(ResolveurDns::class) : new ResolveurDnsSysteme;
        $controle = new ControleQuotidien($dns, new DepotControlesDnsDb, new DepotSocleDb, fn () => now()->toDateTimeImmutable(), new DepotParametresDns);
        /** @var array<string, array<string, string>> $config */
        $config = (array) config('envoi.dns.domaines', []);

        $lot = new ControleDnsLot(
            $controle,
            $config,
            fn () => DB::table('workspaces')->whereNull('deleted_at')->pluck('id'),
            fn (string $ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->pluck('nom')->all()),
            function (string $m, ?string $ws = null, ?string $domaine = null): void {
                $this->warn($m);
                if ($ws !== null && $domaine !== null && RappelAttente::envoiEteint() && RappelAttente::jamaisMisEnService($ws, $domaine)) {
                    RappelAttente::avertir('dns', 'envoi:controle-dns : domaine jamais mis en service et envoi réel éteint : non contrôlé, pas prêt. À sa mise en service, l’ajouter à ENVOI_DNS_DOMAINES (docs/envoi/JOUR-J.md, J-21).');
                } elseif (str_starts_with($m, 'ALERTE')) {
                    Log::alert('envoi:controle-dns : ' . $m);
                }
            },
            fn (string $m) => $this->line($m),
            app(NomsAnnonces::class)->appliquer(...),
        );

        return $lot->executer() > 0 ? self::FAILURE : self::SUCCESS;
    }
}
