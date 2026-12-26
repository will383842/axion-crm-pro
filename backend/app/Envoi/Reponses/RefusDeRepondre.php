<?php

namespace App\Envoi\Reponses;

use App\Crm\Doublons\FusionFiches;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Desinscription\VerrouDuRefus;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Peut-on écrire à la personne de cette réponse ? LECTURE SEULE, avec les règles des campagnes (`StatutOpposition`, `NePasDemarcher`), sur :
 *  - ses adresses : celle qui a répondu, celle de la fiche (geste « fiche », inscription, ou à défaut l'adresse à qui on avait écrit), celle à qui on avait écrit ;
 *  - un STOP reçu d'une AUTRE adresse, si sa réponse est liée à la même fiche de personne ou à son homonyme d'une fusion (même règle que l'écran ; le registre, lui, n'oppose
 *    que des adresses). Une fiche sans nom, ou l'adresse générale d'une entreprise, n'est pas une personne ;
 *  - le profil LinkedIn de ces fiches, de leurs homonymes, et de toute fiche qui porte une de ces adresses : opposé, il ferme la personne partout ;
 *  - ses organisations : celles des fiches et des inscriptions, avec toutes les fiches fusionnées avec elles.
 * Une opposition au téléphone (`NumeroOppose`) ne ferme que l'appel et le SMS (ADR-V2-canaux) : elle ne compte pas ici.
 * Échec fermé : une lecture impossible vaut refus. Adresse d'origine introuvable en clair : jugée par son empreinte ; le doute restant (alias,
 * domaine) vaut refus tant qu'une personne connectée ne l'a pas levé expressément (`ServiceReponses::DOUTE_LEVE`), même réponse déjà reliée.
 *
 * @phpstan-import-type LigneReponse from ServiceReponses
 *
 * @phpstan-type Qui array{adresses: array<int|string, array{email: ?string, siren: null, empreinte?: string}>, proches: list<array{email: string, siren: null}>, autres: list<string>, profils: list<string>, sirens: list<string>, doute: bool}
 */
final class RefusDeRepondre
{
    public const ILLISIBLE = 'opposition_illisible';

    /** Lectures de la liste (adresses, profils, SIREN) à verrouiller : elle a pu changer pendant qu'on prenait les verrous. */
    public const LECTURES = 4;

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
     * @param  \Closure(): list<LigneReponse>  $maillons  les réponses reçues avant celle-ci dans la conversation : un refus qui en ferme une ferme celle-ci
     * @param  bool  $verrouiller  pour réserver un départ : prend, jusqu'à la fin de la transaction, les verrous de tous ces refus ({@see VerrouDuRefus})
     * @return key-of<self::PHRASES>|null
     */
    public function motif(string $ws, object $l, \Closure $adressesDesPersonnes, \Closure $maillons, bool $verrouiller = false): ?string
    {
        try {
            return DB::transaction(fn (): ?string => $this->lire($ws, [$l, ...$maillons()], $adressesDesPersonnes, $verrouiller)); // point de reprise : une lecture en échec n'avorte rien d'autre
        } catch (\Throwable $e) {
            // Le message d'une erreur SQL porte les adresses lues : seule sa classe est notée.
            Log::error('envoi.repondre_opposition_illisible : réponse refusée par défaut.', ['workspace_id' => $ws, 'classe' => $e::class]);

            return self::ILLISIBLE;
        }
    }

    /**
     * @param  non-empty-list<LigneReponse>  $lignes  la réponse, puis celles qui l'ont précédée
     * @param  \Closure(list<int>): list<string>  $adressesDesPersonnes
     * @return key-of<self::PHRASES>|null
     */
    private function lire(string $ws, array $lignes, \Closure $adressesDesPersonnes, bool $verrouiller): ?string
    {
        $qui = $this->toutes($ws, $lignes, $adressesDesPersonnes);
        // Les verrous d'abord, les registres ensuite. La liste est relue sous ses verrous, jusqu'à ne plus changer.
        for ($pris = [], $lectures = 1; $verrouiller && ($manquants = array_diff(self::cles($ws, $qui), $pris)) !== []; $lectures++) {
            if ($lectures >= self::LECTURES) {
                throw new \RuntimeException('Les adresses de cette personne changent sans cesse.');
            }
            foreach ($manquants as $cle) {
                VerrouDuRefus::essayer($cle) || throw new \RuntimeException('Un refus de cette personne est en train de s’écrire.');
            }
            $pris = [...$pris, ...$manquants];
            $qui = $this->toutes($ws, $lignes, $adressesDesPersonnes);
        }

        $statut = app(StatutOpposition::class);
        $adresses = $qui['adresses'];
        if (self::uneOpposee($statut->pourLignes($ws, [...array_values($adresses), ...$qui['proches']], sansRebondsDurs: true)) || in_array(true, $statut->profilsOpposes($ws, $qui['profils']), true) || self::unStop($ws, $qui['autres'])) {
            return 'personne_opposee';
        }
        if (self::uneOpposee($statut->pourLignes($ws, array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], $qui['sirens']))) || NePasDemarcher::exclues($ws, $qui['sirens']) !== []) {
            return 'organisation_ecartee';
        }
        if (self::uneOpposee($statut->pourLignes($ws, $adresses))) {
            return 'adresse_fermee'; // seuls restent les rebonds et la syntaxe
        }

        return $qui['doute'] && ! $lignes[0]->doute_leve ? 'origine_introuvable' : null;
    }

    /**
     * Tout ce dont un refus fermerait cette réponse : chaque réponse de la conversation, avec les mêmes règles. Lu par LOT : le nombre de requêtes ne dépend
     * pas de leur nombre. Aucun registre d'opposition n'est lu ici. Le doute levé sur l'une d'elles ne vaut que pour elle.
     *
     * @param  non-empty-list<LigneReponse>  $lignes
     * @param  \Closure(list<int>): list<string>  $adressesDesPersonnes
     * @return Qui
     */
    private function toutes(string $ws, array $lignes, \Closure $adressesDesPersonnes): array
    {
        $conversations = $this->effets->inscriptionsParLot($ws, $lignes);
        $inscriptions = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('id', array_values(array_unique(array_merge(...array_values($conversations)))))
            ->get(['id', 'contact_id', 'entreprise_id', 'empreinte_adresse', 'repli_generique'])->keyBy('id');
        $siennes = $liees = $orphelines = []; // par réponse
        foreach ($lignes as $n => $l) {
            $siennes[$n] = $inscriptions->only($conversations[(int) $l->id]);
            $liees[$n] = array_values(array_map(intval(...), array_filter([$l->contact_id, ...$siennes[$n]->pluck('contact_id')->all()])));
            // Adresse d'origine sans inscription : aucune ne dit de qui elle est. Les fiches qui la portent comptent alors comme liées (entreprise, alias, autres réponses).
            $origine = trim((string) $l->emp_dest);
            $orphelines[$n] = $origine === '' || $siennes[$n]->contains(static fn (object $i): bool => trim((string) $i->empreinte_adresse) === $origine) ? null : $origine;
        }
        $porteuses = AdresseParEmpreinteCrm::fichesLot($ws, array_values(array_unique(array_filter($orphelines))));
        $porteuses = array_map(static fn (?string $origine, array $l): array => array_values(array_diff($porteuses[(string) $origine] ?? [], $l)), $orphelines, $liees);
        // Corbeille comprise : une opposition y survit.
        $fiches = DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', array_values(array_unique(array_merge(...$liees, ...$porteuses))))
            ->get(['id', 'email', 'linkedin_url', 'company_id', 'first_name', 'last_name', 'deleted_at'])->keyBy('id');

        $adresses = $aTrouver = []; // par réponse : empreinte => adresse ; empreintes sans adresse en clair
        foreach ($lignes as $n => $l) {
            foreach ([Crypt::decryptString($l->expediteur_chiffre), ...$fiches->only($liees[$n])->pluck('email')->filter()->all()] as $adresse) {
                $adresses[$n][ListeSuppression::empreinte((string) $adresse)] = ['email' => (string) $adresse, 'siren' => null];
            }
            $aTrouver[$n] = array_values(array_diff(array_unique(array_map(static fn (mixed $e): string => trim((string) $e), array_filter([$l->emp_dest, ...$siennes[$n]->pluck('empreinte_adresse')->all()]))), array_keys($adresses[$n])));
        }
        $introuvables = array_values(array_unique(array_merge(...$aTrouver)));
        $vivantes = AdresseParEmpreinteCrm::trouverLot($ws, $introuvables);
        // La corbeille sert à refuser, jamais à lever le doute.
        $clairs = $vivantes + AdresseParEmpreinteCrm::trouverEnCorbeilleLot($ws, array_values(array_diff($introuvables, array_keys($vivantes))));

        $toutes = $personnes = $boites = [];
        $doute = false;
        foreach ($lignes as $n => $l) {
            foreach ($aTrouver[$n] as $empreinte) {
                $clair = $clairs[$empreinte] ?? null;
                $adresses[$n][$empreinte] = ['email' => $clair, 'siren' => null] + ($clair === null ? ['empreinte' => $empreinte] : []);
                $doute = $doute || (! isset($vivantes[$empreinte]) && ($n === 0 || ! $l->doute_leve));
            }
            $toutes += $adresses[$n];
            $celles = $fiches->only([...$liees[$n], ...$porteuses[$n]]);
            array_push($personnes, ...self::personnes($l, $siennes[$n], $celles, $porteuses[$n]));
            // L'alias d'une adresse n'est cherché que dans les entreprises de SA réponse.
            foreach (array_unique(array_merge(...array_map(FormesAdresse::sansAlias(...), array_values(array_filter(array_column($adresses[$n], 'email')))))) as $forme) {
                foreach ($celles->pluck('company_id')->filter()->all() as $entreprise) {
                    $boites["{$entreprise}|{$forme}"] = [(int) $entreprise, (string) $forme];
                }
            }
        }

        $personnes = self::avecHomonymes($ws, array_values(array_unique($personnes)));
        $autres = $adressesDesPersonnes($personnes);
        $proches = self::adressesProches($ws, $personnes, array_values($boites));
        $profils = [...$fiches->pluck('linkedin_url')->all(), ...DB::table('contacts')->where('workspace_id', $ws)
            ->where(static fn (Builder $q) => $q->whereIn('email', array_values(array_filter(array_column($toutes, 'email'))))->orWhereIn('id', $personnes)) // `$personnes` : l'homonyme compte aussi
            ->whereNotNull('linkedin_url')->select(['linkedin_url', 'deleted_at'])->pluck('linkedin_url')->all()];
        // Un lien illisible (page d'entreprise…) n'est la preuve d'aucun refus : `profilsOpposes` seul le compterait opposé.
        $profils = array_values(array_unique(array_filter($profils, static fn (mixed $p): bool => is_string($p) && LinkedinSlug::normalize($p) !== null)));
        $sirens = self::sirens($ws, [...$inscriptions->pluck('entreprise_id')->all(), ...$fiches->pluck('company_id')->all()]);

        return ['adresses' => $toutes, 'proches' => $proches, 'autres' => $autres, 'profils' => $profils, 'sirens' => $sirens, 'doute' => $doute];
    }

    /**
     * Les verrous des refus qui fermeraient cette réponse.
     *
     * @param  Qui  $qui
     * @return list<string>
     */
    private static function cles(string $ws, array $qui): array
    {
        $clairs = array_filter(array_column([...array_values($qui['adresses']), ...$qui['proches']], 'email'));
        $formes = array_map(ListeSuppression::empreinte(...), array_merge([], ...array_map(FormesAdresse::variantes(...), array_values($clairs))));

        return array_values(array_unique([
            ...array_map(static fn (int|string $e): string => VerrouDuRefus::adresse($ws, (string) $e), [...array_keys($qui['adresses']), ...$qui['autres'], ...$formes]),
            ...array_map(static fn (string $p): string => VerrouDuRefus::profil($ws, RegistreOppositionLinkedin::empreinte((string) LinkedinSlug::normalize($p))), $qui['profils']),
            ...array_map(VerrouDuRefus::siren(...), $qui['sirens']),
        ]));
    }

    /**
     * Un STOP reçu d'une autre adresse de la même personne.
     *
     * @param  list<string>  $empreintes
     */
    private static function unStop(string $ws, array $empreintes): bool
    {
        $lignes = array_map(static fn (string $e): array => ['email' => null, 'siren' => null, 'empreinte' => $e], $empreintes);

        return in_array('stop', array_merge([], ...array_column(app(StatutOpposition::class)->pourLignes($ws, $lignes), 'motifs')), true);
    }

    /**
     * @param  LigneReponse  $l
     * @param  Collection<int, \stdClass>  $inscriptions
     * @param  Collection<int, \stdClass>  $fiches
     * @param  list<int>  $porteuses  fiches qui portent l'adresse d'origine
     * @return list<int> les fiches de personne (nommées) liées à cette réponse, hors adresse générale
     */
    private static function personnes(object $l, Collection $inscriptions, Collection $fiches, array $porteuses): array
    {
        $nommees = $fiches->filter(static fn (object $f): bool => trim($f->first_name . $f->last_name) !== '')->pluck('id');
        $liees = $inscriptions->where('repli_generique', false)->pluck('contact_id')->push($l->contact_id, ...$porteuses)->filter();

        return array_values(array_map(intval(...), $nommees->intersect($liees)->all()));
    }

    /**
     * Avec leurs homonymes reconnus par une fusion, de proche en proche, même annulée depuis (règle de `ValeurOpposee`) : dans le doute, on n'écrit pas.
     *
     * @param  list<int>  $personnes
     * @return list<int>
     */
    private static function avecHomonymes(string $ws, array $personnes): array
    {
        for ($aLire = $personnes; $aLire !== []; $personnes = [...$personnes, ...$aLire]) {
            $liens = DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', $aLire)->selectRaw("metadata ->> '" . FusionFiches::CLE_HOMONYMES . "' AS liens, deleted_at")->pluck('liens');
            $aLire = array_values(array_diff(array_unique(array_merge([], ...$liens->map(static fn (mixed $j): array => array_map(intval(...), (array) json_decode((string) $j, true))))), $personnes));
        }

        return $personnes;
    }

    /**
     * Les adresses des fiches de ces personnes, et celles des entreprises de la même réponse qui arrivent dans la même boîte (`nom+x@` pour `nom@`) : le registre ne garde
     * que des empreintes, une opposition sur l'alias ne s'y retrouve pas depuis `nom@`. Ailleurs qu'en ces entreprises, un alias reste inconnu. Corbeille comprise.
     *
     * @param  list<int>  $personnes
     * @param  list<array{0: int, 1: string}>  $boites  entreprise, et adresse sans alias à y chercher
     * @return list<array{email: string, siren: null}>
     */
    private static function adressesProches(string $ws, array $personnes, array $boites): array
    {
        $lues = DB::table('contacts')->where('workspace_id', $ws)->whereNotNull('email')->where(static fn (Builder $q) => $q->whereIn('id', $personnes)
            ->when($boites !== [], static fn (Builder $q) => $q->orWhere(static fn (Builder $q) => $q->whereIn('company_id', array_values(array_unique(array_column($boites, 0))))
                ->whereRaw('(company_id, ' . FormesAdresse::sansAliasSql('email') . ') IN (VALUES ' . implode(', ', array_fill(0, count($boites), '(?::bigint, ?::text)')) . ')', array_merge(...$boites)))))
            ->select(['email', 'deleted_at'])->pluck('email')->all();

        return array_map(static fn (mixed $e): array => ['email' => (string) $e, 'siren' => null], array_values($lues));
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
        $gardees = DB::table('fusions_fiches')->where('workspace_id', $ws)->whereIn('garde_id', $toutes)->whereNull('annulee_at')->distinct()->pluck('garde_id'); // les autres n'ont rien absorbé
        foreach ($gardees as $id) {
            array_push($sirens, ...array_column(FusionFiches::ancresAbsorbees($ws, (int) $id, $tronquee), 'siren'));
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
