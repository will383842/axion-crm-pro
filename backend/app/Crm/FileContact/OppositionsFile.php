<?php

namespace App\Crm\FileContact;

use App\Crm\EspaceApporteur\OppositionsEntreprise;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-15 — les affaires à écarter parce que la personne, ou l'entreprise, est opposée. LECTURE SEULE, par lots.
 *
 * Deux sortes de sujets sont jugés, tous leurs moyens de contact compris (téléphone, adresse, domaine, LinkedIn) :
 *  - la PERSONNE : toutes ses fiches ({@see PersonnesReunies}), commerciaux collectés compris ;
 *  - l'ENTREPRISE de l'affaire et celles de toutes les fiches de la personne : colonnes et `signals.contact_channels`.
 *
 * La règle par canal est celle de {@see OppositionsEntreprise} (valeur illisible = écartée), écrite une seule fois. S'y ajoute ce
 * qu'elle ne lit pas : fiches mises à l'écart, canaux fermés d'un commercial, empreintes d'adresse sans adresse, pages opposées,
 * demandes RGPD en cours. Aucune erreur n'est attrapée : l'appelant ferme la file.
 */
final class OppositionsFile
{
    /** Valeurs par appel : borne le nombre de paramètres SQL. */
    private const VALEURS = 2000;

    /** @var array<string, true> sujets opposés (`g:` groupe de fiches, `s:` entreprise) */
    private array $opposes = [];

    /** @var list<array{string, stdClass, int}> sujet, fiche au format d'{@see OppositionsEntreprise}, nombre de valeurs */
    private array $fiches = [];

    /** @var array<string, array<string, string>> sujet => clés de {@see PersonnesReunies::clesDe()} */
    private array $cles = [];

    /** @var array<string, list<string>> empreinte de page => sujets */
    private array $pages = [];

    /** @var array<string, list<string>> empreinte d'adresse => sujets */
    private array $empreintes = [];

    public function __construct(private readonly string $workspaceId, private readonly PersonnesReunies $personnes) {}

    /**
     * @param  list<stdClass>  $lignes  affaires (id, company_id, primary_contact_id), contacts déjà chargés
     * @return array<int, true> id => true
     */
    public function affaires(array $lignes): array
    {
        $groupes = $societes = [];
        foreach ($lignes as $l) {
            $groupe = $this->personnes->groupe((int) $l->primary_contact_id);
            $groupes[$groupe] = "g:{$groupe}";
            $societes[(int) $l->company_id] = [];
        }
        foreach ($groupes as $groupe => $sujet) {
            foreach ($this->personnes->valeurs((string) $groupe, 'societes') as $id) {
                $societes[(int) $id][] = $sujet;
            }
            $this->decrirePersonne((string) $groupe, $sujet);
        }
        $this->decrireSocietes(array_keys($societes));
        $this->lireCanaux();
        $this->lireEmpreintes();
        $this->lireEcartees();
        $this->lireDemandes();

        foreach ($societes as $id => $sujets) {
            if (isset($this->opposes["s:{$id}"])) {
                $this->opposes += array_fill_keys($sujets, true);
            }
        }
        $opposees = [];
        foreach ($lignes as $l) {
            if (isset($this->opposes["s:{$l->company_id}"]) || isset($this->opposes['g:' . $this->personnes->groupe((int) $l->primary_contact_id)])) {
                $opposees[(int) $l->id] = true;
            }
        }

        return $opposees;
    }

    private function decrirePersonne(string $groupe, string $sujet): void
    {
        if ($this->personnes->valeurs($groupe, 'ecartee') !== []) {
            $this->opposes[$sujet] = true;

            return;
        }
        $lu = fn (string $genre): array => $this->personnes->valeurs($groupe, $genre);
        $this->juger($sujet, $lu('tels'), $lu('adresses'), $lu('pages'), $lu('liens'));
        foreach ($lu('empreintes') as $e) {
            $this->empreintes[$e][] = $sujet;
        }
    }

    /** @param  list<int>  $ids */
    private function decrireSocietes(array $ids): void
    {
        $sirens = [];
        foreach (array_chunk($ids, 1000) as $lot) {
            // Corbeille comprise : une opposition survit à la corbeille.
            $societes = DB::table('companies')->where('workspace_id', $this->workspaceId)->whereIn('id', $lot)
                ->get(['id', 'siren', 'email_generic', 'phone', 'website', 'linkedin_url', DB::raw("signals -> 'contact_channels' AS canaux"), DB::raw("signals -> 'phones' AS numeros")]);
            foreach ($societes as $s) {
                $sujet = "s:{$s->id}";
                $sirens[$sujet] = ['email' => null, 'siren' => (string) $s->siren];
                $canaux = is_string($s->canaux) ? json_decode($s->canaux, true) : null;
                $lu = static fn (string $cle): array => is_array($canaux) && is_array($canaux[$cle] ?? null) ? $canaux[$cle] : [];
                $textes = static fn (array $valeurs): array => array_values(array_map('strval', array_filter($valeurs, is_scalar(...))));
                // Aucun collecteur n'écrit `signals.phones` aujourd'hui : s'il existe, il compte comme les autres numéros.
                $directs = is_string($s->numeros) ? json_decode($s->numeros, true) : null;
                $tels = [(string) $s->phone, ...$textes($lu('phones')), ...$textes(is_array($directs) ? $directs : [$directs])];
                $adresses = [(string) $s->email_generic, ...$textes($lu('emails')), ...array_map('strval', array_keys($lu('details')))];
                $liens = [(string) $s->linkedin_url, ...$textes($lu('linkedin'))];
                $sites = [(string) $s->website, ...$textes($lu('sites'))];
                // Telle qu'en base, forme inattendue comprise ; le SIREN est jugé à part, « à ne pas démarcher » a son propre motif.
                $s->siren = null;
                $this->fiches[] = [$sujet, $s, count($tels) + count($adresses) + count($sites) + 2 * count($liens)];
                $this->juger($sujet, $tels, $adresses, $sites, $liens);
                $cles = $this->cles[$sujet] = PersonnesReunies::clesDe($tels, $adresses, $liens);
                foreach (array_keys($cles) as $cle) {
                    if ($cle[0] === 'h') {
                        $this->empreintes[substr($cle, 2)][] = $sujet;
                    }
                }
            }
        }
        foreach (array_chunk($sirens, 1000, true) as $lot) {
            foreach ((new StatutOpposition)->pourLignes($this->workspaceId, $lot) as $sujet => $statut) {
                $this->opposes += $statut['opposee'] ? [(string) $sujet => true] : [];
            }
        }
    }

    /**
     * Range les coordonnées d'un sujet, chaque numéro sous toutes ses écritures.
     *
     * @param  list<string>  $tels
     * @param  list<string>  $adresses
     * @param  list<string>  $sites
     * @param  list<string>  $liens
     */
    private function juger(string $sujet, array $tels, array $adresses, array $sites, array $liens): void
    {
        foreach ([...$sites, ...$liens] as $page) {
            foreach (self::ecrituresPage($page) as $url) {
                $this->pages[hash('sha256', $url)][] = $sujet;
            }
        }
        foreach ($tels as $tel) {
            foreach (PersonnesReunies::numeros($tel) as $e164) {
                array_push($tels, ...PersonnesReunies::ecritures($e164));
            }
        }
        // Un profil nu est lisible, mais la règle par canal attend un lien.
        $liens = array_map(static fn (string $l): string => ($p = LinkedinSlug::normalize($l)) === null ? $l : "https://www.linkedin.com/in/{$p}", $liens);
        foreach (['phones' => $tels, 'emails' => $adresses, 'sites' => $sites, 'linkedin' => $liens] as $canal => $valeurs) {
            $valeurs = array_values(array_unique(array_filter($valeurs, static fn (string $v): bool => $v !== '')));
            foreach (array_chunk($valeurs, 500) as $morceau) {
                $this->fiches[] = [$sujet, (object) ['siren' => null, 'email_generic' => null, 'phone' => null, 'website' => null, 'linkedin_url' => null,
                    'canaux' => json_encode([$canal => $morceau], JSON_THROW_ON_ERROR)], count($morceau)];
            }
        }
    }

    private function lireCanaux(): void
    {
        $regle = new OppositionsEntreprise(new StatutOpposition);
        $lot = $sujets = [];
        $total = 0;
        foreach ($this->fiches as $n => [$sujet, $fiche, $valeurs]) {
            if ($lot !== [] && $total + $valeurs > self::VALEURS) {
                $this->opposer($regle->ecartees($this->workspaceId, $lot), $sujets);
                $lot = $sujets = [];
                $total = 0;
            }
            $fiche->id = $n;
            $lot[] = $fiche;
            $sujets[$n] = [$sujet];
            $total += $valeurs;
        }
        if ($lot !== []) {
            $this->opposer($regle->ecartees($this->workspaceId, $lot), $sujets);
        }
    }

    /** Adresses connues par leur seule empreinte, et pages opposées. `opt_out` : toutes portées. */
    private function lireEmpreintes(): void
    {
        $lire = function (string $table, string $colonne, array $index, array|Closure $filtre): void {
            foreach (array_chunk(array_map('strval', array_keys($index)), 10000) as $lot) {
                $trouvees = DB::table($table)->where($filtre)->whereIn($colonne, $lot)->pluck($colonne)->all();
                $this->opposer(array_fill_keys(array_map(static fn (mixed $e): string => trim((string) $e), $trouvees), true), $index);
            }
        };
        $ici = ['workspace_id' => $this->workspaceId];
        $lire('opt_out', 'email_hash', $this->empreintes, []);
        // Un rebond ferme l'adresse, pas la personne : la file sert aussi aux appels.
        $lire('email_suppressions', 'email_hash', $this->empreintes, static fn (Builder $q) => $q->whereNotIn('reason', ListeSuppression::FERMENT_L_ADRESSE_SEULE));
        $lire('envoi_oppositions', 'empreinte_adresse', $this->empreintes, $ici);
        $lire('envoi_oppositions_registre', 'empreinte', $this->empreintes, $ici + ['portee' => 'adresse']);
        $lire('commerciaux_collectes_oppositions', 'empreinte', $this->empreintes, $ici + ['nature' => 'email']);
        $lire('commerciaux_collectes_oppositions', 'empreinte', $this->pages, $ici + ['nature' => 'url']);
    }

    /** Coordonnées d'entreprise portées par une personne ou un commercial mis à l'écart. */
    private function lireEcartees(): void
    {
        $parCle = [];
        foreach ($this->cles as $sujet => $cles) {
            foreach (array_keys($cles) as $cle) {
                $parCle[$cle][] = $sujet;
            }
        }
        $this->opposer($this->personnes->clesEcartees(array_merge([], ...array_values($this->cles))), $parCle);
    }

    /** Une demande RGPD en cours (comme pour les campagnes) : on attend qu'elle soit traitée. */
    private function lireDemandes(): void
    {
        $adresses = [];
        foreach ($this->fiches as [$sujet, $fiche]) {
            $emails = $sujet[0] === 'g' ? json_decode((string) $fiche->canaux, true)['emails'] ?? [] : [];
            foreach (array_keys(PersonnesReunies::clesDe([], $emails, [])) as $cle) {
                $adresses[$cle][] = $sujet;
            }
        }
        $formes = array_filter(array_keys($adresses), static fn (string $cle): bool => $cle[0] === 'e');
        foreach (array_chunk($formes, 10000) as $lot) {
            $trouvees = DB::table('rgpd_requests')->where('workspace_id', $this->workspaceId)->whereIn('status', ['pending', 'processing'])
                ->whereIn('subject_email', FormesAdresse::toutesCasses(array_map(static fn (string $cle): string => substr($cle, 2), $lot)))->pluck('subject_email')->all();
            $this->opposer(array_fill_keys(array_map(static fn (mixed $a): string => 'e:' . mb_strtolower(trim((string) $a)), $trouvees), true), $adresses);
        }
    }

    /**
     * @param  array<array-key, true>  $trouves
     * @param  array<array-key, list<string>>  $index  valeur => sujets
     */
    private function opposer(array $trouves, array $index): void
    {
        foreach (array_keys($trouves) as $valeur) {
            $this->opposes += array_fill_keys($index[$valeur] ?? [], true);
        }
    }

    /**
     * Le registre des pages ne garde qu'une empreinte de l'adresse exacte : avec ou sans « www. », barre finale, « s ».
     *
     * @return list<string>
     */
    private static function ecrituresPage(string $page): array
    {
        $page = trim($page);
        if ($page === '') {
            return [];
        }
        $profil = LinkedinSlug::normalize($page);
        $nues = [(string) preg_replace('~^(?:https?:)?//~i', '', $page), ...($profil !== null && str_contains($page, '/') ? ["linkedin.com/in/{$profil}", "fr.linkedin.com/in/{$profil}"] : [])];
        $ecritures = [$page];
        foreach ($nues as $nue) {
            [$hote, $chemin] = explode('/', $nue, 2) + [1 => ''];
            $nue = rtrim(preg_replace('/^www\./', '', mb_strtolower($hote)) . '/' . $chemin, '/');
            foreach (["https://{$nue}", "https://www.{$nue}", "http://{$nue}", "http://www.{$nue}"] as $url) {
                array_push($ecritures, $url, "{$url}/");
            }
        }

        return array_values(array_unique($ecritures));
    }
}
