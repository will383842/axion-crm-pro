<?php

namespace App\Crm\Opposition;

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Collecte\NumeroOppose;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Crm\Telephone\NumerosDuChamp;
use App\Models\Company;
use Closure;
use Illuminate\Database\Eloquent\Collection as Fiches;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CE QUI NE SORT D'AUCUN FICHIER — la même lecture que l'écran et la porte d'envoi, par LOTS, pour tous les exports.
 *
 * Une organisation opposée (SIREN au registre, « ne pas démarcher ») : la ligne est retirée. Une adresse ou un numéro opposé : la valeur est
 * vidée. Au doute sur un numéro (porté ailleurs par une personne qui refuse), la valeur est fermée ici, sans marquer personne.
 * Lecture seule, à appeler sous le contexte de l'espace. Une lecture en échec lève {@see ExportRefuse} : jamais un export partiel.
 * L'adresse d'un apporteur du réseau ({@see apporteurs()}) ferme les fichiers comme une adresse opposée, mais n'est PAS une opposition :
 * {@see opposees()} et {@see adresses()} ne la voient pas (les campagnes et la joignabilité la jugent à part).
 */
final class OppositionsExport
{
    /** Fiches par lot. */
    public const LOT = 500;

    /** Adresses par lecture : chacune a plusieurs écritures, et une requête porte au plus 65 535 valeurs. */
    private const ADRESSES = 2000;

    public int $lignesExclues = 0;

    public int $valeursFermees = 0;

    private ?OppositionsTelephone $telephone = null;

    /**
     * @param  bool  $pointDeSauvegarde  faux dans une transaction qu'un échec annule de toute façon : pas de sous-transaction par lot
     * @param  bool  $ecarterApporteurs  faux pour ce qui ne fait pas un fichier de démarchage (l'état affiché à l'écran)
     */
    public function __construct(private readonly string $espace, private readonly bool $pointDeSauvegarde = true, private readonly bool $ecarterApporteurs = true) {}

    /**
     * Celles de ces adresses qui sont à un apporteur du réseau, lues en une fois pour le lot.
     *
     * @template K of array-key
     *
     * @param  array<K, mixed>  $adresses
     * @return array<K, true>
     *
     * @throws ExportRefuse liste illisible ou incomplète : aucun fichier
     */
    public function apporteurs(array $adresses): array
    {
        $adresses = array_filter($adresses, static fn (mixed $a): bool => is_string($a) && trim($a) !== '');
        if ($adresses === []) {
            return [];
        }
        $lu = $this->lire(fn (): array => GardeApporteurs::lire(array_values(array_unique($adresses))));
        if ($lu['incomplete']) {
            throw ExportRefuse::listeIncomplete(ApporteursDuDemandeur::lisibleDepuis($this->espace));
        }

        return array_map(static fn (): bool => true, array_filter($adresses, static fn (string $a): bool => isset($lu['connues'][$a])));
    }

    /**
     * Les lignes dont l'adresse OU l'organisation est opposée. Sans adresse, seule l'organisation est jugée.
     *
     * @template K of array-key
     *
     * @param  array<K, array{email: mixed, siren: mixed}>  $lignes
     * @return array<K, true>
     */
    public function opposees(array $lignes): array
    {
        $opposees = [];
        foreach (array_chunk($lignes, self::ADRESSES, true) as $paquet) {
            $paquet = array_map(static fn (array $l): array => [
                'email' => is_string($l['email']) ? $l['email'] : null,
                'siren' => is_scalar($l['siren']) ? (string) preg_replace('/\s+/', '', (string) $l['siren']) : '',
            ], $paquet);
            [$statuts, $exclues] = $this->lire(fn (): array => [
                (new StatutOpposition)->pourLignes($this->espace, $paquet),
                NePasDemarcher::exclues($this->espace, array_column($paquet, 'siren')),
            ]);
            foreach ($paquet as $cle => $l) {
                if ($statuts[$cle]['opposee'] || isset($exclues[$l['siren']])) {
                    $opposees[$cle] = true;
                }
            }
        }

        return $opposees;
    }

    /**
     * Les adresses à fermer : opposées elles-mêmes, ou portées par une organisation ou un profil LinkedIn opposé (un seul suffit).
     *
     * @param  array<string, list<mixed>>  $sirensParAdresse
     * @param  array<string, list<mixed>>  $liensParAdresse  profils LinkedIn des personnes qui portent l'adresse
     * @return array<string, true>
     */
    public function adresses(array $sirensParAdresse, array $liensParAdresse = []): array
    {
        $lignes = [];
        foreach ($sirensParAdresse as $email => $sirens) {
            foreach (array_unique($sirens === [] ? [''] : $sirens) as $siren) {
                $lignes[] = ['email' => (string) $email, 'siren' => $siren];
            }
        }

        $fermees = array_fill_keys(array_map(static fn (int $i): string => $lignes[$i]['email'], array_keys($this->opposees($lignes))), true);
        $liens = array_values(array_unique(array_filter(array_merge([], ...array_values($liensParAdresse)), is_string(...))));
        $refuses = [];
        foreach (array_chunk($liens, self::ADRESSES) as $paquet) {
            $refuses += array_flip(array_intersect_key($paquet, $this->profils($paquet)));
        }
        foreach ($refuses === [] ? [] : $liensParAdresse as $email => $siens) {
            if (array_intersect_key(array_flip(array_filter($siens, is_string(...))), $refuses) !== []) {
                $fermees[$email] = true;
            }
        }

        return $fermees;
    }

    /**
     * Ceux de ces numéros qui ne sortent pas : dans une liste, ou portés par qui a refusé, nommé ou non.
     *
     * @param  list<mixed>  $numeros
     * @param  list<mixed>  $dejaLus  déjà comparés aux listes ({@see StatutTelephone}) : seul leur porteur reste à juger
     * @return array<string, true>
     */
    public function numeros(array $numeros, array $dejaLus = []): array
    {
        $propres = static fn (array $n): array => array_values(array_unique(array_filter($n, static fn (mixed $v): bool => is_string($v) && trim($v) !== '')));
        [$numeros, $tous] = [$propres($numeros), $propres([...$numeros, ...$dejaLus])];

        return $tous === [] ? [] : $this->lire(fn (): array => array_fill_keys([
            ...NumeroOppose::lesquels($this->espace, $numeros, lues: $this->telephone()),
            ...EcartTelephone::refusAuMemeNumero($this->espace, [0 => $tous], lues: $this->telephone())['portes'],
        ], true));
    }

    /**
     * Les liens dont le profil LinkedIn est opposé ({@see StatutOpposition::liensRefuses()}).
     *
     * @template K of array-key
     *
     * @param  array<K, mixed>  $liens
     * @return array<K, true>
     */
    public function profils(array $liens): array
    {
        return array_filter($liens) === [] ? [] : $this->lire(fn (): array => (new StatutOpposition)->liensRefuses($this->espace, $liens));
    }

    /**
     * @param  array<int|null>  $fiches
     * @param  array<int|null>  $medias
     */
    public function refusDesFiches(array $fiches, array $medias = []): RefusDesFiches
    {
        return $this->lire(fn (): RefusDesFiches => RefusDesFiches::lire($this->espace, $fiches, $medias));
    }

    /**
     * Ferme un lot de lignes à une adresse (`email`, `siren`, et `phone`, `contact_id` avec `$numeros`), EN MÉMOIRE : adresse ou organisation
     * opposée, la ligne est retirée (un second SIREN, `siren_lie`, ou le profil `linkedin_url`, suffit ; comme
     * l'adresse d'une personne opposée de la même fiche, `fiche_id`, `fiche_liee` ou `media_ref`) ; numéro opposé, ou personne reliée qui refuse les appels, il est vidé.
     *
     * @template L of object
     *
     * @param  Collection<int, L>  $lot
     * @return Collection<int, L>
     */
    public function fermerLignes(Collection $lot, bool $numeros = false): Collection
    {
        $opposees = $this->opposees($lot->map(static fn (object $l): array => ['email' => $l->email ?? null, 'siren' => $l->siren ?? null])->all())
            + $this->opposees($lot->filter(static fn (object $l): bool => ($l->siren_lie ?? null) !== null)->map(static fn (object $l): array => ['email' => null, 'siren' => $l->siren_lie ?? null])->all())
            + $this->profils($lot->map(static fn (object $l): mixed => $l->linkedin_url ?? null)->all());
        [$fiches, $media] = [static fn (object $l): array => array_values(array_unique(array_map('intval', array_filter([$l->fiche_id ?? null, $l->fiche_liee ?? null])))), static fn (object $l): ?int => isset($l->media_ref) ? (int) $l->media_ref : null];
        $refus = $this->refusDesFiches($lot->flatMap($fiches)->all(), $lot->map($media)->all());
        $opposees += array_fill_keys($lot->filter(static fn (object $l): bool => $refus->adresse($l->email ?? null, $fiches($l), $media($l)))->keys()->all(), true);
        if ($this->ecarterApporteurs) {
            $opposees += $this->apporteurs($lot->map(static fn (object $l): mixed => $l->email ?? null)->all());
        }
        $gardees = $lot->diffKeys($opposees)->values();
        $this->lignesExclues += count($opposees);
        if ($numeros) {
            $fermes = $this->numeros(array_values($gardees->map(static fn (object $l): mixed => $l->phone ?? null)->all()));
            $etats = $this->etats($gardees->filter(static fn (object $l): bool => trim((string) ($l->phone ?? '')) !== '')->map(static fn (object $l): int => (int) ($l->contact_id ?? 0))->all());
            $gardees->each(function (object $l) use ($fermes, $etats, $refus, $fiches, $media): void {
                if (isset($fermes[(string) ($l->phone ?? '')]) || $refus->numero($l->phone ?? null, $fiches($l), $media($l)) || ($etats[(int) ($l->contact_id ?? 0)] ?? StatutTelephone::OUVERT) !== StatutTelephone::OUVERT) {
                    data_set($l, 'phone', null); // en mémoire : la ligne ou le modèle n'est jamais enregistré
                    $this->valeursFermees++;
                }
            });
        }

        return $gardees;
    }

    /**
     * Ferme un lot d'entreprises, EN MÉMOIRE (les modèles ne sont jamais enregistrés) : les retirées n'y sont plus, les personnes opposées non
     * plus, les valeurs opposées sont vides et la note de confiance se recalcule sur les adresses qui restent.
     *
     * @param  Fiches<int, Company>  $lot  relation `contacts` chargée
     * @return Fiches<int, Company>
     */
    public function fermerFiches(Fiches $lot): Fiches
    {
        $lignes = $standards = $telephones = $liens = [];
        foreach ($lot as $f) {
            $lignes["f{$f->id}"] = ['email' => null, 'siren' => $f->siren];
            $lignes["g{$f->id}"] = ['email' => $f->email_generic, 'siren' => null];
            $standards[] = $f->phone;
            foreach ($f->contacts as $c) {
                $lignes["c{$c->id}"] = ['email' => $c->email, 'siren' => null];
                $liens["c{$c->id}"] = $c->linkedin_url;
                if (trim((string) $c->phone) !== '') {
                    $telephones[(int) $c->id] = (string) $c->phone;
                }
            }
        }
        $opposees = $this->opposees($lignes) + $this->profils($liens);
        if ($this->ecarterApporteurs) {
            $opposees += $this->apporteurs(array_map(static fn (array $l): mixed => $l['email'], $lignes));
        }
        $refus = $this->refusDesFiches($lot->modelKeys());
        $etats = $this->etats(array_keys($telephones));
        $numeros = $this->numeros($standards, array_values($telephones));

        $gardees = $lot->reject(static fn (Company $f): bool => isset($opposees["f{$f->id}"]))->values();
        $this->lignesExclues += $lot->count() - $gardees->count();
        foreach ($gardees as $f) {
            $fermes = []; // numéros fermés des personnes gardées : le standard ne les redonne pas
            $personnes = $f->contacts->reject(static fn ($c): bool => isset($opposees["c{$c->id}"]) || $refus->adresse($c->email, [$f->id]))->values();
            $generiqueFermee = isset($opposees["g{$f->id}"]) || $refus->adresse($f->email_generic, [$f->id]);
            $adresseFermee = $personnes->count() < $f->contacts->count() || $generiqueFermee;
            $this->valeursFermees += $f->contacts->count() - $personnes->count();
            foreach ($personnes as $c) {
                if (isset($telephones[$c->id]) && ($etats[$c->id] !== StatutTelephone::OUVERT || isset($numeros[$c->phone]) || $refus->numero($c->phone, [$f->id]))) {
                    array_push($fermes, ...NumerosDuChamp::lire((string) $c->phone));
                    $c->phone = null;
                    $this->valeursFermees++;
                }
            }
            if ($generiqueFermee) {
                $f->email_generic = null;
                $this->valeursFermees++;
            }
            if (isset($numeros[(string) $f->phone]) || $refus->numero($f->phone, [$f->id]) || array_intersect(NumerosDuChamp::lire((string) $f->phone), $fermes) !== []) {
                $f->phone = null;
                $this->valeursFermees++;
            }
            if ($adresseFermee) {
                $f->best_email_confidence = null;
            }
            $f->setRelation('contacts', $personnes);
        }

        return $gardees;
    }

    /**
     * @param  array<int>  $contacts
     * @return array<int, string>
     */
    private function etats(array $contacts): array
    {
        $contacts = array_values(array_unique(array_filter($contacts)));
        $etats = $contacts === [] ? [] : (new StatutTelephone($this->telephone()))->pourContacts($this->espace, $contacts);
        if (in_array(StatutTelephone::INCONNU, $etats, true)) {
            throw new ExportRefuse; // `StatutTelephone` tait l'erreur de lecture : ici, elle refuse tout
        }

        return $etats;
    }

    private function telephone(): OppositionsTelephone
    {
        return $this->telephone ??= $this->lire(fn (): OppositionsTelephone => OppositionsTelephone::lire($this->espace));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     *
     * @throws ExportRefuse
     */
    public function lire(Closure $lecture): mixed
    {
        try {
            return $this->pointDeSauvegarde ? DB::transaction($lecture) : $lecture(); // un échec ne casse pas la transaction de l'appelant
        } catch (Throwable $e) {
            JournalTelephone::erreur('opposition.export: oppositions illisibles, export refusé', ['workspace_id' => $this->espace], $e);

            throw new ExportRefuse;
        }
    }
}
