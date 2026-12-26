<?php

namespace App\Crm\Opposition;

use App\Crm\Rgpd\CauseEffacement;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Exceptions\ErreurDeLaBase;
use App\Support\CodeErreurSql;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * G4-API (D14) — « cette adresse est-elle opposée ? », LECTURE SEULE, par LOTS.
 *
 * Sortie par ligne : `['opposee' => bool, 'motifs' => list<'stop'|'art21'|'liste_refus'>]`. Jamais d'empreinte, de date, de
 * contenu de registre ni d'adresse.
 *
 * Sources (une requête chacune pour tout le lot, jamais une par ligne) :
 *  - `envoi_oppositions` (STOP : page ou un clic) de l'espace ............................ stop
 *  - `opt_out` (portée business) : raison `gdpr_art21` ........................................ art21 ; autre raison ... stop
 *  - `rgpd_requests` de l'espace, type `opposition`, ni refusée ni expirée (art. 21) ....... art21
 *  - `email_suppressions` (portée business) ................................................ liste_refus
 *  - `envoi_oppositions_registre` de l'espace : adresse, domaine (et parents), SIREN ....... liste_refus
 *  - `personnes.opposition_at` non nul DE L'ESPACE (mise à l'écart, `MiseAEcart`, sans ligne `opt_out`) ... art21
 *  - `opt_out` portée `lettre` (désabonnement de la lettre : bloque aussi tout courriel d'envoi) .......... stop
 *  - `opt_out` portée `reseau` (STOP de la lettre du réseau d'apporteurs, V2-26) ............................ stop
 *
 * Aucune écriture, aucun événement vers le site (anti-boucle : rien pour `site-sync:*`, `gdpr_erasure_bisystem`, ni
 * `metadata.origin=site-sync-gdpr`). Une opposition met à l'écart, elle n'efface rien.
 */
final class StatutOpposition
{
    private const SANS = ['opposee' => false, 'motifs' => []];

    /**
     * @param  array<int|string, array{email: ?string, siren: ?string, empreinte?: string}>  $lignes  clé libre de l'appelant (id de ligne) ; `empreinte`
     *                                                                                                (`ListeSuppression::empreinte`) quand l'adresse en clair est introuvable : ni ses
     *                                                                                                alias ni son domaine ne peuvent alors être jugés
     * @param  bool  $sansRebondsDurs  vrai pour juger une FICHE (enrichir, appeler, restaurer) et non son adresse : un rebond dur, des rebonds temporaires
     *                                 répétés ou une syntaxe invalide (`ListeSuppression::FERMENT_L_ADRESSE_SEULE`) ne disent rien de la volonté de
     *                                 l'organisation. Jamais pour un envoi ni pour écrire l'adresse, où ils bloquent toujours.
     * @param  bool  $sansEffacements  vrai pour savoir s'il y a une opposition AUTRE que celle qu'inscrit un effacement ({@see CauseEffacement}). Jamais pour décider
     *                                 d'écrire ou d'envoyer : un effacement y compte toujours.
     * @return array<int|string, array{opposee: bool, motifs: list<string>}> mêmes clés
     */
    public function pourLignes(string $workspaceId, array $lignes, bool $sansRebondsDurs = false, bool $sansEffacements = false): array
    {
        $sortie = [];
        $empreintes = []; // empreinte d'adresse (toutes variantes) => true
        $adresses = [];   // adresse normalisée (toutes variantes) => true
        $registre = [];   // empreinte (adresse, domaines, SIREN) => true
        $seules = [];     // empreinte sans adresse en clair => true
        $cles = [];       // clé => ['h' => list<empreinte>, 'a' => list<adresse>, 'registre' => list<[portee, empreinte]>]

        foreach ($lignes as $cle => $l) {
            $sortie[$cle] = self::SANS;
            $brute = is_string($l['email'] ?? null) ? $l['email'] : '';
            $siren = is_string($l['siren'] ?? null) ? (string) preg_replace('/\s+/', '', $l['siren']) : '';
            $registreLigne = [];
            $h = [];
            $a = [];
            if (mb_strtolower(trim($brute)) !== '') {
                // M5 : l'adresse sous TOUTES ses formes (point final, alias +, espaces Unicode, IDN). `ListeSuppression::empreinte`
                // reste la seule source d'empreinte, appelée sur chaque forme.
                foreach (FormesAdresse::variantes($brute) as $forme) {
                    $e = ListeSuppression::empreinte($forme);
                    $h[$e] = $e;
                    $a[$forme] = $forme;
                    $empreintes[$e] = true;
                    $adresses[$forme] = true;
                    $registreLigne[] = ['adresse', $e];
                }
                foreach (FormesAdresse::domaines($brute) as $domaine) {
                    foreach (self::domainesEtParents('x@' . $domaine) as $d) {
                        $registreLigne[] = ['domaine', RegistreOppositionManuel::empreinte($d)];
                    }
                }
            }
            if (isset($l['empreinte'])) {
                $e = $l['empreinte'];
                $h[$e] = $e;
                $empreintes[$e] = $seules[$e] = true;
                $registreLigne[] = ['adresse', $e];
            }
            if (preg_match('/^\d{9}$/', $siren) === 1) {
                $registreLigne[] = ['organisation', RegistreOppositionManuel::empreinte($siren)];
            }
            foreach ($registreLigne as [, $e]) {
                $registre[$e] = true;
            }
            $cles[$cle] = ['h' => array_values($h), 'a' => array_values($a), 'registre' => $registreLigne];
        }
        if ($cles === []) {
            return $sortie;
        }

        $hashs = array_keys($empreintes);
        $parHash = []; // empreinte => motifs
        $parAdresse = []; // adresse => motifs

        if ($hashs !== []) {
            foreach (DB::table('envoi_oppositions')->where('workspace_id', $workspaceId)->whereIn('empreinte_adresse', $hashs)->pluck('empreinte_adresse') as $h) {
                $parHash[trim((string) $h)]['stop'] = true;
            }
            foreach (DB::table('opt_out')->where('scope', 'business')->whereIn('email_hash', $hashs)
                ->when($sansEffacements, static fn (Builder $q) => $q->whereRaw('NOT ' . CauseEffacement::LIGNE))->get(['email_hash', 'reason']) as $r) {
                $parHash[(string) $r->email_hash][$r->reason === 'gdpr_art21' ? 'art21' : 'stop'] = true;
            }
            // P0 : désabonnement de la seule lettre. Même table que ci-dessus, autre portée ; MÊME absence de filtre d'espace
            // (la table n'a pas de `workspace_id`). Index (scope, email_hash).
            foreach (DB::table('opt_out')->where('scope', 'lettre')->whereIn('email_hash', $hashs)->pluck('email_hash') as $h) {
                $parHash[(string) $h]['stop'] = true;
            }
            // V2-26 : STOP de la lettre du réseau d'apporteurs. Même table, même absence de filtre d'espace ; une
            // opposition ne se lève jamais, elle bloque donc aussi tout envoi de prospection à cette adresse.
            foreach (DB::table('opt_out')->where('scope', 'reseau')->whereIn('email_hash', $hashs)->pluck('email_hash') as $h) {
                $parHash[(string) $h]['stop'] = true;
            }
            // P0 : personne mise à l'écart DE L'ESPACE (`MiseAEcart` ne pose aucune ligne `opt_out`). Index
            // (workspace_id, email_hash). Aucune exception attrapée : une erreur de lecture fait échouer l'appelant.
            foreach (DB::table('personnes')->where('workspace_id', $workspaceId)->whereNotNull('opposition_at')->whereIn('email_hash', $hashs)
                ->when($sansEffacements, static fn (Builder $q) => $q->whereRaw('opposition_motif IS DISTINCT FROM ?', [MiseAEcart::MOTIF_EFFACEMENT]))->pluck('email_hash') as $h) {
                $parHash[trim((string) $h)]['art21'] = true;
            }
            foreach (DB::table('email_suppressions')->where('scope', 'business')->whereIn('email_hash', $hashs)
                ->when($sansRebondsDurs, static fn (Builder $q) => $q->whereNotIn('reason', ListeSuppression::FERMENT_L_ADRESSE_SEULE))->pluck('email_hash') as $h) {
                $parHash[(string) $h]['liste_refus'] = true;
            }
        }
        if ($adresses !== []) {
            $demandes = DB::table('rgpd_requests')->where('workspace_id', $workspaceId)->where('type', 'opposition')
                ->whereNotIn('status', ['rejected', 'expired'])
                ->whereIn('subject_email', self::casses(array_map('strval', array_keys($adresses))))->pluck('subject_email');
            foreach ($demandes as $adresse) {
                $parAdresse[mb_strtolower(trim((string) $adresse))]['art21'] = true;
            }
        }
        if ($seules !== []) {
            // Peu de lignes (les oppositions d'UN espace) : la même empreinte que l'index des contacts, calculée à la lecture.
            foreach (DB::table('rgpd_requests')->where('workspace_id', $workspaceId)->where('type', 'opposition')->whereNotIn('status', ['rejected', 'expired'])
                ->whereIn(DB::raw('public.empreinte_adresse_sql(subject_email::text)'), array_map('strval', array_keys($seules)))
                ->pluck(DB::raw('public.empreinte_adresse_sql(subject_email::text) AS empreinte')) as $h) {
                $parHash[(string) $h]['art21'] = true;
            }
        }
        $presents = [];
        if ($registre !== []) {
            foreach (DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)
                ->whereIn('empreinte', array_keys($registre))->get(['portee', 'empreinte']) as $r) {
                $presents[$r->portee . '|' . $r->empreinte] = true;
            }
        }

        foreach ($cles as $cle => $c) {
            $m = [];
            foreach ($c['h'] as $e) {
                $m += $parHash[$e] ?? [];
            }
            foreach ($c['a'] as $forme) {
                $m += $parAdresse[$forme] ?? [];
            }
            foreach ($c['registre'] as [$portee, $e]) {
                if (isset($presents[$portee . '|' . $e])) {
                    $m['liste_refus'] = true;
                }
            }
            $liste = array_values(array_filter(['stop', 'art21', 'liste_refus'], static fn (string $x): bool => isset($m[$x])));
            $sortie[$cle] = ['opposee' => $liste !== [], 'motifs' => $liste];
        }

        return $sortie;
    }

    /**
     * Une ligne que `pourLignes` vient de dire opposée l'est-elle pour son ADRESSE seule (rebond, syntaxe invalide) ? Pour le dire
     * exactement : elle reste fermée, mais personne n'a rien refusé.
     *
     * @param  array{email: ?string, siren: ?string}  $ligne
     */
    public function adresseSeuleFermee(string $workspaceId, array $ligne): bool
    {
        return ! $this->pourLignes($workspaceId, [$ligne], sansRebondsDurs: true)[0]['opposee'];
    }

    /**
     * Celles de ces adresses qu'un rebond ou une syntaxe invalide ferme : ce que `pourLignes(…, sansRebondsDurs: true)` ne dit pas. LECTURE SEULE, UNE requête.
     *
     * @param  array<int|string, string>  $adresses
     * @return list<int|string> leurs clés
     */
    public function rebondsDurs(array $adresses): array
    {
        $parEmpreinte = []; // empreinte => clés
        foreach ($adresses as $cle => $adresse) {
            foreach (FormesAdresse::variantes($adresse) as $forme) {
                $parEmpreinte[ListeSuppression::empreinte($forme)][] = $cle;
            }
        }
        $lues = $parEmpreinte === [] ? [] : DB::table('email_suppressions')->where('scope', 'business')->whereIn('reason', ListeSuppression::FERMENT_L_ADRESSE_SEULE)
            ->whereIn('email_hash', array_keys($parEmpreinte))->pluck('email_hash')->all();

        return array_values(array_unique(array_merge([], ...array_map(static fn ($h): array => $parEmpreinte[(string) $h], $lues))));
    }

    /**
     * PONT-LINKEDIN LI-L3 — « ce profil LinkedIn est-il opposé ? », LECTURE SEULE, UNE requête pour toute la liste.
     *
     * Clé = le profil tel que reçu. Un profil non normalisable (page d'entreprise, URL étrangère…) est compté OPPOSÉ : on ne
     * contacte pas ce qu'on ne sait pas vérifier. Toute erreur de lecture lève une exception (échec fermé : l'appelant
     * refuse). `pourLignes()` n'est pas modifiée.
     *
     * @param  list<string>  $slugs
     * @return array<string, bool>
     *
     * @throws RuntimeException
     */
    public function profilsOpposes(string $workspaceId, array $slugs): array
    {
        $sortie = [];
        $parEmpreinte = []; // empreinte => list<profil reçu>
        foreach ($slugs as $profil) {
            $profil = (string) $profil;
            $slug = LinkedinSlug::normalize($profil);
            if ($slug === null) {
                $sortie[$profil] = true;

                continue;
            }
            $sortie[$profil] = false;
            $parEmpreinte[RegistreOppositionLinkedin::empreinte($slug)][] = $profil;
        }
        if ($parEmpreinte === []) {
            return $sortie;
        }

        try {
            $presentes = WorkspaceContext::run($workspaceId, static fn () => DB::table('envoi_oppositions_linkedin')
                ->where('workspace_id', $workspaceId)->whereIn('empreinte', array_keys($parEmpreinte))->pluck('empreinte')->all());
        } catch (QueryException $e) {
            // Le message SQL embarque les valeurs liées (empreintes) : jamais propagé.
            throw new ErreurDeLaBase('Registre d’opposition LinkedIn illisible.', CodeErreurSql::de($e));
        }
        foreach ($presentes as $e) {
            foreach ($parEmpreinte[trim((string) $e)] ?? [] as $profil) {
                $sortie[$profil] = true;
            }
        }

        return $sortie;
    }

    /**
     * Parmi ces liens, ceux dont le profil est opposé : la personne est alors opposée PARTOUT (envoi, audiences, exports), pas seulement sur
     * LinkedIn. À l'inverse de {@see self::profilsOpposes()}, un lien illisible (page d'entreprise…) n'est la preuve d'aucun refus.
     *
     * @template K of array-key
     *
     * @param  array<K, mixed>  $liens
     * @return array<K, true>
     *
     * @throws RuntimeException registre illisible
     */
    public function liensRefuses(string $workspaceId, array $liens): array
    {
        $lisibles = array_filter($liens, static fn (mixed $l): bool => is_string($l) && LinkedinSlug::normalize($l) !== null);
        $opposes = $lisibles === [] ? [] : $this->profilsOpposes($workspaceId, array_values($lisibles));

        return array_map(static fn (): bool => true, array_filter($lisibles, static fn (string $l): bool => $opposes[$l] ?? true));
    }

    /**
     * Le jour et l'heure (UTC, « 2026-01-31T10:00:00.000000 ») du DERNIER refus de chaque adresse et de chaque profil, dans les registres que lisent
     * {@see self::pourLignes()} (`sansRebondsDurs`) et {@see self::profilsOpposes()}. Null : aucun refus daté. Un registre peut ne garder que la seconde, ou que
     * la première inscription. LECTURE SEULE, DEUX requêtes.
     *
     * @template K of array-key
     * @template L of array-key
     *
     * @param  array<K, ?string>  $adresses
     * @param  array<L, ?string>  $liens
     * @return array{adresses: array<K, ?string>, liens: array<L, ?string>}
     */
    public function derniersRefus(string $workspaceId, array $adresses, array $liens = []): array
    {
        $formes = [];
        $cles = ['adresses' => [], 'liens' => []]; // clé de l'appelant => clés cherchées, préfixées par leur sorte
        foreach ($adresses as $cle => $adresse) {
            $cles['adresses'][$cle] = [];
            foreach (trim((string) $adresse) === '' ? [] : FormesAdresse::variantes((string) $adresse) as $forme) {
                $formes[] = $forme;
                array_push($cles['adresses'][$cle], 'a' . ListeSuppression::empreinte($forme), 'r' . $forme);
                foreach (self::domainesEtParents($forme) as $domaine) {
                    $cles['adresses'][$cle][] = 'd' . RegistreOppositionManuel::empreinte($domaine);
                }
            }
        }
        foreach ($liens as $cle => $lien) {
            $slug = LinkedinSlug::normalize((string) $lien);
            $cles['liens'][$cle] = $slug === null ? [] : ['l' . RegistreOppositionLinkedin::empreinte($slug)];
        }
        $cherchees = array_merge([], ...array_values($cles['adresses']), ...array_values($cles['liens']));
        $dates = [];
        if ($cherchees !== []) {
            $de = static fn (string $sorte): string => '{' . implode(',', array_unique(array_map(static fn (string $c): string => substr($c, 1), array_filter($cherchees, static fn (string $c): bool => $c[0] === $sorte)))) . '}';
            $rebonds = implode(', ', array_map(static fn (string $r): string => DB::getPdo()->quote($r), ListeSuppression::FERMENT_L_ADRESSE_SEULE));
            foreach (DB::select(
                "SELECT cle, to_char(max(le) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') AS le FROM (
                    SELECT 'a' || empreinte_adresse::text AS cle, enregistree_le AS le FROM envoi_oppositions WHERE workspace_id = ? AND empreinte_adresse = ANY(?::bpchar[])
                    UNION ALL SELECT 'a' || email_hash, created_at FROM opt_out WHERE scope IN ('business', 'lettre', 'reseau') AND email_hash = ANY(?::text[])
                    UNION ALL SELECT 'a' || email_hash, opposition_at FROM personnes WHERE workspace_id = ? AND opposition_at IS NOT NULL AND email_hash = ANY(?::text[])
                    UNION ALL SELECT 'a' || email_hash, last_seen_at FROM email_suppressions WHERE scope = 'business' AND reason NOT IN ({$rebonds}) AND email_hash = ANY(?::text[])
                    UNION ALL SELECT left(portee, 1) || empreinte, cree_le FROM envoi_oppositions_registre WHERE workspace_id = ?
                        AND ((portee = 'adresse' AND empreinte = ANY(?::text[])) OR (portee = 'domaine' AND empreinte = ANY(?::text[])))
                    UNION ALL SELECT 'l' || empreinte, cree_le FROM envoi_oppositions_linkedin WHERE workspace_id = ? AND empreinte = ANY(?::text[])
                 ) AS refus GROUP BY cle",
                [$workspaceId, $a = $de('a'), $a, $workspaceId, $a, $a, $workspaceId, $a, $de('d'), $workspaceId, $de('l')],
            ) as $l) {
                $dates[$l->cle] = $l->le;
            }
        }
        foreach ($formes === [] ? [] : DB::table('rgpd_requests')->where('workspace_id', $workspaceId)->where('type', 'opposition') // à part : par adresse, comme `pourLignes()`
            ->whereNotIn('status', ['rejected', 'expired'])->whereIn('subject_email', self::casses($formes))
            ->get(['subject_email', DB::raw("to_char(requested_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US') AS le")]) as $l) {
            $cle = 'r' . mb_strtolower(trim((string) $l->subject_email));
            $dates[$cle] = max($dates[$cle] ?? '', $l->le);
        }
        $dernier = static fn (array $c): ?string => max([null, ...array_values(array_intersect_key($dates, array_flip($c)))]);

        return ['adresses' => array_map($dernier, $cles['adresses']), 'liens' => array_map($dernier, $cles['liens'])];
    }

    /**
     * Une demande enregistrée avec une majuscule accentuée est la même adresse.
     *
     * @param  list<string>  $formes
     * @return list<string>
     */
    private static function casses(array $formes): array
    {
        return array_values(array_unique(array_merge([], ...array_map(FormesAdresse::casses(...), $formes))));
    }

    /** @return list<string> le domaine et ses parents (sans le TLD seul) */
    private static function domainesEtParents(string $adresse): array
    {
        $pos = strrpos($adresse, '@');
        $libelles = explode('.', rtrim($pos === false ? '' : substr($adresse, $pos + 1), '.'));
        $liste = [];
        while (count($libelles) >= 2 && $libelles[0] !== '') {
            $liste[] = implode('.', $libelles);
            array_shift($libelles);
        }

        return $liste;
    }
}
