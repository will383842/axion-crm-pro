<?php

namespace App\Services\Rgpd;

use RuntimeException;

/** Une fiche désignée ne porte pas l'adresse de la demande dans son espace (ou plus) : rien n'est fabriqué. */
final class FicheHorsDemande extends RuntimeException {}
