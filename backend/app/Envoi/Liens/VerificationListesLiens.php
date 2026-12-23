<?php

namespace App\Envoi\Liens;

use App\Envoi\ListesNoires\DetecteurResolveurPublic;
use App\Envoi\ListesNoires\ResolveurDns;
use Throwable;

/**
 * ENV-L5B — un hôte de lien est-il listé sur Spamhaus DBL ou SURBL ? Lecture DNS seulement, par le résolveur LOCAL (K13).
 * « liste » exige un code de listage connu ET un point de test qui répond « listé » dans la même zone. Tout le reste (panne, refus,
 * quota, résolveur public, code inconnu) est « douteux » : ni un vert, ni une mise en liste.
 */
final class VerificationListesLiens
{
    /** @var array<string, string> zone => point de test permanent */
    private const ZONES = ['dbl.spamhaus.org' => 'dbltest.com', 'multi.surbl.org' => 'test.surbl.org'];

    /** @var array<string, bool>|null */
    private ?array $fiables = null;

    public function __construct(private readonly ResolveurDns $dns) {}

    /** @return array{0: 'liste'|'non_liste'|'douteux', 1: ?string} statut, puis zone et code ou raison */
    public function verifier(string $hote): array
    {
        $this->fiables ??= $this->zonesFiables();
        $doute = null;
        foreach ($this->fiables as $zone => $fiable) {
            if (! $fiable) {
                $doute = $zone . ' : contrôle impossible';

                continue;
            }
            foreach (DepotHotesLiens::avecParents($hote) as $nom) {
                try {
                    $codes = $this->dns->interroger($nom . '.' . $zone);
                } catch (Throwable) {
                    $doute = $zone . ' : erreur DNS';

                    continue;
                }
                foreach ($codes as $code) {
                    if (self::listage($zone, $code)) {
                        return ['liste', $zone . ' ' . $code];
                    }
                    $doute = $zone . ' : réponse inattendue';
                }
            }
        }

        return $doute === null ? ['non_liste', null] : ['douteux', $doute];
    }

    /** @return array<string, bool> */
    private function zonesFiables(): array
    {
        $local = DetecteurResolveurPublic::estFiable($this->dns->adresses());
        $r = [];
        foreach (self::ZONES as $zone => $test) {
            try {
                $r[$zone] = $local && array_filter($this->dns->interroger($test . '.' . $zone), fn (string $c) => self::listage($zone, $c)) !== [];
            } catch (Throwable) {
                $r[$zone] = false;
            }
        }

        return $r;
    }

    private static function listage(string $zone, string $code): bool
    {
        if ($zone === 'dbl.spamhaus.org') {
            return preg_match('/^127\.0\.1\.(?:[2-9]|[1-9]\d|10[0-6])$/', $code) === 1; // 127.0.1.255 et 127.255.255.x : refus
        }

        // SURBL : masque de bits (8 hameçonnage, 16 logiciel malveillant, 64 abus, 128 site piraté) ; bit 1 = accès refusé.
        return preg_match('/^127\.0\.0\.(\d{1,3})$/', $code, $m) === 1 && ((int) $m[1] & 1) === 0 && ((int) $m[1] & 216) !== 0;
    }
}
