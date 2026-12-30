<?php

namespace App\Envoi\Sequence;

use App\Envoi\Gardes\AdressesClientes;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * La relation commerciale a avancé sans passer par la séquence : l'entreprise est devenue cliente, ou un rendez-vous a été
 * pris. Une relance de prospection n'a plus de sens : le séquenceur arrête l'inscription (RR-5C, cahier D3-D6 § 10).
 *
 * Lecture seule du CRM. Trois requêtes au plus, chacune filtrée sur `workspace_id` (la RLS est contournée sous le
 * propriétaire : seul ce filtre cloisonne). Rien n'est écrit ici, rien n'est supprimé.
 */
final class RelationAvancee
{
    public const MOTIF_CLIENT = 'client';

    /** L'adresse est aussi celle d'une AUTRE fiche, cliente. L'appelant dit d'abord une opposition éventuelle, puis arrête pour `client`. */
    public const MOTIF_ADRESSE_CLIENTE = 'adresse_cliente';

    public const MOTIF_RENDEZ_VOUS = 'rendez_vous';

    /** Un rendez-vous plus ancien que ce délai avant l'inscription n'arrête pas la séquence (ESCALADE 4). */
    public const JOURS_RENDEZ_VOUS = 30;

    /** @return ?string `client`, `adresse_cliente`, `rendez_vous`, ou null : la séquence continue. */
    public function motif(string $ws, int $entrepriseId, ?int $contactId, DateTimeImmutable $inscriteLe): ?string
    {
        // Lecture CONSCIENTE de `deleted_at` (elle le nomme) : une entreprise cliente mise à la corbeille arrête tout de même
        // la séquence (échec fermé : jamais de relance à un client), donc on ne filtre pas la corbeille.
        // De même pour l'adresse, lue dans la même requête.
        // Sans personne : l'adresse générale de la fiche.
        $adresse = trim((string) ($contactId === null
            ? DB::table('companies')->where('workspace_id', $ws)->where('id', $entrepriseId)->first(['email_generic', 'deleted_at'])?->email_generic
            : DB::table('contacts')->where('workspace_id', $ws)->where('id', $contactId)->first(['email', 'deleted_at'])?->email));
        [$cliente, $parametres] = $adresse === '' ? ['SELECT 1 WHERE false', []] : AdressesClientes::requete($ws, [$adresse]);
        $fiche = DB::table('companies')->where('workspace_id', $ws)->where('id', $entrepriseId)->select(['lifecycle_stage', 'deleted_at'])
            ->selectRaw("EXISTS ({$cliente}) AS adresse_cliente", $parametres)->first();
        if ($fiche !== null && $fiche->lifecycle_stage === AdressesClientes::ETAPE) {
            return self::MOTIF_CLIENT;
        }
        if ($fiche !== null && $fiche->adresse_cliente) {
            return self::MOTIF_ADRESSE_CLIENTE;
        }

        $depuis = $inscriteLe->modify('-' . self::JOURS_RENDEZ_VOUS . ' days')->format('c');
        $rendezVous = DB::table('activities')->where('workspace_id', $ws)->where('created_at', '>=', $depuis)
            ->where(function ($q) use ($entrepriseId, $contactId) {
                $q->where(fn ($r) => $r->where('kind', 'calendly_booked')->where('subject_type', 'company')->where('subject_id', $entrepriseId))
                    ->orWhere(fn ($r) => $r->where('kind', 'task')->whereRaw("payload->>'genre' = 'rendez_vous'")
                        ->where(fn ($s) => $s->where(fn ($t) => $t->where('subject_type', 'company')->where('subject_id', $entrepriseId))
                            ->when($contactId !== null, fn ($u) => $u->orWhere(fn ($t) => $t->where('subject_type', 'contact')->where('subject_id', $contactId)))));
            })->exists();

        return $rendezVous ? self::MOTIF_RENDEZ_VOUS : null;
    }
}
