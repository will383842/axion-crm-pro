<?php

namespace App\Envoi\Liens;

/**
 * ENV-L5B — contrôle DÉTERMINISTE des liens du message FINAL (celui qui partirait). Aucun réseau, aucun effet.
 * Un « lien » = `http(s)://…`, `//hôte` ou `www.…` ; un domaine écrit sans cela reste du texte. Le lien de désinscription
 * (en-tête `List-Unsubscribe`) est exclu. Niveau 1 (`bloquants`) : jamais forçable. Niveau 2 (`forcables`) : forçable par
 * l'opérateur. Niveau 3 (`avertissements`) : signalé seulement.
 * Non couvert ici : interrogation DBL/SURBL et sonde HTTP (« lien injoignable ») ; les hôtes listés viennent de la configuration.
 */
final class ControleurLiens
{
    private const RACCOURCISSEURS = ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'buff.ly', 'rebrand.ly', 'cutt.ly', 'lnkd.in', 'shorturl.at'];

    private const TRACEURS = [
        'mandrillapp.com', 'sendgrid.net', 'list-manage.com', 'mailchi.mp', 'hubspotlinks.com', 'mailtrack.io', 'mixmax.com', 'yesware.com',
    ];

    private const PREFIXES_TRACEURS = ['click.', 'clicks.', 'track.', 'tracking.', 'trk.', 'redirect.', 'email-tracking.'];

    /** @param  list<string>  $hotesListes  hôtes signalés (DBL, SURBL, liste de l'exploitant) */
    public function __construct(private readonly array $hotesListes = [], private readonly string $sitePrincipal = 'axion-ia.com') {}

    /**
     * @param  array<string, string>  $variables  valeurs fusionnées : aucune ne doit produire un lien
     * @return array{bloquants: list<string>, forcables: list<string>, avertissements: list<string>, hotes: list<string>}
     */
    public function analyser(string $brut, string $domaineEnvoi, TypeCampagne $type, int $rang, array $variables = []): array
    {
        [$entetes, $corps] = array_pad(preg_split('/\r?\n\r?\n/', $brut, 2) ?: [$brut], 2, '');
        $entetes = (string) preg_replace('/\r?\n[ \t]+/', ' ', (string) $entetes);
        preg_match('/^List-Unsubscribe:\s*<(https?:[^>]+)>/mi', $entetes, $stop);
        if (stripos($brut, 'quoted-printable') !== false) {
            $corps = quoted_printable_decode((string) $corps);
        }
        $liens = array_values(array_diff(self::liens(html_entity_decode((string) $corps, ENT_QUOTES | ENT_HTML5, 'UTF-8')), [$stop[1] ?? '']));

        $bloquants = $forcables = $avertissements = $hotes = [];
        foreach ($variables as $nom => $valeur) {
            if (self::liens($valeur) !== []) {
                $bloquants[] = "La variable « {$nom} » produit un lien : interdit.";
            }
        }
        foreach ($liens as $lien) {
            $hote = self::hote($lien);
            $hotes[$hote] = true;
            if (! str_contains($hote, '.') || filter_var(trim($hote, '[]'), FILTER_VALIDATE_IP) !== false) {
                $bloquants[] = "Lien illisible ou vers une adresse IP : « {$hote} ».";
            } elseif (self::parmi($hote, self::RACCOURCISSEURS)) {
                $bloquants[] = "Raccourcisseur de liens interdit : « {$hote} ».";
            } elseif (self::parmi($hote, self::TRACEURS) || array_filter(self::PREFIXES_TRACEURS, fn (string $p) => str_starts_with($hote, $p)) !== []) {
                $bloquants[] = "Traqueur de liens interdit : « {$hote} ».";
            } elseif (self::parmi($hote, $this->hotesListes)) {
                $bloquants[] = "Hôte signalé sur une liste noire : « {$hote} ».";
            }
            if (self::parmi($hote, [$this->sitePrincipal])) {
                if ($type !== TypeCampagne::Clients) {
                    $forcables[] = "Lien vers le site principal (« {$hote} ») hors campagne clients.";
                }
            } elseif (! self::parmi($hote, [strtolower($domaineEnvoi)])) {
                $forcables[] = "Hôte hors du domaine d'envoi : « {$hote} ».";
            }
        }
        if ($liens !== [] && $rang === 1 && $type === TypeCampagne::ProspectionFroid) {
            $forcables[] = 'Lien dans le premier message à froid.';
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

    /** @return list<string> */
    private static function liens(string $texte): array
    {
        preg_match_all('#(?:(?:https?:)?[/\\\\]{2}|(?<![\w.@/-])www\.)[^\s"\'<>()]+#i', $texte, $m);

        return array_values(array_filter(array_map(fn (string $l) => rtrim($l, '.,;:!?'), $m[0]), fn (string $l) => trim($l, '/\\') !== ''));
    }

    private static function hote(string $lien): string
    {
        $nu = (string) preg_replace('#^(?:https?:)?/+#i', '', str_replace('\\', '/', $lien));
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
