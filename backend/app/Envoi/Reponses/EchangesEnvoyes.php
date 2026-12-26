<?php

namespace App\Envoi\Reponses;

use App\Envoi\Registre\CleEmpreinteAbsente;
use App\Envoi\Registre\EmpreinteRegistre;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ce qui est déjà parti dans la conversation d'une réponse, et son état RÉEL : messages des inscriptions liées, réponses envoyées depuis
 * l'outil. LECTURE SEULE, aucun envoi. Aucun texte ici : `contenu_id` se lit par `LectureRegistre` (droits, journal des lectures).
 *
 * Clé de rejeu : une réponse envoyée depuis l'outil prend `envoi_departs.cle_depart = reponse-<réponse>-<clé>`, unique par espace.
 * Ce départ se réserve AVANT d'appeler le serveur d'envoi, avec `empreinte_message` = `empreinteTexte` : la même
 * clé ne peut pas partir deux fois, ni servir à un autre texte.
 */
final class EchangesEnvoyes
{
    public const LIMITE = 100;

    /** Essais d'une même clé : un départ `abandonne` n'est pas parti, mais sa clé reste prise (table en ajout seul). */
    public const ESSAIS = 9;

    /** Journal des commandes : ce départ, resté sans issue, a été retrouvé parti. */
    public const RETROUVE = 'reponse_retrouvee';

    /** Journal des commandes : l'empreinte du texte normalisé de ce départ ({@see self::empreinteNormalisee()}), notée à sa réservation. Jamais le texte. */
    public const TEXTE = 'reponse_texte';

    private const SQL = <<<'SQL'
        WITH x AS (
            SELECT 'seq-' || m.inscription_id::text || '-' || m.etape::text AS cle, m.etape::int AS etape, m.maj_le AS le, i.boite_id, m.id_injection, m.id_injection_serveur,
                   CASE m.statut WHEN 'envoye' THEN 'parti' WHEN 'reserve' THEN 'a_verifier' WHEN 'refuse' THEN 'non_parti'
                        ELSE CASE WHEN i.statut = 'active' THEN 'en_attente' ELSE 'non_parti' END END AS etat
            FROM envoi_messages m JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
            WHERE m.workspace_id = :ws AND m.inscription_id = ANY (CAST(:ins AS uuid[]))
            UNION ALL
            SELECT d.cle_depart, NULL, d.maj_le, NULL, NULL, NULL, CASE d.issue WHEN 'parti' THEN 'parti' WHEN 'en_cours' THEN 'a_verifier' ELSE 'non_parti' END
            FROM envoi_departs d WHERE d.workspace_id = :ws AND starts_with(d.cle_depart, :prefixe)
        )
        SELECT x.cle, x.etape, x.etat, COALESCE(r.parti_le, x.le) AS le, b.adresse, d.empreinte_destinataire, r.contenu_id,
               to_json(array_remove(ARRAY[x.id_injection, x.id_injection_serveur, l.id_injection::text], NULL)) AS injections
        FROM x
        LEFT JOIN envoi_boites b ON b.workspace_id = :ws AND b.id = x.boite_id
        LEFT JOIN envoi_injections_locales l ON l.workspace_id = :ws AND l.cle_idempotence = x.cle
        LEFT JOIN envoi_departs d ON d.workspace_id = :ws AND d.cle_depart = x.cle
        LEFT JOIN LATERAL (SELECT parti_le, contenu_id FROM envoi_registre_envois WHERE workspace_id = :ws AND depart_id = d.id ORDER BY parti_le, id LIMIT 1) r ON true
        ORDER BY 4 DESC, x.cle DESC LIMIT :limite
        SQL;

    public static function cleReponse(int $reponseId, string $cleRejeu): string
    {
        return "reponse-{$reponseId}-" . strtolower($cleRejeu);
    }

    /**
     * « CE message » au sens du registre, blancs autour ignorés (comme l'écran). La clé en fait partie : le même texte voulu une seconde fois
     * prend une autre clé, et l'index anti-doublon du registre ne le refuse pas ; {@see self::memeTexte()} le reconnaît. Calcul à ne pas changer : la table est en ajout seul.
     */
    public static function empreinteTexte(string $cleDepart, string $corps): string
    {
        return hash('sha256', $cleDepart . '|' . trim($corps));
    }

    /** Comme `empreinteTexte`, sans regarder la casse, les espaces ni les fins de ligne : après une issue inconnue, un texte retapé reste le même message. */
    public static function empreinteNormalisee(string $cleDepart, string $corps): string
    {
        return hash('sha256', $cleDepart . '|normalise|' . mb_strtolower(trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_scrub($corps)))));
    }

    /** À appeler avec la réservation du départ, dans la même transaction. */
    public static function noterTexte(string $ws, string $cleDepart, string $corps): void
    {
        DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => self::TEXTE, 'auteur' => 'systeme', 'cle_idempotence' => $cleDepart,
            'details' => json_encode(['empreinte' => self::empreinteNormalisee(self::premierEssai($cleDepart), $corps)], JSON_THROW_ON_ERROR)]);
    }

    /**
     * L'issue du départ de cette clé (`parti`, `en_cours`, `abandonne`), `autre_contenu` si elle a servi à un autre texte ; null : jamais vue.
     * À appeler sous le contexte d'espace.
     */
    public static function issue(string $ws, int $reponseId, string $cleRejeu, string $corps): ?string
    {
        $cles = self::essais($reponseId, $cleRejeu);
        $departs = DB::table('envoi_departs')->where('workspace_id', $ws)->whereIn('cle_depart', $cles)->get(['cle_depart', 'issue', 'empreinte_message'])->keyBy('cle_depart');
        $dernier = $departs->get($cles[$departs->count() - 1] ?? ''); // les essais se suivent sans trou
        if ($dernier === null) {
            return null;
        }

        return trim((string) $dernier->empreinte_message) === self::empreinteTexte($cles[0], $corps) ? (string) $dernier->issue : 'autre_contenu';
    }

    /**
     * L'issue (`parti` d'abord, sinon `en_cours`) du même texte sous N'IMPORTE QUELLE clé de cette réponse ; null : jamais envoyé.
     * En réponse à un AUTRE message de la même adresse, compte seulement un départ dont l'issue est, ou a été, inconnue : celui qui l'a tenté
     * réessaie peut-être. Une issue connue tout de suite laisse le même « Merci » répondre à deux messages.
     * Issue inconnue, ou qui l'a été : le texte est comparé normalisé ({@see self::presqueCeTexte()}). À appeler sous le contexte d'espace.
     *
     * @param  string  $destinataire  `EmpreinteRegistre` de l'adresse à qui on écrit
     */
    public static function memeTexte(string $ws, int $reponseId, string $corps, string $destinataire): ?string
    {
        $departs = DB::table('envoi_departs as d')->where('d.workspace_id', $ws)->where('d.issue', '<>', 'abandonne')
            ->where(static fn (Builder $q) => $q->whereRaw('starts_with(d.cle_depart, ?)', [self::cleReponse($reponseId, '')])
                ->orWhere(static fn (Builder $q) => $q->where('d.empreinte_destinataire', $destinataire)->whereRaw("starts_with(d.cle_depart, 'reponse-')")
                    ->where(static fn (Builder $q) => $q->where('d.issue', 'en_cours')->orWhereExists(static fn (Builder $q) => $q->selectRaw('1')->from('envoi_journal_commandes as j')
                        ->where('j.workspace_id', $ws)->where('j.commande', self::RETROUVE)->whereColumn('j.cle_idempotence', 'd.cle_depart')))))
            ->select(['d.cle_depart', 'd.issue', 'd.empreinte_message', self::normaliseDe('d')])
            ->selectRaw("d.issue = 'en_cours' OR EXISTS (SELECT 1 FROM envoi_journal_commandes j WHERE j.workspace_id = d.workspace_id AND j.commande = ? AND j.cle_idempotence = d.cle_depart) AS inconnue", [self::RETROUVE])
            ->get()->filter(static fn (\stdClass $d): bool => $d->inconnue ? self::presqueCeTexte($d, $corps) : self::estCeTexte($d, $corps));

        return $departs->isEmpty() ? null : ($departs->contains('issue', 'parti') ? 'parti' : 'en_cours');
    }

    /** Mot pour mot, blancs autour ignorés. */
    public static function estCeTexte(\stdClass $depart, string $corps): bool
    {
        return trim((string) $depart->empreinte_message) === self::empreinteTexte(self::premierEssai((string) $depart->cle_depart), $corps);
    }

    /** Le même à la casse, aux espaces et aux fins de ligne près. Départ sans texte normalisé (d'avant, ou base restaurée) : mot pour mot. */
    public static function presqueCeTexte(\stdClass $depart, string $corps): bool
    {
        return $depart->normalise === self::empreinteNormalisee(self::premierEssai((string) $depart->cle_depart), $corps) || self::estCeTexte($depart, $corps);
    }

    /** L'empreinte normalisée d'un départ, à lire avec lui sous le nom `normalise`. */
    public static function normaliseDe(string $departs): Expression
    {
        return DB::raw("(SELECT j.details::jsonb ->> 'empreinte' FROM envoi_journal_commandes j WHERE j.workspace_id = {$departs}.workspace_id AND j.commande = '" . self::TEXTE . "' AND j.cle_idempotence = {$departs}.cle_depart ORDER BY j.id LIMIT 1) AS normalise");
    }

    /** Les empreintes portent la clé du PREMIER essai : « reponse-<n>-<uuid> », sans le numéro d'essai. */
    private static function premierEssai(string $cleDepart): string
    {
        return preg_match('/^reponse-\d+-.{36}/', $cleDepart, $m) === 1 ? $m[0] : $cleDepart;
    }

    /** @return non-empty-list<string> les clés de départ que cette clé de rejeu peut prendre, dans l'ordre */
    public static function essais(int $reponseId, string $cleRejeu): array
    {
        $cle = self::cleReponse($reponseId, $cleRejeu);

        return [$cle, ...array_map(static fn (int $n): string => "{$cle}-{$n}", range(2, self::ESSAIS))];
    }

    /**
     * À appeler sous le contexte d'espace.
     *
     * @param  list<string>  $inscriptions
     * @param  string  $personne  adresse qui a répondu ; un message parti vers une autre adresse n'offre pas son texte
     * @param  string  $boite  boîte qui a reçu la réponse, à défaut de celle de l'inscription
     * @return array{0: list<array<string, mixed>>, 1: bool} messages (forme `MessageFil`), du plus ancien au plus récent ; vrai s'ils y sont tous
     */
    public function pour(string $ws, int $reponseId, array $inscriptions, string $personne, string $boite): array
    {
        $lignes = DB::select(self::SQL, ['ws' => $ws, 'ins' => '{' . implode(',', $inscriptions) . '}', 'prefixe' => "reponse-{$reponseId}-", 'limite' => self::LIMITE + 1]);
        $complet = count($lignes) <= self::LIMITE;
        $lignes = array_reverse(array_slice($lignes, 0, self::LIMITE));
        $injections = array_map(static fn (\stdClass $l): array => array_map(strval(...), (array) json_decode((string) $l->injections, true)), $lignes);
        $remises = $this->remises($ws, array_values(array_unique(array_merge(...$injections))));
        try {
            $empreinte = $lignes === [] ? null : EmpreinteRegistre::calculer($ws, $personne);
        } catch (CleEmpreinteAbsente) {
            $empreinte = null;
        }

        $sortie = [];
        foreach ($lignes as $n => $l) {
            $vues = array_intersect_key($remises, array_flip($injections[$n]));
            $sortie[] = [
                'id' => (string) $l->cle, 'sens' => 'envoye', 'de' => (string) ($l->adresse ?? $boite), 'le' => Carbon::parse((string) $l->le)->utc()->format('Y-m-d\TH:i:s\Z'),
                'objet' => '', 'corps' => null, 'etape' => $l->etape === null ? null : (int) $l->etape,
                'etat' => match (true) {
                    in_array('rebond_dur', $vues, true) => 'non_remis',
                    in_array('livre', $vues, true) => 'livre',
                    default => (string) $l->etat,
                },
                'contenu_id' => $empreinte !== null && $l->empreinte_destinataire === $empreinte ? $l->contenu_id : null,
            ];
        }

        return [$sortie, $complet];
    }

    /**
     * Ce que le serveur d'envoi ou la boîte ont dit de ces injections ; un rebond dur l'emporte.
     *
     * @param  list<string>  $injections
     * @return array<string, string> injection => livre | rebond_dur
     */
    private function remises(string $ws, array $injections): array
    {
        if ($injections === []) {
            return [];
        }
        $sortie = [];
        foreach (DB::table('envoi_evenements_serveur')->where('workspace_id', $ws)->whereIn('type', ['livre', 'rebond_dur'])->whereIn('id_injection', $injections)
            ->orderBy('type')->get(['id_injection', 'type']) as $e) {
            $sortie[(string) $e->id_injection] = (string) $e->type; // « rebond_dur » après « livre »
        }
        $uuids = array_values(array_filter($injections, Str::isUuid(...)));
        foreach (DB::table('envoi_evenements')->where('workspace_id', $ws)->where('classe', 'rebond_dur')->whereIn('id_injection', $uuids)->pluck('id_injection') as $id) {
            $sortie[(string) $id] = 'rebond_dur';
        }

        return $sortie;
    }
}
