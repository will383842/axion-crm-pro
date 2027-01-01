<?php

namespace App\Console\Commands;

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Campagnes\Segments;
use App\Envoi\Chauffe\LeveePauses;
use App\Socle\Espace\FonctionsEspace;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Règle le segment « entreprises » d'UN espace : sur le serveur seulement, journalisé, jamais par une route.
 * `fermer` : à tout moment. `ouvrir` : seulement si la liste des apporteurs à ne jamais démarcher est déclarée complète (phrase écrite en
 * toutes lettres, l’une des deux phrases ; nom, date récente ; et, avec la seconde, qui a accepté les exceptions), et si cette liste, au CRM, peut vraiment les écarter (reçue, et aucun apporteur sans adresse connue).
 */
class EnvoiSegmentEntreprises extends Command
{
    public const CONFIRMATION = 'la liste des apporteurs est complète';

    /** Liste reçue en entier, des apporteurs sans SIREN étant connus et acceptés : il faut dire par qui. */
    public const CONFIRMATION_EXCEPTIONS = 'la liste des apporteurs est reçue en entier, exceptions sans SIREN acceptées';

    /** Au-delà, la confirmation ne dit plus rien de la liste d'aujourd'hui. */
    private const CONFIRMATION_JOURS_MAX = 30;

    protected $signature = 'envoi:segment-entreprises {workspace : identifiant du workspace} {action : ouvrir ou fermer} {--auteur= : qui demande (obligatoire)} {--motif= : pourquoi, 10 à 500 caractères, sans adresse (obligatoire)}
        {--confirmation= : pour ouvrir, en toutes lettres : « la liste des apporteurs est complète » ou « la liste des apporteurs est reçue en entier, exceptions sans SIREN acceptées »} {--confirmee-par= : pour ouvrir, qui a confirmé la liste (sans adresse e-mail)} {--confirmee-le= : pour ouvrir, date de la confirmation, AAAA-MM-JJ, 30 jours au plus}
        {--exceptions-acceptees-par= : avec la seconde phrase, qui a accepté les apporteurs sans SIREN (sans adresse e-mail)}';

    protected $description = 'Ouvre ou ferme le segment « entreprises » d\'un workspace (local, journalisé, jamais par API)';

    public function handle(): int
    {
        $ws = strtolower((string) $this->argument('workspace')); // la RLS compare du texte
        if (! Str::isUuid($ws) || ! DB::table('workspaces')->where('id', $ws)->whereNull('deleted_at')->exists()) {
            $this->error('Workspace inconnu ou identifiant invalide. Rien n’est changé.');

            return self::FAILURE;
        }
        $action = (string) $this->argument('action');
        if (! in_array($action, ['ouvrir', 'fermer'], true)) {
            $this->error('Action inconnue : ouvrir ou fermer. Rien n’est changé.');

            return self::FAILURE;
        }
        $ouvrir = $action === 'ouvrir';
        try {
            $confirmation = $ouvrir ? $this->confirmation() : [];
            [$auteur, $motif] = LeveePauses::valider((string) $this->option('auteur'), (string) $this->option('motif'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est changé.');

            return self::FAILURE;
        }
        WorkspaceContext::run($ws, fn () => DB::transaction(function () use ($ws, $ouvrir, $auteur, $motif, $confirmation): void {
            FonctionsEspace::regler($ws, Segments::ENTREPRISES, $ouvrir);
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => $ouvrir ? 'segment_entreprises_ouvrir' : 'segment_entreprises_fermer', 'auteur' => $auteur,
                'details' => json_encode(['motif' => $motif] + $confirmation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }));
        $this->info($ouvrir
            ? 'Segment « entreprises » OUVERT (journalisé). L’adresse d’un apporteur reste toujours écartée ; son entreprise, seulement si le CRM connaît une adresse qui la désigne. Pour refermer : la même commande, avec « fermer ».'
            : 'Segment « entreprises » FERMÉ (journalisé). Les inscriptions attendent, sans être arrêtées.');

        return self::SUCCESS;
    }

    /**
     * @return array{confirmation: string, confirmee_par: string, confirmee_le: string, apporteurs: int, exceptions_acceptees_par?: string} ce que le journal garde
     *
     * @throws InvalidArgumentException la raison du refus
     */
    private function confirmation(): array
    {
        $phrase = (string) $this->option('confirmation');
        if (! in_array($phrase, [self::CONFIRMATION, self::CONFIRMATION_EXCEPTIONS], true)) {
            throw self::refus('la liste des apporteurs à ne jamais démarcher doit être confirmée, en toutes lettres : --confirmation="' . self::CONFIRMATION
                . '" (ou, si des apporteurs sans SIREN sont acceptés, --confirmation="' . self::CONFIRMATION_EXCEPTIONS . '").');
        }
        try {
            [$par] = LeveePauses::valider((string) $this->option('confirmee-par'), self::CONFIRMATION);
        } catch (InvalidArgumentException) {
            throw self::refus('dites qui a confirmé la liste : --confirmee-par (1 à 100 caractères, sans adresse e-mail).');
        }
        $exceptions = [];
        if ($phrase === self::CONFIRMATION_EXCEPTIONS) {
            try {
                [$accepte] = LeveePauses::valider((string) $this->option('exceptions-acceptees-par'), self::CONFIRMATION);
            } catch (InvalidArgumentException) {
                throw self::refus('dites qui a accepté les apporteurs sans SIREN : --exceptions-acceptees-par (1 à 100 caractères, sans adresse e-mail).');
            }
            $exceptions = ['exceptions_acceptees_par' => $accepte];
        }
        $le = (string) $this->option('confirmee-le');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $le);
        $aujourdhui = now('Europe/Paris');
        if ($date === false || $date->format('Y-m-d') !== $le || $le > $aujourdhui->format('Y-m-d') || $le < $aujourdhui->subDays(self::CONFIRMATION_JOURS_MAX)->format('Y-m-d')) {
            throw self::refus('dites quand la liste a été confirmée : --confirmee-le=AAAA-MM-JJ, ' . self::CONFIRMATION_JOURS_MAX . ' jours au plus, jamais à venir.');
        }
        $apporteurs = GardeApporteurs::nombre();
        if ($apporteurs === 0) {
            throw self::refus('le CRM ne connaît aucun apporteur : la liste n’a pas été reçue, il ne pourrait écarter personne.');
        }
        $sansAdresse = GardeApporteurs::nonProteges();
        if ($sansAdresse > 0) {
            throw self::refus("{$sansAdresse} " . ($sansAdresse > 1 ? 'apporteurs' : 'apporteur') . ' sans adresse connue : le CRM ne saurait pas les écarter.');
        }

        return ['confirmation' => $phrase, 'confirmee_par' => $par, 'confirmee_le' => $le, 'apporteurs' => $apporteurs] + $exceptions;
    }

    private static function refus(string $raison): InvalidArgumentException
    {
        return new InvalidArgumentException('Ouverture refusée : ' . $raison);
    }
}
