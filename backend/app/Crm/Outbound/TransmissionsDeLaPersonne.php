<?php

namespace App\Crm\Outbound;

use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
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
 * Un geste fait à une adresse que plusieurs personnes partagent, sans dire laquelle : les lignes de CETTE adresse sont rendues avec `doute`, et rien
 * d'autre. Une opposition leur vaut ; un effacement, sans retour possible au site, n'y part jamais.
 *
 * @phpstan-type Traces array{email_hash: ?string, empreintes: list<string>, au_numero: list<string>, a_l_adresse: list<string>, doute: bool}
 */
final class TransmissionsDeLaPersonne
{
    private const REFERENCE = '^site:transmission:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';

    private const EMAIL = "charge -> 'personne' ->> 'email'";

    private const TELEPHONE = "charge -> 'personne' ->> 'telephone'";

    /**
     * @param  list<string>  $numeros
     * @return array<string, Traces> par référence : l'empreinte de l'adresse transmise (sinon celle de la fiche), et celles de la personne
     */
    public function chercher(PersonneDuRefus $personne, array $numeros = [], ?string $espace = null): array
    {
        $donnees = $personne->nommee() || $personne->ids() !== [] ? [] : $personne->empreintes(); // tout ce qu'on sait : une adresse
        $trouvees = [];
        do {
            $avant = [count($trouvees), $personne->taille(), count($numeros)];
            $this->entiere($personne, $numeros, $espace);
            foreach ($personne->ambigue() ? [] : self::espaces($espace) as $ws) {
                foreach (WorkspaceContext::run($ws, fn (): array => $this->dans($ws, $personne, $numeros, array_keys($trouvees))) as $l) {
                    $hash = trim((string) $l->email) === '' ? null : ListeSuppression::empreinte((string) $l->email);
                    $trouvees[(string) $l->ref] = ($trouvees[(string) $l->ref] ?? null) ?? $hash;
                    $personne->reprendre($l);
                    $numeros = array_values(array_unique([...$numeros, ...PersonneDuRefus::numerosDe((string) $l->phone)]));
                }
            }
            // La file du site n'a pas d'espace : un refus limité au sien n'y cherche rien.
            $signalees = $espace === null && ! $personne->ambigue() ? $this->dejaSignalees($personne, $numeros, $donnees) : [];
            if ($signalees === null || $personne->ambigue()) {
                return $this->aCetteAdresse($donnees, $espace);
            }
            foreach ($signalees as $l) {
                $trouvees[(string) $l->ref] = ($trouvees[(string) $l->ref] ?? null) ?? $l->email_hash;
            }
        } while ($avant !== [count($trouvees), $personne->taille(), count($numeros)]);
        $traces = ['empreintes' => $personne->empreintes(), 'au_numero' => self::nomsAuNumero($personne, $numeros), 'a_l_adresse' => self::nomsALAdresse($personne), 'doute' => false];

        return array_map(static fn (?string $hash): array => ['email_hash' => $hash] + $traces, $trouvees);
    }

    /**
     * On ne sait pas laquelle des personnes de cette adresse parle : les lignes qui la portent, elle et rien d'autre. Chacune garde SES traces.
     *
     * @param  list<string>  $empreintes
     * @return array<string, Traces>
     */
    private function aCetteAdresse(array $empreintes, ?string $espace): array
    {
        $r = [];
        foreach ($empreintes === [] ? [] : self::espaces($espace) as $ws) {
            foreach (WorkspaceContext::run($ws, fn (): array => $this->aLAdresse($ws, $empreintes)) as $l) {
                $p = PersonneDuRefus::deLaLigne($l);
                $traces = ['email_hash' => ListeSuppression::empreinte((string) $l->email), 'empreintes' => $p->empreintes(), 'au_numero' => self::nomsAuNumero($p, PersonneDuRefus::numerosDe((string) $l->phone)), 'a_l_adresse' => self::nomsALAdresse($p), 'doute' => true];
                foreach (isset($l->ref) ? [(string) $l->ref] : WorkspaceContext::run($ws, fn (): array => $this->provenances($ws, [(int) $l->id])) as $ref) {
                    $r[$ref] ??= $traces;
                }
            }
        }

        return $r;
    }

    /**
     * Ce que la file et les fiches transmises (corbeille comprise) savent de ces adresses.
     *
     * @param  list<string>  $empreintes
     * @return list<stdClass>
     */
    private function aLAdresse(string $ws, array $empreintes): array
    {
        $lot = self::tableau($empreintes);

        return [...$this->lignes($ws, 'empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])', [$lot]),
            ...PersonneDuRefus::lire($ws, 'id IN (SELECT contact_id FROM contacts_provenances_tiers WHERE workspace_id = ? AND reference_externe ~ ?) AND empreinte_adresse_sql(email::text) = ANY(?::text[])', [$ws, self::REFERENCE, $lot])];
    }

    /**
     * @param  list<int>  $fiches
     * @return list<string> les transmissions validées de ces fiches
     */
    private function provenances(string $ws, array $fiches): array
    {
        return array_values(array_map(static fn (stdClass $l): string => (string) $l->ref, DB::select('SELECT reference_externe AS ref FROM contacts_provenances_tiers WHERE workspace_id = ? AND reference_externe ~ ? AND contact_id = ANY(?::bigint[]) ORDER BY id', [$ws, self::REFERENCE, '{' . implode(',', $fiches) . '}'])));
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
            $transmises = $chiffres === [] ? [] : $this->lignes($ws, 'regexp_replace(' . self::TELEPHONE . ", '[^0-9]', '', 'g') = ANY(?::text[])", [self::tableau($chiffres)]);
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
     * Tout ce que ses fiches savent d'elle, puis les autres tables AU MÊME NUMÉRO (presse, santé, lettre, prospects) : un nom et un numéro transmis
     * retrouvent ainsi l'adresse qui s'est opposée, comme cette adresse les retrouve.
     *
     * @param  list<string>  $numeros
     */
    public function entiere(PersonneDuRefus $p, array $numeros, ?string $espace = null): PersonneDuRefus
    {
        $p->stricte($this->aLAdresse(...));
        do {
            $avant = $p->taille();
            EcartTelephone::personneEntiere($p, $numeros, $espace);
            $chiffres = self::chiffres([...$numeros, ...$p->numeros()]);
            foreach (self::espaces($espace) as $ws) {
                foreach (WorkspaceContext::run($ws, static fn (): array => PersonneDuRefus::ailleursAuNumero($ws, $chiffres)) as $l) {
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
        $lot = self::tableau($empreintes);
        $clair = json_encode($adresses, JSON_THROW_ON_ERROR);
        $enClair = 'IN (SELECT jsonb_array_elements_text(?::jsonb))';
        $concernees = [];
        foreach ($empreintes === [] ? [] : TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->whereRaw("jsonb_exists_any(payload -> 'personne_empreintes', ?::text[])", [$lot])->distinct()->pluck(DB::raw("payload ->> 'personne_empreintes'")) as $signalees) {
            $concernees += array_fill_keys(array_intersect(json_decode((string) $signalees, true), $empreintes), true);
        }
        foreach ($empreintes === [] ? [] : EffacementCoordonneesFiches::espaces() as $ws) {
            foreach (WorkspaceContext::run($ws, static fn (): array => DB::select(
                'SELECT empreinte_adresse_sql(email::text) AS e FROM contacts WHERE workspace_id = ? AND empreinte_adresse_sql(email::text) = ANY(?::text[]) AND email IS NOT NULL AND deleted_at IS NULL
                 UNION SELECT empreinte_adresse_sql(c.email::text) FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id WHERE t.workspace_id = ? AND empreinte_adresse_sql(c.email::text) = ANY(?::text[])
                 UNION SELECT empreinte_adresse_sql(' . self::EMAIL . ') FROM reseau_enrichissements WHERE workspace_id = ? AND empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])
                 UNION SELECT empreinte_adresse_sql(email::text) FROM contacts WHERE workspace_id = ? AND deleted_at IS NOT NULL AND email::text ' . $enClair . '
                 UNION SELECT empreinte_adresse_sql(email::text) FROM journalists WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND email::text ' . $enClair . '
                 UNION SELECT empreinte_adresse_sql(email::text) FROM health_practitioners WHERE workspace_id = ? AND email::text ' . $enClair . '
                 UNION SELECT email_hash FROM personnes WHERE workspace_id = ? AND email_hash = ANY(?::text[])
                 UNION SELECT email_empreinte FROM commerciaux_collectes WHERE workspace_id = ? AND email_empreinte = ANY(?::text[])',
                [$ws, $lot, $ws, $lot, $ws, $lot, $ws, $clair, $ws, $clair, $ws, $clair, $ws, $lot, $ws, $lot],
            )) as $l) {
                $concernees[(string) $l->e] = true;
            }
        }

        return array_map('strval', array_keys($concernees));
    }

    /**
     * Une personne par transmission connue de l'espace, avec le numéro transmis : point de départ du rattrapage. Une ligne vidée n'en donne pas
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
                $this->lignes($ws, "charge -> 'personne' ->> 'nom' IS NOT NULL", []),
            );

            return [...$fiches, ...$file];
        });
    }

    /** @return list<string> adresses gardées avec l'événement des lignes vidées de l'espace */
    public function empreintesDesVidees(string $ws): array
    {
        return array_values(array_map(static fn (stdClass $l): string => (string) $l->e, WorkspaceContext::run($ws, static fn (): array => DB::select("SELECT DISTINCT jsonb_array_elements_text(o.payload -> 'personne_empreintes') AS e FROM reseau_enrichissements e
            JOIN crm_outbound_events o ON o.email_hash = encode(sha256(convert_to(e.subject_ref, 'UTF8')), 'hex') AND o.scope = 'business' AND o.event_type IN ('consent_optout', 'erasure')
            WHERE e.workspace_id = ? AND e.charge = '{}'::jsonb", [$ws]))));
    }

    /**
     * Les transmissions de l'espace à cette personne : celles d'une fiche, puis celles de la file.
     *
     * @param  list<string>  $numeros
     * @param  list<string>  $refs  transmissions déjà reconnues
     * @return list<stdClass> lues comme des fiches, avec leur référence `ref`
     */
    private function dans(string $ws, PersonneDuRefus $p, array $numeros, array $refs): array
    {
        $ids = '{' . implode(',', $p->ids()) . '}';
        // Annulée, et sous un autre nom : elle avait été rattachée à la mauvaise fiche.
        $annulees = array_values(array_map(static fn (stdClass $l): string => (string) $l->ref, array_filter(
            $this->lignes($ws, "statut = 'annulee' AND (cible_contact_id = ANY(?::bigint[]) OR subject_ref IN (SELECT reference_externe FROM contacts_provenances_tiers WHERE workspace_id = ? AND contact_id = ANY(?::bigint[])))", [$ids, $ws, $ids]),
            static fn (stdClass $l): bool => trim((string) $l->nom) !== '' && ! $p->memeNom((string) $l->nom) && ! in_array((int) $l->id, $p->ids(), true),
        )));
        $fiches = array_filter(DB::select('SELECT t.reference_externe AS ref, c.id, NULL AS person_key, NULL AS empreinte, c.email::text AS email, c.phone, NULL AS nom
            FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id AND c.workspace_id = t.workspace_id
            WHERE t.workspace_id = ? AND t.reference_externe ~ ? AND c.id = ANY(?::bigint[])', [$ws, self::REFERENCE, $ids]), static fn (stdClass $l): bool => ! in_array($l->ref, $annulees, true));
        $refs = array_values(array_unique([...$refs, ...array_map(static fn (stdClass $l): string => (string) $l->ref, $fiches)]));
        // Reconnue par son adresse, une ligne de la file est déjà parmi les siennes, sous son identifiant négatif ({@see self::lignes()}).
        $file = $this->lignes(
            $ws,
            '(cible_contact_id = ANY(?::bigint[]) AND NOT subject_ref = ANY(?::text[])) OR -id = ANY(?::bigint[]) OR subject_ref = ANY(?::text[])',
            [$ids, self::tableau($annulees), $ids, self::tableau($refs)],
        );
        $chiffres = self::chiffres([...$numeros, ...$p->numeros()]);
        if ($chiffres !== []) { // au même numéro, la sienne seulement : jamais celle d'un collègue
            $auNumero = $this->lignes($ws, 'regexp_replace(' . self::TELEPHONE . ", '[^0-9]', '', 'g') = ANY(?::text[])", [self::tableau($chiffres)]);
            array_push($file, ...array_filter($auNumero, static fn (stdClass $l): bool => $p->estSienne($l)));
        }
        // Un carnet = un interlocuteur, même transmis sous une autre adresse ; fermé, il ne reste que son empreinte.
        $carnets = array_values(array_unique(array_filter(array_map(static fn (stdClass $l): string => (string) $l->carnet, $file), static fn (string $c): bool => $c !== '')));
        $fermes = array_map(ReseauEnrichissementIngest::empreinteCarnet(...), $carnets);
        array_push($fermes, ...array_map(static fn (stdClass $l): string => (string) $l->carnet_ferme, array_filter($file, static fn (stdClass $l): bool => $l->carnet_ferme !== null)));
        if ($fermes !== []) {
            array_push($file, ...$this->lignes($ws, "charge ->> 'carnet_ref' = ANY(?::text[]) OR (statut = 'opposee' AND lot_id = ANY(?::uuid[]))", [self::tableau($carnets), self::tableau(array_values(array_unique($fermes)))]));
        }
        foreach ($file as $l) { // la fiche qu'une décision a visée est la sienne
            if ($l->cible !== null) {
                $p->reprendre((object) ['id' => $l->cible, 'person_key' => null, 'email' => null, 'empreinte' => null, 'nom' => null]);
            }
        }

        return array_values([...$file, ...$fiches]); // la file d'abord : l'adresse TRANSMISE passe avant celle de la fiche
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
            ->orderBy('id')->selectRaw("payload ->> 'subject_ref' AS ref, payload ->> 'personne_email_hash' AS email_hash, payload -> 'personne_empreintes' AS empreintes,
                COALESCE(payload -> 'personne_au_numero', '[]') || COALESCE(payload -> 'personne_a_l_adresse', '[]') AS noms")->get()->all();
        $liste = static fn (string $json): array => (array) json_decode($json, true);
        if ($noms === [] && $lues !== []) { // personne d'autre ne porte cette adresse : c'est la personne de ces événements, s'ils n'en disent qu'une
            $noms = $liste($lues[0]->noms);
        }
        $siennes = [];
        do {
            $avant = count($siennes);
            foreach ($lues as $l) {
                if (array_intersect($liste($l->noms), $noms) !== []) {
                    $siennes[$l->ref . $l->email_hash] = $l;
                    $noms = $p->nommee() ? $noms : [...$noms, ...$liste($l->noms)];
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
     * Lignes de la file, lues comme des fiches ({@see PersonneDuRefus::COLONNES}). `id` négatif : jamais confondu avec une fiche contact.
     *
     * @param  list<string>  $valeurs
     * @return list<stdClass>
     */
    private function lignes(string $ws, string $condition, array $valeurs): array
    {
        return array_values(DB::select('SELECT -id AS id, subject_ref AS ref, cible_contact_id AS cible, charge ->> \'carnet_ref\' AS carnet, CASE WHEN statut = \'opposee\' THEN lot_id END AS carnet_ferme, NULL AS person_key, NULL AS empreinte, '
            . self::EMAIL . ' AS email, ' . self::TELEPHONE . ' AS phone, ' . PersonneDuRefus::nomSql("concat_ws(' ', charge -> 'personne' ->> 'prenom', charge -> 'personne' ->> 'nom')") . " AS nom
            FROM reseau_enrichissements WHERE workspace_id = ? AND ({$condition}) ORDER BY id", [$ws, ...$valeurs]));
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
