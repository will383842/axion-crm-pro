<?php

namespace App\Crm\Ingest;

use App\Crm\Doublons\Rapprochement;
use App\Support\ListeSuppression;

/**
 * MC-02 — rapprochement anti-doublon d'un contact transmis par un apporteur (plan 14 §4). RÈGLES PURES : aucune
 * requête, aucune écriture, aucune dépendance à la file d'enrichissements (migration MC-01m). Le service qui interroge la base lui
 * passera les fiches déjà bornées (LIMIT, code postal d'abord) ; cette classe décide.
 *
 * JAMAIS de fusion automatique : en cas de doute (`a_arbitrer`), un humain tranche.
 * Seuils : constantes ci-dessous, modifiables par PR et testées.
 *
 * Entrée `$entrante` : ['siren','siret','denomination','code_postal','ville','site_web','telephone','est_media',
 *   'personne' => null|['prenom','nom','email','telephone']].
 * Fiches `$fiches` (entreprises, médias, journalistes, apporteurs) : ['entite','id','siren','siret','nom','code_postal',
 *   'ville','site_web','telephone','a_la_corbeille','protegee'] ; `$contacts` : ['id','entreprise_id','prenom','nom','email',
 *   'telephone','a_la_corbeille'].
 */
final class RapprochementApporteur
{
    public const MEME_SIRET = 'meme_siret';

    public const MEME_SIREN = 'meme_siren';

    public const MEME_DOMAINE = 'meme_domaine';

    public const MEME_TELEPHONE = 'meme_telephone';

    public const NOM_VILLE_FORT = 'nom_ville_fort';

    public const NOM_VILLE_PROCHE = 'nom_ville_proche';

    public const MEDIA_NOM_PROCHE = 'media_nom_proche';

    public const EMAIL_EXACT = 'meme_email';

    public const EMAIL_EN_DOUBLON = 'email_en_doublon';

    public const MEME_NOM_PERSONNE = 'meme_nom_personne';

    public const NOM_PERSONNE_PROCHE = 'nom_personne_proche';

    public const SEUIL_NOM_FORT = 0.90;

    public const SEUIL_NOM_PROCHE = 0.60;

    public const SEUIL_MEDIA = 0.80;

    public const SEUIL_PERSONNE = 0.80;

    public const SCORE_DOMAINE = 0.90;

    public const SCORE_TELEPHONE = 0.85;

    public const SCORE_NOM_FORT = 0.85;

    /** Entités dont un candidat ne mène JAMAIS à une écriture (v1) : `a_arbitrer`, refus seulement. */
    public const ENTITES_HORS_PERIMETRE = ['journaliste', 'apporteur'];

    /**
     * @param  array<string, mixed>  $entrante
     * @param  list<array<string, mixed>>  $fiches
     * @param  list<array<string, mixed>>  $contacts
     * @param  list<string>  $domainesPartages  domaines partagés (expert-comptable, domiciliation) à ne jamais rapprocher
     * @return array{statut: string, action_proposee: ?string, candidats: list<array<string, mixed>>, contacts: list<array<string, mixed>>, creer_autorise: bool, fiche_protegee: bool, empreinte: string}
     */
    public static function evaluer(array $entrante, array $fiches, array $contacts = [], bool $opposee = false, array $domainesPartages = []): array
    {
        if ($opposee) {
            return self::resultat('opposee', null, [], [], false, false);
        }

        $candidats = self::candidatsEntreprise($entrante, $fiches, $domainesPartages);
        $certains = array_values(array_filter($candidats, fn ($c) => $c['force'] === 'certain'));
        $retenue = count($certains) === 1 ? $certains[0] : null;
        $personne = is_array($entrante['personne'] ?? null) ? $entrante['personne'] : null;
        $candContacts = $personne === null ? [] : self::candidatsContact($personne, $contacts, $retenue['id'] ?? null, (string) ($entrante['telephone'] ?? ''));

        $doute = false;
        foreach ($candidats as $c) {
            if (in_array($c['entite'], self::ENTITES_HORS_PERIMETRE, true) || $c['a_la_corbeille']) {
                $doute = true;
            }
        }
        if (count($certains) > 1) {
            $doute = true;
        }
        $contactsCertains = array_values(array_filter($candContacts, fn ($c) => $c['force'] === 'certain'));
        foreach ($candContacts as $c) {
            if ($c['force'] === 'ambigu' || $c['a_la_corbeille'] || count($contactsCertains) > 1) {
                $doute = true;
            }
        }
        // Clés contradictoires : un contact certain rattaché à une autre entreprise que celle retenue (ou à aucune retenue).
        foreach ($contactsCertains as $c) {
            if ($c['entreprise_id'] !== ($retenue['id'] ?? null) || $retenue === null) {
                $doute = true;
            }
        }

        if ($candidats === [] && $candContacts === []) {
            $action = 'creer';
        } elseif ($doute || ($retenue === null && $candidats !== []) || ($candidats === [] && $contactsCertains === [])) { // ici $candidats === [] implique $candContacts !== []
            $action = 'a_arbitrer';
        } else {
            $action = 'mettre_a_jour';
        }
        $creerAutorise = $action === 'creer' || ($action === 'a_arbitrer' && $certains === [] && $contactsCertains === []
            && ! in_array(true, array_map(fn ($c) => $c['a_la_corbeille'], $candidats), true));
        $protegee = $retenue !== null && ($retenue['protegee'] ?? false) === true;

        return self::resultat($action === 'a_arbitrer' ? 'a_arbitrer' : 'a_valider', $action, $candidats, $candContacts, $creerAutorise, $protegee);
    }

    /**
     * @param  array<string, mixed>  $e
     * @param  list<array<string, mixed>>  $fiches
     * @param  list<string>  $partages
     * @return list<array<string, mixed>>
     */
    private static function candidatsEntreprise(array $e, array $fiches, array $partages): array
    {
        $siren = self::chiffresLuhn($e['siren'] ?? null, 9);
        $siret = self::chiffresLuhn($e['siret'] ?? null, 14);
        if ($siren === null && $siret !== null) {
            $siren = substr($siret, 0, 9);
        }

        $trouves = [];
        foreach ($fiches as $f) {
            $sirenF = self::chiffresLuhn($f['siren'] ?? null, 9);
            $siretF = self::chiffresLuhn($f['siret'] ?? null, 14);
            if ($siret !== null && $siretF === $siret) {
                $trouves[] = self::candidat($f, self::MEME_SIRET, 1.0, 'certain');
            } elseif ($siren !== null && ($sirenF === $siren || ($siretF !== null && substr($siretF, 0, 9) === $siren))) {
                // Deux SIRET connus et différents = un AUTRE établissement du même SIREN : jamais certain (arbitrage humain).
                $force = ($siret === null || $siretF === null) ? 'certain' : 'probable';
                $trouves[] = self::candidat($f, self::MEME_SIREN, 1.0, $force);
            }
        }
        if ($trouves !== []) {
            return $trouves;
        }

        $domaine = self::domaine($e['site_web'] ?? null, $partages);
        $domaine ??= self::domaine('http://' . ltrim((string) (Rapprochement::domaineEmail($e['personne']['email'] ?? null) ?? ''), '@'), $partages);
        $tels = self::telephones($e['telephone'] ?? null);
        $porteurs = array_values(array_filter($fiches, fn ($f) => $tels !== [] && array_intersect($tels, self::telephones($f['telephone'] ?? null)) !== []));
        $nom = self::normaliserNom((string) ($e['denomination'] ?? ''));
        $cp = Rapprochement::codePostal($e['code_postal'] ?? null);
        $ville = self::minuscules((string) ($e['ville'] ?? ''));

        foreach ($fiches as $f) {
            // Deux SIREN différents ne forment jamais une paire.
            if ($siren !== null && ! Rapprochement::pairePossible($siren, self::chiffresLuhn($f['siren'] ?? null, 9))) {
                continue;
            }
            $meme = ($cp !== null && $cp === Rapprochement::codePostal($f['code_postal'] ?? null))
                || ($ville !== '' && $ville === self::minuscules((string) ($f['ville'] ?? '')));
            $sim = $nom === '' ? 0.0 : self::similarite($nom, self::normaliserNom((string) ($f['nom'] ?? '')));
            if ($domaine !== null && $domaine === self::domaine($f['site_web'] ?? null, $partages)) {
                $trouves[] = self::candidat($f, self::MEME_DOMAINE, self::SCORE_DOMAINE, 'probable');
            } elseif (count($porteurs) === 1 && $porteurs[0]['id'] === $f['id'] && $porteurs[0]['entite'] === $f['entite']) {
                $trouves[] = self::candidat($f, self::MEME_TELEPHONE, self::SCORE_TELEPHONE, 'probable');
            } elseif ($meme && $sim >= self::SEUIL_NOM_FORT) {
                $trouves[] = self::candidat($f, self::NOM_VILLE_FORT, self::SCORE_NOM_FORT, 'probable');
            } elseif ($meme && $sim >= self::SEUIL_NOM_PROCHE) {
                $trouves[] = self::candidat($f, self::NOM_VILLE_PROCHE, round(0.60 + ($sim - self::SEUIL_NOM_PROCHE) / (self::SEUIL_NOM_FORT - self::SEUIL_NOM_PROCHE) * 0.20, 2), 'possible');
            } elseif (($f['entite'] ?? '') === 'media' && $sim >= self::SEUIL_MEDIA) {
                $trouves[] = self::candidat($f, self::MEDIA_NOM_PROCHE, round($sim, 2), 'possible');
            }
        }
        usort($trouves, fn ($a, $b) => [$b['score'], $a['id']] <=> [$a['score'], $b['id']]);

        return $trouves;
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  list<array<string, mixed>>  $contacts
     * @return list<array<string, mixed>>
     */
    private static function candidatsContact(array $p, array $contacts, ?int $entrepriseId, string $standard): array
    {
        $email = mb_strtolower(trim((string) ($p['email'] ?? '')));
        $tels = self::telephones($p['telephone'] ?? null);
        $standards = self::telephones($standard);
        $nom = self::normaliserNom(trim(($p['prenom'] ?? '') . ' ' . ($p['nom'] ?? '')));
        $parEmail = $email === '' ? [] : array_values(array_filter($contacts, fn ($c) => mb_strtolower(trim((string) ($c['email'] ?? ''))) === $email));

        $out = [];
        foreach ($parEmail as $c) {
            $out[] = self::candidatContact($c, count($parEmail) === 1 ? self::EMAIL_EXACT : self::EMAIL_EN_DOUBLON, 1.0, count($parEmail) === 1 ? 'certain' : 'ambigu');
        }
        if ($out !== []) {
            return $out;
        }
        $utiles = array_values(array_diff($tels, $standards));
        foreach ($contacts as $c) {
            if ($utiles !== [] && array_intersect($utiles, self::telephones($c['telephone'] ?? null)) !== []) {
                $out[] = self::candidatContact($c, self::MEME_TELEPHONE, self::SCORE_TELEPHONE, 'probable');
            } elseif ($entrepriseId !== null && $c['entreprise_id'] === $entrepriseId && $nom !== '') {
                $autre = self::normaliserNom(trim(($c['prenom'] ?? '') . ' ' . ($c['nom'] ?? '')));
                if ($autre === $nom) {
                    $out[] = self::candidatContact($c, self::MEME_NOM_PERSONNE, 0.85, 'probable');
                } elseif (self::similarite($nom, $autre) >= self::SEUIL_PERSONNE) {
                    $out[] = self::candidatContact($c, self::NOM_PERSONNE_PROCHE, 0.80, 'possible');
                }
            }
            // Même nom ailleurs, sans entreprise commune : jamais un candidat (homonymes).
        }

        return $out;
    }

    /** Similarité de trigrammes, calquée sur `pg_trgm` (mots entourés de 2 espaces avant, 1 après). */
    public static function similarite(string $a, string $b): float
    {
        $ta = self::trigrammes($a);
        $tb = self::trigrammes($b);
        if ($ta === [] || $tb === []) {
            return 0.0;
        }

        return count(array_intersect_key($ta, $tb)) / count($ta + $tb);
    }

    /** @return array<string, true> */
    private static function trigrammes(string $s): array
    {
        $t = [];
        foreach (preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
            $mot = '  ' . $mot . ' ';
            for ($i = 0, $n = mb_strlen($mot) - 2; $i < $n; $i++) {
                $t[mb_substr($mot, $i, 3)] = true;
            }
        }

        return $t;
    }

    public static function normaliserNom(string $nom): string
    {
        $s = self::minuscules($nom);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    private static function minuscules(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $t = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');

        return $t !== null ? (string) $t->transliterate($s) : $s;
    }

    /** SIREN/SIRET : chiffres seuls, longueur exacte, clé de Luhn ; sinon ignoré (jamais « deviné »). */
    public static function chiffresLuhn(mixed $v, int $longueur): ?string
    {
        $d = (string) preg_replace('/\D/', '', (string) $v);
        if (strlen($d) !== $longueur) {
            return null;
        }
        $somme = 0;
        foreach (array_reverse(str_split($d)) as $i => $c) {
            $n = (int) $c;
            if ($i % 2 === 1) {
                $n *= 2;
                $n -= $n > 9 ? 9 : 0;
            }
            $somme += $n;
        }

        return $somme % 10 === 0 ? $d : null;
    }

    /** @param list<string> $partages */
    private static function domaine(mixed $site, array $partages): ?string
    {
        $d = Rapprochement::domaineSite(is_string($site) ? $site : null);
        if ($d === null || in_array($d, Rapprochement::DOMAINES_MESSAGERIE, true) || in_array($d, $partages, true)) {
            return null;
        }

        return $d;
    }

    /** @return list<string> */
    private static function telephones(mixed $t): array
    {
        return ListeSuppression::variantesTelephone((string) $t);
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private static function candidat(array $f, string $motif, float $score, string $force): array
    {
        return ['entite' => (string) ($f['entite'] ?? 'entreprise'), 'id' => (int) $f['id'], 'motif' => $motif, 'score' => $score,
            'force' => $force, 'a_la_corbeille' => (bool) ($f['a_la_corbeille'] ?? false), 'protegee' => (bool) ($f['protegee'] ?? false)];
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private static function candidatContact(array $c, string $motif, float $score, string $force): array
    {
        return ['entite' => 'personne', 'id' => (int) $c['id'], 'entreprise_id' => isset($c['entreprise_id']) ? (int) $c['entreprise_id'] : null,
            'motif' => $motif, 'score' => $score, 'force' => $force, 'a_la_corbeille' => (bool) ($c['a_la_corbeille'] ?? false)];
    }

    /**
     * @param  list<array<string, mixed>>  $cand
     * @param  list<array<string, mixed>>  $contacts
     * @return array{statut: string, action_proposee: ?string, candidats: list<array<string, mixed>>, contacts: list<array<string, mixed>>, creer_autorise: bool, fiche_protegee: bool, empreinte: string}
     */
    private static function resultat(string $statut, ?string $action, array $cand, array $contacts, bool $creer, bool $protegee): array
    {
        return ['statut' => $statut, 'action_proposee' => $action, 'candidats' => $cand, 'contacts' => $contacts,
            'creer_autorise' => $creer, 'fiche_protegee' => $protegee,
            'empreinte' => sha1((string) json_encode([$cand, $contacts]))];
    }
}
