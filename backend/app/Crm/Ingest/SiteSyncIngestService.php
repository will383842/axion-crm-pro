<?php

namespace App\Crm\Ingest;

use App\Crm\Doublons\FichesVues;
use App\Crm\Doublons\VerrousContacts;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Referentiels\Classement;
use App\Crm\Relations\PromotionRelation;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Taxonomy;
use App\Services\Rgpd\GdprErasureService;
use App\Support\WorkspaceContext;
use Database\Seeders\GovernedTagsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FUNNEL D'INGESTION UNIQUE des événements du site (lot L2).
 *
 * Ordre d'application, identique pour TOUS les événements — c'est ce qui rend
 * le comportement prévisible et testable :
 *
 *   1. univers (business / vivier) et workspace de destination ;
 *   2. garde CANDIDATS : pas de consentement v2, pas de fiche vivier ;
 *   3. IDEMPOTENCE : l'événement a-t-il déjà été ingéré (`activities.external_ref`) ?
 *   4. OPPOSITION : la personne s'est-elle opposée dans cet univers ?
 *      (anti-réinsertion : le hash survit à l'effacement) ;
 *   5. DÉDUPLICATION : `external_ref` → `person_key` → email → nom+entreprise ;
 *   6. écriture « le DÉCLARÉ gagne » + `field_origins` ;
 *   7. tags gouvernés (jamais créés à la volée hors référentiel) ;
 *   8. timeline `activities`.
 *
 * Tout se déroule dans UNE transaction et sous le contexte workspace
 * (`WorkspaceContext::run`) : sans contexte, les policies RLS strictes du lot
 * L0 rendraient les écritures invisibles ou refusées — silencieusement.
 */
final class SiteSyncIngestService
{
    /**
     * Namespaces dont les valeurs ne sont PAS énumérables (elles dérivent des
     * données : département, code NAF, offre publiée, zone saisie). Leur
     * gouvernance est le namespace lui-même, pas une liste — ils peuvent donc
     * être créés à la demande. Tous les autres tags doivent préexister dans le
     * référentiel versionné.
     *
     * @var list<string>
     */
    private const DERIVABLE_TAG_NAMESPACES = ['geo', 'sect', 'cand-offre', 'cand-zone'];

    public function __construct(
        private readonly SiteSyncClassifier $classifier,
        private readonly ContactUpserter $contacts,
        private readonly PersonnesIngestService $personnes,
        private readonly DossierClientIngest $dossiers,
        private readonly LimiteOrigines $limiteOrigines,
        private readonly EcartsReseauApporteur $ecartsReseau,
        private readonly GdprErasureService $oppositions,
    ) {}

    public function ingest(SiteSyncEvent $event): IngestOutcome
    {
        $universe = $this->classifier->universe($event);

        if ($universe === 'vivier') {
            if (! $this->flag('candidates_enabled')) {
                throw SiteSyncRejection::unavailable(
                    'candidates_ingest_disabled',
                    'Les flux candidats sont fermés (CRM_INGEST_CANDIDATES_ENABLED). La ligne reste en attente côté site.',
                );
            }
            $this->assertCandidateConsentV2($event);
        }

        // Lot L4-C — les deux types nés avec la table `personnes` n'ont AUCUN
        // chemin historique : drapeau fermé, on les refuse TEMPORAIREMENT (503)
        // pour que l'outbox du site les garde en attente, au lieu de les
        // laisser tomber dans l'arbitrage avec l'adresse en clair.
        if (in_array($event->eventType, Taxonomy::PERSONNES_EVENT_TYPES_SANS_CHEMIN_HISTORIQUE, true)
            && ! PersonnesIngestService::drapeauOuvert()) {
            throw SiteSyncRejection::unavailable(
                'personnes_ingest_disabled',
                'Le flux « personnes » (lettre et guide) est fermé (CRM_INGEST_PERSONNES_ENABLED). La ligne reste en attente côté site.',
            );
        }

        // Synchro du dossier client de la console (25/10/2026) — drapeau
        // fermé : 503, la ligne reste en attente côté site, rien n'est perdu.
        // Le drapeau s'ouvre APRÈS `migrate` (colonnes `console_*`).
        if ($event->eventType === DossierClient::EVENT_TYPE && ! DossierClientIngest::drapeauOuvert()) {
            throw SiteSyncRejection::unavailable(
                'dossier_ingest_disabled',
                'La synchro du dossier client est fermée (CRM_INGEST_DOSSIER_ENABLED). La ligne reste en attente côté site.',
            );
        }

        $workspaceId = $this->resolveWorkspaceId($universe);

        // Créées hors de la transaction : annulée par un interblocage, une opposition est rejouée entière sans oublier une fiche déjà vue.
        [$vues, $transmissions] = [new FichesVues, new TransmissionsDuDemandeur(opposition: true)];
        $geste = fn (): IngestOutcome => WorkspaceContext::run(
            $workspaceId,
            fn (): IngestOutcome => DB::transaction(fn (): IngestOutcome => $this->apply($event, $universe, $workspaceId, $vues, $transmissions)),
        );

        return $this->adresseOpposee($event, $universe) === null ? $geste() : VerrousContacts::rejouer($geste);
    }

    /**
     * L'adresse d'une opposition GÉNÉRALE (art. 21) : elle ferme aussi les numéros de la personne. Null pour tout le reste : la portée « vivier » ou
     * « réseau », et le désabonnement de la seule lettre, même interrupteur « personnes » fermé.
     */
    private function adresseOpposee(SiteSyncEvent $event, string $universe): ?string
    {
        $generale = $this->personnes->prendEnCharge($event)
            ? $event->contenusAccords?->oppose() === true
            : $this->isOppositionEvent($event) && $this->oppositionScope($event, $universe) === 'business' && ! PersonnesIngestService::estDesabonnementLettre($event);

        return $generale ? $event->email() : null;
    }

    /**
     * GARDE CANDIDATS — la règle la plus dure du lot.
     *
     * Les textes de consentement v1 ne couvrent QUE l'étude de la candidature
     * en cours : ni la conservation en vivier, ni le transfert vers un outil
     * CRM. Une fiche candidat qui n'en porte pas la version v2 n'a donc AUCUNE
     * base pour exister ici. Ce n'est pas une préférence de configuration :
     * même avec `CRM_INGEST_CANDIDATES_ENABLED=true`, elle est REJETÉE.
     */
    private function assertCandidateConsentV2(SiteSyncEvent $event): void
    {
        $version = $event->consentVersion();

        if ($version === null || ! in_array($version, Taxonomy::CANDIDATE_CONSENT_VERSIONS_V2, true)) {
            throw SiteSyncRejection::invalid(
                'candidate_consent_v2_required',
                'Fiche candidat refusée : consentement v2 requis (' . implode(' | ', Taxonomy::CANDIDATE_CONSENT_VERSIONS_V2) . '), reçu : ' . ($version ?? 'aucun') . '.',
                ['received_consent_version' => $version],
            );
        }
    }

    private function apply(SiteSyncEvent $event, string $universe, string $workspaceId, FichesVues $vues, TransmissionsDuDemandeur $transmissions): IngestOutcome
    {
        $activityRef = 'site:event:' . $event->eventId;

        $already = DB::table('activities')
            ->where('workspace_id', $workspaceId)
            ->where('external_ref', $activityRef)
            ->first();

        if ($already !== null) {
            // Rejouer un événement (retry de l'outbox, rattrapage du batch)
            // ne doit RIEN créer ni modifier.
            return new IngestOutcome(
                status: IngestOutcome::IDEMPOTENT,
                subjectType: is_string($already->subject_type ?? null) ? $already->subject_type : null,
                subjectId: is_numeric($already->subject_id ?? null) ? (int) $already->subject_id : null,
                activityId: (int) $already->id,
            );
        }

        // Les numéros d'abord : ce geste prend ses verrous (décisions, adresse, fiches) avant toute autre écriture, comme à la console.
        $opposee = $this->adresseOpposee($event, $universe);
        if ($opposee !== null) {
            EmpreinteTelephone::exigerCle(); // absente : l'erreur remonte, rien n'est écrit, le site renverra
            $this->oppositions->opposerDepuisLeSite($opposee, $vues, $transmissions);
        }
        $resultat = $this->appliquer($event, $universe, $workspaceId, $activityRef);
        // L'adresse est maintenant au registre : ses transmissions en attente sont refusées, sans attendre que quelqu'un essaie de les valider.
        $opposee === null || $transmissions->refuserEnFile();

        return $resultat;
    }

    private function appliquer(SiteSyncEvent $event, string $universe, string $workspaceId, string $activityRef): IngestOutcome
    {
        // Contrat v3 : une charge qui porte des `origines` et qui ne peut pas les
        // écrire (migration absente, branche « personnes » fermée, type
        // d'événement hors « personnes ») n'est JAMAIS acquittée : 503, aucune
        // valeur reçue dans la réponse, le site renverra la charge.
        // CE CONTRÔLE VIENT AVANT LA BRANCHE « DOSSIER CLIENT » : le dossier
        // n'écrit pas d'`origines`, et une charge qui en porte ne doit pas
        // recevoir un 2xx qui les perdrait en silence.
        $this->personnes->assurerOriginesEcrivables($event);
        $this->limiteOrigines->controler($event);

        // Dossier client de la console : son propre chemin, ses propres
        // garde-fous (`DossierClientIngest`) — jamais `upsertBusiness`.
        if ($event->eventType === DossierClient::EVENT_TYPE) {
            return $this->dossiers->ingerer($event, $workspaceId, $activityRef);
        }

        // V2-32 : un apporteur opposé que le site réinscrit à la lettre. L'opposition gagne : écart noté, rien d'écrit.
        if ($this->reinscritUnApporteurOppose($event)) {
            $reseau = EcartsReseauApporteur::espace();
            if ($reseau !== null) {
                $this->ecartsReseau->noter($reseau, EcartsReseauApporteur::OPPOSITION_CONTRADICTOIRE, $event->subjectRef, 'newsletter_reseau');
            }

            return new IngestOutcome(status: IngestOutcome::OPTED_OUT);
        }

        // Lot L4-C — la lettre et le guide vers `personnes`, AVANT
        // `upsertBusiness` : sans cela, un abonné sans SIREN retombait dans
        // l'arbitrage. Drapeau fermé : cette branche est sautée et tout ce qui
        // suit se comporte exactement comme avant (retour arrière).
        if ($this->personnes->prendEnCharge($event)) {
            return $this->personnes->ingerer($event, $workspaceId, $activityRef);
        }

        $scope = $this->oppositionScope($event, $universe);

        // V2-26 : le STOP de la lettre du réseau d'apporteurs ne passe JAMAIS par l'arbitrage business : l'apporteur vit
        // dans `reseau_apporteurs` (ADR V2-18), pas dans le fichier de prospection. On enregistre l'opposition, rien d'autre.
        if ($scope === 'reseau' && $this->isOppositionEvent($event)) {
            return $this->enregistrerOppositionReseau($event, $workspaceId, $activityRef);
        }

        if (! $this->isOppositionEvent($event) && $this->hasOpposed($event, $scope)) {
            return new IngestOutcome(status: IngestOutcome::OPTED_OUT);
        }

        $resultat = $universe === 'vivier'
            ? $this->upsertCandidate($event, $workspaceId)
            : $this->upsertBusiness($event, $workspaceId);
        [$subjectType, $subjectId, $status, $contactId] = $resultat;
        $rattachementAuto = $resultat[4] ?? null;

        $tags = [];
        $tagsIgnores = [];
        if ($subjectId !== null && $subjectType !== null) {
            [$tags, $tagsIgnores] = $this->attachTags($event, $workspaceId, $subjectType, $subjectId);
        }

        if ($this->isOppositionEvent($event)) {
            $this->recordOpposition($event, $scope);

            // Une opposition GÉNÉRALE (art. 21) retire aussi la personne de
            // toute liste de diffusion : ses abonnements passent en
            // `desabonne`. Sans effet tant qu'aucune personne n'existe.
            // Drapeau fermé : aucune requête (fenêtre de déploiement, voir
            // `ContactUpserter::rattacherPersonne`) ; une personne restée
            // `abonne` n'est de toute façon jamais éligible avec une opposition
            // `business` (`Abonnements::exclureOpposees`).
            $hash = $event->emailHash();
            if ($scope === 'business' && PersonnesIngestService::drapeauOuvert()) {
                $hash === null || $this->personnes->desabonnerSurOpposition($workspaceId, $hash, $event->occurredAt, 'opposition_generale');
                MiseAEcart::retenirOpposition($workspaceId, $hash, $event->personKey());
            }
        }

        $activityId = $this->recordActivity($event, $workspaceId, $subjectType, $subjectId, $contactId, $activityRef, $rattachementAuto);

        return new IngestOutcome(
            status: $status,
            subjectType: $subjectType,
            subjectId: $subjectId,
            activityId: $activityId,
            tags: $tags,
            tagsIgnores: $tagsIgnores,
        );
    }

    /**
     * STOP de la lettre réseau : une ligne `opt_out` (hash seul, jamais l'adresse) et une activité MINIMALE servant
     * d'accusé et d'idempotence. Sans sujet, sans `pending_match` (donc hors de la file d'arbitrage), sans adresse,
     * téléphone, nom ni `person_key` : la minimisation vaut aussi pour la timeline. Aucun événement vers le site.
     */
    private function enregistrerOppositionReseau(SiteSyncEvent $event, string $workspaceId, string $activityRef): IngestOutcome
    {
        // Sans adresse exploitable, `recordOpposition()` ne pose AUCUNE ligne : accuser `opted_out` serait mentir au
        // site et perdre le STOP en silence. On refuse (422 : l'outbox marque `gave_up` et alerte), sans rien écrire.
        if ($event->emailHash() === null) {
            throw SiteSyncRejection::invalid(
                'reseau_stop_sans_adresse',
                'STOP de la lettre réseau sans adresse : aucune opposition ne peut être enregistrée.',
                ['subject_ref' => $event->subjectRef],
            );
        }

        $this->recordOpposition($event, 'reseau');

        $activityId = (int) DB::table('activities')->insertGetId([
            'workspace_id' => $workspaceId,
            'contact_id' => null,
            'type' => 'opt_out',
            'kind' => 'opt_out',
            'occurred_at' => $event->occurredAt,
            'person_key' => null,
            'external_ref' => $activityRef,
            'subject_type' => null,
            'subject_id' => null,
            'title' => 'Opposition — lettre réseau',
            'payload' => json_encode(['scope' => 'reseau', 'source_slug' => $event->sourceSlug], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return new IngestOutcome(status: IngestOutcome::OPTED_OUT, activityId: $activityId);
    }

    // ── Univers BUSINESS ────────────────────────────────────────────────────

    /**
     * @return array{0: ?string, 1: ?int, 2: string, 3: ?int, 4?: array{motif: string, company_id: int, contact_id: int}}
     */
    private function upsertBusiness(SiteSyncEvent $event, string $workspaceId): array
    {
        $siren = $event->siren();

        // Sans SIREN, on ne crée RIEN : rapprocher une entreprise par sa
        // dénomination est une proposition, jamais une certitude (4,29 M fiches
        // INSEE en face). L'événement est conservé pour l'écran d'arbitrage.
        if ($siren === null) {
            // Fiche demande (lot C1) : la demande fait AUSSI une personne, sans
            // jamais deviner l'entreprise. Le retour reste EXACTEMENT
            // `[null, null, PENDING_MATCH, null]` : un sujet non nul ferait
            // écrire à `attachTags` un id de personne dans `company_tag`, et
            // sortirait la demande de la file d'arbitrage. Drapeau fermé :
            // `concerneUneDemande` rend `false` sans aucune requête.
            if ($this->personnes->concerneUneDemande($event, 'business')) {
                // C2 (#784) : verrou de personne AVANT tout verrou de ligne (même
                // ordre que C1 dans `DossierClientIngest`), puis la personne.
                SoldeDemandesEnAttente::verrouillerPersonnes($workspaceId, $event->personKey());
                $etat = $this->personnes->assurerDepuisDemande($event, $workspaceId);
                $connue = $etat === PersonnesIngestService::DEMANDE_ECARTEE
                    ? null
                    : $this->entrepriseUniqueDeLaPersonne($workspaceId, $event->personKey());
                if ($connue !== null) {
                    // Ni `upsertCompany` ni `upsertContact` : aucune valeur
                    // déclarée sans SIREN n'est écrite sur la fiche ni le contact.
                    $this->contacts->lierPersonne($workspaceId, $event->personKey(), $connue[1], $connue[0]);

                    return ['company', $connue[0], IngestOutcome::UPDATED, $connue[1], [
                        'motif' => 'automatique:personne_connue',
                        'company_id' => $connue[0],
                        'contact_id' => $connue[1],
                    ]];
                }
            }

            return [null, null, IngestOutcome::PENDING_MATCH, null];
        }

        [$companyId, $companyStatus] = $this->upsertCompany($event, $workspaceId, $siren);
        $contact = $this->upsertContact($event, $workspaceId, $companyId);

        return [
            'company',
            $companyId,
            $contact === null ? $companyStatus : $contact[1],
            $contact === null ? null : $contact[0],
        ];
    }

    /**
     * C2 (#784) : l'entreprise de la personne, seulement si elle est contact
     * ACTIF d UNE seule entreprise active (contacts et entreprises à la
     * corbeille ne comptent pas), lue sur `contacts` et non sur `personnes`.
     * Une personne déjà liée à un contact d une AUTRE fiche : rien (arbitrage).
     *
     * @return array{0: int, 1: int}|null [company_id, contact_id]
     */
    private function entrepriseUniqueDeLaPersonne(string $workspaceId, string $personKey): ?array
    {
        $lignes = DB::table('contacts')
            ->join('companies', 'companies.id', '=', 'contacts.company_id')
            ->where('contacts.workspace_id', $workspaceId)
            ->where('contacts.person_key', $personKey)
            ->whereNull('contacts.deleted_at')
            ->whereNull('companies.deleted_at')
            ->groupBy('contacts.company_id')
            ->limit(2)
            ->get(['contacts.company_id', DB::raw('MIN(contacts.id) AS contact_id')]);
        $ligne = $lignes->first();
        if ($lignes->count() !== 1 || $ligne === null) {
            return null;
        }
        $companyId = (int) $ligne->company_id;

        // Fiche du contact auquel la personne est DÉJÀ liée (corbeille comprise :
        // un lien existant n'est jamais déplacé, voir `lierPersonne`).
        $ficheLiee = DB::table('personnes')
            ->join('contacts', 'contacts.id', '=', 'personnes.contact_id')
            ->where('personnes.workspace_id', $workspaceId)
            ->where('personnes.person_key', $personKey)
            ->value('contacts.company_id');
        if ($ficheLiee !== null && (int) $ficheLiee !== $companyId) {
            return null;
        }

        return [$companyId, (int) $ligne->contact_id];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function upsertCompany(SiteSyncEvent $event, string $workspaceId, string $siren): array
    {
        $existing = DB::table('companies')
            ->where('workspace_id', $workspaceId)
            ->where('siren', $siren)
            ->first();

        $relation = $this->classifier->relationType($event);
        $lifecycle = $this->classifier->lifecycleStage($event);
        $legalBasis = $this->classifier->legalBasis($event);

        // RÈGLE : pas de `GardeCoordonnees` ici. La personne DÉCLARE elle-même ces données ; une opposition à la prospection
        // ne les bloque pas (elle bloque toujours les envois).
        $declared = array_filter([
            'denomination' => $event->str('company', 'name'),
            'postcode' => $event->str('company', 'postcode'),
            'city' => $event->str('company', 'city'),
            'website' => $event->str('company', 'website'),
            // Traduite dans le référentiel unique des tailles
            // (`grande_entreprise` → `grand_groupe`, tranche `21-50` → `pme`) ;
            // une valeur hors référentiel n'est pas écrite plutôt que de
            // réintroduire un cinquième vocabulaire.
            'size_category' => Classement::tailleDeclaree($event->str('company', 'size_category')),
        ], static fn (?string $v): bool => $v !== null);

        if ($existing === null) {
            $id = (int) DB::table('companies')->insertGetId(array_merge([
                'workspace_id' => $workspaceId,
                'siren' => $siren,
                'discovery_source' => 'site',
                'quality_score' => 0,
                'signals' => '{}',
                'metadata' => '{}',
                'relation_type' => $relation,
                'lifecycle_stage' => $lifecycle,
                'legal_basis' => $legalBasis,
                'external_ref' => $event->subjectRef,
                'field_origins' => $this->declaredOrigins(array_keys($declared)),
                'consent_version' => $event->consentVersion(),
                'consent_at' => $event->consentAt(),
                'consent_text_ref' => $event->str('consent', 'text_ref'),
                'created_at' => now(),
                'updated_at' => now(),
            ], $declared));

            return [$id, IngestOutcome::CREATED];
        }

        // FICHE EXISTANTE : l'événement du site est DÉCLARATIF (formulaire
        // public, avis) — n'importe qui peut le remplir avec le SIREN public
        // d'une entreprise. Il ne pose donc JAMAIS un type hors prospection
        // (il sortirait la fiche de toute prospection, sans retour), et
        // jamais l'étape `client` (plafonnée à `qualifie`) : la même règle que
        // `SOURCES_DE_CONFIANCE` pour l'import (veto de la relecture sécurité
        // de #265). Une fiche que le canal CRÉE, elle, reçoit le type déclaré :
        // elle n'était dans aucune prospection, personne n'en sort.
        $update = [
            'relation_type' => PromotionRelation::relationDeclarative(
                is_string($existing->relation_type ?? null) && $existing->relation_type !== '' ? $existing->relation_type : 'prospect',
                $relation,
            ),
            'lifecycle_stage' => $this->classifier->mergeLifecycleStage(
                is_string($existing->lifecycle_stage ?? null) ? $existing->lifecycle_stage : null,
                (string) PromotionRelation::etapeDeclarative($lifecycle),
            ),
            'legal_basis' => $this->classifier->mergeLegalBasis(
                is_string($existing->legal_basis ?? null) ? $existing->legal_basis : null,
                $legalBasis,
            ),
            'updated_at' => now(),
        ];
        // Une relation posée À LA MAIN (`relation_saisie_manuelle_at`, fiche
        // entreprise de la console) n'est touchée par AUCUN automatisme : ni
        // le type, ni l'étape (2026-10-01, relecture de #265).
        if (($existing->relation_saisie_manuelle_at ?? null) !== null) {
            unset($update['relation_type'], $update['lifecycle_stage']);
        }

        // Règle « le DÉCLARÉ gagne » (audit d'harmonisation §B.4.3) : une valeur
        // saisie par la personne écrase une valeur collectée. L'inverse est
        // interdit — c'est le rôle de `field_origins`, que les collecteurs
        // liront pour ne jamais réécrire du déclaré.
        $origins = $this->decodeOrigins($existing->field_origins ?? null);
        foreach ($declared as $column => $value) {
            $update[$column] = $value;
            $origins[$column] = 'declared';
        }
        $update['field_origins'] = json_encode($origins, JSON_THROW_ON_ERROR);

        if ($existing->external_ref === null) {
            $update['external_ref'] = $event->subjectRef;
        }
        if ($event->consentVersion() !== null) {
            $update['consent_version'] = $event->consentVersion();
            $update['consent_at'] = $event->consentAt();
            $update['consent_text_ref'] = $event->str('consent', 'text_ref');
        }

        DB::table('companies')->where('id', $existing->id)->update($update);

        return [(int) $existing->id, IngestOutcome::UPDATED];
    }

    /**
     * Déduplication PERSONNE. La logique vit dans `ContactUpserter` — extraite
     * au lot L6 pour que l'ARBITRAGE manuel (rattacher a posteriori un
     * événement resté sans entreprise) dédoublonne EXACTEMENT comme
     * l'ingestion automatique. Deux implémentations auraient fini par diverger,
     * c'est-à-dire par créer des doublons depuis l'écran censé les résoudre.
     *
     * @return array{0: int, 1: string}|null [contact_id, statut] — null si la
     *                                       personne n'est pas identifiable.
     */
    private function upsertContact(SiteSyncEvent $event, string $workspaceId, int $companyId): ?array
    {
        return $this->contacts->upsert(
            workspaceId: $workspaceId,
            companyId: $companyId,
            personKey: $event->personKey(),
            externalRef: $event->subjectRef,
            email: $event->email(),
            firstName: $event->str('person', 'first_name'),
            lastName: $event->str('person', 'last_name'),
            phone: $event->str('person', 'phone'),
            legalBasis: $this->classifier->legalBasis($event),
            consentVersion: $event->consentVersion(),
            consentAt: $event->consentAt(),
            consentTextRef: $event->str('consent', 'text_ref'),
            discoverySource: 'site',
        );
    }

    // ── Univers VIVIER ──────────────────────────────────────────────────────

    /**
     * @return array{0: ?string, 1: ?int, 2: string, 3: ?int}
     */
    private function upsertCandidate(SiteSyncEvent $event, string $workspaceId): array
    {
        $family = $event->candidateFamily() ?? 'candidat_autre';
        if (! in_array($family, Taxonomy::CANDIDATE_RELATION_TYPES, true)) {
            throw SiteSyncRejection::invalid(
                'unknown_candidate_family',
                "Famille de métiers hors liste fermée : « {$family} ».",
            );
        }

        $email = $event->email();
        $vivierAt = $event->consentVivierAt();

        $existing = DB::table('candidates')
            ->where('workspace_id', $workspaceId)
            ->where('external_ref', $event->subjectRef)
            ->first();

        $existing ??= DB::table('candidates')
            ->where('workspace_id', $workspaceId)
            ->where('person_key', $event->personKey())
            ->first();

        if ($existing === null && $email !== null) {
            // C21-001 — LE JUMEAU VIVIER DE LA RECHERCHE DE `ContactUpserter`.
            //
            // ⚠️ NE PAS RÉÉCRIRE `->whereRaw('lower(email::text) = ?', [$email])`.
            // `candidates.email` est de type `citext` — elle compare déjà sans
            // égard à la casse — et `idx_candidates_email btree (email) WHERE
            // email IS NOT NULL` porte sur la COLONNE, pas sur l'expression :
            // le `lower()` ne changeait rien à la sémantique, il ne faisait que
            // condamner l'index. Mesuré sur le banc `a35r` le 2026-08-21 :
            //     lower(email::text)  Seq Scan on candidates  coût 208,50
            //     email (citext)      Index Scan idx_candidates_email
            // Garde : `tests/Feature/Crm/IndexEmailIngestionServentLesRequetesTest.php`.
            $existing = DB::table('candidates')
                ->where('workspace_id', $workspaceId)
                ->where('email', $email)
                ->first();
        }

        $attributes = $event->candidate['attributes'] ?? [];
        $experiences = $event->candidate['experiences'] ?? [];

        $common = [
            'person_key' => $event->personKey(),
            'first_name' => $event->str('person', 'first_name'),
            'last_name' => $event->str('person', 'last_name') ?? 'Candidat',
            'email' => $email,
            'phone' => $event->str('person', 'phone'),
            'relation_type' => $family,
            'source' => $event->sourceSlug,
            'offer_slug' => $event->str('candidate', 'offer_slug'),
            // `consent` = conservation en vivier acceptée ; `precontractual` =
            // étude de la candidature en cours, sans conservation.
            'legal_basis' => $vivierAt !== null ? 'consent' : 'precontractual',
            'consent_version' => $event->consentVersion(),
            'consent_at' => $event->consentAt(),
            'consent_text_ref' => $event->str('consent', 'text_ref'),
            'consent_vivier_at' => $vivierAt,
            'derniere_interaction_at' => $event->occurredAt,
            'attributes' => json_encode(is_array($attributes) ? $attributes : [], JSON_THROW_ON_ERROR),
            'experiences' => json_encode(is_array($experiences) ? $experiences : [], JSON_THROW_ON_ERROR),
            'cv_ref' => $event->str('candidate', 'cv_ref'),
            'updated_at' => now(),
        ];

        if ($existing === null) {
            $id = (int) DB::table('candidates')->insertGetId(array_merge($common, [
                'workspace_id' => $workspaceId,
                'external_ref' => $event->subjectRef,
                'lifecycle_stage' => 'nouveau',
                'created_at' => now(),
            ]));

            return ['candidate', $id, IngestOutcome::CREATED, null];
        }

        if ($existing->external_ref === null) {
            $common['external_ref'] = $event->subjectRef;
        }

        DB::table('candidates')->where('id', $existing->id)->update($common);

        return ['candidate', (int) $existing->id, IngestOutcome::UPDATED, null];
    }

    // ── Tags, opposition, timeline ──────────────────────────────────────────

    /**
     * @return array{0: list<string>, 1: list<string>} [tags posés, slugs écartés]
     */
    private function attachTags(SiteSyncEvent $event, string $workspaceId, string $subjectType, int $subjectId): array
    {
        $attached = [];
        $ignores = [];

        foreach ($this->classifier->tags($event) as $slug) {
            $tagId = $this->resolveTagId($workspaceId, $slug);
            if ($tagId === null) {
                // B13-005 — CE `continue` ÉTAIT NU, ET C'EST TOUT LE DÉFAUT.
                //
                // Le slug écarté n'était ni journalisé ni rendu : l'événement
                // repartait en 200 avec un tag de provenance en moins, et le
                // site n'avait AUCUN moyen de compter ses pertes. Le cas est
                // atteignable en vrai — `source_slug` est libre côté site, et le
                // classifieur en fait `src:<valeur>`, un namespace gouverné dont
                // la valeur n'est pas forcément au référentiel.
                //
                // On ne crée toujours rien à la volée (une ingestion ne doit pas
                // pouvoir polluer le référentiel gouverné). On le DIT, et à deux
                // endroits : le journal, pour l'exploitant qui cherche pourquoi
                // un segment est vide, et la réponse, pour le site qui peut
                // alors corriger sa source au lieu de la deviner.
                $ignores[] = $slug;
                Log::notice('crm.ingest.tag_ignore', [
                    'slug' => $slug,
                    'event_id' => $event->eventId,
                    'workspace_id' => $workspaceId,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                ]);

                continue;
            }

            $this->insererEtiquette($workspaceId, $subjectType, $subjectId, $tagId);

            $attached[] = $slug;
        }

        return [$attached, $ignores];
    }

    /**
     * Rendez-vous resté dans la file « Personnes à rattacher » puis RATTACHÉ à
     * une entreprise (constat prod du 2026-10-04) : l'étiquette `rdv:*` que
     * l'ingestion n'a pas pu poser faute de fiche est posée ICI, avec la même
     * règle (`SiteSyncClassifier::etiquetteRendezVous`) et le même référentiel
     * gouverné. Idempotent (`insertOrIgnore` sur la clé du pivot). Rend le
     * slug posé, ou null : type absent, `autre`, apporteur, inconnu, ou
     * activité qui n'est pas un rendez-vous.
     *
     * @param  array<mixed>  $payload  `activities.payload` décodé
     */
    public function etiqueterRendezVousRattache(string $workspaceId, int $companyId, string $kind, array $payload): ?string
    {
        $slug = $this->classifier->etiquetteRendezVous($kind, $payload['typeRendezVous'] ?? null);
        if ($slug === null) {
            return null;
        }

        $tagId = $this->resolveTagId($workspaceId, $slug);
        if ($tagId === null) {
            return null;
        }

        $this->insererEtiquette($workspaceId, 'company', $companyId, $tagId);

        return $slug;
    }

    private function insererEtiquette(string $workspaceId, string $subjectType, int $subjectId, int $tagId): void
    {
        $pivot = $subjectType === 'candidate' ? 'candidate_tag' : 'company_tag';
        $key = $subjectType === 'candidate' ? 'candidate_id' : 'company_id';

        DB::table($pivot)->insertOrIgnore([
            $key => $subjectId,
            'tag_id' => $tagId,
            'workspace_id' => $workspaceId,
            'assigned_at' => now(),
            'assigned_by' => 'auto-rule',
        ]);
    }

    /**
     * Un tag ne se crée JAMAIS à la volée. Deux cas seulement :
     *   - il existe déjà dans le workspace ;
     *   - il appartient au référentiel VERSIONNÉ (`GovernedTagsSeeder`) ou à un
     *     namespace dérivé des données (`geo:`, `sect:`, `cand-offre:`,
     *     `cand-zone:`), auquel cas il est matérialisé, verrouillé.
     * Sinon on l'ignore : une ingestion ne doit pas pouvoir polluer le
     * référentiel, mais elle ne doit pas non plus perdre une fiche pour un tag.
     */
    private function resolveTagId(string $workspaceId, string $slug): ?int
    {
        $existing = DB::table('tags')
            ->where('workspace_id', $workspaceId)
            ->where('slug', $slug)
            ->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        $namespace = explode(':', $slug, 2)[0];
        $referential = GovernedTagsSeeder::referential();

        if (array_key_exists($slug, $referential)) {
            $name = $referential[$slug]['name'];
            $category = $referential[$slug]['category'];
        } elseif (in_array($namespace, self::DERIVABLE_TAG_NAMESPACES, true)) {
            $name = $slug;
            $category = Taxonomy::TAG_NAMESPACES[$namespace];
        } else {
            return null;
        }

        DB::table('tags')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'slug' => $slug,
            'name' => $name,
            'category' => $category,
            'kind' => 'auto',
            'rules' => '{}',
            'is_locked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $id = DB::table('tags')
            ->where('workspace_id', $workspaceId)
            ->where('slug', $slug)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function isOppositionEvent(SiteSyncEvent $event): bool
    {
        return in_array($event->eventType, ['opt_out', 'newsletter_optout'], true);
    }

    /**
     * Univers d'une OPPOSITION — qui n'est pas celui de l'événement.
     *
     * 🔴 `SiteSyncClassifier::universe()` ne rend `vivier` que pour une
     * `application_submitted` ou un formulaire de type `recrutement`. Un
     * `opt_out` n'est ni l'un ni l'autre : il retombait donc TOUJOURS en
     * `business`, y compris l'opposition d'un candidat à sa conservation au
     * vivier. Deux effets, tous deux constatés en E2E le 2026-08-17 :
     *
     *  1. l'opposition était inscrite en `scope = business` → `hasOpposed()`,
     *     qui interroge `scope = vivier` pour une candidature, ne la voyait
     *     pas : **la fiche revenait au vivier au dépôt suivant** ;
     *  2. la personne se trouvait désinscrite des communications COMMERCIALES
     *     qu'elle n'avait jamais demandé à quitter.
     *
     * Le site le dit déjà dans le corps du message (`syncVivierOppositionToCrm`
     * pose `payload.scope = "vivier"`, avec le commentaire « pour que le CRM
     * n'ait pas à le déduire de l'univers »). Il le dit UNE SECONDE FOIS par le
     * `subject_ref`, qui désigne la candidature d'origine.
     *
     * On exige **les deux** : la valeur déclarée doit appartenir à la liste
     * fermée `business|vivier`, ET être corroborée par le `subject_ref`. Le
     * payload ne CHOISIT donc pas sa destination — il confirme une déduction
     * que le CRM fait lui-même, ce qui préserve la règle du plan §B.7.d (« la
     * classification est une décision du CRM, sinon un émetteur compromis
     * choisirait l'univers d'atterrissage »).
     */
    private function oppositionScope(SiteSyncEvent $event, string $universe): string
    {
        if ($event->eventType === 'opt_out') {
            $declared = $event->str('payload', 'scope');
            $viseVivier = str_starts_with($event->subjectRef, 'site:job_application:');

            if ($declared === 'vivier' && $viseVivier) {
                return 'vivier';
            }

            // V2-26 : STOP de la lettre du réseau d'apporteurs. Même double exigence : portée déclarée ET
            // subject_ref `site:apporteur:<uuid>`. Le payload ne choisit pas sa destination.
            if ($declared === 'reseau' && self::viseUnApporteur($event)) {
                return 'reseau';
            }
        }

        return $universe === 'vivier' ? 'vivier' : 'business';
    }

    private static function viseUnApporteur(SiteSyncEvent $event): bool
    {
        return preg_match('/^site:apporteur:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $event->subjectRef) === 1;
    }

    /** Un événement qui porte LUI-MÊME une opposition ne contredit rien : il suit son chemin, qui l'enregistre. */
    private function reinscritUnApporteurOppose(SiteSyncEvent $event): bool
    {
        return $event->eventType === 'newsletter_optin'
            && self::viseUnApporteur($event)
            && $event->contenusAccords?->oppose() !== true
            && ($this->hasOpposed($event, 'reseau') || $this->hasOpposed($event, 'business'));
    }

    private function hasOpposed(SiteSyncEvent $event, string $scope): bool
    {
        $hash = $event->emailHash();
        if ($hash === null) {
            return false;
        }

        // Requête HORS scope workspace : `opt_out` est délibérément une table
        // globale scopée par `scope` (business|vivier) et non par workspace —
        // cf. la note de la migration L1.
        return DB::table('opt_out')
            ->where('scope', $scope)
            ->where('email_hash', $hash)
            ->exists();
    }

    private function recordOpposition(SiteSyncEvent $event, string $scope): void
    {
        $hash = $event->emailHash();
        if ($hash === null) {
            return;
        }

        if (DB::table('opt_out')->where('scope', $scope)->where('email_hash', $hash)->exists()) {
            return;
        }

        DB::table('opt_out')->insert([
            // 🔴 JAMAIS l'adresse en clair (plan §B.4 et §B.10 : « email_hash
            // renseigné, email jamais en clair »). Le voisin le faisait déjà
            // bien — `SiteGdprService::optOut()` écrit `null` avec le motif :
            // « le hash suffit à l'anti-réinsertion, c'est tout l'intérêt ».
            // Ici l'adresse était conservée À CÔTÉ du hachage, qui ne protégeait
            // donc rien. Aucun lecteur ne s'en sert : les trois interrogent
            // `email_hash` (`hasOpposed`, `ScrapedRecordIngestService`,
            // `SiteGdprService`), et l'export RGPD ne renvoie même pas la
            // colonne.
            'email' => null,
            'email_hash' => $hash,
            'scope' => $scope,
            'source' => 'site-sync:' . $event->eventType,
            'reason' => $event->str('payload', 'reason'),
            'created_at' => now(),
        ]);
        RecalculCible::adresses([(string) $event->email()]);
    }

    /**
     * @param  array{motif: string, company_id: int, contact_id: int}|null  $rattachementAuto  C2 (#784)
     */
    private function recordActivity(
        SiteSyncEvent $event,
        string $workspaceId,
        ?string $subjectType,
        ?int $subjectId,
        ?int $contactId,
        string $activityRef,
        ?array $rattachementAuto = null,
    ): int {
        // `origines`, `origine_contenu` et `commentaire_ref` ne vont jamais en
        // clair dans la timeline : ils vivent dans `personnes` (le jeton de
        // commentaire y est stocké en empreinte).
        $payload = self::sansOrigines($event->payload);
        $payload['source_slug'] = $event->sourceSlug;
        $payload['subject_ref'] = $event->subjectRef;

        if ($subjectId === null || $rattachementAuto !== null) {
            // Matière première de l'écran d'arbitrage : ce qu'on sait de
            // l'entreprise ET de la personne, sans avoir jamais deviné à quelle
            // fiche l'attacher.
            //
            // Le bloc `person` est ici pour une raison précise (lot L6) : au
            // moment où l'opérateur rattache enfin l'événement à une entreprise,
            // la fiche personne doit pouvoir être créée. Sans nom conservé, le
            // rattachement produirait une entreprise sans interlocuteur — et
            // l'information serait définitivement perdue, puisque le site n'a
            // aucune raison de rejouer un événement déjà accusé réception.
            $pendingMatch = array_filter([
                'denomination' => $event->str('company', 'name'),
                'postcode' => $event->str('company', 'postcode'),
                'city' => $event->str('company', 'city'),
                'website' => $event->str('company', 'website'),
                'email' => $event->email(),
                'first_name' => $event->str('person', 'first_name'),
                'last_name' => $event->str('person', 'last_name'),
                'phone' => $event->str('person', 'phone'),
                'subject_ref' => $event->subjectRef,
                'legal_basis' => $this->classifier->legalBasis($event),
                'consent_version' => $event->consentVersion(),
                'consent_text_ref' => $event->str('consent', 'text_ref'),
            ], static fn (?string $v): bool => $v !== null);

            $consentAt = $event->consentAt();
            if ($consentAt !== null) {
                $pendingMatch['consent_at'] = $consentAt->format(DATE_ATOM);
            }

            $payload['pending_match'] = $pendingMatch;
        }
        if ($rattachementAuto !== null) {
            // C2 (#784) : `pending_match` est gardé (ce qui a été déclaré peut
            // être relu si le rattachement est contesté) ; la ligne sort de la
            // file parce que `subject_id` n'est pas nul.
            $payload['arbitrage'] = [
                'attached_at' => now()->toIso8601String(),
                'attached_by' => $rattachementAuto['motif'],
                'company_id' => $rattachementAuto['company_id'],
                'contact_id' => $rattachementAuto['contact_id'],
            ];
        }

        return (int) DB::table('activities')->insertGetId([
            'workspace_id' => $workspaceId,
            'contact_id' => $contactId,
            // `type` (texte libre, historique) est conservée le temps de la
            // phase « expand » : elle reçoit la même valeur que `kind`.
            'type' => $this->classifier->activityKind($event),
            'kind' => $this->classifier->activityKind($event),
            'occurred_at' => $event->occurredAt,
            'person_key' => $event->personKey(),
            'external_ref' => $activityRef,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'title' => $this->activityTitle($event),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /**
     * Retire, à toute profondeur, les clés d'origine (contrat v3) d'un payload.
     *
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private static function sansOrigines(array $payload): array
    {
        $sortie = [];
        foreach ($payload as $cle => $valeur) {
            if (in_array($cle, ['origines', 'origine_contenu', 'commentaire_ref'], true)) {
                continue;
            }
            $sortie[$cle] = is_array($valeur) ? self::sansOrigines($valeur) : $valeur;
        }

        return $sortie;
    }

    private function activityTitle(SiteSyncEvent $event): string
    {
        $rendezVous = $this->rendezVousTitle($event);
        if ($rendezVous !== null) {
            return $rendezVous;
        }

        return match ($event->eventType) {
            'form_submission' => 'Formulaire — ' . (string) $event->formType,
            'application_submitted' => 'Candidature — ' . ($event->str('candidate', 'offer_slug') ?? 'spontanée'),
            default => str_replace('_', ' ', $event->eventType),
        };
    }

    /**
     * Titre LISIBLE d'un rendez-vous dont le site a précisé le type ou le
     * besoin (2026-10-04) : « Rendez-vous pris — Premier échange · Besoin :
     * audit ». C'est le titre que la console affiche dans l'historique de la
     * fiche (personne, timeline 360°). Sans aucun des deux champs : null, et
     * le titre reste celui d'avant (« calendly booked »).
     */
    private function rendezVousTitle(SiteSyncEvent $event): ?string
    {
        $type = $this->classifier->typeRendezVous($event);
        $besoin = $this->classifier->besoinRendezVous($event);
        if ($type === null && $besoin === null) {
            return null;
        }

        $parts = [];
        if ($type !== null) {
            $parts[] = Taxonomy::RENDEZ_VOUS_TYPES[$type]['libelle'];
        }
        if ($besoin !== null) {
            $parts[] = 'Besoin : ' . $besoin;
        }

        $base = match ($event->eventType) {
            'calendly_booked' => 'Rendez-vous pris',
            'calendly_completed' => 'Rendez-vous honoré',
            'calendly_canceled' => 'Rendez-vous annulé',
            'calendly_no_show' => 'Rendez-vous non honoré',
            default => 'Rendez-vous',
        };

        return $base . ' — ' . implode(' · ', $parts);
    }

    // ── Utilitaires ─────────────────────────────────────────────────────────

    private function resolveWorkspaceId(string $universe): string
    {
        $slug = $universe === 'vivier'
            ? Taxonomy::VIVIER_WORKSPACE_SLUG
            : (string) config('crm.ingest.business_workspace');

        $id = DB::table('workspaces')->where('slug', $slug)->value('id');

        if ($id === null) {
            throw SiteSyncRejection::unavailable(
                'workspace_missing',
                "Workspace de destination introuvable : « {$slug} ».",
            );
        }

        return (string) $id;
    }

    /** @param  list<string>  $columns */
    private function declaredOrigins(array $columns): string
    {
        $origins = [];
        foreach ($columns as $column) {
            $origins[$column] = 'declared';
        }

        return json_encode($origins, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    private function decodeOrigins(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $origins = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $origins[$key] = $value;
            }
        }

        return $origins;
    }

    private function flag(string $key): bool
    {
        return filter_var(config('crm.ingest.' . $key, false), FILTER_VALIDATE_BOOLEAN);
    }
}
