<?php

namespace App\Jobs;

use App\Crm\Collecte\Moteur\Decouverte;
use App\Crm\Collecte\Moteur\Extraction;
use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Moteur\NormaliseFiche;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use App\Crm\Collecte\Recette\RecetteCourante;
use App\Crm\Collecte\Recette\ValidateurRecette;
use App\Jobs\Concerns\RunsInWorkspace;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * V1-41 — ESSAI d'une recette sur 5 fiches au plus.
 *
 * L'essai lit le site (par le moteur : anti-SSRF, robots.txt, rythme), extrait et normalise, puis mesure le taux de
 * remplissage de chaque champ. Les fiches ne vivent qu'en mémoire : RIEN n'est écrit dans les tables de personnes
 * ni d'entreprises, et aucun géocodeur n'est appelé. Seuls sont écrits : la ligne du passage `essai`
 * (`collecte_passages`, compteurs sans donnée personnelle) et `collecte_sites.remplissage_reference` (taux par
 * champ), et ce dernier seulement si au moins une fiche a été lue (un essai raté ne remplace pas la référence).
 */
class EssaiRecetteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace, SerializesModels;

    public const FICHES_MAX = 5;

    /** Pages de découverte et de fiches, au plus, par essai (plafonds du rythme). */
    private const PAGES_DECOUVERTE_MAX = 12;

    private const CHAMPS = ['nom', 'prenom', 'telephone', 'email', 'code_postal', 'ville', 'departement', 'region', 'secteur'];

    private const REFUS_SITE = ['http_403', 'http_429', 'defi', 'robots_acces', 'robots_delai'];

    public int $tries = 1;

    public int $timeout = 590;

    public function __construct(public readonly string $siteId, public readonly ?int $version = null, public readonly ?string $passageId = null) {}

    public function handle(): void
    {
        $this->inWorkspace($this->espaceDuJob(), function (): void {
            $espace = (string) $this->espaceDuJob();
            $site = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $this->siteId)->first();
            if ($site === null) {
                return;
            }
            $q = DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $this->siteId);
            $recette = $this->version !== null ? $q->where('version', $this->version)->first()
                : RecetteCourante::requete($espace, $this->siteId)->orderByDesc('version')->first();
            $passage = $this->passageId ?? $this->ouvrirPassage($espace, $recette?->version);
            if ($recette === null) {
                $this->clore($espace, $passage, ['issue' => 'arrete_recette_cassee', 'arret' => 'recette_absente', 'compteurs' => []]);

                return;
            }
            $faites = 0;
            try {
                $definition = json_decode((string) $recette->definition, true) ?: [];
                // Une seule lecture à la fois par site : l'essai prend le même verrou que l'analyse et la création assistée.
                $r = LecturesDuJour::sous($this->siteId, function () use ($espace, $site, $definition, &$faites): array {
                    $faits = LecturesDuJour::faits($espace, $this->siteId);

                    return self::essayer((string) $site->domaine, $definition, self::reglagesDuRythme($site), $faits, null, null, (bool) $site->clic_autorise, $faites);
                });
                DB::transaction(function () use ($espace, $passage, $r, $recette): void {
                    $this->clore($espace, $passage, $r, (int) $recette->version);
                    // Une proposition de réparation non validée ne change jamais la référence du site.
                    if ($r['fiches'] > 0 && ! RecetteCourante::estProposition($recette->auteur)) {
                        DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $this->siteId)
                            ->update(['remplissage_reference' => json_encode($r['remplissage'])]);
                    }
                });
            } catch (LockTimeoutException) {
                // Une lecture est déjà en cours sur ce site : rien n'a été lu, le passage est clos en pause.
                $this->clore($espace, $passage, ['issue' => 'pause', 'arret' => 'lecture_en_cours', 'compteurs' => ['requetes' => 0]], (int) $recette->version);
            } catch (Throwable $e) {
                // Le passage ne reste jamais « en cours » : clos en échec, sans le message (il peut citer une page).
                $this->clore($espace, $passage, $this->bilanEchec($e, $faites), (int) $recette->version);
            }
        });
    }

    /** Appelé par la file quand le job meurt (délai dépassé, worker tué, exception non rattrapée) : le passage ouvert est clos en échec. */
    public function failed(?Throwable $e = null): void
    {
        $this->inWorkspace($this->espaceDuJob(), function () use ($e): void {
            $espace = (string) $this->espaceDuJob();
            $q = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $this->siteId)
                ->where('mode', 'essai')->where('issue', 'en_cours')->whereNull('fin_le');
            $ouverts = $this->passageId !== null ? $q->where('id', $this->passageId) : $q->orderByDesc('debut_le')->limit(1);
            foreach ($ouverts->pluck('id') as $id) {
                $this->clore($espace, (string) $id, $this->bilanEchec($e));
            }
        });
    }

    /** @return array{pages: int, fiches: int, arret: string, issue: string, remplissage: array<string, float>, compteurs: array<string, mixed>} */
    private function bilanEchec(?Throwable $e, int $requetes = 0): array
    {
        return ['pages' => 0, 'fiches' => 0, 'issue' => 'echec', 'arret' => 'erreur_essai', 'remplissage' => [],
            'compteurs' => ['requetes' => $requetes, 'erreur' => $e === null ? 'inconnue' : class_basename($e)]];
    }

    /**
     * L'essai, sans base de données : rend le bilan. `$dormir` et `$garde` se remplacent en test.
     *
     * @param  array<string, mixed>  $recette
     * @param  array<string, mixed>  $reglages  réglages du rythme (voir `reglagesDuRythme`)
     * @param  (Closure(int): void)|null  $dormir
     * @param  (Closure(string, list<int>): array{ok: bool, reason: ?string, ip: ?string})|null  $garde
     * @param  int|null  $faites  rempli au fil de l'essai : requêtes faites vers le site (même si l'essai échoue)
     *
     * @param-out int $faites
     *
     * @return array{pages: int, fiches: int, arret: ?string, issue: string, remplissage: array<string, float>, compteurs: array<string, mixed>}
     */
    public static function essayer(string $domaine, array $recette, array $reglages, int $faitsAujourdhui = 0, ?Closure $dormir = null, ?Closure $garde = null, bool $clicAutorise = false, ?int &$faites = null): array
    {
        $faites = 0;
        $vide = array_fill_keys(self::CHAMPS, 0.0);
        $fin = static fn (string $issue, ?string $arret, int $pages = 0, int $fiches = 0, int $sansContact = 0, int $requetes = 0, array $taux = []): array => [
            'pages' => $pages, 'fiches' => $fiches, 'arret' => $arret, 'issue' => $issue, 'remplissage' => $taux + $vide,
            'compteurs' => ['requetes' => $requetes, 'pages' => $pages, 'fiches' => $fiches, 'sans_contact' => $sansContact],
        ];
        if (($recette['moteur'] ?? null) === 'navigateur') {
            return $fin('arrete_recette_cassee', 'moteur_navigateur');
        }
        if ((new ValidateurRecette)->valider($recette, $domaine, $clicAutorise) !== []) {
            return $fin('arrete_recette_cassee', 'recette_invalide');
        }

        $transport = new Transport($domaine, 180, 10, null, $garde);
        $decouverte = new Decouverte($transport, new Rythme(['plafond_passage' => self::PAGES_DECOUVERTE_MAX] + $reglages, $faitsAujourdhui, $dormir), $domaine);
        $d = (array) $recette['decouverte'];
        if (isset($d['pagination']['max_pages']) && is_array($d['pagination'])) {
            $d['pagination']['max_pages'] = min((int) $d['pagination']['max_pages'], 3);
        }
        $trouve = $decouverte->decouvrir($d);
        $requetes = $faites = $trouve['pages'];
        $arret = $trouve['arret'];

        // Les fiches : au plus 5 adresses (ou éléments d'API), lues au rythme du site.
        $rythme = new Rythme(['plafond_passage' => self::FICHES_MAX + 2] + $reglages, $faitsAujourdhui + $requetes, $dormir);
        $sources = ($d['mode'] ?? null) === 'api_json' ? array_slice($trouve['elements'], 0, self::FICHES_MAX) : array_slice($trouve['urls'], 0, self::FICHES_MAX);
        // Un essai ne sort jamais vers un géocodeur et n'écrit jamais dans le cache partagé `collecte:ban-ville:*`.
        $norme = new NormaliseFiche(null, false);
        $champs = (array) ($recette['fiche']['champs'] ?? []);
        $pages = 0;
        $manque = $trouve['incomplet'];
        $remplis = array_fill_keys(self::CHAMPS, 0);
        foreach ($sources as $source) {
            if ($arret !== null) {
                break;
            }
            if (is_array($source)) {
                $brut = (new Extraction('', $source))->extraire($champs);
            } else {
                $lu = $rythme->lire($transport, (string) $source, 'html');
                $requetes++;
                $faites = $requetes;
                $arret = $rythme->etat()['arret'];
                if ($lu['refus'] !== null || $lu['code'] < 200 || $lu['code'] >= 300) {
                    $arret ??= str_starts_with((string) $lu['refus'], 'arret:') ? substr((string) $lu['refus'], 6) : null;
                    if ($lu['refus'] !== null || ! in_array($lu['code'], [404, 410], true)) {
                        $manque = $lu['refus'] === 'robots' ? 'robots' : 'page_illisible';
                    }

                    continue;
                }
                $brut = (new Extraction($lu['corps']))->extraire($champs);
            }
            $pages++;
            foreach ($norme->normaliser($brut) ?? [] as $champ => $valeur) {
                $valeur !== null && $valeur !== '' && $remplis[$champ]++;
            }
        }
        $c = $norme->compteurs();
        $taux = array_map(static fn (int $n): float => $pages === 0 ? 0.0 : round($n / $pages, 2), $remplis);

        if ($arret === null && $c['fiches'] === 0) {
            $arret = PassageRecetteJob::causeEchec($pages, $manque, $transport);
        }

        return $fin(self::issue($arret, $c['fiches']), $arret, $pages, $c['fiches'], $c['sans_contact'], $requetes, $taux);
    }

    private static function issue(?string $arret, int $fiches): string
    {
        return match (true) {
            in_array($arret, PassageRecetteJob::CAUSES_ECHEC, true) => 'echec',
            $arret === 'plafond_jour' => 'arrete_plafond_jour',
            $arret === 'plafond_passage' => 'arrete_plafond_passage',
            in_array($arret, self::REFUS_SITE, true) => 'arrete_refus_site',
            $arret !== null && $fiches === 0 => 'pause',
            $fiches > 0 => 'reussi',
            default => 'echec',
        };
    }

    /**
     * @param  \stdClass  $site  ligne `collecte_sites`
     * @return array<string, mixed>
     */
    public static function reglagesDuRythme(\stdClass $site): array
    {
        [$debut, $fin] = array_map('trim', explode('-', (string) ($site->plage_horaire ?? '00:00-24:00')) + [1 => '24:00']);
        $minutes = static fn (string $hhmm, int $defaut): int => preg_match('/^(\d{1,2}):(\d{2})$/D', $hhmm, $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : $defaut;
        $jours = $site->jours ?? null;
        $jours = is_string($jours) ? explode(',', trim($jours, '{}')) : (is_array($jours) ? $jours : []);
        $jours = array_values(array_filter(array_map('intval', $jours), static fn (int $j): bool => $j >= 1 && $j <= 7));

        return array_filter([
            'delai_ms' => (int) $site->delai_ms, 'concurrence' => (int) $site->concurrence,
            'debut_min' => $minutes($debut, 0), 'fin_min' => $minutes($fin, 1440),
            'jours' => $jours === [] ? null : $jours,
            'plafond_jour' => $site->plafond_jour === null ? null : (int) $site->plafond_jour,
        ], static fn ($v): bool => $v !== null);
    }

    private function ouvrirPassage(string $espace, mixed $version): string
    {
        $id = (string) Str::uuid();
        DB::table('collecte_passages')->insert([
            'id' => $id, 'workspace_id' => $espace, 'systeme' => 'sites', 'site_id' => $this->siteId,
            'recette_version' => $version, 'mode' => 'essai', 'moteur' => 'http', 'declencheur' => 'ecran',
        ]);

        return $id;
    }

    /** @param  array<string, mixed>  $r */
    private function clore(string $espace, string $passage, array $r, ?int $version = null): void
    {
        DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->update([
            'fin_le' => DB::raw('now()'), // l'horloge de la base : jamais avant `debut_le` (défaut now())
            'issue' => $r['issue'], 'moteur' => 'http',
            'recette_version' => $version,
            'compteurs' => json_encode($r['compteurs'] + ['remplissage' => $r['remplissage'] ?? []]),
            'motif_arret' => isset($r['arret']) ? mb_substr(str_replace('@', '', (string) $r['arret']), 0, 300) : null,
        ]);
    }
}
