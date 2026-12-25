<?php

namespace App\Services\Auth;

use Illuminate\Validation\ValidationException;

/** Le geste priverait un espace de son dernier propriétaire ({@see DernierProprietaire}) : 422, avec la phrase à montrer. */
final class EspaceSansProprietaire extends ValidationException {}
