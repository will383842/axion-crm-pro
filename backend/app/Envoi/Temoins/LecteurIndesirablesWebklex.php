<?php

namespace App\Envoi\Temoins;

use App\Envoi\Imap\LecteurBoite;
use App\Envoi\Imap\LecteurBoiteWebklex;
use Closure;
use DateTimeImmutable;
use RuntimeException;

/**
 * Lecteur réel : s'appuie sur {@see LecteurBoiteWebklex} (EXAMINE + BODY.PEEK[], jamais d'écriture) sur chaque dossier
 * d'indésirables possible du fournisseur. L'hôte vient UNIQUEMENT de {@see HotesTemoins} (refus sinon). TOUS les dossiers du
 * serveur qui correspondent sont lus ({@see DossierVerifiable}). Toute erreur est une panne, comme l'absence de tous les dossiers
 * ou un dossier marqué `\Junk` par le serveur qui ne serait pas lu.
 */
final class LecteurIndesirablesWebklex implements LecteurIndesirables
{
    /** Taille d'une page d'UID bruts. */
    private const LIMITE = 200;

    /** Pages au plus par dossier (10 000 messages) : au-delà, la fenêtre n'est pas couverte, donc PANNE (jamais un faux vert). */
    private const PAGES_MAX = 50;

    /** @param ?Closure(AccesTemoin, string): LecteurBoite $fabrique tests : lecteur de dossier sans réseau */
    public function __construct(private readonly ?Closure $fabrique = null) {}

    public function messageIdsEnIndesirables(AccesTemoin $acces, DateTimeImmutable $depuis): array
    {
        if (! HotesTemoins::hoteAutorise($acces->hote) || $acces->hote !== HotesTemoins::pour($acces->fournisseur)['hote']) {
            throw new RuntimeException('Hôte de témoin hors liste.');
        }
        if (HotesTemoins::lectureHumaine($acces->fournisseur)) {
            throw new RuntimeException('Témoin en lecture humaine : aucune lecture automatique.');
        }
        $ids = [];
        foreach ($this->lecteursDesDossiers($acces) as $lecteur) {
            $lot = $lecteur->lire('temoin', 0, $depuis, self::LIMITE);
            // Les UID sont lus par ordre croissant et la page est coupée AVANT le filtre de date : on pagine tant que
            // `suite` est vrai, pour atteindre les messages récents. Une panne en cours de route remonte.
            for ($page = 1; ; $page++) {
                foreach ($lot->messages as $m) {
                    if ($m->messageId !== null && $m->ecarte === null) {
                        $ids[] = trim($m->messageId, " \t\r\n<>");
                    }
                }
                if (! $lot->suite) {
                    break;
                }
                if ($page >= self::PAGES_MAX) {
                    throw new RuntimeException('Fenêtre de lecture non couverte : dossier trop volumineux.');
                }
                $lot = $lecteur->lire('temoin', $lot->dernierUid, $depuis, self::LIMITE);
            }
        }

        return $ids;
    }

    /**
     * Un lecteur par dossier à lire, établi AVANT toute lecture.
     *
     * @return non-empty-list<LecteurBoite>
     */
    private function lecteursDesDossiers(AccesTemoin $acces): array
    {
        $lecteurs = $noms = $marques = [];
        foreach (HotesTemoins::pour($acces->fournisseur)['dossiers'] as $dossier) {
            $lecteur = $this->lecteur($acces, $dossier);
            if (! $lecteur instanceof DossierVerifiable) {
                $lecteurs[] = $lecteur;
                $noms[] = $dossier;

                continue;
            }
            array_push($marques, ...$lecteur->dossiersMarquesIndesirables());
            foreach ($lecteur->dossiersCorrespondants() as $nom) {
                if (! in_array($nom, $noms, true)) {
                    $lecteurs[] = $this->lecteur($acces, $nom);
                    $noms[] = $nom;
                }
            }
        }
        if (array_diff($marques, $noms) !== []) {
            throw new RuntimeException('Un dossier marqué indésirables par le serveur n\'est pas lu.');
        }
        if ($lecteurs === []) {
            throw new RuntimeException('Aucun dossier d\'indésirables lisible.');
        }

        return $lecteurs;
    }

    private function lecteur(AccesTemoin $acces, string $dossier): LecteurBoite
    {
        return $this->fabrique !== null
            ? ($this->fabrique)($acces, $dossier)
            : new LecteurBoiteWebklex(['host' => $acces->hote, 'port' => 993, 'encryption' => 'ssl', 'username' => $acces->adresse, 'password' => $acces->motDePasse], 'temoin', $dossier);
    }
}
