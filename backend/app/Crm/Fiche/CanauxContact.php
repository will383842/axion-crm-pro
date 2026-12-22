<?php

namespace App\Crm\Fiche;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Opposition\StatutOpposition;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Lot 3 F5 — coordonnées d'une personne et opposition par canal, agrégées sur tous ses contacts (même `person_key`).
 *
 * Une ligne par canal (`email`, `appel`, `sms`, `lettre`, `reseau`). Granularité réelle : `appel` et `sms` partagent le registre
 * téléphone. Une erreur de lecture rend `inconnu` (traité comme opposé). Le geste « mettre à l'écart » n'inscrit qu'au registre :
 * rien n'est supprimé, aucune levée n'existe. Valeurs masquées À LA SOURCE sans `contacts.view_pii`.
 */
final class CanauxContact
{
    public const CANAUX = ['email', 'appel', 'sms', 'lettre', 'reseau'];

    public const CIBLES = ['email', 'telephone'];

    public const MOTIF = 'mise_a_l_ecart_fiche';

    public function __construct(private readonly StatutOpposition $statut, private readonly OppositionParCanal $parCanal, private readonly RegistreOppositionManuel $registre) {}

    /** @return array{canaux: list<array<string, mixed>>, generique: array{valeur: ?string, dernier_recours: true}|null} */
    public function lire(string $ws, string $personKey): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $personKey): array {
            [$emails, $tels, $generique] = $this->coordonnees($ws, $personKey);
            try {
                $etats = DB::transaction(fn (): array => $this->etats($ws, $personKey, $emails, $tels));
            } catch (Throwable) {
                $etats = array_fill_keys(self::CANAUX, ['inconnu', []]); // échec fermé
            }
            $masquer = MasquageCoordonnees::requis();
            $valeurs = [
                'email' => $emails[0] ?? null,
                'appel' => $tels[0] ?? null,
                'sms' => $tels[0] ?? null,
                'lettre' => $emails[0] ?? null,
                'reseau' => $emails[0] ?? null,
            ];
            $ecartable = ['email' => $emails === [] ? null : 'email', 'appel' => $tels === [] ? null : 'telephone', 'sms' => $tels === [] ? null : 'telephone'];
            $canaux = [];
            foreach (self::CANAUX as $c) {
                $v = $valeurs[$c];
                $canaux[] = [
                    'canal' => $c,
                    'valeur' => $v === null ? null : ($masquer ? ($c === 'appel' || $c === 'sms' ? MasquageCoordonnees::telephone($v) : MasquageCoordonnees::email($v)) : $v),
                    'etat' => $etats[$c][0],
                    'motifs' => $etats[$c][1],
                    'ecartable' => $ecartable[$c] ?? null,
                ];
            }
            $g = $generique === null ? null : ['valeur' => $masquer ? MasquageCoordonnees::email($generique) : $generique, 'dernier_recours' => true];

            return ['canaux' => $canaux, 'generique' => $g];
        });
    }

    /**
     * Inscrit au registre (jamais de levée). Rend false si tout était déjà opposé (→ 409).
     *
     * @throws InvalidArgumentException cible inconnue (→ 422) ou aucune coordonnée
     */
    public function ecarter(string $ws, string $personKey, string $cible, string $auteur): bool
    {
        if (! in_array($cible, self::CIBLES, true)) {
            throw new InvalidArgumentException('Seuls l’e-mail et le téléphone (appel et SMS ensemble) peuvent être mis à l’écart.');
        }

        return WorkspaceContext::run($ws, function () use ($ws, $personKey, $cible, $auteur): bool {
            [$emails, $tels] = $this->coordonnees($ws, $personKey);
            $valeurs = $cible === 'email' ? $emails : $tels;
            if ($valeurs === []) {
                throw new InvalidArgumentException('Aucune coordonnée à mettre à l’écart.');
            }
            $cree = false;
            foreach ($valeurs as $v) {
                if ($cible === 'email') {
                    $cree = $this->registre->inscrire($ws, 'adresse', $v, self::MOTIF, $auteur)['creee'] || $cree;
                } else {
                    $avant = DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')
                        ->where('empreinte', OppositionParCanal::empreinteTelephone(OppositionParCanal::normaliserTelephone($v)))->exists();
                    $this->parCanal->inscrireTelephone($ws, $v, self::MOTIF, $auteur);
                    $cree = ! $avant || $cree;
                }
            }

            return $cree;
        });
    }

    /** @return array{0: list<string>, 1: list<string>, 2: ?string} adresses, téléphones, adresse générique */
    private function coordonnees(string $ws, string $personKey): array
    {
        $lignes = DB::table('contacts')->where('workspace_id', $ws)->where('person_key', $personKey)->orderBy('id')->get(['email', 'phone', 'company_id']);
        $emails = $tels = [];
        foreach ($lignes as $l) {
            if (is_string($l->email) && trim($l->email) !== '') {
                $emails[mb_strtolower(trim($l->email))] = true;
            }
            if (is_string($l->phone) && trim($l->phone) !== '') {
                $tels[trim($l->phone)] = true;
            }
        }
        $generique = $lignes->isEmpty() ? null : DB::table('companies')->where('workspace_id', $ws)->whereIn('id', $lignes->pluck('company_id'))
            ->whereNotNull('email_generic')->value('email_generic');

        return [array_map('strval', array_keys($emails)), array_map('strval', array_keys($tels)), is_string($generique) ? $generique : null];
    }

    /**
     * @param  list<string>  $emails
     * @param  list<string>  $tels
     * @return array<string, array{0: string, 1: list<string>}>
     */
    private function etats(string $ws, string $personKey, array $emails, array $tels): array
    {
        $etat = array_fill_keys(self::CANAUX, ['ouvert', []]);
        $pose = static function (string $canal, string $motif) use (&$etat): void {
            $etat[$canal] = ['oppose', array_values(array_unique(array_merge($etat[$canal][1], [$motif])))];
        };
        if ($emails !== []) {
            $lignes = array_map(static fn (string $e): array => ['email' => $e, 'siren' => null], $emails);
            foreach ($this->statut->pourLignes($ws, $lignes) as $r) {
                foreach ($r['motifs'] as $m) {
                    $pose('email', $m);
                }
            }
            $hashs = array_map(static fn (string $e): string => ListeSuppression::empreinte($e), $emails);
            foreach (['lettre', 'reseau'] as $scope) {
                if (DB::table('opt_out')->where('scope', $scope)->whereIn('email_hash', $hashs)->exists()) {
                    $pose($scope, 'stop');
                }
            }
        }
        if (DB::table('abonnements')->join('personnes', 'personnes.id', '=', 'abonnements.personne_id')->where('abonnements.workspace_id', $ws)
            ->where('personnes.person_key', $personKey)->where('abonnements.canal', 'lettre')->where('abonnements.statut', 'desabonne')->exists()) {
            $pose('lettre', 'stop');
        }
        foreach ($tels as $t) {
            foreach ($this->parCanal->canauxOpposes($ws, null, $t) as $c) {
                $pose($c, 'registre');
            }
        }

        return $etat;
    }
}
