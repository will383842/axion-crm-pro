<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\ReseauSegments\Criteres;
use App\Envoi\Campagnes\PopulationsDemandees;
use App\Envoi\Campagnes\SelectionApporteurs;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * V2-36c — constructeur de segments des apporteurs (K-quater). AUCUN ENVOI n'est déclenché ni préparé ici (G15).
 * Ne sortent que des NOMBRES : jamais un apporteur ni ses indicateurs (G9). Population : au contrat seulement (Q2).
 * Valider journalise qui, quand, le texte et les critères (G5) ; sous 10 destinataires, avertissement (G11).
 * G1, G2, G12, G17 : garde lexicale sur le texte. G7, G8, G14 relèvent du chemin d'envoi (flux « reseau »).
 */
class ReseauSegmentsController extends ConsoleController
{
    private const SEUIL_AVERTISSEMENT = 10;

    /** Objectif chiffré, obligation, avantage d'argent, IBAN, taux, palier ou commission : refusés. */
    private const CONTENU_INTERDIT = '/\b(objectifs?|quotas?|minimum|obligations?|obligatoires?|oblig[ée]e?s?|obligez|devez|devrez|devriez|tu dois|il faut|il faudra|atteindre|atteignez|primes?|bonus|cadeaux?|r[ée]compenses?|iban|taux|paliers?|commissions?|(?:êtes|es|est|sont|sommes|serez|sera|seront|reste[zs]?) tenue?s? d(?:e\b(?! ?\d{1,2} ?(?:h(?!\p{L})|heures?\b|:\d))|[’\'])|attendue?s? de (?:vous|toi|chacun))\b/iu';

    /** Montant ou ventes annoncés comme à faire : « 500 € à réaliser », « 3 ventes sont attendues ». */
    private const MONTANT_ATTENDU = '/(?:\d|\b(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix|quinze|vingt|trente|cinquante|cent|mille)\b)[^.!?]{0,40}?(?:€|euros?\b|ventes?\b) (?:(?:sont|est|sera|seront) )?(?:à (?:réaliser|faire)|attendue?s?)\b/iu';

    /**
     * Verbe d'incitation (impératif, infinitif, futur) ou but, suivi d'un nombre dans la même phrase.
     * Un fait passé (« a réalisé 500 € ») n'est pas visé.
     */
    private const BUT_CHIFFRE = '/\b(?:vise[zr]|visons|r[ée]alise(?:z|r|rez)|r[ée]alisons|gagne(?:z|r|rez)|gagnons|vende(?:z)|vendre|vendrez|vendons|encaisse(?:z|r)|touche(?:z|r|rez)|cumule(?:z|r)|d[ée]passe(?:z|r)|obtene(?:z)|obtenir|empoche(?:z|r)|d[ée]croche(?:z|r)|signe(?:z|r)|but|cible|d[ée]fi|challenge)\b[^.!?]{0,80}?(?:\d|\b(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix|quinze|vingt|trente|cinquante|cent|mille)\b)/iu';

    /**
     * « Faire » est un verbe courant (« faire une pause du 24 au 31 ») : il n'est refusé que si le nombre porte un montant,
     * des ventes, des cooptations, des contrats ou un chiffre d'affaires.
     */
    private const FAIRE_CHIFFRE = '/\b(?:faites|faire|faisons|ferez)\b[^.!?]{0,80}?(?:\d(?:[ .,]?\d)*|\b(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix|quinze|vingt|trente|cinquante|cent|mille)\b) ?(?:\p{L}+ ){0,2}?(?:k?€|euros?\b|ventes?\b|cooptations?\b|contrats?\b|formations?\b|clients?\b|chiffre d[’\']affaires\b|ca\b)/iu';

    public function criteres(): JsonResponse
    {
        $data = [];
        foreach (Criteres::REGISTRE as $nom => $c) {
            $data[] = ['nom' => $nom, 'libelle' => $c['libelle'], 'type' => $c['type'], 'source' => $c['source'], 'periode' => $c['periode']];
        }

        return response()->json(['data' => $data]);
    }

    public function apercu(Request $request): JsonResponse
    {
        [$criteres, $periode] = $this->lire($request);

        $compte = $this->dansEspace(fn (string $espace): array => $this->compter($espace, $criteres, $periode));

        // V2-36e : le flux des apporteurs est choisi ICI, jamais à l'écran.
        return response()->json(['data' => $compte + ['flux' => PopulationsDemandees::flux('tous_les_apporteurs')[0]]]);
    }

    /** Garde de contenu pendant la saisie : mêmes règles qu'à la validation, rien n'est écrit. */
    public function controle(Request $request): JsonResponse
    {
        $v = $request->validate(['texte' => ['present', 'nullable', 'string', 'max:20000']]);

        return response()->json(['data' => ['refus' => self::passageInterdit((string) $v['texte'])]]);
    }

    public function valider(Request $request): JsonResponse
    {
        $auteur = (string) ($request->user()->id ?? abort(401));
        $v = $request->validate(['nom' => ['required', 'string', 'max:200'], 'texte' => ['required', 'string', 'max:20000']]);
        foreach (['nom', 'texte'] as $champ) {
            $refuse = self::passageInterdit((string) $v[$champ]);
            if ($refuse !== null) {
                throw ValidationException::withMessages([$champ => 'Contenu refusé (« ' . $refuse . ' ») : ni objectif, ni obligation, ni avantage d’argent, ni barème.']);
            }
        }
        [$criteres, $periode] = $this->lire($request);

        return $this->dansEspace(function (string $espace) use ($v, $criteres, $periode, $auteur): JsonResponse {
            $compte = $this->compter($espace, $criteres, $periode);
            if ($compte['compte'] === 0) {
                return response()->json(['message' => 'Aucun destinataire : rien n’est validé.', 'data' => $compte], 422);
            }
            $id = DB::table('reseau_campagnes_validations')->insertGetId([
                'workspace_id' => $espace, 'nom' => $v['nom'], 'texte' => $v['texte'], 'valide_par' => $auteur,
                'criteres' => json_encode(['criteres' => (object) $criteres, 'periode' => $periode], JSON_THROW_ON_ERROR),
                'destinataires' => $compte['compte'], 'avertissement' => $compte['avertissement'],
            ], 'id');

            return response()->json(['data' => ['id' => $id] + $compte], 201);
        });
    }

    /**
     * Passage refusé, ou null. Le texte est comparé comme il se lit : sans balises ni caractères invisibles,
     * espaces (insécables comprises) réduites, accents recomposés (NFC). Une balise compte pour une espace (`vendez<br>3`) puis pour
     * rien (`de<b>vez</b>`) : les deux lectures sont vérifiées.
     */
    private static function passageInterdit(string $texte): ?string
    {
        foreach ([' ', ''] as $balise) {
            $lu = (string) preg_replace('/<[^<>]*>/u', $balise, $texte);
            $lu = html_entity_decode($lu, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $lu = (string) preg_replace('/\p{Cf}/u', '', $lu);
            $lu = \Normalizer::normalize($lu) ?: $lu;
            $lu = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $lu);
            foreach ([self::CONTENU_INTERDIT, self::BUT_CHIFFRE, self::FAIRE_CHIFFRE, self::MONTANT_ATTENDU] as $regle) {
                if (preg_match($regle, $lu, $trouve) === 1) {
                    return $trouve[0];
                }
            }
        }

        return null;
    }

    /** @return array{0: array<mixed>, 1: array{du: string, au: string}|null} */
    private function lire(Request $request): array
    {
        $criteres = $request->input('criteres', []);
        if (! is_array($criteres) || ($criteres !== [] && array_is_list($criteres))) {
            throw ValidationException::withMessages(['criteres' => 'Les critères sont un objet.']);
        }
        $p = $request->input('periode');
        if ($p === null) {
            return [$criteres, null];
        }
        if (! is_array($p) || ! Criteres::estUneDate($p['du'] ?? null) || ! Criteres::estUneDate($p['au'] ?? null) || $p['du'] > $p['au']) {
            throw ValidationException::withMessages(['periode' => 'Période invalide (du, au).']);
        }

        return [$criteres, ['du' => (string) $p['du'], 'au' => (string) $p['au']]];
    }

    /**
     * @param  array<mixed>  $criteres
     * @param  array{du: string, au: string}|null  $periode
     * @return array{compte: int, avertissement: ?string}
     */
    private function compter(string $espace, array $criteres, ?array $periode): array
    {
        $filtre = Criteres::conditions($criteres, $periode);
        $conditions = array_merge(['a.workspace_id = ?', SelectionApporteurs::AU_CONTRAT], $filtre['conditions']);
        $ligne = DB::selectOne(
            'SELECT count(*) AS n FROM reseau_apporteurs a LEFT JOIN reseau_apporteurs_indicateurs i ON i.workspace_id = a.workspace_id AND i.apporteur_id = a.id WHERE ' . implode(' AND ', $conditions),
            [$espace, ...$filtre['parametres']],
        );
        $compte = (int) ($ligne->n ?? 0);

        return ['compte' => $compte, 'avertissement' => $compte < self::SEUIL_AVERTISSEMENT ? 'moins_de_10_destinataires' : null];
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $fn
     * @return T
     */
    private function dansEspace(callable $fn): mixed
    {
        $espace = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        abort_if(! is_string($espace), 503, 'Espace du réseau absent.');

        return WorkspaceContext::run($espace, fn () => $fn($espace));
    }
}
