<?php

namespace App\Crm\Rgpd;

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Outbound\TransmissionsDeLaPersonne;
use App\Crm\Propositions\Propositions;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Copie (art. 15 et 20) et effacement (art. 17) : la personne est cherchée AUSSI dans les contacts transmis par les apporteurs (décision du 24/12/2026).
 * Une seule classe pour les deux droits et les deux portes (console, site) : ce qu'on sait mettre à l'écart, on sait le montrer.
 *
 * QUI : {@see TransmissionsDeLaPersonne} trouve ses transmissions (reçues, corrigées, validées, refusées, annulées, remplacées). Puis, version par
 * version, seule compte celle qui porte SON nom, celui qu'on lui connaît à l'adresse demandée. Une transmission corrigée d'un nom à un autre est donc à
 * deux personnes, et chacune ne lit et n'écarte que sa version. Rattachée par erreur à la fiche d'une autre, elle n'est pas à l'autre.
 *
 * AU DOUTE (adresse que plusieurs noms partagent, carnet dont le nom a changé) : rien n'est montré ni marqué. Le nombre est rendu (`a_verifier`), pour
 * qu'un humain regarde.
 *
 * EFFACER, ici comme partout au CRM ({@see MiseAEcart}) : mettre à l'écart, sans rien supprimer ni vider. La ligne porte une marque dans sa `charge`
 * ({@see self::MARQUE}) et l'écran ne la montre plus ; encore en file, elle passe à `opposee`, ce qui ferme son carnet. Le journal, en ajout seul,
 * n'est pas touché : il est caché par la marque.
 *
 * @phpstan-type Sienne array{id: int, ref: string, statut: string, charge: array<string, mixed>, versions: array<int, array<string, mixed>>, partagee: bool, appliquee: bool, cible: ?int, recu_le: string, information: ?string}
 */
final class TransmissionsDuDemandeur
{
    /** Clé de la `charge` : {le, motif, versions}. `versions` : 0 reçue, 1 corrigée ; l'autre version peut être celle d'une autre personne. */
    public const MARQUE = 'mise_a_l_ecart';

    private const EN_FILE = ['a_valider', 'a_arbitrer', 'remplacee'];

    /** Colonnes du journal qui portent une donnée de la personne, et non un repère interne. */
    private const CHAMPS = ['first_name', 'last_name', 'title', 'email', 'phone'];

    private const PERSONNE = ['prenom', 'nom', 'fonction', 'email', 'telephone'];

    // ── La copie ────────────────────────────────────────────────────────────

    /**
     * Tout ce que les transmissions de CET espace disent d'elle. Ni l'apporteur, ni les références, ni la décision : `opposee` reste entre serveurs.
     *
     * @return array{lignes: list<array<string, mixed>>, a_verifier: int}
     */
    public function copie(string $espace, string $email, ?string $personKey = null): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $email, $personKey): array {
            [$siennes, $aVerifier, $elle] = $this->trouver($espace, $email, $personKey);
            $fiches = $this->sesFiches($espace, $siennes, $elle);
            $modifications = $this->modifications($espace, $siennes, [...array_keys($fiches), ...self::fiches($elle)]);
            $propositions = $this->propositions($espace, $siennes);

            return ['a_verifier' => $aVerifier, 'lignes' => array_map(static fn (array $s): array => [
                'origine' => AppliquerEnrichissement::ORIGINE, 'recu_le' => $s['recu_le'], 'information_tiers_version' => $s['information'],
                'entreprise' => $s['charge']['entreprise']['denomination'] ?? null, 'recue' => self::donnees($s['versions'][0] ?? null), 'corrigee' => self::donnees($s['versions'][1] ?? null),
                // Corrigée sous un autre nom : l'autre version n'est peut-être pas la sienne. On le dit, sans la montrer.
                'autre_version_non_montree' => $s['partagee'], 'fiche' => $s['appliquee'] ? $fiches[$s['cible']] ?? null : null,
                'modifications' => $modifications[$s['id']] ?? [], 'propositions' => $s['appliquee'] ? $propositions[$s['ref']] ?? [] : [],
            ], $siennes)];
        });
    }

    /**
     * Parmi les propositions ouvertes sur ces fiches, celles qui viennent d'une transmission qui n'est pas la sienne : elles ne lui sont pas montrées.
     *
     * @param  list<int>  $fiches
     * @return list<int>
     */
    public function propositionsDAutrui(string $espace, array $fiches, string $email): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $fiches, $email): array {
            $recues = $fiches === [] ? [] : DB::table('propositions_champs')->where('workspace_id', $espace)->where('entite', Propositions::PERSONNE)->whereIn('entite_id', $fiches)
                ->where('origine', AppliquerEnrichissement::ORIGINE)->whereIn('reference_externe', DB::table('reseau_enrichissements')->where('workspace_id', $espace)->select('subject_ref'))
                ->pluck('reference_externe', 'id')->all();
            $siennes = $recues === [] ? [] : array_column(array_filter($this->trouver($espace, $email, null)[0], static fn (array $s): bool => $s['appliquee']), 'ref');

            return array_map('intval', array_keys(array_filter($recues, static fn (mixed $ref): bool => ! in_array($ref, $siennes, true))));
        });
    }

    // ── L'effacement ────────────────────────────────────────────────────────

    /**
     * Une décision et un effacement ne se croisent pas : même verrou que la réception et la validation, pris AVANT toute fiche. Seulement là où il y a
     * des transmissions, et toujours dans le même ordre.
     *
     * @param  list<string>  $espaces
     */
    public function verrouiller(array $espaces): void
    {
        sort($espaces);
        foreach ($espaces as $espace) {
            WorkspaceContext::run($espace, static function () use ($espace): void {
                if (DB::table('reseau_enrichissements')->where('workspace_id', $espace)->exists()) {
                    ReseauEnrichissementIngest::verrouiller($espace);
                }
            });
        }
    }

    /**
     * À relever AVANT de masquer quoi que ce soit : ses transmissions, et les numéros et le nom qu'elles lui donnent (anti-réinsertion).
     * Un numéro qu'une autre transmission donne à un autre nom n'est pas rendu.
     *
     * @return array{siennes: list<Sienne>, a_verifier: int, fiches: list<int>, telephones: list<string>, cles_nom: list<string>, noms: list<string>}
     */
    public function relever(string $espace, string $email, ?string $personKey = null): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $email, $personKey): array {
            [$siennes, $aVerifier, $elle] = $this->trouver($espace, $email, $personKey);
            $fiches = array_keys($this->sesFiches($espace, $siennes, $elle));
            $numeros = array_unique(array_filter(array_map(static fn (array $v): string => trim((string) ($v['telephone'] ?? '')), array_merge([], ...array_column($siennes, 'versions')))));
            $lecture = new TransmissionsDeLaPersonne;
            $aUnAutre = static fn (string $n): bool => array_filter($elle->noms(), static fn (string $nom): bool => ! $lecture->autreNomAuNumero($espace, [$n], $nom)) === [];

            return ['siennes' => $siennes, 'a_verifier' => $aVerifier, 'fiches' => $fiches, 'telephones' => array_values(array_filter($numeros, static fn (string $n): bool => ! $aUnAutre($n))),
                'cles_nom' => $fiches === [] ? [] : array_values(array_map('strval', DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $fiches)
                    ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->selectRaw('DISTINCT ' . EffacementCoordonneesFiches::CLE_NOM . ' AS cle')->pluck('cle')->all())),
                'noms' => $elle->noms()];
        });
    }

    /**
     * Met à l'écart ce que {@see self::relever()} a trouvé : ses transmissions, les propositions qu'elles ont ouvertes, et la fiche qu'elles ont créée ou
     * complétée à son nom (elle peut porter une autre adresse). Dans la transaction de l'appelant. Rejouable.
     *
     * @param  array{siennes: list<Sienne>, a_verifier: int, fiches: list<int>, ...}  $releve
     * @return array{transmissions: int, contacts: int, propositions: int}
     */
    public function ecarter(string $espace, array $releve, string $motif): array
    {
        if ($releve['a_verifier'] > 0) { // aucune coordonnée au journal
            Log::warning('rgpd.transmissions_a_verifier', ['workspace_id' => $espace, 'transmissions' => $releve['a_verifier'], 'motif' => $motif]);
        }

        return WorkspaceContext::run($espace, function () use ($espace, $releve, $motif): array {
            $n = 0;
            foreach ($releve['siennes'] as $s) {
                $marque = is_array($s['charge'][self::MARQUE] ?? null) ? $s['charge'][self::MARQUE] : ['le' => now()->toDateString(), 'motif' => $motif, 'versions' => []];
                $versions = array_values(array_unique([...(array) ($marque['versions'] ?? []), ...array_keys($s['versions'])]));
                sort($versions);
                if ($versions === ($marque['versions'] ?? null)) {
                    continue;
                }
                $carnet = $s['charge']['carnet_ref'] ?? null;
                $n += DB::update(
                    'UPDATE reseau_enrichissements SET charge = charge || jsonb_build_object(?::text, ?::jsonb), updated_at = now() WHERE workspace_id = ? AND id = ?',
                    [self::MARQUE, json_encode(['versions' => $versions] + $marque, JSON_THROW_ON_ERROR), $espace, $s['id']],
                );
                DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $s['id'])->whereIn('statut', self::EN_FILE)
                    ->update(['statut' => 'opposee'] + (is_string($carnet) ? ['lot_id' => ReseauEnrichissementIngest::empreinteCarnet($carnet)] : []));
            }
            $refs = array_column(array_filter($releve['siennes'], static fn (array $s): bool => $s['appliquee']), 'ref');

            return ['transmissions' => $n, 'contacts' => MiseAEcart::contacts($releve['fiches'], $motif), 'propositions' => $refs === [] ? 0 : DB::affectingStatement(
                "INSERT INTO propositions_champs_ecartees (proposition_id, workspace_id, motif)
                 SELECT id, workspace_id, 'demande_effacement' FROM propositions_champs WHERE workspace_id = ?::uuid AND entite = 'personne' AND reference_externe IN (SELECT jsonb_array_elements_text(?::jsonb))
                 ON CONFLICT (proposition_id) DO NOTHING",
                [$espace, json_encode($refs, JSON_THROW_ON_ERROR)],
            )];
        });
    }

    /**
     * Ses numéros connus des seules transmissions : ses fiches qui les portent refusent aussi les appels. Son nom est donné : jamais celles d'un autre.
     *
     * @param  array{telephones: list<string>, noms: list<string>, ...}  $releve
     */
    public function fermerSesNumeros(string $email, array $releve): void
    {
        if ($releve['telephones'] !== [] && $releve['noms'] !== []) {
            EcartTelephone::marquerPorteurs($releve['telephones'], null, PersonneDuRefus::parNoms($releve['noms'], [$email]), aInscrire: false);
        }
    }

    // ── Ce que l'écran peut encore montrer ──────────────────────────────────

    /**
     * Cette version (0 reçue, 1 corrigée ; `null` : celle qui a été appliquée) est-elle à l'écart ?
     *
     * @param  array<string, mixed>  $charge
     */
    public static function estEcartee(array $charge, ?int $version): bool
    {
        $ecartees = is_array($charge[self::MARQUE] ?? null) ? (array) ($charge[self::MARQUE]['versions'] ?? []) : [];

        return in_array($version ?? count(AppliquerEnrichissement::personnes($charge)) - 1, $ecartees, true);
    }

    // ── La recherche ────────────────────────────────────────────────────────

    /** @return array{0: list<Sienne>, 1: int, 2: PersonneDuRefus} ses transmissions, le nombre de celles qu'un humain doit regarder, et elle */
    private function trouver(string $espace, string $email, ?string $personKey): array
    {
        $email = mb_strtolower(trim($email));
        $cle = $personKey ?? CleDePersonne::pour($email);
        if (! DB::table('reseau_enrichissements')->where('workspace_id', $espace)->exists()) {
            return [[], 0, PersonneDuRefus::parAdresse($email, $cle)]; // canal jamais ouvert : rien à chercher
        }
        $lecture = new TransmissionsDeLaPersonne;
        // Son nom : celui qu'on lui connaît à l'adresse demandée, AVANT de suivre carnets et fiches, qui peuvent porter celui d'un autre.
        $elle = $lecture->entiere(PersonneDuRefus::parAdresse($email, $cle), [], $espace);
        // Cherchée partout, comme pour l'avis au site : lui seul se souvient d'une autre personne de cette adresse dont la ligne a été vidée. Seules les
        // lignes de CET espace sont ensuite lues.
        $trouvees = $lecture->chercher(PersonneDuRefus::parAdresse($email, $cle));
        $noms = $lecture->nomsParVersion($espace, array_map('strval', array_keys($trouvees)));
        $siennes = [];
        $aVerifier = 0;
        foreach ($noms === [] ? [] : DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('id', array_keys($noms))->orderBy('id')
            ->get(['id', 'subject_ref', 'statut', 'charge', 'cible_contact_id', 'recu_le', 'information_tiers_version']) as $l) {
            $charge = json_decode((string) $l->charge, true, 512, JSON_THROW_ON_ERROR);
            $personnes = AppliquerEnrichissement::personnes($charge);
            if ($personnes === []) {
                continue; // vidée, ou entreprise seule : plus rien d'elle
            }
            $versions = $trouvees[$l->subject_ref]['doute'] || $elle->ambigue() ? [] : array_filter($personnes, static fn (int $rang): bool => self::sonNom($elle, $noms[(int) $l->id][$rang] ?? ''), ARRAY_FILTER_USE_KEY);
            if ($versions === []) {
                $aVerifier++;

                continue;
            }
            $siennes[] = ['id' => (int) $l->id, 'ref' => (string) $l->subject_ref, 'statut' => (string) $l->statut, 'charge' => $charge, 'versions' => $versions, 'partagee' => count($versions) < count($personnes),
                'appliquee' => isset($versions[count($personnes) - 1]), 'cible' => $l->cible_contact_id === null ? null : (int) $l->cible_contact_id, 'recu_le' => (string) $l->recu_le, 'information' => $l->information_tiers_version];
        }

        return [$siennes, $aVerifier, $elle];
    }

    private static function sonNom(PersonneDuRefus $elle, string $nom): bool
    {
        return trim($nom) !== '' && $elle->nommee() && ! $elle->autreNom($nom);
    }

    /** @return list<int> ses fiches contact (une ligne de la file a un identifiant négatif) */
    private static function fiches(PersonneDuRefus $elle): array
    {
        return array_values(array_filter($elle->ids(), static fn (int $id): bool => $id > 0));
    }

    /**
     * Les fiches que ses transmissions ont créées ou complétées, et qui portent son nom. Corbeille comprise.
     *
     * @param  list<Sienne>  $siennes
     * @return array<int, array<string, ?string>>
     */
    private function sesFiches(string $espace, array $siennes, PersonneDuRefus $elle): array
    {
        $cibles = array_values(array_unique(array_filter(array_map(static fn (array $s): int => $s['appliquee'] ? (int) $s['cible'] : 0, $siennes))));
        $ids = array_map(static fn (stdClass $f): int => (int) $f->id, array_filter(
            $cibles === [] ? [] : PersonneDuRefus::lire($espace, 'id = ANY(?::bigint[])', ['{' . implode(',', $cibles) . '}']),
            static fn (stdClass $f): bool => self::sonNom($elle, (string) $f->nom),
        ));

        return $ids === [] ? [] : array_map(
            static fn (stdClass $f): array => ['prenom' => $f->first_name, 'nom' => $f->last_name, 'fonction' => $f->title, 'email' => $f->email, 'telephone' => $f->phone],
            DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $ids)->get(['id', ...self::CHAMPS, 'deleted_at'])->keyBy('id')->all(),
        );
    }

    /**
     * Ce que le journal garde d'elle : la valeur écrite, si la version appliquée est la sienne ; la valeur d'avant, si la fiche est la sienne et que cette
     * valeur n'y venait pas de la transmission d'un autre.
     *
     * @param  list<Sienne>  $siennes
     * @param  list<int>  $fiches
     * @return array<int, list<array{champ: string, valeur_avant: ?string, valeur_apres: ?string, le: string}>> par transmission
     */
    private function modifications(string $espace, array $siennes, array $fiches): array
    {
        $appliquees = array_column(array_filter($siennes, static fn (array $s): bool => $s['appliquee']), 'id', 'id');
        $cibles = array_values(array_filter(array_column($siennes, 'cible')));
        $lignes = $cibles === [] ? [] : DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('entite', Propositions::PERSONNE)->whereIn('entite_id', $cibles)
            ->whereIn('champ', self::CHAMPS)->where('geste', '!=', 'rattachement')->orderBy('id')->get(['enrichissement_id', 'entite_id', 'geste', 'champ', 'valeur_avant', 'valeur_apres', 'le'])->all();
        $dAutrui = [];
        foreach ($lignes as $j) {
            if ($j->geste !== 'annulation' && ! isset($appliquees[(int) $j->enrichissement_id]) && $j->valeur_apres !== null) {
                $dAutrui["{$j->entite_id}|{$j->champ}|{$j->valeur_apres}"] = true;
            }
        }
        $r = [];
        foreach ($lignes as $j) {
            $enr = (int) $j->enrichissement_id;
            $deLaFiche = static fn (?string $v): ?string => in_array((int) $j->entite_id, $fiches, true) && ! isset($dAutrui["{$j->entite_id}|{$j->champ}|{$v}"]) ? $v : null;
            // Une annulation fait le chemin inverse : la valeur transmise est « avant », celle de la fiche « après ».
            [$avant, $apres] = $j->geste === 'annulation' ? [$j->valeur_avant, $deLaFiche($j->valeur_apres)] : [$deLaFiche($j->valeur_avant), $j->valeur_apres];
            if (isset($appliquees[$enr]) && ($avant !== null || $apres !== null)) {
                $r[$enr][] = ['champ' => (string) $j->champ, 'valeur_avant' => $avant, 'valeur_apres' => $apres, 'le' => (string) $j->le];
            }
        }

        return $r;
    }

    /**
     * @param  list<Sienne>  $siennes
     * @return array<string, list<array{champ: string, valeur_proposee: string}>> par référence
     */
    private function propositions(string $espace, array $siennes): array
    {
        $r = [];
        foreach ($siennes === [] ? [] : DB::table('propositions_champs')->where('workspace_id', $espace)->where('entite', Propositions::PERSONNE)->whereIn('reference_externe', array_column($siennes, 'ref'))
            ->orderBy('id')->get(['reference_externe', 'champ', 'valeur_proposee']) as $p) {
            $r[(string) $p->reference_externe][] = ['champ' => (string) $p->champ, 'valeur_proposee' => (string) $p->valeur_proposee];
        }

        return $r;
    }

    /**
     * @param  ?array<string, mixed>  $personne
     * @return ?array<string, mixed>
     */
    private static function donnees(?array $personne): ?array
    {
        return $personne === null ? null : array_replace(array_fill_keys(self::PERSONNE, null), array_intersect_key($personne, array_flip(self::PERSONNE)));
    }
}
