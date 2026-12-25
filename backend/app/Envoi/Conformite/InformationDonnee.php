<?php

namespace App\Envoi\Conformite;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Sequence\RegistreInjectionsSequence;
use App\Support\ListeSuppression;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Date à laquelle NOTRE message a informé une personne (art. 14 du RGPD) : `contacts.first_info_at`.
 *
 *  - Au départ (`noterDepart`, transaction de réservation) : le message FINAL est relu ; le journal dit s'il porte la mention entière.
 *  - `livre` : la date est posée. C'est l'état le plus sûr : « accepté » dit seulement que NOTRE serveur a pris le message.
 *    La date est celle du départ (l'événement n'en donne pas, et peut être lu des jours plus tard).
 *  - `rebond` (dur, mou, observé ; serveur ou relève) : avant la livraison, il l'empêche ; après, il retire la date posée par CE message
 *    et elle seule. Sans cela, une adresse corrigée rouvrirait une personne jamais informée. La date retirée reste au journal.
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
        // « reserve » : issue incertaine ou conclusion pas encore écrite ; la livraison prouve le départ. Refusé ou reporté : contradictoire.
        if ($d === null || ! in_array($d->statut, ['envoye', 'reserve'], true) || $this->existe($ws, self::REBOND, $d)) {
            return;
        }
        // Repli : la boîte générale de l'entreprise a reçu le message, pas la personne.
        if ($d->repli_generique || $d->deleted_at !== null || ListeSuppression::empreinte((string) $d->email) !== trim((string) $d->empreinte_adresse)) {
            return;
        }
        if (DB::table('contacts')->where('workspace_id', $ws)->where('id', $d->contact_id)->whereNull('first_info_at')->update(['first_info_at' => $d->le]) === 1) {
            self::journaliser($ws, self::DONNEE, $d->cle, ['le' => $d->le]);
        }
    }

    public function rebond(string $ws, string $idInjection): void
    {
        $d = $this->dossier($ws, $idInjection);
        if ($d === null || $this->existe($ws, self::REBOND, $d)) {
            return;
        }
        self::journaliser($ws, self::REBOND, $d->cle, []);
        if ($this->existe($ws, self::DONNEE, $d)) {
            $n = DB::table('contacts')->where('workspace_id', $ws)->where('id', $d->contact_id)->where('first_info_at', $d->le)->update(['first_info_at' => null]);
            self::journaliser($ws, self::RETIREE, $d->cle, ['le' => $d->le, 'retiree' => $n === 1]);
        }
    }

    /** Le message, son inscription et son contact VERROUILLÉ ; null s'il ne peut informer personne (autre espace, sans mention entière, témoin…). */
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
        $le = $m === null ? null : $this->dateDuDepart($ws, $cle, $m);
        if ($m === null || $le === null) {
            return null;
        }
        // « NO KEY UPDATE » : sérialise livraison et rebond d'une même personne sans gêner les clés étrangères.
        $contact = DB::table('contacts')->where('workspace_id', $ws)->where('id', $m->contact_id)->lock('for no key update')->first(['email', 'deleted_at']);

        return $contact === null ? null : (object) [...(array) $m, ...(array) $contact, 'cle' => $cle, 'le' => $le];
    }

    /** Date de la DERNIÈRE composition (un message retenu ou repris est recomposé), si toutes portaient la mention et qu'aucune n'allait à un témoin. */
    private function dateDuDepart(string $ws, string $cle, \stdClass $m): ?string
    {
        $departs = $this->lignes($ws, self::MENTION, $cle, (string) $m->cree_le)->orderByDesc('id')->pluck('details')
            ->map(fn ($d): array => (array) json_decode((string) $d, true));
        $surs = $departs->every(fn (array $d): bool => $d['complete'] === true && $d['temoin'] === false);

        return $departs->isNotEmpty() && $surs ? (string) $departs->first()['le'] : null;
    }

    private function existe(string $ws, string $commande, \stdClass $d): bool
    {
        return $this->lignes($ws, $commande, $d->cle, $d->le)->exists();
    }

    /** `jour` borne la lecture : c'est la colonne de l'index (espace, commande, jour). Un jour de marge pour les fuseaux. */
    private function lignes(string $ws, string $commande, string $cle, string $depuis): Builder
    {
        return DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', $commande)
            ->where('jour', '>=', (new DateTimeImmutable($depuis))->modify('-1 day')->format('Y-m-d'))->where('cle_idempotence', $cle);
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
