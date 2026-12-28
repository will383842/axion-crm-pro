<?php

namespace App\Envoi\Infrastructure;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * « Mise en route » : sept étapes, lues en base pour UN domaine. LECTURE SEULE : aucun réseau, aucune interrogation DNS, aucun
 * serveur d'envoi, aucun déchiffrement, aucune écriture. La configuration n'est rendue que sous forme de booléens.
 */
final class LectureMiseEnRoute
{
    private const FRAICHEUR_DNS_JOURS = 7;

    private const FENETRE_CHAUFFE_JOURS = 14;

    public function __construct(private readonly DepotSante $sante, private readonly DepotChauffe $chauffe, private readonly DepotAccesServeur $acces) {}

    /** @return ?array<string, mixed> null : `domaineId` fourni mais inconnu de cet espace */
    public function lire(string $workspaceId, ?string $domaineId): ?array
    {
        $ws = $workspaceId;
        $domaines = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->orderBy('nom')
            ->get(['id', 'nom', 'adaptateur', 'dkim_verifie_le'])->all());
        $choisi = null;
        foreach ($domaines as $d) {
            if ($domaineId === null ? $choisi === null : (string) $d->id === $domaineId) {
                $choisi = $d;
            }
        }
        if ($domaineId !== null && $choisi === null) {
            return null;
        }

        $etapes = $this->etapes($ws, $choisi);
        $resume = ['prets' => 0, 'a_faire' => 0, 'a_verifier' => 0];
        foreach ($etapes as $e) {
            $resume[['pret' => 'prets', 'a_faire' => 'a_faire', 'a_verifier' => 'a_verifier'][$e['etat']]]++;
        }

        return [
            'domaines' => array_map(static fn ($d): array => ['id' => (string) $d->id, 'nom' => (string) $d->nom], $domaines),
            'domaine_id' => $choisi === null ? null : (string) $choisi->id,
            'envois_reels_actifs' => (bool) config('envoi.reel_actif'),
            'resume' => $resume,
            'etapes' => $etapes,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function etapes(string $ws, ?\stdClass $d): array
    {
        if ($d === null) {
            $vide = fn (string $code, string $titre): array => $this->etape($code, $titre, 'a_faire', 'Ajoutez d’abord un domaine d’envoi.');
            $e = [$this->etape('domaine', 'Domaine', 'a_faire', 'Aucun domaine d’envoi.', 'Ajouter un domaine', ['Ajouter un domaine', '/envoi/domaines'])];
            foreach ([['dns', 'Réglages DNS'], ['signature', 'Signature'], ['boite', 'Boîte'], ['serveur', 'Serveur'], ['chauffe', 'Chauffe'], ['test', 'Test']] as [$c, $t]) {
                $e[] = $vide($c, $t);
            }

            return $e;
        }

        $nom = (string) $d->nom;
        $fiche = ['Voir le domaine', '/envoi/domaines/' . $d->id];

        return [
            $this->etape('domaine', 'Domaine', 'pret', $nom . ' enregistré'),
            $this->dns($ws, $nom, $fiche),
            $d->dkim_verifie_le !== null
                ? $this->etape('signature', 'Signature', 'pret', 'La signature DKIM est vérifiée.')
                : $this->etape('signature', 'Signature', 'a_faire', 'La signature DKIM n’est pas vérifiée.', 'Créer la signature, puis la vérifier.', ['Créer la signature', '/envoi/domaines/' . $d->id]),
            $this->boite($ws, $nom),
            $this->serveur($ws, (string) $d->adaptateur),
            $this->chauffe($ws, $nom),
            $this->test($ws),
        ];
    }

    /** @param array{0: string, 1: string} $fiche
     * @return array<string, mixed>
     */
    private function dns(string $ws, string $nom, array $fiche): array
    {
        $c = null;
        foreach ($this->sante->controlesDns($ws) as $x) {
            if ((string) $x['domaine'] === $nom) {
                $c = $x; // le dernier relevé l'emporte
            }
        }
        if ($c !== null && ! $c['pret']) {
            return $this->etape('dns', 'Réglages DNS', 'a_faire', 'Le dernier contrôle DNS n’est pas prêt.', 'Corriger les réglages DNS.', $fiche);
        }
        if ($c === null || CarbonImmutable::parse((string) $c['controle_le'])->lessThan(CarbonImmutable::now()->subDays(self::FRAICHEUR_DNS_JOURS))) {
            return $this->etape('dns', 'Réglages DNS', 'a_verifier', 'Aucun contrôle DNS récent.', 'Le contrôle passe tout seul, chaque jour : relire son résultat sur la fiche du domaine.', $fiche);
        }

        return $this->etape('dns', 'Réglages DNS', 'pret', 'Le contrôle DNS est prêt.');
    }

    /** @return array<string, mixed> */
    private function boite(string $ws, string $nom): array
    {
        $boites = WorkspaceContext::run($ws, fn () => DB::select(
            'SELECT b.id, b.etat, (SELECT a.actif FROM envoi_boites_acces_imap a WHERE a.workspace_id = b.workspace_id AND a.boite_id = b.id ORDER BY a.id DESC LIMIT 1) AS acces
             FROM envoi_boites b WHERE b.workspace_id = ? AND lower(b.adresse) LIKE ?',
            [$ws, '%@' . strtolower($nom)],
        ));
        $actives = array_filter($boites, static fn ($b): bool => $b->etat === 'active');
        if ($boites === []) {
            return $this->etape('boite', 'Boîte', 'a_faire', 'Aucune boîte pour ce domaine.', 'Ajouter une boîte.', ['Voir les boîtes', '/envoi/boites']);
        }
        foreach ($actives as $b) {
            if ($b->acces === true) {
                return $this->etape('boite', 'Boîte', 'pret', 'Une boîte active a son accès de lecture.');
            }
        }

        return $this->etape('boite', 'Boîte', 'a_verifier', 'Aucune boîte active avec un accès de lecture.', 'Vérifier les boîtes.', ['Voir les boîtes', '/envoi/boites']);
    }

    /** @return array<string, mixed> */
    private function serveur(string $ws, string $adaptateur): array
    {
        if ($adaptateur === 'smtp') {
            return $this->etape('serveur', 'Serveur', 'a_verifier', 'Ce domaine passe par un serveur SMTP.');
        }
        $source = $adaptateur !== 'kumo' ? null
            : WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->value('source'));
        $acces = $source === null ? DepotAccesServeur::AUCUN : $this->acces->etat($ws, (string) $source)['etat'];
        if ($acces === DepotAccesServeur::ILLISIBLE) {
            return $this->etape('serveur', 'Serveur', 'a_faire', 'L’accès enregistré au serveur ne peut pas être lu : sa clé de chiffrement manque ou a changé.', 'Remettre la clé, ou enregistrer l’accès de nouveau.', ['Voir les réglages', '/envoi/reglages']);
        }
        $saisi = $source !== null
            && ($acces === DepotAccesServeur::ENREGISTRE || (filled(config('envoi.serveur.urls')) && filled(config('envoi.serveur.secrets')))); // booléens seulement, jamais les valeurs
        if ($saisi) {
            return $this->etape('serveur', 'Serveur', 'pret', 'Le serveur d’envoi est branché.');
        }

        return $this->etape('serveur', 'Serveur', 'a_faire', 'Ce domaine passe encore par le faux serveur.', 'Brancher le serveur d’envoi', ['Saisir l’accès', '/envoi/reglages']);
    }

    /** @return array<string, mixed> */
    private function chauffe(string $ws, string $nom): array
    {
        $debut = CarbonImmutable::now()->subDays(self::FENETRE_CHAUFFE_JOURS)->format('Y-m-d');
        $jours = $this->chauffe->volumesParJourDomaine($ws, $nom, CarbonImmutable::now()->addDay()->startOfDay());
        foreach (array_keys($jours) as $jour) {
            if ($jour >= $debut) {
                return $this->etape('chauffe', 'Chauffe', 'pret', 'Des envois ont eu lieu ces 14 derniers jours.');
            }
        }

        return $this->etape('chauffe', 'Chauffe', 'a_verifier', 'Aucun envoi ces 14 derniers jours.', 'Suivre la chauffe.', ['Voir la chauffe', '/envoi/chauffe']);
    }

    /** @return array<string, mixed> */
    private function test(string $ws): array
    {
        // Même règle que ListeFeuVert:303-311 : essai à blanc réussi, terminé depuis moins de 7 jours (et pas dans le futur).
        $fin = WorkspaceContext::run($ws, fn () => DB::table('envoi_essais_blanc')->where('workspace_id', $ws)->where('reussi', true)->max('fin'));
        $maintenant = CarbonImmutable::now();
        $ok = $fin !== null && CarbonImmutable::parse((string) $fin)->greaterThanOrEqualTo($maintenant->subDays(7)) && CarbonImmutable::parse((string) $fin)->lessThanOrEqualTo($maintenant);

        return $ok
            ? $this->etape('test', 'Test', 'pret', 'Un essai à blanc réussi date de moins de 7 jours.')
            : $this->etape('test', 'Test', 'a_verifier', 'Aucun essai à blanc réussi depuis moins de 7 jours. Il se lance sur le serveur, par le responsable technique.', 'Demander l’essai au responsable technique.', ['Voir le feu vert', '/envoi/sante/feu-vert']);
    }

    /**
     * @param  ?array{0: string, 1: string}  $lien
     * @return array<string, mixed>
     */
    private function etape(string $code, string $titre, string $etat, string $detail, ?string $queFaire = null, ?array $lien = null): array
    {
        return [
            'code' => $code, 'titre' => $titre, 'etat' => $etat, 'detail' => $detail, 'que_faire' => $queFaire,
            'lien' => $lien === null ? null : ['libelle' => $lien[0], 'vers' => $lien[1]],
        ];
    }
}
