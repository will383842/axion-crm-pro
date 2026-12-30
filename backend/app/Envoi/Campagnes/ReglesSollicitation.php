<?php

namespace App\Envoi\Campagnes;

use App\Crm\Sollicitations\DerniereSollicitation;
use App\Envoi\Sequence\JoursOuvres;
use App\Envoi\Sequence\MemeEntreprise;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * « A-t-on le droit de solliciter cette entreprise, cette personne, par CETTE campagne ? » Lue à la préparation (`SelectionDestinataires`) ET au
 * départ du premier message (`GardeDepart`). Ce qui a été sollicité ne se lit que par `DerniereSollicitation`. Lecture seule ; une panne remonte.
 *
 * Règle 1, sans dérogation : une même famille de campagne n'écrit jamais deux fois à la même entreprise (fiches fusionnées comprises), ni à la
 * même personne sous une autre adresse ou une autre fiche.
 * Règle 2, réglable : un délai entre deux campagnes différentes, par entreprise (`envoi.delai_entreprise_jours`) et par personne
 * (`envoi.delai_personne_jours`) : de 0 à 365 jours du calendrier de Paris, 90 par défaut, 90 si la valeur est illisible. Le délai de recontact d'une
 * personne, s'il a été relevé à l'écran des règles de prudence, compte aussi : le plus long l'emporte. Ce qui compte comme sollicitation (une adresse
 * rejetée compte) : voir le lecteur.
 * « Exclure aussi ceux qui ont reçu » : les campagnes choisies à l'assistant (`saisie.exclure_campagnes`), copies de leur famille comprises.
 */
final class ReglesSollicitation
{
    public const DEJA_RECU_CAMPAGNE = 'deja_recu_campagne';

    public const SOLLICITEE_RECEMMENT = 'sollicitee_recemment';

    public const CAMPAGNE_EXCLUE = 'campagne_exclue';

    /** Au plus : la liste des campagnes exclues d'une campagne. */
    public const EXCLUES_MAX = 20;

    public const DELAI_DEFAUT = 90;

    public const DELAI_MAX = 365;

    public const CLE_ENTREPRISE = 'envoi.delai_entreprise_jours';

    public const CLE_PERSONNE = 'envoi.delai_personne_jours';

    public function __construct(private readonly DerniereSollicitation $lecteur) {}

    /**
     * @param  list<int>  $entreprises
     * @param  list<int>  $contacts
     * @return array{entreprises: array<int, array{motif: string, possible_le: ?DateTimeImmutable}>, contacts: array<int, array{motif: string, possible_le: ?DateTimeImmutable}>} seules les fiches refusées
     */
    public function refus(string $ws, ?string $campagneId, array $entreprises, array $contacts, DateTimeImmutable $maintenant): array
    {
        $famille = $campagneId === null ? [] : $this->famille($ws, $campagneId);
        $exclues = $campagneId === null ? [] : $this->exclues($ws, $campagneId);
        [$delaiEntreprise, $delaiPersonne] = self::delais($ws);

        return [
            'entreprises' => self::juger(fn (?array $campagnes): array => $this->lecteur->pourEntreprises($ws, $entreprises, $campagnes), $famille, $exclues, $delaiEntreprise, $maintenant),
            'contacts' => self::juger(fn (?array $campagnes): array => $this->lecteur->pourContacts($ws, $contacts, $campagnes), $famille, $exclues, $delaiPersonne, $maintenant),
        ];
    }

    /**
     * @param  \Closure(list<string>|null): array<int, array{date: string}>  $lire
     * @param  list<string>  $famille
     * @param  list<string>  $exclues
     * @return array<int, array{motif: string, possible_le: ?DateTimeImmutable}>
     */
    private static function juger(\Closure $lire, array $famille, array $exclues, int $delai, DateTimeImmutable $maintenant): array
    {
        $toutes = $lire(null); // jamais sollicitée : rien d'autre à lire
        if ($toutes === []) {
            return [];
        }
        [$refus, $paris] = [[], new DateTimeZone(JoursOuvres::FUSEAU)];
        foreach ($delai === 0 ? [] : $toutes as $fiche => $derniere) {
            // En jours du calendrier de Paris : possible dès le matin du jour annoncé, quelle que soit l'heure du dernier message.
            $possible = (new DateTimeImmutable($derniere['date']))->setTimezone($paris)->setTime(0, 0)->modify("+{$delai} days");
            if ($possible > $maintenant) {
                $refus[$fiche] = ['motif' => self::SOLLICITEE_RECEMMENT, 'possible_le' => $possible];
            }
        }
        foreach (array_keys($exclues === [] ? [] : $lire($exclues)) as $fiche) { // choisi à l'assistant : pas de date de retour
            $refus[$fiche] = ['motif' => self::CAMPAGNE_EXCLUE, 'possible_le' => null];
        }
        foreach (array_keys($famille === [] ? [] : $lire($famille)) as $fiche) { // la règle 1 l'emporte : elle est définitive
            $refus[$fiche] = ['motif' => self::DEJA_RECU_CAMPAGNE, 'possible_le' => null];
        }

        return $refus;
    }

    /**
     * Les délais RÉELLEMENT appliqués, montrés tels quels à l'écran des règles de prudence.
     *
     * @return array{int, int} en jours : entreprise, personne
     */
    public static function delais(string $ws): array
    {
        $lus = DB::table('envoi_reglages')->where('workspace_id', $ws)
            ->whereIn('cle', [self::CLE_ENTREPRISE, self::CLE_PERSONNE, 'regles.delai_recontact_jours'])->pluck('valeur', 'cle');
        $delai = static function (mixed $v): int {
            return is_string($v) && preg_match('/^\d{1,3}$/', $v) === 1 && (int) $v <= self::DELAI_MAX ? (int) $v : self::DELAI_DEFAUT;
        };
        $ecran = $lus['regles.delai_recontact_jours'] ?? null;
        $ecran = is_string($ecran) && preg_match('/^\d{1,3}$/', $ecran) === 1 ? min((int) $ecran, self::DELAI_MAX) : 0;

        return [$delai($lus[self::CLE_ENTREPRISE] ?? null), max($delai($lus[self::CLE_PERSONNE] ?? null), $ecran)];
    }

    /**
     * Entreprises ayant une inscription ACTIVE dans une AUTRE séquence de campagne, fiches fusionnées comprises : on les sollicite en ce moment.
     * `adresses` : les autres inscriptions à la même adresse sont tenues par l'index unique de la base, elles ne sont pas rendues ici.
     *
     * @param  list<int>  $entreprises
     * @param  array<int, string>  $adresses  entreprise => empreinte de l'adresse qu'on s'apprête à inscrire
     * @return array<int, true>
     */
    public static function activesAilleurs(string $ws, array $entreprises, ?string $sequenceId, array $adresses = []): array
    {
        if ($entreprises === []) {
            return [];
        }
        $familles = MemeEntreprise::parMembre($ws, array_values(array_unique($entreprises)));
        $sortie = [];
        foreach (DB::select(
            "SELECT i.entreprise_id AS v, i.empreinte_adresse AS empreinte FROM envoi_inscriptions i
               JOIN envoi_sequences s ON s.workspace_id = i.workspace_id AND s.id = i.sequence_id AND s.campagne_id IS NOT NULL
              WHERE i.workspace_id = ? AND i.statut = 'active' AND i.entreprise_id = ANY(?::bigint[]) AND i.sequence_id IS DISTINCT FROM ?::uuid",
            [$ws, '{' . implode(',', array_keys($familles)) . '}', $sequenceId],
        ) as $l) {
            foreach ($familles[(int) $l->v] as $demandee) {
                if (($adresses[$demandee] ?? null) !== trim((string) $l->empreinte)) {
                    $sortie[$demandee] = true;
                }
            }
        }

        return $sortie;
    }

    /**
     * Campagnes exclues par cette campagne, familles comprises. Une valeur illisible est une panne : elle n'est jamais ignorée.
     *
     * @return list<string>
     */
    private function exclues(string $ws, string $campagneId): array
    {
        $saisie = json_decode((string) DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $campagneId)->value('saisie'), true);
        $choisies = is_array($saisie) ? ($saisie['exclure_campagnes'] ?? []) : [];
        if (! is_array($choisies)) {
            throw new \RuntimeException('campagnes exclues illisibles');
        }
        $sortie = [];
        foreach ($choisies as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new \RuntimeException('campagnes exclues illisibles');
            }
            $sortie = [...$sortie, strtolower($id), ...$this->famille($ws, $id)]; // elle-même d'abord : ses départs comptent même si sa fiche n'existe plus
        }

        return array_values(array_unique($sortie));
    }

    /** @return list<string> la campagne, sa campagne d'origine et toutes les copies « pour les nouveaux » */
    private function famille(string $ws, string $campagneId): array
    {
        return array_map(strval(...), array_column(DB::select(
            'SELECT m.id FROM envoi_campagnes c JOIN envoi_campagnes m ON m.workspace_id = c.workspace_id
                AND (m.id = COALESCE(c.famille_id, c.id) OR m.famille_id = COALESCE(c.famille_id, c.id))
              WHERE c.workspace_id = ? AND c.id = ?',
            [$ws, $campagneId],
        ), 'id'));
    }
}
