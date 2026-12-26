<?php

namespace App\Services\Rgpd;

use App\Crm\Opposition\FormesAdresse;
use App\Envoi\Registre\CleEmpreinteAbsente;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\LectureRegistre;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Les messages envoyés à une personne et ses réponses (Envoi), pour son dossier d'accès. LECTURE SEULE, un espace à la fois.
 *
 * Trouvés par l'ADRESSE à qui l'on a écrit, ou qui a répondu, jamais par le nom. Même règle que le reste du dossier : au doute, on retient et on compte.
 * Un échange rattaché à une fiche qui n'est pas livrée est à quelqu'un d'autre, ou peut l'être ; sans fiche, il n'est livré que si un seul nom porte
 * l'adresse ET que ni le registre, ni une réponse venue d'elle, ne la relie à une fiche non livrée (elle a pu changer de mains). Une réponse venue
 * d'une AUTRE adresse, dans sa conversation, ou un message envoyé à une ancienne adresse de sa fiche, est compté, jamais montré. Un texte que l'on détient sans pouvoir le joindre
 * (masqué, illisible, conservation dépassée, boîte personnelle d'un collègue) laisse sa date et sa nature, et compte aussi.
 *
 * @phpstan-type Echanges array{messages: list<array<string, mixed>>, reponses: list<array<string, mixed>>, a_verifier: int}
 */
final class EchangesDuDemandeur
{
    public const MOTIF = 'dossier d’accès (art. 15)';

    /** Le registre ou une réponse relie l'adresse à une fiche non livrée, ou le registre ne se lit pas : un échange sans fiche est peut-être à quelqu'un d'autre. */
    private bool $autreFiche = true;

    public function __construct(private readonly LectureRegistre $registre) {}

    /** @return Echanges */
    public function lire(string $ws, string $email, FichesDuDemandeur $fiches): array
    {
        $adresses = FormesAdresse::casses($email);
        $anciens = $this->lireRegistre($ws, $adresses, $fiches);
        $lignes = $this->lignesReponses($ws, $adresses, $fiches);
        // Avant tout tri : une réponse venue de cette adresse et rangée chez quelqu'un d'autre, même si nous ne lui avons jamais écrit.
        $this->autreFiche = $this->autreFiche || array_filter($lignes, fn (stdClass $l): bool => $l->sienne
            && ($l->contact_id !== null || $l->journaliste_id !== null)
            && ! $this->livre($fiches, $l->contact_id, $l->journaliste_id)) !== [];
        [$messages, $retenus] = $this->messages($ws, $email, $adresses, $fiches);
        [$reponses, $aussi] = $this->reponses($email, $lignes, $fiches);

        return ['messages' => $messages, 'reponses' => $reponses, 'a_verifier' => $retenus + $aussi + $anciens];
    }

    /**
     * À qui le registre relie cette adresse, et où l'on a écrit à ses fiches livrées.
     *
     * @param  list<string>  $adresses
     * @return int messages envoyés à ses fiches sous une autre adresse
     */
    private function lireRegistre(string $ws, array $adresses, FichesDuDemandeur $fiches): int
    {
        $this->autreFiche = true;
        try {
            $empreintes = array_map(static fn (string $a): string => EmpreinteRegistre::calculer($ws, $a), $adresses);
        } catch (CleEmpreinteAbsente) {
            return 0; // `messages` le dit
        }
        $registre = DB::table('envoi_registre_envois')->where('workspace_id', $ws);
        $this->autreFiche = (clone $registre)->whereIn('empreinte_destinataire', $empreintes)
            ->where(static fn (Builder $q) => $q->whereNotNull('contact_id')->orWhereNotNull('journaliste_id'))->distinct()->get(['contact_id', 'journaliste_id'])
            ->contains(fn (stdClass $l): bool => ! $this->livre($fiches, $l->contact_id, $l->journaliste_id));

        return $registre->whereNotIn('empreinte_destinataire', $empreintes)
            ->where(static fn (Builder $q) => $q->whereIn('contact_id', $fiches->livrees('contacts'))->orWhereIn('journaliste_id', $fiches->livrees('journalists')))->count();
    }

    /**
     * @param  list<string>  $adresses
     * @return array{list<array<string, mixed>>, int}
     */
    private function messages(string $ws, string $email, array $adresses, FichesDuDemandeur $fiches): array
    {
        try {
            $lignes = $this->registre->pourLaPersonne(
                $ws,
                $adresses,
                Auth::id() === null ? null : (string) Auth::id(),
                self::MOTIF,
                fn (stdClass $l): bool => $this->livre($fiches, $l->contact_id, $l->journaliste_id),
            );
        } catch (CleEmpreinteAbsente) { // sans la clé, on ne sait pas à qui sont les envois : s'il y en a, on le dit
            return [[], (int) DB::table('envoi_registre_envois')->where('workspace_id', $ws)->exists()];
        }
        $rendus = [];
        $retenus = 0;
        foreach ($lignes as $l) {
            if ($l === null) {
                $retenus++;

                continue;
            }
            $retenus += (int) ! in_array($l['statut'], ['ok', 'sans_contenu', 'cle_detruite'], true); // clé détruite : le texte n'existe plus
            $rendus[] = (array) DonneesDeTiers::masquer($l, $email);
        }

        return [$rendus, $retenus];
    }

    /**
     * La fiche d'une réponse : celle choisie à la main, sinon celle à qui le message d'origine était écrit : par son inscription, ou au registre (la suite
     * d'une conversation, la presse).
     *
     * @param  list<string>  $adresses
     * @return list<stdClass>
     */
    private function lignesReponses(string $ws, array $adresses, FichesDuDemandeur $fiches): array
    {
        $empreintes = array_map(static fn (string $a): string => hash('sha256', $a), $adresses);
        $tous = $fiches->tousLesContacts();
        $marques = static fn (array $v): string => implode(',', array_fill(0, count($v), '?'));

        return array_values(DB::select(
            "SELECT * FROM (
                SELECT r.id, r.recue_le, r.objet_chiffre, r.extrait_chiffre, r.conserver_jusqu_au, r.empreinte_expediteur IN ({$marques($empreintes)}) AS sienne,
                       COALESCE(f.contact_id, i.contact_id, g.contact_id) AS contact_id, CASE WHEN COALESCE(f.contact_id, i.contact_id) IS NULL THEN g.journaliste_id END AS journaliste_id
                  FROM envoi_reponses r
                  JOIN envoi_evenements e ON e.workspace_id = r.workspace_id AND e.id = r.evenement_id
                  LEFT JOIN LATERAL (SELECT contact_id FROM envoi_reponses_classements WHERE workspace_id = r.workspace_id AND reponse_id = r.id AND geste = 'fiche' ORDER BY id DESC LIMIT 1) f ON true
                  LEFT JOIN LATERAL (SELECT id_injection FROM envoi_rattachements WHERE workspace_id = r.workspace_id AND evenement_id = e.id ORDER BY id DESC LIMIT 1) t ON true
                  LEFT JOIN LATERAL (SELECT i.contact_id FROM envoi_messages m JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
                                      WHERE m.workspace_id = r.workspace_id AND COALESCE(e.id_injection, t.id_injection)::text IN (m.id_injection, m.id_injection_serveur) LIMIT 1) i ON true
                  LEFT JOIN LATERAL (SELECT g.contact_id, g.journaliste_id FROM envoi_injections_locales l
                                       JOIN envoi_departs d ON d.workspace_id = l.workspace_id AND d.cle_depart = l.cle_idempotence
                                       JOIN envoi_registre_envois g ON g.workspace_id = d.workspace_id AND g.depart_id = d.id
                                      WHERE l.workspace_id = r.workspace_id AND l.id_injection = COALESCE(e.id_injection, t.id_injection) LIMIT 1) g ON true
                 WHERE r.workspace_id = ?
             ) x WHERE x.sienne" . ($tous === [] ? '' : " OR x.contact_id IN ({$marques($tous)})") . ' ORDER BY x.recue_le, x.id',
            [...$empreintes, $ws, ...$tous],
        ));
    }

    /**
     * @param  list<stdClass>  $lignes
     * @return array{list<array<string, mixed>>, int}
     */
    private function reponses(string $email, array $lignes, FichesDuDemandeur $fiches): array
    {
        $rendus = [];
        $retenus = 0;
        foreach ($lignes as $l) {
            if (! $l->sienne || ! $this->livre($fiches, $l->contact_id, $l->journaliste_id)) {
                $retenus++;

                continue;
            }
            $texte = $this->texte($l);
            $retenus += (int) ($texte['statut'] !== 'ok');
            $rendus[] = (array) DonneesDeTiers::masquer(['recue_le' => Carbon::parse((string) $l->recue_le)->toIso8601String()] + $texte, $email);
        }

        return [$rendus, $retenus];
    }

    /** @return array{statut: string, objet: ?string, texte: ?string} */
    private function texte(stdClass $l): array
    {
        if ((string) $l->conserver_jusqu_au < Carbon::today()->toDateString()) {
            return ['statut' => 'conservation_depassee', 'objet' => null, 'texte' => null];
        }
        try {
            return ['statut' => 'ok', 'objet' => Crypt::decryptString((string) $l->objet_chiffre), 'texte' => Crypt::decryptString((string) $l->extrait_chiffre)];
        } catch (DecryptException) {
            return ['statut' => 'illisible', 'objet' => null, 'texte' => null];
        }
    }

    /** Rattaché à une de ses fiches livrées ; ou à aucune, quand rien ne permet de penser à une autre personne. */
    private function livre(FichesDuDemandeur $fiches, int|string|null $contact, int|string|null $journaliste = null): bool
    {
        if ($contact === null && $journaliste === null) {
            return ! $this->autreFiche && ! $fiches->partagee();
        }

        return ($contact === null || in_array((int) $contact, $fiches->livrees('contacts'), true))
            && ($journaliste === null || in_array((int) $journaliste, $fiches->livrees('journalists'), true));
    }
}
