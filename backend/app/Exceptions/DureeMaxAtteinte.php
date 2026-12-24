<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** Le réchauffage a épuisé son temps : il s'arrête, ce n'est pas une panne à signaler. */
final class DureeMaxAtteinte extends RuntimeException implements ShouldntReport {}
