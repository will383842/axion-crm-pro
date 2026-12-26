<?php

namespace App\Envoi\Imap;

use App\Envoi\Restauration\TemoinBase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * ENV-RELEVE-N : relève des boîtes fourre-tout (domaine -> boîte lus de l'environnement), planifiée chaque minute quand
 * `ENVOI_FOURRE_TOUT_ESPACE` est renseigné, et lançable à la demande. Tournante : la dernière boîte commencée est gardée en
 * cache. Inerte tant que `ENVOI_REEL_ACTIF` ET `ENVOI_RELEVE_ACTIF` ne sont pas vrais (aucune connexion). Lecture seule,
 * rien n'est effacé ni envoyé.
 */
final class ReleveFourreToutCommande extends Command
{
    public const SIGNATURE = 'envoi:releve-fourre-tout';

    public const BORNE_SECONDES = 45;

    private const CLE_DERNIERE = 'envoi:releve-fourre-tout:derniere';

    protected $signature = self::SIGNATURE;

    protected $description = 'Envoi : relève IMAP des boîtes fourre-tout (une par domaine, jusqu\'à 30), configuration lue de l\'environnement';

    public function handle(): int
    {
        if (config('envoi.reel_actif') !== true || config('envoi.releve_actif') !== true) {
            $this->info('Relève inerte (ENVOI_REEL_ACTIF et ENVOI_RELEVE_ACTIF doivent tous deux être vrais).');

            return self::SUCCESS;
        }
        if (app(TemoinBase::class)->aRattraper()) { // lu avant le rattrapage, un retour serait rangé sans son message d'origine, donc sans effet
            $this->warn('Relève en attente : base restaurée ou jamais constatée (envoi:restauration-rattraper).');

            return self::SUCCESS;
        }
        $espace = (string) config('envoi.fourre_tout.espace', '');
        if ($espace === '') {
            $this->error('ENVOI_FOURRE_TOUT_ESPACE absent : rien relevé.');

            return self::FAILURE;
        }
        $limite = now()->addSeconds(self::BORNE_SECONDES);
        $derniere = Cache::get(self::CLE_DERNIERE);
        $b = (new ReleveFourreTout(fn (string $ws, string $boite): BilanReleve => app(ReleveImap::class)->relever($ws, $boite)))
            ->relever(
                $espace,
                BoitesFourreTout::depuisConfig(),
                fn (): bool => now()->greaterThanOrEqualTo($limite),
                is_string($derniere) ? $derniere : null,
                function (string $boite): void {
                    Cache::forever(self::CLE_DERNIERE, $boite);
                },
            );
        $this->info(sprintf(
            'Fourre-tout : boites=%d ecartees=%d relevees=%d occupees=%d echecs=%d hors_borne=%d nouveaux=%d doublons=%d',
            $b['boites'],
            $b['ecartees'],
            $b['relevees'],
            $b['occupees'],
            $b['echecs'],
            $b['hors_borne'],
            $b['nouveaux'],
            $b['doublons'],
        ));

        return $b['echecs'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
