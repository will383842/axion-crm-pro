<?php

namespace App\Envoi\Infrastructure;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Imap\DepotAccesImap;
use App\Envoi\Sante\DepotSante;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * « Mise en route » des envois : sept étapes lues EN BASE pour UN domaine d'un espace. Lecture seule : aucun appel réseau,
 * aucune interrogation DNS, aucun déchiffrement, aucune écriture. De la configuration, seuls des booléens sortent.
 */
final class LectureMiseEnRoute
{
    private const DNS_FRAICHEUR_JOURS = 7;

    private const CHAUFFE_FENETRE_JOURS = 14;

    public function __construct(
        private readonly DepotSante $sante,
        private readonly DepotChauffe $chauffe,
        private readonly DepotAccesImap $acces,
    ) {}

    /** @return ?array<string, mixed> null : `$domaineId` fourni mais inconnu de cet espace */
    public function lire(string $workspaceId, ?string $domaineId): ?array
    {
        $ws = $workspaceId;
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->orderBy('nom')->orderBy('id')
            ->get(['id', 'nom', 'dkim_verifie_le', 'adaptateur'])->all());
        $domaines = array_map(static fn ($d): array => ['id' => (string) $d->id, 'nom' => (string) $d->nom], $lignes);

        $choisi = null;
        if ($domaineId !== null && $domaineId !== '') {
            foreach ($lignes as $d) {
                if ((string) $d->id === $domaineId) {
                    $choisi = $d;
                }
            }
            if ($choisi === null) {
                return null;
            }
        } else {
            $choisi = $lignes[0] ?? null;
        }

        $etapes = $choisi === null
            ? $this->sansDomaine($ws)
            : [
                $this->etape('domaine', 'Domaine', 'pret', $choisi->nom . ' enregistré', null, null),
                $this->dns($ws, $choisi),
                $this->signature($choisi),
                $this->boite($ws, $choisi),
                $this->serveur($ws, $choisi),
                $this->chauffe($ws, $choisi),
                $this->test($ws),
            ];

        $resume = ['prets' => 0, 'a_faire' => 0, 'a_verifier' => 0];
        foreach ($etapes as $e) {
            $resume[['pret' => 'prets', 'a_faire' => 'a_faire', 'a_verifier' => 'a_verifier'][$e['etat']]]++;
        }

        return [
            'domaines' => $domaines,
            'domaine_id' => $choisi === null ? null : (string) $choisi->id,
            'envois_reels_actifs' => (bool) config('envoi.reel_actif'),
            'resume' => $resume,
            'etapes' => $etapes,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function sansDomaine(string $ws): array
    {
        $attente = fn (string $code, string $titre): array => $this->etape($code, $titre, 'a_faire', 'Aucun domaine pour le moment.', 'Ajouter d’abord un domaine.', null);

        return [
            $this->etape('domaine', 'Domaine', 'a_faire', 'Aucun domaine enregistré.', 'Ajouter le domaine d’envoi.', ['libelle' => 'Ajouter un domaine', 'vers' => '/envoi/domaines']),
            $attente('dns', 'Réglages DNS'),
            $attente('signature', 'Signature'),
            $attente('boite', 'Boîte'),
            $attente('serveur', 'Serveur'),
            $attente('chauffe', 'Chauffe'),
            $this->test($ws),
        ];
    }

    /** @return array<string, mixed> */
    private function dns(string $ws, \stdClass $d): array
    {
        $lien = ['libelle' => 'Voir le domaine', 'vers' => '/envoi/domaines/' . $d->id];
        $dernier = null;
        foreach ($this->sante->controlesDns($ws) as $c) {
            if (strtolower((string) $c['domaine']) === strtolower((string) $d->nom)) {
                $dernier = $c; // le dernier relevé l'emporte
            }
        }
        if ($dernier === null) {
            return $this->etape('dns', 'Réglages DNS', 'a_verifier', 'Aucun contrôle DNS enregistré.', 'Lancer le contrôle DNS du domaine.', $lien);
        }
        if (! $dernier['pret']) {
            return $this->etape('dns', 'Réglages DNS', 'a_faire', 'Le dernier contrôle DNS n’est pas concluant.', 'Corriger les enregistrements DNS.', $lien);
        }
        if (CarbonImmutable::parse((string) $dernier['controle_le'])->lessThan(CarbonImmutable::now()->subDays(self::DNS_FRAICHEUR_JOURS))) {
            return $this->etape('dns', 'Réglages DNS', 'a_verifier', 'Le dernier contrôle DNS date de plus de 7 jours.', 'Relancer le contrôle DNS.', $lien);
        }

        return $this->etape('dns', 'Réglages DNS', 'pret', 'Contrôle DNS concluant, de moins de 7 jours.', null, null);
    }

    /** @return array<string, mixed> */
    private function signature(\stdClass $d): array
    {
        if ($d->dkim_verifie_le !== null) {
            return $this->etape('signature', 'Signature', 'pret', 'La signature du domaine est vérifiée.', null, null);
        }

        return $this->etape('signature', 'Signature', 'a_faire', 'La signature du domaine n’est pas vérifiée.', 'Créer la signature du domaine.', ['libelle' => 'Créer la signature', 'vers' => '/envoi/domaines/' . $d->id]);
    }

    /** @return array<string, mixed> */
    private function boite(string $ws, \stdClass $d): array
    {
        $fin = '@' . strtolower((string) $d->nom);
        $boites = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->orderBy('adresse')->get(['id', 'adresse', 'etat'])->all());
        $siennes = array_values(array_filter($boites, static fn ($b): bool => str_ends_with(strtolower((string) $b->adresse), $fin)));
        if ($siennes === []) {
            return $this->etape('boite', 'Boîte', 'a_faire', 'Aucune boîte sur ce domaine.', 'Ajouter une boîte d’envoi.', ['libelle' => 'Voir les boîtes', 'vers' => '/envoi/boites']);
        }
        foreach ($siennes as $b) {
            if ($b->etat === 'active' && $this->acces->decrire($ws, (string) $b->id) !== null) {
                return $this->etape('boite', 'Boîte', 'pret', 'Une boîte active a son accès de relève.', null, null);
            }
        }

        return $this->etape('boite', 'Boîte', 'a_verifier', 'Aucune boîte active n’a d’accès de relève.', 'Vérifier l’accès de relève de la boîte.', ['libelle' => 'Voir les boîtes', 'vers' => '/envoi/boites']);
    }

    /** @return array<string, mixed> */
    private function serveur(string $ws, \stdClass $d): array
    {
        $lien = ['libelle' => 'Saisir le code', 'vers' => '/envoi/serveurs'];
        $adaptateur = (string) $d->adaptateur;
        if ($adaptateur === 'smtp') {
            return $this->etape('serveur', 'Serveur', 'a_verifier', 'Le domaine passe par un serveur SMTP.', 'Vérifier le serveur d’envoi.', $lien);
        }
        if ($adaptateur === 'kumo') {
            $actif = WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->exists());
            // Booléens seulement : jamais la valeur d'une adresse ni d'un secret.
            if ($actif && filled(config('envoi.serveur.urls')) && filled(config('envoi.serveur.secrets'))) {
                return $this->etape('serveur', 'Serveur', 'pret', 'Le serveur d’envoi est branché.', null, null);
            }
        }

        return $this->etape('serveur', 'Serveur', 'a_faire', 'Le domaine n’est pas encore relié à un vrai serveur d’envoi.', 'Brancher le serveur d’envoi', $lien);
    }

    /** @return array<string, mixed> */
    private function chauffe(string $ws, \stdClass $d): array
    {
        $demain = CarbonImmutable::now()->addDay()->startOfDay();
        $depuis = CarbonImmutable::now()->subDays(self::CHAUFFE_FENETRE_JOURS)->format('Y-m-d');
        $jours = array_keys($this->chauffe->volumesParJourDomaine($ws, (string) $d->nom, $demain->toDateTimeImmutable()));
        foreach ($jours as $jour) {
            if ((string) $jour >= $depuis) {
                return $this->etape('chauffe', 'Chauffe', 'pret', 'Des envois existent sur les 14 derniers jours.', null, null);
            }
        }

        return $this->etape('chauffe', 'Chauffe', 'a_verifier', 'Aucun envoi sur les 14 derniers jours.', 'Suivre la chauffe du domaine.', ['libelle' => 'Voir la chauffe', 'vers' => '/envoi/chauffe']);
    }

    /** @return array<string, mixed> */
    private function test(string $ws): array
    {
        // Même règle que ListeFeuVert:303-311 (essaiABlancRecent, privée : non rendue publique dans cette PR).
        $fin = WorkspaceContext::run($ws, fn () => DB::table('envoi_essais_blanc')->where('workspace_id', $ws)->where('reussi', true)->max('fin'));
        $maintenant = CarbonImmutable::now();
        $ok = $fin !== null && CarbonImmutable::parse((string) $fin)->greaterThanOrEqualTo($maintenant->subDays(7)) && CarbonImmutable::parse((string) $fin)->lessThanOrEqualTo($maintenant);
        if ($ok) {
            return $this->etape('test', 'Test', 'pret', 'Un essai à blanc réussi date de moins de 7 jours.', null, null);
        }

        return $this->etape('test', 'Test', 'a_verifier', 'Aucun essai à blanc réussi depuis moins de 7 jours.', 'Préparer un essai à blanc.', ['libelle' => 'Préparer l’essai', 'vers' => '/envoi/sante/feu-vert']);
    }

    /**
     * @param  array{libelle: string, vers: string}|null  $lien
     * @return array{code: string, titre: string, etat: string, detail: string, que_faire: ?string, lien: ?array{libelle: string, vers: string}}
     */
    private function etape(string $code, string $titre, string $etat, string $detail, ?string $queFaire, ?array $lien): array
    {
        return ['code' => $code, 'titre' => $titre, 'etat' => $etat, 'detail' => $detail, 'que_faire' => $queFaire, 'lien' => $lien];
    }
}
