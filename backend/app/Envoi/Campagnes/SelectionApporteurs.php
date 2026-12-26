<?php

namespace App\Envoi\Campagnes;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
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
        $racine = DB::transactionLevel() === 0;
        try {
            // UN SEUL contexte d'espace et UNE transaction en lecture seule pour tout le bloc : `reseau_apporteurs`, `rgpd_requests` et
            // `envoi_inscriptions` (FORCE ROW LEVEL SECURITY) ne rendent rien sans contexte, ce qui laisserait tout le monde passer.
            [$membres, $curseur, $compteurs, $lignes, $oppositions, $rgpd, $inscrits] = WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $apres, $taille, $racine): array {
                if ($racine) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                }
                $membres = DB::select(
                    'SELECT id::text AS id, ' . self::AU_CONTRAT . ' AS au_contrat
                       FROM reseau_apporteurs WHERE workspace_id = ? AND id::text > ? ORDER BY id::text LIMIT ?',
                    [$ws, $apres, $taille],
                );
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
                $oppositions = $lignes === [] ? [] : ($this->lecteurOpposition ?? fn (string $w, array $l): array => (new StatutOpposition)->pourLignes($w, $l))($ws, $lignes);
                $formes = [];
                foreach ($lignes as $l) {
                    array_push($formes, ...FormesAdresse::variantes($l['email']));
                }
                $rgpd = [];
                if ($formes !== []) {
                    foreach (DB::select(
                        "SELECT DISTINCT subject_email::text AS adresse FROM rgpd_requests WHERE workspace_id = ? AND status IN ('pending','processing') AND subject_email = ANY(?::citext[])",
                        [$ws, self::tableau(FormesAdresse::toutesCasses($formes))],
                    ) as $r) {
                        $rgpd[mb_strtolower((string) $r->adresse)] = true;
                    }
                }
                $inscrits = [];
                if ($lignes !== []) {
                    foreach (DB::select("SELECT reseau_apporteur_id::text AS v FROM envoi_inscriptions WHERE workspace_id = ? AND statut = 'active' AND reseau_apporteur_id = ANY(?::uuid[])", [$ws, self::tableau(array_keys($lignes))]) as $r) {
                        $inscrits[(string) $r->v] = true;
                    }
                }

                return [$membres, $curseur, $compteurs, $lignes, $oppositions, $rgpd, $inscrits];
            }));
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        } catch (SelectionRefusee $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }

        $retenus = [];
        $vus = [];
        foreach ($lignes as $id => $l) {
            if ($oppositions[$id]['opposee'] ?? true) { // absent de la réponse : opposé
                $compteurs['opposition']++;
            } elseif (array_intersect(array_map('mb_strtolower', FormesAdresse::variantes($l['email'])), array_keys($rgpd)) !== []) {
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
