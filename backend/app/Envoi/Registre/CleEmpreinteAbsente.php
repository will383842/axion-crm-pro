<?php

namespace App\Envoi\Registre;

/** La clé secrète des empreintes du registre manque ou est trop courte : réglage du serveur à poser, jamais une panne de lecture. */
final class CleEmpreinteAbsente extends \RuntimeException {}
