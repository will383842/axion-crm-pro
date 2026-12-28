<?php

namespace App\Http\Controllers\Api;

use App\Crm\Campagnes\Segments;
use App\Services\Audit\AuditHashChain;
use App\Support\UnSeulGeste;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * V2-14 — segments de contacts (commerciaux collectés) par canal : aperçu et création (écran E-16). Permission `companies.update`.
 *
 * - Canal : `email`, `sms` (PRÉPARÉ : aucun compte SMS, rien ne part) ou `appel` (liste seulement, aucun appel n'est passé,
 *   « appels plus tard »). Hors liste : 422. `appel` est rangé `telephone` dans la table (alias historique).
 * - Critères : registre FERMÉ (`site_id`, `departement`, `region`) ; un critère inconnu est refusé en 422. Aucun critère d'usage
 *   de l'espace.
 * - Le compte vient de `Segments::contactsEligibles` : opposés, effacés, fusionnés ou sans le canal sont EXCLUS, même si
 *   `canaux_disponibles` les liste encore. L'aperçu ne rend que des nombres, jamais une fiche ni une donnée personnelle.
 * - Un segment sans aucun membre ne se crée pas (422 avec motif). Aucune action d'envoi n'existe ici ; rien n'est supprimé.
 */
class ProspectsSegmentsController extends ApiController
{
    /** Registre de critères (K-sexies : ajouter un critère = une entrée). */
    public const CRITERES = ['site_id', 'departement', 'region'];

    /** Fiches examinées au plus pour un aperçu (chacune coûte plusieurs requêtes ; au-delà : `partiel`). */
    private const PLAFOND_EXAMEN = 500;

    private const LOT = 500;

    private const CANAL_STOCKE = ['email' => 'email', 'sms' => 'sms', 'appel' => 'telephone'];

    public function __construct(private readonly AuditHashChain $audit) {}

    public function apercu(Request $r): JsonResponse
    {
        $espace = $this->espaceOu403();
        [$canal, $criteres] = $this->lire($r);

        return response()->json(['data' => $this->compter($espace, $canal, $criteres)]);
    }

    public function creer(Request $r): JsonResponse
    {
        $espace = $this->espaceOu403();
        $auteur = (string) ($r->user()->id ?? abort(401));
        [$canal, $criteres] = $this->lire($r);
        $nom = $r->input('nom');
        if (! is_string($nom) || trim($nom) === '' || mb_strlen(trim($nom)) > 200) {
            throw ValidationException::withMessages(['nom' => 'Un nom de 1 à 200 caractères est demandé.']);
        }
        $nom = trim($nom);

        // Un double clic rend le segment du premier clic, au lieu de « Un segment porte déjà ce nom ».
        return UnSeulGeste::executer($r, 'segment-contacts.creer', $espace, function () use ($espace, $auteur, $canal, $criteres, $nom): array {
            $reponse = $this->enregistrer($espace, $auteur, $canal, $criteres, $nom);
            $id = $reponse->isSuccessful() ? $reponse->getData(true)['data']['id'] : null;

            return [$reponse, $id];
        }, fn (string $id): JsonResponse => response()->json(['data' => [
            'id' => $id, 'nom' => $nom, 'canal' => $canal, 'criteres' => (object) $criteres, 'compte' => $this->compter($espace, $canal, $criteres)['compte'],
        ]], 201));
    }

    /** @param  array<string, mixed>  $criteres */
    private function enregistrer(string $espace, string $auteur, string $canal, array $criteres, string $nom): JsonResponse
    {
        $apercu = $this->compter($espace, $canal, $criteres);
        if ($apercu['compte'] === 0) {
            return response()->json(['message' => 'Segment non créé. Aucun contact ne correspond : un segment vide ne se crée pas.', 'motif' => 'Aucun contact ne correspond : un segment vide ne se crée pas.', 'data' => $apercu], 422);
        }

        return DB::transaction(function () use ($espace, $auteur, $canal, $criteres, $nom, $apercu): JsonResponse {
            $id = (string) Str::uuid();
            $json = (string) json_encode((object) $criteres, JSON_UNESCAPED_UNICODE);
            $inseres = DB::table('segments_prospects')->insertOrIgnore([
                'id' => $id, 'workspace_id' => $espace, 'nom' => $nom, 'canal' => self::CANAL_STOCKE[$canal], 'criteres' => $json,
            ]);
            if ($inseres !== 1) {
                return response()->json(['message' => 'Segment non créé. Un segment porte déjà ce nom.', 'motif' => 'Un segment porte déjà ce nom.'], 409);
            }
            $this->audit->record([
                'workspace_id' => $espace, 'user_id' => $auteur, 'method' => 'PROSPECTS_SEGMENT_CREE',
                'path' => 'prospects-segments | segment ' . $id . ' (' . $canal . ')', 'status' => 201,
                'payload_hash' => hash('sha256', $json . '|' . $canal),
            ]);

            return response()->json(['data' => ['id' => $id, 'nom' => $nom, 'canal' => $canal, 'criteres' => (object) $criteres, 'compte' => $apercu['compte']]], 201);
        });
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function lire(Request $r): array
    {
        $canal = Segments::canalCritere($r->input('canal')); // 422 hors liste
        $brut = $r->input('criteres', []);
        if (! is_array($brut) || ($brut !== [] && array_is_list($brut))) {
            throw ValidationException::withMessages(['criteres' => 'Les critères sont un objet.']);
        }
        $criteres = [];
        foreach ($brut as $cle => $valeur) {
            if (! in_array($cle, self::CRITERES, true)) {
                throw ValidationException::withMessages(['criteres.' . $cle => 'Critère inconnu : « ' . mb_substr((string) $cle, 0, 40) . ' ».']);
            }
            $criteres[$cle] = match ($cle) {
                'site_id' => is_string($valeur) && Str::isUuid($valeur) ? $valeur : $this->refuser($cle, 'un identifiant de site'),
                'departement' => $this->liste($cle, $valeur, '/^(0[1-9]|1[0-9]|2[1-9]|[3-8][0-9]|9[0-5]|2A|2B|97[1-6])$/'),
                default => $this->liste($cle, $valeur, '/^.{1,100}$/u'),
            };
        }

        return [$canal, $criteres];
    }

    /** @return list<string> */
    private function liste(string $cle, mixed $valeur, string $motif): array
    {
        $valeur = is_string($valeur) ? [$valeur] : $valeur;
        if (! is_array($valeur) || ! array_is_list($valeur) || $valeur === [] || count($valeur) > 20) {
            $this->refuser($cle, 'une liste de 1 à 20 valeurs');
        }
        foreach ($valeur as $v) {
            if (! is_string($v) || preg_match($motif, $v) !== 1) {
                $this->refuser($cle, 'des valeurs valides');
            }
        }

        return array_values(array_unique($valeur));
    }

    private function refuser(string $cle, string $attendu): never
    {
        throw ValidationException::withMessages(['criteres.' . $cle => 'Valeur refusée : ' . $attendu . ' est attendu.']);
    }

    /**
     * @param  array<string, mixed>  $criteres
     * @return array{canal: string, compte: int, exclus: int, correspondants: int, partiel: bool, prepare: bool, appels_plus_tard: bool}
     */
    private function compter(string $espace, string $canal, array $criteres): array
    {
        $base = DB::table('commerciaux_collectes')->where('workspace_id', $espace)
            ->whereNull('fusionnee_dans')->whereNull('efface_le')->whereNull('oppose_le');
        if (isset($criteres['site_id'])) {
            $base->where('site_id', $criteres['site_id']);
        }
        if (isset($criteres['departement'])) {
            $base->whereIn('departement', $criteres['departement']);
        }
        if (isset($criteres['region'])) {
            $base->whereIn('region', $criteres['region']);
        }
        $correspondants = (clone $base)->count();

        $ids = (clone $base)->orderBy('id')->limit(self::PLAFOND_EXAMEN + 1)->pluck('id');
        $partiel = $ids->count() > self::PLAFOND_EXAMEN;
        $ids = $ids->take(self::PLAFOND_EXAMEN);

        $compte = 0;
        foreach ($ids->chunk(self::LOT) as $lot) {
            $compte += count(Segments::contactsEligibles($espace, $canal, array_values($lot->map(fn ($i) => (string) $i)->all())));
        }

        return [
            'canal' => $canal, 'compte' => $compte, 'exclus' => max(0, $ids->count() - $compte), 'correspondants' => $correspondants,
            'partiel' => $partiel, 'prepare' => Segments::canalPrepare($canal), 'appels_plus_tard' => $canal === 'appel',
        ];
    }

    private function espaceOu403(): string
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 403, 'Aucun espace de travail courant.');

        return $espace;
    }
}
