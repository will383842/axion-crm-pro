<?php

namespace App\Socle\Alertes;

use DateTimeInterface;
use Illuminate\Support\Facades\Log;

/**
 * Alerte à deux canaux : la cloche (console) et l'e-mail. Rien d'autre :
 * ni téléphone, ni SMS, ni messagerie tierce.
 *
 * Règles héritées de l'ancien canal et conservées :
 *  - elle ne casse JAMAIS son appelant ;
 *  - elle écrit TOUJOURS dans le journal, drapeau ouvert ou non ;
 *  - drapeau éteint (`alertes.actif`, éteint par défaut) : journal seul, et le
 *    journal le dit une fois par processus, pour que le silence ne passe pas
 *    pour un canal qui marche.
 */
final class Alerte
{
    private static bool $absenceSignalee = false;

    public function __construct(
        private readonly CanalConsole $console,
        private readonly CanalEmail $email,
        private readonly Regroupement $regroupement,
    ) {}

    /** Remet le témoin « avertissement déjà émis » à zéro (tests). */
    public static function oublierLAvertissement(): void
    {
        self::$absenceSignalee = false;
    }

    /**
     * @param  array<string, mixed>  $contexte  joint au journal, pas au message
     * @param  bool  $test  alerte de test : jamais absorbée par le regroupement
     * @return bool vrai si au moins un canal l'a acceptée
     */
    public function envoyer(
        string $titre,
        string $corps,
        string $produit = 'crm',
        string $gravite = 'critique',
        ?string $lien = null,
        array $contexte = [],
        bool $test = false,
    ): bool {
        $titre = trim($titre);
        $corps = trim($corps);

        // Le journal d'abord, toujours : si le processus meurt pendant l'envoi, la trace existe.
        Log::critical('[ALERTE] ' . $titre, $contexte + ['corps' => $corps]);

        if (! $this->allumee()) {
            return false;
        }

        try {
            if (! $test && $this->regroupement->dejaVue($titre, $produit, $gravite)) {
                return false;
            }

            $cloche = $this->console->ecrire($titre, $corps, $produit, $gravite, $lien, $contexte);
            $courrier = $this->email->envoyer($titre, $corps, $lien);

            return $cloche || $courrier;
        } catch (\Throwable $e) {
            Log::error('Alerte : échec d’envoi.', ['exception' => $e::class]);

            return false;
        }
    }

    /**
     * Pour un appelant qui REJOUE l'alerte tant que le courriel n'est pas parti : à chaque appel le courriel est retenté (l'échec
     * rouvre la fenêtre de regroupement), mais la cloche ne sonne qu'une fois depuis `$clocheDepuis`.
     *
     * @param  array<string, mixed>  $contexte
     * @param  string  $groupe  regroupement distinct pour un même titre (ex. un espace) ; vide : le titre seul, comme `envoyer()`
     * @return bool vrai si le COURRIEL est parti ; la cloche seule ne suffit pas à acquitter
     */
    public function envoyerJusquAuCourriel(string $titre, string $corps, string $produit, string $gravite, ?string $lien, array $contexte, ?DateTimeInterface $clocheDepuis, string $groupe = ''): bool
    {
        [$titre, $corps] = [trim($titre), trim($corps)];
        $regroupe = $groupe === '' ? $titre : $titre . '|' . $groupe;
        Log::critical('[ALERTE] ' . $titre, $contexte + ['corps' => $corps]);
        try {
            if (! $this->allumee() || $this->regroupement->dejaVue($regroupe, $produit, $gravite)) {
                return false;
            }
            $partie = false;
            try {
                $this->console->ecrire($titre, $corps, $produit, $gravite, $lien, $contexte, $clocheDepuis);
                $partie = $this->email->envoyer($titre, $corps, $lien);
            } finally {
                if (! $partie) {
                    $this->regroupement->oublier($regroupe, $produit, $gravite);
                }
            }

            return $partie;
        } catch (\Throwable $e) {
            Log::error('Alerte : échec d’envoi.', ['exception' => $e::class]);

            return false;
        }
    }

    /**
     * La cloche SEULE, quand l'appelant s'interdit le courriel (expéditeur refusé). L'appelant a déjà écrit sa trace critique.
     *
     * @param  array<string, mixed>  $contexte
     */
    public function sonner(string $titre, string $corps, string $produit, string $gravite, ?string $lien, array $contexte, ?DateTimeInterface $depuis): bool
    {
        return $this->allumee() && $this->console->ecrire(trim($titre), trim($corps), $produit, $gravite, $lien, $contexte, $depuis);
    }

    /** Drapeau `alertes.actif` ; éteint, le journal le dit une fois par processus. */
    private function allumee(): bool
    {
        if (! filter_var(config('alertes.actif', false), FILTER_VALIDATE_BOOLEAN)) {
            if (config('alertes.essai_a_blanc') === true) {
                // Coupure VOLONTAIRE le temps d'un essai à blanc (EssaiABlanc) : pas le réglage réel, pas de faux diagnostic.
                Log::info('Alertes coupées le temps d\'un essai à blanc : l\'alerte reste dans le journal, le réglage est rétabli ensuite.');
            } elseif (! self::$absenceSignalee) {
                self::$absenceSignalee = true;
                Log::warning(
                    'Alertes console + e-mail ÉTEINTES : une alerte vient de rester dans le journal. '
                    . 'Poser ALERTES_CONSOLE_EMAIL_ACTIVES=true et ALERTES_EMAIL_DESTINATAIRE, '
                    . 'puis déployer (un restart ne relit pas l’environnement).',
                );
            }

            return false;
        }

        return true;
    }
}
