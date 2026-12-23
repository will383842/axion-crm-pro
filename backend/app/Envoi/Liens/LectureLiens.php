<?php

namespace App\Envoi\Liens;

use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\Message\MessageRefuse;
use App\Envoi\Reglages\DepotReglages;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ENV-L5B (écran) — messages d'une campagne RETENUS à cause de leurs liens, et autorisations passées. LECTURE SEULE.
 * Source : le dernier refus noté par le séquenceur sur l'inscription (`derniere_erreur`), tant que rien n'est parti ni n'a été
 * reporté depuis. Aucune personne n'est nommée : des effectifs par message de la séquence et par ensemble d'hôtes.
 * Les hôtes sont relus sur le gabarit FIGÉ et le pied de message (l'ensemble EXACT auquel un forçage est lié) ; au moindre doute
 * (hôte bâti avec une variable, motif qui cite un hôte absent), le groupe n'est pas autorisable. La porte revérifie tout au départ.
 */
final class LectureLiens
{
    /** Forme d'un hôte accepté par le forçage (nom de domaine seul) et nombre maximal d'hôtes d'un geste. */
    public const HOTE = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/i';

    public const HOTES_MAX = 20;

    /** Au-delà, `derniere_erreur` est coupée par le séquenceur : le dernier motif peut être incomplet. */
    private const TAILLE_ERREUR = 500;

    private const GROUPES_MAX = 200;

    private const AUTORISATIONS_MAX = 100;

    /** Début du motif (écrit par `ControleurLiens` et `ControleurContenu`) => code stable de l'écran. */
    private const CODES = [
        'Lien dans le premier message à froid' => 'premier_message',
        'Hôte hors du domaine d\'envoi' => 'hors_domaine',
        'Lien vers le site principal' => 'site_principal',
        'Lien ou adresse vers axion-ia.com' => 'site_principal',
        'Raccourcisseur de liens interdit' => 'raccourcisseur',
        'Traqueur de liens interdit' => 'traqueur',
        'Lien réécrit ou redirigé par un traqueur' => 'traqueur',
        'Hôte signalé sur une liste noire' => 'liste_noire',
        'Lien illisible ou vers une adresse IP' => 'illisible',
        'La variable « ' => 'variable',
    ];

    private const AUTORISABLES = ['premier_message', 'hors_domaine'];

    public function __construct(private readonly DepotReglages $reglages) {}

    /** @return array{total_retenus: int, retenus: list<array<string, mixed>>, autorisations: list<array<string, mixed>>}|null null = campagne introuvable */
    public function pour(string $ws, string $campagne): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $campagne): ?array {
            $contenu = GardeLiens::empreinteContenu($ws, $campagne);
            if ($contenu === null) {
                return null;
            }
            [$autorisations, $enVigueur] = $this->autorisations($ws, $campagne, $contenu);
            $retenus = $this->retenus($ws, $campagne, $enVigueur);

            return ['total_retenus' => array_sum(array_column($retenus, 'messages')), 'retenus' => $retenus, 'autorisations' => $autorisations];
        });
    }

    /**
     * @param  array<string, true>  $enVigueur  empreintes d'hôtes autorisées pour le contenu actuel
     * @return list<array<string, mixed>>
     */
    private function retenus(string $ws, string $campagne, array $enVigueur): array
    {
        $lignes = DB::select(<<<'SQL'
            SELECT i.etape_courante AS etape, i.derniere_erreur AS erreur, i.version_figee -> 'etapes' -> (i.etape_courante - 1) ->> 'corps' AS corps,
                   count(*) AS n, min(i.derniere_erreur_le) AS depuis, min(i.prochaine_echeance) AS prochain
            FROM envoi_inscriptions i
            JOIN envoi_sequences s ON s.workspace_id = i.workspace_id AND s.id = i.sequence_id
            WHERE i.workspace_id = ? AND s.campagne_id = ? AND i.statut = 'active' AND starts_with(i.derniere_erreur, ?)
              AND NOT EXISTS (SELECT 1 FROM envoi_messages m
                              WHERE m.workspace_id = i.workspace_id AND m.inscription_id = i.id AND m.maj_le > i.derniere_erreur_le)
            GROUP BY 1, 2, 3 ORDER BY count(*) DESC, 1, 2, 3 LIMIT ?
            SQL, [$ws, $campagne, MessageRefuse::class . ' : ', self::GROUPES_MAX]);
        $identite = $lignes === [] ? [] : $this->reglages->identite($ws);
        $pied = implode("\n", array_intersect_key($identite, array_flip(['raison_sociale', 'forme', 'adresse_postale', 'bloc_information'])));

        $groupes = [];
        foreach ($lignes as $l) {
            $motifs = self::motifs((string) $l->erreur);
            if (array_filter($motifs, fn (array $m): bool => $m['code'] !== 'autre') === []) {
                continue;   // refusé pour une autre raison que ses liens
            }
            $texte = (string) $l->corps . "\n\n" . $pied;
            $hotes = self::hotes($texte, null);
            $raison = self::raison($motifs, $hotes, $hotes !== self::hotes($texte, 'zzvariable'));
            $cle = json_encode([(int) $l->etape, $hotes, $motifs], JSON_THROW_ON_ERROR);
            $depuis = CarbonImmutable::parse($l->depuis);
            $prochain = CarbonImmutable::parse($l->prochain);
            if (isset($groupes[$cle])) {
                $depuis = $depuis->min($groupes[$cle]['depuis']);
                $prochain = $prochain->min($groupes[$cle]['prochain']);
            }
            $groupes[$cle] = [
                'etape' => (int) $l->etape, 'messages' => ($groupes[$cle]['messages'] ?? 0) + (int) $l->n, 'motifs' => $motifs, 'hotes' => $hotes,
                'autorisable' => $raison === null, 'raison_refus' => $raison,
                'autorise' => $raison === null && isset($enVigueur[ControleurLiens::empreinteHotes($hotes)]),
                'depuis' => $depuis, 'prochain' => $prochain,
            ];
        }

        return array_values(array_map(static function (array $g): array {
            $g['retenu_depuis'] = $g['depuis']->utc()->toIso8601ZuluString();
            $g['prochain_essai_le'] = $g['prochain']->utc()->toIso8601ZuluString();
            unset($g['depuis'], $g['prochain']);

            return $g;
        }, $groupes));
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, true>} trace (la plus récente d'abord), empreintes en vigueur */
    private function autorisations(string $ws, string $campagne, string $contenu): array
    {
        $base = fn () => DB::table('envoi_liens_forcages')->where('workspace_id', $ws)->where('campagne_id', $campagne);
        $operateurs = GardeLiens::operateurs();
        $lignes = $base()->orderByDesc('id')->limit(self::AUTORISATIONS_MAX)->get(['id', 'empreinte_contenu', 'hotes', 'force_par', 'motif', 'cree_le']);
        $noms = DB::table('users')->whereIn('id', $lignes->pluck('force_par')->unique()->all())->pluck('name', 'id');
        $enVigueur = $base()->where('empreinte_contenu', $contenu)->whereIn('force_par', $operateurs)->distinct()->pluck('empreinte_hotes');

        return [
            array_values($lignes->map(fn (\stdClass $l): array => [
                'id' => (int) $l->id, 'hotes' => array_values(array_map('strval', (array) json_decode((string) $l->hotes, true))), 'motif' => (string) $l->motif,
                'par' => DepotPreuves::auteurAffichable(isset($noms[$l->force_par]) ? (string) $noms[$l->force_par] : null),
                'le' => CarbonImmutable::parse($l->cree_le)->utc()->toIso8601ZuluString(),
                'en_vigueur' => $l->empreinte_contenu === $contenu && in_array((string) $l->force_par, $operateurs, true),
            ])->all()),
            array_fill_keys(array_map(static fn (mixed $e): string => (string) $e, $enVigueur->all()), true),
        ];
    }

    /**
     * Motifs d'un refus noté, sous forme de codes ; un motif inconnu garde le code « autre » (jamais autorisable).
     *
     * @return list<array{code: string, hote: ?string}>
     */
    private static function motifs(string $erreur): array
    {
        $textes = explode(' ; ', substr($erreur, strlen(MessageRefuse::class . ' : ')));
        if (count($textes) > 1 && mb_strlen($erreur) >= self::TAILLE_ERREUR) {
            array_pop($textes);
        }
        $motifs = [];
        foreach ($textes as $texte) {
            $code = 'autre';
            foreach (self::CODES as $debut => $c) {
                if (str_starts_with($texte, $debut)) {
                    $code = $c;
                    break;
                }
            }
            $hote = $code !== 'variable' && $code !== 'autre' && preg_match('/« (\S+) »/u', $texte, $m) === 1 ? $m[1] : null;
            $motifs[$code . '|' . $hote] = ['code' => $code, 'hote' => $hote];
        }

        return array_values($motifs);
    }

    /**
     * Hôtes du texte une fois les `{{nom|repli}}` remplacés par leur repli, ou par `$valeur`.
     *
     * @return list<string>
     */
    private static function hotes(string $texte, ?string $valeur): array
    {
        $rendu = (string) preg_replace_callback('/\{\{(.*?)\}\}/s', static fn (array $m): string => $valeur ?? trim(explode('|', $m[1], 2)[1] ?? ''), $texte);

        // Seuls les hôtes sont lus ici : ils ne dépendent ni du domaine d'envoi, ni du type, ni du rang.
        return (new ControleurLiens)->analyser("Subject: s\r\n\r\n" . $rendu, 'example.test', TypeCampagne::ProspectionFroid, 1)['hotes'];
    }

    /**
     * Pourquoi ce groupe ne peut pas être autorisé ; null s'il peut l'être.
     *
     * @param  list<array{code: string, hote: ?string}>  $motifs
     * @param  list<string>  $hotes
     */
    private static function raison(array $motifs, array $hotes, bool $hotesVariables): ?string
    {
        $site = strtolower((string) config('envoi.liens.site_principal'));
        $codes = array_column($motifs, 'code');
        $cites = array_filter(array_column($motifs, 'hote'));

        return match (true) {
            array_diff($codes, [...self::AUTORISABLES, 'site_principal']) !== [] => 'motif_interdit',
            in_array('site_principal', $codes, true),
            array_filter($hotes, static fn (string $h): bool => $h === $site || str_ends_with($h, '.' . $site)) !== [] => 'site_principal',
            $hotesVariables, $hotes === [], count($hotes) > self::HOTES_MAX, array_diff($cites, $hotes) !== [],
            array_filter($hotes, static fn (string $h): bool => preg_match(self::HOTE, $h) !== 1) !== [] => 'hotes_incertains',
            default => null,
        };
    }
}
