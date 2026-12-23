<?php

namespace App\Socle\Alertes;

/** Canal console : la cloche de l'en-tête. */
final class CanalConsole
{
    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param  array<string, mixed>  $contexte
     * @param  ?\DateTimeInterface  $uneFoisDepuis  voir {@see Notifier::envoyer()}
     */
    public function ecrire(string $titre, string $corps, string $produit, string $gravite, ?string $lien, array $contexte, ?\DateTimeInterface $uneFoisDepuis = null): bool
    {
        return $this->notifier->envoyer($titre, $corps, $produit, $gravite, $lien, $contexte, $uneFoisDepuis) > 0;
    }
}
