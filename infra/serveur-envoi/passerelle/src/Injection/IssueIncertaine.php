<?php

declare(strict_types=1);

namespace Passerelle\Injection;

/** Délai dépassé ou coupure APRÈS connexion au moteur : il a peut-être le message. Jamais rendue, jamais renvoyée. */
final class IssueIncertaine extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('issue_incertaine');
    }
}
