<?php

namespace App\Envoi\Campagnes;

use App\Crm\Opposition\OppositionsDuReseau;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * V2-36 — « quels apporteurs reçoivent la lettre du réseau ? » (flux « reseau », Q2). LECTURE SEULE : aucune écriture, aucune route.
 *
 *  - Seuls les apporteurs AU CONTRAT : statut `actif`, signé au plus tard aujourd'hui, non échu. Les autres sont comptés `hors_contrat`.
 *  - Les prospects apporteurs collectés (`commerciaux_collectes`) ne sont JAMAIS lus ici (D9 non levée, V4-23).
 *  - Le CRM ne détient pas l'adresse d'un apporteur (elle reste côté console) : elle vient d'une source INJECTÉE (`$adresses`), en mémoire,
 *    jamais rendue. Source absente => refus `adresses_apporteurs_indisponibles` ; adresse manquante pour un apporteur => `sans_adresse`.
 *  - Mêmes filets que la prospection, jamais assouplis : opposition (y compris le STOP de la lettre, portée `reseau`), demande RGPD en cours,
 *    déjà inscrit actif. FERMÉ EN CAS D'ERREUR : toute exception de lecture annule le lot ; une adresse absente de la réponse du lecteur = opposée.
 *  - R1-C : oppositions et demandes RGPD sont lues dans l'espace du réseau ET dans l'espace commercial ({@see OppositionsDuReseau}). L'exception
 *    d'origine n'est jamais chaînée : une erreur SQL porte les valeurs liées, donc des adresses.
 */
final class SelectionApporteurs
{
    public const TAILLE_MAX = 500;

    /** « Au contrat » (Q2) : une seule définition, partagée avec le constructeur de segments (V2-36c). */
    public const AU_CONTRAT = "(statut = 'actif' AND contrat_signe_le IS NOT NULL AND contrat_signe_le <= CURRENT_DATE
        AND (contrat_fin_le IS NULL OR contrat_fin_le >= CURRENT_DATE))";

    public const MOTIFS = ['hors_contrat', 'sans_adresse', 'opposition', 'rgpd_en_cours', 'deja_en_sequence', 'doublon'];

    /**
     * @param  (\Closure(list<string>): array<string, string>)|null  $adresses  ids d'apporteurs => adresse brute (source console), en mémoire seulement
     * @param  (\Closure(string, array<int|string, array{email: ?string, siren: ?string}>): array<int|string, array{opposee: bool, motifs: list<string>}>)|null  $lecteurOpposition
     */
    public function __construct(private readonly ?\Closure $adresses = null, private readonly ?\Closure $lecteurOpposition = null) {}

    /** @param string $ws espace « reseau-apporteurs » : il porte la table ET les inscriptions « reseau » (clé étrangère composite sur l'espace) */
    public function lot(string $ws, string $apres = '', int $taille = 200): LotApporteurs
    {
        if ($this->adresses === null) {
            throw SelectionRefusee::adressesApporteursIndisponibles(); // AVANT toute requête
        }
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        if ($taille < 1 || $taille > self::TAILLE_MAX || ($apres !== '' && preg_match($uuid, $apres) !== 1) || preg_match($uuid, $ws) !== 1) {
            throw SelectionRefusee::tailleInvalide();
        }
        $ws = strtolower($ws); // la sécurité par lignes compare des textes : en majuscules, la base ne rendrait aucune ligne
        $racine = DB::transactionLevel() === 0;
        $avant = null; // contexte d'espace de la base, reposé tel quel
        try {
            $avant = (string) (DB::selectOne("SELECT current_setting('" . WorkspaceContext::PG_SETTING . "', true) AS v")->v ?? '');
            // UN SEUL contexte d'espace et UNE transaction en lecture seule pour tout le bloc : `reseau_apporteurs`, `rgpd_requests` et
            // `envoi_inscriptions` (FORCE ROW LEVEL SECURITY) ne rendent rien sans contexte, ce qui laisserait tout le monde passer.
            [$curseur, $compteurs, $lignes, $lus, $inscrits] = WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $apres, $taille, $racine): array {
                if ($racine) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                }
                OppositionsDuReseau::espaces($ws);
                $membres = OppositionsDuReseau::dans($ws, static fn (): array => DB::select(
                    'SELECT id::text AS id, ' . self::AU_CONTRAT . ' AS au_contrat
                       FROM reseau_apporteurs WHERE workspace_id = ? AND id::text > ? ORDER BY id::text LIMIT ?',
                    [$ws, $apres, $taille],
                ));
                $curseur = count($membres) === $taille ? (string) $membres[$taille - 1]->id : null;
                $compteurs = array_fill_keys(self::MOTIFS, 0) + ['membres' => count($membres), 'retenus' => 0];

                $contrat = [];
                foreach ($membres as $m) {
                    if (self::vrai($m->au_contrat)) {
                        $contrat[] = (string) $m->id;
                    } else {
                        $compteurs['hors_contrat']++;
                    }
                }
                $brutes = $contrat === [] ? [] : ($this->adresses)($contrat);

                $lignes = [];
                foreach ($contrat as $id) {
                    $a = $brutes[$id] ?? null;
                    if (is_string($a) && trim($a) !== '') {
                        $lignes[$id] = ['email' => $a, 'siren' => null];
                    } else {
                        $compteurs['sans_adresse']++;
                    }
                }
                $lus = (new OppositionsDuReseau($this->lecteurOpposition))->lire($ws, $lignes);
                $inscrits = [];
                if ($lignes !== []) {
                    foreach (OppositionsDuReseau::dans($ws, static fn (): array => DB::select("SELECT reseau_apporteur_id::text AS v FROM envoi_inscriptions WHERE workspace_id = ? AND statut = 'active' AND reseau_apporteur_id = ANY(?::uuid[])", [$ws, self::tableau(array_keys($lignes))])) as $r) {
                        $inscrits[(string) $r->v] = true;
                    }
                }

                return [$curseur, $compteurs, $lignes, $lus, $inscrits];
            }));
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible();
        } catch (SelectionRefusee $e) {
            throw $e;
        } catch (\Throwable) {
            throw SelectionRefusee::lectureOppositionImpossible();
        } finally {
            if ($avant !== null) {
                DB::select("SELECT set_config('" . WorkspaceContext::PG_SETTING . "', ?, false)", [$avant]);
            }
        }

        $retenus = [];
        $vus = [];
        foreach ($lignes as $id => $l) {
            if ($lus['opposees'][$id] ?? true) { // absent de la réponse : opposé
                $compteurs['opposition']++;
            } elseif ($lus['rgpd'][$id] ?? true) {
                $compteurs['rgpd_en_cours']++;
            } elseif (isset($inscrits[$id])) {
                $compteurs['deja_en_sequence']++;
            } elseif (isset($vus[ListeSuppression::empreinte($l['email'])])) {
                $compteurs['doublon']++;
            } else {
                $empreinte = ListeSuppression::empreinte($l['email']);
                $vus[$empreinte] = true;
                $retenus[] = new DestinataireReseau('reseau', (string) $id, $empreinte);
            }
        }
        $compteurs['retenus'] = count($retenus);

        return new LotApporteurs($retenus, $compteurs, $curseur);
    }

    /** @param list<int|string> $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (int|string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"', $valeurs)) . '}';
    }

    private static function vrai(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1';
    }
}
