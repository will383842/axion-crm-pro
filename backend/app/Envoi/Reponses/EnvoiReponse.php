<?php

namespace App\Envoi\Reponses;

use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\NatureReport;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Liens\RefusContenu;
use App\Envoi\Message\MessageRefuse;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\RegistreInjectionsSequence;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Smtp\EnvoiSmtpRefuse;
use App\Support\AuditLogger;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envoyer la réponse écrite par une personne à quelqu'un qui nous a écrit. AUCUN nouveau chemin de sortie : le message passe par `ServeurEnvoi`
 * (passerelle, puis aiguilleur), avec toutes ses portes, et compte dans les plafonds de la boîte comme tout autre.
 *
 *  - Destinataire, boîte, objet et fil sont LUS de la réponse reçue ; de l'écran ne viennent que le texte et la clé de rejeu.
 *  - Ce n'est pas une relance : aucune inscription, aucune étape, aucune échéance n'est lue pour envoyer ni écrite.
 *  - Une seule fois : départ réservé (`reserverDepart`), dernier regard sur les refus (`confirmerDepart`), départ noté hors base, puis l'appel, hors
 *    de toute transaction. Une seule à la fois par conversation, collègues compris. Refus CERTAIN : départ abandonné, le même texte peut repartir. Issue INCONNUE : départ laissé `en_cours`, jamais rejoué ; {@see self::verifier()} interroge le serveur à la demande suivante.
 */
final class EnvoiReponse
{
    public const TEXTE_MAX = 10000;

    public const PARTI = 'parti';

    public const INCONNU = 'depart_non_confirme';

    /** Attente du serveur interrogé : par départ en suspens, puis pour tout le clic. Au-delà, les départs restants gardent leur issue inconnue. */
    private const ATTENTE_ETAT = 3.0;

    private const ATTENTE_CLIC = 6.0;

    /** Refus propres à ce geste, en plus de {@see RefusDeRepondre::PHRASES} et {@see PortesReponse::PHRASES}. */
    public const PHRASES = [
        self::INCONNU => 'Ce message est peut-être déjà parti : il ne sera pas renvoyé. Regardez les échanges avec cette personne.',
        'cle_autre_contenu' => 'Un autre texte a déjà été envoyé ou tenté sous cette clé : celui-ci n’est pas parti. Regardez les échanges de cette réponse avant de recommencer.',
        'deja_envoye' => 'Ce même texte est déjà parti vers cette personne : il n’est pas renvoyé. Pour lui écrire encore, changez votre texte.',
        'reponse_en_cours' => 'Une autre réponse à cette personne est en train de partir, ou nous ne savons pas si elle est partie. La vôtre n’est pas partie. Regardez les échanges de cette réponse.',
        'collegue_a_repondu' => 'Quelqu’un d’autre vient de répondre à cette personne, il y a moins de dix minutes. La vôtre n’est pas partie : lisez la sienne, puis renvoyez la vôtre plus tard si elle reste utile.',
        'trop_d_essais' => 'Ce texte a déjà été refusé plusieurs fois et n’est jamais parti. Changez-le un peu, puis renvoyez-le.',
        'expediteur_incertain' => 'Cette personne a répondu depuis une autre adresse que celle de la fiche : nous ne savons pas à laquelle écrire. Votre réponse n’est pas partie. Répondez depuis votre messagerie.',
        'fil_introuvable' => 'Nous ne retrouvons pas le message auquel cette personne répond : impossible de rester dans le même fil. Votre réponse n’est pas partie. Répondez depuis votre messagerie.',
        'contenu_refuse' => 'Le contrôle du contenu refuse ce message. Votre réponse n’est pas partie.',
        'lien_en_attente' => 'Un lien de ce message attend son contrôle. Votre réponse n’est pas partie : renvoyez-la dans deux heures.',
        'expedition_incomplete' => 'L’identité de l’espace ou un réglage d’envoi manque : le message n’a pas pu être préparé. Votre réponse n’est pas partie.',
        'refus_du_serveur' => 'Le serveur d’envoi a refusé ce message. Votre réponse n’est pas partie.',
        'serveur_attend' => 'Le serveur d’envoi demande d’attendre. Votre réponse n’est pas partie : renvoyez-la un peu plus tard.',
    ];

    public function __construct(
        private readonly ServiceReponses $reponses,
        private readonly PortesReponse $portes,
        private readonly SourceExpeditionDb $expedition,
        private readonly DepotSocle $socle,
    ) {}

    public static function phrase(string $code): string
    {
        return self::PHRASES[$code] ?? RefusDeRepondre::PHRASES[$code] ?? PortesReponse::PHRASES[$code] ?? PortesReponse::PHRASES['portes_illisibles'];
    }

    /**
     * Ce qui s'oppose à cette réponse, avant tout effet ; null : on peut essayer. Lecture seule. Les refus de la personne d'abord, puis les portes.
     */
    public function refus(string $ws, int $id): ?string
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): ?string {
            $refus = $this->reponses->refusDeRepondre($ws, $id);
            if ($refus !== null || ($r = $this->reponses->pourEcrire($ws, $id)) === null) {
                return $refus ?? RefusDeRepondre::ILLISIBLE;
            }
            $porte = $this->portes->motif($ws, $r['boite'], $r['a']);

            return match (true) {
                $porte !== null => $porte,
                ! $r['sur'] => 'expediteur_incertain',
                DepartReponse::fil($ws, $r['injection']) === [] => 'fil_introuvable',
                default => null,
            };
        });
    }

    /**
     * Les départs sans issue qui retiendraient ce texte : ceux de cette réponse, et le même texte vers la même adresse. Notés acceptés par notre
     * passerelle, ou « en file » chez le serveur : partis, on les conclut. « Refusé » par le serveur : rien n'est parti, on les abandonne.
     * Tout le reste (inconnu, incertain, retiré, serveur muet) ne prouve rien : ils restent sans issue. N'envoie rien.
     */
    public function verifier(string $ws, int $id, string $corps): void
    {
        WorkspaceContext::run($ws, function () use ($ws, $id, $corps): void {
            $fin = hrtime(true) + (int) (self::ATTENTE_CLIC * 1e9);
            foreach ($this->reponses->sansIssue($ws, $id, $corps) as $d) {
                $cle = (string) $d->cle_depart;
                $etat = $this->socle->etatInjection($ws, $cle) === 'acceptee' ? 'en_file' : $this->etatAuServeur($ws, $cle, min(self::ATTENTE_ETAT, ($fin - hrtime(true)) / 1e9));
                if ($etat === 'refuse') {
                    app(JournalHorsBase::class)->noterRefus($cle);
                    $this->abandonner($ws, $cle, 'refus_du_serveur');
                }
                $r = $etat === 'en_file' ? $this->reponses->pourEcrire($ws, (int) explode('-', $cle)[1]) : null;
                if ($r !== null) {
                    // Avant de conclure : le même texte, redemandé depuis un autre message, doit encore le reconnaître.
                    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => EchangesEnvoyes::RETROUVE, 'auteur' => 'systeme', 'cle_idempotence' => $cle]);
                    $this->conclure($ws, $cle, $r, EchangesEnvoyes::estCeTexte($d, $corps) ? trim($corps) : null, (string) $d->maj_le);
                }
            }
        });
    }

    /** L'état de ce départ chez le serveur d'envoi, mot pour mot ; null : rien de sûr. Lecture seule, hors de toute transaction. `$secondes` : attente la plus longue. */
    private function etatAuServeur(string $ws, string $cle, float $secondes): ?string
    {
        if ($secondes <= 0) {
            return null; // le temps de ce clic est écoulé : ni réseau, ni résolution de nom
        }
        $injection = DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection');
        $sources = DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->pluck('source');
        if (! is_string($injection) || $sources->count() !== 1) {
            return null;
        }
        try {
            $lu = app(ClientServeurEnvoiHmac::class)->etatInjection($ws, (string) $sources[0], $injection, $secondes)['json'];
        } catch (Throwable $e) {
            Log::warning('envoi.repondre_etat_illisible : issue toujours inconnue.', ['workspace_id' => $ws, 'depart' => $cle, 'classe' => $e::class]);

            return null;
        }

        return ($lu['id_injection'] ?? null) === $injection && is_string($lu['etat'] ?? null) ? $lu['etat'] : null;
    }

    /** @return array{0: string, 1: list<string>} [`parti` | code de {@see self::phrase()}, motifs du contrôle du contenu] */
    public function envoyer(string $ws, string $userId, int $id, string $cleRejeu, string $corps): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $userId, $id, $cleRejeu, $corps): array {
            [$etat, $cle] = $this->reponses->reserverDepart($ws, $userId, $id, $cleRejeu, $corps, uneSeuleALaFois: true);
            if ($cle === null) {
                return [match ($etat) {
                    'en_cours' => self::INCONNU, 'autre_contenu' => 'cle_autre_contenu', 'abandonne' => 'trop_d_essais',
                    // Verrou tenu par un autre envoi du même texte (double clic) : il part peut-être en ce moment.
                    RefusDeRepondre::ILLISIBLE => $this->reponses->memeTexte($ws, $id, $corps) === null ? $etat : self::INCONNU,
                    default => $etat,
                }, []];
            }
            [$issue, $motifs] = $this->apresReservation($ws, $id, $cle, trim($corps));
            AuditLogger::log('envoi.reponse.' . match ($issue) {
                self::PARTI => 'envoyee', self::INCONNU => 'issue_inconnue', default => 'non_partie',
            }, ['workspace_id' => $ws, 'actor_user_id' => $userId, 'resource_type' => 'envoi_reponse', 'resource_id' => $id, 'depart' => $cle] + ($issue === self::PARTI ? [] : ['motif' => $issue]));

            return [$issue, $motifs];
        });
    }

    /** @return array{0: string, 1: list<string>} */
    private function apresReservation(string $ws, int $id, string $cle, string $corps): array
    {
        $r = $this->reponses->pourEcrire($ws, $id);
        if ($r === null || $r['boite'] === null || ! $r['sur']) {
            return $this->abandonner($ws, $cle, $r === null ? RefusDeRepondre::ILLISIBLE : ($r['boite'] === null ? 'boite_retiree' : 'expediteur_incertain'));
        }
        try {
            [$message, $messageId] = $this->composer($ws, $cle, $r, $corps);
        } catch (RefusContenu $e) {
            (new DepotHotesLiens)->enregistrer($ws, $e->hotesAVerifier); // le prochain passage de la surveillance les contrôlera

            return $this->abandonner($ws, $cle, $e->attente ? 'lien_en_attente' : 'contenu_refuse', $e->motifs);
        } catch (MessageRefuse $e) {
            return $this->abandonner($ws, $cle, 'contenu_refuse', $e->motifs);
        } catch (Throwable $e) { // classe seulement : le message peut porter une donnée de personne
            Log::error('envoi.repondre_composition : message non composé.', ['workspace_id' => $ws, 'classe' => $e::class]);

            return $this->abandonner($ws, $cle, 'expedition_incomplete');
        }
        // Dernier regard sur les refus, juste avant l'appel. Un départ déjà confirmé appartient à un autre passage : on n'y touche pas.
        $refus = $this->reponses->confirmerDepart($ws, $id, $cle);
        if ($refus !== null) {
            return [$refus === 'deja_confirme' ? self::INCONNU : $refus, []];
        }
        $journal = app(JournalHorsBase::class);
        try {
            $journal->noter('depart', $this->pourLeJournal($ws, $cle, $id, $r, $messageId));
        } catch (Throwable $e) {
            Log::critical('envoi.repondre_non_note : départ impossible à noter hors base, rien n’est parti.', ['workspace_id' => $ws, 'classe' => $e::class]);

            return $this->abandonner($ws, $cle, 'portes_illisibles');
        }

        return $this->injecter($ws, $cle, $r, $message, $messageId, $corps, $journal);
    }

    /**
     * @param  array{a: string, sur: bool, objet: string, boite: object{id: string, adresse: string, etat: string}, injection: ?string, contact_id: ?int, entreprise_id: ?int}  $r
     * @return array{0: string, 1: list<string>}
     */
    private function injecter(string $ws, string $cle, array $r, MessageAEnvoyer $message, string $messageId, string $corps, JournalHorsBase $journal): array
    {
        try {
            $res = app(ServeurEnvoi::class)->injecter($message);
        } catch (InjectionIncertaine) {
            $res = ResultatInjection::incertain(now()->toDateTimeImmutable());
        } catch (EnvoiRefuse|RefusDefinitifServeur|EnvoiSmtpRefuse|ServeurEnvoiRefuse $e) {
            if ($e instanceof EnvoiRefuse && $e->getCode() === EnvoiRefuse::ISSUE_INCERTAINE) {
                return [self::INCONNU, []];
            }
            $journal->noterRefus($cle);

            return $this->abandonner($ws, $cle, match (true) {
                $e instanceof EnvoiRefuse && $e->estOpposition() => 'personne_opposee',
                $e instanceof RefusDefinitifServeur => 'refus_du_serveur',
                $e instanceof EnvoiRefuse && $e->gardeFou === 'lien_interdit' => 'contenu_refuse',
                $e instanceof EnvoiRefuse && $e->gardeFou === 'plafond' => 'plafond_atteint',
                default => $this->portes->motif($ws, $r['boite'], $r['a']) ?? 'serveur_attend',
            });
        } catch (Throwable $e) {
            // Panne pendant ou après l'appel : personne ne sait. Le départ reste `en_cours` ; `verifier` le conclura si la passerelle ou le serveur l'a noté.
            Log::critical('envoi.repondre_issue_inconnue : départ sans issue, vérification requise.', ['workspace_id' => $ws, 'depart' => $cle, 'classe' => $e::class]);
            $res = ResultatInjection::incertain(now()->toDateTimeImmutable());
        }
        if ($res->accepte) {
            $this->conclure($ws, $cle, $r, $corps);

            return [self::PARTI, []];
        }
        // Report d'ÉCHEC sans code : la réponse du serveur s'est perdue ou n'était pas lisible (502, signature absente…), il a pu accepter. Une séquence
        // réessaie sous le même identifiant ; un nouveau départ en prendrait un autre, que le serveur ne reconnaîtrait pas.
        if ($res->incertain || ($res->nature === NatureReport::Echec && $res->codeSmtp === null)) {
            $this->tenter($ws, $cle, fn () => DepartReponse::noterMessage($ws, $messageId, (string) $message->idInjection, ListeSuppression::empreinte($r['a'])));

            return [self::INCONNU, []];
        }
        $journal->noterRefus($cle);

        return $this->abandonner($ws, $cle, $this->portes->motif($ws, $r['boite'], $r['a']) ?? 'serveur_attend');
    }

    /**
     * @param  array{a: string, sur: bool, objet: string, boite: object{id: string, adresse: string, etat: string}, injection: ?string, contact_id: ?int, entreprise_id: ?int}  $r
     * @return array{0: MessageAEnvoyer, 1: string} message, son identifiant
     */
    private function composer(string $ws, string $cle, array $r, string $corps): array
    {
        $boite = $r['boite']->adresse;
        $domaine = substr((string) strrchr($boite, '@'), 1);
        $inj = (new RegistreInjectionsSequence)->reserver($ws, $cle, $domaine) ?? throw new \RuntimeException('Domaine non relié au serveur d’envoi.');
        $messageId = DepartReponse::messageId($inj['id'], $domaine);
        $fil = DepartReponse::fil($ws, $r['injection']);
        $objet = self::objet($r['objet']);
        $brut = $this->expedition->composeurDuDomaine($ws, $domaine)->composer(new DemandeComposition(
            $ws,
            $r['a'],
            $boite,
            $objet,
            $corps,
            $messageId,
            $fil[array_key_last($fil)] ?? throw new \RuntimeException('Fil introuvable.'),
            $fil,
        ));
        // Le rang 2 dit seulement que ce n'est pas un premier message ; le type (relance, froid) reste déduit de la base.
        (new GardeLiens)->exiger($ws, (object) ['id' => $cle, 'empreinte_adresse' => ListeSuppression::empreinte($r['a']), 'entreprise_id' => $r['entreprise_id'], 'sequence_id' => '00000000-0000-0000-0000-000000000000'], 2, $brut, $domaine, []);

        return [new MessageAEnvoyer($ws, $r['a'], $boite, $objet, $brut, $cle, $inj['id'], $inj['cheminRetour'], reponseManuelle: true), $messageId];
    }

    /** « Re: » une seule fois, sur une ligne ; ni champ de fusion ni retour à la ligne venus de l'objet reçu. */
    public static function objet(string $recu): string
    {
        $o = trim((string) preg_replace('/[\p{C}\p{Z}\s]+/u', ' ', strtr(mb_scrub($recu), ['{' => '(', '}' => ')'])));

        return mb_substr(preg_match('/^(re|ré|rép|aw|sv)\s*:/iu', $o) === 1 ? $o : rtrim('Re: ' . $o), 0, 250);
    }

    /**
     * Le message est parti : une panne d'écriture ici ne change pas cette issue ({@see self::verifier()} finira le travail).
     *
     * @param  array{a: string, sur: bool, objet: string, boite: object{id: string, adresse: string, etat: string}|null, injection: ?string, contact_id: ?int, entreprise_id: ?int}  $r
     */
    private function conclure(string $ws, string $cle, array $r, ?string $corps, ?string $partiLe = null): void
    {
        $this->tenter($ws, $cle, function () use ($ws, $cle, $r, $corps, $partiLe): void {
            $injection = (string) DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection');
            if ($r['boite'] !== null) {
                DepartReponse::noterMessage($ws, DepartReponse::messageId($injection, substr((string) strrchr($r['boite']->adresse, '@'), 1)), $injection, ListeSuppression::empreinte($r['a']));
            }
            DepartReponse::inscrire($ws, $cle, $partiLe ?? now()->toIso8601String(), ['contact_id' => $r['contact_id'], 'entreprise_id' => $r['entreprise_id']], $corps === null ? null : [$r['a'], self::objet($r['objet']), $corps]);
        });
    }

    private function tenter(string $ws, string $cle, \Closure $ecrire): void
    {
        try {
            $ecrire();
        } catch (Throwable $e) {
            Log::critical('envoi.repondre_registre : message parti ou peut-être parti, registre incomplet.', ['workspace_id' => $ws, 'depart' => $cle, 'classe' => $e::class]);
        }
    }

    /**
     * Rien n'est parti, c'est sûr : la clé peut resservir au même texte.
     *
     * @param  list<string>  $motifs
     * @return array{0: string, 1: list<string>}
     */
    private function abandonner(string $ws, string $cle, string $code, array $motifs = []): array
    {
        DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', $cle)->where('issue', 'en_cours')->update(['issue' => 'abandonne', 'motif_abandon' => $code]);

        return [$code, $motifs];
    }

    /**
     * Ce qu'une restauration ferait oublier ; relu par {@see DepartReponse::rejouer()}. Ni adresse ni texte. La clé, unique, sert de numéro de tentative.
     *
     * @param  array{a: string, contact_id: ?int, entreprise_id: ?int, ...}  $r
     * @return array<string, mixed>
     */
    private function pourLeJournal(string $ws, string $cle, int $id, array $r, string $messageId): array
    {
        $ligne = static fn (string $table, string $colonne): array => (array) DB::table($table)->where('workspace_id', $ws)->where($colonne, $cle)->first();

        return ['tentative' => $cle, 'ws' => $ws, 'cle' => $cle, 'reponse' => $id, 'empreinte' => ListeSuppression::empreinte($r['a']), 'message_id' => $messageId,
            'contact_id' => $r['contact_id'], 'entreprise_id' => $r['entreprise_id'], 'injection' => $ligne('envoi_injections_locales', 'cle_idempotence'), 'depart' => $ligne('envoi_departs', 'cle_depart')];
    }
}
