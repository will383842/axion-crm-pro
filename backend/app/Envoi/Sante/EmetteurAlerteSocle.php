<?php

namespace App\Envoi\Sante;

use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Alerte transactionnelle par le Socle (cloche + e-mail de l'application). JAMAIS par une boîte de prospection :
 * si l'expéditeur de l'application est une boîte ou un domaine d'envoi, le COURRIEL est refusé ; la cloche, qui n'a pas
 * d'expéditeur, sonne quand même et la trace critique reste. La cloche sonne une fois par constat ouvert, pas à chaque passage.
 */
final class EmetteurAlerteSocle implements EmetteurAlerteSante
{
    public function __construct(private readonly Alerte $alerte, private readonly DepotSante $depot = new DepotSanteDb) {}

    public function alerter(string $workspaceId, string $source, Constat $constat): bool
    {
        try {
            $ouvertLe = $this->ouvertLe($workspaceId, $source, $constat->code);
            $refus = self::motifDeRefus();
            if ($refus !== null) {
                // L'alerte n'est pas perdue : tout son contenu reste dans le journal, et la cloche sonne.
                Log::critical('[ENVOI] alerte de santé NON ENVOYÉE par courriel : ' . $refus, [
                    'workspace_id' => $workspaceId, 'source' => $source, 'code' => $constat->code, 'gravite' => $constat->gravite, 'detail' => $constat->detail,
                ]);
            }
            $message = [
                // L'ESPACE est dans le titre : le regroupement du Socle (titre + produit + gravité) ne doit pas
                // absorber, dans sa fenêtre de 15 min, l'alerte d'un espace pour celle d'un autre.
                'Santé des envois : ' . $constat->code . ' (espace ' . $workspaceId . ', ' . $source . ', ' . $constat->gravite . ($constat->palier === 2 ? ', palier 2' : '') . ')',
                $constat->detail . ($constat->gravite === Constat::CRITIQUE ? "\nLa ressource est mise en pause ; la levée est une décision humaine (si la pause est levée alors que le défaut persiste, la supervision la repose)." : ''),
                'envoi',
                $constat->gravite,
                '/envoi/sante',
                ['workspace_id' => $workspaceId, 'source' => $source, 'code' => $constat->code],
                $ouvertLe,
            ];
            if ($refus !== null) {
                $this->alerte->sonner(...$message);

                return false; // jamais acquittée sans courriel : retentée au passage suivant
            }

            return $this->alerte->envoyerJusquAuCourriel(...$message);
        } catch (\Throwable $e) {
            Log::error('[ENVOI] alerte de santé en échec.', ['exception' => $e::class]);

            return false;
        }
    }

    /** Ouverture du constat en cours : borne de « la cloche a déjà sonné ». Null si aucun constat, ou lecture en panne (la trace critique doit partir). */
    private function ouvertLe(string $ws, string $source, string $code): ?DateTimeImmutable
    {
        try {
            $depuis = $this->depot->constatsOuverts($ws, $source)[$code]['depuis'] ?? null;

            return $depuis === null ? null : new DateTimeImmutable($depuis);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Motif de refus, ou null si l'expéditeur est sûr. Dans le doute (lecture en panne), on refuse. */
    private static function motifDeRefus(): ?string
    {
        try {
            return self::expediteurEstDeProspection((string) config('mail.from.address', ''))
                ? 'l’expéditeur de l’application est illisible, ou est une boîte ou un domaine de prospection.'
                : null;
        } catch (\Throwable $e) {
            return 'impossible de vérifier que l’expéditeur de l’application n’est pas de prospection (' . $e::class . ').';
        }
    }

    /**
     * Lu espace par espace : `envoi_boites` et `envoi_domaines` sont sous RLS forcée, une lecture sans espace ne rend aucune
     * ligne sous `axion_app`. Espaces à la corbeille compris : leurs domaines restent des domaines de prospection.
     *
     * @throws \RuntimeException aucun espace lisible : rien ne permet de conclure
     */
    public static function expediteurEstDeProspection(string $adresse): bool
    {
        $adresse = mb_strtolower(trim($adresse));
        $domaine = substr(strrchr($adresse, '@') ?: '', 1);
        if ($adresse === '' || $domaine === '') {
            return true; // expéditeur illisible : fail-closed
        }
        $organisation = self::domaineOrganisationnel($domaine);
        $espaces = DB::table('workspaces')->orderBy('id')->pluck('id');
        if ($espaces->isEmpty()) {
            throw new \RuntimeException('aucun espace lisible');
        }
        foreach ($espaces as $espace) {
            $ws = (string) $espace;
            $trouve = WorkspaceContext::run($ws, static fn (): bool => DB::table('envoi_boites')->where('workspace_id', $ws)->whereRaw('lower(adresse) = ?', [$adresse])->exists()
                // Même domaine, sous-domaine, ou même domaine ORGANISATIONNEL (même politique DMARC, même réputation).
                || DB::table('envoi_domaines')->where('workspace_id', $ws)->pluck('nom')
                    ->contains(static fn ($nom): bool => self::domaineOrganisationnel((string) $nom) === $organisation));
            if ($trouve) {
                return true;
            }
        }

        return false;
    }

    /** Domaine organisationnel approché : 2 derniers libellés, 3 si le second est un suffixe public courant (co.uk, com.fr…). */
    public static function domaineOrganisationnel(string $domaine): string
    {
        $parties = array_values(array_filter(explode('.', trim(mb_strtolower($domaine), '.')), static fn (string $p): bool => $p !== ''));
        $n = count($parties);
        if ($n <= 2) {
            return implode('.', $parties);
        }
        $garde = (strlen($parties[$n - 1]) === 2 && in_array($parties[$n - 2], ['co', 'com', 'org', 'net', 'gov', 'gouv', 'ac', 'asso', 'edu'], true)) ? 3 : 2;

        return implode('.', array_slice($parties, -$garde));
    }
}
