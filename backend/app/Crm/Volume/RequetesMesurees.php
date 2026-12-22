<?php

namespace App\Crm\Volume;

use App\Models\Contact;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Liste FERMÉE des requêtes jouées par `crm:volume-mesurer` (L8-12, §2.5).
 *
 * Aucune option de la commande ne peut en ajouter une : ajouter une requête = modifier cette classe
 * (et NOMS, donc le test). Lecture seule : chaque entrée est un constructeur de requêtes `select`.
 */
final class RequetesMesurees
{
    /** @var list<string> ordre du rapport */
    public const NOMS = [
        'contacts_page_1', 'contacts_page_200', 'contacts_recherche_nom', 'fiche_contact', 'chronologie_contact',
        'journal_page_1', 'matrice_droits', 'audience_comptage', 'journal_filtre_action',
    ];

    private const PAGE = 50;

    /**
     * @return array<string, Builder> nom => requête, dans l'ordre de NOMS
     */
    public static function requetes(string $ws): array
    {
        // Contact passe par le modèle : la corbeille (`deleted_at`) est exclue, comme dans l'application.
        $contacts = fn () => Contact::query()->where('workspace_id', $ws)->toBase();
        $contactId = $contacts()->orderBy('id')->value('id');

        $requetes = [
            'contacts_page_1' => $contacts()->orderBy('id')->limit(self::PAGE),
            'contacts_page_200' => $contacts()->orderBy('id')->offset(199 * self::PAGE)->limit(self::PAGE),
            'contacts_recherche_nom' => $contacts()->where('last_name', 'like', 'Fiche 12%')->orderBy('id')->limit(self::PAGE),
            'fiche_contact' => $contacts()->where('id', $contactId),
            'chronologie_contact' => DB::table('activities')->where('workspace_id', $ws)->where('contact_id', $contactId)
                ->orderByDesc('created_at')->limit(self::PAGE),
            'journal_page_1' => DB::table('business_events')->where('workspace_id', $ws)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE),
            'matrice_droits' => DB::table('role_has_permissions')
                ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->select('roles.name as role', 'permissions.name as permission')->orderBy('roles.name')->orderBy('permissions.name'),
            'audience_comptage' => $contacts()->whereNotNull('email')->where('email_status', '!=', 'invalid')->selectRaw('count(*) as total'),
            'journal_filtre_action' => DB::table('business_events')->where('workspace_id', $ws)->where('action', 'volume.fictif')
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE),
        ];

        return array_replace(array_flip(self::NOMS), $requetes);
    }
}
