<?php

namespace App\Console\Commands;

use App\Crm\Emails\VerificationEmail;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\PreuveOrigineAdresse;
use App\Crm\Sites\SiteFiable;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Note l'origine « site de l'entreprise » des adresses générales dont la preuve a été gardée à la lecture des mentions légales
 * (règle : `PreuveOrigineAdresse`, toutes les conditions). À BLANC PAR DÉFAUT : compte ce qu'elle poserait. N'écrit qu'avec
 * `--ecrire` ET `--confirmation=OUI`. Sans réseau, par paquets ; seuls l'origine et sa trace (sans l'adresse en clair) sont posées,
 * aucune personne n'est touchée, la date de mise à jour des fiches est gardée. Rejouable sans effet. La sortie : des nombres.
 *
 * `--defaire` (à blanc lui aussi) retire ce que ces passages ont posé, et rien d'autre : la trace garde ce qu'elle a remplacé (`avant`).
 * Une origine écrite depuis par la console ou par un collecteur reste.
 */
class CrmEntreprisesOrigineAdresse extends Command
{
    protected $signature = 'crm:entreprises:origine-adresse
                            {--ecrire : Écrire (sinon à blanc)}
                            {--defaire : Retirer les origines posées par cette commande, au lieu d’en poser}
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
        $defaire = (bool) $this->option('defaire');
        $n = ['sans_origine' => 0, 'preuve' => 0, 'site' => 0, 'a_poser' => 0, 'posees' => 0, 'traces' => 0, 'a_retirer' => 0, 'retirees' => 0];
        try {
            WorkspaceContext::run((string) $espace, function () use ($espace, $ecrire, $defaire, $paquet, &$n): void {
                $apres = 0;
                do {
                    $ids = $defaire ? $this->marquees((string) $espace, $apres, (int) $paquet) : $this->suivantes((string) $espace, $apres, (int) $paquet);
                    if ($ids === []) {
                        return;
                    }
                    $apres = $ids[count($ids) - 1];
                    $passer = function () use ($espace, $ids, $ecrire, $defaire, &$n): void {
                        $defaire ? $this->defaire((string) $espace, $ids, $ecrire, $n) : $this->traiter((string) $espace, $ids, $ecrire, $n);
                    };
                    $ecrire ? DB::transaction(function () use ($passer): void {
                        DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
                        $passer();
                    }) : $passer();
                } while (count($ids) === (int) $paquet);
            });
        } catch (Throwable $e) {
            report($e);
            $this->error('Passage interrompu : relancez-le, ce qui est fait reste.');

            return self::FAILURE;
        }
        $libelles = $defaire
            ? ['traces' => 'origines posées par ce passage', 'a_retirer' => 'origine à retirer', 'retirees' => 'origines retirées']
            : ['sans_origine' => 'adresses générales sans origine connue', 'preuve' => 'avec preuve gardée', 'site' => 'avec preuve gardée et site prouvé',
                'a_poser' => 'origine à poser', 'posees' => 'origines posées'];
        foreach ($libelles as $cle => $libelle) {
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

    /**
     * Corbeille COMPRISE, exprès : une fiche restaurée garderait sinon l'origine que l'on retire.
     *
     * @return list<int> les fiches suivantes qui portent la trace de cette commande
     */
    private function marquees(string $ws, int $apres, int $limite): array
    {
        return array_values(array_map(static fn (\stdClass $l): int => (int) $l->id, DB::select(
            'SELECT id FROM companies WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND id > ? AND signals -> ?::text ->> \'mode\' = ? ORDER BY id LIMIT ?',
            [$ws, $apres, EmailSiteVerifie::CLE_SIGNAL, PreuveOrigineAdresse::MODE_ANTERIEUR, $limite],
        )));
    }

    /** @return array{string, string} */
    private static function originesConnues(): array
    {
        return [EmailSiteVerifie::ORIGINE, Propositions::ORIGINE_ANNUAIRE];
    }

    /**
     * @param  list<int>  $ids
     * @param  array{sans_origine: int, preuve: int, site: int, a_poser: int, posees: int, traces: int, a_retirer: int, retirees: int}  $n  modifié en place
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
     * Retire la trace de cette commande et rend celle qu'elle avait remplacée. L'origine « site » part avec elle, même si l'adresse a changé
     * depuis (elle ne vaut pas pour la nouvelle), sauf si la nouvelle a été notée à sa propre lecture. Toute autre origine reste.
     *
     * @param  list<int>  $ids
     * @param  array{sans_origine: int, preuve: int, site: int, a_poser: int, posees: int, traces: int, a_retirer: int, retirees: int}  $n  modifié en place
     */
    private function defaire(string $ws, array $ids, bool $ecrire, array &$n): void
    {
        foreach (DB::select(
            'SELECT id, email_generic::text AS email, signals::text AS signals, field_origins ->> \'email_generic\' AS origine FROM companies
              WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND id = ANY(?::bigint[]) ORDER BY id' . ($ecrire ? ' FOR UPDATE' : ''),
            [$ws, '{' . implode(',', $ids) . '}'],
        ) as $f) {
            $signals = (array) json_decode((string) $f->signals, true);
            $trace = $signals[EmailSiteVerifie::CLE_SIGNAL] ?? null;
            if (! is_array($trace) || ($trace['mode'] ?? null) !== PreuveOrigineAdresse::MODE_ANTERIEUR) {
                continue;
            }
            $n['traces']++;
            $email = (string) $f->email;
            $laMeme = ($trace['empreinte'] ?? null) === VerificationEmail::empreinte($email);
            $retirer = $f->origine === EmailSiteVerifie::ORIGINE && ($laMeme || ! PreuveOrigineAdresse::noteeALaLecture($signals, $email));
            $n['a_retirer'] += $retirer ? 1 : 0;
            if (! $ecrire) {
                continue;
            }
            $avant = is_array($trace['avant'] ?? null) ? $trace['avant'] : [];
            $origine = $laMeme && is_string($avant['origine'] ?? null) ? json_encode(['email_generic' => $avant['origine']], JSON_THROW_ON_ERROR) : '{}';
            $rendue = is_array($avant['trace'] ?? null) ? json_encode([EmailSiteVerifie::CLE_SIGNAL => $avant['trace']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : '{}';
            DB::update(
                "UPDATE companies SET signals = (signals - ?::text) || ?::jsonb,
                        field_origins = CASE WHEN ?::boolean THEN (field_origins - 'email_generic') || ?::jsonb ELSE field_origins END
                  WHERE id = ? AND workspace_id = ?",
                [EmailSiteVerifie::CLE_SIGNAL, $rendue, $retirer ? 'true' : 'false', $origine, (int) $f->id, $ws],
            );
            $n['retirees'] += $retirer ? 1 : 0;
        }
    }

    /**
     * L'origine et sa preuve, seulement si la fiche est toujours vivante, au même site (même preuve), à la même adresse et sans origine dite.
     * `avant` garde ce que l'écriture remplace, pour `--defaire`.
     *
     * @param  array{email: string, site: string, marqueur: ?string, lue_le: ?string, preuve_site: ?string, preuve_le: ?string}  $p
     */
    private function poser(string $ws, int $id, array $p): int
    {
        $trace = ['url' => PreuveOrigineAdresse::PAGE_NON_NOTEE, 'site' => LecturePageAccueil::origine((string) LecturePageAccueil::cible($p['site'])), 'le' => $p['lue_le'], 'type' => EmailSiteVerifie::GENERIQUE,
            'preuve_site' => $p['preuve_site'], 'preuve_le' => $p['preuve_le'], 'mode' => PreuveOrigineAdresse::MODE_ANTERIEUR,
            'v' => EmailSiteVerifie::VERSION, 'empreinte' => VerificationEmail::empreinte($p['email'])];

        return DB::update(
            "UPDATE companies
                SET field_origins = COALESCE(field_origins, '{}'::jsonb) || jsonb_build_object('email_generic', ?::text),
                    signals = COALESCE(signals, '{}'::jsonb) || jsonb_build_object(?::text, ?::jsonb || jsonb_build_object('avant', jsonb_build_object(
                        'origine', field_origins -> 'email_generic',
                        'trace', CASE WHEN signals -> ?::text ->> 'mode' = ? THEN signals -> ?::text #> '{avant,trace}' ELSE signals -> ?::text END)))
              WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL AND website = ? AND metadata -> ?::text = ?::jsonb AND lower(btrim(email_generic::text)) = ?
                AND COALESCE(field_origins ->> 'email_generic', '') IN ('', 'collected')",
            [EmailSiteVerifie::ORIGINE, EmailSiteVerifie::CLE_SIGNAL, json_encode($trace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                EmailSiteVerifie::CLE_SIGNAL, PreuveOrigineAdresse::MODE_ANTERIEUR, EmailSiteVerifie::CLE_SIGNAL, EmailSiteVerifie::CLE_SIGNAL,
                $id, $ws, $p['site'], SiteFiable::CLE, $p['marqueur'], $p['email']],
        );
    }
}
