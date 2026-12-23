<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-03 — les entreprises à écarter de l'annuaire, lues AU MOMENT de la requête, par lots. LECTURE SEULE.
 *
 * Sources : « à ne pas démarcher » ; `StatutOpposition` (adresse, domaine d'adresse et du site, SIREN) ; téléphone sous
 * toutes les formes que lit `OppositionParCanal` (opt_out, registre en HMAC et en ancien sha256) ; registre des
 * commerciaux collectés (téléphone, adresse).
 *
 * Les coordonnées de `signals.contact_channels` (téléphones, adresses, clés de `details`, sites, LinkedIn) comptent comme
 * celles de la fiche (décision du responsable du projet). LinkedIn : un profil de personne est cherché au registre des
 * profils ; une page d'entreprise n'a pas de registre.
 *
 * Un téléphone, un site, une adresse ou un LinkedIn RENSEIGNÉ mais ILLISIBLE écarte la fiche : on ne peut pas vérifier son opposition.
 * Toute erreur de lecture remonte : l'appelant répond 503.
 */
final class OppositionsEntreprise
{
    private const SEPARATEURS = '~[;,|/]|\bou\b|\bet\b|\R~iu';

    public function __construct(private readonly StatutOpposition $statuts) {}

    /**
     * @param  list<stdClass>  $lignes  fiches portant id, siren, email_generic, phone, website, canaux (JSON)
     * @return array<int, true> id => true
     */
    public function ecartees(string $workspaceId, array $lignes): array
    {
        $ecartees = $sujets = $telephones = $profils = [];
        $exclues = NePasDemarcher::exclues($workspaceId, array_map(static fn (stdClass $l): string => (string) $l->siren, $lignes));
        foreach ($lignes as $l) {
            $id = (int) $l->id;
            $canaux = self::canaux($l->canaux);
            $numeros = $canaux === null ? null : self::reunir(self::telephones(...), [(string) $l->phone, ...$canaux['telephones']]);
            $adresses = $canaux === null ? null : self::reunir(self::adresses(...), [(string) $l->email_generic, ...$canaux['adresses']]);
            $hotes = $canaux === null ? null : self::reunir(self::hotes(...), [(string) $l->website, ...$canaux['sites'], ...$canaux['linkedin']]);
            $siens = $canaux === null ? null : self::reunir(self::profils(...), $canaux['linkedin']);
            if ($numeros === null || $adresses === null || $hotes === null || $siens === null || isset($exclues[trim((string) $l->siren)])) {
                $ecartees[$id] = true;

                continue;
            }
            $sujets[$id . '|siren'] = ['email' => null, 'siren' => (string) $l->siren];
            foreach (array_values(array_unique($adresses)) as $i => $adresse) {
                $sujets[$id . '|a' . $i] = ['email' => $adresse, 'siren' => null];
            }
            foreach (array_values(array_unique($hotes)) as $i => $hote) {
                // Le domaine du site, jugé comme un domaine d'adresse (registre « domaine » et ses parents).
                $sujets[$id . '|s' . $i] = ['email' => 'x@' . $hote, 'siren' => null];
            }
            foreach ($siens as $profil) {
                $profils[$profil][] = $id;
            }
            foreach ($numeros as [$brut, $e164]) {
                $telephones[] = [$id, $brut, $e164];
            }
        }
        foreach ($this->statuts->pourLignes($workspaceId, $sujets) as $cle => $statut) {
            if ($statut['opposee']) {
                $ecartees[(int) explode('|', (string) $cle)[0]] = true;
            }
        }

        $opposes = $profils === [] ? [] : $this->statuts->profilsOpposes($workspaceId, array_map('strval', array_keys($profils)));
        foreach (array_keys(array_filter($opposes)) as $profil) {
            $ecartees += array_fill_keys($profils[$profil], true);
        }

        return $ecartees + $this->telephonesOpposes($workspaceId, $telephones) + $this->adressesDesCommerciaux($workspaceId, $sujets);
    }

    /** @return array{telephones: list<string>, adresses: list<string>, sites: list<string>, linkedin: list<string>}|null null : forme inattendue, donc oppositions invérifiables */
    private static function canaux(mixed $json): ?array
    {
        $canaux = $json === null ? null : json_decode((string) $json, true);
        if ($canaux === null) {
            return ['telephones' => [], 'adresses' => [], 'sites' => [], 'linkedin' => []];
        }
        // Une liste non vide n'est pas l'objet attendu : ses valeurs ne seraient jugées par personne.
        if (! is_array($canaux) || ($canaux !== [] && array_is_list($canaux))) {
            return null;
        }
        $lus = [];
        foreach (['telephones' => 'phones', 'adresses' => 'emails', 'sites' => 'sites', 'linkedin' => 'linkedin', 'details' => 'details'] as $nom => $cle) {
            $lus[$nom] = $canaux[$cle] ?? [];
            if (! is_array($lus[$nom])) {
                return null;
            }
        }
        array_push($lus['adresses'], ...array_keys($lus['details']));
        $textes = static fn (array $valeurs): array => array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : ($v === null ? '' : 'illisible'), $valeurs));

        return ['telephones' => $textes($lus['telephones']), 'adresses' => $textes($lus['adresses']), 'sites' => $textes($lus['sites']), 'linkedin' => $textes($lus['linkedin'])];
    }

    /**
     * @template T
     *
     * @param  callable(string): (list<T>|null)  $lire
     * @param  list<string>  $valeurs
     * @return list<T>|null null dès qu'une valeur est illisible
     */
    private static function reunir(callable $lire, array $valeurs): ?array
    {
        $sortie = [];
        foreach ($valeurs as $valeur) {
            $lues = $lire($valeur);
            if ($lues === null) {
                return null;
            }
            array_push($sortie, ...$lues);
        }

        return $sortie;
    }

    /** @return list<array{string, string}>|null [numéro tel qu'écrit, E.164] ; null : au moins un numéro illisible */
    private static function telephones(string $brut): ?array
    {
        $brut = self::rogner($brut);
        $morceaux = $brut === '' || NormaliseurTelephone::internationale($brut) !== null ? [$brut] : (array) preg_split(self::SEPARATEURS, $brut);
        $sortie = [];
        foreach ($morceaux as $morceau) {
            $morceau = self::rogner((string) $morceau);
            if ($morceau === '') {
                continue;
            }
            $e164 = NormaliseurTelephone::internationale($morceau);
            if ($e164 === null) {
                return null;
            }
            $sortie[] = [$morceau, $e164];
        }

        return $sortie === [] && $brut !== '' ? null : $sortie;
    }

    /** @return list<string>|null null : au moins une adresse illisible */
    private static function adresses(string $brut): ?array
    {
        $adresses = [];
        foreach ((array) preg_split('~[\s\p{Z}\p{Cf};,|/]+~u', self::rogner($brut), -1, PREG_SPLIT_NO_EMPTY) as $adresse) {
            if (preg_match('/^[^@<>:]+@[^@<>:.]+(\.[^@<>:.]+)+\.?$/u', (string) $adresse) !== 1) {
                return null;
            }
            $adresses[] = (string) $adresse;
        }

        return $adresses === [] && self::rogner($brut) !== '' ? null : $adresses;
    }

    /** @return list<string>|null l'hôte du site, sans « www. » ; vide : aucun site ; null : illisible */
    private static function hotes(string $brut): ?array
    {
        $site = self::rogner($brut);
        if ($site === '') {
            return [];
        }
        $site = (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//~i', '', $site);
        $hote = parse_url('https://' . $site, PHP_URL_HOST);
        if (preg_match('/[\s\p{Z};,|]/u', $site) === 1 || ! is_string($hote) || preg_match('/^[\p{L}\p{N}_-]+(\.[\p{L}\p{N}_-]+)+\.?$/u', $hote) !== 1) {
            return null;
        }

        return [(string) preg_replace('/^www\./i', '', $hote)];
    }

    /** @return list<string>|null le profil de personne ; vide : rien, ou une page d'organisation ; null : illisible */
    private static function profils(string $brut): ?array
    {
        $lien = self::rogner($brut);
        if ($lien === '' || preg_match('~^(?:(?:https?:)?//)?(?:[a-z0-9-]+\.)*linkedin\.com/(?:company|school|showcase|organization)/[^/?#\s]+~i', $lien) === 1) {
            return [];
        }
        $profil = LinkedinSlug::normalize($lien);

        return $profil === null ? null : [$profil];
    }

    private static function rogner(string $texte): string
    {
        return (string) preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $texte);
    }

    /**
     * @param  list<array{int, string, string}>  $telephones  [id, écriture, E.164]
     * @return array<int, true>
     */
    private function telephonesOpposes(string $workspaceId, array $telephones): array
    {
        if ($telephones === []) {
            return [];
        }
        $hmac = $chiffres = $registre = $anciennes = $irreguliers = [];
        foreach ($telephones as [$id, $brut, $e164]) {
            foreach ([$brut, $e164] as $forme) {
                foreach (NormaliseurTelephone::empreintesARechercher($forme) as $e) {
                    $hmac[$e][] = $id;
                }
                foreach (ListeSuppression::variantesTelephone($forme) as $v) {
                    $chiffres[$v][] = $id;
                }
            }
            foreach (NumerosDuChamp::chiffres($e164) as $v) {
                $chiffres[$v][] = $id;
            }
            // Ancien sha256 : lecture seulement, ne rien laisser passer. Chaque forme sous laquelle le numéro a pu être inscrit.
            foreach (array_unique([...NormaliseurTelephone::formesInternationales($brut), ...NormaliseurTelephone::formesInternationales($e164)]) as $forme) {
                $anciennes[hash('sha256', $forme)][] = $id;
                $registre[OppositionParCanal::empreinteTelephone($forme)][] = $id;
            }
            $irreguliers[$e164][] = $id;
            $irreguliers[(string) NormaliseurTelephone::equivalente($e164)][] = $id;
        }
        $registre += $anciennes;
        $enClair = "regexp_replace(phone, '[^0-9]', '', 'g')";
        $cles = array_map('strval', array_keys($chiffres));

        return self::ids($hmac, DB::table('opt_out')->whereIn('phone_hash', array_keys($hmac))->pluck('phone_hash')->all())
            + self::ids($chiffres, DB::table('opt_out')->whereNotNull('phone')
                ->whereRaw($enClair . ' IN (' . implode(', ', array_fill(0, count($cles), '?')) . ')', $cles)
                ->selectRaw($enClair . ' AS chiffres')->pluck('chiffres')->all())
            + self::ids($irreguliers, OppositionParCanal::numerosIrreguliers())
            + self::ids($registre, DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)
                ->where('portee', 'telephone')->whereIn('empreinte', array_keys($registre))->pluck('empreinte')->all())
            + $this->chezLesCommerciaux($workspaceId, 'telephone', $anciennes);
    }

    /**
     * @param  array<string, array{email: ?string, siren: ?string}>  $sujets
     * @return array<int, true>
     */
    private function adressesDesCommerciaux(string $workspaceId, array $sujets): array
    {
        $index = [];
        foreach ($sujets as $cle => $sujet) {
            foreach ($sujet['email'] === null ? [] : FormesAdresse::variantes($sujet['email']) as $forme) {
                $index[ListeSuppression::empreinte($forme)][] = (int) explode('|', $cle)[0];
            }
        }

        return $this->chezLesCommerciaux($workspaceId, 'email', $index);
    }

    /**
     * @param  array<string, list<int>>  $index
     * @return array<int, true>
     */
    private function chezLesCommerciaux(string $workspaceId, string $nature, array $index): array
    {
        return $index === [] ? [] : self::ids($index, DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $workspaceId)
            ->where('nature', $nature)->whereIn('empreinte', array_keys($index))->pluck('empreinte')->all());
    }

    /**
     * @param  array<array-key, list<int>>  $index  valeur => ids
     * @param  array<mixed>  $trouvees
     * @return array<int, true>
     */
    private static function ids(array $index, array $trouvees): array
    {
        $ids = [];
        foreach ($trouvees as $valeur) {
            foreach ($index[trim((string) $valeur)] ?? [] as $id) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }
}
