<?php

namespace App\Crm\Ingest;

use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Services\Audit\AuditHashChain;
use App\Socle\Alertes\Alerte;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * V2-32 — écarts entre le site et le CRM sur un apporteur du réseau.
 *
 *  - NOTER : une ligne `audit_logs` (chaînée, ajout seul) par champ en désaccord, dans l'espace « reseau-apporteurs ».
 *    Elle ne porte que le type d'écart, la référence technique, le champ et une empreinte HMAC des deux valeurs :
 *    jamais une valeur, un nom, un e-mail ni un téléphone. Noter n'écrit RIEN d'autre, et une panne du journal ne fait
 *    jamais échouer la réception (point de sauvegarde, puis erreur signalée).
 *  - PAS DE DOUBLON : l'empreinte est la même tant que les deux valeurs sont les mêmes ; un rejeu n'ajoute rien.
 *  - ALERTER : une fois par jour (`reseau:alerter-ecarts`), hors réception, par l'alerte du socle. L'alerte partie laisse une
 *    ligne `EVENEMENT_ALERTE` : elle borne le jour et porte le numéro du dernier écart annoncé. En panne, rien n'est marqué : les écarts
 *    sont repris à l'essai suivant.
 */
class EcartsReseauApporteur
{
    public const EVENEMENT = 'reseau.ecart_synchro';

    public const EVENEMENT_ALERTE = 'reseau.ecart_alerte';

    public const MODIFIE_DES_DEUX_COTES = 'modifie_des_deux_cotes';

    public const VERSION_ANCIENNE = 'version_ancienne';

    public const FICHE_INTROUVABLE = 'fiche_introuvable';

    public const OPPOSITION_CONTRADICTOIRE = 'opposition_contradictoire';

    /** `remplace_ref` désigne une personne et la nouvelle référence une autre (ou l'ancienne est déjà prise) : message refusé. */
    public const REFERENCE_DEJA_PRISE = 'reference_deja_prise';

    /** Le site parle encore d'une référence qu'il a lui-même remplacée. */
    public const REFERENCE_REMPLACEE = 'reference_remplacee';

    /** Prénom ou nom mal formé : ignoré, le reste du message est pris. Jamais la valeur. */
    public const NOM_REFUSE = 'nom_refuse';

    public const SEUIL_MENTION = 10;

    public const FENETRE_JOURS = 30;

    public function __construct(private readonly AuditHashChain $audit, private readonly Alerte $alerte) {}

    /** Espace du réseau, ou null s'il n'existe pas. */
    public static function espace(): ?string
    {
        $id = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /** @return bool vrai si une ligne a été ajoutée (faux : écart déjà noté, ou journal en panne) */
    public function noter(string $espace, string $type, string $reference, string $champ, ?string $recue = null, ?string $crm = null): bool
    {
        try {
            $empreinte = hash_hmac('sha256', json_encode([$type, $reference, $champ, $recue, $crm], JSON_THROW_ON_ERROR), (string) config('app.key'));

            return DB::transaction(function () use ($espace, $type, $reference, $champ, $empreinte): bool {
                // Deux réceptions simultanées du même écart : la seconde attend, puis voit la ligne de la première.
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::EVENEMENT . ':' . $espace]);
                if ($this->lignes($espace, self::EVENEMENT)->where('payload_hash', $empreinte)->exists()) {
                    return false;
                }
                $this->audit->record([
                    'workspace_id' => $espace,
                    'method' => self::EVENEMENT,
                    'path' => "reseau-apporteurs/{$reference}/{$type}/{$champ}",
                    'status' => 409,
                    'user_agent' => 'reseau-synchro',
                    'payload_hash' => $empreinte,
                ]);

                return true;
            });
        } catch (Throwable $e) {
            // La classe seule : le message d'une erreur SQL recopie les valeurs liées.
            Log::error('reseau.ecart_synchro : écart non noté', ['type' => $type, 'champ' => $champ, 'exception' => $e::class]);

            return false;
        }
    }

    /** @return int|null écarts annoncés ; 0 : rien à dire (aucun écart nouveau, ou alerte du jour déjà partie) ; null : alerte en panne */
    public function alerter(string $espace): ?int
    {
        $derniere = $this->lignes($espace, self::EVENEMENT_ALERTE)->orderByDesc('id')->first(['path', 'created_at']);
        if ($derniere !== null && CarbonImmutable::parse($derniere->created_at)->gte(CarbonImmutable::today())) {
            return 0;
        }
        // La trace finit par le numéro du dernier écart annoncé : un écart noté PENDANT l'envoi reste à annoncer.
        $dejaAnnonce = $derniere === null ? 0 : (int) basename((string) $derniere->path);
        $dernierEcart = (int) $this->lignes($espace, self::EVENEMENT)->max('id');
        $nouveaux = $this->lignes($espace, self::EVENEMENT)->where('id', '>', $dejaAnnonce)->where('id', '<=', $dernierEcart)->count();
        if ($nouveaux === 0) {
            return 0;
        }
        $recents = $this->lignes($espace, self::EVENEMENT)->where('created_at', '>=', now()->subDays(self::FENETRE_JOURS))->count();

        $corps = 'Écarts nouveaux entre le site et le CRM sur des apporteurs du réseau : ' . $nouveaux
            . '. Aucune valeur n’a été écrite. Détail dans le journal d’audit, événement « ' . self::EVENEMENT . ' ».';
        if ($recents > self::SEUIL_MENTION) {
            $corps .= ' Attention : ' . $recents . ' écarts sur ' . self::FENETRE_JOURS . ' jours (plus de ' . self::SEUIL_MENTION . ').';
        }

        $partie = $this->alerte->envoyer('Réseau d’apporteurs : écarts de synchronisation', $corps, 'crm', 'attention'); // ne lève jamais
        // Canal éteint : l'alerte est alors le journal applicatif (règle du socle), elle est donc bien partie.
        if (! $partie && filter_var(config('alertes.actif', false), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $this->audit->record([
            'workspace_id' => $espace,
            'method' => self::EVENEMENT_ALERTE,
            'path' => "reseau-apporteurs/ecarts/{$nouveaux}/jusqu-a/{$dernierEcart}",
            'status' => 200,
            'user_agent' => 'reseau-synchro',
        ]);

        return $nouveaux;
    }

    private function lignes(string $espace, string $evenement): Builder
    {
        return DB::table('audit_logs')->where('workspace_id', $espace)->where('event_type', $evenement);
    }
}
