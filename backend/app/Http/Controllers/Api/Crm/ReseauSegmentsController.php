<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Console\ConsoleAccess;
use App\Crm\ReseauSegments\Criteres;
use App\Envoi\Campagnes\PopulationsDemandees;
use App\Envoi\Campagnes\SelectionApporteurs;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * V2-36c — constructeur de segments des apporteurs (K-quater). AUCUN ENVOI n'est déclenché ni préparé ici (G15).
 * Ne sortent que des NOMBRES : jamais un apporteur ni ses indicateurs (G9). Population : au contrat seulement (Q2).
 * Valider journalise qui, quand, l'objet, le texte et les critères (G5) ; sous 10 destinataires, avertissement (G11).
 * G1, G2, G12, G17 : garde lexicale sur le nom, l'objet et le texte. G7, G8, G14 relèvent du chemin d'envoi (flux « reseau »).
 */
class ReseauSegmentsController extends ConsoleController
{
    private const SEUIL_AVERTISSEMENT = 10;

    /** En-tête d'e-mail : ni caractère de contrôle, ni séparateur de ligne (U+2028) ou de paragraphe (U+2029). */
    private const OBJET_UNE_LIGNE = '/\A[^\p{Cc}\x{2028}\x{2029}]*\z/u';

    private const OBJET_PAS_UNE_LIGNE = 'L’objet tient sur une seule ligne, sans tabulation ni autre caractère de contrôle.';

    /** Objectif chiffré, obligation, avantage d'argent, IBAN, taux, palier ou commission : refusés. */
    private const CONTENU_INTERDIT = '/\b(objectifs?|quotas?|minimum|obligations?|obligatoires?|oblig[ée]e?s?|obligez|devez|devrez|devriez|tu dois|il faut|il faudra|atteindre|atteignez|primes?|bonus|cadeaux?|r[ée]compenses?|iban|taux|paliers?|commissions?|(?:êtes|es|est|sont|sommes|serez|sera|seront|reste[zs]?) tenue?s? d(?:e\b|[’\'])|attendue?s? de (?:vous|toi|chacun))\b/iu';

    /** Montant ou ventes annoncés comme à faire : « 500 € à réaliser », « 3 ventes sont attendues ». */
    private const MONTANT_ATTENDU = '/(?:\d|\b(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix|quinze|vingt|trente|cinquante|cent|mille)\b)[^.!?]{0,40}?(?:€|euros?\b|ventes?\b) (?:(?:sont|est|sera|seront) )?(?:à (?:réaliser|faire)|attendue?s?)\b/iu';

    /**
     * Verbe d'incitation (impératif, infinitif, futur) ou but, suivi d'un nombre dans la même phrase.
     * Un fait passé (« a réalisé 500 € ») n'est pas visé.
     */
    private const BUT_CHIFFRE = '/\b(?:vise[zr]|visons|r[ée]alise(?:z|r|rez)|r[ée]alisons|gagne(?:z|r|rez)|gagnons|vende(?:z)|vendre|vendrez|vendons|encaisse(?:z|r)|touche(?:z|r|rez)|cumule(?:z|r)|d[ée]passe(?:z|r)|obtene(?:z)|obtenir|empoche(?:z|r)|d[ée]croche(?:z|r)|signe(?:z|r)|but|cible|d[ée]fi|challenge)\b[^.!?]{0,80}?(?:\d|\b(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix|quinze|vingt|trente|cinquante|cent|mille)\b)/iu';

    /** Nombre, en chiffres ou en lettres. */
    private const NOMBRE = '(?:\d(?:[ .,]?\d)*|\b(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix|onze|douze|treize|quatorze|quinze|seize|vingt|trente|quarante|cinquante|soixante|cent|mille)\b)';

    /**
     * « Faire » suivi d'un nombre dans la même phrase : refusé par défaut. Seules exceptions, neutralisées avant (`REPERES`) :
     * une date, une heure, une plage horaire. « Faites une vente » se lit aussi comme un but.
     */
    private const FAIRE_CHIFFRE = '/\b(?:fais|feras|faites|faire|faisons|ferez)\b(?:[^.!?]{0,80}?' . self::NOMBRE . '|(?<!faire) une? (?:ventes?|cooptation|contrat|signature|parrainage)\b)/iu';

    /** « Faites de 10 h à 20 h » : le nombre suit le verbe, c'est une durée demandée, pas un rendez-vous. */
    private const FAIRE_DIRECT = '/\b(?:fais|feras|faites|faire|faisons|ferez)(?:-en)? (?:(?:de|entre|jusqu[’\']à|à) )?' . self::NOMBRE . '/iu';

    /** Heure du jour (0 à 24 h, midi, minuit), prise en entier : « 12 h 30 » n'est jamais lu « 12 h ». */
    private const HEURE = '(?>(?:(?:[01]?\d|2[0-4]|deux|trois|quatre|cinq|six|sept|huit|neuf|dix|onze|douze|treize|quatorze|quinze|seize|vingt) ?(?:heures?\b|h(?!\p{L})|(?=:[0-5]\d))(?: ?:?[0-5]\d(?!\d))?|midi\b|minuit\b))';

    /** Ce qui suit une heure et en fait une durée : « de présence », « par semaine », « chaque mois ». */
    private const PAS_UNE_DUREE = '(?! ?(?:\d|\/|de\b|d[’\']|au (?:moins|total)\b|en (?:tout|moyenne)\b|(?:par|chaque) (?:jour|semaine|mois|trimestre|an|année|personne|apporteur)\b|hebdo|mensuel|quotidien))';

    private const PLAGE = '(?:de ' . self::HEURE . ' ?(?:à|jusqu[’\']à|-|–) ?' . self::HEURE . '|entre ' . self::HEURE . ' et ' . self::HEURE . ')' . self::PAS_UNE_DUREE;

    /** « La réunion est tenue de 14 h à 16 h » : 3e personne et plage entière. « Vous êtes tenu de… », « il est tenu de… » : obligation. */
    private const TENUE_HORAIRE = '/(?<!\bil )(?<!\bils )\b(?:est|sont|sera|seront|reste|restent) tenue?s? ' . self::PLAGE . '/iu';

    private const SEMAINE = '(?:lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche)';

    private const JOUR = '(?:1er|(?:0?[1-9]|[12]\d|3[01])(?!\d)|deux|trois|quatre|cinq|six|sept|huit|neuf|dix|onze|douze|treize|quatorze|quinze|seize|vingt|trente)';

    private const MOIS = ' (?:janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre)\b';

    /** Après un repère sans mois ni unité : fin de groupe ou petit mot. Tout autre mot serait ce que l'on compte (« 24 au 31 ventes »). */
    private const FIN_REPERE = '(?=$|[.;:!?)»,](?!\d)| [;:!?)»]| (?:inclus|compris|pour|à|avec|chez|dans|sur|et|ou|puis|afin|car|une?|le|la|les|nos|notre|vos|votre)\b)';

    /** Dates, heures et plages horaires. Les plages passent d'abord. */
    private const REPERES = [
        '/\b' . self::PLAGE . '/iu',
        '/\b(?:à|vers|dès|avant|après|jusqu[’\']à|à partir de) ' . self::HEURE . self::PAS_UNE_DUREE . '/iu',
        '/\b(?:les?|du|au|' . self::SEMAINE . ') (?:' . self::SEMAINE . ' )?' . self::JOUR . '(?:(?:, | et | ou | au )(?:' . self::SEMAINE . ' )?' . self::JOUR . ')*' . self::MOIS . '(?: 20\d\d' . self::FIN_REPERE . ')?/iu',
        '/\b(?:les?|du|au) (?:0?[1-9]|[12]\d|3[01])\/(?:0?[1-9]|1[0-2])(?:\/20\d\d)?' . self::FIN_REPERE . '/iu',
        '/\bdu ' . self::JOUR . ' au ' . self::JOUR . self::FIN_REPERE . '/iu',
        '/\b(?:avant|après|dès|depuis) le ' . self::JOUR . self::FIN_REPERE . '/iu',
    ];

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

    /** Garde de contenu pendant la saisie : mêmes règles qu'à la validation (`champ` = objet : celles de l'objet), rien n'est écrit. */
    public function controle(Request $request): JsonResponse
    {
        $v = $request->validate(['texte' => ['present', 'nullable', 'string', 'max:20000'], 'champ' => ['sometimes', 'in:objet']]);
        $texte = (string) $v['texte'];
        if (! isset($v['champ'])) {
            return response()->json(['data' => ['refus' => self::passageInterdit($texte)]]);
        }
        if (preg_match(self::OBJET_UNE_LIGNE, $texte) !== 1) {
            return response()->json(['data' => ['refus' => 'caractère de contrôle', 'motif' => self::OBJET_PAS_UNE_LIGNE]]);
        }

        return response()->json(['data' => ['refus' => self::refusObjet($texte), 'motif' => null]]);
    }

    public function valider(Request $request): JsonResponse
    {
        $auteur = (string) ($request->user()->id ?? abort(401));
        $v = $request->validate([
            'nom' => ['required', 'string', 'max:200'],
            // Une chaîne illisible (UTF-8 invalide) est refusée aussi.
            'objet' => ['required', 'string', 'max:300', 'regex:' . self::OBJET_UNE_LIGNE],
            'texte' => ['required', 'string', 'max:20000'],
        ], ['objet.regex' => self::OBJET_PAS_UNE_LIGNE]);
        foreach (['nom', 'objet', 'texte'] as $champ) {
            $refuse = $champ === 'objet' ? self::refusObjet((string) $v[$champ]) : self::passageInterdit((string) $v[$champ]);
            if ($refuse !== null) {
                throw ValidationException::withMessages([$champ => 'Contenu refusé (« ' . $refuse . ' ») : ni objectif, ni obligation, ni avantage d’argent, ni barème.']);
            }
        }
        [$criteres, $periode] = $this->lire($request);

        return $this->dansEspace(function (string $espace) use ($v, $criteres, $periode, $auteur): JsonResponse {
            // Le code peut être en ligne avant la migration qui ajoute la colonne : refus dit en clair, rien n'est écrit.
            abort_unless(Schema::hasColumn('reseau_campagnes_validations', 'objet'), 503, 'Mise à jour de la base en attente : rien n’est validé.');
            $compte = $this->compter($espace, $criteres, $periode);
            if ($compte['compte'] === 0) {
                return response()->json(['message' => 'Aucun destinataire : rien n’est validé.', 'data' => $compte], 422);
            }
            $validation = [
                'workspace_id' => $espace, 'nom' => $v['nom'], 'objet' => $v['objet'], 'texte' => $v['texte'], 'valide_par' => $auteur,
                'criteres' => json_encode(['criteres' => (object) $criteres, 'periode' => $periode], JSON_THROW_ON_ERROR), 'destinataires' => $compte['compte'],
            ];
            // Double clic : la même validation, de la même personne, il y a moins d'une minute, est rendue. Le verrou fait attendre le second clic.
            $id = DB::transaction(static function () use ($validation, $espace, $auteur, $compte): string {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["reseau_campagnes_validations|{$espace}|{$auteur}"]);

                return DB::table('reseau_campagnes_validations')->where($validation)->whereRaw("valide_le > now() - interval '1 minute'")->value('id')
                    ?? DB::table('reseau_campagnes_validations')->insertGetId($validation + ['avertissement' => $compte['avertissement']], 'id');
            });

            return response()->json(['data' => ['id' => $id] + $compte], 201);
        });
    }

    /** L'objet est du texte brut : ce qui est entre chevrons part tel quel, il est donc lu aussi. */
    private static function refusObjet(string $objet): ?string
    {
        return self::passageInterdit($objet) ?? self::passageInterdit($objet, brut: true);
    }

    /**
     * Passage refusé, ou null. Le texte est comparé comme il se lit : sans balises ni caractères invisibles,
     * espaces (insécables comprises) réduites, accents recomposés (NFC). Une balise compte pour une espace (`vendez<br>3`) puis pour
     * rien (`de<b>vez</b>`) : les deux lectures sont vérifiées. En texte brut, ni balise ni entité n'est interprétée.
     */
    private static function passageInterdit(string $texte, bool $brut = false): ?string
    {
        foreach ($brut ? [null] : [' ', ''] as $balise) {
            $lu = $balise === null ? $texte : html_entity_decode((string) preg_replace('/<[^<>]*>/u', $balise, $texte), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $lu = (string) preg_replace('/\p{Cf}/u', '', $lu);
            $lu = \Normalizer::normalize($lu) ?: $lu;
            $lu = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $lu);
            $regles = [
                [self::CONTENU_INTERDIT, (string) preg_replace(self::TENUE_HORAIRE, '…', $lu)],
                [self::BUT_CHIFFRE, $lu], [self::MONTANT_ATTENDU, $lu], [self::FAIRE_DIRECT, $lu],
                [self::FAIRE_CHIFFRE, (string) preg_replace(self::REPERES, '…', $lu)],
            ];
            foreach ($regles as [$regle, $texteLu]) {
                if (preg_match($regle, $texteLu, $trouve) === 1) {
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
        // Compter, c'est lire : même droit. Sinon, comme si l'espace n'existait pas.
        $espace = ConsoleAccess::espaceLisible($this->currentUser(request()), ReseauApporteurSynchroController::ESPACE_SLUG);
        abort_if($espace === null, 503, 'Espace du réseau absent.');

        return WorkspaceContext::run($espace, fn () => $fn($espace));
    }
}
