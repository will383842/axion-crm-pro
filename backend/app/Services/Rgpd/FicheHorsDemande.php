<?php

namespace App\Services\Rgpd;

use RuntimeException;

/** Une fiche désignée ne porte pas l'adresse de la demande dans son espace, ou les fiches ont changé depuis la lecture : rien n'est fabriqué. */
final class FicheHorsDemande extends RuntimeException {}
