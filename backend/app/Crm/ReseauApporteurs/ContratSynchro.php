<?php

namespace App\Crm\ReseauApporteurs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Le message `reseau-apporteur-synchro` : ses champs, ses règles, sa réponse. Les clés sont FERMÉES : toute autre est refusée.
 *
 * Les champs ajoutés le 28/12/2026 sont encore en cours d'accord avec l'équipe du site : leurs noms ne sont écrits QUE dans {@see self::CHAMPS}.
 */
final class ContratSynchro
{
    /** Nom au CRM => nom dans le message (ou, pour le dernier, dans la réponse). */
    public const CHAMPS = [
        'etape' => 'etape',
        'etape_le' => 'etape_le',
        'remplace_ref' => 'remplace_ref',
        'prenom' => 'prenom',
        'nom' => 'nom',
        'empreintes' => 'empreintes',
        'pris_en_compte' => 'pris_en_compte',
    ];

    private const ANCIENS = ['reference_externe', 'type', 'statut', 'contrat_signe_le', 'contrat_fin_le', 'emis_le'];

    private const REFERENCE = 'regex:/^[A-Za-z0-9_:-]{8,128}$/D';

    public const EMPREINTES_MAX = 5;

    /** Seule une référence de candidat se remplace : un apporteur sous contrat garde la sienne. */
    public const PREFIXE_CANDIDAT = 'site:candidat:';

    /**
     * Le message validé, sous les noms du CRM. Le prénom et le nom ne sont pas jugés ici : refusés, ils n'arrêtent pas le message ({@see NomApporteurReseau}).
     * Une clé absente du message est absente ici ; `emis_le` est rendu en UTC.
     *
     * @param  array<mixed>  $recu
     * @return array<string, mixed>|null null : corps refusé
     */
    public static function lire(array $recu): ?array
    {
        $c = self::CHAMPS;
        $nouveaux = array_diff_key($c, ['pris_en_compte' => 1]);
        if (array_diff(array_keys($recu), self::ANCIENS, $nouveaux) !== []) {
            return null;
        }
        $regles = [
            'reference_externe' => ['required', 'string', self::REFERENCE],
            'type' => [($recu['statut'] ?? null) === 'en_attente' ? 'nullable' : 'required', 'in:particulier,societe'],
            'statut' => ['required', 'in:en_attente,actif,suspendu,termine'],
            'contrat_signe_le' => ['nullable', 'date_format:Y-m-d'],
            // La règle « fin après signature » ne vaut que si la signature est donnée (une fin seule est acceptée,
            // comme en base) ; sans cela Laravel comparerait la fin au texte « contrat_signe_le ».
            'contrat_fin_le' => array_merge(['nullable', 'date_format:Y-m-d'], isset($recu['contrat_signe_le']) ? ['after_or_equal:contrat_signe_le'] : []),
            'emis_le' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/'],
            $c['etape'] => ['nullable', 'string', 'in:' . implode(',', Etape::TOUTES)],
            $c['etape_le'] => ['nullable', 'date_format:Y-m-d'],
            $c['remplace_ref'] => ['nullable', 'string', self::REFERENCE, 'different:reference_externe'],
            $c['empreintes'] => ['nullable', 'array', 'list', 'max:' . self::EMPREINTES_MAX],
            $c['empreintes'] . '.*' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
        ];
        if (Validator::make($recu, $regles)->fails()) {
            return null;
        }

        $message = array_intersect_key($recu, array_flip(self::ANCIENS));
        foreach ($nouveaux as $interne => $nom) {
            if (array_key_exists($nom, $recu)) {
                $message[$interne] = $recu[$nom];
            }
        }
        $etape = $message['etape'] ?? null;
        if (! self::datesReelles($message)
            || ($etape === null && isset($message['etape_le']))
            || ($etape !== null && ! Etape::coherente($etape, $message['statut']))) {
            return null;
        }
        try {
            $message['emis_le'] = CarbonImmutable::parse((string) $message['emis_le'])->utc()->format('Y-m-d H:i:s.u') . '+00';
        } catch (Throwable) {
            return null;
        }

        return $message;
    }

    /**
     * Ce que l'idempotence garde pour rejouer la réponse : le résultat, puis les champs pris en compte, jamais leur valeur. Un ancien message garde
     * son ancienne réponse.
     *
     * @param  array<string, mixed>  $message
     * @param  list<string>  $prisEnCompte
     */
    public static function resume(array $message, string $resultat, array $prisEnCompte): string
    {
        return array_intersect_key($message, self::CHAMPS) === [] ? $resultat : $resultat . ':' . implode(',', $prisEnCompte);
    }

    /** @return array<string, mixed> */
    public static function reponse(int $code, ?string $resume): array
    {
        if ($code !== 200) {
            return ['ok' => false];
        }
        [$resultat, $champs] = explode(':', (string) $resume, 2) + [1 => null];

        return ['ok' => true, 'resultat' => $resultat]
            + ($champs === null ? [] : [self::CHAMPS['pris_en_compte'] => $champs === '' ? [] : array_map(static fn (string $c): string => self::CHAMPS[$c], explode(',', $champs))]);
    }

    /** Une date impossible (2026-02-31) est refusée : la date relue au format Y-m-d doit être identique au texte reçu.
     *
     * @param  array<string, mixed>  $message
     */
    private static function datesReelles(array $message): bool
    {
        foreach (['contrat_signe_le', 'contrat_fin_le', 'etape_le'] as $cle) {
            $valeur = $message[$cle] ?? null;
            if ($valeur === null) {
                continue;
            }
            $date = is_string($valeur) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur) : false;
            if ($date === false || $date->format('Y-m-d') !== $valeur) {
                return false;
            }
        }

        return true;
    }
}
