<?php

namespace App\Envoi\Reponses;

use App\Crm\Doublons\FusionFiches;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Peut-on écrire à la personne de cette réponse ? LECTURE SEULE, avec les règles des campagnes (`StatutOpposition`, `NePasDemarcher`), sur :
 *  - ses adresses : celle qui a répondu, celle de la fiche (geste « fiche » ou inscription), celle à qui on avait écrit ;
 *  - un STOP reçu d'une AUTRE adresse, si sa réponse est liée à la même fiche de personne (même règle que l'écran ; le registre, lui, n'oppose
 *    que des adresses). Une fiche sans nom, ou l'adresse générale d'une entreprise, n'est pas une personne ;
 *  - le profil LinkedIn de ces fiches, et de toute fiche qui porte une de ces adresses : opposé, il ferme la personne partout ;
 *  - ses organisations : celles des fiches et des inscriptions, avec toutes les fiches fusionnées avec elles.
 * Une opposition au téléphone (`NumeroOppose`) ne ferme que l'appel et le SMS (ADR-V2-canaux) : elle ne compte pas ici.
 * Échec fermé : une lecture impossible vaut refus. Adresse d'origine introuvable en clair : jugée par son empreinte ; le doute restant (alias,
 * domaine) vaut refus tant qu'une personne connectée ne l'a pas levé expressément (`ServiceReponses::DOUTE_LEVE`), même réponse déjà reliée.
 *
 * @phpstan-import-type LigneReponse from ServiceReponses
 */
final class RefusDeRepondre
{
    public const ILLISIBLE = 'opposition_illisible';

    public const PHRASES = [
        'personne_opposee' => 'Cette personne est à l’écart des envois : on ne lui écrit plus. Votre réponse n’est pas partie.',
        'adresse_fermee' => 'L’adresse de cette personne est fermée : les messages n’y arrivent pas. Votre réponse n’est pas partie.',
        'organisation_ecartee' => 'L’organisation de cette personne est à ne pas démarcher. Votre réponse n’est pas partie.',
        'origine_introuvable' => 'Nous ne retrouvons plus l’adresse à laquelle nous avions écrit : impossible de vérifier qu’elle n’est pas à l’écart des envois. Votre réponse n’est pas partie. Si vous savez qui est cette personne, reliez cette réponse à la bonne fiche et confirmez, puis renvoyez-la.',
        self::ILLISIBLE => 'Nous n’avons pas pu vérifier si cette personne ou son organisation est à l’écart des envois. Par prudence, votre réponse n’est pas partie.',
    ];

    public function __construct(private readonly EffetsClassement $effets) {}

    /**
     * À appeler sous le contexte d'espace.
     *
     * @param  LigneReponse  $l
     * @param  \Closure(list<int>): list<string>  $adressesDesPersonnes  fiches => empreintes des adresses de leurs réponses
     * @return key-of<self::PHRASES>|null
     */
    public function motif(string $ws, object $l, \Closure $adressesDesPersonnes): ?string
    {
        try {
            return DB::transaction(fn (): ?string => $this->lire($ws, $l, $adressesDesPersonnes)); // point de reprise : une lecture en échec n'avorte rien d'autre
        } catch (\Throwable $e) {
            // Le message d'une erreur SQL porte les adresses lues : seule sa classe est notée.
            Log::error('envoi.repondre_opposition_illisible : réponse refusée par défaut.', ['workspace_id' => $ws, 'classe' => $e::class]);

            return self::ILLISIBLE;
        }
    }

    /**
     * @param  LigneReponse  $l
     * @param  \Closure(list<int>): list<string>  $adressesDesPersonnes
     * @return key-of<self::PHRASES>|null
     */
    private function lire(string $ws, object $l, \Closure $adressesDesPersonnes): ?string
    {
        $inscriptions = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('id', $this->effets->conversation($ws, $l))
            ->get(['contact_id', 'entreprise_id', 'empreinte_adresse', 'repli_generique']);
        // Corbeille comprise : une opposition y survit.
        $fiches = DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', array_filter([$l->contact_id, ...$inscriptions->pluck('contact_id')->all()]))
            ->get(['id', 'email', 'linkedin_url', 'company_id', 'first_name', 'last_name', 'deleted_at']);

        $adresses = []; // empreinte => adresse
        foreach ([Crypt::decryptString($l->expediteur_chiffre), ...$fiches->pluck('email')->filter()->all()] as $adresse) {
            $adresses[ListeSuppression::empreinte((string) $adresse)] = ['email' => (string) $adresse, 'siren' => null];
        }
        $doute = false;
        foreach (array_filter([$l->emp_dest, ...$inscriptions->pluck('empreinte_adresse')->all()]) as $empreinte) {
            $empreinte = trim((string) $empreinte);
            if (! isset($adresses[$empreinte])) {
                $clair = AdresseParEmpreinteCrm::trouver($ws, $empreinte);
                $adresses[$empreinte] = ['email' => $clair, 'siren' => null] + ($clair === null ? ['empreinte' => $empreinte] : []);
                $doute = $doute || $clair === null;
            }
        }

        $statut = app(StatutOpposition::class);
        $clairs = array_values(array_filter(array_column($adresses, 'email')));
        $profils = [...$fiches->pluck('linkedin_url')->all(), ...DB::table('contacts')->where('workspace_id', $ws)->whereIn('email', $clairs)
            ->whereNotNull('linkedin_url')->select(['linkedin_url', 'deleted_at'])->pluck('linkedin_url')->all()];
        if (self::uneOpposee($statut->pourLignes($ws, $adresses, sansRebondsDurs: true)) || self::profilOppose($ws, $statut, $profils) || $this->stopDeLaPersonne($ws, $l, $inscriptions, $fiches, $adressesDesPersonnes)) {
            return 'personne_opposee';
        }
        $sirens = self::sirens($ws, [...$inscriptions->pluck('entreprise_id')->all(), ...$fiches->pluck('company_id')->all()]);
        if (self::uneOpposee($statut->pourLignes($ws, array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], $sirens))) || NePasDemarcher::exclues($ws, $sirens) !== []) {
            return 'organisation_ecartee';
        }
        if (self::uneOpposee($statut->pourLignes($ws, $adresses))) {
            return 'adresse_fermee'; // seuls restent les rebonds et la syntaxe
        }

        return $doute && ! $l->doute_leve ? 'origine_introuvable' : null;
    }

    /**
     * Un lien illisible (page d'entreprise…) n'est la preuve d'aucun refus : `profilsOpposes` seul le compterait opposé.
     *
     * @param  array<int, mixed>  $liens
     */
    private static function profilOppose(string $ws, StatutOpposition $statut, array $liens): bool
    {
        $lisibles = array_values(array_filter($liens, static fn (mixed $l): bool => is_string($l) && LinkedinSlug::normalize($l) !== null));

        return in_array(true, $statut->profilsOpposes($ws, $lisibles), true);
    }

    /**
     * Un STOP reçu d'une autre adresse de la même personne.
     *
     * @param  LigneReponse  $l
     * @param  Collection<int, \stdClass>  $inscriptions
     * @param  Collection<int, \stdClass>  $fiches
     * @param  \Closure(list<int>): list<string>  $adressesDesPersonnes
     */
    private function stopDeLaPersonne(string $ws, object $l, Collection $inscriptions, Collection $fiches, \Closure $adressesDesPersonnes): bool
    {
        $nommees = $fiches->filter(static fn (object $f): bool => trim($f->first_name . $f->last_name) !== '')->pluck('id');
        $liees = $inscriptions->where('repli_generique', false)->pluck('contact_id')->push($l->contact_id)->filter();
        $personnes = array_values(array_map(intval(...), $nommees->intersect($liees)->all()));
        $lignes = array_map(static fn (string $e): array => ['email' => null, 'siren' => null, 'empreinte' => $e], $adressesDesPersonnes($personnes));

        return in_array('stop', array_merge([], ...array_column(app(StatutOpposition::class)->pourLignes($ws, $lignes), 'motifs')), true);
    }

    /**
     * @param  array<int, mixed>  $entreprises
     * @return list<string> SIREN de ces entreprises, de celles qui les ont absorbées, et de toutes celles que ces dernières ont absorbées
     */
    private static function sirens(string $ws, array $entreprises): array
    {
        $ids = array_values(array_unique(array_map(intval(...), array_filter($entreprises))));
        $toutes = array_values(array_unique([...$ids, ...array_values(FusionFiches::gardesDe($ws, $ids, $coupee))]));
        if ($coupee) {
            throw new \RuntimeException('Fusions trop en chaîne pour être toutes remontées.');
        }
        $sirens = DB::table('companies')->where('workspace_id', $ws)->whereIn('id', $toutes)->whereNotNull('siren')->select(['siren', 'deleted_at'])->pluck('siren')->all();
        foreach ($toutes as $id) {
            array_push($sirens, ...array_column(FusionFiches::ancresAbsorbees($ws, $id, $tronquee), 'siren'));
            if ($tronquee) {
                throw new \RuntimeException('Fusions trop nombreuses pour être toutes lues.');
            }
        }

        return array_values(array_unique(array_filter(array_map(static fn (mixed $s): string => trim((string) $s), $sirens))));
    }

    /** @param  array<int|string, array{opposee: bool, motifs: list<string>}>  $statuts */
    private static function uneOpposee(array $statuts): bool
    {
        return in_array(true, array_column($statuts, 'opposee'), true);
    }
}
