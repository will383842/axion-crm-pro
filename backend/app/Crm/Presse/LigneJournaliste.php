<?php

namespace App\Crm\Presse;

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Scraping\ScrapedRecordIngestService;
use App\Support\LinkedinSlug;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * La ligne `journalists` du contact que `crm:presse:importer` vient d'écrire : c'est elle que montrent l'écran Journalistes et la fiche du
 * média. Trouvée ou créée, complétée sans rien remplacer, avec les seules coordonnées portées par le contact. Au moindre doute, rien.
 *
 * Le contact ne reçoit PAS la référence `journaliste:<id>` : elle le ferait passer pour un journaliste de la console, que la garde des
 * homonymes et la confirmation de fonction traitent autrement. Le lien est `journalists.contact_id`.
 */
final class LigneJournaliste
{
    public const CREEE = 'journalistes_lignes_creees';

    public const COMPLETEE = 'journalistes_lignes_completees';

    public const ECARTEE = 'journalistes_lignes_ecartees';

    public function __construct(private readonly ScrapedRecordIngestService $funnel) {}

    /** @return ?string le compteur à incrémenter, ou null si la ligne disait déjà tout */
    public function rattacher(string $workspaceId, int $contactId, int $mediaId, ?string $rubrique, ?string $acces): ?string
    {
        $c = DB::table('contacts')->where('id', $contactId)->whereNull('deleted_at')
            ->first(['id', 'first_name', 'last_name', 'role', 'email', 'phone', 'linkedin_url', 'person_key', 'metadata']);
        if ($c === null) {
            return self::ECARTEE;
        }
        $meta = json_decode((string) $c->metadata, true);
        $meta = is_array($meta) ? $meta : [];
        if (isset($meta['opposition_presse_le']) || $this->funnel->estOppose($c->email, $c->phone)) {
            return self::ECARTEE;
        }
        // Qui a refusé d'être appelé : son numéro n'est pas recopié.
        $numero = $c->phone !== null && ! EcartTelephone::marquee($workspaceId, $contactId, [$c->person_key], [$c->phone]) ? $c->phone : null;
        $slug = $c->linkedin_url === null ? null : LinkedinSlug::normalize((string) $c->linkedin_url);
        $valeurs = array_filter([
            'first_name' => $this->borner($c->first_name, 120),
            'last_name' => $this->borner($c->last_name, 120),
            'role' => $this->borner($c->role, 160),
            'beat' => $this->borner($rubrique ?? ($meta['rubrique'] ?? null), 160),
            'email' => $c->email,
            'phone' => $numero,
            'acces' => $acces ?? ($meta['acces'] ?? null),
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        // Les lignes de CE média qui peuvent être cette personne, corbeille et opposées comprises.
        $nom = "normalize_name(coalesce(first_name, '') || '_' || coalesce(last_name, '')) = normalize_name(coalesce(?, '') || '_' || ?)";
        $noms = [$valeurs['first_name'] ?? null, $valeurs['last_name'] ?? ''];
        $candidates = DB::table('journalists')->where('workspace_id', $workspaceId)->where('media_id', $mediaId)
            ->select(['id', 'contact_id', 'first_name', 'last_name', 'role', 'beat', 'email', 'phone', 'acces', 'linkedin_slug', 'opt_out', 'harmonise_le', 'deleted_at'])
            ->selectRaw("{$nom} AS meme_nom", $noms)
            ->where(static function ($q) use ($contactId, $nom, $noms, $c, $slug): void {
                $q->where('contact_id', $contactId)->orWhereRaw($nom, $noms);
                if ($c->email !== null) {
                    $q->orWhere('email', $c->email);
                }
                if ($slug !== null) {
                    $q->orWhere('linkedin_slug', $slug);
                }
            })
            ->orderBy('id')->lockForUpdate()->get();

        $fermee = static fn (stdClass $l): bool => (bool) $l->opt_out || $l->deleted_at !== null;
        $liees = $candidates->filter(static fn (stdClass $l): bool => (int) $l->contact_id === $contactId);
        if ($liees->isNotEmpty()) {
            $ligne = $liees->contains($fermee) ? false : $liees->first();
        } elseif ($candidates->isEmpty()) {
            $ligne = null;
        } else {
            // Une seule ligne, de même nom, jamais reliée, sans adresse contraire : sinon c'est un doute.
            $l = $candidates->first();
            $sure = $candidates->count() === 1 && (bool) $l->meme_nom && ! $fermee($l) && $l->contact_id === null && $l->harmonise_le === null
                && ($l->email === null || mb_strtolower((string) $l->email) === mb_strtolower((string) $c->email));
            $ligne = $sure ? $l : false;
        }
        if ($ligne === false) {
            return self::ECARTEE;
        }

        // Le profil LinkedIn est unique par espace : déjà porté ailleurs, il n'est pas répété.
        if ($slug !== null && ! DB::table('journalists')->where('workspace_id', $workspaceId)->where('linkedin_slug', $slug)->exists()) {
            $valeurs['linkedin_slug'] = $slug;
        }

        if ($ligne === null) {
            return $this->creer($valeurs + [
                'workspace_id' => $workspaceId, 'media_id' => $mediaId, 'contact_id' => $contactId, 'source' => 'liste-presse',
                'harmonise_le' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $maj = [];
        foreach ($valeurs + ['contact_id' => $contactId] as $colonne => $valeur) {
            if (trim((string) ($ligne->{$colonne} ?? '')) === '') {
                $maj[$colonne] = $valeur;
            }
        }
        if ($maj === []) {
            return null;
        }
        DB::table('journalists')->where('id', $ligne->id)->update($maj + ['harmonise_le' => $ligne->harmonise_le ?? now(), 'updated_at' => now()]);

        return self::COMPLETEE;
    }

    /**
     * La base marque `opt_out` à l'entrée la fiche d'une personne déjà opposée : on ne la garde pas.
     *
     * @param  array<string, mixed>  $valeurs
     */
    private function creer(array $valeurs): string
    {
        DB::beginTransaction();
        $id = DB::table('journalists')->insertGetId($valeurs);
        if ((bool) DB::table('journalists')->where('id', $id)->value('opt_out')) {
            DB::rollBack();

            return self::ECARTEE;
        }
        DB::commit();

        return self::CREEE;
    }

    private function borner(mixed $valeur, int $longueur): ?string
    {
        return is_string($valeur) && trim($valeur) !== '' ? mb_substr(trim($valeur), 0, $longueur) : null;
    }
}
