<?php

namespace App\Crm\RelationsLinkedin;

use App\Crm\Contacts\AjoutContact;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\AuditLogger;
use App\Support\LinkedinSlug;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Les gestes du propriétaire sur SES relations : rattacher à une entreprise, « c'est la même personne », « ce n'est pas
 * elle », ne plus garder (ou opposition de la personne). Jamais de fusion automatique, aucune ligne supprimée, aucun
 * envoi. La fiche créée ou complétée passe par {@see AjoutContact} : un contact ordinaire, avec toutes ses gardes.
 * Journal : des identifiants seulement, aucun nom.
 *
 * Réponse : `etat` = rattachee, a_rattacher, retiree, doublons (+ `doublons`), doublon, opposition, introuvable,
 * deja_traitee, choix_invalide, organisation_introuvable, sans_nom.
 */
final class GestesRelation
{
    public const MOTIFS = [
        'ne_plus_garder' => 'relation LinkedIn retirée par le propriétaire',
        'opposition' => 'relation LinkedIn : la personne s’y oppose',
    ];

    public function __construct(private readonly AjoutContact $ajout = new AjoutContact) {}

    /** @return array<string, mixed> */
    public function rattacher(string $ws, string $uid, int $id, int $companyId, ?string $fonction, ?int $fusionnerAvec): array
    {
        return $this->surRelation($ws, $uid, $id, ['a_rattacher'], function (\stdClass $r) use ($ws, $uid, $companyId, $fonction, $fusionnerAvec): array {
            $entreprise = $this->ajout->entreprise($ws, $companyId, null);
            if (is_string($entreprise)) {
                return ['etat' => 'organisation_introuvable'];
            }
            $cle = is_string($r->profil) ? $r->profil : null;
            $porteurs = [];
            if ($cle !== null) {
                [$vivants, $ecartes] = (new ControleRelations)->contactsParProfil($ws, [$cle]);
                if (isset($ecartes[$cle])) {
                    return ['etat' => 'opposition'];
                }
                $porteurs = $vivants[$cle] ?? [];
            }
            $memeNom = $this->ajout->doublons($ws, null, $r->prenom, $r->nom, $entreprise['id']);
            $proposes = array_values(array_unique([...$porteurs, ...array_column($memeNom, 'id')]));
            if ($fusionnerAvec === null && $proposes !== []) {
                return ['etat' => 'doublons', 'doublons' => $this->fiches($ws, $proposes, $cle)];
            }
            if ($fusionnerAvec !== null && ! in_array($fusionnerAvec, $proposes, true)) {
                return ['etat' => 'choix_invalide'];
            }
            if ($fusionnerAvec === null && $r->nom === null && $r->prenom === null) {
                return ['etat' => 'sans_nom'];
            }

            return $this->ecrireLaFiche($ws, $uid, $r, $fusionnerAvec, $entreprise['id'], $fonction);
        });
    }

    /** @return array<string, mixed> */
    public function memePersonne(string $ws, string $uid, int $id, int $contactId): array
    {
        return $this->surRelation($ws, $uid, $id, ['a_trancher'], function (\stdClass $r) use ($ws, $uid, $contactId): array {
            if (! in_array($contactId, $this->porteursDuNom($ws, $r), true)) {
                return ['etat' => 'choix_invalide'];
            }
            $companyId = (int) DB::table('contacts')->where('workspace_id', $ws)->where('id', $contactId)->whereNull('deleted_at')->value('company_id');

            return $this->ecrireLaFiche($ws, $uid, $r, $contactId, $companyId, null);
        });
    }

    /** @return array<string, mixed> */
    public function pasLaMeme(string $ws, string $uid, int $id): array
    {
        return $this->surRelation($ws, $uid, $id, ['a_trancher'], function (\stdClass $r) use ($ws, $uid): array {
            DB::table('relations_linkedin')->where('id', $r->id)->update(['etat' => 'a_rattacher', 'updated_at' => now()]);
            $this->journal('relations_linkedin.autre_personne', $ws, $uid, (int) $r->id);

            return ['etat' => 'a_rattacher'];
        });
    }

    /**
     * La relation est vidée, jamais supprimée, et son profil entre au registre des refus : elle ne reviendra pas. Sur une
     * opposition de la personne, voir aussi {@see self::opposer()}. Jamais aucune ligne supprimée.
     *
     * @return array<string, mixed>
     */
    public function retirer(string $ws, string $uid, int $id, string $motif): array
    {
        return $this->surRelation($ws, $uid, $id, ['a_rattacher', 'a_trancher', 'rattachee'], function (\stdClass $r) use ($ws, $uid, $motif): array {
            self::vider($ws, $uid, $r, self::MOTIFS[$motif], $motif === 'opposition');
            $this->journal('relations_linkedin.retiree', $ws, $uid, (int) $r->id, ['motif' => $motif]);

            return ['etat' => 'retiree'];
        });
    }

    /**
     * Retrait d'une relation : registre des refus, ligne vidée, et l'empreinte du nom et de la date gardée à part pour
     * qu'un fichier où le lien a changé, ou manque, ne la ramène pas. Appelé aussi par l'effacement RGPD.
     */
    public static function vider(string $ws, string $uid, \stdClass $r, string $motif, bool $opposition = false): void
    {
        // Lue une fois, corbeille comprise : une opposition survit à la corbeille.
        $c = $r->contact_id === null ? null : DB::table('contacts')->where('workspace_id', $ws)->where('id', $r->contact_id)->first(['id', 'first_name', 'last_name', 'email', 'phone', 'linkedin_url', 'deleted_at']);
        $sien = $c === null ? null : ProfilRelation::identifiant((string) $c->linkedin_url);
        // Les deux écritures des accents : l'envoi compare le lien de la fiche tel qu'il est écrit.
        $liens = is_string($r->profil) ? array_map(ProfilRelation::lien(...), ProfilRelation::formes($r->profil)) : [];
        if ($sien !== null && ($opposition || $sien === $r->profil)) {
            $liens[] = (string) $c?->linkedin_url;
        }
        foreach (array_unique($liens) as $lien) {
            if (LinkedinSlug::normalize($lien) !== null) {
                (new RegistreOppositionLinkedin)->inscrire($ws, $lien, $motif, $uid, 'manuel');
            }
        }
        if ($opposition && $c !== null) {
            self::opposer($c, $sien !== null);
        }
        $prenom = $r->prenom;
        $nom = $r->nom;
        if ($nom === null && $prenom === null) {
            [$prenom, $nom] = [$c?->first_name, $c?->last_name];
        }
        if ($r->relation_le !== null && ($prenom !== null || $nom !== null)) {
            $cle = DB::selectOne('SELECT public.cle_nom_personne(?, ?) AS c', [ProfilRelation::nomPourComparer((string) $prenom), ProfilRelation::nomPourComparer((string) $nom)]);
            DB::table('relations_linkedin')->insertOrIgnore([
                'workspace_id' => $ws, 'utilisateur_id' => $r->utilisateur_id, 'etat' => 'retiree', 'lot' => (string) Str::uuid(),
                'profil_empreinte' => ProfilRelation::empreinteSansLien((string) ($cle->c ?? ''), substr((string) $r->relation_le, 0, 10)),
                'relation_le' => null, 'vue_le' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('relations_linkedin')->where('id', $r->id)->update(['etat' => 'retiree', 'prenom' => null, 'nom' => null, 'profil' => null, 'updated_at' => now()]);
    }

    /**
     * La personne s'oppose : même geste qu'une opposition de l'écran RGPD (adresse et numéros fermés partout, site prévenu).
     * Une fiche sans adresse ni profil n'a rien que l'envoi puisse reconnaître : une adresse trouvée plus tard la rendrait
     * joignable. Elle est donc mise à l'écart, comme toute personne opposée ({@see MiseAEcart}).
     */
    private static function opposer(\stdClass $c, bool $profilConnu): void
    {
        $email = trim((string) $c->email);
        $source = 'gdpr_art21_console';
        if ($email !== '') {
            app(GdprErasureService::class)->opposerAuTelephone($email, $source, 'gdpr_art21');
        }
        app(DeduplicationService::class)->addOptOut($email === '' ? null : $email, $c->phone, source: $source, reason: 'gdpr_art21');
        foreach ($email === '' ? [] : DeduplicationService::UNIVERS_OPPOSITION as $portee) {
            (new OppositionSortante)->signalerAdresseSansBloquer($email, $portee, 'rgpd_art21', 'console_relations');
        }
        if ($email === '' && ! $profilConnu && $c->deleted_at === null) {
            MiseAEcart::contacts([(int) $c->id], 'opposition_relation');
        }
    }

    /**
     * Les fiches à comparer avec une relation « à vérifier », et si une fiche presse sans profil porte le même nom.
     *
     * @return array{fiches: list<array<string, mixed>>, presse: bool}|null null : relation introuvable
     */
    public function aComparer(string $ws, string $uid, int $id): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $uid, $id): ?array {
            $r = $this->relation($ws, $uid, $id);
            if ($r === null || $r->etat !== 'a_trancher') {
                return null;
            }
            $presse = DB::selectOne(
                'SELECT EXISTS (SELECT 1 FROM journalists WHERE workspace_id = ? AND deleted_at IS NULL
                AND public.cle_nom_personne(first_name, last_name) = ANY (ARRAY[public.cle_nom_personne(?, ?), public.cle_nom_personne(?, ?)])) AS e',
                [$ws, (string) $r->prenom, (string) $r->nom, (string) $r->nom, (string) $r->prenom],
            );

            return ['fiches' => $this->fiches($ws, $this->porteursDuNom($ws, $r), is_string($r->profil) ? $r->profil : null), 'presse' => (bool) ($presse->e ?? false)];
        });
    }

    /**
     * @param  list<string>  $etats
     * @param  \Closure(\stdClass): array<string, mixed>  $geste
     * @return array<string, mixed>
     */
    private function surRelation(string $ws, string $uid, int $id, array $etats, \Closure $geste): array
    {
        return WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $uid, $id, $etats, $geste): array {
            $r = $this->relation($ws, $uid, $id, true);
            if ($r === null) {
                return ['etat' => 'introuvable'];
            }

            return in_array($r->etat, $etats, true) ? $geste($r) : ['etat' => 'deja_traitee'];
        }, 3));
    }

    /** La relation de CE propriétaire, ni retirée ni au registre des refus. */
    private function relation(string $ws, string $uid, int $id, bool $verrou = false): ?\stdClass
    {
        $q = DB::table('relations_linkedin')->where('workspace_id', $ws)->where('utilisateur_id', $uid)->where('id', $id)->where('etat', '<>', 'retiree');
        $r = ($verrou ? $q->lockForUpdate() : $q)->first();
        if ($r === null || (is_string($r->profil) && (new ControleRelations)->profilsRefuses($ws, [$r->profil]) !== [])) {
            return null;
        }

        return $r;
    }

    /** @return list<int> fiches vivantes du même nom (dans les deux sens), les plus anciennes d'abord */
    private function porteursDuNom(string $ws, \stdClass $r): array
    {
        [$p, $n] = [ProfilRelation::nomPourComparer((string) $r->prenom), ProfilRelation::nomPourComparer((string) $r->nom)];

        return array_values(array_map(static fn (\stdClass $l): int => (int) $l->id, DB::select(
            "SELECT id FROM contacts WHERE workspace_id = ? AND deleted_at IS NULL AND NOT (metadata ?? 'mis_a_l_ecart_le')
             AND public.cle_nom_personne(first_name, last_name) = ANY (ARRAY[public.cle_nom_personne(?, ?), public.cle_nom_personne(?, ?)])
             ORDER BY id LIMIT 10",
            [$ws, $p, $n, $n, $p],
        )));
    }

    /**
     * De quoi reconnaître une fiche, sans coordonnée.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function fiches(string $ws, array $ids, ?string $cle): array
    {
        return array_values(DB::table('contacts AS c')->leftJoin('companies AS e', static fn ($j) => $j->on('e.id', '=', 'c.company_id')->on('e.workspace_id', '=', 'c.workspace_id'))
            ->where('c.workspace_id', $ws)->whereIn('c.id', $ids)->whereNull('c.deleted_at')->orderBy('c.id')
            ->get(['c.id', 'c.first_name', 'c.last_name', 'c.role', 'c.linkedin_url', 'e.denomination'])
            ->map(static function (\stdClass $c) use ($cle): array {
                $sien = ProfilRelation::cleDeContact((string) $c->linkedin_url);

                return [
                    'id' => (int) $c->id, 'prenom' => (string) $c->first_name, 'nom' => (string) $c->last_name,
                    'fonction' => (string) $c->role, 'organisation' => (string) $c->denomination,
                    'profil' => trim((string) $c->linkedin_url) === '' ? 'aucun' : ($sien !== null && $sien === $cle ? 'meme' : 'autre'),
                ];
            })->all());
    }

    /** @return array<string, mixed> */
    private function ecrireLaFiche(string $ws, string $uid, \stdClass $r, ?int $fusionnerAvec, int $companyId, ?string $fonction): array
    {
        $rendu = $this->ajout->ajouter($ws, array_filter([
            'company_id' => $companyId,
            // Un export peut ne porter que le prénom : la fiche exige un nom, il y va, une seule fois.
            'first_name' => $r->nom === null ? null : $r->prenom,
            'last_name' => $r->nom ?? $r->prenom,
            'fonction' => $fonction,
            'linkedin_url' => is_string($r->profil) ? ProfilRelation::lien($r->profil) : null,
            'provenance' => 'linkedin',
            'doublon' => $fusionnerAvec === null ? null : 'fusionner',
            'fusionner_avec' => $fusionnerAvec,
        ], static fn (mixed $v): bool => $v !== null), $uid);
        $etat = (string) $rendu['etat'];
        if (! in_array($etat, ['cree', 'fusionne'], true)) {
            return ['etat' => $etat === 'adresse_fermee' ? 'opposition' : $etat];
        }
        $contactId = (int) ($rendu['fiche']['id'] ?? 0);
        if ($contactId === 0) {
            throw new RuntimeException('Fiche écrite introuvable.');
        }
        DB::table('relations_linkedin')->where('id', $r->id)->update([
            'etat' => 'rattachee', 'contact_id' => $contactId, 'prenom' => null, 'nom' => null, 'updated_at' => now(),
        ]);
        $this->journal($r->etat === 'a_trancher' ? 'relations_linkedin.meme_personne' : 'relations_linkedin.rattachee', $ws, $uid, (int) $r->id, ['contact_id' => $contactId]);

        return ['etat' => 'rattachee', 'contact_id' => $contactId, 'company_id' => (int) ($rendu['fiche']['company_id'] ?? $companyId)];
    }

    /** @param  array<string, mixed>  $plus */
    private function journal(string $action, string $ws, string $uid, int $id, array $plus = []): void
    {
        // Un journal qui échoue annule la transaction sans le dire : le geste échoue alors franchement.
        if (! AuditLogger::log($action, $plus + ['workspace_id' => $ws, 'resource_type' => 'relations_linkedin', 'resource_id' => $id, 'par' => $uid])) {
            throw new RuntimeException('Geste annulé : journal impossible à écrire.');
        }
    }
}
