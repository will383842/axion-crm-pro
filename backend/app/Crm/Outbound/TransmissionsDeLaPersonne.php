<?php

namespace App\Crm\Outbound;

use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\LecturesDuReleve;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use ArrayObject;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * MC-08 — les transmissions d'apporteur d'une personne. LECTURE SEULE.
 *
 * Deux endroits les gardent : la provenance d'une fiche (`contacts_provenances_tiers`, une transmission validée) et la file
 * (`reseau_enrichissements`, quel que soit l'état : à valider, validée, refusée, annulée, remplacée). Le site détient la transmission dans
 * tous les cas.
 *
 * Une ligne `opposee` ou `effacee` est vidée. Il en reste deux traces : l'empreinte de son carnet (`lot_id`,
 * {@see ReseauEnrichissementIngest::empreinteCarnet()}), et, si le site a déjà été prévenu, les empreintes de la personne gardées avec
 * l'événement ({@see TransmissionsSortantes::mettreEnFile()}). Sans l'une ni l'autre, elle ne dit plus de qui il s'agit.
 *
 * Même personne : la définition de {@see PersonneDuRefus}, lue STRICTEMENT ({@see PersonneDuRefus::stricte()}), et le même carnet. Le nom compte
 * toujours : ni une adresse, ni une clé de fiche, ni un numéro partagés ne relient deux noms. Chaque transmission reconnue apporte son nom, son
 * adresse et son numéro à la recherche, jusqu'à ce que plus rien ne s'ajoute.
 *
 * Une décision (`cible_contact_id`, provenance) ne dispense pas de comparer les noms. Validée sur la fiche d'un AUTRE nom, une transmission suit cette
 * fiche mais ne relie pas les deux personnes. Annulée, elle ne la suit que sous le même nom. Annulée puis vidée, elle n'a plus de nom : `doute`.
 *
 * Corrigée à la validation, une transmission est lue sous ses DEUX versions (`personne`, `personne_corrigee`) : elle est à qui répond à l'une ou à
 * l'autre. Sous le même nom, l'une apprend l'autre ; si l'humain a mis un autre nom, la transmission est aux deux, et chacun garde le reste.
 *
 * Un geste fait à une adresse que plusieurs personnes partagent, sans dire laquelle : les lignes de CETTE adresse sont rendues avec `doute`, et rien
 * d'autre. Une opposition leur vaut ; un effacement, sans retour possible au site, n'y part jamais.
 *
 * @phpstan-type Traces array{email_hash: ?string, empreintes: list<string>, au_numero: list<string>, a_l_adresse: list<string>, doute: bool, deux_noms: bool}
 */
final class TransmissionsDeLaPersonne
{
    private const REFERENCE = '^site:transmission:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';

    /** Une ligne par version de la personne : reçue (rang 0, toujours), puis corrigée par l'humain (rang 1, s'il y en a une). */
    private const FILE = "(SELECT e.*, v.rang, v.lue, v.autre FROM reseau_enrichissements e
        CROSS JOIN LATERAL (VALUES (0, e.charge -> 'personne', e.charge -> 'personne_corrigee'), (1, e.charge -> 'personne_corrigee', e.charge -> 'personne')) AS v(rang, lue, autre)
        WHERE v.rang = 0 OR jsonb_typeof(v.lue) = 'object') f";

    private const EMAIL = "lue ->> 'email'";

    private const TELEPHONE = "lue ->> 'telephone'";

    /**
     * @param  list<string>  $numeros
     * @return array<string, Traces> par référence : l'empreinte de l'adresse REÇUE (nulle s'il n'y en avait pas), et celles de la personne
     */
    public function chercher(PersonneDuRefus $personne, array $numeros = [], ?string $espace = null): array
    {
        $donnees = $personne->nommee() || $personne->ids() !== [] ? [] : $personne->empreintes(); // tout ce qu'on sait : une adresse
        $trouvees = $siennes = $espaces = []; // référence → empreintes par rang ; à elle, pas seulement à sa fiche ; espace de celles qui portent un autre nom
        $carnets = []; // espace → carnets d'une ligne qui n'est à elle que sous le nom corrigé, et TOUS les noms reçus dans ce carnet
        do {
            $avant = [count($trouvees), $personne->taille(), count($numeros)];
            $this->entiere($personne, $numeros, $espace);
            foreach ($personne->ambigue() ? [] : self::espaces($espace) as $ws) {
                foreach (LecturesDuReleve::dans($ws, fn (): array => $this->dans($ws, $personne, $numeros, array_keys($trouvees))) as $l) {
                    $trouvees[(string) $l->ref][$l->rang ?? 2] ??= self::hash($l->email);
                    if (isset($l->rang)) { // la ligne de la file fait foi, pas la fiche où elle est
                        $siennes += $l->suit ? [] : [(string) $l->ref => true];
                        $espaces += $l->suit || PersonneDuRefus::nomsDifferents((string) $l->nom, (string) $l->autre) ? [(string) $l->ref => $ws] : [];
                        if ($l->rang === 1 && ! $l->suit && (string) $l->carnet !== '' && PersonneDuRefus::nomsDifferents((string) $l->nom, (string) $l->autre)) {
                            $carnets[$ws][(string) $l->carnet][(string) $l->autre] = true;
                        }
                    }
                    if (! $l->suit) {
                        $personne->reprendre($l);
                        $numeros = array_values(array_unique([...$numeros, ...PersonneDuRefus::numerosDe((string) $l->phone)]));
                    }
                }
            }
            // La file du site n'a pas d'espace : un refus limité au sien n'y cherche rien.
            $signalees = $espace === null && ! $personne->ambigue() ? $this->dejaSignalees($personne, $numeros, $donnees) : [];
            if ($signalees === null || $personne->ambigue()) {
                return $this->aCetteAdresse($personne->empreintesEnBase($donnees), $espace);
            }
            foreach ($signalees as $l) {
                $trouvees[(string) $l->ref][3] ??= $l->email_hash;
                $siennes[(string) $l->ref] = true;
            }
        } while ($avant !== [count($trouvees), $personne->taille(), count($numeros)]);
        $traces = ['empreintes' => $personne->empreintes(), 'au_numero' => self::nomsAuNumero($personne, $numeros), 'a_l_adresse' => self::nomsALAdresse($personne)];
        $r = [];
        foreach ($trouvees as $ref => $hashes) {
            // Sous un autre nom, la ligne garde SES traces : vidée ou détachée de la fiche, c'est par elles qu'elle répondra, et à personne d'autre.
            $propres = isset($espaces[$ref]) ? $this->tracesPropres($espaces[$ref], (string) $ref) : ['empreintes' => [], 'au_numero' => [], 'a_l_adresse' => [], 'deux_noms' => false];
            $reunir = static fn (array $siennes, array $autres): array => array_values(array_unique([...$siennes, ...$autres]));
            $elle = isset($siennes[$ref]) || ! isset($espaces[$ref]) ? $traces : ['empreintes' => [], 'au_numero' => [], 'a_l_adresse' => []];
            $r[$ref] = ['email_hash' => self::empreinteRecue($hashes), 'empreintes' => $reunir($elle['empreintes'], $propres['empreintes']), 'au_numero' => $reunir($elle['au_numero'], $propres['au_numero']),
                'a_l_adresse' => $reunir($elle['a_l_adresse'], $propres['a_l_adresse']), 'doute' => false, 'deux_noms' => $propres['deux_noms']];
        }

        return $r + $this->videesSurSesFiches($personne, $espace) + $this->sansAdresseDuCarnet($carnets);
    }

    /**
     * L'empreinte à émettre : l'adresse reçue, sinon celle d'un avis déjà émis (ligne vidée depuis). Jamais l'adresse corrigée par l'humain (rang 1) : ce
     * peut être celle d'une autre personne. Celle de la fiche (rang 2), seulement si la file n'a aucune ligne pour cette transmission.
     *
     * @param  array<int, ?string>  $hashes  par rang
     */
    private static function empreinteRecue(array $hashes): ?string
    {
        return $hashes[0] ?? $hashes[3] ?? (array_key_exists(0, $hashes) || array_key_exists(1, $hashes) ? null : $hashes[2] ?? null);
    }

    /**
     * L'humain a corrigé le nom d'une ligne ; une autre ligne du MÊME carnet garde l'ancien et n'a pas d'adresse : aucun geste ne pourrait la viser. Faute
     * de frappe ou autre personne, on ne sait pas : une opposition, jamais un effacement.
     *
     * @param  array<string, array<string, array<string, true>>>  $carnets  espace → carnet → noms reçus, avant correction : chaque orthographe compte
     * @return array<string, Traces>
     */
    private function sansAdresseDuCarnet(array $carnets): array
    {
        $r = [];
        foreach ($carnets as $ws => $noms) {
            $avecAdresse = [];
            foreach (WorkspaceContext::run($ws, fn (): array => $this->lignes($ws, "charge ->> 'carnet_ref' = ANY(?::text[])", [self::tableau(array_map('strval', array_keys($noms)))])) as $l) {
                $avecAdresse[(string) $l->ref] = ($avecAdresse[(string) $l->ref] ?? false) || trim((string) $l->email) !== '';
                if ($l->rang === 0 && array_filter(array_keys($noms[(string) $l->carnet]), static fn (int|string $n): bool => ! PersonneDuRefus::nomsDifferents((string) $l->nom, (string) $n)) !== []) {
                    $r[(string) $l->ref] = ['email_hash' => null, 'doute' => true] + $this->tracesPropres($ws, (string) $l->ref);
                }
            }
            $r = array_diff_key($r, array_filter($avecAdresse));
        }

        return $r;
    }

    /**
     * Ce qu'une transmission dit elle-même, sous ses deux versions. Deux noms différents : chacun à SON adresse et à SON numéro, jamais croisés.
     *
     * @return array{empreintes: list<string>, au_numero: list<string>, a_l_adresse: list<string>, deux_noms: bool}
     */
    private function tracesPropres(string $ws, string $ref): array
    {
        $versions = WorkspaceContext::run($ws, fn (): array => $this->lignes($ws, 'subject_ref = ?', [$ref]));
        $groupes = [];
        foreach ($versions as $v) {
            foreach ($groupes as [$p, $numeros]) {
                if (! $p->autreNom((string) $v->nom)) {
                    $p->reprendre($v);
                    $numeros->exchangeArray([...$numeros, ...PersonneDuRefus::numerosDe((string) $v->phone)]);

                    continue 2;
                }
            }
            $groupes[] = [PersonneDuRefus::deLaLigne($v), new ArrayObject(PersonneDuRefus::numerosDe((string) $v->phone))];
        }
        $reunir = static fn (Closure $lire): array => array_values(array_unique(array_merge([], ...array_map($lire, $groupes))));

        return ['empreintes' => $reunir(static fn (array $g): array => $g[0]->empreintes()), 'au_numero' => $reunir(static fn (array $g): array => self::nomsAuNumero($g[0], array_values((array) $g[1]))),
            'a_l_adresse' => $reunir(static fn (array $g): array => self::nomsALAdresse($g[0])), 'deux_noms' => count($groupes) > 1];
    }

    /**
     * Annulées sur l'une de ses fiches PUIS vidées : la ligne ne dit plus si c'était elle ou quelqu'un d'autre. Sa personne, elle, s'est opposée : le
     * redire est juste dans les deux cas ; l'effacer, non. Aucune trace de la personne cherchée n'y est attachée.
     *
     * @return array<string, Traces>
     */
    private function videesSurSesFiches(PersonneDuRefus $p, ?string $espace): array
    {
        $r = [];
        foreach ($p->ids() === [] ? [] : self::espaces($espace) as $ws) {
            foreach (LecturesDuReleve::dans($ws, fn (): array => $this->lignes($ws, "statut IN ('opposee', 'effacee') AND cible_contact_id = ANY(?::bigint[])", ['{' . implode(',', $p->ids()) . '}'])) as $l) {
                $r[(string) $l->ref] = ['email_hash' => null, 'empreintes' => [], 'au_numero' => [], 'a_l_adresse' => [], 'doute' => true, 'deux_noms' => false];
            }
        }

        return $r;
    }

    /**
     * On ne sait pas laquelle des personnes de cette adresse parle : les lignes qui la portent, elle et rien d'autre. Chacune garde SES traces
     * ({@see self::tracesPropres()}), et n'émet que l'adresse REÇUE : celle de la fiche ne compte que si la file n'a pas de ligne.
     *
     * @param  list<string>  $empreintes
     * @return array<string, Traces>
     */
    private function aCetteAdresse(array $empreintes, ?string $espace): array
    {
        $r = [];
        foreach ($empreintes === [] ? [] : self::espaces($espace) as $ws) {
            foreach (WorkspaceContext::run($ws, fn (): array => $this->aLAdresse($ws, $empreintes)) as $l) {
                if (isset($l->ref)) {
                    $r[(string) $l->ref] ??= ['email_hash' => self::hash($l->email_recu), 'doute' => true] + $this->tracesPropres($ws, (string) $l->ref);

                    continue;
                }
                $p = PersonneDuRefus::deLaLigne($l);
                $fiche = ['empreintes' => $p->empreintes(), 'au_numero' => self::nomsAuNumero($p, PersonneDuRefus::numerosDe((string) $l->phone)), 'a_l_adresse' => self::nomsALAdresse($p)];
                foreach (WorkspaceContext::run($ws, fn (): array => array_diff($this->provenances($ws, [(int) $l->id]), $this->detachees($ws, $p))) as $ref) {
                    $versions = WorkspaceContext::run($ws, fn (): array => $this->lignes($ws, 'subject_ref = ?', [$ref]));
                    $sienne = $versions === [] || array_filter($versions, static fn (stdClass $v): bool => ! PersonneDuRefus::nomsDifferents((string) $v->nom, (string) $l->nom)) !== [];
                    $propres = $this->tracesPropres($ws, $ref);
                    foreach ($sienne ? $fiche : [] as $genre => $traces) {
                        $propres[$genre] = array_values(array_unique([...$propres[$genre], ...$traces]));
                    }
                    $r[$ref] ??= ['email_hash' => self::hash($versions === [] ? $l->email : $versions[0]->email_recu), 'doute' => true] + $propres;
                }
            }
        }

        return $r;
    }

    /**
     * Ce que la file et les fiches transmises (corbeille comprise) savent de ces adresses.
     *
     * @param  list<string>  $empreintes
     * @param  ?PersonneDuRefus  $p  qui l'on cherche, voir {@see self::uneFois()}
     * @return list<stdClass>
     */
    private function aLAdresse(string $ws, array $empreintes, ?PersonneDuRefus $p = null): array
    {
        $lot = self::tableau($empreintes);

        return [...self::uneFois($this->lignes($ws, 'empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])', [$lot]), $p),
            ...PersonneDuRefus::lire($ws, 'id IN (SELECT contact_id FROM contacts_provenances_tiers WHERE workspace_id = ? AND reference_externe ~ ?) AND empreinte_adresse_sql(email::text) = ANY(?::text[])', [$ws, self::REFERENCE, $lot])];
    }

    /**
     * Les noms de TOUTES les lignes de l'espace à cette adresse, vides compris : fiches, autres tables, file.
     *
     * @return list<string>
     */
    public function nomsALAdresseMeme(string $ws, string $adresse, PersonneDuRefus $p): array
    {
        return LecturesDuReleve::dans($ws, fn (): array => array_map(
            static fn (stdClass $l): string => trim((string) $l->nom),
            [...PersonneDuRefus::aLAdresse($ws, $adresse), ...$this->aLAdresse($ws, FormesAdresse::empreintesEnBase($adresse), $p)],
        ));
    }

    /**
     * Seul le nom a été corrigé : à cette adresse ou à ce numéro, ses deux versions ne font pas deux personnes. La corrigée suffit, sauf pour qui porte
     * justement le nom reçu.
     *
     * @param  list<stdClass>  $lignes  de la file
     * @return list<stdClass>
     */
    private static function uneFois(array $lignes, ?PersonneDuRefus $p): array
    {
        $corrigees = array_column(array_filter($lignes, static fn (stdClass $l): bool => $l->rang === 1), 'ref', 'ref');

        return array_values(array_filter($lignes, static fn (stdClass $l): bool => $l->rang === 1 || ! isset($corrigees[$l->ref]) || $p?->memeNom((string) $l->nom) === true));
    }

    /**
     * @param  list<int>  $fiches
     * @return list<string> les transmissions validées de ces fiches
     */
    private function provenances(string $ws, array $fiches): array
    {
        return array_values(array_map(static fn (stdClass $l): string => (string) $l->ref, DB::select('SELECT reference_externe AS ref FROM contacts_provenances_tiers WHERE workspace_id = ? AND reference_externe ~ ? AND contact_id = ANY(?::bigint[]) ORDER BY id', [$ws, self::REFERENCE, '{' . implode(',', $fiches) . '}'])));
    }

    /**
     * Les transmissions qui ne tiennent plus à ces fiches : annulées sous un autre nom (elles avaient été rattachées à la mauvaise personne), ou vidées
     * depuis, et on ne sait plus ({@see self::videesSurSesFiches()}).
     *
     * @return list<string>
     */
    private function detachees(string $ws, PersonneDuRefus $p): array
    {
        $ids = '{' . implode(',', $p->ids()) . '}';
        $lignes = $this->lignes($ws, "statut IN ('annulee', 'opposee', 'effacee') AND (cible_contact_id = ANY(?::bigint[]) OR subject_ref IN (SELECT reference_externe FROM contacts_provenances_tiers WHERE workspace_id = ? AND contact_id = ANY(?::bigint[])))", [$ids, $ws, $ids]);
        $siennes = array_filter($lignes, static fn (stdClass $l): bool => in_array((int) $l->id, $p->ids(), true) || ($l->statut === 'annulee' ? trim((string) $l->nom) === '' || $p->memeNom((string) $l->nom) : $l->cible === null));

        return array_values(array_unique(array_diff(array_column($lignes, 'ref'), array_column($siennes, 'ref')))); // l'une de ses versions suffit
    }

    private static function hash(?string $adresse): ?string
    {
        return trim((string) $adresse) === '' ? null : ListeSuppression::empreinte((string) $adresse);
    }

    /** @return list<string> */
    private static function espaces(?string $espace): array
    {
        return $espace === null ? EffacementCoordonneesFiches::espaces() : [$espace];
    }

    /**
     * Quand on n'a qu'un numéro : la seule personne qui le porte dans cet espace, file des transmissions comprise. Null s'il y en a plusieurs, si
     * une ligne ne dit pas de qui elle parle, ou si c'est le numéro d'une entreprise.
     */
    public function seuleAuNumero(string $ws, string $numero): ?PersonneDuRefus
    {
        return WorkspaceContext::run($ws, function () use ($ws, $numero): ?PersonneDuRefus {
            $chiffres = self::chiffres([$numero]);
            $transmises = $chiffres === [] ? [] : self::uneFois($this->lignes($ws, 'regexp_replace(' . self::TELEPHONE . ", '[^0-9]', '', 'g') = ANY(?::text[])", [self::tableau($chiffres)]), null);
            $autres = [...$transmises, ...EcartTelephone::porteurs($ws, [$numero])[$numero], ...PersonneDuRefus::ailleursAuNumero($ws, $chiffres)];
            $nommees = array_values(array_filter($autres, static fn (stdClass $l): bool => trim((string) $l->nom) !== ''));
            if ($nommees === [] || EffacementCoordonneesFiches::entreprisesAuNumero($numero, $ws) !== []) {
                return null;
            }
            $p = PersonneDuRefus::deLaLigne($nommees[0])->stricte($this->aLAdresse(...));
            do {
                $avant = count($autres);
                foreach ($autres as $i => $l) {
                    if ($p->estSienne($l)) {
                        $p->reprendre($l);
                        unset($autres[$i]);
                    }
                }
            } while (count($autres) < $avant);

            return $autres === [] ? $p : null;
        });
    }

    /**
     * La seule personne qui a ce numéro sur ses FICHES : le CRM vient de la fermer aux appels ({@see EcartTelephone::marquerPorteurs()}, qui ne lit pas la
     * file). Null si la file donne ce numéro à un AUTRE nom : le numéro est fermé, mais aucun avis nominatif ne part.
     */
    public function seuleEnFiche(string $ws, string $numero): ?PersonneDuRefus
    {
        return WorkspaceContext::run($ws, function () use ($ws, $numero): ?PersonneDuRefus {
            $porteurs = EcartTelephone::porteurs($ws, [$numero])[$numero];

            return $porteurs === [] || EcartTelephone::partages($ws, [$numero]) !== [] || $this->autreNomAuNumero($ws, [$numero], (string) $porteurs[0]->nom) ? null : PersonneDuRefus::parFiche((int) $porteurs[0]->id);
        });
    }

    /**
     * La file donne-t-elle l'un de ces numéros à un autre nom que celui-ci ?
     *
     * @param  list<string>  $numeros
     */
    public function autreNomAuNumero(string $ws, array $numeros, string $nom): bool
    {
        $chiffres = self::chiffres($numeros);
        $lignes = $chiffres === [] ? [] : LecturesDuReleve::dans($ws, fn (): array => self::uneFois($this->lignes($ws, 'regexp_replace(' . self::TELEPHONE . ", '[^0-9]', '', 'g') = ANY(?::text[])", [self::tableau($chiffres)]), null));

        return array_filter($lignes, static fn (stdClass $l): bool => PersonneDuRefus::nomsDifferents((string) $l->nom, $nom)) !== [];
    }

    /**
     * Parmi ces fiches, celles où une transmission a été annulée ou vidée sans y porter leur nom : elles ont pu garder un temps l'adresse ou le numéro de
     * quelqu'un d'autre, et recevoir la marque de SON refus.
     *
     * @param  list<int>  $fiches
     * @return list<int>
     */
    public function contestees(string $ws, array $fiches): array
    {
        $ids = '{' . implode(',', $fiches) . '}';

        return $fiches === [] ? [] : WorkspaceContext::run($ws, function () use ($ws, $ids): array {
            $noms = array_column(PersonneDuRefus::lire($ws, 'id = ANY(?::bigint[])', [$ids]), 'nom', 'id');
            $autres = [];
            foreach ($this->lignes($ws, "statut IN ('annulee', 'opposee', 'effacee') AND cible_contact_id = ANY(?::bigint[])", [$ids]) as $l) {
                $sien = trim((string) $l->nom) !== '' && ! PersonneDuRefus::nomsDifferents((string) $l->nom, (string) ($noms[(int) $l->cible] ?? ''));
                $autres[(int) $l->cible][(string) $l->ref] = ($autres[(int) $l->cible][(string) $l->ref] ?? false) || $sien;
            }

            return array_keys(array_filter($autres, static fn (array $refs): bool => in_array(false, $refs, true)));
        });
    }

    /**
     * Tout ce que ses fiches savent d'elle, puis les autres tables AU MÊME NUMÉRO (presse, santé, lettre, prospects) : un nom et un numéro transmis
     * retrouvent ainsi l'adresse qui s'est opposée, comme cette adresse les retrouve.
     *
     * @param  list<string>  $numeros
     */
    public function entiere(PersonneDuRefus $p, array $numeros, ?string $espace = null): PersonneDuRefus
    {
        $p->stricte(fn (string $ws, array $empreintes): array => $this->aLAdresse($ws, $empreintes, $p));
        do {
            $avant = $p->taille();
            EcartTelephone::personneEntiere($p, $numeros, $espace);
            $chiffres = self::chiffres([...$numeros, ...$p->numeros()]);
            foreach (self::espaces($espace) as $ws) {
                foreach ($chiffres === [] ? [] : LecturesDuReleve::dans($ws, static fn (): array => PersonneDuRefus::ailleursAuNumero($ws, $chiffres)) as $l) {
                    if ($p->estSienne($l)) {
                        $p->reprendre($l);
                    }
                }
            }
        } while ($p->taille() > $avant);

        return $p;
    }

    /**
     * Parmi ces empreintes, celles d'une fiche (corbeille comprise si l'adresse est donnée), d'une ligne d'une autre table (presse, santé, lettre,
     * prospects), de la file ou d'une personne déjà signalée au site.
     *
     * @param  list<string>  $empreintes
     * @param  list<string>  $adresses  les mêmes en clair, si on les a : l'index des empreintes ne couvre pas la corbeille
     * @return list<string>
     */
    public function empreintesConcernees(array $empreintes, array $adresses = []): array
    {
        $enBase = array_combine($empreintes, $empreintes); // telle que la base la calcule → telle qu'on l'enregistre
        foreach ($adresses as $a) {
            $enBase += array_fill_keys(FormesAdresse::empreintesEnBase($a), ListeSuppression::empreinte($a));
        }
        $lot = self::tableau(array_map('strval', array_keys($enBase)));
        $clair = json_encode(array_merge([], ...array_map(FormesAdresse::casses(...), $adresses)), JSON_THROW_ON_ERROR);
        $enClair = 'IN (SELECT jsonb_array_elements_text(?::jsonb)::citext)'; // `citext` : une adresse gardée avec une majuscule est la même
        $concernees = [];
        foreach ($empreintes === [] ? [] : TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->whereRaw("jsonb_exists_any(payload -> 'personne_empreintes', ?::text[])", [$lot])->distinct()->pluck(DB::raw("payload ->> 'personne_empreintes'")) as $signalees) {
            $concernees += array_fill_keys(array_intersect(json_decode((string) $signalees, true), $empreintes), true);
        }
        foreach ($empreintes === [] ? [] : EffacementCoordonneesFiches::espaces() as $ws) {
            foreach (WorkspaceContext::run($ws, static fn (): array => DB::select(
                'SELECT empreinte_adresse_sql(email::text) AS e FROM contacts WHERE workspace_id = ? AND empreinte_adresse_sql(email::text) = ANY(?::text[]) AND email IS NOT NULL AND deleted_at IS NULL
                 UNION SELECT empreinte_adresse_sql(c.email::text) FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id WHERE t.workspace_id = ? AND empreinte_adresse_sql(c.email::text) = ANY(?::text[])
                 UNION SELECT empreinte_adresse_sql(' . self::EMAIL . ') FROM ' . self::FILE . ' WHERE workspace_id = ? AND empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])
                 UNION SELECT empreinte_adresse_sql(email::text) FROM contacts WHERE workspace_id = ? AND deleted_at IS NOT NULL AND email ' . $enClair . '
                 UNION SELECT empreinte_adresse_sql(email::text) FROM journalists WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND email ' . $enClair . '
                 UNION SELECT empreinte_adresse_sql(email::text) FROM health_practitioners WHERE workspace_id = ? AND email ' . $enClair . '
                 UNION SELECT email_hash FROM personnes WHERE workspace_id = ? AND email_hash = ANY(?::text[])
                 UNION SELECT email_empreinte FROM commerciaux_collectes WHERE workspace_id = ? AND email_empreinte = ANY(?::text[])',
                [$ws, $lot, $ws, $lot, $ws, $lot, $ws, $clair, $ws, $clair, $ws, $clair, $ws, $lot, $ws, $lot],
            )) as $l) {
                $concernees[$enBase[(string) $l->e] ?? (string) $l->e] = true;
            }
        }

        return array_map('strval', array_keys($concernees));
    }

    /**
     * Une personne par transmission connue de l'espace et par version, avec le numéro transmis : point de départ du rattrapage. Une ligne vidée n'en donne pas
     * ({@see self::empreintesDesVidees()}).
     *
     * @return list<array{personne: PersonneDuRefus, numeros: list<string>}>
     */
    public function toutes(string $ws): array
    {
        return WorkspaceContext::run($ws, function () use ($ws): array {
            $fiches = array_values(array_map(
                static fn (stdClass $l): array => ['personne' => PersonneDuRefus::parFiche((int) $l->contact_id), 'numeros' => []],
                DB::select('SELECT DISTINCT contact_id FROM contacts_provenances_tiers WHERE workspace_id = ? AND reference_externe ~ ? ORDER BY contact_id', [$ws, self::REFERENCE]),
            ));
            $file = array_map(
                static fn (stdClass $l): array => ['personne' => PersonneDuRefus::deLaFiche($l), 'numeros' => PersonneDuRefus::numerosDe((string) $l->phone)],
                $this->lignes($ws, "lue ->> 'nom' IS NOT NULL", []),
            );

            return [...$fiches, ...$file];
        });
    }

    /** @return list<string> adresses gardées avec l'événement des lignes vidées de l'espace */
    public function empreintesDesVidees(string $ws): array
    {
        return array_values(array_map(static fn (stdClass $l): string => (string) $l->e, WorkspaceContext::run($ws, static fn (): array => DB::select("SELECT DISTINCT jsonb_array_elements_text(o.payload -> 'personne_empreintes') AS e FROM reseau_enrichissements e
            JOIN crm_outbound_events o ON o.email_hash = encode(sha256(convert_to(e.subject_ref, 'UTF8')), 'hex') AND o.scope = 'business' AND o.event_type IN ('consent_optout', 'erasure')
            WHERE e.workspace_id = ? AND jsonb_typeof(e.charge -> 'personne') IS DISTINCT FROM 'object'", [$ws]))));
    }

    /**
     * Les transmissions de l'espace à cette personne : celles d'une fiche, puis celles de la file.
     *
     * @param  list<string>  $numeros
     * @param  list<string>  $refs  transmissions déjà reconnues
     * @return list<stdClass> lues comme des fiches, avec leur référence `ref` ; `suit` vrai : elle suit une de ses fiches sous un autre nom, et n'apprend
     *                        rien d'elle
     */
    private function dans(string $ws, PersonneDuRefus $p, array $numeros, array $refs): array
    {
        $ids = '{' . implode(',', $p->ids()) . '}';
        $detachees = $this->detachees($ws, $p);
        $fiches = array_filter(LecturesDuReleve::lire('SELECT t.reference_externe AS ref, c.id, NULL AS person_key, NULL AS empreinte, c.email::text AS email, c.phone, NULL AS nom
            FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id AND c.workspace_id = t.workspace_id
            WHERE t.workspace_id = ? AND t.reference_externe ~ ? AND c.id = ANY(?::bigint[])', [$ws, self::REFERENCE, $ids]), static fn (stdClass $l): bool => ! in_array($l->ref, $detachees, true));
        $refs = array_values(array_unique([...$refs, ...array_map(static fn (stdClass $l): string => (string) $l->ref, $fiches)]));
        // Reconnue par son adresse, une ligne de la file est déjà parmi les siennes, sous son identifiant négatif ({@see self::lignes()}).
        $file = $this->lignes(
            $ws,
            '(cible_contact_id = ANY(?::bigint[]) AND NOT subject_ref = ANY(?::text[])) OR ARRAY[-2 * id, -2 * id - 1] && ?::bigint[] OR subject_ref = ANY(?::text[])',
            [$ids, self::tableau($detachees), $ids, self::tableau($refs)],
        );
        // Un autre nom, et rien qu'une fiche pour la relier : l'avis part pour elle, mais son adresse, son numéro et son carnet ne sont pas les siens.
        $suivent = array_filter($file, static fn (stdClass $l): bool => $l->cible !== null && ! in_array((int) $l->id, $p->ids(), true) && $p->autreNom((string) $l->nom));
        $file = array_values(array_diff_key($file, $suivent));
        $chiffres = self::chiffres([...$numeros, ...$p->numeros()]);
        if ($chiffres !== []) { // au même numéro, la sienne seulement : jamais celle d'un collègue
            $auNumero = $this->lignes($ws, 'regexp_replace(' . self::TELEPHONE . ", '[^0-9]', '', 'g') = ANY(?::text[])", [self::tableau($chiffres)]);
            array_push($file, ...array_filter($auNumero, static fn (stdClass $l): bool => $p->estSienne($l)));
        }
        // Un carnet = un interlocuteur, même transmis sous une autre adresse ; fermé, il ne reste que son empreinte.
        // Corrigée sous un autre nom, le carnet reste celui de la personne REÇUE.
        $autreQueRecue = static fn (stdClass $l): bool => PersonneDuRefus::nomsDifferents((string) $l->nom, (string) $l->autre);
        $carnets = array_values(array_unique(array_filter(array_map(static fn (stdClass $l): string => $l->rang === 1 && $autreQueRecue($l) ? '' : (string) $l->carnet, $file), static fn (string $c): bool => $c !== '')));
        $fermes = array_map(ReseauEnrichissementIngest::empreinteCarnet(...), $carnets);
        array_push($fermes, ...array_map(static fn (stdClass $l): string => ReseauEnrichissementIngest::empreinteEffacement((string) $l->carnet), array_filter($file, static fn (stdClass $l): bool => $l->ecartee && (string) $l->carnet !== '')));
        array_push($fermes, ...array_map(static fn (stdClass $l): string => (string) $l->carnet_ferme, array_filter($file, static fn (stdClass $l): bool => $l->carnet_ferme !== null)));
        if ($fermes !== []) {
            foreach ($this->lignes($ws, "charge ->> 'carnet_ref' = ANY(?::text[]) OR (statut = 'opposee' AND lot_id = ANY(?::uuid[]))", [self::tableau($carnets), self::tableau(array_values(array_unique($fermes)))]) as $l) {
                $autreQueRecue($l) && $p->autreNom((string) $l->nom) ? $suivent[] = $l : $file[] = $l;
            }
        }
        $this->reprendreCibles($ws, $p, $file);
        foreach ([...$file, ...$suivent, ...$fiches] as $l) {
            $l->suit = in_array($l, $suivent, true);
        }

        return [...$file, ...$suivent, ...$fiches]; // la file d'abord : l'adresse TRANSMISE passe avant celle de la fiche
    }

    /**
     * La fiche qu'une décision a visée est la sienne : validée, sauf si cette fiche porte un autre nom ; annulée ou vidée, seulement sous le même nom.
     *
     * @param  list<stdClass>  $file
     */
    private function reprendreCibles(string $ws, PersonneDuRefus $p, array $file): void
    {
        $cibles = array_values(array_unique(array_filter(array_map(static fn (stdClass $l): int => (int) $l->cible, $file), static fn (int $id): bool => $id !== 0 && ! in_array($id, $p->ids(), true))));
        $fiches = $cibles === [] ? [] : array_column(PersonneDuRefus::lire($ws, 'id = ANY(?::bigint[])', ['{' . implode(',', $cibles) . '}']), null, 'id');
        foreach ($file as $l) {
            if (! in_array((int) $l->cible, $cibles, true)) {
                continue;
            }
            // Une fiche supprimée ne porte plus de nom : son identifiant relie encore les transmissions validées sur elle.
            $f = $fiches[(int) $l->cible] ?? (object) ['id' => $l->cible, 'person_key' => null, 'email' => null, 'empreinte' => null, 'nom' => null, 'corbeille' => true];
            if ($p->memeNom((string) $f->nom) || ($l->statut === 'validee' && ! $p->autreNom((string) $f->nom) && ! PersonneDuRefus::nomsDifferents((string) $l->nom, (string) $f->nom))) {
                $p->reprendre($f);
            }
        }
    }

    /**
     * Ses transmissions dont le site a déjà été prévenu, retrouvées par ce que l'événement a gardé d'elle : son nom à son numéro, ou son nom à son
     * adresse. L'adresse seule ne suffit pas.
     *
     * @param  list<string>  $numeros
     * @param  list<string>  $donnees  l'adresse donnée, quand on ne savait rien d'autre
     * @return ?list<stdClass> null : une autre personne a été signalée à l'adresse donnée, on ne sait pas laquelle parle
     */
    private function dejaSignalees(PersonneDuRefus $p, array $numeros, array $donnees): ?array
    {
        $noms = [...self::nomsAuNumero($p, $numeros), ...self::nomsALAdresse($p)];
        $lues = TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))
            ->whereRaw("(jsonb_exists_any(payload -> 'personne_empreintes', ?::text[]) OR jsonb_exists_any(payload -> 'personne_au_numero', ?::text[]))", [self::tableau($p->empreintes()), self::tableau($noms)])
            ->orderBy('id')->selectRaw("payload ->> 'subject_ref' AS ref, payload ->> 'personne_email_hash' AS email_hash, payload -> 'personne_empreintes' AS empreintes, jsonb_exists(payload, 'personne_deux_noms') AS deux_noms,
                COALESCE(payload -> 'personne_au_numero', '[]') || COALESCE(payload -> 'personne_a_l_adresse', '[]') AS noms")->get()->all();
        $liste = static fn (string $json): array => (array) json_decode($json, true);
        // Un avis sur une transmission à deux noms (reçue Paul, corrigée Jeanne) répond aux deux, mais n'apprend le nom de l'un à l'autre à personne.
        $parlent = array_values(array_filter($lues, static fn (stdClass $l): bool => ! $l->deux_noms));
        $sansNom = $noms === [];
        if ($sansNom && $parlent !== []) { // personne d'autre ne porte cette adresse : c'est la personne de ces événements, s'ils n'en disent qu'une
            $noms = $liste($parlent[0]->noms);
        }
        $siennes = [];
        do {
            $avant = count($siennes);
            foreach ($lues as $l) {
                if (array_intersect($liste($l->noms), $noms) !== [] || ($sansNom && $l->deux_noms && array_intersect($liste($l->empreintes), $p->empreintes()) !== [])) {
                    $siennes[$l->ref . $l->email_hash] = $l;
                    $noms = $p->nommee() || $l->deux_noms ? $noms : [...$noms, ...$liste($l->noms)];
                }
            }
        } while (count($siennes) > $avant);
        foreach ($lues as $l) {
            if (! isset($siennes[$l->ref . $l->email_hash]) && array_intersect($liste($l->empreintes), $donnees) !== []) {
                return null;
            }
        }

        return array_values($siennes);
    }

    /**
     * Son nom À SON ADRESSE, sans l'un ni l'autre : empreinte à clé, gardée avec l'événement et jamais émise. Elle distingue deux personnes d'une
     * même adresse quand leurs lignes sont vidées.
     *
     * @return list<string>
     */
    private static function nomsALAdresse(PersonneDuRefus $p): array
    {
        $r = [];
        foreach ($p->empreintes() as $e) {
            foreach ($p->noms() as $nom) {
                $r[] = hash_hmac('sha256', 'mc08|' . $e . '|' . $nom, (string) config('app.key'));
            }
        }

        return $r;
    }

    /**
     * Son nom AU MÊME NUMÉRO, sans l'un ni l'autre : une empreinte qui part du HMAC du numéro, donc impossible à deviner sans la clé. Sans clé : rien.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    private static function nomsAuNumero(PersonneDuRefus $p, array $numeros): array
    {
        $empreintes = [];
        try {
            foreach (self::formes([...$numeros, ...$p->numeros()]) as $e164) {
                foreach ($p->noms() as $nom) {
                    $empreintes[] = hash('sha256', EmpreinteTelephone::de($e164) . '|' . $nom);
                }
            }
        } catch (RuntimeException) {
            return [];
        }

        return array_values(array_unique($empreintes));
    }

    /**
     * Les versions de ces transmissions dans l'espace courant, telles que la file les garde : `rang` 0 reçue, 1 corrigée ; `nom` comparable.
     *
     * @param  list<string>  $refs
     * @return array<int, array<int, string>> ligne de la file → rang → nom
     */
    public function nomsParVersion(string $ws, array $refs): array
    {
        $noms = [];
        foreach ($refs === [] ? [] : $this->lignes($ws, 'subject_ref = ANY(?::text[])', [self::tableau($refs)]) as $l) {
            $noms[intdiv(-(int) $l->id, 2)][(int) $l->rang] = (string) $l->nom;
        }

        return $noms;
    }

    /**
     * Lignes de la file, une par version, lues comme des fiches ({@see PersonneDuRefus::COLONNES}). `id` négatif, propre à chaque version : jamais
     * confondu avec une fiche contact. `autre` : le nom de l'autre version.
     *
     * @param  list<string>  $valeurs
     * @return list<stdClass>
     */
    private function lignes(string $ws, string $condition, array $valeurs): array
    {
        $nom = static fn (string $version): string => PersonneDuRefus::nomSql("concat_ws(' ', {$version} ->> 'prenom', {$version} ->> 'nom')");

        return LecturesDuReleve::lire('SELECT -2 * id - rang AS id, rang, subject_ref AS ref, statut, cible_contact_id AS cible, charge ->> \'carnet_ref\' AS carnet, CASE WHEN statut = \'opposee\' THEN lot_id END AS carnet_ferme, NULL AS person_key, NULL AS empreinte, '
            . self::EMAIL . ' AS email, ' . self::TELEPHONE . ' AS phone, ' . $nom('lue') . ' AS nom, ' . $nom('autre') . " AS autre, COALESCE(charge -> 'mise_a_l_ecart' -> 'versions' @> to_jsonb(rang), false) AS ecartee, charge -> 'personne' ->> 'email' AS email_recu
            FROM " . self::FILE . " WHERE workspace_id = ? AND ({$condition}) ORDER BY f.id, rang", [$ws, ...$valeurs]);
    }

    /**
     * @param  list<string>  $numeros
     * @return list<string> toutes les écritures, en chiffres
     */
    private static function chiffres(array $numeros): array
    {
        return array_values(array_unique(array_merge([], ...array_map(NumerosDuChamp::chiffres(...), self::formes($numeros)))));
    }

    /**
     * @param  list<string>  $numeros
     * @return list<string> leurs formes internationales
     */
    private static function formes(array $numeros): array
    {
        $formes = [];
        foreach ($numeros as $n) {
            foreach (NumerosDuChamp::lire($n) as $e164) {
                array_push($formes, ...array_filter([$e164, NormaliseurTelephone::equivalente($e164)]));
            }
        }

        return array_values(array_unique($formes));
    }

    /** @param  list<string>  $valeurs  références, empreintes, chiffres : jamais de guillemet ni de virgule */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', $valeurs) . '}';
    }
}
