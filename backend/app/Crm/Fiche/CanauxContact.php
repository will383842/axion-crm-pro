<?php

namespace App\Crm\Fiche;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Crm\Telephone\EtatAppel;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Lot 3 F5 — coordonnées d'une personne et opposition par canal, agrégées sur tous ses contacts (même `person_key`).
 *
 * Une ligne par canal (`email`, `appel`, `sms`, `lettre`, `reseau`). Granularité réelle : `appel` et `sms` partagent le registre
 * téléphone. Une erreur de lecture rend `inconnu` (traité comme opposé). Le geste « mettre à l'écart » n'inscrit qu'au registre :
 * rien n'est supprimé, aucune levée n'existe. Valeurs masquées À LA SOURCE sans `contacts.view_pii`.
 * Corbeille (`deleted_at`) : une coordonnée supprimée n'est jamais AFFICHÉE, mais elle compte toujours pour l'état d'opposition
 * et pour la mise à l'écart (une opposition survit à la corbeille).
 * Téléphone : le geste marque aussi les fiches de la personne ({@see EcartTelephone}), pour que le refus survive à la correction du
 * numéro. Un numéro illisible sans opposition réelle est `inconnu`, jamais `oppose` : le geste reste offert.
 */
final class CanauxContact
{
    public const CANAUX = ['email', 'appel', 'sms', 'lettre', 'reseau'];

    public const CIBLES = ['email', 'telephone'];

    public const MOTIF = 'mise_a_l_ecart_fiche';

    public function __construct(private readonly StatutOpposition $statut, private readonly OppositionParCanal $parCanal, private readonly RegistreOppositionManuel $registre) {}

    /**
     * @param  array{etat: string, motif: string|null}|null  $appel  le verdict de l'appel ({@see EtatAppel}), si l'appelant l'a déjà lu
     * @return array{canaux: list<array<string, mixed>>, generique: array{valeur: ?string, dernier_recours: true}|null}
     */
    public function lire(string $ws, string $personKey, ?array $appel = null): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $personKey, $appel): array {
            ['emails' => $emails, 'tels' => $tels, 'email' => $email, 'tel' => $tel, 'generique' => $generique, 'efface' => $efface, 'ecarte' => $ecarte] = $this->coordonnees($ws, $personKey);
            try {
                $etats = DB::transaction(fn (): array => $this->etats($ws, $personKey, $emails, $tels, $efface, $ecarte));
            } catch (Throwable) {
                $etats = array_fill_keys(self::CANAUX, ['inconnu', []]); // échec fermé
                if ($ecarte) { // la marque, elle, a été lue
                    $etats['appel'] = $etats['sms'] = ['oppose', ['registre']];
                }
            }
            $etats = $this->commeUnAppel($ws, $personKey, $etats, $appel);
            $masquer = MasquageCoordonnees::requis();
            $valeurs = ['email' => $email, 'appel' => $tel, 'sms' => $tel, 'lettre' => $email, 'reseau' => $email];
            $ecartable = ['email' => $emails === [] ? null : 'email', 'appel' => $tels === [] ? null : 'telephone', 'sms' => $tels === [] ? null : 'telephone'];
            $canaux = [];
            foreach (self::CANAUX as $c) {
                $v = $valeurs[$c];
                $canaux[] = [
                    'canal' => $c,
                    'valeur' => $v === null ? null : ($masquer ? ($c === 'appel' || $c === 'sms' ? MasquageCoordonnees::telephone($v) : MasquageCoordonnees::email($v)) : $v),
                    'etat' => $etats[$c][0],
                    'motifs' => $etats[$c][1],
                    'ecartable' => $ecartable[$c] ?? null,
                ];
            }
            $g = $generique === null ? null : ['valeur' => $masquer ? MasquageCoordonnees::email($generique) : $generique, 'dernier_recours' => true];

            return ['canaux' => $canaux, 'generique' => $g];
        });
    }

    /**
     * Le verdict que l'appel recevra ({@see EtatAppel}), sur la fiche qu'il viserait : l'écran n'invite jamais à un appel que le serveur refuse. Un SMS suit.
     *
     * @param  array<string, array{0: string, 1: list<string>}>  $etats
     * @param  array{etat: string, motif: string|null}|null  $appel
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function commeUnAppel(string $ws, string $personKey, array $etats, ?array $appel): array
    {
        if ($appel === null) {
            $contact = DB::table('contacts')->where('workspace_id', $ws)->where('person_key', $personKey)->orderByRaw('deleted_at IS NOT NULL, id DESC')->value('id');
            if ($contact === null) {
                return $etats;
            }
            $appel = (new EtatAppel)->pourContact($ws, (int) $contact);
        }
        foreach ($appel['etat'] === StatutTelephone::OUVERT ? [] : ['appel', 'sms'] as $c) {
            if ($appel['etat'] === StatutTelephone::INCONNU) {
                $etats[$c] = $etats[$c][0] === 'oppose' ? $etats[$c] : ['inconnu', []];

                continue;
            }
            // Le refus est celui de l'adresse, sauf un rebond ; de l'entreprise si l'adresse n'a rien refusé ; ou le refus d'être appelée.
            $motifs = $appel['motif'] === EtatAppel::OPPOSITION ? (array_intersect($etats['email'][1], ['stop', 'art21']) ?: ['liste_refus']) : ['registre'];
            $etats[$c] = ['oppose', array_values(array_unique([...$etats[$c][1], ...$motifs]))];
        }

        return $etats;
    }

    /**
     * Inscrit au registre (jamais de levée). Rend false si tout était déjà opposé (→ 409). Chaque coordonnée est inscrite même si une
     * autre est illisible. Téléphone : jamais refusé dès que la personne a une fiche, la marque est posée même si aucun numéro ne se lit.
     *
     * @throws InvalidArgumentException cible inconnue (→ 422), aucune coordonnée, ou aucune adresse valable
     */
    public function ecarter(string $ws, string $personKey, string $cible, string $auteur): bool
    {
        if (! in_array($cible, self::CIBLES, true)) {
            throw new InvalidArgumentException('Seuls l’e-mail et le téléphone (appel et SMS ensemble) peuvent être mis à l’écart.');
        }

        return WorkspaceContext::run($ws, function () use ($ws, $personKey, $cible, $auteur): bool {
            if ($cible === 'telephone') {
                return DB::transaction(fn (): bool => $this->ecarterTelephone($ws, $personKey, $auteur));
            }
            $valeurs = $this->coordonnees($ws, $personKey)['emails']; // corbeille comprise
            if ($valeurs === []) {
                throw new InvalidArgumentException('Aucune coordonnée à mettre à l’écart.');
            }
            $cree = false;
            $refus = null;
            foreach ($valeurs as $v) {
                try {
                    $cree = $this->registre->inscrire($ws, 'adresse', $v, self::MOTIF, $auteur)['creee'] || $cree;
                    $refus = false;
                } catch (InvalidArgumentException $e) { // une adresse invalide ne fait jamais perdre les autres
                    $refus = $refus === false ? false : $e;
                }
            }
            if ($refus instanceof InvalidArgumentException) { // aucune adresse valable : rien n'est inscrit, on le dit
                throw $refus;
            }

            return $cree;
        });
    }

    /** La marque d'abord : elle verrouille les fiches, une correction en cours est donc finie quand les numéros sont lus. */
    private function ecarterTelephone(string $ws, string $personKey, string $auteur): bool
    {
        $cree = EcartTelephone::marquerPersonne($ws, $personKey) > 0;
        ['tels' => $tels, 'ecarte' => $ecarte] = $this->coordonnees($ws, $personKey);
        // Connue seulement par une demande (table `personnes`) : son refus n'est pas perdu, son numéro entre au registre.
        $tels = $tels !== [] ? $tels : DB::table('personnes')->where('workspace_id', $ws)->where('person_key', $personKey)->whereNotNull('phone')->pluck('phone')->map(strval(...))->values()->all();
        if (! $ecarte && $tels === []) {
            throw new InvalidArgumentException('Aucune coordonnée à mettre à l’écart.'); // aucune fiche
        }
        foreach ($tels as $t) {
            $cree = $this->parCanal->inscrireChamp($ws, $t, self::MOTIF, $auteur) || $cree;
        }
        // Ses doublons sans clé (même adresse, ou même nom au même numéro), et leurs numéros.
        EcartTelephone::marquerPorteurs([], $ws, PersonneDuRefus::parAdresse(null, $personKey));
        // MC-08 : le site cesse aussi d'utiliser les transmissions d'apporteur de cette personne.
        (new TransmissionsSortantes)->signalerCleSansBloquer($ws, $personKey, array_values($tels), 'fiche_contact');

        return $cree;
    }

    /**
     * `emails` et `tels` : TOUTES les coordonnées, corbeille comprise (opposition, mise à l'écart). `email`, `tel` et `generique` :
     * les seules affichables, d'un contact et d'une entreprise hors corbeille.
     *
     * @return array{emails: list<string>, tels: list<string>, email: ?string, tel: ?string, generique: ?string, efface: bool, ecarte: bool}
     */
    private function coordonnees(string $ws, string $personKey): array
    {
        $lignes = DB::table('contacts')->where('workspace_id', $ws)->where('person_key', $personKey)->orderBy('id')
            ->get(['email', 'phone', 'company_id', 'deleted_at', DB::raw("metadata ->> 'motif' AS motif, metadata ->> 'telephone_ecarte_le' AS ecarte_le")]);
        $emails = $tels = $entreprises = [];
        $email = $tel = null;
        $efface = $ecarte = false;
        foreach ($lignes as $l) {
            $vivant = $l->deleted_at === null;
            $efface = $efface || $l->motif === LectureTexte::MOTIF_EFFACEMENT;
            $ecarte = $ecarte || $l->ecarte_le !== null;
            if (is_string($l->email) && trim($l->email) !== '') {
                $emails[] = $e = mb_strtolower(trim($l->email));
                $email ??= $vivant ? $e : null;
            }
            if (is_string($l->phone) && trim($l->phone) !== '') {
                $tels[] = $t = trim($l->phone);
                $tel ??= $vivant ? $t : null;
            }
            if ($vivant) {
                $entreprises[] = $l->company_id;
            }
        }
        $generique = $entreprises === [] ? null : DB::table('companies')->where('workspace_id', $ws)->whereIn('id', $entreprises)
            ->whereNull('deleted_at')->whereNotNull('email_generic')->value('email_generic');

        return [
            'emails' => array_values(array_unique($emails)), 'tels' => array_values(array_unique($tels)),
            'email' => $email, 'tel' => $tel, 'generique' => is_string($generique) ? $generique : null, 'efface' => $efface, 'ecarte' => $ecarte,
        ];
    }

    /**
     * @param  list<string>  $emails
     * @param  list<string>  $tels
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function etats(string $ws, string $personKey, array $emails, array $tels, bool $efface, bool $ecarte): array
    {
        $etat = array_fill_keys(self::CANAUX, ['ouvert', []]);
        $pose = static function (string $canal, string $motif) use (&$etat): void {
            $etat[$canal] = ['oppose', array_values(array_unique(array_merge($etat[$canal][1], [$motif])))];
        };
        if ($emails !== []) {
            $lignes = array_map(static fn (string $e): array => ['email' => $e, 'siren' => null], $emails);
            foreach ($this->statut->pourLignes($ws, $lignes) as $r) {
                foreach ($r['motifs'] as $m) {
                    $pose('email', $m);
                }
            }
            $hashs = array_map(static fn (string $e): string => ListeSuppression::empreinte($e), $emails);
            foreach (['lettre', 'reseau'] as $scope) {
                if (DB::table('opt_out')->where('scope', $scope)->whereIn('email_hash', $hashs)->exists()) {
                    $pose($scope, 'stop');
                }
            }
        }
        if (DB::table('abonnements')->join('personnes', 'personnes.id', '=', 'abonnements.personne_id')->where('abonnements.workspace_id', $ws)
            ->where('personnes.person_key', $personKey)->where('abonnements.canal', 'lettre')->where('abonnements.statut', 'desabonne')->exists()) {
            $pose('lettre', 'stop');
        }
        foreach ($tels as $t) {
            foreach ($this->parCanal->canauxOpposes($ws, null, $t, illisibleFerme: false) as $c) {
                $pose($c, 'registre');
            }
        }
        $illisible = array_filter($tels, static fn (string $t): bool => NormaliseurTelephone::internationale($t) === null) !== [];
        foreach (['appel', 'sms'] as $c) {
            if ($ecarte) {
                $pose($c, 'registre');
            } elseif ($illisible && $etat[$c][0] === 'ouvert') {
                $etat[$c] = ['inconnu', []];
            }
        }
        // Un effacement ou un art. 21 n'écrit que les univers (`business`, `vivier`), jamais les portées `lettre` et `reseau`
        // (`Taxonomy::OPT_OUT_SCOPES_CANAL`) : il vaut pour TOUS les canaux, sans quoi ces deux-là s'afficheraient ouverts.
        if ($efface || in_array('art21', $etat['email'][1], true)
            || DB::table('personnes')->where('workspace_id', $ws)->where('person_key', $personKey)->whereNotNull('opposition_at')->exists()) {
            foreach (self::CANAUX as $c) {
                $pose($c, 'art21');
            }
        }

        return $etat;
    }
}
