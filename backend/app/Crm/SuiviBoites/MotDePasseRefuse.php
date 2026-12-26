<?php

namespace App\Crm\SuiviBoites;

/** Le fournisseur a refusé le mot de passe : la relève s'arrête, aucun nouvel essai automatique. Message fixe, sans exception d'origine. */
final class MotDePasseRefuse extends \RuntimeException {}
