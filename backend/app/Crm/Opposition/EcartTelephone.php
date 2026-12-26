<?php

namespace App\Crm\Opposition;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Console\ConsoleAccess;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * V4-15 — la marque « cette personne refuse les appels et les SMS », posée sur ses fiches contact (`metadata.telephone_ecarte_le`).
 *
 * Le registre d'opposition ne connaît que des numéros : un numéro tronqué, illisible ou remplacé ensuite y perdrait le refus. La
 * marque suit la fiche. Posée une fois, date gardée, jamais retirée. Corbeille comprise. Filtre d'espace EXPLICITE.
 *
 * Un numéro partagé (standard) ne désigne personne : le refus de l'un ne marque jamais ses collègues ({@see self::marquerPorteurs()}).
 */
final class EcartTelephone
{
    use DetectsConcurrencyErrors;

    private const MARQUEE = "metadata ->> 'telephone_ecarte_le' IS NOT NULL";

    /** L'expression EXACTE de l'index des chiffres. */
    private const AU_NUMERO = "regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])";

    /** Les écritures françaises courantes, déjà trouvées par l'index : écartées d'abord, la lecture des champs irréguliers est bien plus courte. */
    private const SIMPLE = "'^(0|[+]33 ?)[1-9]( ?[0-9]{2}){4}$'";

    /** Marque toutes les fiches de la personne. Rend le nombre de fiches nouvellement marquées. */
    public static function marquerPersonne(string $workspaceId, string $personKey): int
    {
        return self::marquer($workspaceId, 'person_key = ?', [$personKey]);
    }

    /** Marque une seule fiche. Rend vrai si la marque est née. */
    public static function marquerFiche(string $workspaceId, int $contactId): bool
    {
        return self::marquer($workspaceId, 'id = ?', [$contactId]) > 0;
    }

    /**
     * Cette fiche, ou une fiche de l'une de ces personnes, est-elle marquée ? Une seule requête.
     *
     * @param  list<string|null>  $personKeys
     * @param  list<string|null>  $telephones  les numéros de la fiche : une fiche marquée au même numéro et au même nom est aussi la sienne
     */
    public static function marquee(string $workspaceId, int $contactId, array $personKeys = [], array $telephones = []): bool
    {
        // Une recherche par index chacune : un OR entre elles lirait tout l'espace.
        $requetes = ['(SELECT TRUE AS sure, ' . PersonneDuRefus::COLONNES . ' FROM contacts WHERE workspace_id = ? AND id = ? AND ' . self::MARQUEE . ')'];
        $valeurs = [$workspaceId, $contactId];
        foreach (array_unique(array_filter($personKeys, static fn (?string $c): bool => $c !== null && trim($c) !== '')) as $cle) {
            $requetes[] = '(SELECT TRUE AS sure, ' . PersonneDuRefus::COLONNES . ' FROM contacts WHERE workspace_id = ? AND person_key = ? AND ' . self::MARQUEE . ' LIMIT 1)';
            array_push($valeurs, $workspaceId, $cle);
        }
        $chiffres = array_merge([], ...array_map(static fn (?string $t): array => self::chiffres((string) $t), $telephones));
        if ($chiffres !== []) {
            $requetes[] = '(SELECT FALSE AS sure, ' . PersonneDuRefus::COLONNES . ' FROM contacts WHERE workspace_id = ? AND (id = ? OR ' . self::AU_NUMERO . ' AND ' . self::MARQUEE . '))';
            array_push($valeurs, $workspaceId, $contactId, '{' . implode(',', array_unique($chiffres)) . '}');
        }
        $fiches = DB::select(implode(' UNION ALL ', $requetes), $valeurs);
        if (array_filter($fiches, static fn (stdClass $f): bool => (bool) $f->sure) !== []) {
            return true;
        }
        [$elle, $voisines] = [[], []];
        foreach ($fiches as $f) {
            (int) $f->id === $contactId ? $elle[] = $f : $voisines[] = $f;
        }

        return $elle !== [] && count(PersonneDuRefus::deLaFiche($elle[0])->reconnaitre($voisines)) < count($voisines);
    }

    /**
     * Parmi ces fiches, celles dont la personne a refusé AU MÊME NUMÉRO sous une autre ligne : une fiche marquée au même nom, ou un prospect
     * apporteur, une ligne `personnes` ou `journalists` opposés. C’est ce qui ferme une fiche collectée APRÈS le refus, sans adresse ni clé,
     * sur un standard qu’on n’oppose pas.
     *
     * @param  array<int, list<string>>  $numeros  par fiche
     * @param  list<string>  $fermes  champs déjà opposés dans une liste
     * @param  OppositionsTelephone|null  $lues  oppositions déjà lues, pour qui juge des milliers de fiches
     * @return array{personnes: array<int, true>, numeros: list<string>, portes: list<string>} les fiches de qui a refusé ; les champs demandés
     *                                                                                         qu'une ligne opposée porte sans qu'on sache qui c'est
     *                                                                                         (sans nom) : seul le numéro est fermé ; et tous ceux
     *                                                                                         que porte qui a refusé, nommé ou non (exports)
     */
    public static function refusAuMemeNumero(string $workspaceId, array $numeros, array $fermes = [], ?OppositionsTelephone $lues = null): array
    {
        $parChiffres = $champsDe = []; // écriture → fiches demandées, champs demandés
        foreach ($numeros as $id => $champs) {
            foreach ($champs as $champ) {
                foreach (self::chiffres($champ) as $c) {
                    $parChiffres[$c][$id] = true;
                    $champsDe[$c][$champ] = true;
                }
            }
        }
        if ($parChiffres === []) {
            return ['personnes' => [], 'numeros' => [], 'portes' => []];
        }
        $chiffres = array_map('strval', array_keys($parChiffres));
        $elles = null; // lues au premier refus trouvé : presque toujours, il n'y en a aucun
        $refus = $sansNom = $portes = [];
        $juger = static function (PersonneDuRefus $p, string $champ, bool $doute = false) use (&$refus, &$sansNom, &$portes, &$elles, $parChiffres, $champsDe, $numeros, $workspaceId): void {
            $elles ??= array_column(PersonneDuRefus::lire($workspaceId, 'id = ANY(?::bigint[])', ['{' . implode(',', array_keys($numeros)) . '}']), null, 'id');
            $c = (string) preg_replace('/[^0-9]/', '', $champ);
            $portes += $champsDe[$c] ?? [];
            foreach ($doute ? [] : array_keys($parChiffres[$c] ?? []) as $id) {
                if (isset($elles[$id]) && $p->estSienne($elles[$id])) {
                    $refus[$id] = true;
                }
            }
            if ($doute || ! $p->nommee()) {
                $sansNom += $champsDe[$c] ?? [];
            }
        };
        self::refusants($workspaceId, $chiffres, $fermes, $juger, $lues);

        return ['personnes' => $refus, 'numeros' => array_map('strval', array_keys($sansNom)), 'portes' => array_map('strval', array_keys($portes))];
    }

    /**
     * MC-09 — un numéro qu'une personne n'a PLUS : le refus noté à ce numéro est-il celui d'un collègue, et de lui seul ? Il ferme alors le numéro, pas
     * la personne. Faux dès que son propre nom y a refusé aussi, qu'un refus y est sans nom ou d'une adresse inconnue, ou que rien ne dit qui a refusé : au
     * doute, elle est fermée.
     *
     * @param  OppositionsTelephone|null  $lues  oppositions déjà lues, pour qui juge un lot de personnes
     */
    public static function refusDUnAutre(string $workspaceId, string $numero, PersonneDuRefus $personne, ?OppositionsTelephone $lues = null): bool
    {
        $chiffres = self::chiffres($numero);
        $autre = $doute = false;
        $adresses = [];
        if ($chiffres !== [] && $personne->nommee()) {
            self::refusants($workspaceId, $chiffres, [], static function (PersonneDuRefus $p, string $champ, bool $incertain = false) use ($personne, &$autre, &$doute, &$adresses): void {
                $noms = $p->noms();
                $sien = array_filter($noms, static fn (string $n): bool => ! $personne->autreNom($n)) !== [] || array_intersect($p->empreintes(), $personne->empreintes()) !== [];
                $doute = $doute || $incertain || $noms === [] || $sien;
                $autre = true;
                array_push($adresses, ...$p->empreintes());
            }, $lues);
        }
        if (! $autre || $doute) {
            return false;
        }
        $opposees = DB::table('opt_out')->whereNotNull('email_hash')->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])", ['{' . implode(',', $chiffres) . '}'])->pluck('email_hash')->all();

        return array_diff($opposees, $adresses) === [];
    }

    /**
     * Qui a refusé à ces numéros, d'après toutes les tables : fiches marquées, prospects, lignes `personnes` et `journalists` opposées.
     *
     * @param  list<string>  $chiffres
     * @param  list<string>  $fermes
     * @param  Closure(PersonneDuRefus, string, bool=): void  $juger  la personne, le champ qui porte le numéro, et si un doute reste sur elle
     * @param  OppositionsTelephone|null  $lues  oppositions déjà lues, pour qui juge des milliers de fiches
     */
    private static function refusants(string $workspaceId, array $chiffres, array $fermes, Closure $juger, ?OppositionsTelephone $lues = null): void
    {
        $parChiffres = array_fill_keys($chiffres, true);
        DB::select("SELECT set_config('jit', 'off', true)"); // pour cette transaction : compiler coûte ici 200 ms, pour 1 ms de lecture
        // Une recherche par index et par numéro (`OFFSET 0` l'impose) : en une seule liste de plusieurs centaines d'écritures, Postgres lirait toute la table.
        foreach ($lues !== null ? array_merge([], ...array_values(array_intersect_key($lues->marquees, $parChiffres))) : DB::select('SELECT c.* FROM unnest(?::text[]) AS n CROSS JOIN LATERAL (SELECT ' . PersonneDuRefus::COLONNES . " FROM contacts WHERE workspace_id = ? AND regexp_replace(phone, '[^0-9]', '', 'g') = n
            AND COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL OFFSET 0) AS c", ['{' . implode(',', $chiffres) . '}', $workspaceId]) as $f) {
            $juger(PersonneDuRefus::deLaFiche($f), (string) $f->phone);
        }
        $deProspects = array_map(static fn (string $c): string => '+' . $c, $chiffres);
        if ($lues !== null) {
            $deProspects = array_values(array_filter($deProspects, static fn (string $n): bool => isset($lues->connus[$n])));
        }
        $prospects = $deProspects === [] ? [] : DB::table('commerciaux_collectes')->where('workspace_id', $workspaceId)->whereIn('telephone', $deProspects)->pluck('telephone', 'id')->all();
        foreach ($prospects === [] ? [] : OppositionParCanal::personnes($workspaceId, array_map('strval', array_keys($prospects))) as $id => $personne) {
            if (array_intersect(['appel', 'sms'], $personne['canaux']) !== []) {
                $juger(PersonneDuRefus::prospect($workspaceId, $personne['fiches'], $personne['emails']), (string) $prospects[$id]);
            }
        }

        foreach ($lues !== null && array_intersect_key($lues->ailleurs, $parChiffres) === [] ? [] : PersonneDuRefus::opposeesAilleurs($workspaceId, $chiffres, array_merge([], ...array_map(self::chiffres(...), $fermes))) as $l) {
            $juger(PersonneDuRefus::deLaLigne($l), (string) $l->phone, (bool) $l->doute);
        }
    }

    /**
     * Toutes les fiches marquées de l'espace, par chiffres de leur numéro : UNE lecture pour tout un export. Sous le rôle applicatif, le
     * cloisonnement interdit l'index des chiffres (`regexp_replace` n'est pas « leakproof ») : la recherche par numéro relit la table à chaque fois.
     *
     * @return array<int|string, list<stdClass>>
     */
    public static function marquees(string $workspaceId): array
    {
        $parNumero = [];
        foreach (PersonneDuRefus::lire($workspaceId, "phone IS NOT NULL AND COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL", []) as $f) {
            $parNumero[(string) preg_replace('/[^0-9]/', '', (string) $f->phone)][] = $f;
        }

        return $parNumero;
    }

    /**
     * Une personne qui refuse d'être appelée le reste après une correction, à la main ou par une ingestion : son nouveau numéro entre au
     * registre, et une fiche qui change de personne emporte la marque. À appeler APRÈS l'écriture, dans la même transaction : une
     * opposition arrivée entre-temps est alors vue. Aucune requête si ni le numéro ni la personne ne changent.
     *
     * @param  stdClass  $avant  la fiche lue avant l'écriture (`phone`, `person_key`)
     * @param  array<string, mixed>  $maj  les colonnes écrites
     */
    public static function suivreCorrection(string $workspaceId, int $contactId, stdClass $avant, array $maj, string $auteur): void
    {
        $apres = $maj + (array) $avant;
        $numeroChange = $apres['phone'] !== $avant->phone;
        if ((! $numeroChange && $apres['person_key'] === $avant->person_key)
            || ! self::marquee($workspaceId, $contactId, [$avant->person_key, $apres['person_key']], [$avant->phone, $apres['phone']])) {
            return;
        }
        $nee = self::marquerFiche($workspaceId, $contactId);
        if (($nee || $numeroChange) && is_string($apres['phone']) && trim($apres['phone']) !== '') {
            self::inscrire($workspaceId, [$apres['phone']], $auteur);
        }
        if ($nee || $numeroChange) { // un doublon a pu la rejoindre à ce numéro
            self::marquerPorteurs([], $workspaceId, PersonneDuRefus::parFiche($contactId));
        }
    }

    /** Comme {@see self::suivreCorrection()}, pour une fiche qui vient de naître : la personne peut avoir refusé sur une autre fiche. */
    public static function suivreCreation(string $workspaceId, int $contactId, ?string $personKey, ?string $telephone, string $auteur): void
    {
        if ($personKey === null) {
            return;
        }
        self::suivreCorrection($workspaceId, $contactId, (object) ['phone' => null, 'person_key' => null], ['phone' => $telephone, 'person_key' => $personKey], $auteur);
    }

    /**
     * Ferme TOUTES les fiches de la personne qui refuse, dans un espace ou, pour une opposition globale, dans tous ; jamais celles d'une autre.
     *
     * - `$personne` connue : ses fiches sont marquées, même sans numéro. Elle n'a pas de fiche contact : PERSONNE n'est marqué, même si un seul
     *   contact porte son numéro (c'est peut-être sa collègue) ; ses numéros entrent alors au registre de l'espace où on la connaît.
     * - Le numéro seul : la marque n'est posée que si une seule personne le porte, toutes tables comprises, et qu'il n'est le standard d'aucune
     *   entreprise.
     * - Une adresse que plusieurs personnes partagent ne dit pas qui refuse : le numéro donné tranche s'il n'est qu'à une personne ; sinon
     *   PERSONNE n'est marqué, et les numéros connus à cette adresse entrent au registre.
     * - Ses AUTRES numéros, trouvés sur ses fiches, entrent au registre de l'espace s'ils ne sont qu'à elle.
     *
     * L'opposition est déjà inscrite : un échec est journalisé sans aucune coordonnée, sauf une erreur de concurrence, qui est relancée. Elle
     * a annulé toute la transaction de l'appelant : la taire perdrait l'opposition elle-même.
     *
     * @param  list<string>  $numeros  tels qu'inscrits
     * @param  bool  $aInscrire  faux : l'appelant n'inscrit volontairement pas `$numeros` au registre
     * @param  ?string  $videe  l'espace d'une transmission qu'on va vider ({@see TransmissionsDuDemandeur::avantDeVider()}) : rien ne repassera, toute erreur est relancée
     * @return array<string, bool> avec `$videe`, ceux de `$numeros` que rien d'autre ne dit à elle dans cet espace, donc pas inscrits ici : vrai s'il n'est qu'à elle, partout
     */
    public static function marquerPorteurs(array $numeros, ?string $workspaceId = null, ?PersonneDuRefus $personne = null, bool $aInscrire = true, ?string $videe = null): array
    {
        $personne = $personne?->connue() === true ? $personne : null;
        if ($numeros === [] && $personne === null) {
            return [];
        }
        try {
            $espaces = $workspaceId === null ? EffacementCoordonneesFiches::espaces() : [$workspaceId];
            sort($espaces); // même ordre pour tous : deux oppositions simultanées ne se bloquent pas l'une l'autre
            $numeros = array_values(array_unique(array_merge([], ...array_map(PersonneDuRefus::numerosDe(...), $numeros))));
            [$personnes, $porteurs] = LecturesDuReleve::pendant(static function () use ($espaces, $numeros, $personne): array { // tout lire, puis écrire
                $porteurs = array_fill_keys($espaces, []);
                $personnes = $personne === null ? self::seules($espaces, $numeros, $porteurs) : [$personne];
                foreach ($personnes as $p) {
                    self::reunir($espaces, $numeros, $p, $porteurs);
                }
                if ($personne?->ambigue() === true && ($seule = self::seuleParmi($espaces, $numeros)) !== null) {
                    $personnes = [$seule];
                    self::reunir($espaces, $numeros, $seule, $porteurs);
                }

                return [$personnes, $porteurs];
            });
            $ids = array_merge([], ...array_map(static fn (PersonneDuRefus $p): array => $p->ids(), $personnes));
            $cles = array_merge([], ...array_map(static fn (PersonneDuRefus $p): array => $p->cles(), $personnes));
            $places = $cles === [] ? 'NULL' : implode(', ', array_fill(0, count($cles), '?'));
            $presse = self::opposesDe($personnes, $numeros);
            // Un seul passage par espace : l'ordre des verrous. Le vivier n'a pas de fiche à elle, mais la console peut y avoir créé une fiche presse.
            $vivier = $presse === [] || $workspaceId !== null ? [] : array_filter([ConsoleAccess::vivierWorkspaceId()]);
            foreach ($ids === [] && $cles === [] && $presse === [] ? [] : [...$espaces, ...$vivier] as $espace) {
                self::dans($espace, static function () use ($espace, $vivier, $places, $ids, $cles, $personnes, $presse): void {
                    if (($ids !== [] || $cles !== []) && ! in_array($espace, $vivier, true)) {
                        self::marquer($espace, "(id = ANY(?::bigint[]) OR person_key IN ({$places}))", ['{' . implode(',', $ids) . '}', ...$cles]);
                    }
                    foreach ($presse as $i => $opposes) {
                        LienJournalisteContact::marquerFichesDe($espace, $personnes[$i], $opposes);
                    }
                });
            }
            foreach ($espaces as $espace) {
                $connues = array_values(array_filter($personnes, static fn (PersonneDuRefus $p): bool => [...$p->numeros($espace), ...$p->douteux($espace)] !== [])); // sans numéro ici, rien à fermer
                $aFermer = array_merge([], ...array_map(static fn (PersonneDuRefus $p): array => self::dans($espace, static fn (): array => self::aFermer($espace, $p, $porteurs[$espace], $aInscrire ? [] : $numeros)), $connues));
                sort($aFermer);
                $aFermer === [] || self::dans($espace, static fn () => self::inscrire($espace, $aFermer, 'refus_personne'));
            }
            if ($videe === null || $personne === null) {
                return [];
            }
            $seuls = [];
            foreach (array_diff($numeros, $personne->numeros($videe)) as $n) {
                $seuls[$n] = array_filter($espaces, static fn (string $e): bool => ! self::dans($e, static fn (): bool => self::seulementAElle($e, $n, $personne, $porteurs[$e]))) === [];
            }

            return $seuls;
        } catch (Throwable $e) {
            $interblocage = self::interblocage($e);
            if ($interblocage !== null || $videe !== null) {
                throw $interblocage ?? $e;
            }
            JournalTelephone::erreur('opposition.telephone: marque non posée sur les fiches', ['workspace_id' => $workspaceId], $e);

            return [];
        }
    }

    /**
     * L'erreur de concurrence cachée derrière ce qui l'a suivie (l'espace qu'on n'a pas pu rendre) : c'est elle que `DB::transaction()` sait rejouer.
     */
    public static function interblocage(Throwable $e): ?Throwable
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ((new self)->causedByConcurrencyError($cause)) {
                return $cause;
            }
        }

        return null;
    }

    /**
     * La même personne, avec toutes ses fiches et ses numéros : ce que {@see self::marquerPorteurs()} rassemble, en LECTURE SEULE.
     *
     * @param  list<string>  $numeros  numéros qu'on lui connaît déjà
     */
    public static function personneEntiere(PersonneDuRefus $personne, array $numeros = [], ?string $workspaceId = null): PersonneDuRefus
    {
        $espaces = $workspaceId === null ? EffacementCoordonneesFiches::espaces() : [$workspaceId];
        $porteurs = array_fill_keys($espaces, []);
        self::reunir($espaces, array_values(array_unique(array_merge([], ...array_map(PersonneDuRefus::numerosDe(...), $numeros)))), $personne, $porteurs);

        return $personne;
    }

    /**
     * Parmi ces numéros, ceux qui ne désignent pas une personne : portés par plusieurs, ou standard d'une entreprise de l'espace. Un champ
     * qui porte plusieurs numéros n'est jamais rendu : on ne sait pas lequel est refusé.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public static function partages(string $workspaceId, array $numeros): array
    {
        $porteurs = $numeros === [] ? [] : self::porteurs($workspaceId, $numeros);

        return array_values(array_filter($numeros, static fn (string $n): bool => count(NumerosDuChamp::separes($n)) === 1 && self::seulePersonne([$workspaceId], $n, $porteurs[$n] ?? []) === null));
    }

    /**
     * Avant d'inscrire des numéros donnés seuls : combien de fiches les portent, corbeille comprise, et si l'inscription fermera un numéro sans
     * marquer ses porteurs (même règle que {@see self::marquerPorteurs()}) ; puis combien d'AUTRES numéros elle fermera. Lecture seule, sans aucun nom.
     *
     * @param  list<string>  $numeros
     * @return array{fiches: int, partage: bool, entreprise: bool, autres_numeros: int, autres_partages: int}
     */
    public static function apercu(string $workspaceId, array $numeros): array
    {
        $porteurs = self::porteurs($workspaceId, $numeros);
        $contacts = $entreprises = $ailleurs = [];
        $partage = false;
        foreach ($numeros as $n) {
            $siens = [];
            foreach ($porteurs[$n] as $f) {
                $siens[(int) $f->id] = true;
            }
            $dEntreprises = array_fill_keys(EffacementCoordonneesFiches::entreprisesAuNumero($n, $workspaceId), true);
            // Une ligne reliée à l'un de ces contacts est la même fiche, vue d'une autre table.
            $autres = array_values(array_filter(PersonneDuRefus::fichesAilleurs($workspaceId, self::chiffres($n)), static fn (stdClass $l): bool => $l->id === null || ! isset($siens[(int) $l->id])));
            $partage = $partage || (($dEntreprises !== [] || count($siens) + count($autres) > 1) && self::seulePersonne([$workspaceId], $n, $porteurs[$n]) === null);
            $contacts += $siens;
            $entreprises += $dEntreprises;
            $ailleurs = [...$ailleurs, ...$autres];
        }

        return ['fiches' => count($contacts) + count($entreprises) + count($ailleurs), 'partage' => $partage, 'entreprise' => $entreprises !== []] + self::fermesEnPlus($workspaceId, $numeros);
    }

    /**
     * Les numéros que {@see self::marquerPorteurs()} inscrira en plus de ceux-ci, et combien d'autres personnes ou une entreprise utilisent aussi.
     *
     * @param  list<string>  $numeros
     * @return array{autres_numeros: int, autres_partages: int}
     */
    private static function fermesEnPlus(string $espace, array $numeros): array
    {
        $numeros = array_values(array_unique(array_merge([], ...array_map(PersonneDuRefus::numerosDe(...), $numeros))));
        $porteurs = [$espace => []];
        $autres = []; // numéro → partagé
        foreach (self::seules([$espace], $numeros, $porteurs) as $p) {
            self::reunir([$espace], $numeros, $p, $porteurs);
            foreach (self::aFermer($espace, $p, $porteurs[$espace], $numeros) as $n) {
                $autres[$n] = ! self::seulementAElle($espace, $n, $p, $porteurs[$espace]);
            }
        }
        $dejaFermes = $autres === [] ? [] : NumeroOppose::lesquels($espace, array_map('strval', array_keys($autres)));
        $autres = array_diff_key($autres, array_flip($dejaFermes));

        return ['autres_numeros' => count($autres), 'autres_partages' => count(array_filter($autres))];
    }

    /**
     * Rassemble, de proche en proche, tout ce qui est à elle : ses fiches, puis celles qui portent l'un de ses numéros, puis leurs numéros…
     *
     * @param  list<string>  $espaces
     * @param  list<string>  $numeros
     * @param  array<string, array<string, list<stdClass>>>  $porteurs  espace → numéro → fiches : complété, un numéro n'est lu qu'une fois
     */
    private static function reunir(array $espaces, array $numeros, PersonneDuRefus $p, array &$porteurs): void
    {
        do {
            $avant = $p->taille();
            foreach ($espaces as $espace) {
                self::lireDans($espace, static fn () => $p->chercher($espace));
            }
            $p->trancher();
            $tous = array_values(array_unique([...$numeros, ...$p->numeros()]));
            foreach ($espaces as $espace) {
                $neufs = array_values(array_filter($tous, static fn (string $n): bool => ! isset($porteurs[$espace][$n])));
                $porteurs[$espace] += $neufs === [] ? [] : self::lireDans($espace, static fn (): array => self::porteurs($espace, $neufs));
                $p->reconnaitre(array_merge([], ...array_values($porteurs[$espace])), $espace);
            }
        } while ($p->taille() > $avant);
    }

    /**
     * Les numéros de chacune qui sont dans `opt_out`, avec ceux que donne la demande : une seule lecture, quel que soit le nombre d'espaces. Rien à lire
     * dans la presse pour qui n'en a aucun.
     *
     * @param  list<PersonneDuRefus>  $personnes
     * @param  list<string>  $numeros
     * @return array<int, list<string>> rang de la personne => ses numéros opposés
     */
    private static function opposesDe(array $personnes, array $numeros): array
    {
        $chiffres = array_map(static fn (PersonneDuRefus $p): array => array_values(array_unique(array_merge([], ...array_map(self::chiffres(...), [...$numeros, ...$p->numeros()])))), $personnes);
        $opposes = LienJournalisteContact::numerosOpposes(array_values(array_unique(array_merge([], ...$chiffres))));

        return array_filter(array_map(static fn (array $c): array => array_values(array_unique(array_intersect_key($opposes, array_flip($c)))), $chiffres));
    }

    /**
     * Les numéros à inscrire au registre de cet espace : ceux qui ne sont qu'à elle ; et ceux qu'aucune de ses fiches contact ne porte, connus
     * d'une autre table (presse, santé…) : rien d'autre n'y garderait son refus (au doute, on oppose le numéro, pas ses porteurs).
     *
     * @param  array<string, list<stdClass>>  $porteurs
     * @param  list<string>  $laisses
     * @return list<string>
     */
    private static function aFermer(string $espace, PersonneDuRefus $p, array $porteurs, array $laisses): array
    {
        $douteux = array_diff($p->douteux($espace), $laisses);

        return array_values(array_unique([...$douteux, ...array_filter(array_diff($p->numeros($espace), $laisses), static fn (string $n): bool => ! $p->surSaFiche($espace, $n)
            || self::seulementAElle($espace, $n, $p, $porteurs))]));
    }

    /**
     * Ce numéro n'est-il qu'à elle : porté par personne d'autre, et standard d'aucune entreprise ?
     *
     * @param  array<string, list<stdClass>>  $porteurs
     */
    private static function seulementAElle(string $espace, string $numero, PersonneDuRefus $p, array $porteurs): bool
    {
        return $p->reconnaitre($porteurs[$numero] ?? []) === [] && EffacementCoordonneesFiches::numeroDUnePersonne($numero, $espace) && ! self::connuDAutres($espace, $numero, $p);
    }

    /**
     * La seule personne qui porte ces numéros, tous ensemble ; null s'il y en a plusieurs.
     *
     * @param  list<string>  $espaces
     * @param  list<string>  $numeros
     */
    private static function seuleParmi(array $espaces, array $numeros): ?PersonneDuRefus
    {
        $porteurs = array_fill_keys($espaces, []);
        $seules = self::seules($espaces, $numeros, $porteurs);
        $fiches = array_merge([], ...array_map(static fn (array $parNumero): array => array_merge([], ...array_values($parNumero)), array_values($porteurs)));

        return $seules !== [] && $seules[0]->reconnaitre($fiches) === [] ? $seules[0] : null;
    }

    /**
     * Quand on n'a que des numéros : la seule personne qui porte chacun.
     *
     * @param  list<string>  $espaces
     * @param  list<string>  $numeros
     * @param  array<string, array<string, list<stdClass>>>  $porteurs
     * @return list<PersonneDuRefus>
     */
    private static function seules(array $espaces, array $numeros, array &$porteurs): array
    {
        foreach ($espaces as $espace) {
            $porteurs[$espace] = self::lireDans($espace, static fn (): array => self::porteurs($espace, $numeros));
        }

        return array_values(array_filter(array_map(static fn (string $n): ?PersonneDuRefus => self::seulePersonne($espaces, $n, array_merge([], ...array_map(static fn (string $e): array => $porteurs[$e][$n], $espaces))), $numeros)));
    }

    /**
     * La seule personne qui porte ce numéro ; null s'il n'y en a pas, s'il y en a plusieurs, ou si c'est le standard d'une entreprise.
     *
     * @param  list<string>  $espaces
     * @param  list<stdClass>  $fiches
     */
    private static function seulePersonne(array $espaces, string $numero, array $fiches): ?PersonneDuRefus
    {
        if ($fiches === []) {
            return null;
        }
        $personne = PersonneDuRefus::deLaFiche($fiches[0]);
        if ($personne->reconnaitre($fiches) !== []) {
            return null;
        }
        foreach ($espaces as $espace) {
            if (! self::dans($espace, static fn (): bool => EffacementCoordonneesFiches::numeroDUnePersonne($numero, $espace) && ! self::connuDAutres($espace, $numero, $personne))) {
                return null;
            }
        }

        return $personne;
    }

    /** Une AUTRE personne est-elle connue à ce numéro hors des contacts (lettre, presse, santé, prospects), ou l'a-t-elle opposé elle-même ? */
    private static function connuDAutres(string $espace, string $numero, PersonneDuRefus $p): bool
    {
        foreach (PersonneDuRefus::ailleursAuNumero($espace, self::chiffres($numero)) as $l) {
            if (! $p->estSienne($l)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Les chiffres de chaque numéro d'un champ, sous toutes leurs écritures.
     *
     * @return list<string>
     */
    private static function chiffres(string $champ): array
    {
        $chiffres = [];
        foreach (NumerosDuChamp::lire($champ) as $e164) {
            foreach (array_filter([$e164, NormaliseurTelephone::equivalente($e164)]) as $forme) {
                array_push($chiffres, ...NumerosDuChamp::chiffres($forme));
            }
        }

        return array_values(array_unique($chiffres));
    }

    /**
     * Les fiches de l'espace qui portent chacun de ces numéros, corbeille comprise. Deux lectures : l'index des chiffres trouve les écritures
     * simples ; les autres champs (deux numéros, texte) sont lus un à un.
     *
     * @param  list<string>  $numeros
     * @return array<string, list<stdClass>> par numéro demandé
     */
    public static function porteurs(string $workspaceId, array $numeros): array
    {
        $parForme = $parChiffres = []; // écriture → numéros demandés
        foreach ($numeros as $numero) {
            $lus = NumerosDuChamp::lire($numero);
            foreach ($lus as $e164) {
                foreach (array_filter([$e164, NormaliseurTelephone::equivalente($e164)]) as $forme) {
                    $parForme[$forme][$numero] = true;
                    foreach (NumerosDuChamp::chiffres($forme) as $c) {
                        $parChiffres[$c][$numero] = true;
                    }
                }
            }
            $chiffres = (string) preg_replace('/\D/', '', $numero);
            if ($lus === [] && $chiffres !== '') { // illisible : la même suite de chiffres, rien d'autre
                $parChiffres[$chiffres][$numero] = true;
            }
        }
        $porteurs = array_fill_keys($numeros, []);
        $ajouter = static function (stdClass $fiche, array $trouves) use (&$porteurs): void {
            foreach (array_keys($trouves) as $numero) {
                $porteurs[$numero][(int) $fiche->id] = $fiche;
            }
        };
        foreach ($parChiffres === [] ? [] : PersonneDuRefus::lire($workspaceId, "regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])", ['{' . implode(',', array_keys($parChiffres)) . '}']) as $f) {
            $ajouter($f, $parChiffres[(string) preg_replace('/[^0-9]/', '', (string) $f->phone)] ?? []);
        }
        foreach ($parForme === [] ? [] : PersonneDuRefus::lire($workspaceId, 'phone !~ ' . self::SIMPLE . ' AND ' . NormaliseurTelephone::irregulierSql('phone'), []) as $f) {
            foreach (NumerosDuChamp::lire((string) $f->phone) as $e164) {
                $ajouter($f, $parForme[$e164] ?? []);
            }
        }

        return array_map(array_values(...), $porteurs);
    }

    /**
     * Point de sauvegarde DANS le contexte : un échec est annulé avant que le contexte précédent soit rendu.
     *
     * @template T
     *
     * @param  Closure(): T  $travail
     * @return T
     */
    private static function dans(string $espace, Closure $travail): mixed
    {
        return WorkspaceContext::run($espace, static fn (): mixed => DB::transaction($travail));
    }

    /**
     * Pour un travail qui ne lit que par {@see LecturesDuReleve::lire()}. Hors d'un relevé : {@see self::dans()}.
     *
     * @template T
     *
     * @param  Closure(): T  $travail
     * @return T
     */
    private static function lireDans(string $espace, Closure $travail): mixed
    {
        return LecturesDuReleve::enCours() ? LecturesDuReleve::dans($espace, $travail) : self::dans($espace, $travail);
    }

    /**
     * Sans clé d'empreinte, rien ne s'inscrit : la marque, elle, est posée. Une correction ou une ingestion n'est pas refusée pour autant.
     *
     * @param  list<string>  $champs
     */
    private static function inscrire(string $workspaceId, array $champs, string $auteur): void
    {
        try {
            foreach (array_diff($champs, $champs === [] ? [] : NumeroOppose::lesquels($workspaceId, $champs)) as $champ) {
                (new OppositionParCanal)->inscrireChamp($workspaceId, $champ, CanauxContact::MOTIF, $auteur);
            }
        } catch (RuntimeException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }
            JournalTelephone::erreur('opposition.telephone: numéro d’une personne opposée non inscrit au registre, clé d’empreinte indisponible', ['workspace_id' => $workspaceId], $e);
        }
    }

    /**
     * Verrouille d'abord les fiches par identifiant croissant : deux marques simultanées s'attendent, elles ne se bloquent pas.
     *
     * @param  list<int|string>  $valeurs
     */
    private static function marquer(string $workspaceId, string $condition, array $valeurs): int
    {
        return DB::transaction(static function () use ($workspaceId, $condition, $valeurs): int {
            $ids = array_map(static fn (stdClass $l): int => (int) $l->id, DB::select("SELECT id FROM contacts WHERE workspace_id = ? AND {$condition} AND metadata ->> 'telephone_ecarte_le' IS NULL ORDER BY id FOR NO KEY UPDATE", [$workspaceId, ...$valeurs]));

            // Un contenu qui n'est pas un objet (« [] ») ne garderait pas la clé.
            return $ids === [] ? 0 : DB::update(
                "UPDATE contacts SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || jsonb_build_object('telephone_ecarte_le', ?::text), updated_at = now()
                 WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND metadata ->> 'telephone_ecarte_le' IS NULL",
                [now('Europe/Paris')->toDateString(), $workspaceId, '{' . implode(',', $ids) . '}'],
            );
        });
    }
}
