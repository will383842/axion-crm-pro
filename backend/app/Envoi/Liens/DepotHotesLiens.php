<?php

namespace App\Envoi\Liens;

use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ENV-L5B — hôtes de liens surveillés (`envoi_liens_hotes`, un état par espace) et leur journal (`envoi_liens_controles`, ajout seul).
 * Toute lecture filtre l'espace. Une mise en liste suspend ; seule `reprendre()` (geste humain) lève une suspension.
 */
final class DepotHotesLiens
{
    public const ENCORE_LISTE = 'encore_liste';

    public const PAS_SUSPENDU = 'pas_suspendu';

    /** Trois passages : au-delà, le dernier résultat favorable ne vaut plus et les messages attendent. */
    private const TOLERANCE_LISTES_MIN = 45;

    private const TOLERANCE_SONDE_MIN = 170;

    /** Un hôte qu'aucune séquence active ni aucun départ ne porte plus sort des contrôles (jamais de la table). */
    private const VU_DEPUIS_JOURS = 90;

    private const COLONNES = ['id', 'hote', 'liste_statut', 'liste_zone', 'liste_controle_le', 'non_liste_le', 'suspendu_le', 'suspension_motif',
        'sonde_statut', 'sonde_detail', 'sonde_controle_le', 'repris_le', 'repris_par'];

    /** Le déploiement remplace le code AVANT `migrate` : sans la table, la surveillance n'existe pas encore. */
    public static function pret(): bool
    {
        return Schema::hasTable('envoi_liens_hotes') && Schema::hasTable('envoi_liens_controles');
    }

    /**
     * Ce que l'état des hôtes impose à un message.
     *
     * @param  list<string>  $liens  hôtes des liens
     * @param  list<string>  $nus  domaines écrits sans lien : seule une suspension les concerne
     * @return array{suspendus: list<string>, injoignables: list<string>, a_verifier: list<string>}
     */
    public function etat(string $ws, array $liens, array $nus): array
    {
        $vide = ['suspendus' => [], 'injoignables' => [], 'a_verifier' => []];
        $tous = array_values(array_unique([...$liens, ...$nus]));
        if ($tous === [] || ! self::pret()) {
            return $vide;
        }
        $listes = config('envoi.liens.surveillance_active') === true;
        $sonde = config('envoi.liens.sonde_active') === true;
        $lignes = DB::table('envoi_liens_hotes')->where('workspace_id', $ws)
            ->whereIn('hote', array_values(array_unique(array_merge(...array_map(self::avecParents(...), $tous)))))
            ->get(['hote', 'suspendu_le', 'non_liste_le', 'joignable_le', 'sonde_statut'])->keyBy('hote');
        $r = $vide;
        foreach ($tous as $hote) {
            foreach (self::avecParents($hote) as $nom) {
                if (($lignes[$nom]->suspendu_le ?? null) !== null) {
                    $r['suspendus'][] = $hote;
                    break;
                }
            }
        }
        foreach ($liens as $hote) {
            if (! self::valide($hote)) {
                continue; // adresse IP ou hôte illisible : déjà bloquant pour `ControleurLiens`
            }
            $l = $lignes[$hote] ?? null;
            $injoignable = $sonde && $l !== null && $l->sonde_statut === 'injoignable';
            if ($injoignable) {
                $r['injoignables'][] = $hote;
            }
            if (($listes && ! self::recent($l?->non_liste_le, self::TOLERANCE_LISTES_MIN))
                || ($sonde && ! $injoignable && ! self::recent($l?->joignable_le, self::TOLERANCE_SONDE_MIN))) {
                $r['a_verifier'][] = $hote;
            }
        }

        return array_map(fn (array $h) => array_values(array_unique($h)), $r);
    }

    /** @param  list<string>  $hotes  noms non valables ignorés ; un hôte connu est seulement marqué « vu » */
    public function enregistrer(string $ws, array $hotes): void
    {
        $lignes = array_map(
            fn (string $h) => ['workspace_id' => $ws, 'hote' => $h, 'vu_le' => now()->format('c')],
            array_values(array_unique(array_filter($hotes, self::valide(...)))),
        );
        if ($lignes !== [] && self::pret()) {
            DB::table('envoi_liens_hotes')->upsert($lignes, ['workspace_id', 'hote'], ['vu_le']);
        }
    }

    /**
     * Inscrit le site principal et les hôtes des séquences actives de chaque espace d'envoi, puis rend les hôtes à contrôler.
     *
     * @return array<string, list<array{ws: string, id: int}>> hôte => ses lignes (un même hôte n'est contrôlé qu'une fois)
     */
    public function aControler(): array
    {
        $r = [];
        foreach (DB::table('workspaces')->pluck('id') as $ws) {
            $ws = (string) $ws;
            $lignes = WorkspaceContext::run($ws, function () use ($ws) {
                if (DB::table('envoi_domaines')->where('workspace_id', $ws)->exists()) {
                    $this->enregistrer($ws, [ControleurLiens::hote((string) config('envoi.liens.site_principal')), ...$this->hotesDesSequences($ws)]);
                }

                return DB::table('envoi_liens_hotes')->where('workspace_id', $ws)
                    ->where(fn ($q) => $q->where('vu_le', '>=', now()->subDays(self::VU_DEPUIS_JOURS)->format('c'))->orWhereNotNull('suspendu_le'))
                    ->orderBy('hote')->get(['id', 'hote']);
            });
            foreach ($lignes as $l) {
                $r[(string) $l->hote][] = ['ws' => $ws, 'id' => (int) $l->id];
            }
        }

        return $r;
    }

    /** Résultat d'un contrôle de listes. Une mise en liste suspend l'hôte dans la même transaction ; l'alerte part à la bascule seulement. */
    public function noterListe(string $ws, int $id, string $statut, ?string $detail): void
    {
        $suspendu = WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $id, $statut, $detail): ?string {
            $l = DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)->lockForUpdate()->first(['hote', 'suspendu_le']);
            if ($l === null) {
                return null;
            }
            $maj = ['liste_statut' => $statut, 'liste_zone' => $detail, 'liste_controle_le' => now()->format('c')];
            if ($statut === 'non_liste') {
                $maj['non_liste_le'] = now()->format('c');
            }
            $bascule = $statut === 'liste' && $l->suspendu_le === null;
            if ($bascule) {
                $maj += ['suspendu_le' => now()->format('c'), 'suspension_motif' => $detail];
            }
            DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)->update($maj);
            $this->tracer($ws, $id, 'listes', $statut, $detail);
            if ($bascule) {
                $this->tracer($ws, $id, 'suspension', 'suspendu', $detail);
            }

            return $bascule ? (string) $l->hote : null;
        }));
        if ($suspendu !== null) {
            Log::critical('[ENVOI] Hôte de lien sur liste noire : départ des messages qui le portent suspendu, reprise manuelle.', ['workspace_id' => $ws, 'hote' => $suspendu, 'liste' => $detail]);
            WorkspaceContext::run($ws, fn () => AuditLogger::log('envoi.liens.hote_suspendu', [
                'workspace_id' => $ws, 'resource_type' => 'envoi_lien_hote', 'resource_id' => $id, 'hote' => $suspendu, 'liste' => $detail,
            ]));
        }
    }

    /** @param  ?bool  $joignable  null = douteux (panne probable de notre côté) : le compteur d'échecs ne bouge pas */
    public function noterSonde(string $ws, int $id, ?bool $joignable, string $detail): void
    {
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $id, $joignable, $detail): void {
            $l = DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)->lockForUpdate()->first(['hote', 'sonde_statut', 'sonde_echecs']);
            if ($l === null) {
                return;
            }
            $echecs = match ($joignable) {
                true => 0, false => (int) $l->sonde_echecs + 1, null => (int) $l->sonde_echecs
            };
            $statut = match (true) {
                $joignable === true => 'joignable',
                $joignable === false && $echecs >= max(1, (int) config('envoi.liens.sonde_echecs_max')) => 'injoignable',
                default => 'douteux',
            };
            $maj = ['sonde_statut' => $statut, 'sonde_echecs' => $echecs, 'sonde_detail' => $detail, 'sonde_controle_le' => now()->format('c')];
            DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)
                ->update($maj + ($joignable === true ? ['joignable_le' => now()->format('c')] : []));
            $this->tracer($ws, $id, 'sonde', $statut, $detail);
            if ($statut === 'injoignable' && $l->sonde_statut !== 'injoignable') {
                Log::warning('envoi.lien_injoignable', ['workspace_id' => $ws, 'hote' => $l->hote, 'detail' => $detail]);
            }
        }));
    }

    /**
     * Lève une suspension : il faut un contrôle FAVORABLE postérieur à la suspension (sinon le passage suivant suspendrait de nouveau).
     * État et trace dans la même transaction.
     *
     * @return ?string null si repris, sinon le code du refus
     */
    public function reprendre(string $ws, int $id, string $auteur, string $motif): ?string
    {
        return DB::transaction(function () use ($ws, $id, $auteur, $motif): ?string {
            $l = DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)->lockForUpdate()->first();
            $refus = $l === null ? self::PAS_SUSPENDU : self::refusReprise($l);
            if ($refus !== null) {
                return $refus;
            }
            DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)
                ->update(['suspendu_le' => null, 'suspension_motif' => null, 'repris_le' => now()->format('c'), 'repris_par' => $auteur]);
            $this->tracer($ws, $id, 'reprise', 'repris', null, $auteur, $motif);

            return null;
        });
    }

    public static function refusReprise(\stdClass $l): ?string
    {
        return match (true) {
            $l->suspendu_le === null => self::PAS_SUSPENDU,
            $l->liste_statut === 'liste' || $l->non_liste_le === null || strtotime((string) $l->non_liste_le) <= strtotime((string) $l->suspendu_le) => self::ENCORE_LISTE,
            default => null,
        };
    }

    public function lire(string $ws, int $id): ?\stdClass
    {
        return DB::table('envoi_liens_hotes')->where('workspace_id', $ws)->where('id', $id)->first(self::COLONNES);
    }

    /** @return list<\stdClass> suspendus d'abord */
    public function lister(string $ws): array
    {
        return array_values(DB::table('envoi_liens_hotes')->where('workspace_id', $ws)
            ->orderByRaw('suspendu_le IS NULL')->orderBy('hote')->limit(500)->get(self::COLONNES)->all());
    }

    /** @return list<\stdClass> */
    public function controles(string $ws, int $id): array
    {
        return array_values(DB::table('envoi_liens_controles')->where('workspace_id', $ws)->where('hote_id', $id)->orderByDesc('id')->limit(100)
            ->get(['id', 'nature', 'resultat', 'detail', 'auteur', 'motif', 'controle_le'])->all());
    }

    /** Un nom de domaine complet, en ASCII (jamais une adresse IP ni un hôte illisible). */
    public static function valide(string $hote): bool
    {
        return strlen($hote) <= 253 && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+(?:xn--[a-z0-9-]+|[a-z]{2,63})$/', $hote) === 1;
    }

    /** @return list<string> l'hôte, puis ses domaines parents jusqu'à deux libellés */
    public static function avecParents(string $hote): array
    {
        $noms = [$hote];
        while (substr_count($hote, '.') > 1) {
            $noms[] = $hote = substr($hote, (int) strpos($hote, '.') + 1);
        }

        return $noms;
    }

    /** @return list<string> */
    private function hotesDesSequences(string $ws): array
    {
        $hotes = [];
        $corps = DB::table('envoi_sequence_etapes AS e')->join('envoi_sequences AS s', fn ($j) => $j->on('s.id', 'e.sequence_id')->on('s.workspace_id', 'e.workspace_id'))
            ->where('e.workspace_id', $ws)
            // Séquence en cours, ou pas encore remplie (campagne en préparation) : l'hôte est contrôlé AVANT le premier départ.
            ->whereRaw("(EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = e.workspace_id AND i.sequence_id = e.sequence_id AND i.statut = 'active')
                OR NOT EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = e.workspace_id AND i.sequence_id = e.sequence_id))")
            ->pluck('e.corps');
        foreach ($corps as $texte) {
            $hotes = [...$hotes, ...ControleurLiens::hotesDuTexte((string) $texte)['liens']];
        }

        return array_values(array_unique($hotes));
    }

    /** Un résultat inchangé n'est réécrit qu'une fois par heure. */
    private function tracer(string $ws, int $id, string $nature, string $resultat, ?string $detail, ?string $auteur = null, ?string $motif = null): void
    {
        if (in_array($nature, ['listes', 'sonde'], true)) {
            $d = DB::table('envoi_liens_controles')->where('workspace_id', $ws)->where('hote_id', $id)->where('nature', $nature)->orderByDesc('id')->first(['resultat', 'detail', 'controle_le']);
            if ($d !== null && $d->resultat === $resultat && $d->detail === $detail && now()->getTimestamp() - strtotime((string) $d->controle_le) < 3600) {
                return;
            }
        }
        DB::table('envoi_liens_controles')->insert([
            'workspace_id' => $ws, 'hote_id' => $id, 'nature' => $nature, 'resultat' => $resultat, 'detail' => $detail,
            'auteur' => $auteur, 'motif' => $motif, 'controle_le' => now()->format('c'),
        ]);
    }

    private static function recent(mixed $quand, int $minutes): bool
    {
        return $quand !== null && now()->getTimestamp() - strtotime((string) $quand) <= $minutes * 60;
    }
}
