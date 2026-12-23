<?php

namespace App\Crm\Claude;

use RuntimeException;

/** La fiche ne peut plus partir (opposée, protégée, fermée…) : constaté juste avant l'envoi. Rien n'est envoyé, la réservation est rendue. */
final class FicheRetiree extends RuntimeException {}
