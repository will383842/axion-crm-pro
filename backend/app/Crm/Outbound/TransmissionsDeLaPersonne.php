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
 * Même personne : la définition de {@see PersonneDuRefus} (clé, adresse, ou nom AU MÊME NUMÉRO), et le même carnet. Chaque transmission
 * reconnue apporte son nom, son adresse et son numéro à la recherche, jusqu'à ce que plus rien ne s'ajoute. Jamais un homonyme, ni un collègue
 * au même standard.
 */
final class TransmissionsDeLaPersonne
{
    private const REFERENCE = '^site:transmission:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';

    private const EMAIL = "charge -> 'personne' ->> 'email'";

    private const TELEPHONE = "charge -> 'personne' ->> 'telephone'";

    /**
     * @param  list<string>  $numeros
     * @return array<string, array{email_hash: ?string, empreintes: list<string>, au_numero: list<string>}> par référence : l'empreinte de
     *                                                                                                      l'adresse transmise (sinon celle de la fiche), et celles de la personne
     */
    public function chercher(PersonneDuRefus $personne, array $numeros = [], ?string $espace = null): array
    {
        $trouvees = [];
        do {
            $avant = [count($trouvees), $personne->taille(), count($numeros)];
            $this->entiere($personne, $numeros, $espace);
            foreach ($espace === null ? EffacementCoordonneesFiches::espaces() : [$espace] as $ws) {
                foreach (WorkspaceContext::run($ws, fn (): array => $this->dans($ws, $personne, $numeros, array_keys($trouvees))) as $l) {
                    $hash = trim((string) $l->email) === '' ? null : ListeSuppression::empreinte((string) $l->email);
                    $trouvees[(string) $l->ref] = ($trouvees[(string) $l->ref] ?? null) ?? $hash;
                    $personne->reprendre($l);
                    $numeros = array_values(array_unique([...$numeros, ...PersonneDuRefus::numerosDe((string) $l->phone)]));
                }
            }
            // La file du site n'a pas d'espace : un refus limité au sien n'y cherche rien.
            foreach ($espace === null ? $this->dejaSignalees($personne, $numeros) : [] as $l) {
                $trouvees[(string) $l->ref] = ($trouvees[(string) $l->ref] ?? null) ?? $l->email_hash;
            }
        } while ($avant !== [count($trouvees), $personne->taille(), count($numeros)]);
        $traces = ['empreintes' => $personne->empreintes(), 'au_numero' => self::nomsAuNumero($personne, $numeros)];

        return array_map(static fn (?string $hash): array => ['email_hash' => $hash] + $traces, $trouvees);
    }

    /**
     * Tout ce que ses fiches savent d'elle, puis les autres tables AU MÊME NUMÉRO (presse, santé, lettre, prospects) : un nom et un numéro transmis
     * retrouvent ainsi l'adresse qui s'est opposée, comme cette adresse les retrouve.
     *
     * @param  list<string>  $numeros
     */
    public function entiere(PersonneDuRefus $p, array $numeros, ?string $espace = null): PersonneDuRefus
    {
        do {
            $avant = $p->taille();
            EcartTelephone::personneEntiere($p, $numeros, $espace);
            $chiffres = self::chiffres([...$numeros, ...$p->numeros()]);
            foreach ($espace === null ? EffacementCoordonneesFiches::espaces() : [$espace] as $ws) {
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
     * Parmi ces empreintes, celles d'une fiche vivante, d'une fiche transmise, d'une ligne de la file ou d'une personne déjà signalée au site.
     *
     * @param  list<string>  $empreintes
     * @return list<string>
     */
    public function empreintesConcernees(array $empreintes): array
    {
        $lot = self::tableau($empreintes);
        $concernees = [];
        foreach ($empreintes === [] ? [] : TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->whereRaw("jsonb_exists_any(payload -> 'personne_empreintes', ?::text[])", [$lot])->distinct()->pluck(DB::raw("payload ->> 'personne_empreintes'")) as $signalees) {
            $concernees += array_fill_keys(array_intersect(json_decode((string) $signalees, true), $empreintes), true);
        }
        foreach ($empreintes === [] ? [] : EffacementCoordonneesFiches::espaces() as $ws) {
            foreach (WorkspaceContext::run($ws, static fn (): array => DB::select(
                'SELECT empreinte_adresse_sql(email::text) AS e FROM contacts WHERE workspace_id = ? AND empreinte_adresse_sql(email::text) = ANY(?::text[]) AND email IS NOT NULL AND deleted_at IS NULL
                 UNION SELECT empreinte_adresse_sql(c.email::text) FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id WHERE t.workspace_id = ? AND empreinte_adresse_sql(c.email::text) = ANY(?::text[])
                 UNION SELECT empreinte_adresse_sql(' . self::EMAIL . ') FROM reseau_enrichissements WHERE workspace_id = ? AND empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])',
                [$ws, $lot, $ws, $lot, $ws, $lot],
            )) as $l) {
                $concernees[(string) $l->e] = true;
            }
        }

        return array_map('strval', array_keys($concernees));
    }

    /**
     * Une personne par transmission connue de l'espace, avec le numéro transmis : point de départ du rattrapage. Une ligne vidée n'en donne une que
     * si le site a déjà été prévenu ; sinon, seul son carnet la rattache à une autre.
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
            $videes = array_map(
                static fn (stdClass $l): array => ['personne' => PersonneDuRefus::prospect($ws, [], json_decode((string) $l->empreintes, true)), 'numeros' => []],
                DB::select("SELECT DISTINCT o.payload ->> 'personne_empreintes' AS empreintes FROM reseau_enrichissements e
                    JOIN crm_outbound_events o ON o.email_hash = encode(sha256(convert_to(e.subject_ref, 'UTF8')), 'hex') AND o.scope = 'business' AND o.event_type IN ('consent_optout', 'erasure')
                    WHERE e.workspace_id = ? AND e.charge = '{}'::jsonb AND o.payload -> 'personne_empreintes' <> '[]'::jsonb", [$ws]),
            );

            return array_values([...$fiches, ...$file, ...$videes]);
        });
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
        [$ids, $empreintes] = ['{' . implode(',', $p->ids()) . '}', self::tableau($p->empreintes())];
        $fiches = DB::select('SELECT t.reference_externe AS ref, c.id, NULL AS person_key, NULL AS empreinte, c.email::text AS email, c.phone, NULL AS nom
            FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id AND c.workspace_id = t.workspace_id
            WHERE t.workspace_id = ? AND t.reference_externe ~ ? AND (c.id = ANY(?::bigint[]) OR empreinte_adresse_sql(c.email::text) = ANY(?::text[]))', [$ws, self::REFERENCE, $ids, $empreintes]);
        $refs = array_values(array_unique([...$refs, ...array_map(static fn (stdClass $l): string => (string) $l->ref, $fiches)]));
        $file = $this->lignes(
            $ws,
            'cible_contact_id = ANY(?::bigint[]) OR subject_ref = ANY(?::text[]) OR empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])',
            [$ids, self::tableau($refs), $empreintes],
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
     * Ses transmissions dont le site a déjà été prévenu, retrouvées par ce que l'événement a gardé d'elle.
     *
     * @param  list<string>  $numeros
     * @return list<stdClass>
     */
    private function dejaSignalees(PersonneDuRefus $p, array $numeros): array
    {
        return array_values(TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))
            ->whereRaw("(jsonb_exists_any(payload -> 'personne_empreintes', ?::text[]) OR jsonb_exists_any(payload -> 'personne_au_numero', ?::text[]))", [self::tableau($p->empreintes()), self::tableau(self::nomsAuNumero($p, $numeros))])
            ->orderBy('id')->selectRaw("payload ->> 'subject_ref' AS ref, payload ->> 'personne_email_hash' AS email_hash")->get()->all());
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
