<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Crm\Identite\CleDePersonne;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SONDE `A05-001` — LA FICHE 360° EST-ELLE ATTEIGNABLE, OUI OU NON ?
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * POURQUOI CETTE SONDE EXISTE, ET CE QU'ELLE NE FAIT PAS
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * `contacts.person_key` est la clé de rapprochement des personnes : sans elle,
 * la fiche 360° (`/console/personnes/{personKey}`) n'est offerte par le hub pour
 * AUCUNE personne, et le rapprochement entre univers ne peut pas fonctionner.
 *
 * Elle se calcule par HMAC-SHA256 avec un secret qui vit **côté site**
 * (`PII_ENCRYPTION_KEY`), et que le CRM doit recevoir sous le nom
 * `CRM_PERSON_KEY_SECRET`. Son défaut est la **chaîne vide**.
 *
 * ── LE VRAI DÉFAUT N'EST PAS QUE LE SECRET MANQUE. C'EST QUE RIEN NE SONNE ──
 *
 * Mesure du 2026-08-21 :
 *
 *   - la migration `2026_08_20_141000_remplir_cle_personne_sur_le_stock_contacts`
 *     s'AJOURNE proprement quand le secret est absent — elle le journalise UNE
 *     FOIS, au milieu d'un déploiement, et passe ;
 *   - `crm:remplir-cle-personne` n'est **PAS planifiée** (`routes/console.php` :
 *     aucune occurrence) : personne ne la rejoue jamais ;
 *   - **aucune sonde** ne vérifie ce secret.
 *
 * Autrement dit : le produit fonctionne, aucune erreur n'apparaît, et une
 * fonctionnalité entière — celle qui relie une personne à toute son histoire —
 * n'existe pas. *Une panne qui ne fait aucun bruit est une panne qu'on ne
 * répare jamais.* C'est exactement ce que le patron `A08-001 / B16-006` reproche
 * ailleurs à une commande qui a cessé de tourner sans que personne le voie.
 *
 * ⚠️ CETTE SONDE NE POSE PAS LE SECRET, et c'est délibéré : un secret de
 * production ne se pose pas depuis le dépôt (règle 6 du mandat d'audit). Elle
 * rend son absence AUDIBLE, et dit le geste exact qui la fait taire.
 *
 * ── Ce qu'elle rend ────────────────────────────────────────────────────────
 *
 *   CRITICAL  le secret est absent      → la fiche 360° est inatteignable
 *   WARNING   secret posé, stock à faire → il reste N fiches à rattacher
 *   CRITICAL  rien n'a pu être lu, ou un espace est illisible : elle ne conclut pas
 *   (rien)    secret posé, stock rempli  → le silence est alors mérité
 *
 * Elle sort en ÉCHEC dans les trois premiers cas : le crochet `onFailure()` de
 * `routes/console.php` transforme cet échec en alerte, comme pour les
 * partitions.
 */
class CrmSondeCleDePersonne extends Command
{
    use ParcourtLesEspaces;

    public const SIGNATURE_PLANIFIEE = 'crm:sonde-cle-personne';

    public const PREFIXE_ALERTE = '[A05-001] fiche 360 INATTEIGNABLE';

    protected $signature = self::SIGNATURE_PLANIFIEE;

    protected $description = 'Verifie que la cle de rapprochement des personnes est calculable et posee sur le stock.';

    public function handle(): int
    {
        // ── 1. LE SECRET ────────────────────────────────────────────────────
        if (CleDePersonne::secret() === '') {
            $message = self::PREFIXE_ALERTE . ' : `CRM_PERSON_KEY_SECRET` n\'est pas configure. '
                . 'La cle de rapprochement ne peut pas etre calculee, donc AUCUNE personne n\'a de '
                . 'fiche 360, et le rapprochement entre univers est inerte. '
                . 'GESTE : poser `CRM_PERSON_KEY_SECRET` = `PII_ENCRYPTION_KEY` du site '
                . '(Coolify -> Application -> Env vars, portee RUN), redemarrer, puis jouer '
                . '`php artisan crm:remplir-cle-personne`.';

            Log::critical($message);
            $this->error($message);

            return self::FAILURE;
        }

        // ── 2. LE STOCK ─────────────────────────────────────────────────────
        //
        // Un espace apres l'autre, contexte pose : sans lui, la RLS cache toutes les
        // lignes et la sonde annoncait « aucune fiche en attente » sans avoir rien lu.
        // Le filtre explicite evite qu'un role qui contourne la RLS compte double.
        //
        // ⚠️ `deleted_at IS NULL` : une fiche EN CORBEILLE n'a pas besoin de cle de
        // rapprochement — sa fiche 360 n'a pas a etre atteignable. La compter ferait
        // crier la sonde sur un stock que personne ne doit rattacher, et une alarme
        // qu'on ne peut pas eteindre finit ignoree.
        $n = [];
        $illisibles = 0;
        $this->dansChaqueEspace($this->additionner(static fn (string $espace): object => DB::table('contacts')->where('workspace_id', $espace)
            ->selectRaw("count(*) FILTER (WHERE deleted_at IS NULL AND person_key IS NULL AND btrim(email::text) <> '') AS restants,
                count(*) FILTER (WHERE deleted_at IS NULL AND person_key IS NOT NULL) AS rattachees,
                count(*) FILTER (WHERE deleted_at IS NULL AND COALESCE(btrim(email::text), '') = '') AS sans_adresse, count(*) AS lues")->firstOrFail(), $n, $illisibles), corbeille: true);
        $restants = $n['restants'] ?? 0;

        $manquee = $this->lectureManquee($n['lues'] ?? 0, $illisibles, 'personne');
        if ($manquee !== null) {
            Log::critical('[A05-001] ' . $manquee);
            $this->error($manquee);
        }

        if ($restants > 0) {
            $message = self::PREFIXE_ALERTE . ' : le secret est bien pose, mais ' . $restants
                . ' fiche(s) portent une adresse SANS cle de rapprochement. Leur fiche 360 reste '
                . 'inatteignable. GESTE : jouer `php artisan crm:remplir-cle-personne` '
                . '(rejouable, elle reprend ou elle en etait).';

            Log::warning($message);
            $this->warn($message);

            return self::FAILURE;
        }

        if ($manquee !== null) {
            return self::FAILURE;
        }

        // ── 3. LE SILENCE MERITE, MAIS PAS MUET ─────────────────────────────
        //
        // ⚠️ « Aucune fiche en attente » est VRAI et pourtant trompeur : la sonde
        // ne compte que les fiches qui portent une ADRESSE, parce que la cle se
        // calcule sur elle. Mesure du 2026-08-21 en production :
        //
        //     1 319 567  contacts au total
        //       410 481  avec une adresse .... rattachables, et rattaches
        //       909 086  SANS adresse ........ hors de portee, par construction
        //
        // Un operateur qui lit « rien a faire » peut en conclure que toutes les
        // personnes ont une fiche 360. Ce n'est pas le cas, et ce n'est pas un
        // defaut a reparer : c'est une couverture a connaitre. La sonde la DIT.
        $this->info(sprintf(
            'Cle de rapprochement : secret pose, aucune fiche en attente. '
            . 'Couverture : %s fiche(s) rattachee(s) ; %s sans adresse, donc hors de portee '
            . 'du rapprochement (la cle se calcule sur l adresse).',
            number_format($n['rattachees'] ?? 0, 0, ',', ' '),
            number_format($n['sans_adresse'] ?? 0, 0, ',', ' '),
        ));

        return self::SUCCESS;
    }
}
