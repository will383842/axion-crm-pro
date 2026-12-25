<?php

namespace App\Crm\SuiviBoites;

use App\Crm\Doublons\VerrousContacts;
use App\Crm\Opposition\StatutOpposition;
use App\Envoi\Chiffrement\CleDetruite;
use App\Envoi\Desinscription\VerrouDuRefus;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Écrit au registre un message que l'utilisateur a envoyé DEPUIS SA PROPRE BOÎTE : il est déjà parti, rien ne part d'ici. Aucun compteur, aucune
 * réservation, aucune inscription de séquence : son départ porte `boite_externe`, que ni les plafonds ni les séquences ne lisent.
 * Une transaction par destinataire, dans cet ordre : départ (`parti`), contenu, registre. Coupée, elle ne laisse rien.
 * Un destinataire inconnu du CRM, opposé ou effacé n'est écrit NULLE PART, journal compris.
 */
final class ConsignerEnvoiExterne
{
    /** @param  list<string>  $adresses */
    public function concerne(string $ws, array $adresses): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => array_filter($adresses, fn (string $a): bool => $this->fiches($ws, $a)->isNotEmpty()) !== []);
    }

    /** @return bool faux : la boîte a été débranchée entre-temps, il faut s'arrêter */
    public function consigner(AccesSuivi $a, MessageEnvoye $m, string $texte): bool
    {
        return WorkspaceContext::run($a->ws, function () use ($a, $m, $texte): bool {
            // Parti par le CRM lui-même à travers cette boîte : il est déjà au registre, sous sa campagne.
            if (DB::table('envoi_messages_envoyes')->where('workspace_id', $a->ws)->where('message_id_empreinte', hash('sha256', 'mid:' . $m->messageId))->exists()) {
                return true;
            }
            foreach ($m->destinataires as $personne) {
                try {
                    if (! DB::transaction(fn (): bool => $this->pour($a, $m, $personne, $texte), 3)) {
                        return false;
                    }
                } catch (CleDetruite) {
                    // Personne effacée (sa clé est détruite) : elle ne réapparaît pas.
                }
            }

            return true;
        });
    }

    /** Clé externe d'un départ : le même message vers la même personne donne toujours la même, quel que soit l'ouvrier ou la numérotation. */
    public static function cle(string $messageId, string $empreinteDestinataire): string
    {
        return hash('sha256', $messageId . '|' . $empreinteDestinataire);
    }

    private function pour(AccesSuivi $a, MessageEnvoye $m, string $personne, string $texte): bool
    {
        if ($this->fiches($a->ws, $personne)->isEmpty()) {
            return true; // inconnu : aucun verrou, aucune trace
        }
        DB::statement("SET LOCAL lock_timeout = '5s'");
        if (! DB::table('suivi_boites')->where('workspace_id', $a->ws)->where('user_id', $a->userId)->where('id', $a->boiteId)->where('etat', '<>', 'debranchee')->sharedLock()->exists()) {
            return false;
        }
        // Une opposition en train de s'écrire est attendue, puis lue ; les fiches se relisent sous les verrous.
        VerrousContacts::adresse($personne);
        VerrouDuRefus::prendre(VerrouDuRefus::adresse($a->ws, ListeSuppression::empreinte($personne)));
        $fiches = $this->fiches($a->ws, $personne);
        if ($fiches->isEmpty() || $this->opposee($a->ws, $personne, $fiches)) {
            return true;
        }

        $ws = $a->ws;
        $empreinte = EmpreinteRegistre::calculer($ws, $personne);
        $cle = self::cle($m->messageId, $empreinte);
        // 1. Le départ, déjà parti. Un autre ouvrier qui l'écrit est attendu ; déjà écrit : rien à faire.
        if (DB::table('envoi_departs')->insertOrIgnore(['workspace_id' => $ws, 'user_id' => $a->userId, 'cle_depart' => $cle, 'issue' => 'parti',
            'empreinte_destinataire' => $empreinte, 'empreinte_message' => hash('sha256', 'boite_externe|' . $m->messageId)]) === 0) {
            return true;
        }
        $departId = (string) DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', $cle)->value('id');
        // 2. Le contenu, chiffré : l'objet, et le texte seulement si l'auteur l'a accepté.
        $contenuId = Sequenceur::deposerContenu($ws, $departId, $personne, $m->objet, $a->avecTexte ? $texte : '');
        // 3. Le registre. Adresse portée par plusieurs fiches : on ne devine pas laquelle.
        $entreprises = $fiches->pluck('company_id')->unique();
        DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws, 'depart_id' => $departId, 'contenu_id' => $contenuId, 'empreinte_destinataire' => $empreinte,
            'parti_le' => $m->partiLe->format('c'), 'origine' => 'boite_externe', 'fournisseur' => $a->fournisseur,
            'contact_id' => $fiches->count() === 1 ? $fiches->first()->id : null, 'entreprise_id' => $entreprises->count() === 1 ? $entreprises->first() : null]);

        return true;
    }

    /** @return Collection<int, \stdClass> les contacts vivants de CET espace qui portent cette adresse */
    private function fiches(string $ws, string $adresse): Collection
    {
        return DB::table('contacts as c')->join('companies as o', 'o.id', '=', 'c.company_id')
            ->where('c.workspace_id', $ws)->whereRaw('c.email = ?::citext', [$adresse])->whereNull('c.deleted_at')
            ->orderBy('c.id')->get(['c.id', 'c.company_id', 'c.first_name', 'c.last_name', 'c.linkedin_url', 'o.siren']);
    }

    /**
     * Les registres que lit l'ajout d'un contact (adresse, organisation, retraits), et le refus de son profil. Un rebond n'est pas un refus.
     *
     * @param  Collection<int, \stdClass>  $fiches
     */
    private function opposee(string $ws, string $personne, Collection $fiches): bool
    {
        $statut = new StatutOpposition;
        $lignes = $fiches->map(static fn (object $f): array => ['email' => $personne, 'siren' => $f->siren === null ? null : trim((string) $f->siren)])->all();
        foreach ($statut->pourLignes($ws, $lignes, sansRebondsDurs: true) as $verdict) {
            if ($verdict['opposee'] !== false) {
                return true;
            }
        }
        if ($statut->liensRefuses($ws, $fiches->pluck('linkedin_url')->filter()->all()) !== []) {
            return true;
        }
        foreach ($fiches as $f) {
            if ($f->siren !== null && DB::selectOne('SELECT contacts_retires_contient(?::uuid, ?, ?, ?) AS e', [$ws, trim((string) $f->siren), (string) $f->first_name, (string) $f->last_name])?->e !== false) {
                return true;
            }
        }

        return false;
    }
}
