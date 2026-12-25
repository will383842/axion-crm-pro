<?php

namespace App\Crm\Medias;

use App\Crm\FichesProtegees;
use App\Crm\Journal\JournalActions;
use App\Crm\Propositions\Propositions;
use App\Crm\Taxonomy;
use App\Crm\Telephone\NormaliseurTelephone;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * CE QUI EST ÉCRIT SUR UN MÉDIA, ET COMMENT REVENIR EN ARRIÈRE.
 *
 * Seule la table `media` est écrite, et seulement ses champs VIDES. À la place,
 * une PROPOSITION sur la fiche de l'éditeur, qui reste intacte, si :
 *   - le média porte déjà une autre valeur ;
 *   - la fiche a une valeur saisie ou déclarée pour ce champ (même vidée) ;
 *   - la fiche est protégée. L'étiquette de la presse harmonisée ne compte
 *     pas : toute fiche de presse la porte, elle écarte des campagnes, pas de
 *     sa propre ligne `media` (déjà le choix de `crm:presse:verifier-sites`).
 * La file de propositions ne connaît que les fiches et les personnes. Sans
 * fiche, ou si la fiche porte plusieurs médias, rien n'est proposé : le numéro
 * d'un titre n'est pas celui de son éditeur. Le conflit est compté et tracé.
 *
 * Chaque écriture et sa trace sont dans la même transaction, ouverte par
 * l'appelant. À blanc, les mêmes décisions sont rendues sans rien écrire.
 */
final class EcritureMediasRegion
{
    /** Champ du média → champ de la fiche. */
    private const CHAMPS = ['website' => 'website', 'email' => 'email_generic', 'phone' => 'phone'];

    public function __construct(
        private readonly Propositions $propositions,
        private readonly JournalActions $journal,
        private readonly OppositionsMedia $oppositions,
        private readonly string $workspaceId,
        private readonly string $region,
        private readonly string $lot,
        private readonly bool $aBlanc,
    ) {}

    /**
     * Le site et les coordonnées trouvés. Rend les compteurs à augmenter. Les
     * oppositions sont RELUES ici, sur les lignes verrouillées : une coordonnée
     * refusée depuis la lecture n'est ni écrite ni proposée.
     *
     * @param  stdClass  $lu  la ligne lue au départ (`MediasRegion::selectionSql`)
     * @param  array{url: string, preuve: string, methode: string}  $site
     * @param  array{email?: array{0: string, 1: string}, phone?: array{0: string, 1: string}}  $contacts  champ → [valeur, page]
     * @param  bool  $incomplet  une page de contact était en panne
     * @return list<string>
     */
    public function ecrire(stdClass $lu, array $site, array $contacts, bool $incomplet = false): array
    {
        $id = (int) $lu->id;
        [$m, $fiche] = $this->relire($lu);
        if ($m === null) {
            return ['ecartes'];
        }
        if ($this->oppositions->refuse($m, $fiche)) {
            // Média ou éditeur opposé : pas même son site. La ligne n'est pas touchée ; la trace évite de le relire tant que l'opposition tient (`MediasRegion::opposesSql`).
            if (! $this->aBlanc) {
                $this->tracer(MediasRegion::EVENEMENT_SANS_SITE, $id, ['raison' => MediasRegion::RAISON_OPPOSITION]);
            }

            return array_fill(0, 1 + count($contacts), 'rejet_opposition');
        }
        [$contacts, $compteurs] = $this->oppositions->retirer($m, $fiche, $contacts);
        if ($incomplet) {
            $compteurs[] = 'contacts_non_lus';
        }
        $ecrits = $conflits = [];
        $libre = static fn (string $champ): bool => trim((string) $m->{$champ}) === '' && ! ($fiche->protegee ?? false)
            && ! in_array($fiche->origines[self::CHAMPS[$champ]] ?? null, Taxonomy::FIELD_ORIGINS_PROTEGEES, true);
        // Sans site écrit, ses coordonnées ne sont pas écrites non plus : elles suivent sa proposition.
        $siteEcrit = $libre('website');
        foreach (['website' => [$site['url'], $site['url']], ...$contacts] as $champ => [$valeur, $page]) {
            $actuel = trim((string) $m->{$champ});
            if ($actuel !== '' && self::normal($champ, $actuel) === $valeur) {
                $compteurs[] = $champ . '_identiques';

                continue;
            }
            if ($siteEcrit && $libre($champ)) {
                $ecrits[$champ] = $valeur;
                $compteurs[] = $champ . '_ecrits';

                continue;
            }
            $conflits[] = $champ;
            $compteurs[] = $this->proposer($fiche, self::CHAMPS[$champ], $valeur, $page);
        }
        if ($this->aBlanc) {
            return $compteurs;
        }
        $socials = json_decode((string) $m->socials, true);
        $avant = ['website_status' => $m->website_status, 'website_method' => $m->website_method, 'website_checked_at' => $m->website_checked_at,
            'contacts_scraped_at' => is_array($socials) ? ($socials['contacts_scraped_at'] ?? null) : null];
        $marques = [MediasRegion::CLE => $this->marqueur($siteEcrit ? 'site' : 'propose', $site['preuve']) + ($incomplet ? ['contacts' => 'panne'] : [])];
        $colonnes = $ecrits;
        if ($siteEcrit) {
            $colonnes += ['website_status' => 'found', 'website_method' => $site['methode'], 'website_checked_at' => now(), 'updated_at' => now()];
            $marques['contacts_scraped_at'] = now()->toIso8601String();
        }
        DB::table('media')->where('id', $id)->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')
            ->update($colonnes + ['socials' => DB::raw(self::objetSql() . ' || ' . DB::getPdo()->quote(json_encode($marques, JSON_THROW_ON_ERROR)) . '::jsonb')]);
        $this->tracer(MediasRegion::EVENEMENT, $id, [
            'preuve' => $site['preuve'], 'site' => $site['url'], 'ecrits' => array_map($this->journal->empreinte(...), $ecrits), 'conflits' => $conflits, 'avant' => $avant,
        ]);

        return $compteurs;
    }

    /** Aucun site prouvé : le seul marqueur, pour ne pas chercher deux fois. Rend le compteur à augmenter. */
    public function sansSite(stdClass $lu): string
    {
        $id = (int) $lu->id;
        if ($this->relire($lu)[0] === null) {
            return 'ecartes';
        }
        if (! $this->aBlanc) {
            DB::update(
                'UPDATE media SET socials = ' . self::objetSql() . ' || jsonb_build_object(?::text, ?::jsonb) WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL',
                [MediasRegion::CLE, json_encode($this->marqueur('aucun'), JSON_THROW_ON_ERROR), $id, $this->workspaceId],
            );
            $this->tracer(MediasRegion::EVENEMENT_SANS_SITE, $id, []);
        }

        return 'sans_site';
    }

    /** Rien de conclu (`panne`, `change`, `erreur`) : la ligne `media` n'est pas touchée, le prochain passage la reprend. */
    public function aReprendre(int $id, string $raison): void
    {
        if (! $this->aBlanc) {
            $this->tracer(MediasRegion::EVENEMENT_A_REPRENDRE, $id, ['raison' => $raison]);
        }
    }

    /**
     * Retour arrière d'un lot : chaque champ qu'il a écrit est revidé s'il porte
     * ENCORE la valeur écrite ; une valeur changée depuis est gardée. Le média
     * peut alors être cherché à nouveau, mais seulement avec `--depuis-debut`.
     * Les propositions ouvertes restent. Un média à la corbeille est sauté et compté.
     *
     * @return array{medias: int, champs: int, gardes: int, corbeille: int}|null null : lot inconnu
     */
    public function annuler(): ?array
    {
        $evenements = DB::table('business_events')->where('workspace_id', $this->workspaceId)
            ->whereIn('action', [MediasRegion::EVENEMENT, MediasRegion::EVENEMENT_SANS_SITE])->where('context->lot', $this->lot)
            ->orderBy('id')->get(['resource_id', 'context']);
        if ($evenements->isEmpty()) {
            return null;
        }
        $bilan = ['medias' => 0, 'champs' => 0, 'gardes' => 0, 'corbeille' => 0];
        foreach ($evenements as $e) {
            $contexte = (array) json_decode((string) $e->context, true);
            $m = DB::table('media')->where('id', (int) $e->resource_id)->where('workspace_id', $this->workspaceId)
                ->when(! $this->aBlanc, static fn ($q) => $q->lockForUpdate())->first(['id', 'website', 'email', 'phone', 'socials', 'deleted_at']);
            $socials = $m === null ? null : json_decode((string) $m->socials, true);
            // Déjà annulé, ou marqué depuis par un autre lot : rien à défaire.
            if ($m === null || ! is_array($socials) || ($socials[MediasRegion::CLE]['lot'] ?? null) !== $this->lot) {
                continue;
            }
            if ($m->deleted_at !== null) {
                $bilan['corbeille']++;

                continue;
            }
            $colonnes = [];
            foreach ((array) ($contexte['ecrits'] ?? []) as $champ => $empreinte) {
                if (isset(self::CHAMPS[$champ]) && $m->{$champ} !== null && hash_equals((string) $empreinte, $this->journal->empreinte((string) $m->{$champ}))) {
                    $colonnes[$champ] = null;
                } else {
                    $bilan['gardes']++;
                }
            }
            $bilan['medias']++;
            $bilan['champs'] += count($colonnes);
            if ($this->aBlanc) {
                continue;
            }
            $avant = (array) ($contexte['avant'] ?? []);
            unset($socials[MediasRegion::CLE]);
            if (array_key_exists('website', $colonnes)) {
                $colonnes += array_intersect_key($avant, ['website_status' => 1, 'website_method' => 1, 'website_checked_at' => 1]);
                unset($socials['contacts_scraped_at']);
                if (($avant['contacts_scraped_at'] ?? null) !== null) {
                    $socials['contacts_scraped_at'] = $avant['contacts_scraped_at'];
                }
            }
            if (array_key_exists('email', $colonnes)) {
                $colonnes['email_confidence'] = null; // posée depuis par `media:score-confidence`
            }
            DB::table('media')->where('id', $m->id)->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')
                ->update($colonnes + ['socials' => $socials === [] ? null : json_encode($socials, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $this->tracer(MediasRegion::EVENEMENT_ANNULATION, (int) $m->id, ['champs' => array_keys(array_intersect_key($colonnes, self::CHAMPS))]);
        }

        return $bilan;
    }

    /**
     * Le média et sa fiche, verrouillés, s'ils sont restés ceux qu'on a lus : nom, SIREN et éditeur ont servi à
     * prouver le site et à juger les oppositions. Sinon [null, null], et le média est à reprendre.
     *
     * @return array{0: stdClass|null, 1: stdClass|null}
     */
    private function relire(stdClass $lu): array
    {
        $m = $this->mediaLibre((int) $lu->id);
        $fiche = $m === null || $m->company_id === null ? null : $this->fiche((int) $m->company_id);
        $cle = static fn (mixed ...$v): array => array_map(static fn (mixed $x): string => trim((string) $x), $v);
        if ($m === null || ($m->company_id !== null && $fiche === null)
            || $cle($m->name, $m->siren, $m->company_id, $fiche?->siren) !== $cle($lu->name, $lu->siren, $lu->company_id, $lu->fiche_siren)) {
            if ($m !== null) { // sinon il est supprimé, déjà passé ou pourvu d'un site : rien à reprendre
                $this->aReprendre((int) $lu->id, 'change');
            }

            return [null, null];
        }

        return [$m, $fiche];
    }

    /** Le média, verrouillé (sauf à blanc), s'il est toujours vivant, sans site et jamais passé. */
    private function mediaLibre(int $id): ?stdClass
    {
        return DB::table('media')->where('id', $id)->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')
            ->whereRaw("COALESCE(btrim(website), '') = '' AND (socials -> '" . MediasRegion::CLE . "') IS NULL")
            ->when(! $this->aBlanc, static fn ($q) => $q->lockForUpdate())
            ->first(['id', 'name', 'siren', 'company_id', 'website', 'email', 'phone', 'website_status', 'website_method', 'website_checked_at', 'socials']);
    }

    /** La fiche ouverte de l'éditeur, avec `origines`, `protegee` et `seul` (elle ne porte que ce média) ; null si elle est fermée. */
    private function fiche(int $companyId): ?stdClass
    {
        $tags = array_values(array_diff(FichesProtegees::TAGS, [FichesProtegees::TAG_PRESSE]));
        $f = DB::table('companies')->where('id', $companyId)->where('workspace_id', $this->workspaceId)
            ->whereNull('deleted_at')->whereNull('insee_ferme_le')->whereNull('insee_non_diffusible_le')
            ->when(! $this->aBlanc, static fn ($q) => $q->sharedLock())
            ->selectRaw('id, siren, legal_form, metadata, website, email_generic, phone, field_origins, NOT ' . FichesProtegees::conditionSql('companies.id', $tags, 'companies.workspace_id') . ' AS protegee,
                (SELECT count(*) FROM media n WHERE n.company_id = companies.id AND n.deleted_at IS NULL) = 1 AS seul')->first();
        if ($f !== null) {
            $f->origines = (array) json_decode((string) $f->field_origins, true);
        }

        return $f;
    }

    private function proposer(?stdClass $fiche, string $champ, string $valeur, string $page): string
    {
        if ($fiche === null || ! $fiche->seul) {
            return 'conflits_sans_file';
        }
        $actuel = trim((string) $fiche->{$champ});
        if ($actuel !== '' && self::normal($champ, $actuel) === $valeur) {
            return 'deja_proposes';
        }
        if ($this->aBlanc) {
            return Propositions::dejaEnAttente($this->workspaceId, Propositions::ENTREPRISE, (int) $fiche->id, $champ, $valeur) ? 'deja_proposes' : 'propositions';
        }

        return match ($this->propositions->proposerAutomatisme($this->workspaceId, Propositions::ENTREPRISE, (int) $fiche->id, $champ, $valeur, Propositions::ORIGINE_SITE_VERIFIE, $page)) {
            Propositions::PROPOSEE => 'propositions',
            Propositions::IGNOREE => 'rejet_opposition', // organisation opposée depuis la lecture
            default => 'deja_proposes',
        };
    }

    /** La forme comparable d'une valeur en place. */
    private static function normal(string $champ, string $valeur): string
    {
        return $champ === 'phone' ? (NormaliseurTelephone::normaliser($valeur) ?? $valeur) : mb_strtolower($valeur);
    }

    /** @return array<string, int|string> */
    private function marqueur(string $resultat, ?string $preuve = null): array
    {
        return ['resultat' => $resultat, 'region' => $this->region, 'lot' => $this->lot, 'le' => now()->toDateString(), 'v' => MediasRegion::VERSION] + ($preuve === null ? [] : ['preuve' => $preuve]);
    }

    /** @param  array<string, mixed>  $contexte */
    private function tracer(string $action, int $id, array $contexte): void
    {
        DB::table('business_events')->insert([
            'workspace_id' => $this->workspaceId, 'action' => $action, 'resource_type' => 'media', 'resource_id' => (string) $id,
            'context' => json_encode(['lot' => $this->lot] + ($this->region === '' ? [] : ['region' => $this->region]) + $contexte, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    /** `socials` absent, ou qui n'est pas un objet, ne garderait pas la clé ajoutée. */
    private static function objetSql(): string
    {
        return "(CASE WHEN jsonb_typeof(socials) = 'object' THEN socials ELSE '{}'::jsonb END)";
    }
}
