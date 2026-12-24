<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Les oppositions n'ont pas pu être lues : on ne sait pas, donc on n'écrit rien. Type à part pour que les `catch` larges de la
 * cascade la laissent remonter. Message sans valeur liée, jamais d'exception précédente (cf. `SansCoordonnees`).
 */
final class OppositionsIllisibles extends RuntimeException {}
