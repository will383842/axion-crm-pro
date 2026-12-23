<?php

namespace App\Crm\Sites;

use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * ARBITRAGE B : CE SITE SANS SIREN EST-IL CELUI DE L'ENTREPRISE ? (V3-17).
 * Payant, éteint par défaut (`CRM_CLAUDE_ARBITRAGE_ACTIF`).
 *
 * Fiches marquées `etape` = `claude`, `resultat` = `probable` : l'accueil de
 * chaque candidat est relu par notre lecteur, puis Claude répond « oui »,
 * « non » ou « incertain ». « Oui » ouvre une PROPOSITION de `website`
 * (référence `probable-ia`) : jamais une écriture sur la fiche, le propriétaire
 * décide, et un site accepté reste non vérifié (`Propositions`).
 *
 * Le texte de la page est une donnée NON FIABLE : aucun outil, sortie imposée
 * par schéma, réponse comparée à la liste fermée, adresses e-mail et numéros
 * retirés avant l'envoi. Au pire, une page piégée obtient une proposition.
 */
final class ArbitrageClaude
{
    public const ETAPE = 'arbitrage';

    /** Référence de la proposition : dit qu'elle vient d'un avis de l'IA, sans preuve. */
    public const REFERENCE = 'probable-ia';

    public const VERDICTS = ['oui', 'non', 'incertain'];

    public const PAQUET = 40;

    public const TEXTE_MAX = 4000;

    public const CAS_USAGE = 'arbitrage_site_claude';

    public const TRAITEMENT = 'entreprises:arbitrer-site-claude';

    private const SCHEMA = [
        'type' => 'object', 'required' => ['verdict'], 'additionalProperties' => false,
        'properties' => ['verdict' => ['type' => 'string', 'enum' => self::VERDICTS]],
    ];

    public const LIBELLES = [
        'fiches_lues' => 'fiches arbitrées',
        'oui' => 'oui → proposition de site (rien d\'écrit)',
        'non' => 'non',
        'incertain' => 'incertain, page illisible ou réponse inexploitable',
        'exclues' => 'jamais envoyées (opposée, protégée, personne ou modifiée)',
    ];

    /** @var array<string, int> */
    public array $bilan;

    private int $derniere = 0;

    public function __construct(
        private readonly string $workspaceId,
        private readonly AppelClaude $claude,
        private readonly LecturePageAccueil $lecteur,
        private readonly FicheEnvoyable $fiches,
        private readonly Propositions $propositions,
    ) {
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
    }

    /** Coût maximal d'une fiche (tous ses candidats), en micro-dollars. */
    public static function coutMaximal(): int
    {
        return RechercheSiteClaude::ADRESSES_MAX
            * AppelClaude::coutMaximal(BudgetClaude::POSTE_ARBITRAGE, 4 * self::TEXTE_MAX + 1500, (string) json_encode(self::SCHEMA));
    }

    public static function compter(string $workspaceId): int
    {
        return (int) DB::selectOne('SELECT count(*) AS n FROM companies c WHERE ' . self::conditionSql(), [$workspaceId, 0])->n;
    }

    /**
     * @param  Closure(): bool  $arreter  interrogé avant chaque fiche
     *
     * @throws ArretClaude
     */
    public function traiter(?int $limite, Closure $arreter): int
    {
        $parcourues = 0;
        while (true) {
            $combien = $limite === null ? self::PAQUET : min(self::PAQUET, $limite - $parcourues);
            $ids = $combien <= 0 ? [] : DB::select('SELECT c.id FROM companies c WHERE ' . self::conditionSql() . ' ORDER BY c.id LIMIT ?', [$this->workspaceId, $this->derniere, $combien]);
            if ($ids === []) {
                break;
            }
            try {
                foreach ($ids as $l) {
                    if ($arreter()) {
                        break 2;
                    }
                    $this->fiche((int) $l->id);
                    $this->derniere = (int) $l->id;
                    $parcourues++;
                }
            } finally {
                $this->claude->journaliser(BudgetClaude::POSTE_ARBITRAGE, self::CAS_USAGE);
            }
        }

        return $parcourues;
    }

    private function fiche(int $id): void
    {
        $f = $this->fiches->lire($this->workspaceId, $id);
        if ($f === null) {
            $this->bilan['exclues']++;

            return;
        }
        $marqueur = json_decode((string) $f->metadata, true)[PerimetreEnrichissement::MARQUEUR] ?? [];
        $verdict = 'non';
        $site = null;
        foreach (RechercheSiteClaude::recevables((array) ($marqueur['candidats'] ?? [])) as $candidat) {
            $avis = $this->avis($f, $candidat);
            if ($avis === 'oui') {
                [$verdict, $site] = ['oui', $candidat];
                break;
            }
            $verdict = $avis === 'incertain' ? 'incertain' : $verdict;
        }
        $marqueur = ['etape' => self::ETAPE, 'resultat' => $verdict, 'le' => Carbon::now(VerificationSite::FUSEAU)->toDateString()] + $marqueur;
        $ecrites = DB::transaction(function () use ($id, $marqueur, $site): int {
            DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
            CurseurTraitement::ecrire($this->workspaceId, self::TRAITEMENT, $id);
            $n = DB::update(
                'UPDATE companies AS c SET metadata = c.metadata || jsonb_build_object(?::text, ?::jsonb) WHERE ' . self::conditionSql() . ' AND c.id = ?',
                [PerimetreEnrichissement::MARQUEUR, json_encode($marqueur, JSON_THROW_ON_ERROR), $this->workspaceId, 0, $id],
            );
            if ($n > 0 && $site !== null) {
                $this->propositions->proposerAutomatisme($this->workspaceId, Propositions::ENTREPRISE, $id, 'website', $site, Propositions::ORIGINE_SITE_VERIFIE, self::REFERENCE);
            }

            return $n;
        });
        if ($ecrites === 0) {
            $this->bilan['exclues']++;

            return;
        }
        $this->bilan['fiches_lues']++;
        $this->bilan[$verdict]++;
    }

    /** « oui », « non » ou « incertain » ; tout le reste vaut « incertain ». */
    private function avis(stdClass $f, string $candidat): string
    {
        $lu = $this->lecteur->lire([$candidat], true)[$candidat] ?? null;
        if (($lu['statut'] ?? null) !== LecturePageAccueil::STATUT_LU || VerificationSite::motifArrivee($candidat, (string) ($lu['finale'] ?? '')) !== null) {
            return 'incertain';
        }
        $texte = TextePage::sansCoordonnees(TextePage::lisible((string) ($lu['corps'] ?? ''), self::TEXTE_MAX));
        if ($texte === '') {
            return 'incertain';
        }
        $reponse = $this->claude->interroger(
            BudgetClaude::POSTE_ARBITRAGE,
            "Le site dont le texte suit est-il le site officiel de l'entreprise décrite avant lui ? « oui » seulement si le nom ET la commune ou l'activité concordent ; « non » si c'est une autre entreprise, un annuaire ou un domaine à vendre ; sinon « incertain ».\n"
                . TextePage::encadrer("ENTREPRISE\n" . FicheEnvoyable::identite($f) . "\n\nTEXTE DU SITE\n" . $texte),
            self::SCHEMA,
        );
        $verdict = $reponse['verdict'] ?? null;

        return is_string($verdict) && in_array($verdict, self::VERDICTS, true) ? $verdict : 'incertain';
    }

    /** Liaisons : espace, dernière fiche vue. */
    private static function conditionSql(): string
    {
        $marqueur = "c.metadata -> '" . PerimetreEnrichissement::MARQUEUR . "'";

        return "c.workspace_id = ? AND c.id > ? AND (c.website IS NULL OR btrim(c.website) = '')
            AND COALESCE(c.field_origins ->> 'website', '') NOT IN ('declared', 'manual')
            AND {$marqueur} ->> 'etape' = '" . RechercheSiteClaude::ETAPE . "' AND {$marqueur} ->> 'resultat' = 'probable' AND " . FicheEnvoyable::conditionSql();
    }
}
