<?php

namespace App\Envoi\Dns;

/** D'où vient le nom comparé au DNS inverse : du serveur d'envoi lui-même, ou d'un simple réglage. */
enum OrigineNom
{
    /** Lu sur le serveur d'envoi : le nom que le moteur annonce depuis cette IP. */
    case ANNONCE;

    /** Réglage du CRM seul : liaison éteinte, ou domaine qui ne part pas encore par le serveur d'envoi. Jamais « ok ». */
    case REGLAGE;

    /** Le domaine part par le serveur d'envoi, qui n'a pas donné de nom pour cette IP : bloquant. */
    case ILLISIBLE;
}
