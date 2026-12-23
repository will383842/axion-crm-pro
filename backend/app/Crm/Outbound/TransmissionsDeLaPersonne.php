<?php

namespace App\Crm\Outbound;

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * MC-08 — les transmissions d'apporteur d'une personne. LECTURE SEULE.
 *
 * Deux endroits les gardent : la provenance d'une fiche (`contacts_provenances_tiers`, une transmission validée) et la file
 * (`reseau_enrichissements`, quel que soit l'état : à valider, validée, refusée, annulée, remplacée). Le site détient la transmission dans
 * tous les cas. Une ligne `opposee` ou `effacee` est vidée : elle ne dit plus de qui il s'agit.
 *
 * Même personne : la définition de {@see PersonneDuRefus} (clé, adresse, ou nom AU MÊME NUMÉRO), et le même carnet. Jamais un homonyme, ni un
 * collègue au même standard.
 */
final class TransmissionsDeLaPersonne
{
    private const REFERENCE = '^site:transmission:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';

    private const EMAIL = "charge -> 'personne' ->> 'email'";

    private const TELEPHONE = "charge -> 'personne' ->> 'telephone'";

    /**
     * @param  list<string>  $numeros
     * @return array<string, array{email: ?string, telephone: ?string}> par référence ; coordonnées transmises, sinon celles de la fiche
     */
    public function chercher(PersonneDuRefus $personne, array $numeros = [], ?string $espace = null): array
    {
        $trouvees = [];
        $vus = [];
        $file = [$personne];
        while (($p = array_shift($file)) !== null) {
            $p = EcartTelephone::personneEntiere($p, $numeros, $espace);
            $vus += array_fill_keys($p->ids(), true);
            foreach ($espace === null ? EffacementCoordonneesFiches::espaces() : [$espace] as $ws) {
                [$refs, $fiches] = WorkspaceContext::run($ws, fn (): array => $this->dans($ws, $p, $numeros));
                $trouvees += $refs;
                // Une fiche déjà à la corbeille ne se trouve pas par son empreinte seule : ses autres fiches sont cherchées à partir d'elle.
                foreach (array_diff($fiches, array_keys($vus)) as $id) {
                    $vus[$id] = true;
                    $file[] = PersonneDuRefus::parFiche($id);
                }
            }
        }

        return $trouvees;
    }

    /**
     * Parmi ces empreintes, celles d'une fiche vivante, d'une fiche transmise ou d'une ligne de la file.
     *
     * @param  list<string>  $empreintes
     * @return list<string>
     */
    public function empreintesConcernees(array $empreintes): array
    {
        $lot = self::tableau($empreintes);
        $concernees = [];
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
     * Une personne par transmission connue de l'espace, avec le numéro transmis : point de départ du rattrapage.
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

    /**
     * @param  list<string>  $numeros
     * @return array{0: array<string, array{email: ?string, telephone: ?string}>, 1: list<int>} transmissions, et fiches qui les portent
     */
    private function dans(string $ws, PersonneDuRefus $p, array $numeros): array
    {
        [$ids, $empreintes] = ['{' . implode(',', $p->ids()) . '}', self::tableau($p->empreintes())];
        $refs = $fiches = [];
        foreach (DB::select('SELECT t.reference_externe AS ref, c.id, c.email::text AS email, c.phone FROM contacts_provenances_tiers t JOIN contacts c ON c.id = t.contact_id AND c.workspace_id = t.workspace_id
            WHERE t.workspace_id = ? AND t.reference_externe ~ ? AND (c.id = ANY(?::bigint[]) OR empreinte_adresse_sql(c.email::text) = ANY(?::text[]))', [$ws, self::REFERENCE, $ids, $empreintes]) as $l) {
            $refs[(string) $l->ref] = ['email' => $l->email, 'telephone' => $l->phone];
            $fiches[] = (int) $l->id;
        }
        $file = $this->lignes(
            $ws,
            'cible_contact_id = ANY(?::bigint[]) OR subject_ref = ANY(?::text[]) OR empreinte_adresse_sql(' . self::EMAIL . ') = ANY(?::text[])',
            [$ids, self::tableau(array_keys($refs)), $empreintes],
        );
        $chiffres = self::chiffres([...$numeros, ...$p->numeros()]);
        if ($chiffres !== []) { // au même numéro, la sienne seulement : jamais celle d'un collègue
            $auNumero = $this->lignes($ws, 'regexp_replace(' . self::TELEPHONE . ", '[^0-9]', '', 'g') = ANY(?::text[])", [self::tableau($chiffres)]);
            array_push($file, ...array_filter($auNumero, static fn (stdClass $l): bool => $p->estSienne($l)));
        }
        $carnets = array_values(array_unique(array_filter(array_map(static fn (stdClass $l): string => (string) $l->carnet, $file), static fn (string $c): bool => $c !== '')));
        if ($carnets !== []) { // un carnet = un interlocuteur, même transmis sous une autre adresse
            $file = [...$file, ...$this->lignes($ws, "charge ->> 'carnet_ref' = ANY(?::text[])", [self::tableau($carnets)])];
        }
        foreach ($file as $l) {
            $fiche = $refs[(string) $l->ref] ?? ['email' => null, 'telephone' => null];
            $refs[(string) $l->ref] = ['email' => $l->email ?? $fiche['email'], 'telephone' => $l->phone ?? $fiche['telephone']];
            if ($l->cible !== null) {
                $fiches[] = (int) $l->cible;
            }
        }

        return [$refs, array_values(array_unique($fiches))];
    }

    /**
     * Lignes de la file, lues comme des fiches ({@see PersonneDuRefus::COLONNES}). `id` négatif : jamais confondu avec une fiche contact.
     *
     * @param  list<string>  $valeurs
     * @return list<stdClass>
     */
    private function lignes(string $ws, string $condition, array $valeurs): array
    {
        return array_values(DB::select('SELECT -id AS id, subject_ref AS ref, cible_contact_id AS cible, charge ->> \'carnet_ref\' AS carnet, NULL AS person_key, NULL AS empreinte, '
            . self::EMAIL . ' AS email, ' . self::TELEPHONE . ' AS phone, ' . PersonneDuRefus::nomSql("concat_ws(' ', charge -> 'personne' ->> 'prenom', charge -> 'personne' ->> 'nom')") . " AS nom
            FROM reseau_enrichissements WHERE workspace_id = ? AND ({$condition}) ORDER BY id", [$ws, ...$valeurs]));
    }

    /**
     * @param  list<string>  $numeros
     * @return list<string> toutes les écritures
     */
    private static function chiffres(array $numeros): array
    {
        $chiffres = [];
        foreach ($numeros as $n) {
            foreach (NumerosDuChamp::lire($n) as $e164) {
                foreach (array_filter([$e164, NormaliseurTelephone::equivalente($e164)]) as $forme) {
                    array_push($chiffres, ...NumerosDuChamp::chiffres($forme));
                }
            }
        }

        return array_values(array_unique($chiffres));
    }

    /** @param  list<string>  $valeurs  références, empreintes, chiffres : jamais de guillemet ni de virgule */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', $valeurs) . '}';
    }
}
