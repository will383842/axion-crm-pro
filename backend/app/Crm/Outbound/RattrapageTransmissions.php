<?php

namespace App\Crm\Outbound;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Fiche\CanauxContact;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * MC-08 — ce que la file a manqué : les gestes faits AU CRM depuis une date qui touchent une transmission. Appelé par `crm:outbound-rattraper`.
 *
 * On part des transmissions pour trouver les gestes, puis chaque geste est REJOUÉ comme sur le moment : même point de départ (l'adresse, la fiche,
 * le journaliste, le prospect, le numéro), même recherche, même portée. Partir de la transmission donnerait un nom à qui n'en avait pas donné, et
 * enverrait l'effacement d'une personne à une autre de la même adresse.
 *
 * Traces lues : `opt_out` d'une source née au CRM, demande RGPD traitée en console, registre d'adresses et de numéros, marque « ne pas appeler »
 * d'une fiche, refus posé sur un prospect. Une trace qui peut venir du site n'est jamais reprise : pour les sources anciennes et la marque
 * (l'effacement demandé par le site la pose aussi), la moindre demande du site pour cette personne suffit à l'écarter.
 *
 * Limites : une ligne vidée avant que le site n'ait été prévenu, seule de son carnet, ne dit plus de qui il s'agit ; un effacement de presse est
 * repris comme une opposition ; un journaliste sans adresse ni fiche contact n'est pas retrouvé (la base marque « opposé » tous les journalistes de
 * son numéro : on ne sait plus lequel l'a demandé).
 *
 * @phpstan-type Demandes array{console: array<string, true>, site: array<string, true>, traitees: array<string, array<string, string>>}
 * @phpstan-type Geste array{type: 'consent_optout'|'erasure', le: CarbonImmutable, personne: PersonneDuRefus, numeros: list<string>, espace: ?string}
 */
final class RattrapageTransmissions
{
    /** @var array<string, true> traces déjà lues */
    private array $lues = [];

    private int $douteuses = 0;

    /**
     * @param  Demandes  $demandes
     * @param  list<string>  $sourcesAProuver
     * @return array{a_rattraper: int, rattrapes: int, exclues_origine_douteuse: int, erreurs: int}
     */
    public function executer(CarbonImmutable $depuis, array $demandes, array $sourcesAProuver, bool $appliquer, bool $inclureAbandonnes, int $limite): array
    {
        $bilan = ['a_rattraper' => 0, 'rattrapes' => 0, 'exclues_origine_douteuse' => 0, 'erreurs' => 0];
        $gestes = $vues = [];
        $essayer = static function (\Closure $travail) use (&$bilan): void {
            try {
                $travail();
            } catch (Throwable $e) {
                $bilan['erreurs']++;
                report(OppositionSortante::exceptionSansFuite($e, 'transmission'));
            }
        };
        foreach (EffacementCoordonneesFiches::espaces() as $ws) {
            foreach ((new TransmissionsDeLaPersonne)->toutes($ws) as ['personne' => $p, 'numeros' => $numeros]) {
                $essayer(function () use ($p, $numeros, $depuis, $demandes, $sourcesAProuver, &$gestes): void {
                    (new TransmissionsDeLaPersonne)->chercher($p, $numeros); // tout ce qu'on sait d'elle
                    array_push($gestes, ...$this->partout($p->empreintes(), $p, $depuis, $demandes, $sourcesAProuver));
                });
                $essayer(function () use ($ws, $p, $depuis, $demandes, &$gestes): void {
                    array_push($gestes, ...$this->refusDAppel($ws, $p, $depuis, $demandes));
                });
            }
            foreach ([
                fn (): array => $this->partout((new TransmissionsDeLaPersonne)->empreintesDesVidees($ws), null, $depuis, $demandes, $sourcesAProuver),
                fn (): array => $this->prospects($ws, $depuis),
                fn (): array => $this->numeros($ws, $depuis),
            ] as $lire) {
                $essayer(function () use ($lire, &$gestes): void {
                    array_push($gestes, ...$lire());
                });
            }
        }
        usort($gestes, static fn (array $a, array $b): int => [$a['type'] !== 'erasure', $a['espace'] !== null] <=> [$b['type'] !== 'erasure', $b['espace'] !== null]); // un effacement vaut opposition : il passe d'abord
        foreach ($gestes as $g) {
            $essayer(function () use ($g, $appliquer, $inclureAbandonnes, $limite, &$bilan, &$vues): void {
                $toutes = (new TransmissionsDeLaPersonne)->chercher($g['personne'], $g['numeros'], $g['espace']);
                $apres = array_flip($g['type'] === 'erasure' ? self::recuesApres(array_keys($toutes), $g['le']) : []);
                foreach (array_intersect_key($toutes, $apres) as $ref => $traces) {
                    $toutes[$ref] = ['doute' => true] + $traces; // reçue après l'effacement : il ne pouvait pas la viser
                }
                $transmissions = [];
                foreach ($toutes as $ref => $traces) {
                    $type = TransmissionsSortantes::typePour($traces, $g['type']);
                    if (! isset($vues['erasure' . $ref]) && ! isset($vues[$type . $ref]) && TransmissionsSortantes::aEmettre($ref, $type, $inclureAbandonnes, false) && count($transmissions) < $limite - $bilan['a_rattraper']) {
                        $transmissions[$ref] = $traces;
                        $vues[$type . $ref] = true;
                    }
                }
                TransmissionsSortantes::direLeDoute($toutes, $g['type'], 'rattrapage');
                $bilan['a_rattraper'] += count($transmissions);
                if ($appliquer && $transmissions !== []) {
                    $bilan['rattrapes'] += (new TransmissionsSortantes)->mettreEnFile($transmissions, $g['type'], 'rattrapage', 'rattrapage', $g['le'], $inclureAbandonnes);
                }
            });
        }

        return ['exclues_origine_douteuse' => $this->douteuses] + $bilan;
    }

    /**
     * Celles dont la PREMIÈRE réception, tous espaces réunis, est postérieure au geste. À la seconde : reçue dans la même, elle garde son effacement. Sans ligne dans la file, on ne sait pas : non rendue.
     *
     * @param  list<string>  $refs
     * @return list<string>
     */
    private static function recuesApres(array $refs, CarbonImmutable $le): array
    {
        $apres = $avant = [];
        foreach ($refs === [] ? [] : EffacementCoordonneesFiches::espaces() as $ws) {
            foreach (WorkspaceContext::run($ws, static fn (): array => DB::table('reseau_enrichissements')->where('workspace_id', $ws)->whereIn('subject_ref', $refs)
                ->groupBy('subject_ref')->selectRaw('subject_ref, min(recu_le) >= ? AS apres', [$le->addSecond()->toIso8601String()])->get()->all()) as $l) {
                $l->apres ? $apres[$l->subject_ref] = true : $avant[$l->subject_ref] = true;
            }
        }

        return array_keys(array_diff_key($apres, $avant));
    }

    /** Une trace n'est jugée qu'une fois. */
    private function neuve(string $cle): bool
    {
        $neuve = ! isset($this->lues[$cle]);
        $this->lues[$cle] = true;

        return $neuve;
    }

    /**
     * Les gestes qui valent partout, faits à l'une de ces adresses : un par adresse, et un de plus si la console presse l'a aussi opposée.
     *
     * @param  list<string>  $empreintes
     * @param  ?PersonneDuRefus  $connue  de qui viennent ces adresses : elle peut les savoir en clair
     * @param  Demandes  $demandes
     * @param  list<string>  $sourcesAProuver
     * @return list<Geste>
     */
    private function partout(array $empreintes, ?PersonneDuRefus $connue, CarbonImmutable $depuis, array $demandes, array $sourcesAProuver): array
    {
        $empreintes = array_values(array_filter($empreintes, fn (string $e): bool => $this->neuve('adresse' . $e)));
        if ($empreintes === []) {
            return [];
        }
        $sures = $douteuses = $clair = [];
        foreach (DB::table('opt_out')->where('scope', 'business')->whereIn('email_hash', $empreintes)->get(['email_hash', 'source', 'created_at']) as $l) {
            if (! OppositionSortante::sourceEstCrm((string) $l->source)) {
                continue;
            }
            $prouvee = ! in_array($l->source, $sourcesAProuver, true) || (isset($demandes['console'][$l->email_hash]) && ! isset($demandes['site'][$l->email_hash]));
            $trace = [$l->source === 'gdpr_erasure' ? 'erasure' : 'consent_optout', (string) $l->created_at];
            $genre = $l->source === LienJournalisteContact::SOURCE_OPPOSITION ? 'presse' : 'adresse';
            $clair[$l->email_hash] = ($clair[$l->email_hash] ?? false) || $l->source !== 'desinscription_lien'; // le lien ne connaît que l'empreinte
            $prouvee ? $sures[$l->email_hash][$genre][] = $trace : $douteuses[$l->email_hash][$genre][] = $trace;
        }
        foreach (array_intersect_key($demandes['traitees'], array_flip($empreintes)) as $e => $parSource) {
            foreach ($parSource as $source => $le) {
                $sures[$e]['adresse'][] = [$source === 'gdpr_erasure' ? 'erasure' : 'consent_optout', $le];
            }
            $clair[$e] = true;
        }
        // `deleted_at` nommé : un espace à la corbeille garde son registre.
        foreach (DB::table('workspaces')->get(['id', 'deleted_at']) as $espace) {
            foreach (WorkspaceContext::run((string) $espace->id, static fn (): array => DB::table('envoi_oppositions_registre')->where('workspace_id', (string) $espace->id)
                ->where('portee', 'adresse')->whereIn('empreinte', $empreintes)->get(['empreinte', 'cree_le'])->all()) as $l) {
                $sures[$l->empreinte]['adresse'][] = ['consent_optout', (string) $l->cree_le];
                $clair[$l->empreinte] = true;
            }
        }
        $gestes = [];
        foreach ($empreintes as $e) {
            foreach (['adresse', 'presse'] as $genre) {
                $trace = self::retenir($sures[$e][$genre] ?? [], $douteuses[$e][$genre] ?? [], $depuis);
                if ($trace === null) {
                    continue;
                }
                if ($trace['douteuse']) {
                    $this->douteuses++;

                    continue;
                }
                $adresse = ($clair[$e] ?? false) ? $connue?->adresse($e) : null;
                $journaliste = $genre === 'presse' ? self::journaliste($e) : null;
                $gestes[] = ['type' => $trace['type'], 'le' => $trace['le'], 'espace' => null, 'numeros' => $journaliste[1] ?? [],
                    'personne' => $journaliste[0] ?? ($adresse === null ? PersonneDuRefus::parEmpreinte($e) : PersonneDuRefus::parAdresse($adresse))];
            }
        }

        return $gestes;
    }

    /**
     * Le journaliste opposé à cette adresse, la sienne ou celle de son contact. La base marque « opposés » tous ceux d'une même adresse : s'ils sont
     * plusieurs, seul compte celui que la console a effacé, ou dont elle a daté le contact ; sinon on ne sait pas lequel.
     *
     * @return ?array{PersonneDuRefus, list<string>}
     */
    private static function journaliste(string $empreinte): ?array
    {
        $lignes = $personnes = [];
        foreach (EffacementCoordonneesFiches::espaces() as $ws) {
            WorkspaceContext::run($ws, static function () use ($ws, $empreinte, &$lignes, &$personnes): void {
                foreach (DB::select("SELECT j.id, j.phone, j.deleted_at IS NOT NULL OR c.metadata ->> 'opposition_presse_le' IS NOT NULL AS marque FROM journalists j LEFT JOIN contacts c ON c.id = j.contact_id
                    WHERE j.workspace_id = ? AND j.opt_out AND (empreinte_adresse_sql(j.email::text) = ? OR empreinte_adresse_sql(c.email::text) = ?) ORDER BY j.id", [$ws, $empreinte, $empreinte]) as $l) {
                    $lignes[] = $l;
                    $personnes[(int) $l->id] = PersonneDuRefus::journaliste((int) $l->id);
                }
            });
        }
        $marques = array_values(array_filter($lignes, static fn (\stdClass $l): bool => (bool) $l->marque));
        foreach ([$lignes, $marques] as $lot) {
            if ($lot !== [] && count(array_unique(array_map(static fn (\stdClass $l): string => implode('|', $personnes[(int) $l->id]->noms()), $lot))) === 1) {
                return [$personnes[(int) $lot[0]->id], PersonneDuRefus::numerosDe((string) $lot[0]->phone)];
            }
        }

        return null;
    }

    /**
     * La marque « ne pas appeler » de ses fiches : elle ne vaut que dans cet espace, et rejoue le refus de la fiche marquée.
     *
     * La marque suit la clé, donc aussi la fiche d'une AUTRE personne à la même adresse, et le lien d'une ligne de lettre ou de presse, même à un autre
     * nom ; une transmission rattachée par erreur a aussi pu prêter à la fiche l'adresse d'une autre. Quand rien de cela n'est exclu, n'est retenue que
     * la fiche dont le geste lui-même a inscrit le numéro au registre ; si deux noms marqués portent ce numéro, aucune : c'est compté « origine
     * douteuse ».
     *
     * @param  Demandes  $demandes
     * @return list<Geste>
     */
    private function refusDAppel(string $ws, PersonneDuRefus $p, CarbonImmutable $depuis, array $demandes): array
    {
        $nom = PersonneDuRefus::nomSql("concat_ws(' ', first_name, last_name)");
        $marquees = WorkspaceContext::run($ws, static fn (): array => DB::select('SELECT id, phone, ' . PersonneDuRefus::nomSql("concat_ws(' ', first_name, last_name)") . " AS nom, metadata ->> 'telephone_ecarte_le' AS le, EXISTS (SELECT 1 FROM contacts a WHERE a.workspace_id = c.workspace_id AND a.person_key = c.person_key
                AND a.metadata ->> 'telephone_ecarte_le' IS NOT NULL AND " . PersonneDuRefus::nomSql("concat_ws(' ', a.first_name, a.last_name)") . ' <> ' . PersonneDuRefus::nomSql("concat_ws(' ', c.first_name, c.last_name)") . ") AS partagee,
                (SELECT jsonb_agg(l.nom) FROM (SELECT {$nom} AS nom FROM personnes WHERE contact_id = c.id UNION ALL SELECT {$nom} FROM journalists WHERE contact_id = c.id AND (deleted_at IS NULL OR deleted_at IS NOT NULL)) l) AS relies
            FROM contacts c WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND metadata ->> 'telephone_ecarte_le' IS NOT NULL ORDER BY id", [$ws, '{' . implode(',', $p->ids()) . '}']));
        $contestees = (new TransmissionsDeLaPersonne)->contestees($ws, array_values(array_map(static fn (\stdClass $f): int => (int) $f->id, $marquees)));
        foreach ($marquees as $f) {
            $f->partagee = $f->partagee || in_array((int) $f->id, $contestees, true) || array_filter((array) json_decode((string) $f->relies, true), static fn (?string $n): bool => PersonneDuRefus::nomsDifferents((string) $n, (string) $f->nom)) !== [];
        }
        $enJeu = in_array(true, array_column($marquees, 'partagee'), true);
        $empreintes = $marquees === [] ? [] : $p->empreintes();
        // L'effacement ou l'opposition venus du site posent aussi la marque.
        $duSite = array_intersect_key($demandes['site'], array_flip($empreintes)) !== []
            || ($empreintes !== [] && DB::table('opt_out')->where('scope', 'business')->whereIn('email_hash', $empreintes)->pluck('source')->contains(static fn (?string $s): bool => ! OppositionSortante::sourceEstCrm($s)));
        $gestes = [];
        foreach ($marquees as $f) {
            $refusee = self::numeroSeulDispute($ws, $f) ? null : ($enJeu ? self::refusee($ws, $f) : true);
            if (! $this->neuve('fiche' . $f->id) || $refusee === false) {
                continue;
            }
            $trace = ['consent_optout', $f->le . ' 23:59:59 Europe/Paris']; // au jour près, heure de Paris
            $trace = self::retenir($duSite || $refusee === null ? [] : [$trace], [$trace], $depuis);
            if ($trace !== null && ! $trace['douteuse']) {
                $gestes[] = ['type' => 'consent_optout', 'le' => $trace['le'], 'personne' => PersonneDuRefus::parFiche((int) $f->id), 'numeros' => [], 'espace' => $ws];
            }
            $this->douteuses += $trace !== null && $trace['douteuse'] ? 1 : 0;
        }

        return $gestes;
    }

    /**
     * La marque ne vient-elle que d'une opposition par numéro seul, alors que la file donne ce numéro à un autre nom ? Aucun avis nominatif ne part, comme
     * sur le moment ({@see TransmissionsDeLaPersonne::seuleEnFiche()}).
     */
    private static function numeroSeulDispute(string $ws, \stdClass $f): bool
    {
        $numeros = NumerosDuChamp::lire((string) $f->phone);
        try {
            $empreintes = array_map(EmpreinteTelephone::de(...), $numeros);
        } catch (RuntimeException) { // sans clé, aucun numéro n'est au registre
            return false;
        }
        $motifs = $empreintes === [] ? [] : WorkspaceContext::run($ws, static fn (): array => DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')
            ->where('auteur', '<>', 'refus_personne')->whereIn('empreinte', $empreintes)->pluck('motif')->all());

        return $motifs !== [] && ! in_array(CanauxContact::MOTIF, $motifs, true) && (new TransmissionsDeLaPersonne)->autreNomAuNumero($ws, $numeros, (string) $f->nom);
    }

    /**
     * Le geste a-t-il visé cette fiche, ou la marque lui est-elle venue par une clé partagée ? Null : une fiche marquée d'un autre nom porte le même
     * numéro, rien ne dit laquelle a refusé.
     */
    private static function refusee(string $ws, \stdClass $f): ?bool
    {
        try {
            $empreintes = array_map(EmpreinteTelephone::de(...), NumerosDuChamp::lire((string) $f->phone));
        } catch (RuntimeException) { // sans clé, aucun numéro n'est au registre
            $empreintes = [];
        }
        if ($empreintes === []) {
            return $f->partagee ? null : true;
        }

        return WorkspaceContext::run($ws, static function () use ($ws, $f, $empreintes): ?bool {
            if (! DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')->where('auteur', '<>', 'refus_personne')->whereIn('empreinte', $empreintes)->exists()) {
                return false;
            }
            $porteurs = array_map(static fn (\stdClass $m): int => (int) $m->id, array_merge([], ...array_values(EcartTelephone::porteurs($ws, NumerosDuChamp::lire((string) $f->phone)))));
            $marquees = PersonneDuRefus::lire($ws, "id = ANY(?::bigint[]) AND metadata ->> 'telephone_ecarte_le' IS NOT NULL", ['{' . implode(',', $porteurs) . '}']);

            return array_filter($marquees, static fn (\stdClass $m): bool => $m->nom !== $f->nom) === [] ? true : null;
        });
    }

    /**
     * Refus posés à la main sur un prospect.
     *
     * @return list<Geste>
     */
    private function prospects(string $ws, CarbonImmutable $depuis): array
    {
        return WorkspaceContext::run($ws, static fn (): array => array_values(array_map(static function (\stdClass $l) use ($ws): array {
            $personne = OppositionParCanal::personne($ws, (string) $l->commercial_id);

            return ['type' => 'consent_optout', 'le' => CarbonImmutable::parse((string) $l->le), 'personne' => PersonneDuRefus::prospect($ws, $personne['fiches'], $personne['emails']), 'numeros' => $personne['numeros'], 'espace' => $ws];
        }, DB::select("SELECT commercial_id, max(cree_le) AS le FROM commerciaux_collectes_oppositions_canaux WHERE workspace_id = ? AND source = 'fiche' GROUP BY commercial_id HAVING max(cree_le) >= ? ORDER BY 1", [$ws, $depuis]))));
    }

    /**
     * Oppositions par numéro seul. Le registre porte aussi les numéros d'une personne qui a refusé autrement : ils ont leur propre motif.
     *
     * @return list<Geste>
     */
    private function numeros(string $ws, CarbonImmutable $depuis): array
    {
        $gestes = [];
        foreach (WorkspaceContext::run($ws, static fn (): array => DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')->where('motif', '<>', CanauxContact::MOTIF)
            ->where('cree_le', '>=', $depuis)->orderBy('id')->get(['valeur_chiffree', 'cree_le'])->all()) as $l) {
            try {
                $numero = Crypt::decryptString((string) $l->valeur_chiffree);
            } catch (DecryptException) { // chiffré avec une ancienne clé : compté, les autres passent
                $this->douteuses++;

                continue;
            }
            $personne = (new TransmissionsDeLaPersonne)->seuleAuNumero($ws, $numero);
            if ($personne !== null) {
                $gestes[] = ['type' => 'consent_optout', 'le' => CarbonImmutable::parse((string) $l->cree_le), 'personne' => $personne, 'numeros' => [$numero], 'espace' => $ws];
            }
        }

        return $gestes;
    }

    /**
     * @param  list<array{string, string}>  $sures  [type, date]
     * @param  list<array{string, string}>  $douteuses
     * @return ?array{type: 'consent_optout'|'erasure', le: CarbonImmutable, douteuse: bool} le plus récent depuis la date ; un effacement l'emporte
     */
    private static function retenir(array $sures, array $douteuses, CarbonImmutable $depuis): ?array
    {
        $recentes = static fn (array $traces): array => array_values(array_filter($traces, static fn (array $t): bool => CarbonImmutable::parse($t[1])->gte($depuis)));
        [$sures, $douteuses] = [$recentes($sures), $recentes($douteuses)];
        if ($sures === []) {
            return $douteuses === [] ? null : ['type' => 'consent_optout', 'le' => CarbonImmutable::parse($douteuses[0][1]), 'douteuse' => true];
        }
        $effacements = array_values(array_filter($sures, static fn (array $t): bool => $t[0] === 'erasure'));
        $retenues = $effacements !== [] ? $effacements : $sures;

        return ['type' => $effacements !== [] ? 'erasure' : 'consent_optout', 'le' => min(CarbonImmutable::now(), max(array_map(static fn (array $t): CarbonImmutable => CarbonImmutable::parse($t[1]), $retenues))), 'douteuse' => false];
    }
}
