<?php

namespace App\Jobs;

use RuntimeException;

/** V2-15b — un passage réel a été mis en pause ou arrêté à l'écran : le job s'arrête sans rien clore (l'écran a déjà écrit l'état). */
final class InterruptionDemandee extends RuntimeException {}
