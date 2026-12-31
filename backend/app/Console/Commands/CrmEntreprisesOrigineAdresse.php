<?php

namespace App\Console\Commands;

use App\Crm\Emails\VerificationEmail;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\PreuveOrigineAdresse;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Note l'origine « site de l'entreprise » des adresses générales dont la preuve a été gardée à la lecture des mentions légales
 * (règle : `PreuveOrigineAdresse`, toutes les conditions). À BLANC PAR DÉFAUT : compte ce qu'elle poserait. N'écrit qu'avec
 * `--ecrire` ET `--confirmation=OUI`. Sans réseau, par paquets ; seuls l'origine et sa trace (sans l'adresse en clair) sont posées,
 * aucune personne n'est touchée, la date de mise à jour des fiches est gardée. Rejouable sans effet. La sortie : des nombres.
 */
class CrmEntreprisesOrigineAdresse extends Command
{
    protected $signature = 'crm:entreprises:origine-adresse
                            {--ecrire : Poser les origines (sinon à blanc)}
                            {--confirmation= : « OUI » est exigé avec --ecrire}
                            {--paquet=500 : Fiches par paquet et par transaction (1 à 2000)}';

    protected $description = 'Note l’origine « site de l’entreprise » des adresses générales dont la preuve est gardée. À blanc par défaut.';

    public function handle(): int
    {
        $ecrire = (bool) $this->option('ecrire');
        if ($ecrire && $this->option('confirmation') !== 'OUI') {
            $this->error('Écriture : ajoutez --confirmation=OUI.');

            return self::FAILURE;
        }
        $paquet = (string) $this->option('paquet');
        if (preg_match('/^[1-9][0-9]{0,3}$/D', $paquet) !== 1 || (int) $paquet > 2000) {
            $this->error('Paquet : de 1 à 2000.');

            return self::FAILURE;
        }
        $espace = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }
        $n = ['sans_origine' => 0, 'preuve' => 0, 'site' => 0, 'a_poser' => 0, 'posees' => 0];
        try {
            WorkspaceContext::run((string) $espace, function () use ($espace, $ecrire, $paquet, &$n): void {
                $apres = 0;
                do {
                    $ids = $this->suivantes((string) $espace, $apres, (int) $paquet);
                    if ($ids === []) {
                        return;
                    }
                    $apres = $ids[count($ids) - 1];
                    $ecrire ? DB::transaction(function () use ($espace, $ids, &$n): void {
                        DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
                        $this->traiter((string) $espace, $ids, true, $n);
                    }) : $this->traiter((string) $espace, $ids, false, $n);
                } while (count($ids) === (int) $paquet);
            });
        } catch (Throwable $e) {
            report($e);
            $this->error('Passage interrompu : relancez-le, ce qui est posé reste.');

            return self::FAILURE;
        }
        foreach (['sans_origine' => 'adresses générales sans origine connue', 'preuve' => 'avec preuve gardée', 'site' => 'avec preuve gardée et site prouvé',
            'a_poser' => 'origine à poser', 'posees' => 'origines posées'] as $cle => $libelle) {
            $this->line("| {$libelle} | {$n[$cle]} |");
        }

        return self::SUCCESS;
    }

    /** @return list<int> les fiches suivantes à adresse générale sans origine que l'on sache dire */
    private function suivantes(string $ws, int $apres, int $limite): array
    {
        return array_values(array_map(static fn (\stdClass $l): int => (int) $l->id, DB::select(
            "SELECT id FROM companies WHERE workspace_id = ? AND deleted_at IS NULL AND id > ? AND btrim(COALESCE(email_generic, '')::text) <> ''
                AND COALESCE(field_origins ->> 'email_generic', '') NOT IN (?, ?) ORDER BY id LIMIT ?",
            [$ws, $apres, ...self::originesConnues(), $limite],
        )));
    }

    /** @return array{string, string} */
    private static function originesConnues(): array
    {
        return [EmailSiteVerifie::ORIGINE, Propositions::ORIGINE_ANNUAIRE];
    }

    /**
     * @param  list<int>  $ids
     * @param  array{sans_origine: int, preuve: int, site: int, a_poser: int, posees: int}  $n  modifié en place
     */
    private function traiter(string $ws, array $ids, bool $ecrire, array &$n): void
    {
        foreach (PreuveOrigineAdresse::lire($ws, $ids) as $id => $p) {
            $n['sans_origine']++;
            $n['preuve'] += $p['preuve'] ? 1 : 0;
            $n['site'] += $p['preuve'] && $p['site_prouve'] ? 1 : 0;
            if (! $p['admissible']) {
                continue;
            }
            $n['a_poser']++;
            if ($ecrire) {
                $n['posees'] += $this->poser($ws, $id, $p);
            }
        }
    }

    /**
     * L'origine et sa preuve, seulement si la fiche est toujours vivante, au même site, à la même adresse et sans origine dite.
     *
     * @param  array{email: string, site: string, lue_le: ?string, preuve_site: ?string, preuve_le: ?string}  $p
     */
    private function poser(string $ws, int $id, array $p): int
    {
        $trace = ['url' => PreuveOrigineAdresse::PAGE_NON_NOTEE, 'site' => $p['site'], 'le' => $p['lue_le'], 'type' => EmailSiteVerifie::GENERIQUE,
            'preuve_site' => $p['preuve_site'], 'preuve_le' => $p['preuve_le'], 'mode' => PreuveOrigineAdresse::MODE_ANTERIEUR,
            'v' => EmailSiteVerifie::VERSION, 'empreinte' => VerificationEmail::empreinte($p['email'])];

        return DB::update(
            "UPDATE companies
                SET field_origins = COALESCE(field_origins, '{}'::jsonb) || jsonb_build_object('email_generic', ?::text),
                    signals = COALESCE(signals, '{}'::jsonb) || jsonb_build_object(?::text, ?::jsonb)
              WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL AND website = ? AND lower(btrim(email_generic::text)) = ?
                AND COALESCE(field_origins ->> 'email_generic', '') IN ('', 'collected')",
            [EmailSiteVerifie::ORIGINE, EmailSiteVerifie::CLE_SIGNAL, json_encode($trace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $id, $ws, $p['site'], $p['email']],
        );
    }
}
