<?php

namespace App\Crm\Sites;

use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\FicheRetiree;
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
 * Un candidat en PANNE (`PreuveSiren::pasLu`) n'est pas jugé : la fiche n'est
 * pas marquée, et les avis déjà payés sont gardés (`avis` dans le marqueur).
 * Essais manqués et arrêt sur pannes : `EssaisFiche`. L'opposition est relue
 * avant chaque envoi et, sous verrou, avant chaque écriture.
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
        'en_panne' => 'site en panne : non marquées, à reprendre',
        'exclues' => 'jamais envoyées (opposée, protégée, personne ou modifiée)',
    ];

    /** @var array<string, int> */
    public array $bilan;

    /** @var list<int> vues dans cette exécution : jamais reprises avant la suivante */
    private array $vues = [];

    private readonly EssaisFiche $essais;

    public function __construct(
        private readonly string $workspaceId,
        private readonly AppelClaude $claude,
        private readonly PreuveSiren $lecteur,
        private readonly FicheEnvoyable $fiches,
        private readonly Propositions $propositions,
    ) {
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
        $this->essais = new EssaisFiche($workspaceId, BudgetClaude::POSTE_ARBITRAGE, $fiches);
    }

    /** Coût maximal d'une fiche (tous ses candidats), en micro-dollars. */
    public static function coutMaximal(): int
    {
        return RechercheSiteClaude::ADRESSES_MAX
            * AppelClaude::coutMaximal(BudgetClaude::POSTE_ARBITRAGE, 4 * self::TEXTE_MAX + 1500, (string) json_encode(self::SCHEMA));
    }

    public static function compter(string $workspaceId): int
    {
        return (int) DB::selectOne('SELECT count(*) AS n FROM companies c WHERE ' . self::conditionSql() . ' AND ' . EssaisFiche::permisSql(BudgetClaude::POSTE_ARBITRAGE), [$workspaceId])->n;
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
            $ids = $combien <= 0 ? [] : DB::select(
                'SELECT c.id FROM companies c WHERE ' . self::conditionSql() . ' AND ' . EssaisFiche::permisSql(BudgetClaude::POSTE_ARBITRAGE)
                    . ' AND c.id <> ALL(?::bigint[]) ORDER BY ' . EssaisFiche::nombreSql(BudgetClaude::POSTE_ARBITRAGE) . ', c.id LIMIT ?',
                [$this->workspaceId, PerimetreEnrichissement::liste($this->vues), $combien],
            );
            if ($ids === []) {
                break;
            }
            try {
                foreach ($ids as $l) {
                    if ($arreter()) {
                        break 2;
                    }
                    $this->vues[] = (int) $l->id;
                    $parcourues += (int) $this->fiche((int) $l->id);
                }
            } finally {
                $this->claude->journaliser(BudgetClaude::POSTE_ARBITRAGE, self::CAS_USAGE);
            }
        }

        return $parcourues;
    }

    /** Rend vrai si la fiche est finie ou si un appel a été payé : elle compte dans `--limite`. */
    private function fiche(int $id): bool
    {
        $f = $this->fiches->lire($this->workspaceId, $id);
        if ($f === null) {
            $this->bilan['exclues']++;

            return false;
        }
        $marqueur = json_decode((string) $f->metadata, true)[PerimetreEnrichissement::MARQUEUR] ?? [];
        /** @var array<string, string> $avis candidat => avis déjà payé */
        $avis = (array) ($marqueur['avis'] ?? []);
        $verdict = 'non';
        $site = null;
        $payee = false;
        $lus = $pannes = 0;
        foreach (RechercheSiteClaude::recevables((array) ($marqueur['candidats'] ?? [])) as $candidat) {
            if (! isset($avis[$candidat])) {
                $texte = $this->texte($candidat);
                if ($texte === null) {
                    $pannes++;

                    continue;
                }
                $lus++;
                if ($texte === '') {
                    $avis[$candidat] = 'incertain';
                } else {
                    try {
                        $avis[$candidat] = $this->avis($f, $texte);
                    } catch (FicheRetiree) {
                        $this->bilan['exclues']++;

                        return $payee;
                    } catch (ArretClaude $e) {
                        $e->ficheEnCause || $this->essais->rendre($f);

                        throw $e;
                    }
                    $payee = true;
                    // L'avis payé est écrit aussitôt : ni un arrêt brutal, ni un autre candidat en panne ne le font repayer.
                    if ($this->ecrire($id, ['avis' => $avis] + $marqueur) === 0) {
                        $this->bilan['exclues']++;

                        return true;
                    }
                }
            }
            if ($avis[$candidat] === 'oui') {
                [$verdict, $site] = ['oui', $candidat];
                break;
            }
            $verdict = $avis[$candidat] === 'incertain' ? 'incertain' : $verdict;
        }
        if ($site === null && $pannes > 0) {
            // Un candidat n'a pas été lu : on ne sait pas, la fiche reste à arbitrer.
            $this->bilan['en_panne']++;
            $this->essais->panne($f, $lus === 0, $payee);

            return $payee;
        }
        $this->essais->lu();
        $final = ['etape' => self::ETAPE, 'resultat' => $verdict, 'le' => Carbon::now(VerificationSite::FUSEAU)->toDateString()] + $marqueur;
        unset($final['avis']);
        if ($this->ecrire($id, $final, $site, true) === 0) {
            $this->bilan['exclues']++;

            return $payee;
        }
        $this->bilan['fiches_lues']++;
        $this->bilan[$verdict]++;

        return true;
    }

    /**
     * Le marqueur, et la proposition s'il y a un site. L'opposition est relue sous verrou juste avant ; 0 : rien d'écrit.
     *
     * @param  array<string, mixed>  $marqueur
     */
    private function ecrire(int $id, array $marqueur, ?string $site = null, bool $finie = false): int
    {
        return $this->fiches->sousVerrou($this->workspaceId, $id, function () use ($id, $marqueur, $site, $finie): int {
            DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
            $finie && CurseurTraitement::ecrire($this->workspaceId, self::TRAITEMENT, $id);
            $n = DB::update(
                'UPDATE companies AS c SET metadata = (c.metadata - ?::text) || jsonb_build_object(?::text, ?::jsonb) WHERE ' . self::conditionSql() . ' AND c.id = ?',
                [EssaisFiche::cle(BudgetClaude::POSTE_ARBITRAGE), PerimetreEnrichissement::MARQUEUR, json_encode($marqueur, JSON_THROW_ON_ERROR), $this->workspaceId, $id],
            );
            if ($n > 0 && $site !== null) {
                $this->propositions->proposerAutomatisme($this->workspaceId, Propositions::ENTREPRISE, $id, 'website', $site, Propositions::ORIGINE_SITE_VERIFIE, self::REFERENCE);
            }

            return $n;
        });
    }

    /** Le texte de l'accueil, sans coordonnée ; vide : page jugée illisible (404, interdite, autre site…) ; null : site en panne. */
    private function texte(string $candidat): ?string
    {
        $lu = $this->lecteur->page($candidat);
        if ($lu === null) {
            return $this->lecteur->pasLu() ? null : '';
        }

        return VerificationSite::motifArrivee($candidat, $lu['finale']) !== null ? ''
            : TextePage::sansCoordonnees(TextePage::lisible($lu['corps'], self::TEXTE_MAX));
    }

    /** L'appel payé : « oui », « non » ou « incertain » ; tout le reste vaut « incertain ». */
    private function avis(stdClass $f, string $texte): string
    {
        $reponse = $this->claude->interroger(
            BudgetClaude::POSTE_ARBITRAGE,
            "Le site dont le texte suit est-il le site officiel de l'entreprise décrite avant lui ? « oui » seulement si le nom ET la commune ou l'activité concordent ; « non » si c'est une autre entreprise, un annuaire ou un domaine à vendre ; sinon « incertain ».\n"
                . TextePage::encadrer("ENTREPRISE\n" . FicheEnvoyable::identite($f) . "\n\nTEXTE DU SITE\n" . $texte),
            self::SCHEMA,
            $this->essais->avantEnvoi($f),
        );
        $verdict = $reponse['verdict'] ?? null;

        return is_string($verdict) && in_array($verdict, self::VERDICTS, true) ? $verdict : 'incertain';
    }

    /** Liaison : espace. */
    private static function conditionSql(): string
    {
        $marqueur = "c.metadata -> '" . PerimetreEnrichissement::MARQUEUR . "'";

        return "c.workspace_id = ? AND (c.website IS NULL OR btrim(c.website) = '')
            AND COALESCE(c.field_origins ->> 'website', '') NOT IN ('declared', 'manual')
            AND {$marqueur} ->> 'etape' = '" . RechercheSiteClaude::ETAPE . "' AND {$marqueur} ->> 'resultat' = 'probable' AND " . FicheEnvoyable::conditionSql();
    }
}
