<?php

namespace App\Crm\SuiviBoites;

use App\Envoi\Imap\LecteurBoiteWebklex;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;

/**
 * Le dossier des messages envoyés d'UNE boîte, en LECTURE SEULE sur le fil : LIST, EXAMINE (jamais SELECT), UID SEARCH, UID FETCH de la taille, de la
 * date et de BODY.PEEK[HEADER] ; BODY.PEEK[] seulement par {@see self::texte()}. Aucun STORE, COPY, MOVE, EXPUNGE ni APPEND : rien n'est marqué lu.
 * Même bibliothèque que {@see LecteurBoiteWebklex} (relève des boîtes d'envoi), qui, lui, télécharge chaque message entier.
 * Toute erreur sort en {@see PanneBoite} ou {@see MotDePasseRefuse}, SANS l'exception d'origine : elle peut citer la commande de connexion.
 */
final class LecteurEnvoyes
{
    /** Délai réseau (secondes), connexion et lecture. */
    public const DELAI_SECONDES = 10;

    /** À défaut du drapeau « \Sent » : les noms connus chez Gmail et Zoho. */
    private const NOMS = ['[Gmail]/Sent Mail', '[Gmail]/Messages envoy&AOk-s', '[Google Mail]/Sent Mail', 'Sent', 'Sent Items', 'Sent Messages'];

    /** Refus passagers du fournisseur, à ne pas prendre pour un mauvais mot de passe. */
    private const PASSAGER = '/UNAVAILABLE|INUSE|\bLIMIT\b|OVERQUOTA|too many|try again|temporar|\bBYE\b/i';

    private ?ImapProtocol $protocole = null;

    private ?Config $config = null;

    /** @param  ?Closure(): ImapProtocol  $fabrique  faux protocole (tests) ; null = le vrai, certificat toujours vérifié */
    public function __construct(private readonly AccesSuivi $acces, private readonly ?Closure $fabrique = null) {}

    /** @return array{dossier: string, uid_validity: int} */
    public function ouvrir(): array
    {
        return $this->proteger(function (): array {
            if (! isset(HotesSuivis::LISTE[$this->acces->hote])) {
                throw new PanneBoite('Hôte hors liste.');
            }
            $p = $this->fabrique !== null ? ($this->fabrique)() : self::protocoleReel($this->config());
            $p->setConnectionTimeout(self::DELAI_SECONDES);
            $p->connect($this->acces->hote, HotesSuivis::PORT);
            try {
                $p->login($this->acces->adresse, $this->acces->motDePasse);
            } catch (ImapServerErrorException $e) {
                throw preg_match(self::PASSAGER, $e->getMessage()) === 1 ? new PanneBoite('Connexion momentanément impossible.') : new MotDePasseRefuse('Mot de passe refusé.');
            }
            $this->protocole = $p;
            $dossier = $this->dossierEnvoyes($p);
            $validite = $p->examineFolder($dossier)->data()['uidvalidity'] ?? null;
            if (! is_int($validite)) {
                throw new PanneBoite('Dossier illisible.');
            }

            return ['dossier' => $dossier, 'uid_validity' => $validite];
        });
    }

    public static function protocoleReel(Config $config): ImapProtocol
    {
        return new ImapProtocol($config, true, 'ssl');
    }

    /**
     * Les messages suivants, au plus $limite, par UID croissant. Un message aux en-têtes illisibles est sauté.
     *
     * @return array{messages: list<MessageEnvoye>, dernier_uid: int, suite: bool}
     */
    public function lire(int $uidApres, DateTimeImmutable $depuis, int $limite): array
    {
        return $this->proteger(function () use ($uidApres, $depuis, $limite): array {
            // Le jour en heure universelle : après minuit à Paris, celui de Paris écarterait des messages encore dans la période.
            $jour = $depuis->setTimezone(new DateTimeZone('UTC'))->format('d-M-Y');
            $trouves = $this->ouvert()->search(['UID', ($uidApres + 1) . ':*', 'SINCE', $jour], IMAP::ST_UID)->data();
            // « n:* » rend toujours le dernier message, même plus ancien que n.
            $uids = array_values(array_unique(array_filter(array_map(intval(...), array_filter((array) $trouves, is_numeric(...))), static fn (int $u): bool => $u > $uidApres)));
            sort($uids);
            $page = array_slice($uids, 0, $limite);
            if ($page === []) {
                return ['messages' => [], 'dernier_uid' => $uidApres, 'suite' => false];
            }
            $mesures = (array) $this->ouvert()->fetch(['RFC822.SIZE', 'INTERNALDATE'], $page, null, IMAP::ST_UID)->data();
            $entetes = (array) $this->ouvert()->fetch(['UID', 'BODY.PEEK[HEADER]'], $page, null, IMAP::ST_UID)->data();
            $messages = [];
            foreach ($page as $uid) {
                $brut = $entetes[$uid]['BODY[HEADER]'] ?? null;
                $m = is_string($brut) ? $this->message($uid, $brut, (array) ($mesures[$uid] ?? [])) : null;
                if ($m !== null && $m->partiLe >= $depuis) {
                    $messages[] = $m;
                }
            }

            return ['messages' => $messages, 'dernier_uid' => $page[count($page) - 1], 'suite' => count($uids) > $limite];
        });
    }

    /** Le texte de l'auteur, sans citation. Vide si le message est trop lourd (pièces jointes) ou illisible. */
    public function texte(MessageEnvoye $m): string
    {
        if ($m->taille === null || $m->taille > LecteurBoiteWebklex::MAX_OCTETS) {
            return '';
        }
        $brut = $this->proteger(fn (): mixed => ((array) $this->ouvert()->fetch(['UID', 'BODY.PEEK[]'], [$m->uid], null, IMAP::ST_UID)->data())[$m->uid]['BODY[]'] ?? null);
        try {
            $message = is_string($brut) ? Message::fromString($brut, $this->config()) : null;

            return $message === null ? '' : SansCitation::garder($message->getTextBody(), $message->getHTMLBody());
        } catch (\Exception) {
            return '';
        }
    }

    public function fermer(): void
    {
        try {
            $this->protocole?->logout();
        } catch (Throwable) {
            // La lecture est finie : une fermeture ratée ne change rien.
        }
        $this->protocole = null;
    }

    private function dossierEnvoyes(ImapProtocol $p): string
    {
        $dossiers = (array) $p->folders('', '*')->data();
        foreach ($dossiers as $nom => $d) {
            if (in_array('\sent', array_map(static fn (mixed $f): string => strtolower((string) $f), (array) ($d['flags'] ?? [])), true)) {
                return (string) $nom;
            }
        }
        foreach (self::NOMS as $nom) {
            if (isset($dossiers[$nom])) {
                return $nom;
            }
        }
        throw new PanneBoite('Dossier des messages envoyés introuvable.');
    }

    /** @param  array<int|string, mixed>  $mesures */
    private function message(int $uid, string $brut, array $mesures): ?MessageEnvoye
    {
        try {
            $m = Message::fromString(rtrim($brut) . "\r\n\r\n", $this->config());
            $adresses = [];
            foreach ([$m->getTo(), $m->getCc(), $m->getBcc()] as $champ) {
                foreach ($champ->toArray() as $a) {
                    $adresse = strtolower(trim((string) ($a->mail ?? '')));
                    if (filter_var($adresse, FILTER_VALIDATE_EMAIL) !== false) {
                        $adresses[$adresse] = $adresse;
                    }
                }
            }
            $id = trim((string) $m->getMessageId(), " \t\r\n<>");
            $taille = $mesures['RFC822.SIZE'] ?? null;

            return new MessageEnvoye(
                $uid,
                $id !== '' ? $id : 'sans-id:' . hash('sha256', $brut),
                array_values($adresses),
                self::objet((string) $m->getSubject()),
                self::date($brut, LecteurBoiteWebklex::dateInterne($mesures)),
                is_numeric($taille) ? (int) $taille : null,
            );
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * La bibliothèque rend l'objet déjà décodé si l'extension `imap` est là, encore codé (« =?UTF-8?Q?…?= ») sinon. Seuls les morceaux codés sont
     * donc décodés : redécoder un texte lisible en effacerait les accents.
     */
    private static function objet(string $brut): string
    {
        $lu = preg_replace_callback(
            '/=\?[^?\s]+\?[BQ]\?[^?]*\?=(?:\s+=\?[^?\s]+\?[BQ]\?[^?]*\?=)*/i',
            static fn (array $m): string => @iconv_mime_decode($m[0], ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $m[0],
            $brut,
        ) ?? $brut;

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($lu, 'UTF-8'))), 0, 998);
    }

    /** La date écrite par l'expéditeur ; absente, illisible ou future : celle du serveur, à défaut maintenant. */
    private static function date(string $brut, ?DateTimeImmutable $serveur): DateTimeImmutable
    {
        $maintenant = now()->toDateTimeImmutable();
        $dates = [$serveur];
        if (preg_match('/^Date:[ \t]*([^\r\n]+(?:\r?\n[ \t]+[^\r\n]+)*)/mi', $brut, $g) === 1) {
            $lue = strtotime((string) preg_replace('/\([^)]*\)/', '', $g[1]));
            array_unshift($dates, $lue === false ? null : (new DateTimeImmutable('@' . $lue)));
        }
        foreach ($dates as $d) {
            if ($d !== null && $d <= $maintenant) {
                return $d;
            }
        }

        return $maintenant;
    }

    private function ouvert(): ImapProtocol
    {
        return $this->protocole ?? throw new PanneBoite('Boîte non ouverte.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     */
    private function proteger(Closure $f): mixed
    {
        try {
            return $f();
        } catch (PanneBoite|MotDePasseRefuse $e) {
            throw $e;
        } catch (\Exception) { // une `Error` (défaut du code) ne se déguise pas en panne de la boîte
            $this->protocole = null;
        }
        throw new PanneBoite('La boîte ne répond pas.');
    }

    private function config(): Config
    {
        return $this->config ??= Config::make();
    }
}
