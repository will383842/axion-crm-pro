<?php

namespace App\Envoi\Serveur;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Depot\DepotSocleDb;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * La pause du SERVEUR d'envoi d'un espace, distincte des pauses locales (`envoi_pauses`) : lever les secondes ne lève jamais la première.
 * Lecture seule (journal des commandes et registre du CRM, aucun réseau) : seule la commande humaine `envoi:reprendre` reprend le serveur.
 */
final class PauseServeur
{
    public const NON = 'non';

    public const OUI = 'oui';

    /** Dernière commande sans réponse valable du serveur. */
    public const INCONNU = 'inconnu';

    public function __construct(private readonly JournalCommandes $journal = new JournalCommandes, private readonly DepotChauffe $chauffe = new DepotChauffe) {}

    /**
     * D'après le CRM seul, sans interroger le serveur : `non` ne prouve donc pas qu'il tourne (une pause que le CRM n'a pas commandée n'est dite
     * que par sa réponse à une injection). OUI l'emporte sur INCONNU. Le registre du CRM compte toujours ; le journal d'un serveur désactivé, non.
     *
     * @return self::NON|self::OUI|self::INCONNU
     */
    public function etat(string $ws): string
    {
        $etats = array_column(array_filter($this->journal->etatServeurs($ws), static fn (array $s): bool => $s['actif']), 'etat');
        $registre = WorkspaceContext::run($ws, fn (): bool => (bool) DB::table('envoi_kumo_etat')->where('workspace_id', $ws)->value('en_pause'));

        return match (true) {
            $registre || in_array('pause', $etats, true) => self::OUI,
            in_array('inconnu', $etats, true) => self::INCONNU,
            default => self::NON,
        };
    }

    /** @return list<string> motifs des pauses locales qui retiennent TOUT l'espace (une pause d'une seule messagerie n'en est pas une) */
    public function pausesLocales(string $ws, DateTimeImmutable $maintenant): array
    {
        return array_values(array_map(
            static fn (\stdClass $p): string => (string) $p->motif,
            array_filter($this->chauffe->pausesActives($ws, $maintenant), static fn (\stdClass $p): bool => $p->portee === 'global'),
        ));
    }

    /** Phrase et geste à faire, ou null si le serveur n'est pas en pause. */
    public function consigne(string $ws): ?string
    {
        return match ($this->etat($ws)) {
            self::OUI => 'serveur d’envoi en pause, aucun message ne part. ' . $this->geste($ws),
            self::INCONNU => 'état du serveur d’envoi inconnu (dernière commande sans réponse) : il est peut-être en pause. ' . $this->geste($ws),
            default => null,
        };
    }

    /**
     * `envoi:reprendre` lève aussi « Tout arrêter » : la commande n'est jamais donnée sans le dire, ni donnée du tout tant qu'une pause
     * locale retient tout l'espace.
     */
    public function geste(string $ws): string
    {
        $locales = $this->pausesLocales($ws, now()->toDateTimeImmutable());
        $arret = WorkspaceContext::run($ws, fn (): bool => (new DepotSocleDb)->toutArreter($ws));
        if ($locales !== []) {
            return 'Ne pas le reprendre tant que l’espace est en pause (' . implode(', ', $locales) . ') : lever d’abord par envoi:lever-pause.'
                . ($arret ? ' « Tout arrêter » est armé.' : '');
        }
        $commande = "php artisan envoi:reprendre {$ws} --auteur=";

        return $arret
            ? '« Tout arrêter » est armé : envoi:reprendre le lèverait aussi. À lancer seulement si l’arrêt n’est plus voulu : ' . $commande
            : "Une fois la cause réglée, le reprendre (cette commande lève aussi « Tout arrêter ») : {$commande}";
    }
}
