<?php

namespace App\Services\Rgpd;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Doublons\FichesVues;
use App\Crm\Doublons\VerrousContacts;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Presse\ContactsPodcast;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\RelationsLinkedin\RelationsRgpd;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\SignalementDemandeEffacement;
use App\Crm\Rgpd\SiteGdprService;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Services\Audit\AuditHashChain;
use App\Services\Auth\DernierProprietaire;
use App\Services\Auth\ReouvertureCompte;
use App\Services\Dedup\DeduplicationService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Effacement RGPD art. 17 — transaction multi-tables atomique.
 *
 * ⚠️ L3c-0 (ADR contrat v3 § 6, I3 — règle du fondateur : AUCUNE suppression de
 * personne ni de données de personne) : `erase()` ne détruit, n'anonymise et
 * n'écrase RIEN. Personnes, abonnements, contacts, candidats, journalistes,
 * praticiens et comptes sont MASQUÉS de façon réversible (opposition,
 * `deleted_at` doux, `App\Crm\Rgpd\MiseAEcart`) ; un opt-out cross-workspace
 * bloque tout envoi et toute réinsertion. Seule exception, décidée le 28/12/2026 : le prénom et le nom d'un
 * apporteur du réseau sont vidés (`ApporteursDuDemandeur`). L'effacement définitif n'est pas
 * codé : le fondateur décide. Les commentaires historiques du fichier décrivent
 * l'ancien comportement.
 */
class GdprErasureService
{
    public function __construct(
        private readonly AuditHashChain $audit,
        private readonly DeduplicationService $dedup,
    ) {}

    /**
     * Traitement d'une demande d'effacement (bouton « traiter ») : MISE À
     * L'ÉCART réversible, aucune donnée détruite. Aucune preuve différée n'est
     * due : rien n'est supprimé, il n'y a pas de résidu à rechercher.
     * `personnels` et `telephones` (numéros en clair) ne sont jamais archivés ni rendus.
     *
     * STOP-T4-CRM : `$signalement` (['motif' => …, 'canal' => …]) demande d'envoyer l'opposition au site
     * (`consent_optout`, les deux portées) DANS cette transaction. `$demandeDuSite` vrai (demande créée par
     * le site) : source `gdpr_erasure_demande_site`, hors liste blanche, donc RIEN n'est émis (anti-boucle).
     *
     * @param  ?array{motif: string, canal: string}  $signalement
     * @return array{deleted: array<string,int>, apporteurs: array{effaces: int, a_verifier: int}, opt_out_added: bool, verification: string, personnels: list<string>, telephones: list<string>, a_verifier: array<string, list<int>>} `a_verifier` : par espace, les transmissions qu'un humain doit regarder
     */
    public function erase(
        string $subjectEmail,
        ?string $phone = null,
        ?string $reason = 'gdpr_art17',
        ?array $signalement = null,
        bool $demandeDuSite = false,
    ): array {
        $sourceOpposition = $demandeDuSite ? OppositionSortante::SOURCE_DEMANDE_SITE : 'gdpr_erasure';

        // Annulée par un interblocage : rejouée entière. Tout est dans la transaction, avis au site compris : ni double effet, ni double avis.
        $vues = new FichesVues;
        $transmissions = new TransmissionsDuDemandeur;

        return VerrousContacts::rejouer(fn (): array => DB::transaction(function () use ($subjectEmail, $phone, $reason, $signalement, $demandeDuSite, $sourceOpposition, $vues, $transmissions) {
            $adresses = FormesAdresse::casses($subjectEmail);
            $email = $adresses[0];
            $parties = self::verrouillerFiches($email, $vues, $transmissions);
            $deleted = [];

            // Contacts transmis par les apporteurs (`reseau_enrichissements`, `reseau_enrichissements_journal`), décision du 24/12/2026 : relevés
            // sous les verrous, avant tout masquage. Lecture par espace, comme partout ici.
            $relevesTransmis = $transmissions->releves();

            // Les numéros de la personne : celui de la demande, et ceux que
            // portent SES fiches personnes — relevés AVANT la mise à l'écart.
            $telephones = array_values(array_unique(array_filter(array_merge(
                [$phone ?? ''],
                $vues->telephones,
                ...array_column($relevesTransmis, 'telephones'),
            ), static fn (string $t): bool => trim($t) !== '')));
            $clesNom = array_values(array_unique(array_merge($vues->clesNom, ...array_column($relevesTransmis, 'cles_nom'))));

            // Propositions de tiers (N13) : MISES À L'ÉCART par espace (marque
            // réversible, aucune valeur écrasée), relevées AVANT le masquage des
            // fiches personnes.
            $deleted['propositions_champs_ecartees'] = self::ecarterPropositions(
                $vues,
                EffacementCoordonneesFiches::numerosPersonnels($telephones, $email, $clesNom),
            );

            // Numéros PERSONNELS et numéros opposables (anti-réinsertion),
            // relevés SANS RIEN MODIFIER, avant le masquage des contacts.
            $releve = EffacementCoordonneesFiches::releverPartout($email, $telephones, $clesNom);
            $personnels = $releve['personnels'];
            $opposables = $releve['opposables'];

            // L3c-0 (ADR contrat v3 § 6, I3) : la personne est MISE À L'ÉCART,
            // jamais supprimée. Les clés du bilan sont conservées (nombre de
            // lignes mises à l'écart).
            //
            // ESPACE PAR ESPACE : `personnes`, `abonnements`, `candidates` et
            // `contacts` sont sous RLS forcée ; une lecture ou un masquage sans
            // contexte ne verrait aucune ligne (masquage silencieusement vide).
            $deleted['abonnements'] = 0;
            $deleted['personnes'] = 0;
            $deleted['contacts'] = 0;
            $deleted['candidates'] = 0;
            $conditionCandidat = static function ($q) use ($adresses, $phone): void {
                $q->whereIn('email', $adresses);
                if ($phone !== null && $phone !== '') {
                    $q->orWhere('phone', $phone);
                }
            };
            // Ses fiches de journaliste, lues ici et masquées plus bas : leurs médias désignent des relevés de podcasts.
            $journalistes = DB::table('journalists')
                ->whereNull('deleted_at')
                ->where(function ($q) use ($adresses, $phone) {
                    $q->whereIn('email', $adresses);
                    if ($phone !== null && $phone !== '') {
                        $q->orWhere('phone', $phone);
                    }
                })
                ->pluck('media_id', 'id')->all();
            $mediasMasques = array_values(array_map('intval', array_filter($journalistes, static fn (mixed $media): bool => $media !== null)));
            $avecPodcast = [];
            foreach (EffacementCoordonneesFiches::espaces() as $espace) {
                $r = WorkspaceContext::run($espace, static function () use ($espace, $email, $adresses, $conditionCandidat, $vues, $mediasMasques, &$avecPodcast): array {
                    // Une seule lecture : ses lignes `personnes`, et (sans identifiant) s'il y a ici un relevé de podcast à regarder.
                    $lues = self::personnesDe($email)->where('workspace_id', $espace)->select('id')
                        ->unionAll(DB::query()->selectRaw('NULL::bigint')->whereExists(ContactsPodcast::possibles($espace, $adresses, $mediasMasques, $vues->ids($espace))))
                        ->pluck('id')->all();
                    if (in_array(null, $lues, true)) {
                        $avecPodcast[] = $espace;
                    }
                    $ecart = MiseAEcart::personnes(
                        array_values(array_filter($lues, static fn (mixed $id): bool => $id !== null)),
                        'demande_effacement',
                    );

                    // Les relations reliées à ses fiches : vidées, et leur profil au registre des refus.
                    RelationsRgpd::effacer($espace, $vues->ids($espace));

                    return [
                        'abonnements' => $ecart['abonnements'],
                        'personnes' => $ecart['personnes'],
                        'contacts' => MiseAEcart::contacts(
                            $vues->ids($espace),
                            'demande_effacement',
                        ),
                        // Candidats : corbeille douce + trace (`MiseAEcart::candidats`).
                        'candidates' => MiseAEcart::candidats(
                            DB::table('candidates')->where('workspace_id', $espace)->where($conditionCandidat)->pluck('id')->all(),
                            'demande_effacement',
                        ),
                    ];
                });
                foreach ($r as $cle => $n) {
                    $deleted[$cle] += $n;
                }
            }
            $deleted['transmissions_apporteurs'] = 0;
            $deleted['transmissions_a_verifier'] = array_sum(array_column($relevesTransmis, 'a_verifier'));
            foreach ($relevesTransmis as $espace => $releve) {
                $r = $transmissions->ecarter((string) $espace, $releve, 'demande_effacement');
                $deleted['transmissions_apporteurs'] += $r['transmissions'];
                $deleted['contacts'] += $r['contacts'];
                $deleted['propositions_champs_ecartees'] += $r['propositions'];
            }

            // Apporteurs du réseau : nom vidé, empreinte gardée (elle bloque tout envoi), ligne gardée. Rendus à part, jamais dans le bilan ni au
            // journal : un autre espace que le principal n'a pas à savoir que la personne est apporteur. S'il faut vérifier, c'est le principal qui l'apprend.
            $apporteurs = $email === '' ? ['effaces' => 0, 'a_verifier' => 0, 'nouveaux' => 0] : ApporteursDuDemandeur::effacer($subjectEmail);
            $principal = ConsoleAccess::espacePrincipalId();
            if ($apporteurs['nouveaux'] > 0 && $principal !== null && ! ApporteursDuDemandeur::lisibleDepuis(WorkspaceContext::current())) {
                if (app(SiteGdprService::class)->demanderUnRegard($principal, $email, $demandeDuSite ? 'site-sync-gdpr' : 'apporteur-a-verifier')) {
                    SignalementDemandeEffacement::signalerApresReponse($principal, 'console');
                }
            }

            // Journalistes : MASQUÉS (corbeille douce + opposition), jamais
            // vidés de leurs coordonnées. Le CONTACT lié est mis à l'écart
            // lui aussi et inscrit au registre des retraits.
            $journalistesMasques = array_map('intval', array_keys($journalistes));
            $deleted['contacts'] += LienJournalisteContact::masquerContactsDe($journalistesMasques, 'demande_effacement');
            // Contacts publiés des podcasts : vidés, et jamais réécrits.
            foreach ($avecPodcast as $espace) {
                $deleted['contacts'] += WorkspaceContext::run($espace, static fn (): int => ContactsPodcast::effacer($espace, $adresses, $mediasMasques, $vues->ids($espace)));
            }
            $deleted['journalists'] = DB::table('journalists')
                ->whereIn('id', $journalistesMasques)
                ->update([
                    'opt_out' => true,
                    'deleted_at' => now(),
                ]);

            // Praticiens de santé (art. 9) : corbeille douce, ligne gardée.
            $deleted['health_practitioners'] = DB::table('health_practitioners')
                ->where(function ($q) use ($adresses, $phone) {
                    $q->whereIn('email', $adresses);
                    if ($phone !== null && $phone !== '') {
                        $q->orWhere('phone', $phone);
                    }
                })
                ->whereNull('deleted_at')
                ->update(['deleted_at' => now()]);

            // Comptes du CRM : compte FERMÉ (`deleted_at`, que `config/auth.php`
            // rend opposable : sessions et jetons Sanctum perdent leur effet).
            // Rien n'est anonymisé ni écrasé : adresse, nom, secrets restent
            // en base ; rouvrir le compte = remettre `deleted_at` à NULL.
            // Dernier propriétaire d'un espace : refus, tout est annulé, la demande reste à traiter ; la console enregistre l'opposition à part.
            $espace = WorkspaceContext::current();
            foreach (DB::table('users')->whereIn('email', $adresses)->whereNull('deleted_at')->pluck('id') as $compte) {
                DernierProprietaire::exigerUnAutre((string) $compte, null, $espace);
            }
            $deleted['users'] = DB::table('users')->whereIn('email', $adresses)->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'updated_at' => now()]);
            // Compte déjà fermé : marqué lui aussi, pour ne plus être rouvert par une invitation (`ReouvertureCompte`).
            DB::table('users')->whereIn('email', $adresses)->whereNotNull('deleted_at')->whereExists(static fn ($q) => $q->selectRaw('1')->from('user_workspaces')->whereColumn('user_workspaces.user_id', 'users.id')->whereNotNull('user_workspaces.revoked_at'))
                ->update(['deleted_at' => DB::raw("GREATEST(now(), deleted_at + interval '" . ReouvertureCompte::MARQUE_EFFACEMENT_S . " seconds')"), 'updated_at' => now()]);

            // CE QUI N'EST PAS TOUCHÉ, ET C'EST VOULU (règle du fondateur) :
            // `activities`, `email_messages`, `email_verification_logs`,
            // `email_validations`, `notifications`, `rgpd_requests`,
            // `magic_links`, `media`, `sessions`, `invitations`,
            // `password_reset_tokens` et les fiches d'organisation gardent
            // leurs lignes. Aucun envoi ne part vers la personne (opposition,
            // `opt_out`, contacts et personnes masqués) ; l'effacement
            // définitif de ces tables n'est PAS codé, le fondateur décide.

            // Audit log — la suppression elle-même
            $this->audit->record([
                'workspace_id' => null,
                'user_id' => null,
                'method' => 'GDPR_ERASURE',
                'path' => '/internal/gdpr/erase',
                'status' => 200,
                'ip' => null,
                'user_agent' => null,
                'payload_hash' => hash('sha256', $email . '|' . ($phone ?? '')),
            ]);

            // ── OPPOSITION, DANS LES DEUX UNIVERS (B15-001, S0) ──────────────
            //
            // Cet appel n'ecrivait qu'`opt_out.scope = 'business'` (le DEFAULT
            // SQL de la colonne). La garde du VIVIER interroge l'autre univers
            // — `SiteSyncIngestService::hasOpposed()` filtre
            // `where('scope', 'vivier')` pour une `application_submitted` :
            // **la personne effacee ici revenait au vivier a la candidature
            // suivante**, nom, adresse et telephone compris.
            //
            // `addOptOut()` ecrit desormais les deux univers par defaut ; le
            // parametre reste disponible pour un appelant qui n'en voudrait
            // qu'un. Le voisin, `SiteGdprService::erase()`, le faisait deja
            // (patron A-011 : le correctif existait, il n'avait pas ete porte).
            $this->dedup->addOptOut(
                $email,
                $phone,
                source: $sourceOpposition,
                reason: $reason,
                scopes: DeduplicationService::UNIVERS_OPPOSITION,
            );

            // Une opposition par univers, après l'écriture `opt_out`, dans la même transaction.
            // Les numéros seuls ne partent pas (pas d'empreinte d'adresse, hors contrat).
            if ($signalement !== null && ! $demandeDuSite && trim($email) !== '') {
                $sortante = new OppositionSortante;
                foreach (DeduplicationService::UNIVERS_OPPOSITION as $portee) {
                    $sortante->signalerAdresseSansBloquer($email, $portee, $signalement['motif'], $signalement['canal']);
                }
            }

            // Chaque AUTRE numéro PERSONNEL est opposé lui aussi : sans cela, le
            // prochain import le remettrait sur la fiche de l'organisation. Un
            // standard partagé ne l'est PAS : `opt_out.phone` est global et
            // fermerait l'organisation entière (la personne reste protégée par
            // l'opposition sur son adresse et par `contacts_retires`). Et un
            // numéro personnel ici mais standard dans un autre espace ne l'est
            // pas non plus (relecture E2 : jamais par union).
            // Ses fiches refusent aussi les appels, même si son numéro est un standard qu'on n'oppose pas.
            $this->opposerNumeros($email, $telephones, array_values(array_filter($opposables, static fn (string $t): bool => $t !== $phone)), $sourceOpposition, $reason, $parties);
            foreach ($relevesTransmis as $releve) {
                $transmissions->fermerSesNumeros($email, $releve);
            }

            // La preuve (« plus rien ne reste ») est DIFFÉRÉE : elle parcourt des
            // tables entières. Le journal ne porte JAMAIS l'adresse en clair.
            Log::info('GDPR erasure request executed as masking (nothing deleted)', ['email_hash' => hash('sha256', $email), 'deleted' => $deleted]);

            return ['deleted' => $deleted, 'apporteurs' => ['effaces' => $apporteurs['effaces'], 'a_verifier' => $apporteurs['a_verifier']], 'opt_out_added' => true, 'verification' => 'aucune', 'personnels' => $personnels, 'telephones' => $telephones,
                'a_verifier' => array_map(static fn (array $r): array => $r['a_verifier_ids'], $relevesTransmis)];
        }));
    }

    /**
     * Art. 21 depuis la console : la personne s'oppose sur tous les canaux, donc au téléphone aussi. Mêmes numéros que {@see self::erase()},
     * sans rien masquer. À rejouer par l'appelant ({@see VerrousContacts::rejouer()}), avec l'inscription au registre
     * et les mêmes `$vues` et `$transmissions` à chaque essai.
     *
     * Contacts transmis par les apporteurs : une fiche peut n'être reliée à cette adresse que par une transmission (l'adresse a rebondi, ou un humain l'a
     * corrigée). Elle refuse les appels elle aussi, et ses autres adresses, si personne d'autre ne les porte, sont opposées.
     *
     * @return array{adresses_liees: int, transmissions_a_verifier: int, telephones: list<string>} ses autres adresses, opposées ici ; transmissions qu'un humain doit regarder ; ses numéros en clair, jamais archivés ni rendus
     */
    public function opposerAuTelephone(string $email, string $source, string $reason, FichesVues $vues = new FichesVues, TransmissionsDuDemandeur $transmissions = new TransmissionsDuDemandeur(opposition: true)): array
    {
        $email = mb_strtolower(trim($email));
        $parties = self::verrouillerFiches($email, $vues, $transmissions);
        $releves = $transmissions->releves();
        // Le vivier aussi : `releverPartout()` ne le lit pas, et sous le rôle de l'application rien d'autre ne l'a lu.
        $auVivier = [];
        foreach (TransmissionsDuDemandeur::vivier() as $ws) {
            WorkspaceContext::run($ws, static function () use ($ws, $email, $vues, &$auVivier): void {
                array_push($auVivier, ...EffacementCoordonneesFiches::telephonesDesContacts($email, $ws));
                $vues->traces[$ws] = DB::select(...TransmissionsDuDemandeur::traces($ws, $email))[0];
            });
        }
        $depuis = array_filter(array_column($vues->traces, 'depuis'));
        $traces = ['depuis' => $depuis === [] ? null : (string) min($depuis), 'autre_nom' => in_array(true, array_column($vues->traces, 'autre_nom'), true), 'ecartee' => in_array(true, array_column($vues->traces, 'ecartee'), true)];
        $ecrits = static fn (array $champs): array => array_merge([], ...array_map(PersonneDuRefus::numerosDe(...), $champs)); // une seule écriture
        $noms = array_values(array_unique(array_merge([], ...array_column($releves, 'noms'))));
        // Sans transmission à elle, le relevé rend le nom lu à l'adresse dans cet espace : il ne dit pas qui parle.
        $donnes = array_values(array_unique(array_merge([], ...array_column(array_filter($releves, static fn (array $r): bool => $r['siennes'] !== []), 'noms'))));
        $transmis = array_merge([], ...array_column($releves, 'telephones'));
        $autresFiches = TransmissionsDuDemandeur::autresFiches($email, $donnes, [...array_values($vues->presse), ...TransmissionsDuDemandeur::candidatures($email)], $ecrits($transmis), $traces);
        $telephones = array_values(array_unique([...$vues->telephones, ...$auVivier, ...$autresFiches['siens'], ...$transmis]));
        $clesNom = array_values(array_unique(array_merge($vues->clesNom, ...array_column($releves, 'cles_nom'))));
        $opposables = EffacementCoordonneesFiches::releverPartout($email, $telephones, $clesNom)['opposables'];
        $douteuses = array_values(array_unique(array_merge([], ...array_column($releves, 'douteuses'))));
        // Connu des seules transmissions, un numéro qu'un candidat ou un média porte aussi reste ouvert : même règle que si la ligne avait été vidée avant.
        // Lu sur l'une de ses fiches (contact, `personnes`, presse, candidature), trouvée par son adresse ou reliée, corbeille comprise, il est à elle : opposé.
        $surSesFiches = [...$vues->telephones, ...$auVivier, ...$autresFiches['siens']];
        foreach ($releves as $espace => $releve) {
            $reliees = $releve['fiches'] === [] ? [] : WorkspaceContext::run((string) $espace, static fn (): array => PersonneDuRefus::lire((string) $espace, 'id = ANY(?::bigint[])', ['{' . implode(',', $releve['fiches']) . '}']));
            array_push($surSesFiches, ...array_map(static fn (stdClass $f): string => (string) $f->phone, $reliees));
        }
        $deSesFiches = $ecrits($surSesFiches);
        $laisses = TransmissionsDuDemandeur::auxCandidatsOuMedias($email, $noms, array_values(array_filter($opposables, static fn (string $n): bool => array_intersect(PersonneDuRefus::numerosDe($n), $deSesFiches) === [])));
        // Et si l'autre personne transmise à cette adresse a déjà disparu, on ne sait plus à laquelle est la transmission qui reste.
        $douteux = TransmissionsDuDemandeur::transmisDouteux($email, array_values(array_diff($ecrits($transmis), $deSesFiches)), $traces['autre_nom']);
        array_push($laisses, ...array_filter($opposables, static fn (string $n): bool => array_intersect(PersonneDuRefus::numerosDe($n), $douteux) !== []));
        $opposables = array_values(array_diff($opposables, $laisses));
        // À vérifier, une fois chacun : ce que les transmissions seules donnaient et qui reste ouvert, et ce que porte à son adresse une fiche peut-être à un autre.
        $laisses = array_unique(array_diff([...$ecrits([...$laisses, ...$autresFiches['douteux']]), ...array_diff($ecrits($transmis), $deSesFiches)], $ecrits($opposables)));
        $this->opposerNumeros($email, $telephones, $opposables, $source, $reason, $parties, $douteuses);

        $adresses = array_unique(array_merge([], ...array_column($releves, 'adresses')));
        foreach ($releves as $espace => $releve) {
            $transmissions->opposer((string) $espace, $email, $releve, $source === OppositionSortante::SOURCE_DEMANDE_SITE ? $source : OppositionSortante::SOURCE_ADRESSE_LIEE, $reason);
        }
        $aVerifier = array_sum(array_column($releves, 'a_verifier')) + count($douteuses) + count($laisses);
        if ($aVerifier > 0) { // aucune coordonnée au journal
            Log::warning('rgpd.transmissions_a_verifier', ['transmissions' => $aVerifier, 'motif' => $reason]);
        }

        // Deux personnes étaient connues à cette adresse et une transmission y a disparu : celle qui reste est peut-être à l'autre. Un humain la verra.
        $traces['autre_nom'] || $transmissions->mettreDeCote();

        return ['adresses_liees' => count($adresses), 'transmissions_a_verifier' => $aVerifier, 'telephones' => $telephones];
    }

    /**
     * Opposition GÉNÉRALE reçue du site, son adresse déjà inscrite : {@see self::opposerAuTelephone()}, avec la source « demande du site », donc rien ne repart
     * vers lui. Rejouable, et rejoué ici si la base l'annule pour un interblocage. Aucun opérateur ne regarde : ce qui reste à vérifier est compté au journal.
     *
     * @return list<string> ses numéros en clair, jamais archivés ni rendus
     */
    public function opposerDepuisLeSite(string $email): array
    {
        [$vues, $transmissions] = [new FichesVues, new TransmissionsDuDemandeur(opposition: true)];

        return VerrousContacts::rejouer(fn (): array => DB::transaction(
            fn (): array => $this->opposerAuTelephone($email, OppositionSortante::SOURCE_DEMANDE_SITE, 'gdpr_art21', $vues, $transmissions)['telephones'],
        ));
    }

    /**
     * Avant toute autre écriture : l'adresse, puis les fiches qu'une opposition va écrire (celles de l'adresse, de sa clé, de ses lignes de
     * presse, de ses transmissions d'apporteurs), dans l'ordre de {@see VerrousContacts::relus()}, espace par espace comme {@see EcartTelephone::marquerPorteurs()}.
     *
     * Les numéros et les noms sont lus avant ET après : une correction ou une fusion en cours a pu les déplacer. `$vues` retient le tout.
     *
     * @return array<string, array<int, stdClass>> par espace, les fiches vues à cette adresse et qui l'ont quittée depuis
     */
    private static function verrouillerFiches(string $email, FichesVues $vues, TransmissionsDuDemandeur $transmissions): array
    {
        if ($email === '') {
            return [];
        }
        $transmissions->verrouiller(EffacementCoordonneesFiches::espaces()); // même ordre partout : les décisions, l'adresse, puis les fiches
        VerrousContacts::adresse($email);
        $relever = static fn () => $vues->noterPersonne(EffacementCoordonneesFiches::telephonesDesContacts($email), EffacementCoordonneesFiches::clesNomDesContacts($email));
        $relever();
        $personKey = CleDePersonne::pour($email);
        $casses = FormesAdresse::cassesSql($email);
        $parties = [];
        $espaces = EffacementCoordonneesFiches::espaces();
        sort($espaces);
        foreach ($espaces as $espace) {
            $encore = [];
            $lire = static function () use ($espace, $email, $casses, $personKey, $vues, $transmissions, &$encore): array {
                $encore = array_column(PersonneDuRefus::lire($espace, 'email = ANY(?::citext[])', [$casses]), null, 'id');
                $vues->noter($espace, $encore);
                $memeCle = $personKey === null ? [] : array_column(PersonneDuRefus::lire($espace, 'person_key = ?', [$personKey]), 'id');

                $siennes = [...$vues->ids($espace), ...$memeCle, ...$transmissions->relever($espace, $email)['fiches']];
                [$traces, $valeurs] = TransmissionsDuDemandeur::traces($espace, $email);
                // Jointe aux traces de l'espace, une ligne toujours présente : une seule lecture par espace pour les deux.
                $lues = DB::select("SELECT t.*, j.* FROM ({$traces}) t LEFT JOIN (SELECT id, 'presse:' || id AS repere, contact_id, phone, created_at, email = ANY(?::citext[]) AND deleted_at IS NULL AS relie, " . PersonneDuRefus::nomSql("concat_ws(' ', first_name, last_name)") . ' AS nom
                    FROM journalists WHERE workspace_id = ? AND (email = ANY(?::citext[]) OR contact_id = ANY(?::bigint[]))) j ON true', [...$valeurs, $casses, $espace, $casses, '{' . implode(',', $siennes) . '}']);
                $vues->traces[$espace] = $lues[0];
                $presse = array_values(array_filter($lues, static fn (stdClass $l): bool => $l->id !== null));
                $vues->presse = array_column($presse, null, 'id') + $vues->presse;
                $liees = array_filter(array_map(static fn (stdClass $j): ?int => $j->relie ? $j->contact_id : null, $presse));

                return array_values(array_unique(array_map('intval', [...$siennes, ...$liees])));
            };
            WorkspaceContext::run($espace, static fn (): array => VerrousContacts::relus($espace, $lire));
            $parties[$espace] = array_diff_key($vues->fiches[$espace] ?? [], $encore);
        }
        $relever();

        return $parties;
    }

    /**
     * Inscrit les numéros opposables, puis ferme toutes les fiches de la personne, doublon sans adresse compris : reconnu à son nom, au même
     * numéro.
     *
     * @param  list<string>  $telephones  tous les siens
     * @param  list<string>  $opposables
     * @param  array<string, array<int, stdClass>>  $parties
     * @param  list<string>  $douteuses  ses adresses qu'une ligne douteuse porte aussi : elles ne font marquer personne
     */
    private function opposerNumeros(string $email, array $telephones, array $opposables, string $source, ?string $reason, array $parties, array $douteuses = []): void
    {
        foreach ($opposables as $telephone) {
            $this->dedup->addOptOut(null, $telephone, source: $source, reason: $reason, scopes: DeduplicationService::UNIVERS_OPPOSITION, marquer: false);
        }
        EcartTelephone::marquerPorteurs($telephones, null, PersonneDuRefus::parAdresse($email)->sansSuivre($douteuses)->avecFichesParties($parties));
    }

    /**
     * N13 — met à l'écart les propositions de tiers de ces fiches et/ou de
     * ces numéros : une MARQUE (`propositions_champs_ecartees`), jamais un
     * écrasement des valeurs ni une suppression. Espace par espace (RLS).
     * Rend le nombre de propositions nouvellement écartées.
     *
     * @param  list<string>  $telephones
     */
    private static function ecarterPropositions(FichesVues $vues, array $telephones): int
    {
        $variantes = [];
        foreach ($telephones as $t) {
            array_push($variantes, ...ListeSuppression::variantesTelephone($t));
        }
        $chiffres = array_values(array_unique(array_filter($variantes, static fn (string $v): bool => ctype_digit($v))));

        $total = 0;
        foreach (EffacementCoordonneesFiches::espaces() as $espace) {
            $total += WorkspaceContext::run($espace, static fn (): int => DB::affectingStatement(
                "INSERT INTO propositions_champs_ecartees (proposition_id, workspace_id, motif)
                 SELECT pc.id, pc.workspace_id, 'demande_effacement'
                   FROM propositions_champs pc
                  WHERE pc.workspace_id = ?::uuid
                    AND (
                        (pc.entite = 'personne' AND pc.entite_id = ANY (?::bigint[]))
                        OR (cardinality(?::text[]) > 0 AND (
                            regexp_replace(pc.valeur_proposee, '\D', '', 'g') = ANY (?::text[])
                            OR regexp_replace(coalesce(pc.valeur_actuelle, ''), '\D', '', 'g') = ANY (?::text[])
                            OR regexp_replace(coalesce(pc.valeur_remplacee, ''), '\D', '', 'g') = ANY (?::text[])
                        ))
                    )
                 ON CONFLICT (proposition_id) DO NOTHING",
                [$espace, '{' . implode(',', $vues->ids($espace)) . '}', '{' . implode(',', $chiffres) . '}', '{' . implode(',', $chiffres) . '}', '{' . implode(',', $chiffres) . '}', '{' . implode(',', $chiffres) . '}'],
            ));
        }

        return $total;
    }

    /**
     * Lot L4-C — les personnes d'une adresse : par l'adresse, OU par son
     * empreinte (`email_hash`, sha256 de l'adresse normalisée). Une personne
     * créée par un désabonnement ne porte PAS l'adresse en clair : sans
     * l'empreinte, l'effacement et la portabilité ne la trouveraient pas.
     */
    public static function personnesDe(string $email): Builder
    {
        $email = mb_strtolower(trim($email));

        return DB::table('personnes')->where(function (Builder $q) use ($email): void {
            $q->whereIn('email', FormesAdresse::casses($email))->orWhere('email_hash', hash('sha256', $email));
        });
    }
}
