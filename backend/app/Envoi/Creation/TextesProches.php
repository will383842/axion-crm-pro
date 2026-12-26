<?php

namespace App\Envoi\Creation;

use App\Envoi\Sequence\SourceExpeditionDb;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lot P-C : la phrase à dire quand une campagne a presque le même texte qu'une autre campagne programmée ou en cours du MÊME espace, partie d'un autre
 * domaine (ou d'un domaine inconnu) : c'est ce que les messageries repèrent. LECTURE SEULE. Une alerte, jamais un blocage : rien ici ne touche au départ.
 */
final class TextesProches
{
    /** Une campagne en pause reprendra : elle est « en cours ». Brouillons, campagnes terminées ou arrêtées : non comparés. */
    private const STATUTS = ['programmee', 'en_cours', 'en_pause'];

    /** Campagnes relues au plus, les plus récentes d'abord ; au-delà, la phrase le dit. */
    private const CAMPAGNES_MAX = 200;

    /** Noms cités au plus. */
    private const NOMS_MAX = 3;

    public function __construct(private readonly SourceExpeditionDb $source) {}

    /** @param \stdClass $c ligne `envoi_campagnes` ; null = rien à signaler */
    public function detail(string $ws, \stdClass $c): ?string
    {
        if (self::messages($c) === []) {
            return null;   // aucun message choisi : l'étape 2 le demande déjà
        }

        return WorkspaceContext::run($ws, fn (): ?string => $this->comparer($ws, $c));
    }

    private function comparer(string $ws, \stdClass $c): ?string
    {
        $autres = DB::table('envoi_campagnes')->where('workspace_id', $ws)->whereIn('statut', self::STATUTS)->where('id', '<>', $c->id)
            ->orderByDesc('cree_le')->orderBy('id')->limit(self::CAMPAGNES_MAX + 1)->get(['id', 'nom', 'boites'])->all();
        if ($autres === []) {
            return null;
        }
        $tropDeCampagnes = count($autres) > self::CAMPAGNES_MAX;
        $autres = array_slice($autres, 0, self::CAMPAGNES_MAX);
        $domaines = $this->domaines($ws, [$c, ...$autres]);
        $mien = $domaines[$c->id];
        $miennes = $this->suites($ws, $c);

        $proches = [];
        $incomparables = [];
        foreach ($autres as $a) {
            if ($mien !== null && $domaines[$a->id] === $mien) {
                continue;   // même domaine CONNU : un seul expéditeur, rien à dire ; ses textes ne sont pas lus
            }
            // Une campagne à la fois : ses textes sont lus, comparés, puis oubliés.
            $ligne = DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $a->id)->first(['saisie', 'sequence_id']);
            $siennes = $ligne === null ? [null] : $this->suites($ws, $ligne);
            $max = 0.0;
            $lisible = true;
            foreach ($miennes as $x) {
                foreach ($siennes as $y) {
                    $part = RessemblanceTextes::part($x, $y);
                    $lisible = $lisible && $part !== null;
                    $max = max($max, $part ?? 0.0);
                }
            }
            if (RessemblanceTextes::proche($max)) {
                $proches[] = '« ' . $a->nom . ' » (' . (int) floor($max * 100) . ' % en commun, ' . ($mien === null || $domaines[$a->id] === null ? 'domaine d\'envoi pas connu' : 'autre domaine d\'envoi') . ')';
            } elseif (! $lisible) {
                $incomparables[] = '« ' . $a->nom . ' »';
            }
        }

        $phrases = [];
        if ($proches !== []) {
            $phrases[] = 'Votre texte ressemble beaucoup à celui de ' . self::citer($proches) . '. Les messageries repèrent un même texte envoyé depuis plusieurs domaines : écrivez-le autrement si vous le pouvez.';
        }
        if ($incomparables !== []) {
            $phrases[] = 'Un message trop court ou illisible n\'a pas pu être comparé avec ' . self::citer($incomparables) . ' : vérifiez vous-même que les textes sont différents.';
        }
        if ($tropDeCampagnes) {
            $phrases[] = 'Seules les ' . self::CAMPAGNES_MAX . ' campagnes les plus récentes ont été comparées.';
        }

        return $phrases === [] ? null : implode(' ', $phrases) . ' Cela n\'empêche pas l\'envoi.';
    }

    /**
     * Domaine de départ de chaque campagne : celui de ses boîtes ; sans boîte choisie, celui que le séquenceur prendrait. Null = inconnu
     * (boîte introuvable, boîtes de plusieurs domaines, aucun domaine prêt).
     *
     * @param  non-empty-list<\stdClass>  $campagnes
     * @return array<string, string|null>
     */
    private function domaines(string $ws, array $campagnes): array
    {
        $boites = array_map(static fn (\stdClass $c): array => array_filter(explode(',', trim((string) $c->boites, '{}'))), $campagnes);
        $ids = array_values(array_unique(array_merge(...$boites)));
        $parBoite = $ids === [] ? [] : DB::table('envoi_boites')->where('workspace_id', $ws)->whereIn('id', $ids)->pluck('adresse', 'id')
            ->map(static fn (mixed $adresse): string => mb_strtolower(Str::afterLast((string) $adresse, '@')))->all();
        $defaut = in_array([], $boites, true) ? ($this->source->domainesPrets($ws, 'prospection')[0] ?? null) : null;
        $sortie = [];
        foreach ($campagnes as $i => $c) {
            $noms = array_unique(array_map(static fn (string $id): ?string => $parBoite[$id] ?? null, $boites[$i]));
            $sortie[$c->id] = match (count($noms)) {
                0 => $defaut === null ? null : mb_strtolower($defaut),
                1 => reset($noms),
                default => null,
            };
        }

        return $sortie;
    }

    /**
     * Suites de chaque message d'UNE campagne : les étapes figées si elle est reliée à sa séquence, sinon la version validée de ses messages.
     * Un message introuvable donne null (« illisible ») ; il y a toujours au moins une entrée.
     *
     * @param  \stdClass  $c  au moins `saisie` et `sequence_id`
     * @return non-empty-list<non-empty-array<string, true>|null>
     */
    private function suites(string $ws, \stdClass $c): array
    {
        $etapes = [];
        foreach ($c->sequence_id === null ? [] : DB::table('envoi_sequence_etapes')->where('workspace_id', $ws)->where('sequence_id', $c->sequence_id)->orderBy('rang')->get(['sujet', 'corps']) as $e) {
            $etapes[] = RessemblanceTextes::suites((string) $e->sujet, (string) $e->corps);
        }
        if ($etapes !== []) {
            return $etapes;
        }
        $messages = self::messages($c);
        $ids = array_values(array_unique(array_filter($messages)));
        $modeles = $ids === [] ? [] : DB::table('envoi_modeles as m')
            ->join('envoi_modele_versions as v', fn ($j) => $j->on('v.workspace_id', 'm.workspace_id')->on('v.modele_id', 'm.id')->on('v.numero', 'm.version_validee'))
            ->where('m.workspace_id', $ws)->whereIn('m.id', $ids)->get(['m.id', 'v.objet', 'v.corps'])
            ->mapWithKeys(static fn (\stdClass $v): array => [(string) $v->id => RessemblanceTextes::suites((string) $v->objet, (string) $v->corps)])->all();

        return $messages === [] ? [null] : array_map(static fn (?string $id): ?array => $modeles[$id ?? ''] ?? null, $messages);
    }

    /** @return list<string|null> message type de chaque étape saisie ; null = étape illisible */
    private static function messages(\stdClass $c): array
    {
        $sequence = ((array) json_decode((string) $c->saisie, true))['contenu']['sequence'] ?? [];

        return array_map(static function (mixed $e): ?string {
            $id = is_array($e) ? ($e['message_id'] ?? null) : null;

            return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
        }, is_array($sequence) ? array_values($sequence) : [null]);
    }

    /** @param non-empty-list<string> $noms */
    private static function citer(array $noms): string
    {
        $reste = count($noms) - self::NOMS_MAX;

        return implode(', ', array_slice($noms, 0, self::NOMS_MAX)) . match (true) {
            $reste > 1 => " et {$reste} autres campagnes",
            $reste === 1 => ' et une autre campagne',
            default => '',
        };
    }
}
