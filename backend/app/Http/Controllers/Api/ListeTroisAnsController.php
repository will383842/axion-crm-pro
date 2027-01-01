<?php

namespace App\Http\Controllers\Api;

use App\Crm\Conservation\DernierContact;
use App\Crm\Conservation\PreparationListe;
use App\Crm\Rgpd\OuvertureDemande;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * « Sans contact depuis plus de 3 ans » : la personne qui administre l'espace décide pour CHAQUE fiche, une à une.
 * Aucune route n'efface ni ne modifie une fiche, et aucune n'agit sur plusieurs fiches à la fois. « Effacer » ouvre la
 * demande d'effacement existante, qui se traite ensuite dans « Demandes RGPD » avec ses propres garde-fous.
 */
class ListeTroisAnsController extends ApiController
{
    private const PAR_PAGE = 25;

    public function index(Request $r): JsonResponse
    {
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 404);
        $actif = config('crm.liste_trois_ans.enabled') === true;
        $marquees = $r->query('vue') === 'marquees';

        $requete = $marquees
            ? DB::table('liste_trois_ans')->where('liste_trois_ans.workspace_id', $espace)->where('retenu', true)->where('decision', 'a_effacer')
            : PreparationListe::aDecider($espace);
        $page = $requete->join('contacts as c', 'c.id', '=', 'liste_trois_ans.contact_id')->leftJoin('companies as e', 'e.id', '=', 'c.company_id')
            ->whereNull('c.deleted_at')->orderBy('dernier_contact_le')->orderBy('liste_trois_ans.contact_id')
            ->paginate(self::PAR_PAGE, ['liste_trois_ans.contact_id', 'c.first_name', 'c.last_name', 'c.email', 'e.denomination']);
        // La liste date du dernier passage : un échange arrivé depuis retire la ligne.
        $faits = DernierContact::pour($espace, array_values(array_map(static fn ($l): int => (int) $l->contact_id, $page->items())));
        $lignes = [];
        foreach ($page->items() as $l) {
            $f = $faits[(int) $l->contact_id] ?? null;
            if ($f !== null && $f['ancien'] && ! $f['en_demande']) {
                $lignes[] = [
                    'contact_id' => (int) $l->contact_id,
                    'nom' => trim($l->first_name . ' ' . $l->last_name),
                    'entreprise' => $l->denomination,
                    'dernier_contact_le' => $f['le'],
                    'nature' => $f['nature'],
                    'a_une_adresse' => trim((string) $l->email) !== '',
                ];
            }
        }
        $etat = DB::table('liste_trois_ans')->where('workspace_id', $espace)
            ->selectRaw('count(*) FILTER (WHERE retenu AND dernier_contact_le IS NULL) AS sans_date, max(prepare_le) AS prepare_le')->first();

        return $this->ok([
            'actif' => $actif,
            'peut_effacer' => (bool) $r->user()?->can('rgpd.handle'),
            'report_mois' => (int) config('crm.liste_trois_ans.report_mois'),
            'data' => $lignes,
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'dernier' => $page->lastPage(),
                'sans_date' => (int) ($etat->sans_date ?? 0), 'prepare_le' => $etat->prepare_le ?? null],
        ]);
    }

    public function garder(Request $r, int $contact): JsonResponse
    {
        $this->ligne($contact);
        $jusqu = CarbonImmutable::now()->addMonthsNoOverflow((int) config('crm.liste_trois_ans.report_mois'))->toDateString();
        $this->decider($r, $contact, 'garder', $jusqu);

        return $this->ok(['reparait_le' => $jusqu]);
    }

    public function marquer(Request $r, int $contact): JsonResponse
    {
        $this->ligne($contact);
        $this->decider($r, $contact, 'a_effacer');

        return $this->ok(['marquee' => true]);
    }

    public function effacer(Request $r, int $contact): JsonResponse
    {
        $espace = $this->ligne($contact);
        $email = trim((string) DB::table('contacts')->where('workspace_id', $espace)->where('id', $contact)->value('email'));
        if ($email === '') {
            return response()->json(['error' => 'sans_adresse', 'message' => 'Cette fiche n’a pas d’adresse e-mail : marquez-la « À effacer ».'], 422);
        }
        // Le verrou de l'ADRESSE : ni un double clic, ni deux fiches de la même adresse n'ouvrent deux demandes.
        $demande = DB::transaction(function () use ($r, $espace, $contact, $email): ?int {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['liste-trois-ans|' . $espace . '|' . mb_strtolower($email)]);
            if (DernierContact::pour($espace, [$contact])[$contact]['en_demande'] ?? true) {
                return null;
            }
            $req = OuvertureDemande::ouvrir($espace, 'erasure', $email, ['origin' => DernierContact::ORIGINE_DEMANDE]);
            $this->decider($r, $contact, 'effacer', demande: (int) $req->id);

            return (int) $req->id;
        });
        if ($demande === null) {
            return response()->json(['error' => 'deja_decide', 'message' => 'La demande d’effacement est déjà ouverte.'], 409);
        }

        return $this->ok(['demande_id' => $demande]);
    }

    /** La fiche doit être dans la liste de CET espace, sans demande d'effacement en cours, et toujours sans contact depuis 3 ans. */
    private function ligne(int $contact): string
    {
        abort_if(config('crm.liste_trois_ans.enabled') !== true, 409, 'La liste des trois ans est éteinte.');
        $espace = $this->espaceCourantOuNull();
        abort_if($espace === null, 404);
        $ligne = DB::table('liste_trois_ans')->where('workspace_id', $espace)->where('contact_id', $contact)->first(['retenu', 'decision']);
        abort_if($ligne === null, 404);
        $f = DernierContact::pour($espace, [$contact])[$contact] ?? null;
        $aRejuger = $ligne->decision !== 'effacer' || PreparationListe::aDecider($espace)->where('contact_id', $contact)->exists();
        abort_if(! $ligne->retenu || ! $aRejuger || $f === null || ! $f['ancien'] || $f['en_demande'], 409, 'Cette fiche n’est plus à décider. Rechargez la liste.');

        return $espace;
    }

    private function decider(Request $r, int $contact, string $decision, ?string $reparait = null, ?int $demande = null): void
    {
        DB::table('liste_trois_ans')->where('workspace_id', $this->espaceCourantOuNull())->where('contact_id', $contact)
            ->update(['decision' => $decision, 'decide_le' => now(), 'decide_par' => $r->user()?->id, 'reparait_le' => $reparait, 'demande_id' => $demande]);
    }
}
