<?php

namespace App\Envoi\Campagnes;

use App\Crm\Campagnes\GardePresse;
use App\Crm\Doublons\AdressesPartagees;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\PorteursAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Propositions\Propositions;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\QuarantaineSite;
use App\Envoi\Gardes\AdressesClientes;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\MemeEntreprise;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Envoi\Verdicts\VerdictAdresse;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;

/**
 * L'adresse générale d'un lot de fiches : laquelle peut recevoir le message unique, et ce que les personnes de la fiche (et des fiches
 * fusionnées avec elle) permettent. LECTURE SEULE, à appeler dans le contexte de l'espace ; aucune exception attrapée.
 *
 *  - `adresse` : `companies.email_generic`, seulement si elle est de la liste blanche (`RepliGenerique::admise`), vérifiée valide, hors
 *    quarantaine, hors OpenStreetMap, hors messagerie grand public et d'origine CONNUE ({@see self::source()}). Sinon null.
 *  - `inenvoyables` : les adresses générales de ses contacts que le départ refuserait (invalide, marquée personnelle, profil qui a refusé,
 *    transmise par un tiers sans information suffisante) ou de la presse : jamais retenues, sinon le message unique serait inscrit puis perdu.
 *  - `barree` : une personne nommée est en corbeille, a refusé, a une demande en cours, est cliente ou de la presse : jamais d'adresse
 *    générale, même si cette personne n'est plus joignable.
 *  - `refusees` : les autres adresses générales de ses contacts qui ont refusé (ou clientes, en demande, de presse) : elles ferment aussi
 *    toute adresse différente d'elles (celle-là est écartée, et comptée, par la sélection).
 *  - `vivantes` : les personnes nommées à qui l'on pourrait encore écrire un jour (à vérifier comprise). Une personne sans adresse,
 *    invalide, risquée, construite ou en rebond n'en est pas. Une personne en quarantaine en reste une : le départ s'arrête encore à elle.
 */
final class AdresseGeneraleFiche
{
    /** Origine notée sur la fiche => ce que la personne lit. Liste fermée : une origine absente d'ici est inconnue, aucun message. */
    private const SOURCES = [
        EmailSiteVerifie::ORIGINE => 'le site Internet de votre entreprise',
        Propositions::ORIGINE_ANNUAIRE => 'un annuaire public',
    ];

    /** La phrase « D'où vient cette adresse », ou null si l'origine est inconnue. */
    public static function source(?string $origine): ?string
    {
        return self::SOURCES[(string) $origine] ?? null;
    }

    /**
     * @param  list<int>  $entreprises
     * @param  array<int, mixed>  $supposees  MESURE seulement : fiches (en clés) jugées comme si leur origine était le site vérifié
     * @return array<int, array{adresse: ?string, barree: bool, vivantes: list<int>, refusees: list<string>, inenvoyables: list<string>, siren: ?string, noms: list<?string>, sites: list<?string>, presse: bool, client: bool}>
     */
    public static function juger(string $ws, array $entreprises, array $supposees = []): array
    {
        if ($entreprises === []) {
            return [];
        }
        $sortie = [];
        $admises = []; // entreprises dont l'adresse reste à passer à la quarantaine
        foreach (DB::select(
            "SELECT o.id, o.siren, o.denomination, o.enseigne, o.website, btrim(o.email_generic::text) AS email, split_part(o.email_generic, '@', 2) AS domaine_general,
                    o.signals -> 'email_generic_verification' AS verification, o.metadata ->> 'email_source' AS source, o.field_origins ->> 'email_generic' AS origine,
                    NOT " . GardePresse::conditionSql('o.id') . ' AS presse, (o.lifecycle_stage IS NOT DISTINCT FROM ?) AS client
               FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id = ANY(?::bigint[])',
            [AdressesClientes::ETAPE, $ws, self::tableau($entreprises)],
        ) as $f) {
            $email = (string) $f->email;
            $origine = isset($supposees[(int) $f->id]) ? EmailSiteVerifie::ORIGINE : $f->origine;
            // `filter_var` : la porte refuse pour de bon une adresse mal écrite (domaine accentué, point final), le message unique serait perdu.
            $admise = RepliGenerique::admise($email) && filter_var(QualificationEmail::normaliser($email), FILTER_VALIDATE_EMAIL) !== false && $f->source !== 'osm' && $f->origine !== 'osm' && ! EnvoiAutorise::estWebmail($email) && self::source($origine) !== null
                && VerificationEmail::statutDe(json_decode((string) $f->verification, true), $email) === VerificationEmail::VALIDE;
            if ($admise) {
                $admises[] = (int) $f->id;
            }
            $sortie[(int) $f->id] = ['adresse' => $admise ? $email : null, 'barree' => false, 'vivantes' => [], 'refusees' => [], 'inenvoyables' => [], 'siren' => $f->siren === null ? null : (string) $f->siren,
                'noms' => [$f->denomination, $f->enseigne], 'sites' => [$f->website, $f->domaine_general], 'presse' => (bool) $f->presse, 'client' => (bool) $f->client];
        }
        if ($admises !== []) { // lue seulement s'il y a une adresse à juger
            $quarantaine = array_column(DB::select(
                'SELECT o.id FROM companies o WHERE o.workspace_id = ? AND o.id = ANY(?::bigint[]) AND ' . QuarantaineSite::generiqueSql('o'),
                [$ws, self::tableau($admises)],
            ), 'id', 'id');
            foreach ($sortie as $id => $fiche) {
                if (isset($quarantaine[$id])) {
                    $sortie[$id] = ['adresse' => null] + $fiche;
                }
            }
        }

        return self::avecPersonnes($ws, $sortie);
    }

    /**
     * UNE ADRESSE, UNE FOIS À VIE : parmi ces adresses, celles qui ont déjà eu une inscription d'adresse générale (tous statuts),
     * ou un message parti ou réservé (hors message d'information), quelle que soit la fiche. La règle de l'entreprise s'y ajoute.
     * Chaque adresse est cherchée sous toutes ses écritures ({@see FormesAdresse}) : l'empreinte gardée est celle de l'écriture d'alors.
     *
     * @param  list<string>  $emails
     * @param  string|null  $sauf  l'inscription jugée au départ, qui ne compte pas contre elle-même
     * @return array<string, true> empreintes des adresses DEMANDÉES
     */
    public static function dejaEcrites(string $ws, array $emails, ?string $sauf = null): array
    {
        if ($emails === []) {
            return [];
        }
        $demandees = []; // empreinte d'une écriture => empreintes demandées
        foreach ($emails as $email) {
            foreach (FormesAdresse::variantes($email) as $forme) {
                foreach ([$forme, $forme . '.'] as $ecriture) {
                    $demandees[ListeSuppression::empreinte($ecriture)][ListeSuppression::empreinte($email)] = true;
                }
            }
        }
        $empreintes = self::tableau(array_keys($demandees));
        $sortie = [];
        foreach (DB::select(
            'SELECT DISTINCT i.empreinte_adresse AS h FROM envoi_inscriptions i
              WHERE i.workspace_id = ? AND i.empreinte_adresse = ANY(?::bpchar[])' . ($sauf === null ? '' : ' AND i.id <> ?::uuid') . "
                AND (i.repli_generique OR (i.sequence_id <> ?::uuid AND EXISTS (SELECT 1 FROM envoi_messages m
                     WHERE m.workspace_id = i.workspace_id AND m.inscription_id = i.id AND m.statut IN ('envoye', 'reserve'))))",
            [$ws, $empreintes, ...($sauf === null ? [] : [$sauf]), MessageInformation::sequence($ws)],
        ) as $r) {
            $sortie += $demandees[trim((string) $r->h)] ?? [];
        }

        return $sortie;
    }

    /**
     * Parmi ces adresses, celles que plusieurs entreprises portent (sur la fiche ou par un contact), ou qu'un cabinet comptable ou une
     * domiciliation partage. Des fiches fusionnées sont la même entreprise. Deux écritures d'une même adresse
     * (casse, espaces, point final, domaine accentué) comptent pour une ; un alias reste une autre adresse.
     *
     * @param  list<string>  $emails
     * @return array<string, true> adresses normalisées
     */
    public static function partagees(string $ws, array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $demandees = []; // écriture => adresses demandées, normalisées
        foreach ($emails as $email) {
            foreach (self::ecritures($email) as $forme) {
                $demandees[$forme][QualificationEmail::normaliser($email)] = true;
            }
        }
        // Sous la sécurité par espace, une égalité d'adresse ne passe pas par un index : la fonction trouve les fiches candidates (toute écriture
        // de ces adresses), et elles seules sont relues. Hors du contexte de l'espace, elle ne rendrait rien : il est posé.
        $lignes = PorteursAdresse::dansLEspace($ws, static fn (): array => DB::select(
            'WITH f AS MATERIALIZED (SELECT genre, id FROM public.fiches_a_l_adresse(?::uuid, ARRAY(SELECT ' . FormesAdresse::sansAliasSql('a') . ' FROM unnest(?::text[]) a)))
             SELECT c.company_id AS e, c.email::text AS adresse FROM contacts c
              WHERE c.workspace_id = ? AND c.id = ANY(ARRAY(SELECT id FROM f WHERE genre = \'contacts\')) AND c.deleted_at IS NULL AND c.company_id IS NOT NULL
             UNION ALL
             SELECT o.id, o.email_generic::text FROM companies o
              WHERE o.workspace_id = ? AND o.id = ANY(ARRAY(SELECT id FROM f WHERE genre = \'companies\')) AND o.deleted_at IS NULL',
            [$ws, self::tableau(array_map(strval(...), array_keys($demandees))), $ws, $ws],
        ));
        $porteurs = [];
        foreach ($lignes as $l) {
            foreach (self::ecritures((string) $l->adresse) as $forme) {
                foreach (array_keys($demandees[$forme] ?? []) as $adresse) {
                    $porteurs[$adresse][(int) $l->e] = true;
                }
            }
        }
        $sortie = [];
        foreach ($porteurs as $adresse => $fiches) {
            if (count($fiches) > 1 && array_diff_key($fiches, array_flip(MemeEntreprise::de($ws, (int) array_key_first($fiches)))) !== []) {
                $sortie[(string) $adresse] = true;
            }
        }
        foreach (array_keys(AdressesPartagees::exclues($ws, $emails)) as $adresse) {
            $sortie[QualificationEmail::normaliser((string) $adresse)] = true;
        }

        return $sortie;
    }

    /**
     * @param  array<int, array{adresse: ?string, barree: bool, vivantes: list<int>, refusees: list<string>, inenvoyables: list<string>, siren: ?string, noms: list<?string>, sites: list<?string>, presse: bool, client: bool}>  $fiches
     * @return array<int, array{adresse: ?string, barree: bool, vivantes: list<int>, refusees: list<string>, inenvoyables: list<string>, siren: ?string, noms: list<?string>, sites: list<?string>, presse: bool, client: bool}>
     */
    private static function avecPersonnes(string $ws, array $fiches): array
    {
        $familles = MemeEntreprise::parMembre($ws, array_keys($fiches));
        if ($familles === []) {
            return $fiches;
        }
        $personnes = DB::select(
            'SELECT c.id, c.company_id, c.email::text AS email, c.email_status, c.linkedin_url, (c.metadata ->> \'email_nature\') AS nature, (c.deleted_at IS NOT NULL) AS corbeille,
                    ' . GardePresse::estContactPresseSql('c') . ' AS presse, ' . AdresseConstruite::jamaisLueSql('c') . ' AS jamais_lue,
                    ' . ProvenanceTiers::informationInsuffisanteSql('c') . ' AS tiers_non_informe
               FROM contacts c WHERE c.workspace_id = ? AND c.company_id = ANY(?::bigint[]) ORDER BY c.id',
            [$ws, self::tableau(array_keys($familles))],
        );
        $lignes = [];
        foreach ($personnes as $p) {
            if (trim((string) $p->email) !== '') {
                $lignes['c' . $p->id] = ['email' => (string) $p->email, 'siren' => null];
            }
        }
        $adresses = array_values(array_unique(array_column($lignes, 'email')));
        $opposition = new StatutOpposition;
        $tout = $lignes === [] ? [] : $opposition->pourLignes($ws, $lignes);
        $refus = $lignes === [] ? [] : $opposition->pourLignes($ws, $lignes, sansRebondsDurs: true);
        $profils = $opposition->liensRefuses($ws, array_column($personnes, 'linkedin_url', 'id'));
        $rgpd = [];
        if ($adresses !== []) {
            $formes = array_merge(...array_map(FormesAdresse::variantes(...), $adresses));
            foreach (DB::select(
                "SELECT DISTINCT subject_email::text AS adresse FROM rgpd_requests WHERE workspace_id = ? AND status IN ('pending','processing') AND subject_email = ANY(?::citext[])",
                [$ws, self::tableau(FormesAdresse::toutesCasses(array_values(array_unique($formes))))],
            ) as $r) {
                $rgpd[mb_strtolower((string) $r->adresse)] = true;
            }
        }
        $clientes = AdressesClientes::parmi($ws, $adresses);
        $verdicts = $adresses === [] ? [] : PreparationVerdicts::derniers($ws, array_values(array_unique(array_map(ListeSuppression::empreinte(...), $adresses))));

        // Contacts à adresse générale vivants : ceux que leur statut ou une vérification dit invalides, par la règle du départ.
        $generaux = [];
        foreach ($personnes as $p) {
            if (! $p->corbeille && trim((string) $p->email) !== '' && QualificationEmail::type(trim((string) $p->email)) !== 'nominatif') {
                $generaux[] = (int) $p->id;
            }
        }
        $generauxInvalides = $generaux === [] ? [] : array_flip(array_keys((new LecteurFicheDb)->sansVerification($ws, $generaux), 'invalide', true));

        foreach ($personnes as $p) {
            $email = trim((string) $p->email);
            $nommee = $email === '' || QualificationEmail::type($email) === 'nominatif';
            $cle = 'c' . $p->id;
            $refusee = $p->presse || isset($profils[(int) $p->id]) || ($email !== '' && (($refus[$cle]['opposee'] ?? true)
                || isset($clientes[(string) $p->email]) || array_intersect(FormesAdresse::variantes($email), array_keys($rgpd)) !== []));
            $verdict = $email === '' ? null : ($verdicts[ListeSuppression::empreinte($email)] ?? null);
            $morte = $p->corbeille || $email === '' || in_array($p->email_status, ['invalid', 'disposable'], true) || $p->jamais_lue
                || ($tout[$cle]['opposee'] ?? true)
                || $verdict?->verdict === VerdictAdresse::INVALIDE || ($verdict?->verdict === VerdictAdresse::RISQUE && $verdict->motif !== 'generique');
            foreach ($familles[(int) $p->company_id] as $demandee) {
                if (! isset($fiches[$demandee])) {
                    continue;
                }
                $fiches[$demandee]['barree'] = $fiches[$demandee]['barree'] || ($nommee && ($p->corbeille || $refusee));
                if (! $nommee && ! $p->corbeille && ($p->presse || $p->tiers_non_informe || $p->nature === 'perso' || isset($profils[(int) $p->id]) || isset($generauxInvalides[(int) $p->id]))) {
                    $fiches[$demandee]['inenvoyables'][] = QualificationEmail::normaliser($email);
                }
                if (! $nommee && $refusee) {
                    $fiches[$demandee]['refusees'][] = QualificationEmail::normaliser($email);
                }
                if ($nommee && ! $morte) {
                    $fiches[$demandee]['vivantes'][] = (int) $p->id;
                }
            }
        }

        foreach ($fiches as $id => $f) {
            if ($f['adresse'] !== null && in_array(QualificationEmail::normaliser($f['adresse']), $f['inenvoyables'], true)) {
                $fiches[$id] = ['adresse' => null] + $f;
            }
        }

        // Une adresse que sa fiche dit invalide est morte : même lecture que la préparation.
        $vivantes = array_values(array_unique(array_merge([], ...array_column($fiches, 'vivantes'))));
        $invalides = $vivantes === [] ? [] : array_keys((new LecteurFicheDb)->sansVerification($ws, $vivantes), 'invalide', true);

        return $invalides === [] ? $fiches
            : array_map(static fn (array $f): array => ['vivantes' => array_values(array_diff($f['vivantes'], $invalides))] + $f, $fiches);
    }

    /**
     * Les écritures d'une même adresse, sans espace ni point final ; l'alias n'est pas retiré.
     *
     * @return list<string>
     */
    private static function ecritures(string $email): array
    {
        $formes = array_map(static fn (string $f): string => rtrim($f, '.'), FormesAdresse::variantes($email));
        $locale = strstr((string) preg_replace('/\s+/u', '', mb_strtolower($email)), '@', true);

        return array_values(array_unique(array_filter($formes, static fn (string $f): bool => strstr($f, '@', true) === $locale)));
    }

    /** @param list<int|string> $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (int|string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"', $valeurs)) . '}';
    }
}
