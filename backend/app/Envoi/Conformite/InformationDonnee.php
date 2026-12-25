<?php

namespace App\Envoi\Conformite;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Sequence\RegistreInjectionsSequence;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Date à laquelle NOTRE message a informé une personne (art. 14 du RGPD) : `contacts.first_info_at`.
 *
 *  - Au départ (`noterDepart`, transaction de réservation) : le message FINAL est relu ; le journal dit s'il porte la mention entière.
 *  - `livre` : la date est posée. C'est l'état le plus sûr : « accepté » dit seulement que NOTRE serveur a pris le message.
 *    La date est celle du départ (l'événement n'en donne pas, et peut être lu des jours plus tard). Si la passerelle a noté l'acceptation,
 *    seules les compositions ANTÉRIEURES comptent : une reprise recompose le message (autre date, devenu témoin, mention perdue), rien ne repart.
 *  - `rebond` (dur, mou, observé ; serveur ou relève) : avant la livraison, il l'empêche ; après, il retire la date posée par CE message
 *    et elle seule. Sans cela, une adresse corrigée rouvrirait une personne jamais informée. La date retirée reste au journal.
 *  - Plusieurs messages livrés : la date la plus ancienne ; au rebond, celle d'un autre message livré prend la place.
 *
 * Dans le doute, rien n'est noté : le contact reste fermé. La règle des 30 jours (`EnvoiAutorise`) n'est pas touchée.
 * `livre` et `rebond` s'appellent DANS la transaction de l'événement, contexte d'espace posé ; la ligne du contact sert de verrou.
 * Journal en ajout seul, sans adresse ni identifiant de personne.
 */
final class InformationDonnee
{
    public const MENTION = 'information_mention';

    public const REBOND = 'information_rebond';

    public const DONNEE = 'information_donnee';

    public const RETIREE = 'information_retiree';

    public static function noterDepart(string $ws, string $cle, string $destinataire, string $brut, string $mention, DateTimeImmutable $maintenant): void
    {
        self::journaliser($ws, self::MENTION, $cle, [
            'le' => $maintenant->format('c'), 'complete' => self::porteLaMention($brut, $mention), 'temoin' => self::estTemoin($ws, $destinataire),
        ], $maintenant);
    }

    public function livre(string $ws, string $idInjection): void
    {
        $d = $this->dossier($ws, $idInjection);
        $acceptation = $d === null ? null : $this->acceptation($ws, $d->cle);
        $le = $d === null ? null : $this->dateDuDepart($ws, $d, $acceptation);
        // « reserve » : issue incertaine ou conclusion pas encore écrite ; la livraison prouve le départ. Refusé : contradictoire. Reporté :
        // aussi, sauf si la passerelle a noté l'acceptation (processus arrêté juste après, puis porte refermée : témoins, « Tout arrêter »).
        if ($d === null || $le === null || ! ($d->statut === 'reporte' ? $acceptation !== null : in_array($d->statut, ['envoye', 'reserve'], true))
            || $this->lignes($ws, [self::REBOND, self::DONNEE], [$d->cle], $d->cree_le)->exists()) {
            return;
        }
        // Repli : la boîte générale de l'entreprise a reçu le message, pas la personne.
        if ($d->repli_generique || $d->deleted_at !== null || ListeSuppression::empreinte((string) $d->email) !== trim((string) $d->empreinte_adresse)) {
            return;
        }
        // Une date plus tardive ne recule que si elle vient de nous (livraisons lues dans le désordre), jamais si elle a une autre origine.
        if ($d->first_info_at === null || (self::instant($d->first_info_at) > self::instant($le) && $this->memeInstant($this->autresDates($ws, $d), $d->first_info_at))) {
            $this->dater($ws, $d, $le);
        }
        self::journaliser($ws, self::DONNEE, $d->cle, ['le' => $le]);
    }

    /** Ne dépend que de ce qui a été POSÉ : une reprise peut avoir recomposé le message depuis (autre date, devenu témoin, mention perdue). */
    public function rebond(string $ws, string $idInjection): void
    {
        $d = $this->dossier($ws, $idInjection);
        if ($d === null || $this->lignes($ws, [self::REBOND], [$d->cle], $d->cree_le)->exists()) {
            return;
        }
        self::journaliser($ws, self::REBOND, $d->cle, []);
        $posee = $this->lignes($ws, [self::DONNEE], [$d->cle], $d->cree_le)->value('details');
        if ($posee === null) {
            return;
        }
        $le = (string) json_decode((string) $posee, true)['le'];
        $retiree = $this->memeInstant([$le], $d->first_info_at);
        $autres = $retiree ? $this->autresDates($ws, $d) : [];
        usort($autres, fn (string $a, string $b): int => self::instant($a) <=> self::instant($b));
        if ($retiree) {
            $this->dater($ws, $d, $autres[0] ?? null); // un autre message livré a informé la personne : sa date reste
        }
        self::journaliser($ws, self::RETIREE, $d->cle, ['le' => $le, 'retiree' => $retiree, 'remplacee_par' => $autres[0] ?? null]);
    }

    private function dater(string $ws, \stdClass $d, ?string $le): void
    {
        DB::table('contacts')->where('workspace_id', $ws)->where('id', $d->contact_id)->update(['first_info_at' => $le]);
    }

    /** @return list<string> dates données par les autres messages de ce contact, sans rebond (celui de `$d` a le sien, ou n'a encore rien donné) */
    private function autresDates(string $ws, \stdClass $d): array
    {
        $messages = DB::table('envoi_messages as m')->join('envoi_inscriptions as i', 'i.id', '=', 'm.inscription_id')
            ->where('m.workspace_id', $ws)->where('i.workspace_id', $ws)->where('i.contact_id', $d->contact_id)->orderBy('m.cree_le')->get(['m.inscription_id', 'm.etape', 'm.cree_le']);
        $cles = array_values($messages->map(fn ($m): string => Sequenceur::cleDepart((string) $m->inscription_id, (int) $m->etape))->all());
        $lignes = $this->lignes($ws, [self::DONNEE, self::REBOND], $cles, (string) ($messages->first()->cree_le ?? $d->cree_le))->get(['commande', 'cle_idempotence', 'details']);
        $rebonds = $lignes->where('commande', self::REBOND)->pluck('cle_idempotence')->all();

        return array_values($lignes->where('commande', self::DONNEE)->whereNotIn('cle_idempotence', $rebonds)
            ->map(fn ($l): string => (string) json_decode((string) $l->details, true)['le'])->all());
    }

    /** @param list<string> $dates */
    private function memeInstant(array $dates, ?string $date): bool
    {
        return $date !== null && in_array(self::instant($date), array_map(self::instant(...), $dates), true);
    }

    private static function instant(string $date): int
    {
        return (new DateTimeImmutable($date))->getTimestamp();
    }

    /** Le message de séquence, son inscription et son contact VERROUILLÉ ; null s'il est inconnu de cet espace. */
    private function dossier(string $ws, string $idInjection): ?\stdClass
    {
        if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $idInjection) !== 1) {
            return null;
        }
        $cle = (string) DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('id_injection', strtolower($idInjection))->value('cle_idempotence');
        $message = RegistreInjectionsSequence::inscriptionDeCle($cle);
        if ($message === null) {
            return null;
        }
        $m = DB::table('envoi_messages as m')->join('envoi_inscriptions as i', 'i.id', '=', 'm.inscription_id')
            ->where('m.workspace_id', $ws)->where('i.workspace_id', $ws)->where('m.inscription_id', $message[0])->where('m.etape', $message[1])
            ->first(['m.statut', 'm.cree_le', 'i.contact_id', 'i.empreinte_adresse', 'i.repli_generique']);
        if ($m === null) {
            return null;
        }
        // « NO KEY UPDATE » : sérialise livraison et rebond d'une même personne sans gêner les clés étrangères.
        $contact = DB::table('contacts')->where('workspace_id', $ws)->where('id', $m->contact_id)->lock('for no key update')->first(['email', 'deleted_at', 'first_info_at']);

        return $contact === null ? null : (object) [...(array) $m, ...(array) $contact, 'cle' => $cle];
    }

    /** Numéro de la ligne du journal où la passerelle a noté l'acceptation de ce message ; null : aucune, ou issue restée inconnue. */
    private function acceptation(string $ws, string $cle): ?int
    {
        $place = app(DepotSocle::class)->cleReservation($ws, $cle);
        // Une commande par requête : les index uniques sont partiels, un « IN » sur les deux n'en prend aucun et lit toute la commande.
        $lue = fn (string $commande): mixed => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', $commande)
            ->where('cle_idempotence', $place)->where('statut', 'acceptee')->value('id');
        $id = $lue('injection_issue') ?? $lue('injection_confirmee');

        return $id === null ? null : (int) $id;
    }

    /**
     * Date de la DERNIÈRE composition (un message retenu ou repris est recomposé), si toutes portaient la mention et qu'aucune n'allait à
     * un témoin. Acceptation connue : seulement celles d'avant, le message parti est l'une d'elles.
     */
    private function dateDuDepart(string $ws, \stdClass $d, ?int $acceptation): ?string
    {
        $departs = $this->lignes($ws, [self::MENTION], [$d->cle], $d->cree_le)
            ->when($acceptation !== null, fn (Builder $q) => $q->where('id', '<', $acceptation))->orderByDesc('id')->pluck('details')
            ->map(fn ($d): array => (array) json_decode((string) $d, true));
        $surs = $departs->every(fn (array $d): bool => $d['complete'] === true && $d['temoin'] === false);

        return $departs->isNotEmpty() && $surs ? (string) $departs->first()['le'] : null;
    }

    /**
     * `jour` borne la lecture : c'est la colonne de l'index (espace, commande, jour). `$depuis` est la CRÉATION du message, jamais sa
     * dernière composition : une reprise tardive ne doit pas cacher un rebond plus ancien. Un jour de marge pour les fuseaux.
     *
     * @param  list<string>  $commandes
     * @param  list<string>  $cles
     */
    private function lignes(string $ws, array $commandes, array $cles, string $depuis): Builder
    {
        return DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->whereIn('commande', $commandes)
            ->where('jour', '>=', (new DateTimeImmutable($depuis))->modify('-1 day')->format('Y-m-d'))->whereIn('cle_idempotence', $cles);
    }

    /** @param array<string, mixed> $details */
    private static function journaliser(string $ws, string $commande, string $cle, array $details, ?DateTimeImmutable $le = null): void
    {
        DB::table('envoi_journal_commandes')->insert([
            'workspace_id' => $ws, 'commande' => $commande, 'auteur' => 'systeme', 'cle_idempotence' => $cle,
            'details' => json_encode((object) $details, JSON_THROW_ON_ERROR), 'jour' => ($le ?? now())->format('Y-m-d'),
        ]);
    }

    /** Un témoin est une boîte à nous. Liste illisible (clé d'empreinte absente) : tenu pour témoin, donc rien ne sera noté. */
    private static function estTemoin(string $ws, string $adresse): bool
    {
        if (! DB::table('envoi_temoins')->where('workspace_id', $ws)->exists()) {
            return false;
        }
        try {
            return app(DepotSocle::class)->estTemoin($ws, $adresse);
        } catch (EnvoiRefuse) {
            return true;
        }
    }

    /** La mention entière est lisible dans la version texte ET dans la version HTML : la messagerie n'en montre qu'une. */
    private static function porteLaMention(string $brut, string $mention): bool
    {
        $attendue = self::aplatir($mention);
        if ($attendue === '' || preg_match('/^Content-Type: multipart\/alternative;\s*boundary="([^"]+)"/mi', $brut, $b) !== 1) {
            return false;
        }
        $vues = [];
        foreach (explode('--' . $b[1], $brut) as $partie) {
            [$tete, $corps] = array_pad(explode("\r\n\r\n", $partie, 2), 2, '');
            if (preg_match('/^Content-Type: text\/(plain|html)/mi', $tete, $type) !== 1) {
                continue;
            }
            $texte = quoted_printable_decode($corps);
            if (strtolower($type[1]) === 'html') {
                $texte = html_entity_decode(strip_tags(str_replace('<', ' <', $texte)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $vues[strtolower($type[1])] = str_contains(self::aplatir($texte), $attendue);
        }

        return ($vues['plain'] ?? false) && ($vues['html'] ?? false);
    }

    private static function aplatir(string $texte): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texte));
    }
}
