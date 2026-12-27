<?php

namespace App\Envoi\Imap;

use App\Envoi\Temoins\DossierVerifiable;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;

/**
 * Lecteur IMAP RÉEL (webklex/php-imap, 100 % PHP : pas d'extension `imap`). BOÎTE EN LECTURE SEULE,
 * sur le fil :
 *  - `EXAMINE` (jamais `SELECT`) : le dossier est ouvert en lecture seule ;
 *  - `UID SEARCH` pour les UID, `UID FETCH (RFC822.SIZE INTERNALDATE)` pour la taille et la date,
 *    `UID FETCH (UID BODY.PEEK[])` pour le message : `BODY.PEEK[]` ne pose jamais `\Seen`
 *    (jamais `RFC822`, `BODY[]` ni `parseBody()` en ligne) ;
 *  - aucun `STORE`, `COPY`, `MOVE`, `EXPUNGE`, `APPEND`, aucun drapeau posé ou retiré ;
 *  - le message est construit EN MÉMOIRE avec `Message::fromString` ; aucune pièce jointe n'est enregistrée.
 * Le test `ReleveImapAuditTest` le PROUVE en enregistrant les commandes envoyées à un faux serveur.
 *
 * PANNE ≠ ILLISIBLE : une panne (réseau, protocole IMAP) est une EXCEPTION relancée telle quelle ; le message
 * sera relu au prochain passage et le curseur n'avance pas. Seul un message dont le MIME est réellement
 * illisible (analyse locale d'un texte DÉJÀ téléchargé) est écarté (« à rattacher », sans effet).
 *
 * Les identifiants ne sont JAMAIS dans le dépôt : `$parametres` vient du gestionnaire de secrets. TLS vérifié
 * toujours. Lecture bornée : `RFC822.SIZE` d'abord, seuil MAX_OCTETS, lot limité.
 */
final class LecteurBoiteWebklex implements DossierVerifiable, LecteurBoite
{
    /** Au-delà : message écarté (« à rattacher », sans effet), jamais téléchargé. */
    public const MAX_OCTETS = 262_144;

    /** Objet gardé, en caractères : au-delà (message fabriqué), le reste n'est pas lu. */
    private const OBJET_MAX = 2000;

    /** Délai réseau (secondes) : connexion ET lecture du flux (un seul réglage dans la bibliothèque). */
    public const DELAI_RESEAU_SECONDES = 15;

    /** Chiffrement imposé : aucun paramètre ne permet de l'affaiblir. */
    private const CHIFFREMENTS = ['ssl', 'tls', 'starttls'];

    private ?ImapProtocol $protocole = null;

    private bool $examine = false;

    private ?Config $config = null;

    /** @var list<array{nom: string, separateur: ?string, drapeaux: list<string>}>|null liste des dossiers, demandée une fois */
    private ?array $liste = null;

    /**
     * @param  array{host: string, port?: int, encryption?: string, username: string, password: string}  $parametres
     * @param  string  $boite  identifiant de la boîte servie : toute autre demande est refusée
     * @param  ?Closure(): ImapProtocol  $fabrique  protocole (tests : faux serveur sur le fil ; défaut : réel)
     */
    public function __construct(
        #[SensitiveParameter]
        private readonly array $parametres,
        private readonly string $boite,
        private readonly string $dossier = 'INBOX',
        private readonly ?Closure $fabrique = null,
    ) {
        if (! in_array($parametres['encryption'] ?? 'ssl', self::CHIFFREMENTS, true)) {
            throw new InvalidArgumentException('Chiffrement IMAP imposé : ssl, tls ou starttls.');
        }
    }

    public function dossiersCorrespondants(): array
    {
        $cherche = self::comparable($this->dossier, '/');
        $noms = [];
        foreach ($this->listeDesDossiers() as $d) {
            $lisible = array_intersect($d['drapeaux'], ['\noselect', '\nonexistent']) === [];
            if ($lisible && self::comparable($d['nom'], $d['separateur']) === $cherche) {
                $noms[] = $d['nom'];
            }
        }

        return $noms;
    }

    public function dossiersMarquesIndesirables(): array
    {
        return array_column(array_filter($this->listeDesDossiers(), static fn (array $d): bool => in_array('\junk', $d['drapeaux'], true)), 'nom');
    }

    /**
     * Webklex n'a aucune exception propre au « dossier inexistant » : on demande la LISTE. Il saute sans rien dire les lignes
     * qu'il ne comprend pas, donc on les relit nous-mêmes : UNE ligne `* LIST` incomprise est une panne.
     *
     * @return list<array{nom: string, separateur: ?string, drapeaux: list<string>}>
     */
    private function listeDesDossiers(): array
    {
        return $this->liste ??= $this->protege(function (): array {
            $recu = implode('', array_filter($this->protocole()->folders('', '*')->getResponse(), 'is_string'));
            $dossiers = [];
            $i = 0;
            while ($i < strlen($recu)) {
                $fin = strpos($recu, "\n", $i);
                $fin = $fin === false ? strlen($recu) : $fin + 1;
                $ligne = substr($recu, $i, $fin - $i);
                $i = $fin;
                if (strncasecmp($ligne, '* LIST', 6) !== 0) {
                    continue;
                }
                if (preg_match('/^\* LIST \(([^()]*)\) (NIL|"(?:\\\\.|[^"\\\\])") (?:"((?:\\\\.|[^"\\\\\r\n])*)"|\{(\d+)\+?\}|([^\s"(){}]+))\r?\n$/i', $ligne, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
                    throw new RuntimeException('Ligne de liste des dossiers incomprise.');
                }
                if ($m[4] !== null) { // littéral : le nom occupe les octets qui suivent
                    $nom = substr($recu, $i, (int) $m[4]);
                    $reste = strpos($recu, "\n", $i + (int) $m[4]);
                    if (strlen($nom) !== (int) $m[4] || $reste === false || trim(substr($recu, $i + (int) $m[4], $reste - $i - (int) $m[4])) !== '') {
                        throw new RuntimeException('Ligne de liste des dossiers incomprise.');
                    }
                    $i = $reste + 1;
                } else {
                    $nom = $m[3] !== null ? stripslashes($m[3]) : (string) $m[5];
                }
                $dossiers[] = [
                    'nom' => $nom,
                    'separateur' => strtoupper((string) $m[2]) === 'NIL' ? null : stripslashes(substr((string) $m[2], 1, -1)),
                    'drapeaux' => array_values(array_filter(explode(' ', strtolower((string) $m[1])))),
                ];
            }

            return $dossiers;
        });
    }

    /** Dernier segment, décodé (UTF-7 IMAP, sauf nom déjà en UTF-8), sans accents ni casse. */
    private static function comparable(string $nom, ?string $separateur): string
    {
        if (mb_check_encoding($nom, 'ASCII')) {
            $nom = (string) mb_convert_encoding($nom, 'UTF-8', 'UTF7-IMAP');
        }
        if ($separateur !== null && $separateur !== '') {
            $segments = explode($separateur, $nom);
            $nom = $segments[count($segments) - 1];
        }

        return mb_strtolower(Str::ascii($nom));
    }

    public function uidValidity(string $boite): int
    {
        $this->verifier($boite);

        return $this->protege(function (): int {
            $valeur = $this->examiner()['uidvalidity'] ?? null;
            if (! is_int($valeur)) {
                throw new RuntimeException('UIDVALIDITY introuvable.');
            }

            return $valeur;
        });
    }

    public function lire(string $boite, int $uidApres, ?DateTimeImmutable $depuis = null, int $limite = ReleveImap::LIMITE_LOT): LotBoite
    {
        $this->verifier($boite);

        // Toute exception de cette zone est TECHNIQUE (réseau, protocole) : elle remonte, rien n'est écarté.
        return $this->protege(function () use ($uidApres, $depuis, $limite): LotBoite {
            if (! $this->examine) {
                $this->examiner();
            }
            // 1) UID bruts au-delà du curseur (« UID n:* » renvoie toujours le dernier message, même plus ancien).
            $reponse = $this->protocole()->search(['UID', ($uidApres + 1) . ':*'], IMAP::ST_UID);
            $ids = $reponse->data();
            $uids = [];
            foreach (is_array($ids) ? $ids : [] as $id) {
                if (is_numeric($id) && (int) $id > $uidApres) {
                    $uids[(int) $id] = (int) $id;
                }
            }
            sort($uids);
            if ($uids === []) {
                return new LotBoite([], $uidApres, false);
            }
            $page = array_slice($uids, 0, $limite);
            $suite = count($uids) > $limite;

            // 2) RFC822.SIZE et INTERNALDATE d'abord, en UNE requête.
            $meta = $this->taillesEtDates($page);

            $messages = [];
            foreach ($page as $uid) {
                if (! isset($meta[$uid])) {
                    continue; // disparu entre la recherche et la lecture : rien à lire
                }
                // Date inconnue : jamais « récente » (sinon le délai de grâce bloquerait la boîte sans fin, D1 § 5.3).
                $recuLe = $meta[$uid]['date'] ?? CarbonImmutable::now('UTC')->subSeconds(ReleveImap::DELAI_GRACE_SECONDES + 1);
                if ($depuis !== null && $recuLe < $depuis) {
                    continue; // filtré APRÈS la pagination sur les UID bruts
                }
                $taille = $meta[$uid]['taille'];
                if ($taille === null || $taille > self::MAX_OCTETS) {
                    $messages[] = new MessageBrut($uid, null, null, [], '', $recuLe, '', '', [], null, null, null, 'taille', hash('sha256', 'taille:' . ($taille ?? 'inconnue') . '|' . $recuLe->format('c')));

                    continue;
                }
                $brut = $this->telecharger($uid);
                if ($brut !== null) {
                    $messages[] = $this->lireUn($uid, $recuLe, $brut);
                }
            }

            return new LotBoite($messages, $page[count($page) - 1], $suite);
        });
    }

    /** `BODY.PEEK[]` : le message entier, SANS poser le drapeau « lu ». Null si le message a disparu. */
    private function telecharger(int $uid): ?string
    {
        $reponse = $this->protocole()->fetch(['UID', 'BODY.PEEK[]'], [$uid], null, IMAP::ST_UID);
        $donnees = $reponse->data();
        $brut = is_array($donnees) ? ($donnees[$uid]['BODY[]'] ?? null) : null;

        return is_string($brut) ? $brut : null;
    }

    /**
     * Analyse LOCALE d'un message déjà téléchargé : aucune panne réseau possible ici. Une exception = message
     * réellement illisible (MIME invalide) → écarté ; un échec de regex → STOP par prudence (jamais « humain »).
     */
    private function lireUn(int $uid, DateTimeImmutable $recuLe, string $brut): MessageBrut
    {
        $empreinte = hash('sha256', $brut);
        try {
            $message = Message::fromString($brut, $this->config());
            $expediteur = self::texte($message->getFrom());
            $messageId = self::texte($message->getMessageId());
            if ($expediteur === null && $messageId === null) {
                return self::ecarte($uid, $recuLe, 'illisible', $empreinte);
            }
            $entete = (string) ($message->getHeader()->raw ?? '');
            $references = array_values(array_filter(Pcre::decouper('/[\s,]+/', trim(self::texte($message->getReferences()) ?? '')), static fn (string $r): bool => $r !== ''));
            $sujetRecu = self::objetBrut($entete);
            // Accents mal encodés : `mb_substr` les remplacerait par « ? » et le contrôle UTF-8 du classement ne les verrait plus.
            $sujetRecu = mb_check_encoding($sujetRecu, 'UTF-8') ? mb_substr($sujetRecu, 0, self::OBJET_MAX) : substr($sujetRecu, 0, self::OBJET_MAX);
            $sujet = self::decoder($sujetRecu);
            try {
                $enTetes = AnalyseDsn::enTetes($entete);
                $dsn = ['statut' => null, 'messageId' => null, 'destinataire' => null];
                if (AnalyseDsn::estRapport($enTetes['content-type'] ?? '')) {
                    // Pièces lues EN MÉMOIRE seulement pour le rapport ; aucune n'est jamais enregistrée.
                    $contenu = '';
                    foreach ($message->getAttachments() as $piece) {
                        $contenu .= "\n" . mb_substr((string) $piece->getContent(), 0, ExtraitTexte::LIMITE * 4);
                    }
                    $dsn = AnalyseDsn::pourContenu($enTetes['content-type'], $contenu . "\n" . $message->getTextBody());
                }
                $arf = ['type' => null, 'destinataire' => null, 'messageId' => null, 'adresses' => []];
                if (AnalyseArf::estRapport($enTetes['content-type'] ?? '')) {
                    $contenuArf = '';
                    foreach ($message->getAttachments() as $piece) {
                        $contenuArf .= "\n" . mb_substr((string) $piece->getContent(), 0, ExtraitTexte::LIMITE * 4);
                    }
                    $arf = AnalyseArf::depuisBrut($contenuArf . "\n" . $message->getTextBody());
                    $arf['type'] ??= 'illisible'; // rapport ARF sans type lisible : « à rattacher », jamais une plainte devinée
                }
                $corps = ExtraitTexte::choisir($message->getTextBody(), $message->getHTMLBody());
            } catch (EchecAnalyse) {
                // RÈGLE DE FER : un ARF dont l'analyse échoue ne doit JAMAIS retomber sur « STOP par prudence » (opposition
                // via In-Reply-To, sans VERP signé) : type « illisible » => « à rattacher », aucun effet.
                $typeArf = self::estRapportArf($entete) ? 'illisible' : null;

                return new MessageBrut($uid, $messageId, self::texte($message->getInReplyTo()), $references, $expediteur ?? '', $recuLe, $sujet, '', [], null, null, null, null, $empreinte, true, $typeArf);
            }

            return new MessageBrut(
                $uid,
                $messageId,
                self::texte($message->getInReplyTo()),
                $references,
                $expediteur ?? '',
                $recuLe,
                $sujet,
                $corps,
                $enTetes,
                $dsn['statut'],
                $dsn['messageId'] ?? $arf['messageId'],
                $dsn['destinataire'],
                null,
                $empreinte,
                false,
                $arf['type'],
                $arf['destinataire'],
                [...AnalyseArf::adressesDesEnTetes($enTetes), ...$arf['adresses']],
                $sujet !== $sujetRecu,
                ExtraitTexte::liens($message->getHTMLBody()),
            );
        } catch (EchecAnalyse) {
            return new MessageBrut($uid, null, null, [], '', $recuLe, '', '', [], null, null, null, null, $empreinte, true);
        } catch (Exception) { // MIME invalide ; une `Error` (bug) ne doit JAMAIS se déguiser en « illisible »
            return self::ecarte($uid, $recuLe, 'illisible', $empreinte);
        }
    }

    /** Content-Type d'un rapport ARF, lu SANS PCRE-lourd ni exception (l'analyse a déjà échoué). */
    private static function estRapportArf(string $entete): bool
    {
        try {
            return AnalyseArf::estRapport(AnalyseDsn::enTetes($entete)['content-type'] ?? '');
        } catch (EchecAnalyse) {
            return preg_match('/^content-type:[^\r\n]*report-type\s*=\s*"?feedback-report/im', $entete) !== 0; // erreur PCRE => prudence : illisible
        }
    }

    private static function ecarte(int $uid, DateTimeImmutable $recuLe, string $raison, string $empreinte): MessageBrut
    {
        return new MessageBrut($uid, null, null, [], '', $recuLe, '', '', [], null, null, null, $raison, $empreinte);
    }

    /**
     * @param  list<int>  $uids
     * @return array<int, array{taille: ?int, date: ?DateTimeImmutable}>
     */
    private function taillesEtDates(array $uids): array
    {
        $reponse = $this->protocole()->fetch(['RFC822.SIZE', 'INTERNALDATE'], $uids, null, IMAP::ST_UID);
        $donnees = $reponse->data();
        if (! is_array($donnees)) {
            throw new RuntimeException('RFC822.SIZE illisible : relève suspendue.'); // bruyant, pas de silence
        }
        $sortie = [];
        foreach ($donnees as $uid => $valeurs) {
            $valeurs = is_array($valeurs) ? $valeurs : [];
            $taille = $valeurs['RFC822.SIZE'] ?? null;
            $date = self::dateInterne($valeurs);
            $sortie[(int) $uid] = ['taille' => is_numeric($taille) ? (int) $taille : null, 'date' => $date];
        }

        return $sortie;
    }

    /**
     * INTERNALDATE (« 02-Dec-2026 10:00:00 +0000 »). Piège de webklex : il découpe la chaîne entre guillemets
     * aux espaces (jour, puis heure => fuseau) ; on la recompose. Null si illisible (jamais d'exception).
     *
     * @param  array<int|string, mixed>  $valeurs
     */
    public static function dateInterne(array $valeurs): ?DateTimeImmutable
    {
        $brut = $valeurs['INTERNALDATE'] ?? null;
        if (! is_string($brut)) {
            return null;
        }
        $texte = trim($brut, '"');
        if (! str_contains($texte, ' ')) {
            $cles = array_keys($valeurs);
            $i = array_search('INTERNALDATE', $cles, true);
            $heure = $i === false ? null : ($cles[$i + 1] ?? null);
            if (is_string($heure) && preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $heure) === 1) {
                $texte .= ' ' . $heure . ' ' . trim((string) $valeurs[$heure], '"');
            }
        }
        try {
            return (new DateTimeImmutable($texte))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function examiner(): array
    {
        $reponse = $this->protocole()->examineFolder($this->dossier); // EXAMINE : lecture seule
        if ($reponse->getErrors() !== []) {
            throw new RuntimeException('Dossier non ouvert.'); // la bibliothèque ne lève rien sur un refus
        }
        $etat = $reponse->data();
        $this->examine = true;

        return is_array($etat) ? $etat : [];
    }

    private function verifier(string $boite): void
    {
        if ($boite !== $this->boite) {
            throw new InvalidArgumentException('Boîte inattendue : ce lecteur ne sert qu\'une boîte.');
        }
    }

    /**
     * Toute exception technique ferme la connexion (la prochaine lecture se reconnecte) et REMONTE.
     *
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     */
    private function protege(Closure $f): mixed
    {
        try {
            return $f();
        } catch (Throwable $e) {
            $this->protocole = null;
            $this->examine = false;
            throw $e;
        }
    }

    private function protocole(): ImapProtocol
    {
        if ($this->protocole === null) {
            $p = $this->fabrique !== null
                ? ($this->fabrique)()
                : new ImapProtocol($this->config(), true, $this->parametres['encryption'] ?? 'ssl'); // validation du certificat : toujours
            // Délai de la bibliothèque : UN seul réglage, appliqué à la connexion ET à la lecture du flux
            // (`createStream` de la bibliothèque). Pas de délai de lecture distinct.
            $p->setConnectionTimeout(self::DELAI_RESEAU_SECONDES);
            $p->connect($this->parametres['host'], $this->parametres['port'] ?? 993);
            $p->login($this->parametres['username'], $this->parametres['password']);
            $this->protocole = $p;
        }

        return $this->protocole;
    }

    private function config(): Config
    {
        return $this->config ??= Config::make();
    }

    /**
     * L'objet tel qu'il a été envoyé, lignes dépliées. Lu dans l'en-tête brut : `getSubject()` le rend décodé ou non selon que l'extension PHP
     * `imap` est installée (elle l'est sur la CI, pas en production), et l'on ne saurait plus s'il était encodé.
     */
    private static function objetBrut(string $entete): string
    {
        $objet = Pcre::groupes('/^subject:([^\r\n]*+(?:\r?\n[ \t][^\r\n]*+)*+)/mi', $entete)[0] ?? '';

        return trim(Pcre::remplacer('/\r?\n[ \t]+/', ' ', $objet));
    }

    /** Mots encodés (RFC 2047, `=?UTF-8?Q?…?=`) de l'objet. Le reste, et l'indécodable, sont gardés. */
    private static function decoder(string $sujet): string
    {
        $mot = '=\?[^?\s]{1,60}\?[bq]\?[^?]*\?=';

        return trim(Pcre::remplacerPar("/{$mot}(?:\s*{$mot})*/i", static function (array $m): string {
            $lu = @iconv_mime_decode($m[0], 0, 'UTF-8');

            return is_string($lu) && trim($lu) !== '' ? $lu : $m[0];
        }, $sujet));
    }

    private static function texte(mixed $attribut): ?string
    {
        $t = trim((string) $attribut);

        return $t === '' ? null : $t;
    }
}
