<?php

namespace App\Crm\Collecte;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V2-04 (reste) — désaccords et doublons des commerciaux collectés : la collecte PROPOSE, une personne DÉCIDE.
 *
 * Même règle que `App\Crm\Propositions\Propositions` (entreprises et personnes), qui ne peut pas porter ces fiches (identifiants
 * numériques, types fermés en base) : « comparer puis écrire » avec l'empreinte de ce que l'écran a montré, décision définitive.
 *
 *  - Une valeur saisie à la main gagne toujours : aucun désaccord n'est ouvert contre elle, et la saisir ferme ceux qui attendaient.
 *  - Une opposition gagne toujours : fiche opposée ou effacée = ni montrée, ni décidable ; numéro opposé = jamais repris. Un numéro proposé
 *    d'une personne opposée (appel, SMS) est opposé partout ailleurs, même écarté ; seule sa fiche peut le reprendre, et elle reste fermée.
 *  - Une question déjà posée n'est pas reposée (même valeur déjà proposée, déjà remplacée, ou portée par un doublon déjà rattaché).
 *  - Un numéro détenu par une autre fiche n'est pas un désaccord (l'espace n'admet un numéro qu'une fois) : c'est un doublon possible.
 */
final class PropositionsCommerciaux
{
    public const CHOIX = ['garder', 'remplacer', 'fusionner', 'distinctes', 'plus_tard'];

    private const T = 'commerciaux_collectes_propositions';

    /** Le même verrou que l'ingestion : décisions et collecte se suivent, par espace. Levé en fin de transaction. */
    public static function verrouillerEspace(string $espace): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerciaux_collectes:' . $espace]);
    }

    /**
     * Ouvre ce que l'ingestion a signalé pour une ligne (dans SA transaction).
     *
     * @param  list<array<string, string>>  $signalees
     * @param  array<string, int>  $valeurs  champ → ligne d'origine de la valeur reçue
     */
    public static function ouvrir(string $espace, array $signalees, array $valeurs): void
    {
        foreach ($signalees as $p) {
            if ($p['type'] === 'fusion') {
                DB::table(self::T)->insertOrIgnore(['workspace_id' => $espace, 'type' => 'fusion', 'commercial_id' => $p['commercial_id'], 'autre_id' => $p['autre_id'], 'motif' => $p['motif']]);
            } elseif (isset($valeurs[$p['champ']]) && ! self::dejaTranchee($espace, $p['commercial_id'], $p['champ'], $p['valeur_proposee'])) {
                DB::table(self::T)->insertOrIgnore(['workspace_id' => $espace, 'type' => 'conflit', 'commercial_id' => $p['commercial_id'], 'champ' => $p['champ'], 'valeur_id' => $valeurs[$p['champ']]]);
            }
        }
    }

    private static function dejaTranchee(string $espace, string $fiche, string $champ, string $valeur): bool
    {
        $fiches = fn (): Builder => DB::table('commerciaux_collectes')->where('workspace_id', $espace);
        $actuelle = $fiches()->where('id', $fiche)->value($champ);

        return ($champ === 'telephone' && $fiches()->where('telephone', $valeur)->where('id', '!=', $fiche)->exists())
            || $fiches()->where('fusionnee_dans', $fiche)->whereRaw("lower({$champ}) = lower(?)", [$valeur])->exists()
            || DB::table('commerciaux_collectes_historique')->where('workspace_id', $espace)->where('commercial_id', $fiche)->where('champ', $champ)->whereRaw('lower(valeur) = lower(?)', [$valeur])->exists()
            || DB::table(self::T . ' as p')->join('commerciaux_collectes_valeurs as v', 'v.id', '=', 'p.valeur_id')->where('p.workspace_id', $espace)
                ->where('p.commercial_id', $fiche)->where('p.champ', $champ)->whereRaw('lower(v.valeur) = lower(?)', [$valeur])->exists()
            || (is_string($actuelle) && OriginesCommerciaux::estManuelle($espace, $fiche, $champ, $actuelle));
    }

    /**
     * Une saisie à la main a tranché : les désaccords en attente sur ces champs n'ont plus d'objet.
     *
     * @param  list<string>  $champs
     */
    public static function fermer(string $espace, string $fiche, array $champs, ?string $par): void
    {
        DB::table(self::T)->where('workspace_id', $espace)->where('commercial_id', $fiche)->where('statut', 'en_attente')->whereIn('champ', $champs)
            ->update(self::decision('caduque', $par));
    }

    /** Après un rattachement : la paire est tranchée, les doublons possibles avec une AUTRE fiche passent à la fiche principale. */
    public static function suivreRattachement(string $espace, string $doublon, string $principale, ?string $par): void
    {
        $du = fn (): Builder => DB::table(self::T)->where('workspace_id', $espace)->where('statut', 'en_attente')
            ->where(fn ($q) => $q->where('commercial_id', $doublon)->orWhere('autre_id', $doublon));
        $du()->where('type', 'fusion')->where(fn ($q) => $q->where('commercial_id', $principale)->orWhere('autre_id', $principale))
            ->update(['retenu_id' => $principale] + self::decision('fusionnee', $par));
        foreach ($du()->where('type', 'fusion')->orderBy('id')->get(['commercial_id', 'autre_id', 'motif']) as $p) {
            DB::table(self::T)->insertOrIgnore(['workspace_id' => $espace, 'type' => 'fusion', 'commercial_id' => $principale,
                'autre_id' => $p->commercial_id === $doublon ? $p->autre_id : $p->commercial_id, 'motif' => $p->motif]);
        }
        $du()->update(self::decision('caduque', $par));
    }

    /** Les propositions qu'une personne peut trancher : fiches vivantes, non opposées, de cet espace. */
    public static function enAttente(string $espace, ?string $fiche = null): Builder
    {
        $vivante = fn (string $t): \Closure => fn ($j) => $j->on("{$t}.id", '=', $t === 'c' ? 'p.commercial_id' : 'p.autre_id')->on("{$t}.workspace_id", '=', 'p.workspace_id')
            ->whereNull("{$t}.fusionnee_dans")->whereNull("{$t}.oppose_le")->whereNull("{$t}.efface_le");

        return DB::table(self::T . ' as p')->join('commerciaux_collectes as c', $vivante('c'))->leftJoin('commerciaux_collectes as a', $vivante('a'))
            ->where('p.workspace_id', $espace)->where('p.statut', 'en_attente')->where(fn ($q) => $q->where('p.type', 'conflit')->orWhereNotNull('a.id'))
            ->when($fiche !== null, fn ($q) => $q->where(fn ($w) => $w->where('p.commercial_id', $fiche)->orWhere('p.autre_id', $fiche)));
    }

    /** Ce que l'écran montre, en empreinte (à clé : elle ne permet pas de retrouver un numéro masqué). */
    public static function empreinte(stdClass $proposition, stdClass $fiche, ?stdClass $autre): string
    {
        $etat = fn (stdClass $f): array => [$f->id, $f->nom, $f->telephone, $f->code_postal];
        $vu = $autre === null ? [$fiche->id, $proposition->champ, $fiche->{$proposition->champ}] : [$etat($fiche), $etat($autre)];

        return hash_hmac('sha256', json_encode([(int) $proposition->id, $vu], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }

    /**
     * Applique UNE décision, dans une transaction que l'appelant ouvre (son journal y est écrit aussi).
     *
     * @return array{statut: string, prospect_id: string}
     *
     * @throws DecisionRefusee rien n'est écrit
     * @throws QueryException CC001 (page ou numéro opposé) ou numéro déjà pris : l'appelant annule et le dit
     */
    public static function decider(string $espace, int $id, string $choix, ?string $empreinte, ?string $principale, ?string $par, bool $voitLesNumeros): array
    {
        self::verrouillerEspace($espace);
        $p = DB::table(self::T)->where('workspace_id', $espace)->where('id', $id)->first() ?? throw new DecisionRefusee('Proposition introuvable.', 404);
        // Fiches d'abord (ordre des identifiants), proposition ensuite : le même ordre que la correction à la main.
        $fiches = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->whereIn('id', array_filter([$p->commercial_id, $p->autre_id]))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $p = DB::table(self::T)->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first() ?? throw new DecisionRefusee('Proposition introuvable.', 404);
        if ($p->statut !== 'en_attente') {
            throw new DecisionRefusee('Cette question est déjà tranchée : rien n\'a été changé une seconde fois.');
        }
        foreach ($fiches as $f) {
            if ($f->fusionnee_dans !== null || $f->oppose_le !== null || $f->efface_le !== null) {
                throw new DecisionRefusee('Cette fiche a été opposée, effacée ou rattachée depuis : il n\'y a plus rien à décider.');
            }
        }
        if (! in_array($choix, $p->type === 'conflit' ? ['garder', 'remplacer', 'plus_tard'] : ['fusionner', 'distinctes', 'plus_tard'], true)) {
            throw new DecisionRefusee('Cette réponse ne correspond pas à la question.', 422);
        }
        $fiche = $fiches->get($p->commercial_id) ?? throw new DecisionRefusee('Fiche introuvable.', 404);
        $q = DB::table(self::T)->where('id', $id);
        if ($choix === 'plus_tard') {
            $q->update(['reporte_le' => DB::raw('now()')]);

            return ['statut' => 'en_attente', 'prospect_id' => $fiche->id];
        }
        if ($p->champ === 'telephone' && ! $voitLesNumeros) {
            throw new DecisionRefusee('Votre compte ne voit pas les numéros en entier : demandez à une personne qui y a accès.', 403);
        }
        if (! hash_equals(self::empreinte($p, $fiche, $p->autre_id === null ? null : $fiches->get($p->autre_id)), (string) $empreinte)) {
            throw new DecisionRefusee('La fiche a changé depuis l\'affichage : relisez-la, puis décidez.');
        }
        if ($choix === 'fusionner') {
            $doublon = match ($principale) {
                $p->commercial_id => $p->autre_id,
                $p->autre_id => $p->commercial_id,
                default => throw new DecisionRefusee('Choisissez la fiche à garder, parmi les deux.', 422),
            };
            EcritureProspect::rattacher($espace, $doublon, (string) $principale, $par); // fiches déjà verrouillées et vérifiées ; pose aussi la décision

            return ['statut' => 'fusionnee', 'prospect_id' => (string) $principale];
        }
        if ($choix === 'remplacer') {
            self::remplacer($espace, $p, $fiche);
        }
        $statut = ['garder' => 'gardee', 'remplacer' => 'remplacee', 'distinctes' => 'distinctes'][$choix];
        $q->update(self::decision($statut, $par));

        return ['statut' => $statut, 'prospect_id' => $fiche->id];
    }

    private static function remplacer(string $espace, stdClass $p, stdClass $fiche): void
    {
        $valeur = (string) DB::table('commerciaux_collectes_valeurs')->where('workspace_id', $espace)->where('id', $p->valeur_id)->value('valeur');
        $actuelle = $fiche->{$p->champ};
        if (is_string($actuelle) && OriginesCommerciaux::estManuelle($espace, $fiche->id, $p->champ, $actuelle)) {
            throw new DecisionRefusee('La valeur actuelle a été saisie à la main : elle ne se remplace que depuis la fiche.');
        }
        $maj = [$p->champ => $valeur];
        if ($p->champ === 'code_postal') {
            // Le département suit le code postal, sauf s'il a été saisi à la main.
            $departement = IngestionCommerciauxCollectes::departement($valeur);
            if ($departement !== null && ($fiche->departement === null || ! OriginesCommerciaux::estManuelle($espace, $fiche->id, 'departement', $fiche->departement))) {
                $maj['departement'] = $departement;
            }
        }
        if ($p->champ === 'telephone') {
            EcritureProspect::exigerControle();
            // Vu sur les pages de cette personne opposée : la reprise reste possible, sa fiche reste fermée. Toute autre raison refuse.
            if (NumeroOppose::parmi($espace, [$valeur], (string) $fiche->id)) {
                throw new DecisionRefusee('Ce numéro est opposé : il ne peut pas être repris.');
            }
        }
        EcritureProspect::corriger($espace, $fiche, $maj);
    }

    /** @return array<string, mixed> */
    private static function decision(string $statut, ?string $par): array
    {
        return ['statut' => $statut, 'decide_par' => $par, 'decide_le' => DB::raw('now()')];
    }
}
