<?php

namespace App\Envoi\Conformite;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\MasquageCoordonnees;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lecture SEULE du registre d'opposition d'un espace (lot R05) : les désinscriptions par lien (`envoi_oppositions` +
 * `envoi_liens_desinscription`) ET les inscriptions manuelles ou importées (`envoi_oppositions_registre`, R13).
 *
 * L'opposition par lien ne garde qu'une EMPREINTE de l'adresse. L'adresse n'est retrouvée que par la fiche du CRM de l'espace
 * (contact dont l'adresse actuelle donne la même empreinte) ET si le compte peut voir les coordonnées ; sinon `null`
 * et une forme masquée. Un NUMÉRO opposé (portée « telephone ») ne sort jamais en clair, et jamais comme une adresse. Ni empreinte, ni jeton, ni référence de lien ne sortent. Aucune écriture, aucune suppression.
 */
final class LecteurOppositions
{
    /** Canal d'enregistrement → source du contrat (page et en-tête « un clic » sont deux gestes du même lien). */
    public const SOURCE = 'lien';

    /** La relève range sous un même canal le STOP reçu par courriel et la plainte : seule la plainte est aussi une suppression. */
    /** D12 : origine dite à la lecture (les lignes ne sont jamais réécrites) : importée, posée par un traitement, ou ajoutée par une personne. */
    public const SOURCE_REGISTRE_SQL = "CASE WHEN import_id IS NOT NULL THEN 'import' WHEN auteur IN ('systeme', 'annulation_fusion') THEN 'automatique' ELSE source END";

    public const SOURCE_SQL = "CASE WHEN o.canal IN ('page', 'one_click') THEN 'lien'
        WHEN o.canal = 'releve' AND EXISTS (SELECT 1 FROM email_suppressions s WHERE s.email_hash = o.empreinte_adresse AND s.reason = 'complaint') THEN 'plainte' ELSE 'reponse_stop' END";

    private const MOTIFS = ['lien' => 'Désinscription depuis le lien du message', 'reponse_stop' => 'STOP reçu en réponse à un message', 'plainte' => 'Message signalé comme indésirable'];

    public static function motif(string $source, ?string $canal): string
    {
        return $canal === 'one_click' ? 'Désinscription en un clic depuis l’en-tête du message' : self::MOTIFS[$source] ?? self::MOTIFS['lien'];
    }

    /**
     * @param  bool  $liensSeuls  vrai : seulement les désinscriptions par lien (`GET /envoi/desinscriptions`), jamais le registre manuel
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function page(string $workspaceId, ?string $recherche, int $page, int $parPage, bool $voirAdresses, bool $liensSeuls = false): array
    {
        $liens = $this->base($workspaceId)->selectRaw(
            "o.id AS numero, 'adresse' AS portee, NULL::text AS valeur, NULL::text AS valeur_chiffree, c.email::text AS email_fiche, o.canal, NULL::text AS motif, " . self::SOURCE_SQL . ' AS source, o.enregistree_le AS survenue_le',
        );
        $manuel = DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)->selectRaw(
            'id AS numero, portee, valeur, valeur_chiffree, NULL::text AS email_fiche, NULL::text AS canal, motif, ' . self::SOURCE_REGISTRE_SQL . ' AS source, cree_le AS survenue_le',
        );
        $recherche = $recherche === null ? null : mb_strtolower(trim($recherche));
        if ($recherche !== null && $recherche !== '') {
            // Chercher par adresse sans le droit de la voir ferait de la recherche un oracle : aucun résultat.
            if ($voirAdresses) {
                $motif = '%' . addcslashes($recherche, '%_\\') . '%';
                $liens->whereRaw('lower(c.email::text) LIKE ?', [$motif]);
                // Une adresse manuelle ou un numéro est chiffré : il ne se retrouve que saisi en entier (par son empreinte).
                $manuel->where(fn (Builder $q) => $q->whereRaw('lower(valeur) LIKE ?', [$motif])
                    ->orWhereIn('empreinte', self::empreintesDe($recherche)));
            } else {
                $liens->whereRaw('false');
                $manuel->whereRaw('false');
            }
        }
        $tout = DB::query()->fromSub($liensSeuls ? $liens : $liens->unionAll($manuel), 'r');
        $total = (clone $tout)->count();
        $lignes = $tout->orderByDesc('survenue_le')->orderByDesc('numero')->forPage($page, $parPage)->get();

        $data = [];
        foreach ($lignes as $l) {
            $lien = $l->canal !== null;
            $email = $l->email_fiche === null ? null : (string) $l->email_fiche;
            $numero = null;
            if (! $lien && $l->valeur_chiffree !== null) {
                $clair = Crypt::decryptString((string) $l->valeur_chiffree);
                $l->portee === 'telephone' ? $numero = $clair : $email = $clair;
            }
            $masquee = match (true) {
                $numero !== null => (string) MasquageCoordonnees::telephone($numero),
                $email !== null => (string) MasquageCoordonnees::email($email),
                $lien => 'Adresse non conservée (désinscription n° ' . $l->numero . ')',
                default => (string) $l->valeur,
            };
            $data[] = [
                // Deux tables, deux séquences : les inscriptions manuelles sont préfixées.
                'id' => $lien ? (string) $l->numero : 'manuel-' . $l->numero,
                'portee' => (string) $l->portee,
                'adresse' => $voirAdresses ? $email : null,
                'adresse_masquee' => $masquee,
                'motif' => $l->motif === null ? null : (string) $l->motif,
                'source' => (string) $l->source,
                'canal' => $l->canal === null ? null : (string) $l->canal,
                'survenue_le' => Carbon::parse((string) $l->survenue_le)->toIso8601String(),
            ];
        }

        return ['data' => $data, 'total' => $total];
    }

    /** @return array{total: int, ce_mois: int, ce_mois_par_lien: int, domaines_entiers: int, organisations: int} */
    public function resume(string $workspaceId): array
    {
        $debutDuMois = Carbon::now()->startOfMonth();
        $liens = DB::table('envoi_oppositions')->where('workspace_id', $workspaceId);
        $manuel = DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId);
        $ceMois = (clone $liens)->where('enregistree_le', '>=', $debutDuMois);

        return [
            'total' => (clone $liens)->count() + (clone $manuel)->count(),
            'ce_mois' => (clone $ceMois)->count() + (clone $manuel)->where('cree_le', '>=', $debutDuMois)->count(),
            'ce_mois_par_lien' => (clone $ceMois)->whereIn('canal', ['page', 'one_click'])->count(),
            'domaines_entiers' => (clone $manuel)->where('portee', 'domaine')->count(),
            'organisations' => (clone $manuel)->where('portee', 'organisation')->count(),
        ];
    }

    /** @return list<string> empreintes sous lesquelles une saisie entière (adresse, domaine, SIREN ou numéro) peut être au registre */
    private static function empreintesDe(string $recherche): array
    {
        $empreintes = [RegistreOppositionManuel::empreinte($recherche)];
        try {
            // Lecture d'avant V4-15 comprise : une empreinte déjà inscrite reste trouvable.
            foreach (NormaliseurTelephone::formesInternationales($recherche) as $forme) {
                $empreintes[] = hash('sha256', $forme); // ancien format, lecture seulement
                $empreintes[] = OppositionParCanal::empreinteTelephone($forme);
            }
        } catch (RuntimeException) {
            // Pas un numéro, ou clé d'empreinte absente : le numéro ne se cherche pas, le reste si.
        }

        return $empreintes;
    }

    private function base(string $workspaceId): Builder
    {
        return DB::table('envoi_oppositions as o')
            ->join('envoi_liens_desinscription as l', function ($j): void {
                $j->on('l.workspace_id', '=', 'o.workspace_id')->on('l.id', '=', 'o.lien_id');
            })
            // Fiche de CET espace dont l'adresse d'aujourd'hui a bien l'empreinte enregistrée (sinon l'adresse a changé : masquée).
            ->leftJoin('contacts as c', function ($j): void {
                $j->on('c.workspace_id', '=', 'l.workspace_id')
                    ->on('c.id', '=', 'l.contact_id')
                    ->whereNull('c.deleted_at')
                    ->whereRaw("encode(sha256(convert_to(lower(btrim(c.email::text)), 'UTF8')), 'hex') = l.empreinte_adresse");
            })
            ->where('o.workspace_id', $workspaceId);
    }
}
