<?php

namespace App\Crm\Medias;

/**
 * « CE DOMAINE N'EXISTE PAS », OU « LE RÉSOLVEUR N'A PAS RÉPONDU » ?
 *
 * `dns_get_record()` rend une liste VIDE quand le résolveur dit que le nom
 * n'existe pas (ou n'a pas cet enregistrement), et FAUX quand il n'a pas pu
 * répondre. La garde SSRF confond les deux ; sans cette différence, une panne du
 * résolveur ferait conclure « aucun site » pour toute une région.
 */
final class ExistenceDomaine
{
    /** @param  (\Closure(string, int): mixed)|null  $interroger  source DNS (remplaçable en test) ; défaut : `dns_get_record` */
    public function __construct(private readonly ?\Closure $interroger = null) {}

    /** Vrai SEULEMENT si le résolveur affirme qu'aucune adresse, IPv4 ni IPv6, ne porte ce nom. */
    public function inexistant(string $hote): bool
    {
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $reponse = $this->interroger !== null ? ($this->interroger)($hote, $type) : @dns_get_record($hote, $type);
            if ($reponse !== []) {
                return false;
            }
        }

        return true;
    }
}
