<?php

namespace App\Crm\Medias;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Pharmacies\SelectionEnrichissement;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * CE QU'ON N'A PAS LE DROIT D'ÉCRIRE SUR UN MÉDIA. Lecture seule.
 *
 *   - tout : l'organisation (SIREN), l'adresse ou le numéro déjà connus du
 *     média ou de sa fiche sont opposés ;
 *   - une adresse : `StatutOpposition` (STOP, art. 21, liste de suppression,
 *     registre), ou celle d'un journaliste opposé ou effacé, ou d'un contact
 *     de la fiche qui a refusé ;
 *   - un numéro : `NumeroOppose`, celui d'un contact de la fiche qui a refusé,
 *     et celui de TOUT journaliste connu, même non opposé : c'est le numéro
 *     d'une personne, pas celui du média.
 *
 * Les lignes à la corbeille comptent : un refus reste un refus.
 *
 * Ces règles sont jouées DEUX fois : à la lecture des pages, puis par `retirer`
 * sur les lignes verrouillées, juste avant d'écrire ou de proposer. Un refus
 * inscrit pendant que le reste du paquet est lu compte donc aussi.
 */
final class OppositionsMedia
{
    /** Un contact qui a refusé ou a été mis à l'écart, corbeille comprise. */
    private const CONTACT_REFUSE = "(c.metadata ->> 'opposition_presse_le' IS NOT NULL OR c.metadata ->> 'mis_a_l_ecart_le' IS NOT NULL)";

    public function __construct(private readonly StatutOpposition $statut, private readonly string $workspaceId) {}

    /**
     * Le média et sa fiche tels qu'ils sont maintenant, fiche à la corbeille comprise. NULL si le média a disparu ou est à la corbeille.
     *
     * @return array{0: stdClass, 1: stdClass|null}|null
     */
    public static function relire(int $mediaId): ?array
    {
        $m = DB::selectOne('SELECT m.id, m.workspace_id, m.website, m.siren, m.email, m.phone, m.socials, m.company_id, c.siren AS fiche_siren, c.email_generic, c.phone AS fiche_phone
            FROM media m LEFT JOIN companies c ON c.id = m.company_id WHERE m.id = ? AND m.deleted_at IS NULL', [$mediaId]);
        if ($m === null) {
            return null;
        }

        return [$m, $m->company_id === null ? null : (object) ['id' => $m->company_id, 'siren' => $m->fiche_siren, 'email_generic' => $m->email_generic, 'phone' => $m->fiche_phone]];
    }

    /**
     * Le média lui-même ou sa fiche sont-ils opposés, par ce qu'ils portent déjà ?
     *
     * @param  stdClass  $media  siren, email, phone
     * @param  stdClass|null  $fiche  siren, email_generic, phone
     */
    public function refuse(stdClass $media, ?stdClass $fiche): bool
    {
        $connus = static fn (mixed ...$v): array => array_values(array_unique(array_filter(array_map(static fn (mixed $x): string => trim((string) $x), $v), static fn (string $x): bool => $x !== '')));
        foreach ($connus($media->siren, $fiche?->siren) ?: [null] as $siren) {
            if ($this->mediaOppose($siren, $connus($media->email, $fiche?->email_generic), $connus($media->phone, $fiche?->phone))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Les contacts qu'on a encore le droit d'écrire ou de proposer, et un compteur par contact retiré.
     *
     * @param  stdClass  $media  siren, email, phone
     * @param  stdClass|null  $fiche  id, siren, legal_form, metadata, email_generic, phone
     * @param  array{email?: array{0: string, 1: string}, phone?: array{0: string, 1: string}}  $contacts  champ → [valeur, page]
     * @return array{0: array{email?: array{0: string, 1: string}, phone?: array{0: string, 1: string}}, 1: list<string>}
     */
    public function retirer(stdClass $media, ?stdClass $fiche, array $contacts): array
    {
        if ($contacts === []) {
            return [[], []];
        }
        if ($this->refuse($media, $fiche)) {
            return [[], array_fill(0, count($contacts), 'rejet_opposition')];
        }
        $companyId = $fiche === null ? null : (int) $fiche->id;
        $retires = [];
        if (isset($contacts['email']) && $this->adresseRefusee($contacts['email'][0], $companyId)) {
            $retires[] = 'rejet_opposition';
            unset($contacts['email']);
        }
        if (isset($contacts['phone'])) {
            $rejet = SelectionEnrichissement::estPersonnePhysique($fiche?->metadata, $fiche?->legal_form) ? 'telephone_personne'
                : ($this->numerosRefuses([$contacts['phone'][0]], $companyId) !== [] ? 'rejet_opposition' : null);
            if ($rejet !== null) {
                $retires[] = $rejet;
                unset($contacts['phone']);
            }
        }

        return [$contacts, $retires];
    }

    /**
     * @param  list<string>  $adresses
     * @param  list<string>  $telephones
     */
    private function mediaOppose(?string $siren, array $adresses, array $telephones): bool
    {
        $lignes = array_map(static fn (?string $a): array => ['email' => $a, 'siren' => $siren], $adresses === [] ? [null] : $adresses);

        return in_array(true, array_column($this->statut->pourLignes($this->workspaceId, $lignes), 'opposee'), true)
            || ($telephones !== [] && NumeroOppose::parmi($this->workspaceId, $telephones));
    }

    /**
     * Toutes les coordonnées lues sur le site d'un média : celles qu'on a encore le droit de garder.
     *
     * @param  stdClass  $media  siren, email, phone
     * @param  stdClass|null  $fiche  id, siren, email_generic, phone
     * @param  list<string>  $adresses
     * @param  list<string>  $numeros  formes nationales
     * @return array{0: list<string>, 1: list<string>, 2: bool} vrai si une opposition a retiré quelque chose : le numéro d'une personne
     *                                                          connue mais non opposée est retiré sans en être une
     */
    public function permises(stdClass $media, ?stdClass $fiche, array $adresses, array $numeros): array
    {
        if ($adresses === [] && $numeros === []) {
            return [[], [], false];
        }
        if ($this->refuse($media, $fiche)) {
            return [[], [], true];
        }
        $companyId = $fiche === null ? null : (int) $fiche->id;
        $refusees = $this->adressesRefusees($adresses, $companyId);
        [$opposes, $personnes] = $this->numerosParRaison($numeros, $companyId);

        return [array_values(array_diff($adresses, $refusees)), array_values(array_diff($numeros, $opposes, $personnes)), $refusees !== [] || $opposes !== []];
    }

    public function adresseRefusee(string $adresse, ?int $companyId): bool
    {
        return $this->adressesRefusees([$adresse], $companyId) !== [];
    }

    /**
     * Une lecture par source pour toute la liste, jamais une par adresse.
     *
     * @param  list<string>  $adresses  en minuscules
     * @return list<string> celles qu'on ne peut pas écrire
     */
    private function adressesRefusees(array $adresses, ?int $companyId): array
    {
        if ($adresses === []) {
            return [];
        }
        $statuts = $this->statut->pourLignes($this->workspaceId, array_map(static fn (string $a): array => ['email' => $a, 'siren' => null], $adresses));
        $parmi = 'IN (' . implode(', ', array_fill(0, count($adresses), '?')) . ')';

        return array_values(array_unique([
            ...array_filter($adresses, static fn (int $n): bool => $statuts[$n]['opposee'], ARRAY_FILTER_USE_KEY),
            ...DB::table('journalists')->where('workspace_id', $this->workspaceId)->whereRaw("lower(btrim(email::text)) {$parmi}", $adresses)
                ->where(static fn ($q) => $q->where('opt_out', true)->orWhereNotNull('deleted_at'))->pluck(DB::raw('lower(btrim(email::text)) AS adresse'))->all(),
            ...array_column(DB::select("SELECT lower(btrim(c.email::text)) AS adresse FROM contacts c WHERE c.workspace_id = ? AND c.company_id = ? AND lower(btrim(c.email::text)) {$parmi} AND " . self::CONTACT_REFUSE, [$this->workspaceId, $companyId, ...$adresses]), 'adresse'),
        ]));
    }

    /**
     * @param  list<string>  $numeros  formes nationales
     * @return list<string> ceux qu'on ne peut pas écrire
     */
    public function numerosRefuses(array $numeros, ?int $companyId): array
    {
        return array_values(array_unique(array_merge(...$this->numerosParRaison($numeros, $companyId))));
    }

    /**
     * @param  list<string>  $numeros  formes nationales
     * @return array{0: list<string>, 1: list<string>} ceux d'une opposition, puis ceux d'un journaliste connu, non opposé
     */
    private function numerosParRaison(array $numeros, ?int $companyId): array
    {
        if ($numeros === []) {
            return [[], []];
        }
        // Les 9 derniers chiffres se lisent dans toutes les écritures du numéro, plusieurs numéros dans un champ compris.
        $chiffres = static fn (string $colonne): string => "regexp_replace(COALESCE({$colonne}, ''), '[^0-9]', '', 'g')";
        $portes = array_map(static fn (string $n): string => '%' . substr($n, -9) . '%', $numeros);
        $comme = static fn (string $colonne): string => '(' . implode(' OR ', array_fill(0, count($portes), $chiffres($colonne) . ' LIKE ?')) . ')';
        $lignes = DB::select(
            'SELECT ' . $chiffres('j.phone') . " AS tel, (j.opt_out OR j.deleted_at IS NOT NULL) AS refus FROM journalists j WHERE j.workspace_id = ? AND {$comme('j.phone')}
             UNION ALL
             SELECT " . $chiffres('c.phone') . ", true FROM contacts c WHERE c.workspace_id = ? AND c.company_id = ? AND {$comme('c.phone')}
                AND (" . self::CONTACT_REFUSE . " OR c.metadata ->> 'telephone_ecarte_le' IS NOT NULL)",
            [$this->workspaceId, ...$portes, $this->workspaceId, $companyId, ...$portes],
        );
        $portesPar = static fn (bool $refus): array => array_filter($numeros, static fn (string $n): bool => array_filter($lignes, static fn (stdClass $l): bool => (bool) $l->refus === $refus && str_contains((string) $l->tel, substr($n, -9))) !== []);
        $opposes = array_values(array_unique([...NumeroOppose::lesquels($this->workspaceId, $numeros), ...$portesPar(true)]));

        return [$opposes, array_values(array_diff($portesPar(false), $opposes))];
    }
}
