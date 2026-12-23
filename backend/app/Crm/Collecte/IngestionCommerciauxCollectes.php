<?php

namespace App\Crm\Collecte;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * V2-03 / V2-04 — INGESTION des commerciaux collectés (`commerciaux_collectes` et `commerciaux_collectes_sources`).
 *
 * Par ligne reçue : normalisation (URL sans fragment, nom, téléphone en +33…, code postal → département), dédoublonnage
 * (1. même page du site, 2. même numéro dans l'espace), provenance (une source par page vue, liée au passage connu),
 * opposition respectée (un numéro opposé n'est JAMAIS gardé ; la fiche et sa page restent tracées).
 *
 * RIEN N'EST EFFACÉ NI REMPLACÉ : une fiche existante est seulement complétée. Aucune fusion ici (la fusion est un geste à
 * part, gardé en base). Aucun envoi, aucun appel. À appeler dans une transaction de l'appelant
 * ou seul : l'espace est posé par `WorkspaceContext`.
 *
 * PROPOSITIONS (V2-04) : un désaccord (nom, téléphone, code postal) ou un doublon possible (numéro détenu par une autre
 * fiche ; fiche nouvelle de même nom et code postal) est compté, signalé à `$signaler` APRÈS l'écriture du lot, et ouvert à la décision
 * d'une personne dans la transaction du lot (`PropositionsCommerciaux`) : la fiche, elle, ne change pas. Les compteurs disent ce qui a été
 * CONSTATÉ à ce passage ; la file ne pose qu'une fois la même question. L'origine de chaque valeur est notée (`OriginesCommerciaux`).
 * Les valeurs signalées sont des données personnelles : l'appelant ne les journalise pas.
 *
 * Hypothèses : la région n'est pas déduite (pas de référentiel dans le code) ; une opposition est cherchée dans `opt_out`
 * (empreinte HMAC, toutes portées) sous toutes les formes du numéro. Clé d'empreinte absente → exception (on n'ingère pas un
 * numéro que l'on ne sait pas contrôler).
 */
final class IngestionCommerciauxCollectes
{
    /**
     * @param  list<array<string, mixed>>  $lot  url, nom?, telephone?, code_postal?, moteur?, clic_utilise?, empreinte_page?, passage_id?
     * @param  (Closure(array<string, string>): void)|null  $signaler  reçoit `{type: conflit, commercial_id, champ, valeur_proposee}`
     *                                                                 ou `{type: fusion, commercial_id, autre_id, motif}`
     * @return array{crees: int, mis_a_jour: int, rattaches: int, rejetes: int, opposes: int, conflits: int, fusions_proposees: int}
     */
    public function recevoir(string $workspaceId, string $siteId, array $lot, ?Closure $signaler = null): array
    {
        $bilan = ['crees' => 0, 'mis_a_jour' => 0, 'rattaches' => 0, 'rejetes' => 0, 'opposes' => 0, 'conflits' => 0, 'fusions_proposees' => 0];
        $propositions = [];

        $resultat = WorkspaceContext::run($workspaceId, function () use ($workspaceId, $siteId, $lot, $bilan, &$propositions) {
            if (DB::table('collecte_sites')->where('workspace_id', $workspaceId)->where('id', $siteId)->doesntExist()) {
                throw new InvalidArgumentException('Site de collecte inconnu pour cet espace.');
            }

            return DB::transaction(function () use ($workspaceId, $siteId, $lot, $bilan, &$propositions) {
                // Un seul lot à la fois par ESPACE (le numéro se dédoublonne dans l'espace, pas par site) ; verrou levé en fin de transaction.
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerciaux_collectes:' . $workspaceId]);
                foreach ($lot as $ligne) {
                    $url = self::url($ligne['url'] ?? null);
                    if ($url === null) {
                        $bilan['rejetes']++;

                        continue;
                    }
                    try {
                        // Transaction imbriquée (point de sauvegarde) : un refus de la garde n'annule que sa ligne, pas le lot.
                        $signalees = DB::transaction(function () use ($workspaceId, $siteId, $url, $ligne, &$bilan): array {
                            return $this->une($workspaceId, $siteId, $url, $ligne, $bilan);
                        });
                        // Comptées seulement si la ligne a tenu (point de sauvegarde validé).
                        foreach ($signalees as $p) {
                            $bilan[$p['type'] === 'conflit' ? 'conflits' : 'fusions_proposees']++;
                            $propositions[] = $p;
                        }
                    } catch (QueryException $e) {
                        if (($e->errorInfo[0] ?? null) !== 'CC001') {
                            throw $e;
                        }
                        $bilan['opposes']++;
                    }
                }

                return $bilan;
            });
        });

        if ($signaler !== null) {
            array_map($signaler, $propositions);
        }

        return $resultat;
    }

    /** Registre des oppositions de la base (garde V2-01) : ce téléphone ou cette url a-t-il déjà été opposé ou effacé dans l'espace ? */
    private function registreOppose(string $ws, ?string $tel, ?string $url): bool
    {
        return (bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?, ?, ?) AS o', [$ws, $tel, $url])->o;
    }

    /**
     * @param  array<string, mixed>  $ligne
     * @param  array{crees: int, mis_a_jour: int, rattaches: int, rejetes: int, opposes: int, conflits: int, fusions_proposees: int}  $bilan
     * @return list<array<string, string>> conflits et fusions à proposer pour cette ligne
     */
    private function une(string $ws, string $site, string $url, array $ligne, array &$bilan): array
    {
        $propositions = [];
        $tel = NormaliseurTelephone::internationale(is_string($ligne['telephone'] ?? null) ? $ligne['telephone'] : null);
        if ($tel !== null && self::numeroOppose($ligne['telephone'])) {
            $tel = null;
            $bilan['opposes']++;
        }
        if ($this->registreOppose($ws, $tel, $url)) {
            $bilan['opposes']++;

            return [];
        }
        $id = (string) Str::uuid();
        $cp = is_string($ligne['code_postal'] ?? null) && preg_match('/^\d{5}$/', trim($ligne['code_postal'])) === 1 ? trim($ligne['code_postal']) : null;
        $champs = [
            'nom' => self::nom($ligne['nom'] ?? null),
            'telephone' => $tel,
            'code_postal' => $cp,
            'departement' => $cp === null ? null : self::departement($cp),
            'empreinte_page' => is_string($ligne['empreinte_page'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $ligne['empreinte_page']) === 1 ? $ligne['empreinte_page'] : null,
        ];
        $moteur = ($ligne['moteur'] ?? 'http') === 'navigateur' ? 'navigateur' : 'http';
        $clic = (bool) ($ligne['clic_utilise'] ?? false);

        $existant = $this->trouver($ws, $site, $url, $tel);
        $parPage = $existant !== null && $existant->site_id === $site && $existant->url === $url;

        if ($existant === null) {
            $ligneNeuve = ['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => $url, 'moteur' => $moteur, 'clic_utilise' => $clic] + $champs;
            // Filet si une autre session a gagné malgré le verrou : on ne lève pas, on relit.
            if (DB::table('commerciaux_collectes')->insertOrIgnore($ligneNeuve) === 1) {
                $bilan['crees']++;
                $existant = null;
            } else {
                $existant = $this->trouver($ws, $site, $url, $tel);
                if ($existant === null) {
                    // Conflit que l'on ne sait pas relire : on ne devine pas, la ligne est rejetée.
                    $bilan['rejetes']++;

                    return [];
                } else {
                    $parPage = $existant->site_id === $site && $existant->url === $url;
                }
            }
        }
        if ($existant === null) {
            $propositions = $this->homonymes($ws, $id, $champs['nom'], $cp);
        } else {
            if ($existant->oppose_le !== null || $existant->efface_le !== null) {
                // Fiche opposée ou effacée : rien n'est écrit, pas même une source.
                $bilan['opposes']++;

                return [];
            }
            $id = $existant->id;
            $propositions = $this->desaccords($ws, $existant, $champs);
            $maj = ['modifie_le' => now(), 'absente_depuis' => null];
            // Un code postal refusé (en désaccord) ne donne pas non plus son département.
            $aCompleter = $existant->code_postal !== null && $cp !== $existant->code_postal ? ['departement' => null] + $champs : $champs;
            foreach ($aCompleter as $k => $v) {
                if ($v !== null && $existant->{$k} === null && ! ($k === 'telephone' && (DB::table('commerciaux_collectes')->where('workspace_id', $ws)->where('telephone', $v)->where('id', '!=', $id)->exists() || $this->registreOppose($ws, $v, null)))) {
                    $maj[$k] = $v;
                }
            }
            if ($parPage) {
                $maj += ['moteur' => $moteur, 'clic_utilise' => $clic];
                $bilan['mis_a_jour']++;
            } else {
                $bilan['rattaches']++;
            }
            DB::table('commerciaux_collectes')->where('id', $id)->update($maj);
        }

        $passage = is_string($ligne['passage_id'] ?? null) && Str::isUuid($ligne['passage_id'])
            && DB::table('collecte_passages')->where('workspace_id', $ws)->where('id', $ligne['passage_id'])->exists() ? $ligne['passage_id'] : null;
        DB::statement(
            'INSERT INTO commerciaux_collectes_sources (id, workspace_id, commercial_id, site_id, url, passage_id) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (commercial_id, site_id, url) DO NOTHING',
            [(string) Str::uuid(), $ws, $id, $site, $url, $passage],
        );
        $source = (string) DB::table('commerciaux_collectes_sources')->where('commercial_id', $id)->where('site_id', $site)->where('url', $url)->value('id');
        $valeurs = OriginesCommerciaux::noter($ws, $id, $champs, ['source_id' => $source, 'passage_id' => $passage]);
        PropositionsCommerciaux::ouvrir($ws, $propositions, $valeurs);

        return $propositions;
    }

    /**
     * Fiche connue : valeurs différentes (jamais écrites) et numéro détenu par une autre fiche (fusion à décider).
     *
     * @param  array<string, ?string>  $champs
     * @return list<array<string, string>>
     */
    private function desaccords(string $ws, \stdClass $fiche, array $champs): array
    {
        $propositions = [];
        foreach (['nom', 'telephone', 'code_postal'] as $champ) {
            $recue = $champs[$champ];
            if ($recue !== null && $fiche->{$champ} !== null && mb_strtolower($recue) !== mb_strtolower($fiche->{$champ})) {
                $propositions[] = ['type' => 'conflit', 'commercial_id' => $fiche->id, 'champ' => $champ, 'valeur_proposee' => $recue];
            }
        }
        $tel = $champs['telephone'];
        if ($tel === null || $tel === $fiche->telephone) {
            return $propositions;
        }
        $base = fn () => DB::table('commerciaux_collectes')->where('workspace_id', $ws);
        $autre = $base()->where('telephone', $tel)->where('id', '!=', $fiche->id)->first();
        for ($i = 0; $autre !== null && $autre->fusionnee_dans !== null && $i < 50; $i++) {
            $autre = $base()->where('id', $autre->fusionnee_dans)->first();
        }
        if ($autre !== null && $autre->id !== $fiche->id && $autre->oppose_le === null && $autre->efface_le === null) {
            $propositions[] = ['type' => 'fusion', 'commercial_id' => $fiche->id, 'autre_id' => $autre->id, 'motif' => 'meme_telephone'];
        }

        return $propositions;
    }

    /** @return list<array<string, string>> fiche nouvelle : la plus ancienne fiche vivante de même nom et même code postal. */
    private function homonymes(string $ws, string $id, ?string $nom, ?string $cp): array
    {
        if ($nom === null || $cp === null) {
            return [];
        }
        $autre = DB::table('commerciaux_collectes')->where('workspace_id', $ws)->where('id', '!=', $id)->where('code_postal', $cp)
            ->whereNull('fusionnee_dans')->whereNull('oppose_le')->whereNull('efface_le')
            ->whereRaw('lower(nom) = lower(?)', [$nom])->orderBy('first_info_at')->orderBy('id')->value('id');

        return $autre === null ? [] : [['type' => 'fusion', 'commercial_id' => $id, 'autre_id' => $autre, 'motif' => 'meme_nom_code_postal']];
    }

    /**
     * Fiche connue : même page du site, sinon même numéro dans l'espace ; on rejoint la survivante d'une fusion (même espace).
     */
    private function trouver(string $ws, string $site, string $url, ?string $tel): ?\stdClass
    {
        $base = fn () => DB::table('commerciaux_collectes')->where('workspace_id', $ws);
        $existant = $base()->where('site_id', $site)->where('url', $url)->first();
        if ($existant === null && $tel !== null) {
            $existant = $base()->where('telephone', $tel)->first();
        }
        for ($i = 0; $existant !== null && $existant->fusionnee_dans !== null && $i < 50; $i++) {
            $existant = $base()->where('id', $existant->fusionnee_dans)->first();
        }

        return $existant;
    }

    /** Le numéro, sous toutes ses formes, figure-t-il dans le registre d'oppositions ? */
    public static function numeroOppose(string $brut): bool
    {
        $cle = config('crm.provenance_tiers.cle_empreinte_telephone');
        if (! is_string($cle) || strlen($cle) < EmpreinteTelephone::LONGUEUR_MINIMALE_CLE) {
            throw new RuntimeException('Clé d\'empreinte des téléphones absente : ingestion refusée.');
        }
        $empreintes = NormaliseurTelephone::empreintesARechercher($brut);

        if ($empreintes !== [] && DB::table('opt_out')->whereIn('phone_hash', $empreintes)->exists()) {
            return true;
        }

        // Opposition inscrite en clair (SiteGdprService::optOutTelephone) : on compare les chiffres seuls.
        $variantes = self::variantesChiffres($brut);

        return $variantes !== [] && DB::table('opt_out')->whereNotNull('phone')
            ->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($variantes), '?')) . ')', $variantes)
            ->exists();
    }

    /** @return list<string> chiffres seuls : forme saisie, 0X, 33X, 0033X, 330X et indicatifs d'outre-mer. */
    private static function variantesChiffres(string $brut): array
    {
        $v = ListeSuppression::variantesTelephone($brut);
        $national = NormaliseurTelephone::normaliser($brut);
        if ($national !== null) {
            $reste = substr($national, 1);
            $v = array_merge($v, ListeSuppression::variantesTelephone($national), [$national, '33' . $reste, '0033' . $reste]);
            $international = NormaliseurTelephone::internationale($brut);
            if ($international !== null) {
                $chiffres = (string) preg_replace('/\D/', '', $international);
                $v = array_merge($v, [$chiffres, '00' . $chiffres]);
            }
        }

        return array_values(array_unique(array_filter($v, static fn (string $x): bool => $x !== '')));
    }

    private static function url(mixed $brut): ?string
    {
        if (! is_string($brut)) {
            return null;
        }
        $p = parse_url(trim($brut));
        if ($p === false || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) {
            return null;
        }
        $url = strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '')
            . ($p['path'] ?? '') . (isset($p['query']) ? '?' . $p['query'] : '');

        return strlen($url) <= 2048 && preg_match('/^https?:\/\/[^\s]+$/', $url) === 1 ? $url : null;
    }

    private static function nom(mixed $brut): ?string
    {
        if (! is_string($brut)) {
            return null;
        }
        $nom = trim((string) preg_replace('/\s+/u', ' ', $brut));

        return $nom === '' ? null : mb_substr($nom, 0, 200);
    }

    /** Département déduit d'un code postal, null s'il n'en donne pas un connu. */
    public static function departement(string $cp): ?string
    {
        $d = match (true) {
            str_starts_with($cp, '200'), str_starts_with($cp, '201') => '2A',
            str_starts_with($cp, '20') => '2B',
            str_starts_with($cp, '97') => substr($cp, 0, 3),
            default => substr($cp, 0, 2),
        };

        return preg_match('/^(0[1-9]|1[0-9]|2[1-9]|[3-8][0-9]|9[0-5]|2A|2B|97[1-6])$/', $d) === 1 ? $d : null;
    }
}
