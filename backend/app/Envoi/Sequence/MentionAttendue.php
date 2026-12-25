<?php

namespace App\Envoi\Sequence;

/** Composeur qui sait dire quelle mention d'information (art. 14) ses messages doivent porter en entier. */
interface MentionAttendue
{
    public function mentionAttendue(): string;
}
