<?php

namespace App\Envoi\Chauffe;

use Carbon\CarbonImmutable;

/** Les pauses automatiques actives, en français : pourquoi, pour qui, et qui peut les lever. Affichage seul : ne lève ni ne décide rien. */
final class PhrasePauses
{
    private const MOTIFS = [
        DecisionFrein::REBONDS => 'trop de refus définitifs', DecisionFrein::PLAINTES_ARRET => 'deux plaintes en sept jours',
        DecisionFrein::PLAINTE_RELECTURE => 'une plainte à relire', DecisionFrein::INDESIRABLE_TEMOIN => 'un message en indésirables chez un témoin',
        DecisionFrein::REPONSES_EN_BAISSE => 'réponses en baisse', DecisionFrein::REPONSES_NON_TRAITEES => 'réponses non traitées',
        DecisionFrein::REPORTS_EN_HAUSSE => 'reports en hausse', DecisionFrein::HOMME_MORT => 'tableau de bord non validé',
        DecisionFrein::SANTE_SILENCIEUSE => 'contrôle de santé silencieux', DecisionFrein::REPUTATION_MAUVAISE => 'mauvaise réputation',
        'absence' => 'mode absence',
    ];

    private const MESSAGERIES = [Fournisseur::GMAIL => 'Gmail', Fournisseur::MICROSOFT => 'Microsoft', Fournisseur::AUTRE => 'les autres messageries'];

    /** @param list<\stdClass> $pauses lignes de `DepotChauffe::pausesActives` ; chaîne vide sans pause */
    public static function decrire(array $pauses): string
    {
        // Le mode absence se lève à l'écran : il ne se cite que seul, pour ne pas cacher un vrai frein.
        $freins = array_filter($pauses, static fn (object $p): bool => $p->motif !== 'absence');
        $phrases = [];
        foreach ($freins === [] ? $pauses : $freins as $p) {
            $qui = $p->portee === 'global' ? 'tous les envois' : (self::MESSAGERIES[(string) $p->fournisseur] ?? (string) $p->fournisseur);
            $fin = $p->expire_le === null ? '' : ', jusqu’au ' . CarbonImmutable::parse((string) $p->expire_le)->setTimezone('Europe/Paris')->format('d/m à H\hi');
            $phrases[] = $qui . ' (' . (self::MOTIFS[(string) $p->motif] ?? 'frein automatique') . $fin . ')';
        }

        return $phrases === [] ? '' : ' En pause : ' . implode(' ; ', array_unique($phrases)) . '. '
            . ($freins === [] ? 'Le mode absence se lève dans les réglages d’envoi.' : 'Seul le responsable technique peut lever une pause, sur le serveur.');
    }
}
