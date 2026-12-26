<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\LinkedinSlug;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * V4-03 — les entreprises à écarter de l'annuaire, lues AU MOMENT de la requête, par lots. LECTURE SEULE.
 *
 * Sources : « à ne pas démarcher » ; `StatutOpposition` (adresse, domaine d'adresse et du site, SIREN, profil LinkedIn) ; les mêmes
 * registres par la seule EMPREINTE d'une adresse, plus les demandes d'effacement et les STOP d'une séquence ; téléphone sous
 * toutes les formes que lit `OppositionParCanal` (opt_out, registre en HMAC et en ancien sha256) ; commerciaux collectés :
 * registre durable (téléphone, adresse, page) et fiches dont un canal est fermé ; enfin toute ligne reliée MARQUÉE opposée.
 *
 * UNE OPPOSITION EST VUE OÙ QUE LA COORDONNÉE SOIT RANGÉE (décision du responsable du projet) : colonnes de la fiche,
 * `signals.contact_channels`, site légal et formulaire de contact, lignes reliées ({@see PersonnesDeLaFiche}). Tout le reste de
 * leurs JSON est fouillé aussi : ce qui y ressemble à une coordonnée est jugé. LinkedIn : un profil de personne est cherché au
 * registre des profils ; une page d'entreprise n'a pas de registre. La liste exhaustive, lue ou exclue avec sa raison, est dans
 * `InventaireOppositionsTest`.
 *
 * Appelée aussi par la file de contact, sans personnes et avec `canaux` (le contenu de `contact_channels`) au lieu de `signals`.
 *
 * Un rebond ou une syntaxe invalide ferme l'adresse, pas l'entreprise : ici, il n'écarte rien (aucune adresse e-mail n'est rendue).
 *
 * Hors texte libre, un téléphone, un site, une adresse ou un LinkedIn RENSEIGNÉ mais ILLISIBLE écarte la fiche : on ne peut pas vérifier son opposition.
 * Toute erreur de lecture remonte : l'appelant répond 503.
 */
final class OppositionsEntreprise
{
    /** Coordonnées jugées par appel aux registres : borne le nombre de paramètres SQL. */
    private const LOT = 1000;

    /** Empreintes et pages cherchées par requête (PostgreSQL accepte 65 535 paramètres). */
    private const LOT_EMPREINTES = 10000;

    /** Au-delà, la fiche est écartée : on ne vérifie pas un annuaire entier rangé dans une fiche. */
    private const VALEURS_MAX = 1000;

    private const SEPARATEURS = '~[;,|/]|\bou\b|\bet\b|\R~iu';

    public function __construct(private readonly StatutOpposition $statuts) {}

    /**
     * @param  list<stdClass>  $lignes  fiches portant id, siren, email_generic, phone, website, linkedin_url ; et, en JSON, signals, metadata ou canaux
     * @param  array<int, list<stdClass>>  $personnes  lignes de `PersonnesDeLaFiche`, par fiche
     * @return array<int, true> id => true
     */
    public function ecartees(string $workspaceId, array $lignes, array $personnes = []): array
    {
        $ecartees = $sujets = $telephones = $profils = $pages = $empreintes = [];
        $exclues = NePasDemarcher::exclues($workspaceId, array_map(static fn (stdClass $l): string => (string) $l->siren, $lignes));
        foreach ($lignes as $l) {
            $id = (int) $l->id;
            $siennes = $personnes[$id] ?? [];
            if (isset($exclues[trim((string) $l->siren)]) || array_filter($siennes, static fn (stdClass $p): bool => (bool) $p->opposee) !== []) {
                $ecartees[$id] = true;

                continue;
            }
            $signals = json_decode((string) ($l->signals ?? null), true);
            $signals = is_array($signals) ? $signals : [];
            $canaux = self::canaux([$signals['contact_channels'] ?? null, json_decode((string) ($l->canaux ?? null), true)]);
            $libres = self::fouiller([$signals, json_decode((string) ($l->metadata ?? null), true), ...array_map(static fn (string $j): mixed => json_decode($j, true), self::colonne($siennes, 'libre'))]);
            $sites = [(string) $l->website, self::ecrit($signals['legal']['siteweb'] ?? null), self::ecrit($signals['contact_form_url'] ?? null), ...self::colonne($siennes, 'site'), ...($canaux['sites'] ?? [])];
            $liens = [(string) $l->linkedin_url, ...($canaux['linkedin'] ?? [])];
            $liensDesPersonnes = self::colonne($siennes, 'linkedin');
            $numeros = self::reunir(self::telephones(...), [(string) $l->phone, ...self::colonne($siennes, 'phone'), ...($canaux['telephones'] ?? [])]);
            $adresses = self::reunir(self::adresses(...), [(string) $l->email_generic, ...self::colonne($siennes, 'email'), ...($canaux['adresses'] ?? [])]);
            $hotes = self::reunir(self::hotes(...), [...$sites, ...$liens]);
            $siens = self::reunir(self::profils(...), [...$liens, ...$liensDesPersonnes]);
            if ($canaux === null || $numeros === null || $adresses === null || $hotes === null || $siens === null) {
                $ecartees[$id] = true;

                continue;
            }
            // Texte libre, ou profil rangé parmi les sites : jugé s'il se lit, sans écarter la fiche s'il ne se lit pas.
            array_push($numeros, ...$libres['telephones']);
            array_push($adresses, ...$libres['adresses']);
            foreach ([...$libres['urls'], ...$sites] as $url) {
                array_push($hotes, ...(self::hotes($url) ?? []));
                array_push($siens, ...(stripos($url, 'linkedin.') === false ? [] : self::profils($url) ?? []));
            }
            $siennesPages = array_unique(array_filter([...$sites, ...$liens, ...$liensDesPersonnes, ...$libres['urls']], static fn (string $u): bool => $u !== ''));
            if (max(count($numeros), count($adresses), count($hotes), count($siens), count($siennesPages)) > self::VALEURS_MAX) {
                $ecartees[$id] = true;

                continue;
            }
            foreach ($siennesPages as $url) {
                foreach (self::ecrituresPage(self::rogner($url)) as $ecriture) {
                    $pages[$ecriture][] = $id;
                }
            }
            foreach (array_filter(explode(' ', implode(' ', self::colonne($siennes, 'email_hash')))) as $empreinte) {
                $empreintes[$empreinte][] = $id;
            }
            foreach ($adresses as $adresse) {
                foreach (FormesAdresse::variantes($adresse) as $forme) {
                    // La première est `ListeSuppression::empreinte` ; les autres, celles d'une demande enregistrée avec une majuscule accentuée.
                    foreach (FormesAdresse::empreintesEnBase($forme) as $empreinte) {
                        $empreintes[$empreinte][] = $id;
                    }
                }
            }
            $sujets[$id . '|siren'] = ['email' => null, 'siren' => (string) $l->siren];
            foreach (array_values(array_unique($adresses)) as $i => $adresse) {
                $sujets[$id . '|a' . $i] = ['email' => $adresse, 'siren' => null];
            }
            foreach (array_values(array_unique($hotes)) as $i => $hote) {
                // Le domaine du site, jugé comme un domaine d'adresse (registre « domaine » et ses parents).
                $sujets[$id . '|s' . $i] = ['email' => 'x@' . $hote, 'siren' => null];
            }
            foreach (array_unique($siens) as $profil) {
                $profils[$profil][] = $id;
            }
            foreach ($numeros as [$brut, $e164]) {
                $telephones[] = [$id, $brut, $e164];
            }
        }
        foreach (array_chunk($sujets, self::LOT, true) as $lot) {
            foreach ($this->statuts->pourLignes($workspaceId, $lot, sansRebondsDurs: true) as $cle => $statut) {
                if ($statut['opposee']) {
                    $ecartees[(int) explode('|', (string) $cle)[0]] = true;
                }
            }
        }
        foreach (array_chunk(array_map('strval', array_keys($profils)), self::LOT) as $lot) {
            foreach (array_keys(array_filter($this->statuts->profilsOpposes($workspaceId, $lot))) as $profil) {
                $ecartees += array_fill_keys($profils[$profil], true);
            }
        }
        foreach (array_chunk($telephones, self::LOT) as $lot) {
            $ecartees += $this->telephonesOpposes($workspaceId, $lot);
        }
        foreach (array_chunk($empreintes, self::LOT_EMPREINTES, true) as $lot) {
            $ecartees += $this->empreintesOpposees($workspaceId, $lot);
        }
        foreach (array_chunk($pages, self::LOT_EMPREINTES, true) as $lot) {
            $ecartees += $this->pagesOpposees($workspaceId, $lot);
        }

        return $ecartees;
    }

    /**
     * @param  list<mixed>  $sources  contenus de `contact_channels`
     * @return array{telephones: list<string>, adresses: list<string>, sites: list<string>, linkedin: list<string>}|null null : forme inattendue, donc oppositions invérifiables
     */
    private static function canaux(array $sources): ?array
    {
        $lus = ['telephones' => [], 'adresses' => [], 'sites' => [], 'linkedin' => []];
        foreach ($sources as $canaux) {
            $canaux ??= [];
            // Une liste non vide n'est pas l'objet attendu : ses valeurs ne seraient jugées par personne.
            if (! is_array($canaux) || ($canaux !== [] && array_is_list($canaux))) {
                return null;
            }
            foreach (['telephones' => 'phones', 'adresses' => 'emails', 'sites' => 'sites', 'linkedin' => 'linkedin', 'details' => 'details'] as $nom => $cle) {
                $valeurs = $canaux[$cle] ?? [];
                if (! is_array($valeurs)) {
                    return null;
                }
                // `details` est indexé par adresse.
                array_push($lus[$nom === 'details' ? 'adresses' : $nom], ...array_map(self::ecrit(...), $nom === 'details' ? array_keys($valeurs) : array_values($valeurs)));
            }
        }

        return $lus;
    }

    /** Une valeur de JSON, en texte ; une forme inattendue devient une valeur illisible. */
    private static function ecrit(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : ($v === null ? '' : 'illisible');
    }

    /**
     * @param  list<stdClass>  $personnes
     * @return list<string>
     */
    private static function colonne(array $personnes, string $colonne): array
    {
        return array_values(array_unique(array_map(static fn (stdClass $p): string => (string) $p->{$colonne}, $personnes)));
    }

    /**
     * Ce qui ressemble à une coordonnée dans tous les textes et toutes les clés d'un JSON.
     *
     * @param  array<mixed>  $json
     * @return array{telephones: list<array{string, string}>, adresses: list<string>, urls: list<string>}
     */
    private static function fouiller(array $json): array
    {
        $textes = [];
        $pile = [$json];
        while ($pile !== []) {
            foreach (array_pop($pile) as $cle => $valeur) {
                $textes[] = (string) $cle;
                if (is_array($valeur)) {
                    $pile[] = $valeur;
                } elseif (is_string($valeur)) {
                    $textes[] = $valeur;
                }
            }
        }
        $texte = implode("\n", $textes);
        $trouver = static fn (string $motif): array => preg_match_all($motif, $texte, $m) === false ? throw new RuntimeException('Annuaire : texte libre illisible.') : array_values(array_unique($m[0]));
        $urls = $trouver('~(?:https?://|www\.|(?<![\w.-])(?:[a-z]{2,3}\.)?linkedin\.com/)[^\s"<>]+~iu');
        $adresses = $trouver('~[^\s@<>()\[\]"\':;,|/]{1,64}@[^\s@<>()\[\]"\':;,|/?]{1,250}\.\p{L}[\p{L}\p{N}-]+~u');
        // Numéro français (dix chiffres exactement : deux numéros qui se suivent restent deux), puis tout numéro en « + ».
        $numeros = [...$trouver('~(?<!\d)(?:(?:\+|00)\d{2,3}[ .\x{00A0}-]?(?:\(0\))?|0)[ .\x{00A0}-]?[1-9](?:[ ./\x{00A0}-]{0,3}\d){8}(?!\d)~u'), ...$trouver('~\+\d(?:[ .()/\x{00A0}-]{0,3}\d){7,14}(?!\d)~u')];
        $telephones = [];
        foreach ($numeros as $numero) {
            $e164 = NormaliseurTelephone::internationale($numero);
            if ($e164 !== null) {
                $telephones[] = [$numero, $e164];
            }
        }

        return ['telephones' => $telephones, 'adresses' => $adresses, 'urls' => array_map(static fn (string $u): string => rtrim($u, '.,;:!)]}\''), $urls)];
    }

    /**
     * @template T
     *
     * @param  callable(string): (list<T>|null)  $lire
     * @param  list<string>  $valeurs
     * @return list<T>|null null dès qu'une valeur est illisible
     */
    private static function reunir(callable $lire, array $valeurs): ?array
    {
        $sortie = [];
        foreach ($valeurs as $valeur) {
            $lues = $lire($valeur);
            if ($lues === null) {
                return null;
            }
            array_push($sortie, ...$lues);
        }

        return $sortie;
    }

    /** @return list<array{string, string}>|null [numéro tel qu'écrit, E.164] ; null : au moins un numéro illisible */
    private static function telephones(string $brut): ?array
    {
        $brut = self::rogner($brut);
        $morceaux = $brut === '' || NormaliseurTelephone::internationale($brut) !== null ? [$brut] : (array) preg_split(self::SEPARATEURS, $brut);
        $sortie = [];
        foreach ($morceaux as $morceau) {
            $morceau = self::rogner((string) $morceau);
            if ($morceau === '') {
                continue;
            }
            $e164 = NormaliseurTelephone::internationale($morceau);
            if ($e164 === null) {
                return null;
            }
            $sortie[] = [$morceau, $e164];
        }

        return $sortie === [] && $brut !== '' ? null : $sortie;
    }

    /** @return list<string>|null null : au moins une adresse illisible */
    private static function adresses(string $brut): ?array
    {
        $adresses = [];
        foreach ((array) preg_split('~[\s\p{Z}\p{Cf};,|/]+~u', self::rogner($brut), -1, PREG_SPLIT_NO_EMPTY) as $adresse) {
            if (preg_match('/^[^@<>:]+@[^@<>:.]+(\.[^@<>:.]+)+\.?$/u', (string) $adresse) !== 1) {
                return null;
            }
            $adresses[] = (string) $adresse;
        }

        return $adresses === [] && self::rogner($brut) !== '' ? null : $adresses;
    }

    /** @return list<string>|null l'hôte du site, sans « www. » ; vide : aucun site ; null : illisible */
    private static function hotes(string $brut): ?array
    {
        $site = self::rogner($brut);
        if ($site === '') {
            return [];
        }
        $site = (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//~i', '', $site);
        $hote = parse_url('https://' . $site, PHP_URL_HOST);
        if (preg_match('/[\s\p{Z};,|]/u', $site) === 1 || ! is_string($hote) || preg_match('/^[\p{L}\p{N}_-]+(\.[\p{L}\p{N}_-]+)+\.?$/u', $hote) !== 1) {
            return null;
        }

        return [(string) preg_replace('/^www\./i', '', $hote)];
    }

    /** @return list<string>|null le profil de personne ; vide : rien, ou une page d'organisation ; null : illisible */
    private static function profils(string $brut): ?array
    {
        $lien = self::rogner($brut);
        if ($lien === '' || preg_match('~^(?:(?:https?:)?//)?(?:[a-z0-9-]+\.)*linkedin\.com/(?:company|school|showcase|organization)/[^/?#\s]+~i', $lien) === 1) {
            return [];
        }
        $profil = LinkedinSlug::normalize($lien);

        return $profil === null ? null : [$profil];
    }

    private static function rogner(string $texte): string
    {
        return (string) preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $texte);
    }

    /**
     * @param  list<array{int, string, string}>  $telephones  [id, écriture, E.164]
     * @return array<int, true>
     */
    private function telephonesOpposes(string $workspaceId, array $telephones): array
    {
        if ($telephones === []) {
            return [];
        }
        $hmac = $chiffres = $registre = $anciennes = $enE164 = $irreguliers = [];
        foreach ($telephones as [$id, $brut, $e164]) {
            foreach ([$brut, $e164] as $forme) {
                foreach (NormaliseurTelephone::empreintesARechercher($forme) as $e) {
                    $hmac[$e][] = $id;
                }
                foreach (ListeSuppression::variantesTelephone($forme) as $v) {
                    $chiffres[$v][] = $id;
                }
            }
            foreach (NumerosDuChamp::chiffres($e164) as $v) {
                $chiffres[$v][] = $id;
            }
            // Ancien sha256 : lecture seulement, ne rien laisser passer. Chaque forme sous laquelle le numéro a pu être inscrit.
            foreach (array_unique([...NormaliseurTelephone::formesInternationales($brut), ...NormaliseurTelephone::formesInternationales($e164)]) as $forme) {
                $enE164[$forme][] = $id;
                $anciennes[hash('sha256', $forme)][] = $id;
                $registre[OppositionParCanal::empreinteTelephone($forme)][] = $id;
            }
            $irreguliers[$e164][] = $id;
            $irreguliers[(string) NormaliseurTelephone::equivalente($e164)][] = $id;
        }
        $registre += $anciennes;
        $enClair = "regexp_replace(phone, '[^0-9]', '', 'g')";
        $cles = array_map('strval', array_keys($chiffres));

        return self::ids($hmac, DB::table('opt_out')->whereIn('phone_hash', array_keys($hmac))->pluck('phone_hash')->all())
            + self::ids($chiffres, DB::table('opt_out')->whereNotNull('phone')
                ->whereRaw($enClair . ' IN (' . implode(', ', array_fill(0, count($cles), '?')) . ')', $cles)
                ->selectRaw($enClair . ' AS chiffres')->pluck('chiffres')->all())
            + self::ids($irreguliers, OppositionParCanal::numerosIrreguliers())
            + self::ids($registre, DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)
                ->where('portee', 'telephone')->whereIn('empreinte', array_keys($registre))->pluck('empreinte')->all())
            + $this->chezLesCommerciaux($workspaceId, 'telephone', $anciennes)
            + $this->commerciauxOpposes($workspaceId, ['telephone' => $enE164]);
    }

    /**
     * Les registres d'adresses, par la seule empreinte : une personne peut n'avoir plus que `email_hash`.
     *
     * @param  array<string, list<int>>  $index  empreinte d'adresse => ids
     * @return array<int, true>
     */
    private function empreintesOpposees(string $workspaceId, array $index): array
    {
        $cles = array_map('strval', array_keys($index));
        $ici = static fn (string $table): Builder => DB::table($table)->where('workspace_id', $workspaceId);
        $lectures = [
            'email_hash' => [
                DB::table('opt_out')->whereIn('scope', ['business', 'lettre', 'reseau']),
                DB::table('email_suppressions')->where('scope', 'business')->whereNotIn('reason', ListeSuppression::FERMENT_L_ADRESSE_SEULE),
                $ici('personnes')->whereNotNull('opposition_at'),
            ],
            'empreinte_adresse' => [$ici('envoi_oppositions'), $ici('envoi_inscriptions_evenements')->whereIn('evenement', ['stop', 'opposition'])],
            'empreinte' => [$ici('envoi_oppositions_registre')->where('portee', 'adresse')],
            // Une demande en attente compte déjà ; refusée ou expirée, non (même règle que `StatutOpposition`).
            'public.empreinte_adresse_sql(subject_email::text)' => [$ici('rgpd_requests')->whereIn('type', ['opposition', 'erasure'])->whereNotIn('status', ['rejected', 'expired'])],
        ];
        $ecartees = $this->chezLesCommerciaux($workspaceId, 'email', $index) + $this->commerciauxOpposes($workspaceId, ['email_empreinte' => $index]);
        foreach ($lectures as $colonne => $requetes) {
            foreach ($requetes as $requete) {
                $ecartees += self::ids($index, $requete->whereIn(DB::raw($colonne), $cles)->selectRaw("{$colonne} AS e")->pluck('e')->all());
            }
        }

        return $ecartees;
    }

    /**
     * @param  array<string, list<int>>  $index  écriture d'une page => ids
     * @return array<int, true>
     */
    private function pagesOpposees(string $workspaceId, array $index): array
    {
        $empreintes = [];
        foreach ($index as $page => $ids) {
            $empreintes[hash('sha256', (string) $page)] = $ids;
        }

        return $this->chezLesCommerciaux($workspaceId, 'url', $empreintes) + $this->commerciauxOpposes($workspaceId, ['url' => $index]);
    }

    /**
     * Les commerciaux collectés dont UN canal est fermé (`commerciaux_collectes_oppositions_canaux`, ou fiche opposée ou
     * effacée), eux ou une fiche fusionnée avec eux : cette opposition n'entre dans aucun registre. Un numéro qu'ils ont porté
     * compte aussi, comme un numéro porté par une personne refusée dans une liste ({@see NumeroOppose}).
     *
     * @param  array{telephone?: array<string, list<int>>, email_empreinte?: array<string, list<int>>, url?: array<string, list<int>>}  $parColonne  colonne => valeur => ids
     * @return array<int, true>
     */
    private function commerciauxOpposes(string $workspaceId, array $parColonne): array
    {
        $porteurs = []; // commercial => ids
        $ecartees = [];
        foreach ($parColonne as $colonne => $index) {
            $valeurs = array_map('strval', array_keys($index));
            $ici = static fn (string $table, string $id, string $c): Builder => DB::table($table)->where('workspace_id', $workspaceId)->whereIn($c, $valeurs)->selectRaw("{$id} AS commercial, {$c} AS valeur");
            $lectures = [$ici('commerciaux_collectes', 'id', $colonne), ...match ($colonne) {
                'telephone' => [$ici('commerciaux_collectes_historique', 'commercial_id', 'valeur')->where('champ', 'telephone'), $ici('commerciaux_collectes_valeurs', 'commercial_id', 'valeur')->where('champ', 'telephone')],
                'url' => [$ici('commerciaux_collectes_sources', 'commercial_id', 'url')],
                default => [],
            }];
            $connues = [];
            foreach ($valeurs === [] ? [] : $lectures as $lecture) {
                foreach ($lecture->get() as $l) {
                    $valeur = $connues[] = trim((string) $l->valeur);
                    $porteurs[(string) $l->commercial] = [...$porteurs[(string) $l->commercial] ?? [], ...$index[$valeur]];
                }
            }
            if ($colonne === 'telephone' && $connues !== []) {
                $ecartees += self::ids($index, NumeroOppose::lesquels($workspaceId, array_values(array_unique($connues))));
            }
        }
        foreach (OppositionParCanal::personnes($workspaceId, array_map('strval', array_keys($porteurs))) as $commercial => $personne) {
            $ecartees += $personne['canaux'] === [] ? [] : array_fill_keys($porteurs[$commercial], true);
        }

        return $ecartees;
    }

    /**
     * Le registre des pages ne garde qu'une empreinte de l'adresse exacte : avec ou sans « s », « www. », barre finale et
     * paramètres ; pour LinkedIn, aussi sans sous-domaine de langue, et le profil en minuscules.
     *
     * @return list<string>
     */
    private static function ecrituresPage(string $page): array
    {
        $sansProtocole = (string) preg_replace('~^(?:https?:)?//~i', '', $page);
        $nues = [];
        foreach (array_unique([$sansProtocole, (string) preg_replace('/[?#].*$/s', '', $sansProtocole)]) as $nue) {
            [$hote, $chemin] = explode('/', $nue, 2) + [1 => ''];
            $hote = (string) preg_replace('/^www\./', '', mb_strtolower($hote));
            $nues[] = $hote . '/' . $chemin;
            if (preg_match('/(?:^|\.)linkedin\.com$/', $hote) === 1) {
                $profil = LinkedinSlug::normalize($nue);
                foreach (array_filter([$chemin, $profil === null ? null : "in/{$profil}"]) as $c) {
                    array_push($nues, "linkedin.com/{$c}", "fr.linkedin.com/{$c}");
                }
            }
        }
        $ecritures = [$page];
        foreach (array_unique($nues) as $nue) {
            $nue = rtrim($nue, '/');
            foreach (["https://{$nue}", "https://www.{$nue}", "http://{$nue}", "http://www.{$nue}"] as $url) {
                array_push($ecritures, $url, "{$url}/");
            }
        }

        return array_values(array_unique($ecritures));
    }

    /**
     * @param  array<string, list<int>>  $index
     * @return array<int, true>
     */
    private function chezLesCommerciaux(string $workspaceId, string $nature, array $index): array
    {
        return $index === [] ? [] : self::ids($index, DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $workspaceId)
            ->where('nature', $nature)->whereIn('empreinte', array_keys($index))->pluck('empreinte')->all());
    }

    /**
     * @param  array<array-key, list<int>>  $index  valeur => ids
     * @param  array<mixed>  $trouvees
     * @return array<int, true>
     */
    private static function ids(array $index, array $trouvees): array
    {
        $ids = [];
        foreach ($trouvees as $valeur) {
            foreach ($index[trim((string) $valeur)] ?? [] as $id) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }
}
