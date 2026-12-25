<?php

namespace App\Envoi\Serveur\Acces;

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\Serveur\GardeHoteServeur;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Smtp\ResolveurHote;
use App\Socle\Alertes\CanalEmail;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Changer l'accès au serveur d'envoi, en deux temps (ADR K0, D7 bis) : (1) la demande, déjà chiffrée, et un code envoyé au propriétaire ;
 * (2) le code, qui ne vaut que pour CETTE demande. Le changement et le retrait du feu vert sont une seule transaction.
 * Aucune connexion au serveur d'envoi ici : l'adresse est résolue et contrôlée, jamais appelée.
 */
final class ChangementAccesServeur
{
    public const CODE_VALIDITE_MINUTES = 10;

    public const ESSAIS_MAX = 5;

    public const CODES_PAR_FENETRE = 3;

    public const FENETRE_MINUTES = 15;

    public function __construct(
        private readonly DepotAccesServeur $acces,
        private readonly ResolveurHote $resolveur,
        private readonly CanalEmail $canal,
        private readonly DecisionFeuVert $feuVert,
        private readonly DepotSocle $journal,
    ) {}

    /**
     * @param  'pose'|'retire'  $geste
     * @return array{demande_id: string, expire_le: string}
     *
     * @throws ErreurCreation
     */
    public function demander(string $ws, string $userId, string $courrielProprietaire, string $source, string $geste, ?AccesServeur $nouveau): array
    {
        self::exigerTransportSur();
        $chiffre = ['acces_chiffre' => null, 'cle_empreinte' => null];
        if ($geste === 'pose') {
            if ($nouveau === null) {
                throw ErreurCreation::invalide('validation', 'L’accès à enregistrer est attendu.');
            }
            $chiffre = $this->acces->chiffrer($ws, $source, $nouveau);
            $this->exigerAdresseSure($nouveau->url); // résolution DNS : hors transaction
        }
        $controle = function () use ($ws, $source, $geste): void {
            if (! DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->exists()) {
                throw ErreurCreation::conflit('serveur_non_inscrit', 'Ce serveur n’est pas encore inscrit dans cet espace : l’administrateur l’inscrit d’abord (commande envoi:serveur).');
            }
            if ($geste === 'retire' && ! $this->lignes($ws, $source, 'actif')->exists()) {
                throw ErreurCreation::conflit('aucun_acces', 'Aucun accès n’est enregistré dans le CRM pour ce serveur.');
            }
        };
        $quoi = ($geste === 'pose' ? 'enregistrer un nouvel accès au serveur d’envoi' : 'retirer l’accès au serveur d’envoi') . " « {$source} »";

        return $this->emettre($ws, $userId, $courrielProprietaire, $source, $geste, $chiffre, '', $quoi, $controle);
    }

    /**
     * Émet LE code de confirmation des réglages d'envoi (un seul système : aussi {@see ChangementIpDomaine}, EM-12).
     *
     * @param  'pose'|'retire'  $geste
     * @param  array{acces_chiffre: ?string, cle_empreinte: ?string}  $chiffre
     * @param  string  $contenu  ce que le code autorise, mêlé à son empreinte ; vide : la ligne le porte déjà
     * @param  string  $quoi  suite de « Votre code pour … »
     * @param  Closure(): void  $controle  joué sous le verrou, avant toute écriture
     * @return array{demande_id: string, expire_le: string}
     *
     * @throws ErreurCreation
     */
    public function emettre(string $ws, string $userId, string $courrielProprietaire, string $source, string $geste, array $chiffre, string $contenu, string $quoi, Closure $controle): array
    {
        self::exigerTransportSur();
        $id = (string) Str::uuid();
        $code = sprintf('%06d', random_int(0, 999999));
        $expire = $this->sousVerrou($ws, function () use ($ws, $userId, $source, $geste, $chiffre, $contenu, $controle, $id, $code): string {
            $controle();
            $recents = DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)
                ->where('cree_le', '>', DB::raw("now() - interval '" . self::FENETRE_MINUTES . " minutes'"))->count();
            if ($recents >= self::CODES_PAR_FENETRE) {
                throw new ErreurCreation('code_trop_frequent', 'Trois codes ont déjà été envoyés ces 15 dernières minutes : patientez avant d’en demander un autre.', 429);
            }
            $this->clore($this->lignes($ws, $source, 'en_attente'));

            return (string) DB::selectOne(
                "INSERT INTO envoi_serveurs_acces (id, workspace_id, source, geste, acces_chiffre, cle_empreinte, demande_par, code_empreinte, expire_le)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, now() + interval '" . self::CODE_VALIDITE_MINUTES . " minutes') RETURNING expire_le",
                [$id, $ws, $source, $geste, $chiffre['acces_chiffre'], $chiffre['cle_empreinte'], $userId, self::empreinteCode($id, $code, $contenu)],
            )->expire_le;
        });
        if (! $this->canal->envoyerA($courrielProprietaire, 'Votre code pour le serveur d’envoi', "Votre code pour {$quoi} : {$code}\nIl est valable " . self::CODE_VALIDITE_MINUTES . ' minutes et ne sert qu’une fois. Si vous n’êtes pas à l’origine de cette demande, ne le donnez à personne et prévenez l’administrateur.')) {
            $this->sousVerrou($ws, fn () => $this->clore(DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)->where('id', $id)));

            throw new ErreurCreation('courriel_indisponible', 'Le courriel du code n’a pas pu partir : réessayez dans quelques minutes.', 503);
        }

        return ['demande_id' => $id, 'expire_le' => Carbon::parse($expire)->toIso8601String()];
    }

    /** @throws ErreurCreation 409 code faux, expiré, déjà utilisé, ou trop d'essais */
    public function confirmer(string $ws, string $userId, string $auteur, string $demandeId, #[SensitiveParameter] string $code): void
    {
        $this->consommer($ws, $userId, $demandeId, $code, '', function (string $source, string $geste) use ($ws, $userId, $auteur, $demandeId): void {
            $this->clore($this->lignes($ws, $source, 'actif'));
            $demande = DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)->where('id', $demandeId);
            $demande->update($geste === 'pose'
                ? ['etat' => 'actif', 'confirme_le' => DB::raw('now()')]
                : ['etat' => 'clos', 'confirme_le' => DB::raw('now()'), 'clos_le' => DB::raw('now()')]);
            $this->journal->journaliser($ws, 'serveur_envoi_acces_' . $geste, $userId, ['source' => $source]);
            $this->feuVert->decider($ws, 'retire', 'Accès au serveur d’envoi modifié : nouveau feu vert exigé.', $auteur, null);
        });
    }

    /**
     * Vérifie le code puis joue $appliquer dans la MÊME transaction : un échec de $appliquer défait tout. $appliquer ferme la demande.
     *
     * @param  string  $contenu  le même qu'à l'émission, sinon le code est refusé
     * @param  Closure(string $source, string $geste): void  $appliquer
     *
     * @throws ErreurCreation 409 code faux, expiré, déjà utilisé, pour un autre contenu, ou trop d'essais
     */
    public function consommer(string $ws, string $userId, string $demandeId, #[SensitiveParameter] string $code, string $contenu, Closure $appliquer): void
    {
        // Un code faux est dit APRÈS le COMMIT : le refus ne doit pas défaire le compte des essais.
        $accepte = $this->sousVerrou($ws, function () use ($ws, $userId, $demandeId, $code, $contenu, $appliquer): bool {
            // L'essai est compté AVANT la comparaison, en une seule instruction : des essais simultanés ne se partagent jamais un même compte.
            $d = DB::selectOne(
                "UPDATE envoi_serveurs_acces SET tentatives = tentatives + 1
                 WHERE id = ? AND workspace_id = ? AND demande_par = ? AND etat = 'en_attente' AND expire_le > now() AND tentatives < ?
                 RETURNING source, geste, code_empreinte",
                [$demandeId, $ws, $userId, self::ESSAIS_MAX],
            );
            if ($d === null || ! hash_equals((string) $d->code_empreinte, self::empreinteCode($demandeId, $code, $contenu))) {
                return false;
            }
            $appliquer((string) $d->source, (string) $d->geste);

            return true;
        });
        if (! $accepte) {
            throw ErreurCreation::conflit('code_invalide', 'Code invalide, expiré, déjà utilisé ou trop d’essais : demandez un nouveau code.');
        }
    }

    /** Le code est un secret : avant toute écriture, refuser un transport qui le laisserait dans un journal. */
    private static function exigerTransportSur(): void
    {
        if (! CanalEmail::transportSur()) {
            throw new ErreurCreation('transport_courriel_non_sur', 'Le courriel du code ne peut pas partir : le transport d’authentification n’est pas sûr (MAIL_MAILER_AUTH). Prévenez l’administrateur.', 503);
        }
    }

    private function exigerAdresseSure(#[SensitiveParameter] string $url): void
    {
        try {
            GardeHoteServeur::controlerAccesEnregistre($url, $this->resolveur);
        } catch (ServeurEnvoiRefuse) {
            throw ErreurCreation::invalide('adresse_refusee', 'Cette adresse est refusée : il faut une adresse https publique, sur le port 443, sans chemin.');
        }
    }

    private function lignes(string $ws, string $source, string $etat): Builder
    {
        return DB::table('envoi_serveurs_acces')->where('workspace_id', $ws)->where('source', $source)->where('etat', $etat);
    }

    /** Une ligne close perd son contenu chiffré : aucun ancien secret ne reste en base. */
    private function clore(Builder $lignes): void
    {
        $lignes->update(['etat' => 'clos', 'acces_chiffre' => null, 'clos_le' => DB::raw('now()')]);
    }

    /** HMAC lié à la demande, clé dérivée d'APP_KEY : retirer un accès reste possible si la clé de chiffrement est perdue. */
    private static function empreinteCode(string $demandeId, #[SensitiveParameter] string $code, string $contenu): string
    {
        return hash_hmac('sha256', strtolower($demandeId) . '|' . $code . ($contenu === '' ? '' : '|' . $contenu), hash_hmac('sha256', 'envoi_serveurs_acces:code', (string) config('app.key'), true));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     */
    private function sousVerrou(string $ws, Closure $f): mixed
    {
        return WorkspaceContext::run($ws, fn (): mixed => DB::transaction(function () use ($ws, $f): mixed {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_serveurs_acces|' . strtolower($ws)]);

            return $f();
        }));
    }
}
