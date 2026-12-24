<?php

namespace App\Envoi\Reponses;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Peut-on écrire à la personne de cette réponse ? LECTURE SEULE, avec les règles des campagnes (`StatutOpposition`, `NePasDemarcher`), sur :
 *  - ses adresses : celle qui a répondu, celle de la fiche (geste « fiche » ou inscription), celle à qui on avait écrit ;
 *  - ses organisations : celles que viserait un STOP étendu, et celles des inscriptions.
 * Une opposition au téléphone (`NumeroOppose`) ne ferme que l'appel et le SMS : elle ne compte pas ici.
 * Échec fermé : lecture impossible, ou adresse d'origine introuvable, vaut refus.
 *
 * @phpstan-import-type LigneReponse from ServiceReponses
 */
final class RefusDeRepondre
{
    public const ILLISIBLE = 'opposition_illisible';

    public const PHRASES = [
        'personne_opposee' => 'Cette personne est à l’écart des envois : on ne lui écrit plus. Votre réponse n’est pas partie.',
        'adresse_fermee' => 'L’adresse de cette personne est fermée : les messages n’y arrivent pas. Votre réponse n’est pas partie.',
        'organisation_ecartee' => 'L’organisation de cette personne est à ne pas démarcher. Votre réponse n’est pas partie.',
        self::ILLISIBLE => 'Nous n’avons pas pu vérifier si cette personne ou son organisation est à l’écart des envois. Par prudence, votre réponse n’est pas partie.',
    ];

    public function __construct(private readonly EffetsClassement $effets) {}

    /**
     * À appeler sous le contexte d'espace.
     *
     * @param  LigneReponse  $l
     * @return key-of<self::PHRASES>|null
     */
    public function motif(string $ws, object $l): ?string
    {
        try {
            return DB::transaction(fn (): ?string => $this->lire($ws, $l)); // point de reprise : une lecture en échec n'avorte rien d'autre
        } catch (\Throwable $e) {
            // Le message d'une erreur SQL porte les adresses lues : seule sa classe est notée.
            Log::error('envoi.repondre_opposition_illisible : réponse refusée par défaut.', ['workspace_id' => $ws, 'classe' => $e::class]);

            return self::ILLISIBLE;
        }
    }

    /**
     * @param  LigneReponse  $l
     * @return key-of<self::PHRASES>|null
     */
    private function lire(string $ws, object $l): ?string
    {
        $inscriptions = DB::table('envoi_inscriptions as i')
            ->leftJoin('companies as o', fn ($j) => $j->on('o.id', '=', 'i.entreprise_id')->on('o.workspace_id', '=', 'i.workspace_id'))
            ->where('i.workspace_id', $ws)->whereIn('i.id', $this->effets->conversation($ws, $l))->get(['i.contact_id', 'i.empreinte_adresse', 'o.siren']);
        $fiches = DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', [...$inscriptions->pluck('contact_id')->filter()->all(), ...array_filter([$l->contact_id])])
            ->whereNotNull('email')->pluck('email')->map(strval(...))->all();

        $adresses = []; // empreinte => adresse
        foreach ([Crypt::decryptString($l->expediteur_chiffre), ...$fiches] as $adresse) {
            $adresses[ListeSuppression::empreinte($adresse)] = $adresse;
        }
        foreach (array_filter([$l->emp_dest, ...$inscriptions->pluck('empreinte_adresse')->all()]) as $empreinte) {
            $empreinte = trim((string) $empreinte);
            $adresses[$empreinte] ??= AdresseParEmpreinteCrm::trouver($ws, $empreinte) ?? throw new \RuntimeException('Adresse d’origine introuvable.');
        }
        $sirens = array_values(array_unique(array_filter([...$this->effets->entreprises($ws, $l), ...$inscriptions->pluck('siren')->map(static fn ($s): string => trim((string) $s))->all()])));

        $statut = app(StatutOpposition::class);
        $personnes = array_map(static fn (string $a): array => ['email' => $a, 'siren' => null], $adresses);
        if (self::uneOpposee($statut->pourLignes($ws, $personnes, sansRebondsDurs: true))) {
            return 'personne_opposee';
        }
        if (self::uneOpposee($statut->pourLignes($ws, array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], $sirens))) || NePasDemarcher::exclues($ws, $sirens) !== []) {
            return 'organisation_ecartee';
        }

        return $statut->rebondsDurs($adresses) === [] ? null : 'adresse_fermee';
    }

    /** @param  array<int|string, array{opposee: bool, motifs: list<string>}>  $statuts */
    private static function uneOpposee(array $statuts): bool
    {
        return in_array(true, array_column($statuts, 'opposee'), true);
    }
}
