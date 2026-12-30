<?php

namespace App\Envoi\Sequence;

use App\Envoi\Campagnes\AppartenanceCible;
use App\Envoi\Campagnes\BorneDomaine;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\JourEnvoi;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Les relances passent avant les nouveaux, au moment du départ : un PREMIER message attend le jour ouvré suivant quand les relances
 * encore dues aujourd'hui (toutes séquences non en pause) remplissent ce qui reste du plafond du jour. La préparation garde déjà leur
 * place ; ceci couvre les calendriers préparés avant, et les relances décalées. LECTURE SEULE ; les plafonds restent tenus par la porte.
 */
final class PrioriteRelances
{
    public const MOTIF = 'place_aux_relances';

    public function __construct(private readonly DepotSocle $socle, private readonly BorneDomaine $bornes) {}

    public function doitCeder(string $ws, string $sequenceId, DateTimeImmutable $maintenant): bool
    {
        $demain = $maintenant->setTimezone(new DateTimeZone(JoursOuvres::FUSEAU))->setTime(0, 0)->modify('+1 day');
        $dues = (int) DB::selectOne(
            "SELECT count(*) AS n FROM envoi_inscriptions i
              WHERE i.workspace_id = ? AND i.statut = 'active' AND i.population = 'entreprises' AND i.etape_courante > 1 AND i.prochaine_echeance < ?
                AND i.derniere_erreur IS DISTINCT FROM ?
                AND COALESCE((SELECT g.geste FROM envoi_sequences_gestes g WHERE g.workspace_id = i.workspace_id AND g.sequence_id = i.sequence_id
                              ORDER BY g.cree_le DESC, g.id DESC LIMIT 1), 'reprise') <> 'pause'",
            [$ws, $demain->format('c'), AppartenanceCible::MOTIF_ILLISIBLE],
        )->n;

        return $dues > 0 && $this->socle->injectesLe($ws, JourEnvoi::de($maintenant)) + $dues >= $this->plafond($ws, $sequenceId, $maintenant);
    }

    /** Plafond du jour de l'espace, resserré par celui du domaine de la campagne quand il se lit. */
    private function plafond(string $ws, string $sequenceId, DateTimeImmutable $maintenant): int
    {
        $p = min((int) config('envoi.plafond_jour'), $this->socle->plafondEspace($ws), $this->socle->plafondDur($ws));
        $boites = DB::table('envoi_sequences as s')->join('envoi_campagnes as c', fn ($j) => $j->on('c.id', '=', 's.campagne_id')->on('c.workspace_id', '=', 's.workspace_id'))
            ->where('s.workspace_id', $ws)->where('s.id', $sequenceId)->value('c.boites');
        $domaine = $boites === null ? null : $this->bornes->pour($ws, (string) $boites, $maintenant);

        return $domaine === null ? $p : min($p, $domaine['quota']);
    }
}
