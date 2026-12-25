<?php

namespace App\Envoi\Liens;

/**
 * ENV-L5B — contrôle DÉTERMINISTE des liens du message FINAL (celui qui partirait). Aucun réseau, aucun effet.
 * Un « lien » = ce qu'une messagerie peut rendre cliquable : `http(s)://…` (ou `https:/…`, `https:…`), `//hôte`, `www.…`,
 * un domaine nu SUIVI d'un chemin, une adresse IP. Un domaine nu sans chemin reste du texte, sauf raccourcisseur, traqueur ou
 * hôte listé (niveau 1 même nu). Les adresses e-mail sont ignorées. Le lien de désinscription (en-tête `List-Unsubscribe`) est exclu. Niveau 1 (`bloquants`) : jamais forçable. Niveau 2 (`forcables`) : forçable par
 * l'opérateur. Niveau 3 (`avertissements`) : signalé seulement.
 * Aucune interrogation ici : les hôtes listés viennent de la configuration ; la sonde et
 * la surveillance relèvent de `GardeLiens`, lien de désinscription compris.
 */
final class ControleurLiens
{
    private const RACCOURCISSEURS = ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'buff.ly', 'rebrand.ly', 'cutt.ly', 'lnkd.in', 'shorturl.at'];

    private const TRACEURS = [
        'mandrillapp.com', 'sendgrid.net', 'list-manage.com', 'mailchi.mp', 'hubspotlinks.com', 'mailtrack.io', 'mixmax.com', 'yesware.com',
    ];

    private const PREFIXES_TRACEURS = ['click.', 'clicks.', 'track.', 'tracking.', 'trk.', 'redirect.', 'email-tracking.'];

    /** Caractère d'un libellé de domaine (lettres accentuées et caractères invisibles compris : `hote()` normalise). */
    private const L = '[\p{L}\p{N}\p{M}\p{Cf}_-]';

    private const POINT = '[.\x{3002}\x{FF0E}\x{FF61}]';

    /** Ce qui peut suivre un début de lien. */
    private const X = '[^\s"\'<>()]';

    /** @var list<string> */
    private readonly array $hotesListes;

    private readonly string $sitePrincipal;

    /**
     * @param  list<string>  $hotesListes  hôtes signalés (liste de l'exploitant)
     */
    public function __construct(array $hotesListes = [], string $sitePrincipal = 'axion-ia.com')
    {
        $this->hotesListes = array_map(self::hote(...), $hotesListes);
        $this->sitePrincipal = self::hote($sitePrincipal);
    }

    /**
     * @param  array<string, string>  $variables  valeurs fusionnées : aucune ne doit produire un lien
     * @return array{bloquants: list<string>, forcables: list<string>, avertissements: list<string>, hotes: list<string>}
     */
    public function analyser(string $brut, string $domaineEnvoi, TypeCampagne $type, int $rang, array $variables = []): array
    {
        [$entetes, $corps] = array_pad(preg_split('/\r?\n\r?\n/', $brut, 2) ?: [$brut], 2, '');
        $entetes = (string) preg_replace('/\r?\n[ \t]+/', ' ', (string) $entetes);
        preg_match('/^List-Unsubscribe:\s*<(https?:[^>]+)>/mi', $entetes, $stop);
        $trouves = self::reperer(self::decoder($brut, (string) $corps));
        $liens = array_values(array_diff($trouves['liens'], [$stop[1] ?? '']));

        $bloquants = $forcables = $avertissements = $hotes = [];
        foreach ($variables as $nom => $valeur) {
            $dans = self::reperer($valeur);
            if ($dans['liens'] !== [] || array_filter($dans['nus'], fn (string $d) => $this->interdit(self::hote($d)) !== null) !== []) {
                $bloquants[] = MotifLien::Variable->texte($nom);
            }
        }
        foreach ($trouves['nus'] as $nu) {
            $motif = $this->interdit(self::hote($nu));
            if ($motif !== null) {
                $bloquants[] = $motif;
            }
        }
        foreach ($liens as $lien) {
            $hote = self::hote($lien);
            $hotes[$hote] = true;
            // Sans point, IPv6, IPv4 (dernier libellé numérique, comme le lit un navigateur) ou caractère encodé.
            if (! str_contains($hote, '.') || preg_match('/[%\[\]:]|(^|\.)(\d+|0x[0-9a-f]*)$/', $hote) === 1) {
                $bloquants[] = MotifLien::Illisible->texte($hote);
            } elseif (($motif = $this->interdit($hote)) !== null) {
                $bloquants[] = $motif;
            }
            if (self::parmi($hote, [$this->sitePrincipal])) {
                if ($type !== TypeCampagne::Clients) {
                    $forcables[] = MotifLien::SitePrincipal->texte($hote);
                }
            } elseif (! self::parmi($hote, [strtolower($domaineEnvoi)])) {
                $forcables[] = MotifLien::HorsDomaine->texte($hote);
            }
        }
        if ($liens !== [] && $rang === 1 && $type === TypeCampagne::ProspectionFroid) {
            $forcables[] = MotifLien::PremierMessage->texte();
        }
        if (count(array_unique($liens)) > 2) {
            $avertissements[] = 'Plus de deux liens dans le message.';
        }
        $hotes = array_keys($hotes);
        sort($hotes);

        return [
            'bloquants' => array_values(array_unique($bloquants)), 'forcables' => array_values(array_unique($forcables)),
            'avertissements' => $avertissements, 'hotes' => array_map('strval', $hotes),
        ];
    }

    /**
     * Hôtes portés par un message final, lien de désinscription COMPRIS, qu'il soit dans le corps ou seulement dans l'en-tête
     * `List-Unsubscribe` (c'est lui que la messagerie appelle).
     *
     * @return array{liens: list<string>, nus: list<string>, desinscription: list<string>}
     */
    public static function hotesDuMessage(string $brut): array
    {
        [$entetes, $corps] = array_pad(preg_split('/\r?\n\r?\n/', $brut, 2) ?: [$brut], 2, '');
        $entetes = (string) preg_replace('/\r?\n[ \t]+/', ' ', (string) $entetes);
        $desinscription = [];
        if (preg_match('/^List-Unsubscribe:(.*)$/mi', $entetes, $ligne) === 1) {
            preg_match_all('/<(https?:[^>]+)>/i', $ligne[1], $m);
            $desinscription = array_values(array_unique(array_map(self::hote(...), $m[1])));
        }
        $corps = self::hotesDuTexte(self::decoder($brut, (string) $corps));

        return ['liens' => array_values(array_unique([...$corps['liens'], ...$desinscription])), 'nus' => $corps['nus'], 'desinscription' => $desinscription];
    }

    /** @return array{liens: list<string>, nus: list<string>} */
    public static function hotesDuTexte(string $texte): array
    {
        return array_map(fn (array $l) => array_values(array_unique(array_map(self::hote(...), $l))), self::reperer($texte));
    }

    /** Gabarit dont chaque `{{nom|repli}}` prend son repli (ou `$valeur`) : le texte du message, sans lire aucune personne. */
    public static function avecReplis(string $gabarit, ?string $valeur = null): string
    {
        return (string) preg_replace_callback('/\{\{(.*?)\}\}/s', static fn (array $m): string => $valeur ?? trim(explode('|', $m[1], 2)[1] ?? ''), $gabarit);
    }

    private static function decoder(string $brut, string $corps): string
    {
        return html_entity_decode(stripos($brut, 'quoted-printable') !== false ? quoted_printable_decode($corps) : $corps, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Empreinte de l'ENSEMBLE des hôtes : c'est à elle qu'un forçage est lié.
     *
     * @param  list<string>  $hotes
     */
    public static function empreinteHotes(array $hotes): string
    {
        $hotes = array_values(array_unique(array_map(fn (string $h) => rtrim(strtolower(trim($h)), '.'), $hotes)));
        sort($hotes);

        return hash('sha256', implode("\n", $hotes));
    }

    /** Motif de niveau 1 d'un hôte, qu'il soit écrit comme lien ou nu ; null s'il est permis. */
    private function interdit(string $hote): ?string
    {
        return match (true) {
            self::parmi($hote, self::RACCOURCISSEURS) => MotifLien::Raccourcisseur->texte($hote),
            self::parmi($hote, self::TRACEURS),
            array_filter(self::PREFIXES_TRACEURS, fn (string $p) => str_starts_with($hote, $p)) !== [] => MotifLien::Traqueur->texte($hote),
            self::parmi($hote, $this->hotesListes) => MotifLien::ListeNoire->texte($hote),
            default => null,
        };
    }

    /**
     * Liens et domaines nus d'un texte. Une analyse en échec rend un lien illisible : le doute bloque.
     *
     * @return array{liens: list<string>, nus: list<string>}
     */
    private static function reperer(string $texte): array
    {
        [$l, $p, $x] = [self::L, self::POINT, self::X];
        $debut = '(?<![\p{L}\p{N}_.@-])';
        $nombre = '(?:0x[0-9a-f]+|\d+)';
        $suite = "(?::\\d{1,5})?(?:[/\\\\]{$x}*+|[?#]{$x}++)";
        $motif = '~(?:'
            . "(?:https?:)?[/\\\\]{2}{$x}++"
            . "|https?:[/\\\\]*+(?![.,;:!?]){$x}++"
            . "|(?<![\\w.@/-])www\\.{$x}++"
            // Adresse IP nue : quatre parties, ou une forme hexadécimale (jamais « 4.5/5 » ni « 2.5.1 »).
            . "|{$debut}(?:(?:{$nombre}{$p}){3}{$nombre}|(?:0x[0-9a-f]+{$p})+{$nombre})(?!{$l}|{$p}{$l}|@)(?:{$suite})?"
            . "|\\[[0-9a-f]*+:[0-9a-f]*+:[0-9a-f:.]*+\\](?:{$suite})?"
            . "|{$debut}(?<nu>(?:{$l}++{$p})+(?:xn--[a-z0-9-]++|\\p{L}[\\p{L}\\p{M}\\p{Cf}]++))(?!{$l}|@|{$p}{$l})(?<chemin>{$p}?{$suite})?"
            . ')~iu';
        if (preg_match_all($motif, mb_scrub($texte, 'UTF-8'), $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            return ['liens' => ['https://illisible'], 'nus' => []];
        }
        $liens = $nus = [];
        foreach ($m as $trouve) {
            $lien = rtrim((string) $trouve[0], '.,;:!?');
            if (isset($trouve['nu']) && ! isset($trouve['chemin'])) {
                $nus[] = $trouve['nu'];
            } elseif (trim($lien, '/\\') !== '') {
                $liens[] = $lien;
            }
        }

        return ['liens' => $liens, 'nus' => $nus];
    }

    public static function hote(string $lien): string
    {
        $nu = (string) preg_replace('#^(?:https?:)?/*#i', '', str_replace('\\', '/', $lien));
        $hote = rtrim(strtolower((string) parse_url('https://' . $nu, PHP_URL_HOST)), '.');
        $ascii = $hote === '' ? false : idn_to_ascii($hote, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) ? $ascii : $hote;
    }

    /**
     * L'hôte est l'un de ces domaines, ou l'un de leurs sous-domaines.
     *
     * @param  list<string>  $domaines
     */
    private static function parmi(string $hote, array $domaines): bool
    {
        foreach ($domaines as $d) {
            if ($d !== '' && ($hote === $d || str_ends_with($hote, '.' . $d))) {
                return true;
            }
        }

        return false;
    }
}
