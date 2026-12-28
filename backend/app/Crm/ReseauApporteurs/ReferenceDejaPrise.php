<?php

namespace App\Crm\ReseauApporteurs;

use RuntimeException;

/** `remplace_ref` désigne une personne, et la nouvelle référence une autre : rien n'est écrit, rien n'est fusionné. */
final class ReferenceDejaPrise extends RuntimeException {}
