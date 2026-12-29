<?php

namespace App\Crm\Rgpd;

use App\Crm\Opposition\FormesAdresse;
use App\Events\NotificationCreated;
use App\Support\TracePanne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Une opposition reçue du site signale, comme celle traitée au CRM, les fiches ENTREPRISE qui portent encore un numéro de la personne : la même demande
 * RGPD « opposition », close, avec `result.fiches_entreprise` que l'écran des demandes affiche. Rien n'est vidé ni supprimé, rien ne repart vers le site
 * (`origin`). Une demande par adresse et par espace : un rejeu relève de nouveau les fiches et garde le reste de la demande. Aucune fiche : aucune demande.
 * À appeler dans le contexte de l'espace, hors transaction, l'opposition déjà validée.
 *
 * La demande naît close, sans pastille « à traiter » : dès qu'elle porte une fiche, la cloche prévient chaque compte qui voit les demandes RGPD, une fois par demande
 * (la ligne écrite sert de marque, lue ou non), sans coordonnée ni nom.
 */
final class SignalementFichesOpposees
{
    public const ORIGINE = 'site-sync-gdpr';

    private const TYPE_CLOCHE = 'rgpd.opposition_site';

    private const DROIT = 'rgpd.view';

    private const TITRE = 'Opposition venue du site';

    private const CORPS = 'Une opposition venue du site concerne une fiche entreprise. Ouvrez les demandes RGPD.';

    /**
     * @param  list<string>  $telephones
     * @param  ?int  $trace  l'activité de l'opposition : la demande porte le jour de sa réception, même si la tâche est reprise plus tard
     * @return bool faux si la recherche des fiches a échoué : la demande dit « recherche non faite », à compléter par un rejeu
     */
    public static function signaler(string $espace, string $email, array $telephones, ?int $trace = null): bool
    {
        $email = mb_strtolower(trim($email));
        try {
            $fiches = EffacementCoordonneesFiches::entreprisesAuxNumeros($email, $telephones, $espace);
        } catch (Throwable $e) { // jamais le message : il cite l'adresse et les numéros
            Log::error('rgpd.fiches_entreprise non cherchées', ['workspace_id' => $espace, 'exception' => $e::class]);
            $fiches = null; // « recherche non faite », qui n'est pas « aucune »
        }
        $aucune = $fiches !== null && $fiches['total'] === 0 && ! $fiches['coupee'];

        $prevenus = DB::transaction(static function () use ($espace, $email, $fiches, $aucune, $trace): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['rgpd_requests.opposition.site|' . $espace . '|' . $email]);
            $existante = DB::table('rgpd_requests')->where('workspace_id', $espace)->where('type', 'opposition')->whereIn('subject_email', FormesAdresse::casses($email))
                ->whereRaw("metadata ->> 'origin' = ?", [self::ORIGINE])->first([
                    'id', DB::raw("jsonb_typeof(metadata -> 'result' -> 'fiches_entreprise') = 'null' AS non_cherchee"),
                ]);
            // Aucune fiche : aucune demande créée, et une liste déjà relevée reste. Seule une « recherche non faite » est complétée.
            if ($aucune && ! ($existante->non_cherchee ?? false)) {
                return [];
            }
            $metadata = json_encode(['origin' => self::ORIGINE, 'result' => ['fiches_entreprise' => $fiches]], JSON_THROW_ON_ERROR);
            if ($existante !== null) {
                // Une recherche manquée n'efface pas la liste déjà relevée ; ce qu'un autre traitement a noté sur la demande ({@see TransmissionsDuDemandeur}) reste.
                $fiches === null || DB::update("UPDATE rgpd_requests SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || ?::jsonb, updated_at = ? WHERE id = ?", [$metadata, now(), $existante->id]);

                return self::prevenir($espace, (int) $existante->id, $fiches);
            }
            $recue = $trace === null ? null : DB::table('activities')->where('workspace_id', $espace)->where('id', $trace)->value('created_at');
            $demande = (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => $espace, 'type' => 'opposition', 'status' => 'done', 'subject_email' => $email,
                'requested_at' => $recue ?? now(), 'processed_at' => now(), 'metadata' => $metadata, 'created_at' => now(), 'updated_at' => now()]);

            return self::prevenir($espace, $demande, $fiches);
        });

        // Après la validation : la diffusion ne part pas pour une ligne annulée, et sa panne ne défait rien (la cloche la relira).
        foreach ($prevenus as [$id, $compte, $lien]) {
            try {
                event(new NotificationCreated($espace, $id, self::TYPE_CLOCHE, self::TITRE, self::CORPS, 'warning', $lien, $compte));
            } catch (Throwable $e) {
                Log::error('rgpd.fiches_entreprise : diffusion en échec', ['workspace_id' => $espace] + TracePanne::de($e));
            }
        }

        return $fiches !== null;
    }

    /**
     * Écrit la cloche, sous le verrou de la demande (deux rejeux ne sonnent pas deux fois). Point de sauvegarde : son échec n'annule pas la demande.
     * Il est rendu à la main : sur un interblocage, `DB::transaction()` imbriqué ne revient pas au point de sauvegarde, et la demande serait perdue sans bruit.
     *
     * @param  ?array{total: int}  $fiches
     * @return list<array{int|string, string, string}> identifiant, compte et lien de chaque ligne écrite
     */
    private static function prevenir(string $espace, int $demande, ?array $fiches): array
    {
        if ($fiches === null || $fiches['total'] === 0) {
            return []; // rien de relevé : on n'annonce pas une fiche
        }
        $lien = '/rgpd/requests?demande=' . $demande;
        DB::beginTransaction();
        try {
            $ecrites = [];
            $deja = DB::table('notifications')->where('workspace_id', $espace)->where('type', self::TYPE_CLOCHE)->where('action_url', $lien)->pluck('user_id')->all();
            foreach (array_diff(self::comptesQuiVoient($espace), $deja) as $compte) {
                $id = DB::table('notifications')->insertGetId(['workspace_id' => $espace, 'user_id' => $compte, 'type' => self::TYPE_CLOCHE,
                    'title' => self::TITRE, 'body' => self::CORPS, 'action_url' => $lien, 'created_at' => now()]);
                $ecrites[] = [$id, $compte, $lien];
            }
            DB::commit();

            return $ecrites;
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('rgpd.fiches_entreprise : cloche non écrite', ['workspace_id' => $espace] + TracePanne::de($e));

            return [];
        }
    }

    /** @return list<string> les comptes actifs de l'espace, accès non retiré, qui ont le droit de voir les demandes RGPD, par un rôle ou directement */
    private static function comptesQuiVoient(string $espace): array
    {
        $porteurs = static fn (string $table) => DB::table($table . ' as m')->where('m.model_type', 'App\\Models\\User')
            ->where(static fn ($q) => $q->where('m.team_id', $espace)->orWhereNull('m.team_id'));
        $parRole = $porteurs('model_has_roles')->join('role_has_permissions as rp', 'rp.role_id', '=', 'm.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('p.name', self::DROIT)->select('m.model_id');
        $direct = $porteurs('model_has_permissions')->join('permissions as p', 'p.id', '=', 'm.permission_id')->where('p.name', self::DROIT)->select('m.model_id');

        return array_values(DB::table('users')->whereNull('deleted_at')
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('user_workspaces as uw')->whereColumn('uw.user_id', 'users.id')->where('uw.workspace_id', $espace)->whereNotNull('uw.revoked_at'))
            ->where(static fn ($q) => $q->whereIn('id', $parRole)->orWhereIn('id', $direct))
            ->pluck('id')->map(static fn ($id): string => (string) $id)->all());
    }
}
