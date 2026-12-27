<?php

namespace App\Envoi\ListesNoires;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Frein « listage » : une réponse « listé » met la ressource en pause TOUT DE SUITE
 * (même passage de contrôle) et alerte à la transition. Planifié chaque minute.
 * Aucune mesure d'ouverture. Résolveur public/relayé, preuve par les points de test manquée, erreur ou code inconnu
 * => « non fiable », jamais vert ; « non fiable » trop longtemps => bloqué (voir DepotControles::enPause).
 *
 * Codes de listage retenus (Spamhaus) : ZEN 127.0.0.2–127.0.0.11, DBL 127.0.1.2–127.0.1.106.
 * 127.255.255.x (refus/quota), 127.0.1.255 (requête IP refusée) et tout autre code = non fiable.
 */
final class SurveillanceListes
{
    /**
     * Points de test permanents, demandés à CHAQUE zone avant tout verdict : le premier est toujours listé, le second jamais (RFC 5782,
     * et `dbltest.com` pour DBL). Un résolveur qui passe par un résolveur public reçoit 127.255.255.254 au premier.
     */
    private const POINTS_DE_TEST = [
        Ressource::IP => ['2.0.0.127', '1.0.0.127'],
        Ressource::DOMAINE => ['dbltest.com', 'invalid'],
    ];

    private const CODE_LISTAGE = '/^127\.0\.(?:0\.(?:[2-9]|1[01])|1\.(?:[2-9]|[1-9]\d|10[0-6]))$/';

    /**
     * Au-delà, un passage ne pose plus de question : ce qui reste est « non fiable ». Un résolveur muet coûte 4 secondes par question ; sans
     * borne, le passage dépasserait son verrou de 5 minutes (`routes/console.php`) et le suivant démarrerait par-dessus.
     */
    public const DUREE_MAX_S = 180;

    /** IPv6 qui cachent une IPv4 (projetée, compatible, traduite, NAT64, 6to4, Teredo) : la liste ne serait pas lue pour cette IPv4. */
    private const IPV4_CACHEE = '/^(?:0{16}|0064ff9b|2002|20010000)/';

    /** @var array<string, string> « type:zone » => raison (vide : preuve faite), pour UN passage */
    private array $preuves = [];

    private ?string $raisonAdresse = null;

    private float $debut = 0.0;

    private bool $tropLong = false;

    private bool $echec = false;

    /**
     * @param  list<string>  $zonesIp
     * @param  list<string>  $zonesDomaine
     * @param  callable(): DateTimeImmutable  $horloge
     * @param  ?Closure(): float  $chrono  secondes écoulées depuis un repère quelconque ; défaut : horloge monotone
     */
    public function __construct(
        private readonly ResolveurDns $resolveur,
        private readonly DepotControles $depot,
        private readonly Alerteur $alerteur,
        private readonly array $zonesIp,
        private readonly array $zonesDomaine,
        private $horloge,
        private readonly ?Closure $chrono = null,
    ) {}

    /** @return array<string, StatutListe> clé « type:valeur » */
    public function controler(SourceRessources $source): array
    {
        $this->ouvrirPassage();
        $bilan = [];
        foreach ($source->toutes() as $r) {
            $bilan[$r->type . ':' . $r->valeur] = $this->controlerIsole($r);
        }

        return $bilan;
    }

    public function controlerUne(Ressource $r): StatutListe
    {
        $this->ouvrirPassage();

        return $this->appliquer($r);
    }

    /** @return list<string> ce qui a empêché le dernier passage de se fier au résolveur (clés de `DetecteurResolveurPublic::EXPLICATIONS`) */
    public function raisonsResolveur(): array
    {
        return array_values(array_unique(array_filter([(string) $this->raisonAdresse, ...array_values($this->preuves), $this->tropLong ? 'passage_trop_long' : ''])));
    }

    /** Une ressource a-t-elle planté pendant le dernier passage ? */
    public function aEchoue(): bool
    {
        return $this->echec;
    }

    private function ouvrirPassage(): void
    {
        $this->echec = false;
        $this->preuves = [];
        $this->debut = $this->secondes();
        $this->tropLong = false;
        $this->raisonAdresse = DetecteurResolveurPublic::raison($this->resolveur->adresses());
    }

    private function secondes(): float
    {
        return $this->chrono !== null ? ($this->chrono)() : hrtime(true) / 1e9;
    }

    /** Une ressource qui plante ne doit ni arrêter les autres ni rester « vert ». */
    private function controlerIsole(Ressource $r): StatutListe
    {
        try {
            return $this->appliquer($r);
        } catch (\Throwable $e) {
            $this->echec = true;
            Log::error('[ENVOI] contrôle des listes noires en échec pour ' . $r->type . ' ' . $r->valeur . ' : ' . $e->getMessage());
            try {
                $this->depot->enregistrer($r, StatutListe::NonFiable, '-', 'erreur_controle', false, ($this->horloge)());
            } catch (\Throwable) {
                // base indisponible : l'alerte ci-dessous reste le seul signal
            }
            try {
                $this->alerteur->alerterNonFiable($r, 'erreur_controle');
            } catch (\Throwable) {
            }

            return StatutListe::NonFiable;
        }
    }

    /** Preuve que le résolveur lit VRAIMENT cette zone, une fois par passage. Vide : preuve faite ; sinon la raison. */
    private function preuve(string $type, string $zone): string
    {
        return $this->preuves[$type . ':' . $zone] ??= $this->eprouver($zone, ...self::POINTS_DE_TEST[$type]);
    }

    private function eprouver(string $zone, string $positif, string $negatif): string
    {
        try {
            if (preg_grep(self::CODE_LISTAGE, $this->resolveur->interroger($positif . '.' . $zone)) === []) {
                return 'sonde_ko';
            }
        } catch (\Throwable) {
            return 'sonde_ko';
        }
        try {
            return $this->resolveur->interroger($negatif . '.' . $zone) === [] ? '' : 'sonde_negative_ko';
        } catch (\Throwable) {
            return 'sonde_negative_ko';
        }
    }

    private function appliquer(Ressource $r): StatutListe
    {
        $maintenant = ($this->horloge)();
        if ($this->raisonAdresse !== null) {
            return $this->nonFiable($r, '-', $this->raisonAdresse, $maintenant);
        }
        $nom = $this->nomRequete($r);
        if ($nom === null) {
            return $this->nonFiable($r, '-', 'ressource_invalide', $maintenant);
        }
        if ($this->tropLong = $this->tropLong || $this->secondes() - $this->debut >= self::DUREE_MAX_S) {
            return $this->nonFiable($r, '-', 'passage_trop_long', $maintenant);
        }
        $zones = $r->type === Ressource::IP ? $this->zonesIp : $this->zonesDomaine;
        $final = StatutListe::NonListe;
        $alerteNonFiable = null;
        foreach ($zones as $zone) {
            $preuve = $this->preuve($r->type, $zone);
            if ($preuve !== '') {
                $ecrit = $this->depot->enregistrer($r, StatutListe::NonFiable, $zone, $preuve, false, $maintenant);
                $alerteNonFiable = ($ecrit || $alerteNonFiable !== null) ? $preuve : null;
                $final = StatutListe::NonFiable;

                continue;
            }
            try {
                $codes = $this->resolveur->interroger($nom . '.' . $zone);
            } catch (\Throwable) {
                $codes = null;
            }
            if ($codes === null) {
                $ecrit = $this->depot->enregistrer($r, StatutListe::NonFiable, $zone, 'erreur_dns', false, $maintenant);
                $alerteNonFiable = ($ecrit || $alerteNonFiable !== null) ? 'erreur_dns' : null;
                $final = StatutListe::NonFiable;

                continue;
            }
            $listes = array_values(array_filter($codes, static fn (string $c): bool => preg_match(self::CODE_LISTAGE, $c) === 1));
            if ($listes !== []) {
                $avant = $this->depot->dernierStatut($r);
                $this->depot->enregistrer($r, StatutListe::Liste, $zone, implode(',', $listes), true, $maintenant, $maintenant);
                if ($avant !== StatutListe::Liste) {
                    $this->alerteur->alerter($r, $zone, implode(',', $listes));
                }

                return StatutListe::Liste;
            }
            if ($codes !== []) {
                // refus/quota (127.255.255.x) ou code hors plages de listage connues : pas un verdict.
                $ecrit = $this->depot->enregistrer($r, StatutListe::NonFiable, $zone, implode(',', $codes), false, $maintenant);
                $alerteNonFiable = ($ecrit || $alerteNonFiable !== null) ? 'reponse_inattendue' : null;
                $final = StatutListe::NonFiable;
            }
        }
        if ($final === StatutListe::NonListe) {
            $this->depot->enregistrer($r, StatutListe::NonListe, '*', null, false, $maintenant);
        } elseif ($alerteNonFiable !== null) {
            $this->alerteur->alerterNonFiable($r, $alerteNonFiable);
        }

        return $final;
    }

    /** Alerte dès le premier passage, puis au plus une fois par heure (dédoublonnage du dépôt). */
    private function nonFiable(Ressource $r, string $zone, string $raison, DateTimeImmutable $maintenant): StatutListe
    {
        if ($this->depot->enregistrer($r, StatutListe::NonFiable, $zone, $raison, false, $maintenant)) {
            $this->alerteur->alerterNonFiable($r, $raison);
        }

        return StatutListe::NonFiable;
    }

    private function nomRequete(Ressource $r): ?string
    {
        if ($r->type === Ressource::DOMAINE) {
            $d = strtolower(trim($r->valeur, '. '));

            return $d === '' ? null : $d;
        }
        $ip = trim($r->valeur);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        if (str_contains($ip, ':')) {
            $hexa = bin2hex((string) inet_pton($ip));

            return preg_match(self::IPV4_CACHEE, $hexa) === 1 ? null : implode('.', array_reverse(str_split($hexa)));
        }

        return implode('.', array_reverse(explode('.', $ip)));
    }
}
