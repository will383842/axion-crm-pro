<?php

namespace App\Envoi\Desinscription;

use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pages publiques de désinscription. Le jeton signé EST l'autorisation.
 *
 *  - GET  : une page, UN bouton, AUCUNE écriture (un robot qui précharge le
 *           lien ne crée aucune opposition).
 *  - POST : l'opposition (bouton), ou « one-click » RFC 8058 (corps
 *           `List-Unsubscribe=One-Click`, réponse vide).
 *  - Le GET et le POST acceptent un jeton signé mais échu (le GET n'écrit rien, l'opposition est un droit).
 *  - Tout jeton refusé (forme, signature, inconnu) reçoit LA MÊME
 *    réponse 404 : rien ne permet de distinguer les causes.
 *
 * Page sans suivi : pas de cookie, pas de script, pas d'image, pas de
 * ressource distante, rien qui mesure une ouverture.
 */
final class DesinscriptionController
{
    public function page(Request $request, string $jeton): Response
    {
        $verifie = $this->verifier($request, $jeton);
        if ($verifie === null || ! InscriptionsEnvoi::existe($verifie['workspace_id'], $verifie['reference'])) {
            return $this->refus();
        }
        $action = e('/desinscription/' . $jeton);

        return $this->html(200, $this->gabarit(
            'Se désinscrire',
            '<h1>Se désinscrire</h1>'
            . '<p>Vous ne recevrez plus de message de notre part.</p>'
            . $this->entreprise($verifie)
            . '<form method="post" action="' . $action . '"><button type="submit">Confirmer la désinscription</button></form>',
        ));
    }

    public function confirmer(Request $request, string $jeton, EnregistrerOpposition $opposition): Response
    {
        // Jeton signé mais échu : accepté. Se désinscrire ne coûte rien, et refuser un
        // lien ancien (message vieux de deux ans) serait un manquement au droit d'opposition.
        $verifie = $this->verifier($request, $jeton);
        if ($verifie === null) {
            return $this->refus();
        }
        $unClic = $request->input('List-Unsubscribe') === 'One-Click';
        // Limite LARGE par jeton (30/min), jamais un 429 : au-delà, si l'opposition est DÉJÀ acquise on répond
        // pareil sans rien écrire ; sinon elle est enregistrée (une opposition légitime n'est jamais bloquée).
        $cle = 'desinscription-post:' . hash('sha256', $jeton);
        RateLimiter::hit($cle, 60);
        if (RateLimiter::tooManyAttempts($cle, 30) && $opposition->dejaEnregistree($verifie['workspace_id'], $verifie['reference'])) {
            return $unClic ? $this->entetes(response('', 200)) : $this->confirmation($verifie);
        }
        $connu = $opposition->executer(
            $verifie['workspace_id'],
            $verifie['reference'],
            $unClic ? EnregistrerOpposition::CANAL_ONE_CLICK : EnregistrerOpposition::CANAL_PAGE,
        );
        if (! $connu) {
            return $this->refus();
        }
        // Adresse de repli (D6) : le SIREN de l'entreprise est opposé aussi. L'adresse l'est déjà ; une erreur ici remonte (500),
        // jamais une page de succès, et le nouveau clic (même lien) reprend l'écriture. Adresse ordinaire : rien ne change.
        (new OpposerAdresse($opposition))->pourReference($verifie['workspace_id'], $verifie['reference']);
        if ($unClic) {
            return $this->entetes(response('', 200));
        }

        return $this->confirmation($verifie);
    }

    /**
     * Lien d'une adresse générale (repli) : le refus vaut pour toute l'entreprise, la page le dit.
     *
     * @param  array{workspace_id: string, reference: string}  $verifie
     */
    private function entreprise(array $verifie): string
    {
        $repli = WorkspaceContext::run($verifie['workspace_id'], static fn (): bool => DB::table('envoi_liens_desinscription as l')
            ->join('envoi_inscriptions as i', fn ($j) => $j->on('i.workspace_id', '=', 'l.workspace_id')->on('i.empreinte_adresse', '=', 'l.empreinte_adresse'))
            ->where('l.workspace_id', $verifie['workspace_id'])->where('l.reference', $verifie['reference'])->where('i.repli_generique', true)->exists());

        return $repli ? '<p>Cela vaut pour toute votre entreprise.</p>' : '';
    }

    /**
     * Jeton signé (échu accepté) ET hôte admis pour l'espace du jeton ; sinon null, donc le même refus 404.
     *
     * @return array{workspace_id: string, reference: string}|null
     */
    private function verifier(Request $request, string $jeton): ?array
    {
        $verifie = JetonDesinscription::verifier($jeton, accepterEchu: true);

        return $verifie !== null && JetonDesinscription::hoteAccepte($request->getHost(), $verifie['workspace_id']) ? $verifie : null;
    }

    /** @param  array{workspace_id: string, reference: string}  $verifie */
    private function confirmation(array $verifie): Response
    {
        return $this->html(200, $this->gabarit(
            'Désinscription confirmée',
            '<h1>Désinscription confirmée</h1><p>Votre demande est enregistrée. Vous ne recevrez plus de message de notre part.</p>' . $this->entreprise($verifie),
        ));
    }

    private function refus(): Response
    {
        return $this->html(404, $this->gabarit(
            'Lien non valide',
            '<h1>Lien non valide</h1><p>Ce lien n’est pas valide ou a expiré.</p>'
            . '<p>Pour ne plus recevoir de message de notre part, répondez simplement à l’un de nos messages en demandant votre désinscription'
            . $this->contact() . '.</p>',
        ));
    }

    /**
     * Moyen de contact, JAMAIS vide : réglage dédié, sinon adresse d'expédition,
     * sinon la consigne de répondre au message. Aucune donnée de personne.
     */
    private function contact(): string
    {
        foreach ([config('envoi.contact_desinscription'), config('mail.from.address')] as $c) {
            $c = trim((string) $c);
            if ($c !== '') {
                return ' ou écrivez à ' . e($c);
            }
        }

        return ' (écrivez-nous à l’adresse qui figure dans le message que vous avez reçu)';
    }

    private function gabarit(string $titre, string $corps): string
    {
        return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . e($titre) . '</title>'
            . '<style>body{font-family:Manrope,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem;line-height:1.5;color:#1a1815;background:#faf8f3}'
            . 'main{background:#ffffff;border:1px solid #e6dcc4;border-radius:12px;padding:1.5rem}h1{margin-top:0;font-size:1.5rem;line-height:1.25}'
            . 'button{font:inherit;font-weight:700;min-height:48px;padding:.75rem 1.25rem;border:0;border-radius:8px;background:#b23f16;color:#ffffff;cursor:pointer}'
            . 'button:hover{background:#8c3010}button:focus{outline:3px solid #b23f16;outline-offset:2px}</style></head>'
            . '<body><main>' . $corps . '</main></body></html>';
    }

    private function html(int $statut, string $contenu): Response
    {
        return $this->entetes(response($contenu, $statut)->header('Content-Type', 'text/html; charset=UTF-8'));
    }

    private function entetes(Response $r): Response
    {
        return $r->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }
}
