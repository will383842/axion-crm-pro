<?php

namespace App\Envoi\Desinscription;

use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Crée l'inscription à laquelle un lien de désinscription est lié. */
final class InscriptionsEnvoi
{
    /** @return string la référence opaque (UUID) à placer dans le jeton */
    public static function creer(string $workspaceId, string $adresse, string $portee = 'business', ?int $contactId = null): string
    {
        $adresse = mb_strtolower(trim($adresse));
        $reference = (string) Str::uuid();
        WorkspaceContext::run($workspaceId, function () use ($workspaceId, $adresse, $portee, $reference, $contactId): void {
            DB::table('envoi_liens_desinscription')->insert([
                'workspace_id' => $workspaceId,
                'reference' => $reference,
                // Jamais l'adresse en clair (décision du 2026-08-18) : empreinte + référence au contact.
                'contact_id' => $contactId,
                'empreinte_adresse' => ListeSuppression::empreinte($adresse),
                'portee' => $portee,
            ]);
        });

        return $reference;
    }

    /**
     * Portée de l'opposition que ce lien exprime : `reseau` quand cette adresse n'est inscrite, dans l'espace, qu'à des campagnes du
     * réseau. Déduite de l'inscription et non du lien : le CHECK de `envoi_liens_desinscription.portee` n'admet que `business` et
     * `vivier`, et la table est en ajout seul. Toute autre adresse garde la portée du lien.
     */
    public static function porteeReelle(string $workspaceId, string $empreinte, string $portee): string
    {
        $seule = WorkspaceContext::run($workspaceId, fn () => DB::table('envoi_inscriptions')->where('workspace_id', $workspaceId)
            ->where('empreinte_adresse', trim($empreinte))
            ->selectRaw("CASE WHEN bool_and(population = 'reseau') THEN 'reseau' END AS portee")->value('portee'));

        return $seule === 'reseau' ? 'reseau' : $portee;
    }

    /** Lecture seule : cette référence existe-t-elle dans cet espace ? */
    public static function existe(string $workspaceId, string $reference): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_liens_desinscription')->where('workspace_id', $workspaceId)->where('reference', $reference)->exists());
    }
}
