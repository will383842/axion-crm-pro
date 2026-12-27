<?php

namespace App\Envoi\Temoins;

use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\JourEnvoi;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Relève automatique des témoins (R16, point g). Pour chaque témoin INSCRIT ayant un accès : lit son dossier d'indésirables,
 * reconnaît NOS messages par l'empreinte du Message-ID (`envoi_messages_envoyes`) ET par l'empreinte du destinataire
 * (le témoin lui-même), puis ouvre la pause vers son fournisseur ({@see GardeChauffe::indesirableChezTemoin}) et écrit une
 * journée `releve_auto`. UN CONSTAT PEUT FREINER, JAMAIS LIBÉRER : on n'écrit jamais « inbox » ni « absent » (le dossier
 * principal n'est pas lu), donc rien ici ne peut faire passer `auto.temoins_3_jours`. Un message d'un tiers n'est jamais compté.
 * Les témoins en lecture humaine ({@see HotesTemoins::lectureHumaine}) sont sautés.
 *
 * PREUVE DE LECTURE : après une lecture ET son traitement sans exception, une ligne {@see self::PREUVE} au journal, une par accès
 * et par jour de Paris (celui du DÉBUT de la relève). Le feu vert l'exige.
 */
final class ReleveTemoins
{
    public const AUTEUR = 'releve_auto';

    public const PREUVE = 'temoins_lecture';

    private const FENETRE = '-48 hours';

    /** Après une panne, on relit depuis la dernière preuve, sans remonter au-delà. */
    private const FENETRE_MAX = '-7 days';

    public function __construct(
        private readonly DepotAccesTemoins $acces,
        private readonly LecteurIndesirables $lecteur,
        private readonly GardeChauffe $garde,
    ) {}

    /**
     * @return array{temoins: int, indesirables: int, pannes: int, fournisseurs: list<string>}
     */
    public function relever(string $ws, DateTimeImmutable $maintenant): array
    {
        $bilan = ['temoins' => 0, 'indesirables' => 0, 'pannes' => 0, 'fournisseurs' => []];
        // Verrou consultatif de l'espace (le même que les autres gestes sur les témoins) : deux relèves ou une relève et
        // un geste manuel ne se croisent pas. Pris ? On ne lit rien et on le SIGNALE (panne) : le prochain passage réessaie.
        $verrou = 'envoi_temoins:' . $ws;
        try {
            $pris = (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [$verrou])->ok;
        } catch (Throwable $e) {
            Log::error('[ENVOI] relève des témoins : verrou de l\'espace impossible.', ['exception' => $e::class]);
            $bilan['pannes']++;

            return $bilan;
        }
        if (! $pris) {
            Log::error('[ENVOI] relève des témoins : espace déjà occupé, relève ignorée.');
            $bilan['pannes']++;

            return $bilan;
        }
        try {
            $this->releverEspace($ws, $maintenant, $bilan);
        } catch (Throwable $e) {
            // Une erreur de l'espace (lecture des accès, base) est UNE panne de CET espace, jamais celle des suivants.
            $bilan['pannes']++;
            Log::error('[ENVOI] relève des témoins impossible pour un espace.', ['exception' => $e::class]);
        } finally {
            try {
                DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
            } catch (Throwable) {
                // la session se ferme avec le processus : le verrou tombe avec elle
            }
        }

        return $bilan;
    }

    /** @param array{temoins: int, indesirables: int, pannes: int, fournisseurs: list<string>} $bilan */
    private function releverEspace(string $ws, DateTimeImmutable $maintenant, array &$bilan): void
    {
        $jour = JourEnvoi::de($maintenant)->format('Y-m-d');
        $liste = $this->acces->listerAvecPannes($ws, inscritsSeulement: true);
        $bilan['pannes'] += $liste['illisibles']; // une ligne illisible = une panne, les autres lignes continuent
        foreach ($liste['acces'] as $acces) {
            if (HotesTemoins::lectureHumaine($acces->fournisseur)) {
                continue; // aucune lecture automatique : constat humain (`envoi:temoins-journee`), ni compte ni panne
            }
            $bilan['temoins']++;
            try {
                $trou = false;
                $ids = $this->lecteur->messageIdsEnIndesirables($acces, $this->depuis($ws, $acces, $maintenant, $trou));
                $nos = $this->nosMessages($ws, $acces, $ids);
                if ($nos === []) {
                    $this->prouver($ws, $acces, $maintenant, $trou);

                    continue;
                }
                // La pause d'abord (idempotente) : si elle échoue, aucune journée n'est écrite et le prochain passage réessaie.
                $this->garde->indesirableChezTemoin($ws, $acces->adresse, $maintenant, self::AUTEUR);
                // ENV-FREINS : en plus, le DOMAINE d'envoi de chacun de nos messages trouvés en indésirables est mis en pause seul.
                foreach ($nos as $idInjection) {
                    $this->garde->indesirableTemoinParInjection($ws, $idInjection, $maintenant, self::AUTEUR);
                }
                $this->ecrireJournee($ws, $jour, $acces->fournisseur);
                $bilan['indesirables']++;
                $bilan['fournisseurs'][] = $acces->fournisseur;
                $this->prouver($ws, $acces, $maintenant, $trou);
            } catch (Throwable $e) {
                $bilan['pannes']++;
                Log::error('[ENVOI] relève des témoins impossible pour un témoin.', ['exception' => $e::class, 'fournisseur' => $acces->fournisseur]);
            }
        }
    }

    /**
     * Le plus ancien de « il y a 48 h » et « début du jour de la dernière preuve de ce témoin, tous accès confondus » (7 jours au plus).
     * `$trou` devient vrai quand cette preuve est plus ancienne : des jours ne seront pas relus.
     */
    private function depuis(string $ws, AccesTemoin $acces, DateTimeImmutable $maintenant, bool &$trou): DateTimeImmutable
    {
        $dernier = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', self::PREUVE)
            ->whereIn(DB::raw("details::jsonb ->> 'acces'"), DB::table('envoi_temoins_acces')->selectRaw('id::text')
                ->where('workspace_id', $ws)->where('empreinte_temoin', $acces->empreinteTemoin))
            ->max('jour'));
        $depuis = $maintenant->modify(self::FENETRE);
        $trou = $dernier !== null && (string) $dernier < JourEnvoi::de($maintenant->modify(self::FENETRE_MAX))->format('Y-m-d');
        if ($dernier === null) {
            return $depuis;
        }

        return max(min($depuis, new DateTimeImmutable((string) $dernier, new DateTimeZone(JourEnvoi::FUSEAU))), $maintenant->modify(self::FENETRE_MAX));
    }

    private function prouver(string $ws, AccesTemoin $acces, DateTimeImmutable $maintenant, bool $trou): void
    {
        $jour = JourEnvoi::de($maintenant);
        $deja = WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', self::PREUVE)->where('jour', $jour->format('Y-m-d'))
            ->whereRaw("details::jsonb ->> 'acces' = ?", [(string) $acces->numero])->exists());
        if (! $deja) {
            app(DepotSocle::class)->journaliser($ws, self::PREUVE, self::AUTEUR, ['acces' => $acces->numero, 'fournisseur' => $acces->fournisseur], $jour);
            // Une seule fois, à la reprise : la preuve écrite, le trou n'existe plus aux passages suivants.
            if ($trou) {
                Log::warning('[ENVOI] relève des témoins : plus de 7 jours sans lecture, les jours les plus anciens ne sont pas relus.', ['fournisseur' => $acces->fournisseur]);
            }
        }
    }

    /**
     * Écrit la journée rouge (rejeu sans effet grâce à l'index unique). Si l'insertion est ignorée parce qu'une AUTRE ligne
     * `releve_auto` occupe déjà la place (ligne non rouge posée à la main en base), le constat ne doit pas disparaître en
     * silence : on le signale (panne) ; la pause, elle, est déjà ouverte et le feu vert ignore de toute façon les lignes `releve_auto` vertes.
     */
    private function ecrireJournee(string $ws, string $jour, string $fournisseur): void
    {
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $jour, $fournisseur): void {
            DecisionFeuVert::verrouiller($ws); // `envoi:temoins-off` lit les journées sous ce verrou
            DB::table('envoi_temoins_journees')->insertOrIgnore([
                'workspace_id' => $ws,
                'jour' => $jour,
                'fournisseur' => $fournisseur,
                'reception' => 'indesirables',
                'auth_alignee' => false,
                'bouton_vu' => false,
                'post_effectif' => false,
                'auteur' => self::AUTEUR,
            ]);
            $rouge = DB::table('envoi_temoins_journees')->where('workspace_id', $ws)->where('jour', $jour)
                ->where('fournisseur', $fournisseur)->where('auteur', self::AUTEUR)->where('reception', 'indesirables')->exists();
            if (! $rouge) {
                throw new RuntimeException('Journée rouge non écrite : une autre ligne de la relève occupe la place.');
            }
        }));
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> injections de NOS messages retrouvés (vide si aucun)
     */
    private function nosMessages(string $ws, AccesTemoin $acces, array $ids): array
    {
        $empreintes = [];
        foreach ($ids as $id) {
            $empreintes[] = hash('sha256', 'mid:' . trim($id, " \t\r\n<>"));
        }
        if ($empreintes === []) {
            return [];
        }

        return WorkspaceContext::run($ws, fn (): array => array_values(DB::table('envoi_messages_envoyes')
            ->where('workspace_id', $ws)
            ->whereIn('message_id_empreinte', $empreintes)
            ->where('empreinte_destinataire', ListeSuppression::empreinte($acces->adresse))
            ->pluck('id_injection')->map(fn ($i): string => (string) $i)->all()));
    }
}
