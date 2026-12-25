<?php

namespace App\Envoi\Serveur\Acces;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\Smtp\GardeHoteSmtp;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * EM-12 — régler depuis la console les IP d'envoi, l'IP d'un domaine et son adaptateur, en deux temps : une demande et un code envoyé au
 * propriétaire, puis le changement ET le retrait du feu vert dans une seule transaction. Le code est celui de {@see ChangementAccesServeur} :
 * même table, mêmes essais, même limite. Rien n'est écrit à la demande : le code ne vaut que pour CE changement, qui est renvoyé avec lui.
 * Aucun appel réseau. L'adaptateur ne change que par `envoi_domaine_adaptateur_changer`, l'IP d'un domaine que par `envoi_domaine_ip_poser`.
 */
final class ChangementIpDomaine
{
    public const ADAPTATEUR = 'adaptateur';

    public const LIEN = 'lien';

    public const IP_AJOUTEE = 'ip_ajoutee';

    public const IP_RETIREE = 'ip_retiree';

    /** Champs attendus par geste, dans l'ordre où ils sont liés au code. */
    public const CHAMPS = [
        self::ADAPTATEUR => ['domaine', 'adaptateur'],
        self::LIEN => ['domaine', 'ip'],
        self::IP_AJOUTEE => ['ip', 'flux'],
        self::IP_RETIREE => ['ip'],
    ];

    /** Adaptateurs permis ici ; `smtp` reste réservé à la commande locale `envoi:domaine-adaptateur`. */
    public const ADAPTATEURS = ['faux', 'kumo'];

    /** Rangement de ces demandes dans la table des codes. Leur geste y vaut « retire » : le seul qui ne porte aucun accès chiffré. */
    private const SOURCE = 'ip-et-domaines';

    public function __construct(
        private readonly ChangementAccesServeur $codes,
        private readonly DepotIps $ips,
        private readonly DecisionFeuVert $feuVert,
        private readonly DepotSocle $journal,
    ) {}

    /** @return array{domaines: list<array<string, mixed>>, ips: list<array<string, mixed>>} lu en base seulement */
    public function etat(string $ws): array
    {
        return WorkspaceContext::run($ws, function () use ($ws): array {
            $domaines = DB::table('envoi_domaines as d')
                ->leftJoin('envoi_ips as i', fn ($j) => $j->on('i.workspace_id', '=', 'd.workspace_id')->on('i.id', '=', 'd.ip_id'))
                ->where('d.workspace_id', $ws)->orderBy('d.nom')->get(['d.nom', 'd.flux', 'd.adaptateur', 'i.ref', 'i.retiree_le'])->all();
            $relies = [];
            foreach ($domaines as $d) {
                if ($d->ref !== null) {
                    $relies[(string) $d->ref][] = (string) $d->nom;
                }
            }
            $ips = DB::table('envoi_ips')->where('workspace_id', $ws)->orderByRaw("retiree_le IS NOT NULL, string_to_array(ref, '.')::int[]")->get(['ref', 'flux', 'retiree_le'])->all();

            return [
                'domaines' => array_values(array_map(static fn (object $d): array => [
                    'nom' => (string) $d->nom,
                    'flux' => $d->flux === null ? null : (string) $d->flux,
                    'adaptateur' => (string) $d->adaptateur,
                    'ip' => $d->ref === null ? null : (string) $d->ref,
                    'blocage' => $d->ref === null ? 'sans_ip' : ($d->retiree_le === null ? null : 'ip_hors_service'),
                ], $domaines)),
                'ips' => array_values(array_map(static fn (object $i): array => [
                    'ip' => (string) $i->ref, 'flux' => (string) $i->flux, 'en_service' => $i->retiree_le === null, 'domaines' => $relies[(string) $i->ref] ?? [],
                ], $ips)),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $saisie
     * @return array{demande_id: string, expire_le: string}
     *
     * @throws ErreurCreation
     */
    public function demander(string $ws, string $userId, string $courrielProprietaire, string $geste, array $saisie): array
    {
        $c = self::normaliser($geste, $saisie);

        return $this->codes->emettre(
            $ws,
            $userId,
            $courrielProprietaire,
            self::SOURCE,
            'retire',
            ['acces_chiffre' => null, 'cle_empreinte' => null],
            self::contenu($geste, $c),
            self::phrase($geste, $c),
            fn () => $this->controler($ws, $geste, $c),
        );
    }

    /**
     * @param  array<string, mixed>  $saisie  la même qu'à la demande
     *
     * @throws ErreurCreation
     */
    public function confirmer(string $ws, string $userId, string $auteur, string $demandeId, #[SensitiveParameter] string $code, string $geste, array $saisie): void
    {
        $c = self::normaliser($geste, $saisie);
        $auteur = DepotPreuves::auteurAffichable($auteur);
        $this->codes->consommer($ws, $userId, $demandeId, $code, self::contenu($geste, $c), function () use ($ws, $userId, $auteur, $demandeId, $geste, $c): void {
            $this->controler($ws, $geste, $c); // la situation a pu changer depuis la demande
            $this->appliquer($ws, $geste, $c, $auteur);
            DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)->where('id', $demandeId)
                ->update(['etat' => 'clos', 'confirme_le' => DB::raw('now()'), 'clos_le' => DB::raw('now()')]);
            $this->journal->journaliser($ws, 'console_' . $geste, $userId, $c);
            $this->feuVert->decider($ws, 'retire', 'Adresses IP ou domaines d’envoi modifiés : nouveau feu vert exigé.', $auteur, null);
        });
    }

    /** @param array<string, string> $c */
    private function appliquer(string $ws, string $geste, array $c, string $auteur): void
    {
        $fait = match ($geste) {
            self::ADAPTATEUR => (bool) DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?) AS ok', [$ws, $c['domaine'], $c['adaptateur'], $auteur])->ok,
            self::LIEN => $this->ips->lier($ws, $c['domaine'], $c['ip'], $auteur),
            self::IP_RETIREE => $this->ips->retirer($ws, $c['ip']),
            default => $this->inscrire($ws, $c, $auteur),
        };
        if (! $fait) {
            throw self::dejaFait();
        }
    }

    /** @param array<string, string> $c */
    private function inscrire(string $ws, array $c, string $auteur): bool
    {
        $this->ips->ajouterSiLibre($ws, $c['ip'], $c['flux'], $auteur);

        return true;
    }

    /**
     * Contrôles contre l'état de l'espace, joués à la demande ET à la confirmation, sous le verrou des codes de l'espace.
     *
     * @param  array<string, string>  $c
     *
     * @throws ErreurCreation
     */
    private function controler(string $ws, string $geste, array $c): void
    {
        $domaine = isset($c['domaine']) ? DB::table('envoi_domaines')->where('workspace_id', $ws)->where('nom', $c['domaine'])->first(['flux', 'adaptateur']) : null;
        if (isset($c['domaine']) && $domaine === null) {
            throw ErreurCreation::conflit('domaine_inconnu', 'Ce domaine d’envoi n’existe pas dans cet espace.');
        }
        if ($geste === self::ADAPTATEUR) {
            if ($domaine?->adaptateur === $c['adaptateur']) {
                throw self::dejaFait();
            }

            return;
        }
        // L'IP est tenue jusqu'au COMMIT : un domaine relié au même moment par la commande locale est vu, ou attend.
        $ip = $this->ips->lire($ws, $c['ip'], true);
        if ($geste === self::IP_AJOUTEE) {
            if ($ip !== null) {
                throw ErreurCreation::conflit('ip_deja_inscrite', ! $ip['retiree']
                    ? 'Cette adresse IP est déjà inscrite dans cet espace.'
                    : 'Cette adresse IP a été mise hors service : elle ne peut pas être inscrite de nouveau.');
            }
            if ($this->ips->priseAilleurs($ws, $c['ip'])) {
                throw ErreurCreation::conflit('ip_indisponible', 'Cette adresse IP n’est pas disponible pour cet espace.');
            }

            return;
        }
        if ($ip === null || $ip['retiree']) {
            throw ErreurCreation::conflit('ip_hors_service', 'Cette adresse IP n’est pas en service dans cet espace.');
        }
        $relies = $this->ips->domainesRelies($ws, $c['ip']);
        if ($geste === self::IP_RETIREE) {
            if ($relies !== []) {
                throw ErreurCreation::conflit('ip_utilisee', 'Cette adresse IP sert encore à ' . implode(', ', $relies) . ' : reliez d’abord ces domaines à une autre adresse IP.');
            }

            return;
        }
        if ($domaine?->flux !== $ip['flux']) {
            throw ErreurCreation::conflit('usage_different', 'Ce domaine et cette adresse IP ne servent pas au même usage : choisissez une adresse IP du même usage.');
        }
        if (in_array($c['domaine'], $relies, true)) {
            throw self::dejaFait();
        }
    }

    /**
     * Contrôles de forme, sans base. Rend les seuls champs du geste, dans un ordre fixe.
     *
     * @param  array<string, mixed>  $saisie
     * @return array<string, string>
     *
     * @throws ErreurCreation 422
     */
    private static function normaliser(string $geste, array $saisie): array
    {
        $c = [];
        foreach (self::CHAMPS[$geste] ?? throw ErreurCreation::invalide('geste_inconnu', 'Ce changement n’existe pas.') as $champ) {
            $valeur = $saisie[$champ] ?? null;
            $c[$champ] = is_string($valeur) ? mb_strtolower(trim($valeur)) : '';
            if ($c[$champ] === '') {
                throw ErreurCreation::invalide('champ_manquant', 'Il manque une information pour ce changement.');
            }
        }
        if (isset($c['adaptateur']) && ! in_array($c['adaptateur'], self::ADAPTATEURS, true)) {
            throw ErreurCreation::invalide('adaptateur_refuse', 'Ce mode d’envoi ne peut pas être choisi ici : seuls l’essai et le serveur d’envoi sont permis.');
        }
        if (isset($c['ip']) && ! DepotIps::formeValide($c['ip'])) {
            throw ErreurCreation::invalide('ip_invalide', 'Cette adresse IP est mal écrite : il faut quatre nombres de 0 à 255 séparés par des points.');
        }
        if ($geste === self::IP_AJOUTEE && ! GardeHoteSmtp::estPublique($c['ip'] ?? '')) {
            throw ErreurCreation::invalide('ip_non_publique', 'Cette adresse IP n’est pas publique : elle ne peut pas servir à envoyer.');
        }
        if (isset($c['flux']) && ! in_array($c['flux'], DepotIps::FLUX, true)) {
            throw ErreurCreation::invalide('usage_invalide', 'L’usage de cette adresse IP est inconnu.');
        }

        return $c;
    }

    /** @param array<string, string> $c */
    private static function contenu(string $geste, array $c): string
    {
        return json_encode([$geste, $c], JSON_THROW_ON_ERROR);
    }

    /**
     * Le courriel dit exactement ce que le code autorise.
     *
     * @param  array<string, string>  $c
     */
    private static function phrase(string $geste, array $c): string
    {
        return match ($geste) {
            self::ADAPTATEUR => $c['adaptateur'] === 'kumo' ? "faire partir le domaine {$c['domaine']} par le serveur d’envoi" : "remettre le domaine {$c['domaine']} en essai (rien ne part)",
            self::LIEN => "relier le domaine {$c['domaine']} à l’adresse IP {$c['ip']}",
            self::IP_AJOUTEE => "inscrire l’adresse IP d’envoi {$c['ip']}",
            default => "mettre hors service l’adresse IP d’envoi {$c['ip']}",
        };
    }

    private static function dejaFait(): ErreurCreation
    {
        return ErreurCreation::conflit('deja_fait', 'C’est déjà le cas : rien à changer.');
    }
}
