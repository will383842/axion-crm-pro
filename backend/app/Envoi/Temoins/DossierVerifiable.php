<?php

namespace App\Envoi\Temoins;

/** Un lecteur qui sait demander au serveur la liste de ses dossiers : la SEULE façon de passer au nom suivant sans compter une panne. */
interface DossierVerifiable
{
    /**
     * Noms (tels que le serveur les écrit) des dossiers LISIBLES qui correspondent à celui du lecteur : sans la casse, accents
     * et codage UTF-7 IMAP confondus, sur le dernier segment. Vide SEULEMENT si toute la liste a été comprise sans en nommer un.
     *
     * @return list<string>
     */
    public function dossiersCorrespondants(): array;

    /** @return list<string> dossiers que le serveur marque « indésirables » (`\Junk`), lisibles ou non */
    public function dossiersMarquesIndesirables(): array;
}
