<?php

namespace App\Envoi\Information;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Ingest\DementiPresentation;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Telephone\NumerosDuChamp;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Gardes\RessembleAUnRefus;
use App\Envoi\Sequence\Fiche;
use App\Envoi\Sequence\Inscriptions;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Qui peut recevoir le message d'information : ce que la porte `EnvoiAutorise` ne dit pas. S'y AJOUTE toujours la porte elle-même.
 * Relu au dernier moment par le séquenceur, avec les mêmes règles qu'à la mise en file. LECTURE SEULE. Aucune exception attrapée : une
 * lecture impossible ne laisse rien partir. Dans le doute, la personne reste fermée.
 */
final class EligibiliteInformation
{
    public const DEJA_INFORME = 'deja_informe';

    public const DANS_LES_TEMPS = 'information_sans_objet_moins_de_30_jours';

    public const TROP_ANCIENNE = 'plus_de_trois_ans_sans_echange';

    public const ADRESSE_GENERIQUE = 'adresse_generique';

    public const ADRESSE_DOUTEUSE = 'adresse_deduite';

    public const SOURCE_INCONNUE = 'source_inconnue';

    public const TRANSMISSION_NON_VALIDEE = 'transmission_non_validee';

    public const COMMERCIAL_COLLECTE = 'commercial_collecte_sur_annonces';

    public const NE_PAS_DEMARCHER = 'entreprise_a_ne_pas_demarcher';

    public const OPPOSE = 'oppose';

    public const DEJA_DESTINATAIRE = 'message_deja_prevu_ou_envoye';

    /** Marques posées sur une fiche par un refus. */
    private const MARQUES = ['mis_a_l_ecart_le', 'opposition_presse_le', 'telephone_ecarte_le', DementiPresentation::MARQUE];

    /**
     * @param  ?string  $inscriptionId  l'inscription en cours de départ, à ne pas prendre pour un doublon
     * @return array{motif: ?string, source: ?string} `source` : ce que la personne lira ; toujours présente quand `motif` est nul
     */
    public function examiner(string $ws, Fiche $f, DateTimeImmutable $maintenant, ?string $inscriptionId = null): array
    {
        $c = $f->contactId === null ? null : $this->contact($ws, $f->contactId); // adresse générale : aucune personne à informer
        $origines = $c === null ? [] : self::origines($c);
        $source = MessageInformation::source($origines);

        return ['motif' => $c === null ? self::SOURCE_INCONNUE : $this->motif($ws, $f, $c, $source, $maintenant, $inscriptionId), 'source' => $source];
    }

    private function motif(string $ws, Fiche $f, \stdClass $c, ?string $source, DateTimeImmutable $maintenant, ?string $inscriptionId): ?string
    {
        if ($f->exclusion !== null) {
            return $f->exclusion;
        }
        if ($f->premiereInfoLe !== null || in_array(true, array_column($f->occurrences, 'deja_informe'), true)) {
            return self::DEJA_INFORME;
        }
        if ($f->collecteeLe === null) {
            return EnvoiAutorise::ART14_DATE_INCONNUE;
        }
        // Contact transmis par un tiers : à informer sans attendre, mais après la décision d'un humain.
        if (! $c->tiers && ! EnvoiAutorise::informationTardive($f->collecteeLe, $maintenant)) {
            return self::DANS_LES_TEMPS;
        }
        if ($c->tiers && ! $c->tiers_valide) {
            return self::TRANSMISSION_NON_VALIDEE;
        }
        $limite = $maintenant->modify('-3 years');
        if ($f->collecteeLe < $limite && ($c->echange_le === null || new DateTimeImmutable((string) $c->echange_le) < $limite)) {
            return self::TROP_ANCIENNE;
        }
        if (QualificationEmail::type($f->email) !== 'nominatif') {
            return self::ADRESSE_GENERIQUE;
        }
        if ($c->construite) {
            return self::ADRESSE_DOUTEUSE; // construite d'après d'autres adresses, jamais lue quelque part
        }
        $numeros = NumerosDuChamp::lire((string) $c->phone);
        if ($this->commercialCollecte($ws, $f->email, $numeros)) {
            return self::COMMERCIAL_COLLECTE;
        }
        if ($source === null) {
            return self::SOURCE_INCONNUE;
        }
        if ($c->marque || $this->opposePartout($f, $numeros)) {
            return self::OPPOSE;
        }
        if ($f->siren !== null && NePasDemarcher::exclues($ws, [$f->siren]) !== []) {
            return self::NE_PAS_DEMARCHER;
        }

        return $this->dejaDestinataire($ws, $f, $inscriptionId) ? self::DEJA_DESTINATAIRE : null;
    }

    private function contact(string $ws, int $id): ?\stdClass
    {
        $marques = implode(' OR ', array_map(static fn (string $m): string => "c.metadata ->> '{$m}' IS NOT NULL", self::MARQUES));
        $l = DB::selectOne(
            'SELECT c.discovery_source, c.sources::text AS sources, c.phone, ' . AdresseConstruite::sql('c') . " AS construite, c.dernier_echange_initiative_at AS echange_le, ({$marques}) AS marque,
                    " . ProvenanceTiers::transmisSql('c') . " AS tiers,
                    EXISTS (SELECT 1 FROM contacts_provenances_tiers p JOIN reseau_enrichissements r ON r.workspace_id = p.workspace_id AND r.subject_ref = p.reference_externe
                             WHERE p.workspace_id = c.workspace_id AND p.contact_id = c.id AND r.statut = 'validee') AS tiers_valide
               FROM contacts c WHERE c.workspace_id = ? AND c.id = ? AND c.deleted_at IS NULL",
            [$ws, $id],
        );

        return $l instanceof \stdClass ? $l : null;
    }

    /** @return list<string> toutes les origines de la fiche */
    private static function origines(\stdClass $c): array
    {
        $sources = json_decode((string) $c->sources, true);
        $sources = is_array($sources) ? array_map(static fn (mixed $s): string => is_string($s) ? $s : '', array_values($sources)) : [''];
        $decouverte = trim((string) $c->discovery_source);
        if ($decouverte !== '') {
            $sources[] = $decouverte;
        }
        if ($c->tiers) {
            $sources[] = MessageInformation::TIERS;
        }

        return array_values(array_unique($sources));
    }

    /**
     * Commercial collecté sur un site d'annonces : jamais de message (notice publique). Il n'est pas dans `contacts` ; une fiche qui partage
     * son numéro ou son adresse est tenue pour la sienne.
     *
     * @param  list<string>  $numeros
     */
    private function commercialCollecte(string $ws, string $email, array $numeros): bool
    {
        return DB::table('commerciaux_collectes')->where('workspace_id', $ws)
            ->where(fn ($q) => $q->whereIn('telephone', $numeros)->orWhereIn('email_empreinte', self::empreintes($email)))->exists();
    }

    /**
     * Opposition à quelque titre que ce soit : toutes les portées (`opt_out`, listes de suppression), et les registres de TOUS les espaces.
     *
     * @param  list<string>  $numeros
     */
    private function opposePartout(Fiche $f, array $numeros): bool
    {
        $empreintes = self::empreintes($f->email);
        if (DB::table('opt_out')->whereIn('email_hash', $empreintes)->exists() || DB::table('email_suppressions')->whereIn('email_hash', $empreintes)->exists()) {
            return true;
        }
        $formes = FormesAdresse::toutesCasses(FormesAdresse::variantes($f->email));
        $liens = array_column($f->occurrences, 'linkedin_url');

        return self::dansUnEspace(static fn (string $espace): bool => app(StatutOpposition::class)->pourLignes($espace, [['email' => $f->email, 'siren' => $f->siren]])[0]['opposee']
            || app(StatutOpposition::class)->liensRefuses($espace, $liens) !== []
            || DB::table('rgpd_requests')->where('workspace_id', $espace)->whereIn('status', ['pending', 'processing'])->whereIn('subject_email', $formes)->exists()
            || ($numeros !== [] && NumeroOppose::parmi($espace, $numeros)));
    }

    /**
     * Une autre inscription d'information existe pour ce contact ou cette adresse, quel qu'en soit l'état : un seul message, jamais relancé.
     * Seule exception : celle de ce contact, retenue sur un doute d'identité levé depuis. Son message n'est jamais parti.
     */
    public function dejaDestinataire(string $ws, Fiche $f, ?string $sauf = null): bool
    {
        $empreintes = self::empreintes($f->email);
        // Seule une inscription à son adresse actuelle peut reprendre.
        $contact = $f->contactId;
        $retenue = $sauf !== null || $contact === null ? null : Inscriptions::retenuesParDoute($ws)->where('i.sequence_id', MessageInformation::sequence($ws))->where('i.contact_id', $contact)
            ->where('i.empreinte_adresse', ListeSuppression::empreinte($f->email))->value('i.id');
        if ($contact !== null && $retenue !== null && RessembleAUnRefus::lire($ws, [$contact])->retenus([$contact]) === []) {
            $sauf = (string) $retenue;
        }

        return self::dansUnEspace(static fn (string $espace): bool => DB::table('envoi_inscriptions')->where('workspace_id', $espace)
            ->where('sequence_id', MessageInformation::sequence($espace))->when($sauf !== null, fn ($q) => $q->where('id', '<>', $sauf))
            ->where(fn ($q) => $q->whereIn('empreinte_adresse', $empreintes)->when($espace === $ws && $contact !== null, fn ($q) => $q->orWhere('contact_id', $contact)))->exists());
    }

    /**
     * Un message d'information est parti à cette adresse, par n'importe quelle fiche de n'importe quel espace, et la prospection n'est pas encore
     * ouverte : 15 jours pas passés, ou livraison pas prouvée. UNE requête, sans changer d'espace. Aucune exception attrapée.
     */
    public function informationRecente(string $email, DateTimeImmutable $maintenant): bool
    {
        $l = DB::selectOne('SELECT public.envoi_information_ferme(?::text[], ?::timestamptz) AS ferme', ['{' . implode(',', self::empreintes($email)) . '}', $maintenant->format('c')]);

        return $l === null || $l->ferme !== false;
    }

    /**
     * Deux mises en file de la même adresse, même de deux espaces, passent l'une après l'autre. À prendre DANS une transaction, avant
     * `dejaDestinataire`.
     */
    public static function verrouiller(string $email): void
    {
        // La forme la plus réduite (sans alias) : « x+a@ » et « x@ » prennent le même verrou.
        $formes = FormesAdresse::variantes($email);
        usort($formes, static fn (string $a, string $b): int => [strlen($a), $a] <=> [strlen($b), $b]);
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_information|' . ListeSuppression::empreinte($formes[0])]);
    }

    /** @return list<string> l'adresse sous toutes ses formes */
    private static function empreintes(string $email): array
    {
        return array_values(array_unique(array_map(ListeSuppression::empreinte(...), FormesAdresse::variantes($email))));
    }

    /**
     * Vrai si c'est vrai d'UN espace, corbeille comprise ; chacun est lu sous son propre contexte (cloisonnement).
     *
     * @param  \Closure(string): bool  $question
     */
    private static function dansUnEspace(\Closure $question): bool
    {
        foreach (DB::select('SELECT id FROM workspaces ORDER BY id') as $l) {
            if (WorkspaceContext::run((string) $l->id, static fn (): bool => $question((string) $l->id))) {
                return true;
            }
        }

        return false;
    }
}
