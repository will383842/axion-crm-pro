<?php

namespace App\Console\Commands;

use App\Crm\Outbound\ApporteursConnus;
use App\Crm\Outbound\ConsentOutboundRecorder;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Outbound\RattrapageTransmissions;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * Rattrapage (« réconciliation ») des oppositions nées au CRM qui n'ont pas de ligne d'outbox.
 *
 * STOP-T4-CRM, décision D2 : cette commande est LIVRÉE mais NI planifiée NI lancée. Par défaut elle COMPTE
 * seulement et n'écrit rien. `--depuis` est OBLIGATOIRE (aucun défaut : envoyer l'historique est une décision
 * écrite du fondateur). `--appliquer` met en file, par lots (`--limit`), via {@see OppositionSortante}
 * (liste blanche de sources : une opposition venue du site n'est jamais rattrapée).
 *
 * Les sources `gdpr_erasure` et `gdpr_art21_console` existaient AVANT la source `gdpr_erasure_demande_site` : une
 * opposition antérieure peut donc venir d'une demande du site, traitée en console. Une telle ligne n'est reprise
 * QUE si l'on PROUVE qu'une demande RGPD d'erasure/opposition de même empreinte existe et qu'AUCUNE demande de
 * même empreinte n'a `metadata.origin = site-sync-gdpr`. Sinon (preuve impossible, demande introuvable ou
 * invisible) elle est exclue et comptée à part (`exclues_origine_douteuse`).
 *
 * Portée `reseau` (V2-26) : ses propres lignes, plus les oppositions GÉNÉRALES d'un apporteur connu qui n'a pas de ligne `reseau`.
 * S'il en a une, c'est elle qui fait foi (venue du site : rien ne part). Une opposition générale se lit dans la trace du GESTE
 * (demande RGPD traitée en console, registre d'opposition), pas seulement dans `opt_out` : si l'adresse y était déjà, le geste n'y a
 * rien ajouté ({@see self::generalesSansReseau()}).
 *
 * MC-08 : les transmissions d'apporteur des personnes opposées ({@see RattrapageTransmissions}), si leur réglage est ouvert.
 *
 * Aucune suppression, aucune modification d'une ligne existante : on ne fait qu'ajouter des lignes d'outbox.
 * Rien ne sort tant que `CRM_OUTBOUND_ENABLED` est faux.
 */
class CrmOutboundRattraper extends Command
{
    protected $signature = 'crm:outbound-rattraper
        {--depuis= : Date (AAAA-MM-JJ) à partir de laquelle compter les oppositions — OBLIGATOIRE}
        {--appliquer : Met réellement en file (sinon : compte seulement)}
        {--inclure-abandonnes : Reprend aussi les événements abandonnés (gave_up) hors refus 422}
        {--limit=500 : Nombre maximal d\'événements mis en file par passage (avec --appliquer)}';

    protected $description = 'Compte (ou rattrape avec --appliquer) les oppositions CRM sans événement sortant. Non planifiée.';

    /** Sources antérieures à `gdpr_erasure_demande_site` : l'origine doit être prouvée par la demande liée. */
    private const SOURCES_A_PROUVER = ['gdpr_erasure', 'gdpr_art21_console'];

    /**
     * Empreintes des demandes RGPD d'effacement/opposition, par origine.
     *
     * `console` : demande SANS `origin = site-sync-gdpr` ; `site` : demande avec cette origine (toutes natures de
     * demande : au moindre doute on exclut). `rgpd_requests` a une RLS forcée : lecture espace par espace. Une
     * demande sans espace ou invisible n'est pas vue, donc la ligne reste exclue (prudence).
     *
     * `traitees` : demandes de la console EXÉCUTÉES (oppositions générales nées au CRM), par empreinte puis par source : la date
     * du geste le plus RÉCENT, tous espaces réunis (sinon une vieille demande, lue après, ferait passer la nouvelle avant `--depuis`).
     * Une date par source : une opposition traitée après un effacement, ou au même instant, ne doit pas le masquer. De la plus
     * ancienne à la plus récente ; à égalité, l'effacement en dernier.
     *
     * @return array{console: array<string, true>, site: array<string, true>, traitees: array<string, array<string, string>>}
     */
    private function originesDesDemandes(): array
    {
        $r = ['console' => [], 'site' => [], 'traitees' => []];
        // `deleted_at` est nommé : lecture CONSCIENTE. Les espaces à la corbeille sont inclus exprès, leurs demandes
        // RGPD (dont celles venues du site) existent toujours et doivent compter dans la preuve d'origine.
        foreach (DB::table('workspaces')->get(['id', 'deleted_at']) as $espaceLigne) {
            $espace = $espaceLigne->id;
            $lignes = WorkspaceContext::run((string) $espace, static fn () => DB::table('rgpd_requests')
                ->where('workspace_id', (string) $espace)
                ->whereNotNull('subject_email')
                ->orderBy('processed_at')
                ->get(['type', 'subject_email', 'status', 'processed_at', DB::raw("metadata->>'origin' as origine")])
                ->all());
            foreach ($lignes as $d) {
                $hash = ConsentOutboundRecorder::hashEmail((string) $d->subject_email);
                if ($d->origine === 'site-sync-gdpr') {
                    $r['site'][$hash] = true;
                } elseif (in_array($d->type, ['erasure', 'opposition'], true)) {
                    $r['console'][$hash] = true;
                    $source = $d->type === 'erasure' ? 'gdpr_erasure' : 'gdpr_art21_console';
                    if ($d->status === 'done' && $d->processed_at !== null
                        && (! isset($r['traitees'][$hash][$source]) || Carbon::parse((string) $d->processed_at)->gte(Carbon::parse($r['traitees'][$hash][$source])))) {
                        $r['traitees'][$hash][$source] = (string) $d->processed_at;
                    }
                }
            }
        }
        foreach ($r['traitees'] as $hash => $dates) {
            ksort($dates); // « gdpr_erasure » après « gdpr_art21_console » ; le tri suivant garde cet ordre à égalité
            uasort($dates, static fn (string $a, string $b): int => Carbon::parse($a) <=> Carbon::parse($b));
            $r['traitees'][$hash] = $dates;
        }

        return $r;
    }

    /**
     * Oppositions générales d'apporteurs connus restées sans ligne `reseau` : une par adresse, la plus récente trace. Les lignes
     * `opt_out` de {@see self::SOURCES_A_PROUVER} sans demande traitée gardent la règle de preuve commune.
     *
     * @param  array{console: array<string, true>, site: array<string, true>, traitees: array<string, array<string, string>>}  $demandes
     * @return iterable<stdClass>
     */
    private function generalesSansReseau(Carbon $depuis, array $demandes): iterable
    {
        foreach (array_chunk(ApporteursConnus::empreintes(), 500) as $lot) {
            $dejaReseau = DB::table('opt_out')->where('scope', 'reseau')->whereIn('email_hash', $lot)->pluck('email_hash')->all();
            $lot = array_values(array_diff($lot, $dejaReseau));
            $traces = [];
            $noter = static function (string $empreinte, string $source, string $le) use (&$traces, $depuis): void {
                if (Carbon::parse($le)->gte($depuis)) {
                    $traces[$empreinte] = $source;
                }
            };
            foreach (DB::table('opt_out')->whereIn('scope', ['business', 'vivier'])->whereIn('source', OppositionSortante::SOURCES_GENERALES)->whereIn('email_hash', $lot)->orderBy('created_at')->orderBy('id')->get(['email_hash', 'source', 'created_at']) as $l) {
                $prouvee = isset($demandes['console'][$l->email_hash]) && ! isset($demandes['site'][$l->email_hash]);
                if ($prouvee || ! in_array($l->source, self::SOURCES_A_PROUVER, true)) {
                    $noter((string) $l->email_hash, (string) $l->source, (string) $l->created_at);
                }
            }
            // `deleted_at` nommé : un espace à la corbeille garde son registre, comme ses demandes RGPD.
            foreach (DB::table('workspaces')->get(['id', 'deleted_at']) as $espace) {
                $registre = WorkspaceContext::run((string) $espace->id, static fn () => DB::table('envoi_oppositions_registre')->where('workspace_id', (string) $espace->id)
                    ->where('portee', 'adresse')->whereIn('empreinte', $lot)->get(['empreinte', 'cree_le'])->all());
                foreach ($registre as $l) {
                    $noter(trim((string) $l->empreinte), 'registre_manuel', (string) $l->cree_le);
                }
            }
            foreach (array_intersect_key($demandes['traitees'], array_flip($lot)) as $empreinte => $dates) {
                foreach ($dates as $source => $le) {
                    $noter((string) $empreinte, $source, $le);
                }
            }
            foreach ($traces as $empreinte => $source) {
                yield (object) ['scope' => 'reseau', 'email_hash' => (string) $empreinte, 'source' => $source, 'generale' => true];
            }
        }
    }

    public function handle(OppositionSortante $sortante): int
    {
        try {
            return $this->rattraper($sortante);
        } catch (Throwable $e) {
            // Toute requête hors du try par ligne (curseur, lecture des événements, origines des demandes) : une QueryException
            // contient le SQL et les valeurs liées (adresses chiffrées, empreintes). Jamais relancée brute ; le reste est conservé.
            throw OppositionSortante::porteUneRequete($e) ? OppositionSortante::exceptionSansFuite($e, '') : $e;
        }
    }

    private function rattraper(OppositionSortante $sortante): int
    {
        $depuisBrut = $this->option('depuis');
        if (! is_string($depuisBrut) || trim($depuisBrut) === '') {
            $this->error('--depuis est obligatoire (ex. --depuis=2026-11-14) : aucun défaut, envoyer l\'historique est une décision écrite.');

            return self::FAILURE;
        }
        try {
            $depuis = Carbon::parse($depuisBrut)->startOfDay();
        } catch (Throwable) {
            $this->error('--depuis : date illisible.');

            return self::FAILURE;
        }

        $appliquer = (bool) $this->option('appliquer');
        $inclureAbandonnes = (bool) $this->option('inclure-abandonnes');
        $limite = max(1, (int) $this->option('limit'));

        $bilan = ['a_rattraper' => 0, 'rattrapes' => 0, 'ignores_site' => 0, 'ignores_deja_en_file' => 0, 'ignores_abandonnes' => 0, 'exclues_origine_douteuse' => 0, 'erreurs' => 0];
        $demandes = null; // chargé une seule fois, et seulement si une source ambiguë est rencontrée

        // Une ligne par (portée, empreinte) : la plus ancienne, dont la source dit qui a posé l'opposition.
        $premieres = 'select distinct on (scope, email_hash) scope, email_hash, source, created_at from opt_out '
            . "where email_hash is not null and scope in ('business', 'vivier', 'reseau') order by scope, email_hash, created_at, id";
        $lignes = DB::table(DB::raw("({$premieres}) o"))
            ->where('created_at', '>=', $depuis)
            ->orderBy('created_at')
            ->orderBy('email_hash')
            ->select(['scope', 'email_hash', 'source']);

        $toutes = function () use ($lignes, $depuis, &$demandes): iterable {
            yield from $lignes->cursor();
            if (ApporteursConnus::empreintes() !== []) {
                yield from $this->generalesSansReseau($depuis, $demandes ??= $this->originesDesDemandes());
            }
        };
        foreach ($toutes() as $l) {
            if (! OppositionSortante::sourceEstCrm((string) $l->source)) {
                $bilan['ignores_site']++;

                continue;
            }

            // Une ligne `reseau` de ces sources n'est écrite que par un geste CRM, ou sort de generalesSansReseau() : déjà prouvée.
            if ($l->scope !== 'reseau' && in_array((string) $l->source, self::SOURCES_A_PROUVER, true)) {
                $demandes ??= $this->originesDesDemandes();
                if (! isset($demandes['console'][$l->email_hash]) || isset($demandes['site'][$l->email_hash])) {
                    $bilan['exclues_origine_douteuse']++;

                    continue;
                }
            }

            $etat = OppositionSortante::etatSignalement((string) $l->email_hash, (string) $l->scope);
            if ($etat === 'fini') {
                $bilan['ignores_deja_en_file']++;

                continue;
            }
            // Un refus 422 du site est définitif : jamais repris.
            if ($etat === 'refuse' || ($etat === 'abandonne' && ! $inclureAbandonnes)) {
                $bilan['ignores_abandonnes']++;

                continue;
            }

            if ($appliquer && $bilan['rattrapes'] >= $limite) {
                break; // avant le compteur : a_rattraper ne dépasse pas la limite du lot
            }
            $bilan['a_rattraper']++;
            if (! $appliquer) {
                continue;
            }
            try {
                $emis = isset($l->generale)
                    ? $sortante->etendreAuReseau((string) $l->email_hash, (string) $l->source, 'rattrapage', 'rattrapage', $inclureAbandonnes)
                    : $sortante->signaler((string) $l->email_hash, (string) $l->scope, 'rattrapage', 'rattrapage', $inclureAbandonnes);
                if ($emis !== null) {
                    $bilan['rattrapes']++;
                }
            } catch (Throwable $e) {
                $bilan['erreurs']++;
                // Jamais une QueryException brute : SQL et valeurs liées (empreinte complète) dans le message.
                report(OppositionSortante::porteUneRequete($e) ? OppositionSortante::exceptionSansFuite($e, (string) $l->email_hash) : $e);
            }
        }

        $this->info($appliquer ? 'Rattrapage appliqué (par lot).' : '[COMPTE SEULEMENT] rien n\'a été écrit.');
        $this->table(['compteur', 'nombre'], array_map(
            static fn (string $cle, int $n): array => [$cle, $n],
            array_keys($bilan),
            array_values($bilan),
        ));
        if (TransmissionsSortantes::actives()) { // MC-08 : `--limit` vaut pour chaque partie
            $t = (new RattrapageTransmissions)->executer(CarbonImmutable::instance($depuis), $demandes ?? $this->originesDesDemandes(), self::SOURCES_A_PROUVER, $appliquer, $inclureAbandonnes, $limite);
            $this->info(sprintf('Transmissions d\'apporteur : %d à rattraper, %d rattrapées, %d exclues (origine douteuse), %d erreurs.', $t['a_rattraper'], $t['rattrapes'], $t['exclues_origine_douteuse'], $t['erreurs']));
            $bilan['erreurs'] += $t['erreurs'];
        }

        return $bilan['erreurs'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
