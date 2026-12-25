<?php

/*
 * V4-03 — les cas des tableaux de `TableauNomsEtOppositionsTest`, cités aussi par `InventaireOppositionsTest`. Données entièrement
 * fictives. Une source de nom, un canal, un registre ou une marque ajoutés au CRM s'ajoutent ICI, en une ligne.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Contacts\AjoutContact;
use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\Company;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const V403T_SIRET = '10000000900017';
const V403T_EMAIL = 'accueil@oppose.example';
const V403T_TELEPHONE = '01 99 00 00 01';
const V403T_SITE = 'https://www.oppose.example/a';
const V403T_LINKEDIN = 'https://fr.linkedin.com/in/Camille-Fictivon-1/';

/** @param array<string, mixed> $valeurs */
function v403tFiche(array $valeurs = []): int
{
    return (int) DB::table('companies')->insertGetId($valeurs + ['workspace_id' => test()->ws, 'siren' => '100000009', 'siret' => V403T_SIRET,
        'denomination' => 'TOLERIE EXEMPLE', 'naf' => '62.01Z', 'legal_form' => '5710']);
}

/** @return array<string, ?string>|null */
function v403tLire(): ?array
{
    $ws = test()->ws;

    return WorkspaceContext::run($ws, fn (): ?array => app(Annuaire::class)->fiche($ws, V403T_SIRET));
}

/** @param array<string, mixed> $v */
function v403tContact(int $id, array $v): int
{
    return (int) DB::table('contacts')->insertGetId($v + ['workspace_id' => test()->ws, 'company_id' => $id, 'last_name' => 'Zzsansrapport']);
}

/** Le VRAI chemin des mentions légales : classement de l'adresse, puis écriture du contact. */
function v403tMentions(int $id, string $local, array $dirigeants = [], string $domaine = 'libre.example'): void
{
    $service = app(MentionsLegalesScraperService::class);
    $classe = (new ReflectionMethod($service, 'classifyEmail'))->invoke($service, "{$local}@{$domaine}", $dirigeants);
    (new ReflectionMethod($service, 'persistContact'))->invoke($service, Company::query()->findOrFail($id), "{$local}@{$domaine}", 'unknown', null, $classe);
}

/** @return array<string, Closure(int, string, string): mixed> façon de fabriquer un nom => geste(fiche, prénom, nom) */
function v403tFabriques(): array
{
    $champs = fn (Closure $v): Closure => fn (int $id, string $p, string $n) => v403tContact($id, $v($p, $n));
    $local = fn (string $motif): Closure => fn (int $id, string $p, string $n) => v403tMentions($id, strtolower(str_replace(['P', 'N'], [$p, $n], $motif)));

    return [
        'annuaire : contact' => $champs(fn ($p, $n) => ['first_name' => strtoupper("{$p} Jeanne"), 'last_name' => strtoupper($n), 'discovery_source' => 'annuaire-entreprises']),
        'annuaire : nom d’usage entre parenthèses' => $champs(fn ($p, $n) => ['first_name' => $p, 'last_name' => strtoupper("Zzautre ({$n})"), 'discovery_source' => 'annuaire-entreprises']),
        'annuaire : signals.legal' => fn (int $id, string $p, string $n) => DB::table('companies')->where('id', $id)->update(['signals' => json_encode(['legal' => ['dirigeants' => [['first_name' => $p, 'last_name' => $n]]]])]),
        'mentions : prénom.nom' => $local('P.N'),
        'mentions : nom.prénom' => $local('N.P'),
        'mentions : nom-prénom' => $local('N-P'),
        'mentions : initiale.nom' => $local('j.N'),
        'mentions : nom.initiale' => $local('N.j'),
        'mentions : prénom composé' => $local('P-jeanne.N'),
        'mentions : prénom.nom et chiffres' => $local('P.N38'),
        'mentions : mot-clé de service dans le prénom' => $local('jobert.N'),
        'mentions : mot-clé de service collé au prénom' => $local('mailys_N'),
        'mentions : service et nom' => $local('contact.N'),
        'mentions : un bloc prénom et nom' => $local('PN'),
        'mentions : un bloc nom et prénom' => $local('NP'),
        'mentions : un bloc initiale et nom' => $local('jN'),
        'mentions : un bloc nom et initiale' => $local('Nj'),
        'mentions : un bloc et chiffres' => $local('PN38'),
        'mentions : un bloc, nom entre deux mots' => $local('sciNpro'),
        'mentions : un bloc avec mot-clé' => $local('contactN'),
        'mentions : dirigeant reconnu à son seul prénom' => fn (int $id, string $p, string $n) => v403tMentions($id, strtolower("{$p}.{$n}"), [['first_name' => $p, 'last_name' => 'Zzautre']]),
        'mentions : nom.prénom, adresse retirée depuis' => function (int $id, string $p, string $n) {
            v403tMentions($id, strtolower("{$n}.{$p}"));
            DB::table('contacts')->where('company_id', $id)->update(['email' => null]);
        },
        'saisie à la main' => fn (int $id, string $p, string $n) => expect((new AjoutContact)->ajouter(test()->ws, ['first_name' => $p, 'last_name' => $n, 'email' => null, 'company_id' => $id, 'fonction' => null, 'provenance' => 'Salon fictif'], (string) Str::uuid())['etat'])->toBe('cree'),
        'saisie : tout dans le nom' => $champs(fn ($p, $n) => ['last_name' => "{$n} {$p}", 'discovery_source' => 'console']),
        'saisie : tout dans le prénom' => $champs(fn ($p, $n) => ['first_name' => "{$p} {$n}", 'last_name' => '-', 'discovery_source' => 'console']),
        'saisie : tout dans le prénom, initiale au nom' => $champs(fn ($p, $n) => ['first_name' => "{$p} {$n}", 'last_name' => $n[0] . '.', 'discovery_source' => 'console']),
        'import : champs inversés, nom en capitales' => $champs(fn ($p, $n) => ['first_name' => strtoupper($n), 'last_name' => $p, 'discovery_source' => 'console']),
        'collecte' => $champs(fn ($p, $n) => ['first_name' => null, 'last_name' => "Mme {$p} {$n}", 'discovery_source' => 'federations']),
        'collecte : à la corbeille' => $champs(fn ($p, $n) => ['first_name' => $p, 'last_name' => $n, 'deleted_at' => now()]),
        'personne rattachée' => fn (int $id, string $p, string $n) => DB::table('personnes')->insert(v403tPersonne($id) + ['first_name' => $p, 'last_name' => $n]),
        'professionnel de santé' => fn (int $id, string $p, string $n) => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'nom' => $n, 'prenom' => $p]),
        'professionnel de santé, par le SIREN' => fn (int $id, string $p, string $n) => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'siren' => '100000009', 'nom' => $n, 'prenom' => $p]),
        'journaliste' => fn (int $id, string $p, string $n) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'first_name' => $p, 'last_name' => $n]),
        'journaliste, par son média' => fn (int $id, string $p, string $n) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'media_id' => v403tMedia($id), 'first_name' => $p, 'last_name' => $n]),
    ];
}

/** @return array<string, mixed> */
function v403tPersonne(int $id): array
{
    return ['workspace_id' => test()->ws, 'company_id' => $id, 'person_key' => (string) Str::uuid(), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'];
}

/** @param array<string, mixed> $v */
function v403tMedia(int $id, array $v = []): int
{
    return (int) DB::table('media')->insertGetId($v + ['workspace_id' => test()->ws, 'company_id' => $id, 'name' => 'Media fictif', 'media_type' => 'presse_hebdo']);
}

function v403tUtilisateur(): string
{
    $id = (string) Str::uuid();
    DB::table('users')->insert(['id' => $id, 'name' => 'Fictif', 'email' => "u-{$id}@crm.example", 'password_hash' => 'x']);

    return $id;
}

/** @param array<string, mixed> $v */
function v403tJournaliste(array $v): int
{
    return (int) DB::table('journalists')->insertGetId($v + ['workspace_id' => test()->ws, 'first_name' => 'Camille', 'last_name' => 'Zzsansrapport']);
}

/** Une inscription à une séquence d'envoi ; `$evenement` : ce que la personne a répondu. @param array<string, mixed> $v */
function v403tInscription(int $id, array $v = [], ?string $evenement = null): void
{
    [$sequence, $inscription] = [(string) Str::uuid(), (string) Str::uuid()];
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => test()->ws, 'nom' => 'Fictive']);
    $v += ['empreinte_adresse' => hash('sha256', $inscription)] + (isset($v['contact_id']) || isset($v['personne_id']) ? [] : ['contact_id' => v403tContact($id, [])]);
    if (isset($v['personne_id'])) {
        // Une personne n'entre dans une séquence que si l'espace l'a ouvert.
        DB::table('envoi_reglages')->insertOrIgnore(['workspace_id' => test()->ws, 'cle' => 'envoi.population_personnes', 'valeur' => 'true', 'auteur' => 'test']);
        $v += ['population' => 'personnes', 'entreprise_id' => null];
    }
    DB::table('envoi_inscriptions')->insert($v + ['id' => $inscription, 'workspace_id' => test()->ws, 'sequence_id' => $sequence, 'entreprise_id' => $id,
        'prochaine_echeance' => now(), 'version_figee' => json_encode(['etapes' => [1]])]);
    if ($evenement !== null) {
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => test()->ws, 'inscription_id' => $inscription, 'entreprise_id' => $id, 'empreinte_adresse' => $v['empreinte_adresse'], 'evenement' => $evenement]);
    }
}

/** Une fiche qui n'est pas celle qu'on lit. */
function v403tAutreFiche(): int
{
    return (int) (DB::table('companies')->where('workspace_id', test()->ws)->where('siren', '300000007')->value('id')
        ?? v403tFiche(['siren' => '300000007', 'siret' => null, 'denomination' => 'AUTRE EXEMPLE']));
}

/** Une réponse reçue, rangée sous ce contact, dont le classement est `$classement`. */
function v403tReponse(int $contact, string $classement): void
{
    $e = hash('sha256', (string) Str::uuid());
    $evenement = DB::table('envoi_evenements')->insertGetId(['workspace_id' => test()->ws, 'boite' => 'b', 'uid_validity' => 1, 'uid' => random_int(1, 10 ** 9), 'empreinte_message' => $e,
        'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => $e, 'recu_le' => now()]);
    $reponse = DB::table('envoi_reponses')->insertGetId(['workspace_id' => test()->ws, 'evenement_id' => $evenement, 'objet_chiffre' => 'x', 'extrait_chiffre' => 'x', 'expediteur_chiffre' => 'x',
        'empreinte_expediteur' => $e, 'recue_le' => now(), 'conserver_jusqu_au' => '2031-01-01']);
    // La fiche d'abord, le classement ensuite : l'opposition n'est pas sur la ligne qui porte le contact.
    $ligne = ['workspace_id' => test()->ws, 'reponse_id' => $reponse, 'confiance' => 100, 'auteur' => 'humain'];
    DB::table('envoi_reponses_classements')->insert($ligne + ['geste' => 'fiche', 'classement' => 'question', 'contact_id' => $contact]);
    DB::table('envoi_reponses_classements')->insert($ligne + ['geste' => 'classement', 'classement' => $classement]);
}

/** @param array<string, mixed> $charge */
function v403tTransmission(int $id, string $statut, array $charge = []): void
{
    DB::table('reseau_enrichissements')->insert(['workspace_id' => test()->ws, 'event_id' => (string) Str::uuid(), 'subject_ref' => 'site:transmission:' . Str::uuid(), 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
        'type' => 'entreprise', 'charge' => json_encode((object) $charge), 'action_proposee' => 'creer', 'statut' => $statut, 'cible_entreprise_id' => $id]);
}

/** Un commercial collecté, dont un canal est fermé si `$canalFerme`, sans rien au registre durable. @param array<string, mixed> $v */
function v403tCommercial(array $v, ?string $canalFerme): string
{
    [$site, $id] = [(string) Str::uuid(), (string) Str::uuid()];
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => test()->ws, 'domaine' => 's-' . substr($site, 0, 8) . '.example']);
    DB::table('commerciaux_collectes')->insert($v + ['id' => $id, 'workspace_id' => test()->ws, 'site_id' => $site, 'url' => "https://annonces.example/{$id}", 'moteur' => 'http']);
    $canalFerme !== null && DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => test()->ws, 'commercial_id' => $id, 'canal' => $canalFerme, 'source' => 'test']);

    return $id;
}

/** @return array<string, array{string, Closure(int, string): mixed}> canal => [nature, geste(fiche, valeur)] */
function v403tCanaux(): array
{
    $colonne = fn (string $c): Closure => fn (int $id, string $v) => DB::table('companies')->where('id', $id)->update([$c => $v]);
    $json = fn (string $c, Closure $forme): Closure => fn (int $id, string $v) => DB::table('companies')->where('id', $id)->update([$c => json_encode($forme($v))]);
    $contact = fn (string $c): Closure => fn (int $id, string $v) => v403tContact($id, [$c => $v]);
    $contactJson = fn (string $c): Closure => fn (int $id, string $v) => v403tContact($id, [$c => json_encode([['valeur' => $v]])]);
    $affaire = fn (string $c): Closure => function (int $id, string $v) use ($c) {
        $autre = v403tFiche(['siren' => '200000008', 'siret' => null]);
        DB::table('deals')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'primary_contact_id' => v403tContact($autre, [$c => $v])]);
    };
    $table = fn (string $t, string $c, array $plus = []): Closure => fn (int $id, string $v) => DB::table($t)->insert(['workspace_id' => test()->ws, 'company_id' => $id, $c => $v] + $plus);
    $media = fn (string $c): Closure => fn (int $id, string $v) => v403tMedia($id, [$c => $v]);
    // Rangées dans un JSON : `socials` (dont `contact_channels`) d'un média ou d'un journaliste, `metadata` ou `sources` d'un contact.
    $dansJson = fn (string $canal): array => [
        'média, socials' => fn (int $id, string $v) => v403tMedia($id, ['socials' => json_encode(['autre' => "voir {$v}"])]),
        'média, socials.contact_channels' => fn (int $id, string $v) => v403tMedia($id, ['socials' => json_encode(['contact_channels' => [$canal => [$v]]])]),
        'média relié par le SIREN' => fn (int $id, string $v) => v403tMedia($id, ['company_id' => null, 'siren' => '100000009', 'socials' => json_encode([$canal => $v])]),
        'journaliste, socials' => fn (int $id, string $v) => v403tJournaliste(['company_id' => $id, 'socials' => json_encode([$canal => $v])]),
        'journaliste du média, socials' => fn (int $id, string $v) => v403tJournaliste(['media_id' => v403tMedia($id), 'socials' => json_encode(['contact_channels' => [$canal => [$v]]])]),
        'contact, metadata' => $contactJson('metadata'),
        'contact, sources' => $contactJson('sources'),
        'transmission d’un apporteur' => fn (int $id, string $v) => v403tTransmission($id, 'a_valider', ['personne' => [$canal => $v]]),
    ];
    $canaux = [
        'email' => [
            'email_generic' => $colonne('email_generic'),
            'contact_channels.emails' => $json('signals', fn ($v) => ['contact_channels' => ['emails' => [$v]]]),
            'contact_channels.details' => $json('signals', fn ($v) => ['contact_channels' => ['details' => [$v => ['type' => 'generique']]]]),
            'signals, ailleurs' => $json('signals', fn ($v) => ['autre' => ['note' => "écrire à {$v}, le matin"]]),
            'metadata, ailleurs' => $json('metadata', fn ($v) => ['ancien' => [['email' => $v]]]),
            'contact' => $contact('email'),
            'contact d’une affaire' => $affaire('email'),
            'personne' => fn (int $id, string $v) => DB::table('personnes')->insert(v403tPersonne($id) + ['email' => $v]),
            'professionnel de santé' => $table('health_practitioners', 'email'),
            'journaliste' => $table('journalists', 'email'),
            'média' => $media('email'),
            'personne, empreinte seule' => fn (int $id, string $v) => DB::table('personnes')->insert(v403tPersonne($id) + ['email_hash' => ListeSuppression::empreinte($v)]),
            'inscription à un envoi, empreinte seule' => fn (int $id, string $v) => v403tInscription($id, ['empreinte_adresse' => ListeSuppression::empreinte($v)]),
            'contact inscrit par une autre fiche, empreinte seule' => fn (int $id, string $v) => v403tInscription(v403tAutreFiche(), ['contact_id' => v403tContact($id, []), 'empreinte_adresse' => ListeSuppression::empreinte($v)]),
            'contact d’une affaire inscrit ailleurs, empreinte seule' => function (int $id, string $v) {
                $contact = v403tContact($autre = v403tAutreFiche(), ['last_name' => 'Zzaffaire']);
                DB::table('deals')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'primary_contact_id' => $contact]);
                v403tInscription($autre, ['contact_id' => $contact, 'empreinte_adresse' => ListeSuppression::empreinte($v)]);
            },
            'personne inscrite à un envoi, empreinte seule' => fn (int $id, string $v) => v403tInscription($id, ['personne_id' => DB::table('personnes')->insertGetId(v403tPersonne($id)), 'empreinte_adresse' => ListeSuppression::empreinte($v)]),
            'contact, ancien lien de désinscription, empreinte seule' => fn (int $id, string $v) => DB::table('envoi_liens_desinscription')->insert(['workspace_id' => test()->ws, 'empreinte_adresse' => ListeSuppression::empreinte($v), 'contact_id' => v403tContact($id, [])]),
            ...$dansJson('emails'),
        ],
        'telephone' => [
            'phone' => $colonne('phone'),
            'contact_channels.phones' => $json('signals', fn ($v) => ['contact_channels' => ['phones' => [$v]]]),
            'signals, ailleurs' => $json('signals', fn ($v) => ['autre' => "standard : {$v}."]),
            'signals, deux numéros' => $json('signals', fn ($v) => ['autre' => "01 99 00 00 08 / {$v} / +32 2 000 00 00"]),
            'signals, avec indicatif' => $json('signals', fn ($v) => ['autre' => 'tél. +33 (0)' . substr($v, 1)]),
            'metadata, ailleurs' => $json('metadata', fn ($v) => ['telephone_source' => $v]),
            'contact' => $contact('phone'),
            'contact d’une affaire' => $affaire('phone'),
            'personne' => fn (int $id, string $v) => DB::table('personnes')->insert(v403tPersonne($id) + ['phone' => $v]),
            'professionnel de santé' => $table('health_practitioners', 'phone'),
            'journaliste' => $table('journalists', 'phone'),
            'média' => $media('phone'),
            ...$dansJson('phones'),
        ],
        'site' => [
            'website' => $colonne('website'),
            'contact_channels.sites' => $json('signals', fn ($v) => ['contact_channels' => ['sites' => [$v]]]),
            'legal.siteweb' => $json('signals', fn ($v) => ['legal' => ['siteweb' => $v]]),
            'contact_form_url' => $json('signals', fn ($v) => ['contact_form_url' => $v]),
            'metadata, site de l’entreprise' => $json('metadata', fn ($v) => ['site_entreprise' => ['url' => $v]]),
            'signals, dans une phrase' => $json('signals', fn ($v) => ['autre' => "(voir {$v})."]),
            'média' => $media('website'),
            'contact, twitter_url' => $contact('twitter_url'),
            'journaliste, source_url' => fn (int $id, string $v) => v403tJournaliste(['company_id' => $id, 'source_url' => $v]),
            ...$dansJson('sites'),
        ],
        'linkedin' => [
            'linkedin_url' => $colonne('linkedin_url'),
            'contact_channels.linkedin' => $json('signals', fn ($v) => ['contact_channels' => ['linkedin' => [$v]]]),
            'contact_channels.sites' => $json('signals', fn ($v) => ['contact_channels' => ['sites' => [$v]]]),
            'website' => $colonne('website'),
            'metadata, ailleurs' => $json('metadata', fn ($v) => ['profil' => $v]),
            'signals, dans une phrase' => $json('signals', fn ($v) => ['autre' => "(voir {$v})."]),
            'contact' => $contact('linkedin_url'),
            'contact d’une affaire' => $affaire('linkedin_url'),
            'journaliste' => fn (int $id, string $v) => DB::table('journalists')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'linkedin_slug' => 'camille-fictivon-1']),
            'prospect LinkedIn, par le SIREN' => fn (int $id, string $v) => DB::table('pl_prospects')->insert(['id' => (string) Str::uuid(), 'workspace_id' => test()->ws, 'expediteur_user_id' => v403tUtilisateur(),
                'siren' => '100000009', 'linkedin_slug' => 'camille-fictivon-1', 'source' => 'recherche', 'source_le' => '2026-11-01']),
            ...$dansJson('linkedin'),
        ],
    ];
    $plat = [];
    foreach ($canaux as $nature => $gestes) {
        foreach ($gestes as $nom => $geste) {
            $plat["{$nature} : {$nom}"] = [$nature, $geste];
        }
    }

    return $plat;
}

/** @return array<string, array{list<string>, Closure(): mixed}> registre => [natures jugées, inscription] */
function v403tRegistres(): array
{
    $h = ListeSuppression::empreinte(...);
    $registre = fn (string $portee, string $empreinte, ?string $valeur): Closure => fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => test()->ws, 'portee' => $portee,
        'empreinte' => $empreinte, 'valeur' => $valeur, 'valeur_chiffree' => $valeur === null ? 'fictif' : null, 'motif' => 'fictif', 'auteur' => 'test']);
    $optOut = fn (Closure $v): Closure => fn () => DB::table('opt_out')->insert($v() + ['scope' => 'business', 'source' => 'test']);
    $commerciaux = fn (string $nature, string $valeur): Closure => fn () => DB::table('commerciaux_collectes_oppositions')->insert(['workspace_id' => test()->ws, 'nature' => $nature, 'empreinte' => hash('sha256', $valeur)]);

    return [
        'opt_out business' => [['email'], $optOut(fn () => ['email_hash' => $h(V403T_EMAIL)])],
        'opt_out lettre' => [['email'], $optOut(fn () => ['email_hash' => $h(V403T_EMAIL), 'scope' => 'lettre'])],
        'opt_out réseau' => [['email'], $optOut(fn () => ['email_hash' => $h(V403T_EMAIL), 'scope' => 'reseau'])],
        'liste de suppression' => [['email'], fn () => DB::table('email_suppressions')->insert(['email_hash' => $h(V403T_EMAIL), 'reason' => 'complaint', 'source' => 'test'])],
        'demande d’effacement' => [['email'], fn () => DB::table('rgpd_requests')->insert(['workspace_id' => test()->ws, 'type' => 'erasure', 'subject_email' => V403T_EMAIL])],
        'réponse STOP à un envoi' => [['email'], fn () => v403tInscription(v403tAutreFiche(), ['empreinte_adresse' => $h(V403T_EMAIL), 'statut' => 'terminee'], 'stop')],
        'commercial, e-mail fermé' => [['email'], fn () => v403tCommercial(['email_empreinte' => $h(V403T_EMAIL)], 'email')],
        'commercial, appel fermé' => [['telephone'], fn () => v403tCommercial(['telephone' => '+33199000001'], 'appel')],
        'commercial, SMS fermé, ancien numéro' => [['telephone'], fn () => DB::table('commerciaux_collectes_historique')->insert(['workspace_id' => test()->ws, 'champ' => 'telephone', 'valeur' => '+33199000001',
            'commercial_id' => v403tCommercial(['telephone' => '+33199000002'], 'sms')])],
        'commercial, page, un canal fermé' => [['site'], fn () => v403tCommercial(['url' => V403T_SITE], 'email')],
        'commerciaux, url d’un site, autre écriture' => [['site'], $commerciaux('url', 'http://oppose.example/a/')],
        'commerciaux, url d’un profil, autre écriture' => [['linkedin'], $commerciaux('url', 'https://www.linkedin.com/in/camille-fictivon-1')],
        'demande RGPD' => [['email'], fn () => DB::table('rgpd_requests')->insert(['workspace_id' => test()->ws, 'type' => 'opposition', 'subject_email' => V403T_EMAIL])],
        'personne mise à l’écart' => [['email'], fn () => DB::table('personnes')->insert(['workspace_id' => test()->ws, 'person_key' => 'q', 'email_hash' => $h(V403T_EMAIL), 'opposition_at' => now(), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b'])],
        'désinscription d’un envoi' => [['email'], function () use ($h) {
            $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => test()->ws, 'empreinte_adresse' => $h(V403T_EMAIL)]);
            DB::table('envoi_oppositions')->insert(['workspace_id' => test()->ws, 'lien_id' => $lien, 'empreinte_adresse' => $h(V403T_EMAIL), 'canal' => 'page']);
        }],
        'registre, adresse' => [['email'], $registre('adresse', hash('sha256', V403T_EMAIL), null)],
        'registre, domaine' => [['email', 'site'], $registre('domaine', hash('sha256', 'oppose.example'), 'oppose.example')],
        'commerciaux, adresse' => [['email'], $commerciaux('email', V403T_EMAIL)],
        'opt_out téléphone en clair' => [['telephone'], $optOut(fn () => ['phone' => '+33199000001'])],
        'opt_out téléphone en empreinte' => [['telephone'], $optOut(fn () => ['phone_hash' => NormaliseurTelephone::empreinte('0199000001')])],
        'registre, téléphone' => [['telephone'], fn () => $registre('telephone', OppositionParCanal::empreinteTelephone('+33199000001'), null)()],
        'registre, téléphone, ancien format' => [['telephone'], $registre('telephone', hash('sha256', '+33199000001'), null)],
        'commerciaux, téléphone' => [['telephone'], $commerciaux('telephone', '+33199000001')],
        'commerciaux, url d’un site' => [['site'], $commerciaux('url', V403T_SITE)],
        'commerciaux, url d’un profil' => [['linkedin'], $commerciaux('url', V403T_LINKEDIN)],
        'registre LinkedIn' => [['linkedin'], fn () => DB::table('envoi_oppositions_linkedin')->insert(['id' => (string) Str::uuid(), 'workspace_id' => test()->ws, 'empreinte' => RegistreOppositionLinkedin::empreinte('camille-fictivon-1'), 'valeur_chiffree' => 'fictif', 'source' => 'manuel', 'motif' => 'fictif', 'auteur' => 'test'])],
    ];
}

/** @return list<array{string, string}> */
function v403tCroisements(): array
{
    $cas = [];
    foreach (v403tCanaux() as $canal => [$nature]) {
        foreach (v403tRegistres() as $registre => [$natures]) {
            // Impossible par nature : ce registre ne garde qu'une empreinte de la page, majuscules comprises, et ces lignes le seul
            // profil en minuscules ; et une empreinte d'adresse ne dit pas son domaine.
            $aveugle = ($registre === 'commerciaux, url d’un profil' && in_array($canal, ['linkedin : journaliste', 'linkedin : prospect LinkedIn, par le SIREN'], true))
                || ($registre === 'registre, domaine' && str_ends_with($canal, 'empreinte seule'));
            if (in_array($nature, $natures, true) && ! $aveugle) {
                $cas["{$canal} × {$registre}"] = [$canal, $registre];
            }
        }
    }

    return $cas;
}

/** @return array<string, Closure(int, bool): mixed> marque d'opposition => geste(fiche, posée ?), SANS aucune coordonnée ni registre */
function v403tMarques(): array
{
    $meta = fn (array $m): Closure => fn (int $id, bool $oui) => v403tContact($id, ['metadata' => json_encode($oui ? $m : ['kind' => 'console', 'retire_console_le' => '2026-01-01', 'motif' => 'doublon'])]);
    $ecart = ['mis_a_l_ecart_le' => '2026-01-01', 'motif' => 'opposition'];
    $ailleurs = fn (array $v): int => v403tContact(v403tFiche(['siren' => '300000007', 'siret' => null]), $v);
    $contactEcarte = fn (bool $oui): array => ['metadata' => json_encode($oui ? $ecart : []), 'deleted_at' => now()];
    $opposee = fn (bool $oui): array => ['opposition_at' => $oui ? now() : null];

    return [
        'contact mis à l’écart' => $meta($ecart),
        'contact, opposition presse' => $meta(['opposition_presse_le' => '2026-01-01']),
        'contact, téléphone mis à l’écart' => $meta(['telephone_ecarte_le' => '2026-01-01']),
        'contact, demande d’effacement' => $meta(['motif' => 'demande_effacement']),
        'contact d’une affaire' => fn (int $id, bool $oui) => DB::table('deals')->insert(['workspace_id' => test()->ws, 'company_id' => $id, 'primary_contact_id' => $ailleurs($contactEcarte($oui))]),
        'contact d’une personne rattachée' => fn (int $id, bool $oui) => DB::table('personnes')->insert(v403tPersonne($id) + ['contact_id' => $ailleurs($contactEcarte($oui))]),
        'contact d’un journaliste' => fn (int $id, bool $oui) => v403tJournaliste(['company_id' => $id, 'contact_id' => $ailleurs($contactEcarte($oui))]),
        'contact d’un journaliste du média' => fn (int $id, bool $oui) => v403tJournaliste(['media_id' => v403tMedia($id), 'contact_id' => $ailleurs($contactEcarte($oui))]),
        'contact désinscrit d’un envoi, adresse changée depuis' => function (int $id, bool $oui) {
            $e = hash('sha256', 'ancienne');
            $lien = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => test()->ws, 'empreinte_adresse' => $e, 'contact_id' => v403tContact($id, [])]);
            $oui && DB::table('envoi_oppositions')->insert(['workspace_id' => test()->ws, 'lien_id' => $lien, 'empreinte_adresse' => $e, 'canal' => 'page']);
        },
        'personne opposée' => fn (int $id, bool $oui) => DB::table('personnes')->insert(v403tPersonne($id) + $opposee($oui)),
        'personne opposée, reliée par son contact' => fn (int $id, bool $oui) => DB::table('personnes')->insert(['company_id' => null, 'contact_id' => v403tContact($id, [])] + v403tPersonne($id) + $opposee($oui)),
        'personne opposée, même clé qu’un contact' => function (int $id, bool $oui) use ($opposee) {
            v403tContact($id, ['person_key' => 'cle-fictive']);
            DB::table('personnes')->insert(['company_id' => null, 'person_key' => 'cle-fictive'] + v403tPersonne($id) + $opposee($oui));
        },
        'personne, dernier accord retiré' => fn (int $id, bool $oui) => DB::table('personnes')->insert(v403tPersonne($id) + ['consentements' => json_encode([
            ['nature' => $oui ? 'retrait' : 'optin', 'date' => '2026-02-01T00:00:00Z'], ['nature' => $oui ? 'optin' : 'retrait', 'date' => '2026-01-01T00:00:00Z'], ['nature' => 'information', 'date' => '2026-03-01T00:00:00Z']])]),
        'personne désabonnée' => fn (int $id, bool $oui) => DB::table('abonnements')->insert(['workspace_id' => test()->ws, 'personne_id' => DB::table('personnes')->insertGetId(v403tPersonne($id)), 'canal' => 'lettre',
            'statut' => $oui ? 'desabonne' : 'abonne', 'abonne_at' => now(), 'dernier_evenement_at' => now()]),
        'journaliste opposé' => fn (int $id, bool $oui) => v403tJournaliste(['company_id' => $id, 'opt_out' => $oui]),
        'journaliste du média opposé' => fn (int $id, bool $oui) => v403tJournaliste(['media_id' => v403tMedia($id), 'opt_out' => $oui]),
        'journaliste du média relié par le SIREN' => fn (int $id, bool $oui) => v403tJournaliste(['media_id' => v403tMedia($id, ['company_id' => null, 'siren' => '100000009']), 'opt_out' => $oui]),
        'journaliste opposé, relié par son contact' => fn (int $id, bool $oui) => v403tJournaliste(['contact_id' => v403tContact($id, []), 'opt_out' => $oui]),
        'envoi arrêté pour opposition' => fn (int $id, bool $oui) => v403tInscription($id, ['statut' => 'arretee', 'motif_arret' => $oui ? 'opposition' : 'reponse']),
        'envoi arrêté par la garde d’opposition' => fn (int $id, bool $oui) => v403tInscription($id, ['statut' => 'arretee', 'motif_arret' => $oui ? 'garde:opposition' : 'entreprise_arretee']),
        'réponse STOP à un envoi' => fn (int $id, bool $oui) => v403tInscription($id, ['statut' => 'terminee'], $oui ? 'stop' : 'reponse'),
        'contact inscrit par une autre fiche, envoi arrêté pour opposition' => fn (int $id, bool $oui) => v403tInscription(v403tAutreFiche(), ['contact_id' => v403tContact($id, []), 'statut' => 'arretee', 'motif_arret' => $oui ? 'opposition' : 'reponse']),
        'contact inscrit par une autre fiche, réponse STOP' => fn (int $id, bool $oui) => v403tInscription(v403tAutreFiche(), ['contact_id' => v403tContact($id, []), 'statut' => 'terminee'], $oui ? 'stop' : 'reponse'),
        'personne inscrite à un envoi, arrêté pour opposition' => fn (int $id, bool $oui) => v403tInscription($id, ['personne_id' => DB::table('personnes')->insertGetId(v403tPersonne($id)), 'statut' => 'arretee', 'motif_arret' => $oui ? 'stop' : 'reponse']),
        'contact d’une réponse classée STOP' => fn (int $id, bool $oui) => v403tReponse(v403tContact($id, []), $oui ? 'stop' : 'refus'),
        'transmission d’un apporteur opposée' => fn (int $id, bool $oui) => v403tTransmission($id, $oui ? 'opposee' : 'remplacee'),
        'transmission d’un apporteur effacée' => fn (int $id, bool $oui) => v403tTransmission($id, $oui ? 'effacee' : 'annulee'),
    ];
}

/*
 * Noms à particule — le tableau croise DEUX moitiés indépendantes, qui se rejoignent sur le nom collé (« legall ») :
 *  - la SOCIÉTÉ : chaque écriture × seule, suivie, précédée ou entourée d'un autre mot → le nom collé est cherché ;
 *  - la BASE : chaque écriture × seule, suivie ou précédée d'un autre nom × chaque table → le nom collé est trouvé.
 * Toute paire (écriture de la société, écriture de la base) est donc couverte. Un nom nouveau s'ajoute en une ligne.
 */

/** @return array<string, array{list<string>, string}> nom collé => [particules, reste] ; une particule finie par « ' » s'élide ; reste accentué */
function v403tNomsAParticule(): array
{
    return [
        'legall' => [['le'], 'gâll'], 'delattre' => [['de'], 'lâttre'], 'dupre' => [['du'], 'pré'], 'bensaid' => [['ben'], 'saïd'], 'saintmartin' => [['saint'], 'martín'],
        'macgregor' => [['mac'], 'grégor'], 'aitsaid' => [['ait'], 'saïd'], 'ledu' => [['le'], 'dû'], 'desaint' => [['de'], 'saînt'],
        'delatour' => [['de', 'la'], 'toûr'], 'vandermeer' => [['van', 'der'], 'méer'], 'vandenberg' => [['van', 'den'], 'bérg'],
        'dangelo' => [["d'"], 'angélo'], 'lhermite' => [["l'"], 'hérmite'], 'mbarek' => [["m'"], 'bárek'], 'ndiaye' => [["n'"], 'diàye'], 'obrien' => [["o'"], 'brién'],
        'delisle' => [['de', "l'"], 'îsle'], 'dellorto' => [["dell'"], 'ortò'],
    ];
}

/** @return array<string, string> écriture => nom, en minuscules et sans accent, sauf les écritures « accent » */
function v403tEcrituresDuNom(string $colle): array
{
    [$particules, $accentue] = v403tNomsAParticule()[$colle];
    $reste = Str::ascii($accentue);
    $assembler = static fn (string $separateur, string $fin): string => implode('', array_map(static fn (string $p): string => rtrim($p, "'") . $separateur, $particules)) . $fin;
    $ecritures = ['collé' => $colle, 'espace' => $assembler(' ', $reste), 'tiret' => $assembler('-', $reste), 'accent, collé' => $assembler('', $accentue), 'accent, espace' => $assembler(' ', $accentue)];
    if (str_ends_with(implode('', $particules), "'")) {
        foreach (['apostrophe' => "'", 'apostrophe courbe' => '’', 'apostrophe et espace' => "' ", 'apostrophe courbe et espace' => '’ '] as $nom => $signe) {
            $debut = implode('', array_map(static fn (string $p): string => str_ends_with($p, "'") ? rtrim($p, "'") . $signe : $p . ' ', $particules));
            $ecritures += [$nom => $debut . $reste, "accent, {$nom}" => $debut . $accentue];
        }
    }
    if (count($particules) === 2) {
        [$p, $q] = [$particules[0], rtrim($particules[1], "'")];
        $ecritures += ['particules collées' => "{$p}{$q} {$reste}", 'seconde particule collée' => "{$p} {$q}{$reste}", 'espace puis tiret' => "{$p} {$q}-{$reste}", 'tiret puis espace' => "{$p}-{$q} {$reste}"];
    }

    return $ecritures;
}

/** @return array<string, string> place => dénomination, « # » pour le nom */
function v403tPlacesDansLaSociete(): array
{
    return ['seul' => '# SAS', 'suivi' => '# BTP SAS', 'précédé' => 'GARAGE #', 'entouré' => 'SARL GARAGE # & FILS', 'suivi d’un tiret' => '#-FICTIVON SAS'];
}

/** @return array<string, Closure(int, string): mixed> où quelqu'un est rangé => geste(autre fiche, nom) */
function v403tRangements(): array
{
    return [
        'contact, nom' => fn (int $id, string $n) => v403tContact($id, ['first_name' => 'Camille', 'last_name' => $n]),
        'contact, prénom' => fn (int $id, string $n) => v403tContact($id, ['first_name' => $n]),
        'contact, à la corbeille' => fn (int $id, string $n) => v403tContact($id, ['last_name' => $n, 'deleted_at' => now()]),
        'personne' => fn (int $id, string $n) => DB::table('personnes')->insert(v403tPersonne($id) + ['first_name' => 'Camille', 'last_name' => $n]),
        'journaliste' => fn (int $id, string $n) => v403tJournaliste(['last_name' => $n]),
        'professionnel de santé' => fn (int $id, string $n) => DB::table('health_practitioners')->insert(['workspace_id' => test()->ws, 'nom' => $n, 'prenom' => 'Camille']),
        'commercial collecté' => fn (int $id, string $n) => v403tCommercial(['nom' => "Camille {$n}"], null),
    ];
}

/**
 * Limites ÉCRITES de la recherche dans `contacts` (index sans accent, corbeille hors de la recherche par morceau) : un nom composé
 * accentué ou à la corbeille, et les écritures rares quand elles sont en plus accentuées ou à la corbeille.
 */
function v403tHorsDePortee(string $rangement, string $ecriture, string $place): bool
{
    $rare = str_contains($ecriture, 'et espace') || in_array($ecriture, ['particules collées', 'espace puis tiret', 'tiret puis espace'], true);
    $exacte = str_starts_with($ecriture, 'accent') || $rangement === 'contact, à la corbeille';

    return str_starts_with($rangement, 'contact') && $exacte && ($place !== 'seul' || $rare);
}
