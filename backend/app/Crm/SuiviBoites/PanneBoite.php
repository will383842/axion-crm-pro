<?php

namespace App\Crm\SuiviBoites;

/** La boîte ne répond pas comme attendu (réseau, dossier introuvable). Message fixe : celui d'origine peut citer la commande de connexion. */
final class PanneBoite extends \RuntimeException {}
