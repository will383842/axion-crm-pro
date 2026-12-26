<?php

namespace App\Support;

use App\Http\Middleware\EspaceApporteurEteint;
use PDOException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;

/** Filtres Sentry (appelables statiques : la config reste sérialisable par `config:cache`). */
final class SentryFiltre
{
    /** Les traces de commande des témoins ne partent jamais chez Sentry (défense en profondeur : aucune adresse n'y entre). */
    public static function avantBreadcrumb(Breadcrumb $breadcrumb): ?Breadcrumb
    {
        if ($breadcrumb->getCategory() === 'artisan.command' && str_contains($breadcrumb->getMessage() ?? '', 'envoi:temoin')) {
            return null;
        }

        return $breadcrumb;
    }

    /**
     * R05 : pour toute route /envoi/*, la chaîne de requête (et les données, cookies) ne part jamais chez Sentry.
     * « Puis-je écrire à… ? » passe l'adresse dans le corps (POST), mais l'ancien appel GET ?adresse= doit rester sans fuite.
     */
    public static function avantEnvoi(Event $event, ?EventHint $hint = null): Event
    {
        self::masquerErreurSql($event);
        $req = $event->getRequest();
        $url = (string) ($req['url'] ?? '');
        $chemin = ltrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
        if (EspaceApporteurEteint::vise($chemin)) {
            return self::sansContenu($event, $url);
        }
        // Le lien d'un dossier RGPD porte son secret dans l'adresse : elle ne part jamais.
        if (preg_match('#(^|/)rgpd/export/#', $chemin) === 1) {
            $event->setRequest(['url' => '/api/v1/rgpd/export/{token}'] + array_intersect_key($req, ['method' => true]));

            return $event;
        }
        if (! preg_match('#/envoi(/|\?|$)#', (string) parse_url($url, PHP_URL_PATH))) {
            return $event;
        }
        $req['url'] = explode('?', $url, 2)[0];
        unset($req['query_string'], $req['data'], $req['cookies']);
        $event->setRequest($req);
        $event->setExtra([]);
        // Le message d'une exception SQL contient les paramètres (donc une adresse) : on masque toute adresse dans les valeurs.
        $event->setExceptions(array_map(static function (ExceptionDataBag $b): ExceptionDataBag {
            $b->setValue((string) preg_replace('/[^\s@\'"]+@[^\s@\'")]+/', '[adresse]', $b->getValue()));

            return $b;
        }, $event->getExceptions()));

        return $event;
    }

    /** Une erreur de la base recopie ses valeurs, et l'exception qui l'enveloppe peut les reprendre : toute la chaîne ne garde que le code. */
    private static function masquerErreurSql(Event $event): void
    {
        $codes = [];
        foreach ($event->getExceptions() as $exception) {
            if (is_a($exception->getType(), PDOException::class, true)) {
                $codes[] = preg_match('/SQLSTATE\[(\w{5})\]/', $exception->getValue(), $m) === 1 ? $m[1] : 'inconnu';
            }
        }
        foreach ($codes === [] ? [] : $event->getExceptions() as $exception) {
            $exception->setValue('[masqué] SQLSTATE ' . $codes[0]);
        }
    }

    /** Canal « espace apporteur » : ni corps, ni adresse exacte, ni message d'erreur (il recopierait un SIRET ou un critère). */
    private static function sansContenu(Event $event, string $url): Event
    {
        $origine = explode('/', $url, 4);
        $event->setRequest(['url' => implode('/', array_slice($origine, 0, 3)) . '/' . EspaceApporteurEteint::PREFIXE]
            + array_intersect_key($event->getRequest(), ['method' => true]));
        $event->setExtra([]);
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue('[masqué]');
        }

        return $event;
    }
}
