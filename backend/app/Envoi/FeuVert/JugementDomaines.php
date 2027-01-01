<?php

namespace App\Envoi\FeuVert;

use App\Envoi\JourEnvoi;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Temoins\PreuveDomaine;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Chaque domaine d'envoi jugé SEUL : un domaine en défaut, ou mis à l'écart, n'arrête que lui. Partagé par le feu vert, l'aiguilleur, le choix
 * du domaine d'expédition et l'écran « Santé des envois ». Lecture seule. Un contrôle absent, trop vieux ou daté du futur est un défaut.
 */
final class JugementDomaines
{
    /** Journal des commandes : la dernière ligne d'un domaine fait foi (`ecarte` vrai ou faux). */
    public const COMMANDE_ECART = 'domaine_ecart';

    public const A_L_ECART = 'a_l_ecart';

    /** Pas un défaut du domaine ({@see self::sansPreuve()}) : l'essai aux témoins, lui, doit pouvoir partir. */
    public const SANS_ESSAI = 'sans_essai_temoin';

    /** Défaut => phrase affichable, à la suite du nom du domaine. */
    public const PHRASES = [
        self::A_L_ECART => 'vous l’avez mis à l’écart',
        'dns_pas_pret' => 'ses réglages DNS ne sont pas prêts',
        'dns_ancien' => 'ses réglages DNS n’ont pas été contrôlés récemment',
        'liste_noire' => 'il est sur une liste noire',
        'liste_pause' => 'il est en pause après un passage sur une liste noire',
        'liste_incertaine' => 'le contrôle des listes noires n’a pas donné de réponse sûre',
        'liste_ancienne' => 'les listes noires n’ont pas été contrôlées récemment',
        'sans_flux' => 'son usage n’est pas indiqué',
        'sans_ip' => 'aucune adresse d’envoi ne lui est reliée',
        'ip_retiree' => 'son adresse d’envoi est retirée',
        self::SANS_ESSAI => 'son dernier essai aux six boîtes témoins manque ou date de plus de trois jours',
    ];

    public function __construct(private readonly DepotSante $sante) {}

    /**
     * Défauts de chaque domaine de l'espace ; liste vide : rien ne l'arrête.
     *
     * @return array<string, list<key-of<self::PHRASES>>>
     */
    public function defauts(string $ws): array
    {
        return array_map(static fn (array $d): array => $d['defauts'], $this->juger($ws));
    }

    /**
     * Domaines BONS qui comptent pour ouvrir l'espace. Ceux de prospection, s'il y en a ; parmi eux, ceux reliés à un vrai serveur, s'il y en
     * a : un domaine de lettre ou resté sur le faux serveur ne peut pas faire croire que la prospection part.
     *
     * @return list<string>
     */
    public function bons(string $ws): array
    {
        $candidats = array_filter($this->juger($ws), static fn (array $d): bool => ! in_array(self::A_L_ECART, $d['defauts'], true));
        foreach ([static fn (array $d): bool => $d['flux'] === 'prospection', static fn (array $d): bool => $d['reel']] as $preference) {
            $candidats = array_filter($candidats, $preference) ?: $candidats;
        }

        return array_map(strval(...), array_keys(array_filter($candidats, static fn (array $d): bool => $d['defauts'] === [])));
    }

    /**
     * Domaines (minuscules) reliés à un vrai serveur et sans preuve récente aux témoins, une fois le mode témoins éteint : l'aiguilleur n'en laisse
     * partir aucun message vers un vrai destinataire. Mode témoins allumé : vide, la preuve n'est pas encore demandée.
     * Un domaine du réseau n'écrit pas aux témoins : rien à dire de lui.
     *
     * @return list<string>
     */
    public function sansPreuve(string $ws): array
    {
        return WorkspaceContext::run($ws, function () use ($ws): array {
            $mode = DB::table('envoi_drapeaux')->where('workspace_id', $ws)->value('mode_temoins');
            if ($mode === null || (bool) $mode) {
                return [];
            }
            $reels = DB::table('envoi_domaines')->where('workspace_id', $ws)->where('adaptateur', '<>', 'faux')
                ->whereRaw("flux IS DISTINCT FROM 'reseau'")->orderBy('id')->pluck('nom')->map(static fn ($n): string => mb_strtolower((string) $n));

            return array_values($reels->reject(static fn (string $nom): bool => (new PreuveDomaine)->fraiche($ws, $nom))->all());
        });
    }

    /**
     * Domaines (minuscules) à qui l'aiguilleur refuserait un message vers un vrai destinataire : à l'écart, ou relié à un vrai serveur et en défaut
     * ou sans preuve aux témoins. À lire avant de CHOISIR un domaine : un message confié à l'un d'eux attendrait alors qu'un autre pouvait le porter.
     *
     * @return list<string>
     */
    public function refuses(string $ws): array
    {
        $refuses = array_filter($this->juger($ws), static fn (array $d): bool => $d['defauts'] !== [] && ($d['reel'] || in_array(self::A_L_ECART, $d['defauts'], true)));

        return array_values(array_unique([...array_map(mb_strtolower(...), array_map(strval(...), array_keys($refuses))), ...$this->sansPreuve($ws)]));
    }

    /** @return list<string> domaines mis à l'écart, en minuscules */
    public function aLEcart(string $ws): array
    {
        return WorkspaceContext::run($ws, fn (): array => array_column(DB::select(
            "SELECT domaine FROM (SELECT DISTINCT ON (details::jsonb ->> 'domaine') details::jsonb ->> 'domaine' AS domaine, details::jsonb -> 'ecarte' = 'true'::jsonb AS ecarte
               FROM envoi_journal_commandes WHERE workspace_id = ? AND commande = ? ORDER BY details::jsonb ->> 'domaine', id DESC) d WHERE ecarte",
            [$ws, self::COMMANDE_ECART],
        ), 'domaine'));
    }

    /** @return array<string, array{flux: ?string, reel: bool, defauts: list<key-of<self::PHRASES>>}> nom => jugement */
    private function juger(string $ws): array
    {
        $dns = array_column($this->sante->controlesDns($ws), null, 'domaine');
        $ecart = $this->aLEcart($ws);
        [$domaines, $lues] = WorkspaceContext::run($ws, fn (): array => [
            DB::select('SELECT d.nom, d.flux, d.adaptateur, d.ip_id, i.retiree_le FROM envoi_domaines d LEFT JOIN envoi_ips i ON i.id = d.ip_id AND i.workspace_id = d.workspace_id WHERE d.workspace_id = ? ORDER BY d.id', [$ws]),
            DB::select("SELECT DISTINCT ON (ressource) ressource, statut, pause, controle_le FROM envoi_controles_listes WHERE workspace_id = ? AND type = 'domaine' ORDER BY ressource, id DESC", [$ws]),
        ]);
        $listes = array_column($lues, null, 'ressource');
        $aujourdhui = JourEnvoi::de()->format('Y-m-d');
        $juges = [];
        foreach ($domaines as $d) {
            $c = $dns[$d->nom] ?? null;
            $l = $listes[$d->nom] ?? null;
            $reel = $d->adaptateur !== 'faux';
            // Un domaine relié à un vrai serveur : contrôle DNS du jour (Paris), comme l'exige l'aiguilleur.
            $dnsRecent = $c !== null && ListeFeuVert::recent($c['controle_le'], ListeFeuVert::CONTINUER_DNS_SECONDES)
                && (! $reel || JourEnvoi::de(CarbonImmutable::parse($c['controle_le'])->toDateTimeImmutable())->format('Y-m-d') === $aujourdhui);
            $juges[(string) $d->nom] = ['flux' => $d->flux === null ? null : (string) $d->flux, 'reel' => $reel, 'defauts' => array_keys(array_filter([
                self::A_L_ECART => in_array(mb_strtolower((string) $d->nom), $ecart, true),
                'dns_pas_pret' => $c !== null && (! $c['pret'] || $c['pause']),
                'dns_ancien' => ! $dnsRecent,
                'liste_noire' => $l?->statut === 'liste',
                'liste_pause' => $l !== null && $l->statut !== 'liste' && (bool) $l->pause,
                'liste_incertaine' => $l !== null && ! in_array($l->statut, ['liste', 'non_liste'], true),
                'liste_ancienne' => $l === null || ! ListeFeuVert::recent((string) $l->controle_le, ListeFeuVert::CONTINUER_LISTES_SECONDES),
                'sans_flux' => $d->flux === null,
                'sans_ip' => $d->ip_id === null,
                'ip_retiree' => $d->retiree_le !== null,
            ]))];
        }

        return $juges;
    }
}
