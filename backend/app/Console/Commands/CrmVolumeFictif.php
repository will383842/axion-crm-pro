<?php

namespace App\Console\Commands;

use App\Crm\Volume\VerrousVolume;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * L8-11 — fiches FICTIVES pour l'essai de volume, en SQL `generate_series` par paquets.
 *
 * Fictif par construction : adresses `.invalid`, SIREN qui échouent à la clé de Luhn, aucun téléphone.
 * N'écrit que dans l'espace `volume-fictif`. Rejouable : ne génère que les fiches manquantes.
 * Hors périmètre de cette fiche (L8-11b) : lignes d'envoi et comptes.
 */
class CrmVolumeFictif extends Command
{
    protected $signature = 'crm:volume-fictif {--fiches=500000} {--espace=volume-fictif} {--paquet=50000}';

    protected $description = 'Génère des fiches fictives dans l\'espace volume-fictif (verrous anti-production)';

    private const ESPACE = 'volume-fictif';

    public function handle(): int
    {
        $fiches = max(1, (int) $this->option('fiches'));
        $paquet = max(1, (int) $this->option('paquet'));
        if ($this->option('espace') !== self::ESPACE) {
            $this->error('Seul l\'espace "' . self::ESPACE . '" est permis.');

            return self::FAILURE;
        }

        // Lectures SQL volontairement aveugles à `deleted_at` : une fiche à la corbeille compte quand même
        // (verrou « base réelle », reprise, unicité).
        $ws = DB::scalar('select id from workspaces where slug = ?', [self::ESPACE]);
        $horsEspace = (int) DB::scalar(
            'select count(*) from (select 1 from contacts where workspace_id is distinct from ?::uuid limit ?) t',
            [$ws, VerrousVolume::FICHES_HORS_ESPACE_MAX + 1],
        );
        $connexion = (string) config('database.default');
        $refus = VerrousVolume::refus(
            (string) config('app.env'),
            (bool) config('envoi.reel_actif'),
            (string) config("database.connections.{$connexion}.host"),
            getenv('VOLUME_FICTIF_AUTORISE') === false ? null : (string) getenv('VOLUME_FICTIF_AUTORISE'),
            $horsEspace,
        );
        if ($refus === [] && $ws !== null && DB::scalar(
            "select exists(select 1 from contacts where workspace_id = ?::uuid and (external_ref is null or external_ref not like 'volume-fictif:%'))",
            [$ws],
        )) {
            $refus[] = 'l\'espace contient des fiches non fictives.';
        }
        if ($refus !== []) {
            foreach ($refus as $r) {
                $this->error($r);
            }

            return self::FAILURE;
        }

        if ($ws === null) {
            $ws = DB::scalar('insert into workspaces (slug, name) values (?, ?) returning id', [self::ESPACE, 'Volume fictif']);
        }
        $ws = (string) $ws;
        DB::select("select set_config('app.current_workspace_id', ?, false)", [$ws]);

        $societes = (int) ceil($fiches / 4);
        try {
            $this->plage($ws, 'societes', $societes, $paquet);
            $this->plage($ws, 'contacts', $fiches, $paquet);
        } finally {
            DB::select("select set_config('app.current_workspace_id', '', false)");
        }
        $this->info("Espace volume-fictif : {$fiches} fiches.");

        return self::SUCCESS;
    }

    private function plage(string $ws, string $type, int $cible, int $paquet): void
    {
        $table = $type === 'societes' ? 'companies' : 'contacts';
        $existant = (int) DB::scalar("select count(*) from {$table} where workspace_id = ?::uuid", [$ws]);
        for ($debut = $existant + 1; $debut <= $cible; $debut += $paquet) {
            $fin = min($debut + $paquet - 1, $cible);
            $type === 'societes' ? $this->societes($ws, $debut, $fin) : $this->contacts($ws, $debut, $fin, $cible);
        }
    }

    private function societes(string $ws, int $a, int $b): void
    {
        // Luhn : somme du SIREN terminé par 0, puis chiffre final VOLONTAIREMENT faux (valide + 1).
        DB::statement(<<<'SQL'
            insert into companies (workspace_id, siren, denomination, external_ref)
            select ?::uuid, s.p || ((((10 - l.somme % 10) % 10) + 1) % 10)::text, 'Société fictive ' || s.n, 'volume-fictif:co:' || s.n
            from (select n, lpad(n::text, 8, '0') as p from generate_series(?::bigint, ?::bigint) n) s
            cross join lateral (
                select sum(case when (9 - k) % 2 = 1 then (d * 2) - case when d * 2 > 9 then 9 else 0 end else d end) as somme
                from (select k, substr(s.p || '0', k, 1)::int as d from generate_series(1, 9) k) c
            ) l
            SQL, [$ws, $a, $b]);
    }

    private function contacts(string $ws, int $a, int $b, int $fiches): void
    {
        $societes = (int) ceil($fiches / 4);
        // Un paquet = une transaction : contacts, activités et événements entrent ensemble ou pas du tout
        // (la reprise se base sur le nombre de contacts).
        DB::transaction(function () use ($ws, $a, $b, $societes): void {
            $this->ecrirePaquet($ws, $a, $b, $societes);
        });
    }

    private function ecrirePaquet(string $ws, int $a, int $b, int $societes): void
    {
        DB::statement(<<<'SQL'
            insert into contacts (workspace_id, company_id, last_name, email, email_status, external_ref)
            select ?::uuid, co.id, 'Fiche ' || g.n, 'c' || g.n || '@volume.invalid', 'unknown', 'volume-fictif:ct:' || g.n
            from generate_series(?::bigint, ?::bigint) g(n)
            join companies co on co.workspace_id = ?::uuid and co.external_ref = 'volume-fictif:co:' || (((g.n - 1) % ?) + 1)
            SQL, [$ws, $a, $b, $ws, $societes]);
        DB::statement(<<<'SQL'
            insert into activities (workspace_id, contact_id, type, content)
            select c.workspace_id, c.id, 'note', 'Activité fictive ' || k
            from contacts c cross join generate_series(1, 4) k
            where c.workspace_id = ?::uuid and c.external_ref in (select 'volume-fictif:ct:' || n from generate_series(?::bigint, ?::bigint) n)
            SQL, [$ws, $a, $b]);
        DB::statement(<<<'SQL'
            insert into business_events (workspace_id, action, resource_type, resource_id, context)
            select ?::uuid, 'volume.fictif', 'contact', n::text, '{}'::jsonb from generate_series(?::bigint, ?::bigint) n
            SQL, [$ws, $a, $b]);
    }
}
