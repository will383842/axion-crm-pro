<?php

namespace App\Crm\Presse;

use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Ce que `crm:presse:importer` écrit d'un journaliste en plus du chemin commun des personnes : fonction confirmée, numéro montré à l'écran Journalistes. */
final class JournalisteImporte
{
    public const MENTION = '(à vérifier)';

    /**
     * Le contact que la collecte retiendrait (adresse sur la fiche, sinon nom + fiche, corbeille comprise) est-il quelqu'un
     * d'autre : un autre nom à la même adresse, ou un homonyme avec une autre adresse ? Son numéro n'y est alors jamais écrit.
     * Sans adresse dans la ligne, un homonyme qui en porte une suffit : rien ne dit que c'est la même personne.
     */
    public static function porteParUnAutre(int $companyId, ?string $prenom, string $nom, ?string $email): bool
    {
        // Corbeille comprise (`deleted_at` lu) : la collecte rapproche aussi ces fiches, un numéro ne doit pas y glisser.
        $empreinte = "normalized_hash = encode(digest(normalize_name(coalesce(?, '') || '_' || ?) || '_' || ?::TEXT, 'sha256'), 'hex')";
        if ($email === null) {
            // `homonymeAutreAdresse` laisse passer les journalistes harmonisés : ici, aucun homonyme à adresse n'est admis.
            return DB::table('contacts')->where('company_id', $companyId)->whereNotNull('email')->whereRaw($empreinte, [$prenom, $nom, $companyId])->exists();
        }
        $contacts = DB::table('contacts')->where('company_id', $companyId)
            ->where(static fn ($q) => $q->where('email', $email)->orWhereRaw($empreinte, [$prenom, $nom, $companyId]))
            ->selectRaw("email = ?::citext AS meme_adresse, {$empreinte} AS meme_nom, email IS NOT NULL AS a_une_adresse, deleted_at", [$email, $prenom, $nom, $companyId])
            ->get();
        $aLAdresse = $contacts->where('meme_adresse', true);

        return $aLAdresse->isNotEmpty()
            ? ! $aLAdresse->contains('meme_nom', true)
            : $contacts->contains(static fn (\stdClass $c): bool => $c->meme_nom && $c->a_une_adresse);
    }

    /**
     * Remplace une fonction « (à vérifier) » par la fonction confirmée, SEULEMENT si elle vient de cet import et n'a pas été
     * touchée depuis. Au moindre doute, rien n'est écrit.
     *
     * @return ?string le compteur à incrémenter, ou null si la fiche dit déjà la même chose
     */
    public static function confirmerFonction(int $contactId, string $fonction): ?string
    {
        // Verrouillée jusqu'à la fin de la transaction de la ligne : une correction à la main en cours n'est pas écrasée.
        $c = DB::table('contacts')->where('id', $contactId)->whereNull('deleted_at')->lockForUpdate()
            ->first(['workspace_id', 'role', 'discovery_source', 'external_ref', 'field_origins']);
        $actuelle = trim((string) ($c->role ?? ''));
        if ($c === null || $actuelle === '' || $actuelle === $fonction) {
            return null;
        }
        $origines = json_decode((string) $c->field_origins, true);
        if (! str_ends_with($actuelle, self::MENTION)
            || str_ends_with($fonction, self::MENTION)
            || $c->discovery_source !== QualificationPresse::SOURCE
            || str_starts_with((string) $c->external_ref, 'journaliste:') // venu de la console, pas de la liste
            || ($origines['role'] ?? null) !== 'collected') {
            return 'fonctions_gardees';
        }
        DB::table('contacts')->where('id', $contactId)->whereNull('deleted_at')->update(['role' => $fonction, 'updated_at' => now()]);
        AuditLogger::log('contact.fonction_confirmee', [
            'workspace_id' => $c->workspace_id, 'resource_type' => 'contact', 'resource_id' => $contactId, 'source' => QualificationPresse::SOURCE,
        ]);

        return 'fonctions_confirmees';
    }

    /** Le numéro qui vient d'être posé sur le contact, reporté sur le journaliste RELIÉ, s'il n'en a pas et n'est pas opposé. */
    public static function reporterNumero(int $contactId, string $numero): void
    {
        DB::table('journalists')->where('contact_id', $contactId)->whereNull('deleted_at')->where('opt_out', false)
            ->whereRaw("coalesce(trim(phone), '') = ''")
            ->update(['phone' => $numero, 'updated_at' => now()]);
    }
}
