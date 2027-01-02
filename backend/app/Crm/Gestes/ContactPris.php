<?php

namespace App\Crm\Gestes;

use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Medias\OppositionsMedia;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Telephone\EtatAppel;
use App\Models\Company;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * « J'ai pris contact aujourd'hui » : une ligne d'`activities` de nature `contact_pris`, une par fiche et par jour de Paris.
 * Rien n'est effacé : annuler marque la ligne. N'envoie rien, et ne date aucun échange (ni 90 jours, ni conservation).
 *
 * @phpstan-type Pris array{id: int, le: string, par: ?string, par_moi: bool}
 */
final class ContactPris
{
    private const NATURE = 'contact_pris';

    /** La date d'annulation, à ajouter à toute lecture d'`activities` montrée à l'écran (null : la ligne vaut). */
    public const SQL_ANNULE_LE = "payload ->> 'annule_le' AS annule_le";

    /** sujet de l'API => [`subject_type`, table] */
    public const SUJETS = [
        'entreprise' => ['company', 'companies'], 'media' => ['media', 'media'], 'journaliste' => ['journalist', 'journalists'],
        'evenement' => ['event', 'events'], 'candidat' => ['candidate', 'candidates'],
    ];

    /**
     * @return array{data: Pris, deja_note: bool}
     *
     * @throws RefusContactPris
     */
    public function noter(string $espace, string $sujet, int $id, ?int $contact, string $auteur): array
    {
        [$type, $table] = self::SUJETS[$sujet];

        return WorkspaceContext::run($espace, function () use ($espace, $sujet, $type, $table, $id, $contact, $auteur): array {
            $fiche = DB::table($table)->where('workspace_id', $espace)->where('id', $id)->first();
            if ($fiche === null || ($fiche->deleted_at ?? null) !== null) {
                throw new RefusContactPris('introuvable', 404);
            }
            $personne = null;
            if ($contact !== null) {
                $personne = DB::table('contacts')->where('workspace_id', $espace)->where('company_id', $id)->whereNull('deleted_at')->where('id', $contact)->first(['person_key']);
                if ($sujet !== 'entreprise' || $personne === null) {
                    throw new RefusContactPris('contact_hors_fiche', 422);
                }
            }
            $this->verifierOpposition($espace, $sujet, $fiche, $contact);

            try {
                return DB::transaction(function () use ($espace, $sujet, $type, $id, $contact, $auteur, $fiche, $personne): array {
                    $jour = Carbon::now('Europe/Paris')->toDateString();
                    self::verrouiller($espace, $type, $id);
                    $duJour = DB::table('activities')->where('workspace_id', $espace)->where('kind', self::NATURE)
                        ->where('subject_type', $type)->where('subject_id', $id)->whereRaw("payload ->> 'jour' = ?", [$jour])
                        ->orderByDesc('id')->get(['id', 'payload']);
                    $valable = $duJour->first(static fn (stdClass $l): bool => ! str_contains((string) $l->payload, '"annule_le"'));
                    if ($valable !== null) {
                        return ['data' => $this->lire($espace, (int) $valable->id, $auteur), 'deja_note' => true];
                    }
                    $rang = $duJour->count();
                    do {
                        $reference = "console:pris:{$type}:{$id}:{$jour}:" . ++$rang;
                    } while (DB::table('activities')->where('workspace_id', $espace)->where('external_ref', $reference)->exists());
                    $ligne = (int) DB::table('activities')->insertGetId([
                        'workspace_id' => $espace, 'type' => self::NATURE, 'kind' => self::NATURE, 'title' => 'Contact pris',
                        'subject_type' => $type, 'subject_id' => $id, 'contact_id' => $contact, 'user_id' => $auteur,
                        'person_key' => $personne !== null ? $personne->person_key : ($sujet === 'candidat' ? $fiche->person_key : null),
                        'external_ref' => $reference, 'payload' => json_encode(['jour' => $jour], JSON_THROW_ON_ERROR),
                        'occurred_at' => now(), 'created_at' => now(),
                    ]);
                    AuditLogger::log('contacts.pris', ['workspace_id' => $espace, 'resource_type' => $type, 'resource_id' => $id, 'actor_user_id' => $auteur]);

                    return ['data' => $this->lire($espace, $ligne, $auteur), 'deja_note' => false];
                });
            } catch (QueryException $e) {
                // La base refuse encore la nature : la migration n'est pas passée.
                throw ($e->errorInfo[0] ?? null) === '23514' ? new RefusContactPris('mise_a_jour_en_cours', 503) : $e;
            }
        });
    }

    /**
     * @return Pris|null le précédent encore valable de la fiche
     *
     * @throws RefusContactPris
     */
    public function annuler(string $espace, int $activite, string $auteur): ?array
    {
        return WorkspaceContext::run($espace, fn (): ?array => DB::transaction(function () use ($espace, $activite, $auteur): ?array {
            $lire = static fn (): ?stdClass => DB::table('activities')->where('workspace_id', $espace)->where('kind', self::NATURE)->where('id', $activite)->first();
            $ligne = $lire() ?? throw new RefusContactPris('introuvable', 404);
            self::verrouiller($espace, (string) $ligne->subject_type, (int) $ligne->subject_id);
            if (! str_contains((string) ($lire()->payload ?? ''), '"annule_le"')) {
                DB::update("UPDATE activities SET payload = payload || jsonb_build_object('annule_le', ?::text, 'annule_par', ?::text) WHERE workspace_id = ? AND id = ?", [now()->utc()->toIso8601String(), $auteur, $espace, $activite]);
                AuditLogger::log('contacts.pris_annule', ['workspace_id' => $espace, 'resource_type' => (string) $ligne->subject_type, 'resource_id' => (int) $ligne->subject_id, 'actor_user_id' => $auteur]);
            }
            $sujet = (string) array_search((string) $ligne->subject_type, array_map(static fn (array $s): string => $s[0], self::SUJETS), true);

            return self::pour($espace, $sujet, [(int) $ligne->subject_id], $auteur)[(int) $ligne->subject_id] ?? null;
        }));
    }

    /**
     * Le dernier contact valable de chaque fiche d'une page, en UNE requête.
     *
     * @param  list<int>  $ids
     * @return array<int, Pris>
     */
    public static function pour(string $espace, string $sujet, array $ids, ?string $moi = null): array
    {
        if ($ids === []) {
            return [];
        }

        return WorkspaceContext::run($espace, static function () use ($espace, $sujet, $ids, $moi): array {
            $pris = [];
            foreach (DB::table('activities as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.workspace_id', $espace)->where('a.kind', self::NATURE)->where('a.subject_type', self::SUJETS[$sujet][0])->whereIn('a.subject_id', $ids)
                ->whereRaw("a.payload ->> 'annule_le' IS NULL")
                ->selectRaw('DISTINCT ON (a.subject_id) a.subject_id, a.id, a.occurred_at, a.user_id, u.name')
                ->orderBy('a.subject_id')->orderByDesc('a.occurred_at')->orderByDesc('a.id')->get() as $l) {
                $pris[(int) $l->subject_id] = self::forme($l, $moi);
            }

            return $pris;
        });
    }

    /**
     * Ligne remise à la personne (accès à ses données) : l'annulation se lit aussi au titre.
     *
     * @param  array<string, mixed>  $ligne  `payload` décodé ou encore en texte
     * @return array<string, mixed>
     */
    public static function pourLaPersonne(array $ligne): array
    {
        $payload = $ligne['payload'] ?? null;
        $lu = is_string($payload) ? json_decode($payload, true) : $payload;
        if (($ligne['kind'] ?? null) === self::NATURE && isset($lu['annule_le'])) {
            $ligne['title'] = ($ligne['title'] ?? '') . ' (annulé)';
        }

        return $ligne;
    }

    /** @return Pris */
    private function lire(string $espace, int $id, string $moi): array
    {
        return self::forme(DB::table('activities as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.workspace_id', $espace)->where('a.id', $id)->first(['a.id', 'a.occurred_at', 'a.user_id', 'u.name']) ?? throw new RefusContactPris('introuvable', 404), $moi);
    }

    /** @return Pris */
    private static function forme(stdClass $l, ?string $moi): array
    {
        return ['id' => (int) $l->id, 'le' => Carbon::parse((string) $l->occurred_at)->utc()->toIso8601String(), 'par' => $l->name, 'par_moi' => $moi !== null && $l->user_id === $moi];
    }

    /** Un seul geste à la fois par fiche : noter et annuler attendent l'un après l'autre. */
    private static function verrouiller(string $espace, string $type, int $id): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["contact-pris:{$espace}:{$type}:{$id}"]);
    }

    /** Une personne qui a refusé n'est pas notée ; une lecture impossible ne vaut jamais « ouvert ». */
    private function verifierOpposition(string $espace, string $sujet, stdClass $fiche, ?int $contact): void
    {
        try {
            // Point de sauvegarde : une lecture en échec ne casse pas la transaction de l'appelant.
            $etat = DB::transaction(static function () use ($espace, $sujet, $fiche, $contact): string {
                if (($fiche->opt_out ?? false) === true) {
                    return 'oppose';
                }
                if ($contact !== null) {
                    $appel = (new EtatAppel)->pourContact($espace, $contact);
                    // Un numéro seul refusé (standard partagé) ne ferme pas la personne.
                    if ($appel['etat'] === StatutTelephone::INCONNU || ($appel['etat'] === StatutTelephone::OPPOSE && $appel['motif'] !== StatutTelephone::NUMERO)) {
                        return $appel['etat'];
                    }
                }
                if ($sujet === 'media') {
                    // SIREN, adresse et numéro du média et de sa fiche liée.
                    [$media, $liee] = OppositionsMedia::relire((int) $fiche->id) ?? [$fiche, null];
                    if ((new OppositionsMedia(new StatutOpposition, $espace))->refuse($media, $liee)) {
                        return 'oppose';
                    }
                }
                $email = match ($sujet) {
                    'journaliste', 'candidat' => $fiche->email,
                    default => null,
                };
                $siren = $sujet === 'entreprise' ? $fiche->siren : null;
                if (($email !== null || $siren !== null) && (new StatutOpposition)->pourLignes($espace, [['email' => $email, 'siren' => $siren]], sansRebondsDurs: true)[0]['opposee']) {
                    return 'oppose';
                }
                if ($sujet === 'entreprise') {
                    $entreprises = Company::query()->where('workspace_id', $espace)->whereKey($fiche->id)->with('contacts')->get();

                    return Joignabilite::etatsEmail($espace, $entreprises)[$fiche->id] ?? 'ouvert';
                }
                $podcast = $sujet === 'media' ? DB::table('media_podcasts')->where('workspace_id', $espace)->where('media_id', $fiche->id)->first() : null;

                return $podcast !== null && ContactsPodcast::refuses($espace, (array) $podcast) ? 'oppose' : 'ouvert';
            });
        } catch (Throwable) {
            $etat = 'inconnu';
        }
        if ($etat !== 'ouvert') {
            throw new RefusContactPris($etat === 'oppose' ? 'opposition' : 'opposition_illisible', $etat === 'oppose' ? 422 : 503);
        }
    }
}
