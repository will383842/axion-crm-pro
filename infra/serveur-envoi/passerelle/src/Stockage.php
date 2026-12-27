<?php

declare(strict_types=1);

namespace Passerelle;

use PDO;

/**
 * SQLite local. Journal des commandes en AJOUT SEUL (déclencheurs), nonces persistants,
 * événements numérotés par espace sans trou (numéro réservé dans la même transaction).
 */
final class Stockage
{
    public const RETENTION_EVENEMENTS = 30 * 86400;

    public const RETENTION_NONCES = 600;

    /** Durée pendant laquelle un retrait (C3-1) refuse l'injection de l'identifiant ; la ligne, elle, n'est jamais effacée. */
    public const RETENTION_RETRAITS = 30 * 86400;

    /** Une réservation « en cours » plus vieille que cela est considérée abandonnée (processus disparu). */
    public const DELAI_RESERVATION = 60;

    public const TYPE_EVENEMENT = '/^[a-z][a-z0-9_]{0,63}$/';

    private PDO $pdo;

    private bool $purgeActive;

    /**
     * @param \Closure():int $horloge
     * @param bool|null      $purgeActive null = lu de PASSERELLE_PURGE_ACTIVE (faux par défaut : la purge ne fait rien)
     */
    public function __construct(private readonly string $fichier, private readonly \Closure $horloge, ?bool $purgeActive = null, int $busyTimeoutMs = 5000)
    {
        $busyTimeoutMs = max(0, min(60_000, $busyTimeoutMs));
        $this->purgeActive = $purgeActive ?? Configuration::purgeActive();
        // Droits 0600 posés par le code (fichier, -wal et -shm héritent du mode du fichier) : umask restrictif à la création.
        $ancienUmask = umask(0077);
        try {
            $this->pdo = new PDO('sqlite:'.$fichier);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->pdo->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA busy_timeout='.$busyTimeoutMs.';');
            $this->migrer();
        } finally {
            umask($ancienUmask);
        }
        foreach (['', '-wal', '-shm'] as $suffixe) {
            if (is_file($fichier.$suffixe)) {
                @chmod($fichier.$suffixe, 0600);
            }
        }
    }

    /**
     * Identifiant d'ÉPOQUE de la base, tiré au hasard à sa création (16 hexadécimaux). Une base recréée a une autre
     * époque : les event_id changent et les curseurs de l'ancienne base ne sont plus crus (409).
     */
    public function epoque(): string
    {
        return (string) $this->pdo->query("SELECT valeur FROM meta WHERE cle='epoque'")->fetchColumn();
    }

    private function migrer(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS meta (cle TEXT PRIMARY KEY, valeur TEXT NOT NULL) WITHOUT ROWID');
        $this->pdo->prepare("INSERT OR IGNORE INTO meta (cle, valeur) VALUES ('epoque', ?)")->execute([bin2hex(random_bytes(8))]);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS nonces (
  workspace_id TEXT NOT NULL, nonce TEXT NOT NULL, vu_le INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, nonce)) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS journal_commandes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  workspace_id TEXT NOT NULL, commande_id TEXT NOT NULL, operation TEXT NOT NULL,
  empreinte_corps TEXT NOT NULL, statut INTEGER NOT NULL, reponse TEXT NOT NULL, cree_le INTEGER NOT NULL,
  UNIQUE (workspace_id, commande_id));
CREATE TRIGGER IF NOT EXISTS journal_no_update BEFORE UPDATE ON journal_commandes
  BEGIN SELECT RAISE(ABORT, 'journal en ajout seul'); END;
CREATE TRIGGER IF NOT EXISTS journal_no_delete BEFORE DELETE ON journal_commandes
  BEGIN SELECT RAISE(ABORT, 'journal en ajout seul'); END;
CREATE TABLE IF NOT EXISTS commandes_etat (
  workspace_id TEXT NOT NULL, commande_id TEXT NOT NULL, operation TEXT NOT NULL, empreinte_corps TEXT NOT NULL,
  etat TEXT NOT NULL CHECK (etat IN ('en_cours','echec','ok')), tentatives INTEGER NOT NULL, maj_le INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, commande_id)) WITHOUT ROWID;
CREATE TRIGGER IF NOT EXISTS commandes_etat_no_delete BEFORE DELETE ON commandes_etat
  BEGIN SELECT RAISE(ABORT, 'etat de commande en ajout seul'); END;
CREATE TRIGGER IF NOT EXISTS commandes_etat_ok_final BEFORE UPDATE ON commandes_etat
  WHEN OLD.etat = 'ok' OR NEW.empreinte_corps <> OLD.empreinte_corps OR NEW.operation <> OLD.operation
  BEGIN SELECT RAISE(ABORT, 'commande terminee ou corps different'); END;
CREATE TABLE IF NOT EXISTS sequences (workspace_id TEXT PRIMARY KEY, dernier INTEGER NOT NULL) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS evenements (
  workspace_id TEXT NOT NULL, sequence INTEGER NOT NULL, type TEXT NOT NULL,
  donnees TEXT NOT NULL, cree_le INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, sequence)) WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS evenements_cree_le ON evenements (workspace_id, cree_le, sequence);
CREATE TABLE IF NOT EXISTS purge_borne (workspace_id TEXT PRIMARY KEY, dernier_purge INTEGER NOT NULL) WITHOUT ROWID;
CREATE TRIGGER IF NOT EXISTS purge_borne_no_delete BEFORE DELETE ON purge_borne
  BEGIN SELECT RAISE(ABORT, 'borne de purge definitive'); END;
CREATE TRIGGER IF NOT EXISTS purge_borne_no_recul BEFORE UPDATE ON purge_borne
  WHEN NEW.dernier_purge < OLD.dernier_purge
  BEGIN SELECT RAISE(ABORT, 'la borne de purge ne recule jamais'); END;
CREATE TABLE IF NOT EXISTS loghook_vus (
  workspace_id TEXT NOT NULL, source TEXT NOT NULL, id_kumo TEXT NOT NULL, type TEXT NOT NULL,
  PRIMARY KEY (workspace_id, source, id_kumo, type)) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS loghook_sources (
  workspace_id TEXT NOT NULL, source TEXT NOT NULL, dernier_src_seq INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, source)) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS loghook_src_vus (
  workspace_id TEXT NOT NULL, source TEXT NOT NULL, src_seq INTEGER NOT NULL, vu_le INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, source, src_seq)) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS loghook_verifie (
  workspace_id TEXT NOT NULL, source TEXT NOT NULL, jusqu INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, source)) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS loghook_compteurs (
  workspace_id TEXT PRIMARY KEY, rebonds_durs INTEGER NOT NULL) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS loghook_journal (
  id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, genre TEXT NOT NULL,
  id_kumo TEXT NOT NULL, detail TEXT NOT NULL, cree_le INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS loghook_journal_ws_genre ON loghook_journal (workspace_id, genre, id_kumo);
CREATE INDEX IF NOT EXISTS loghook_journal_genre_date ON loghook_journal (genre, cree_le);
CREATE TABLE IF NOT EXISTS loghook_passages (nom TEXT PRIMARY KEY, dernier INTEGER NOT NULL) WITHOUT ROWID;
CREATE TRIGGER IF NOT EXISTS loghook_journal_no_update BEFORE UPDATE ON loghook_journal
  BEGIN SELECT RAISE(ABORT, 'journal en ajout seul'); END;
CREATE TRIGGER IF NOT EXISTS loghook_journal_no_delete BEFORE DELETE ON loghook_journal
  BEGIN SELECT RAISE(ABORT, 'journal en ajout seul'); END;
CREATE TABLE IF NOT EXISTS injections (
  workspace_id TEXT NOT NULL, id_injection TEXT NOT NULL, empreinte TEXT NOT NULL,
  etat TEXT NOT NULL CHECK (etat IN ('en_cours','en_file','refuse','incertain','retire')),
  statut INTEGER, reponse TEXT, instant INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, id_injection)) WITHOUT ROWID;
CREATE TRIGGER IF NOT EXISTS injections_no_delete BEFORE DELETE ON injections
  BEGIN SELECT RAISE(ABORT, 'injections en ajout seul'); END;
CREATE TABLE IF NOT EXISTS compteurs_abus (
  workspace_id TEXT NOT NULL, id_injection TEXT NOT NULL, domaine TEXT NOT NULL, instant INTEGER NOT NULL, rendu INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, id_injection)) WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS compteurs_abus_instant ON compteurs_abus (instant);
CREATE TRIGGER IF NOT EXISTS compteurs_abus_no_delete BEFORE DELETE ON compteurs_abus
  BEGIN SELECT RAISE(ABORT, 'compteurs en ajout seul'); END;
CREATE TABLE IF NOT EXISTS pauses_abus (
  id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, motif TEXT NOT NULL, pose_le INTEGER NOT NULL, leve_le INTEGER);
CREATE TRIGGER IF NOT EXISTS pauses_abus_no_delete BEFORE DELETE ON pauses_abus
  BEGIN SELECT RAISE(ABORT, 'pauses en ajout seul'); END;
CREATE TABLE IF NOT EXISTS retraits (
  workspace_id TEXT NOT NULL, id_injection TEXT NOT NULL, retire_le INTEGER NOT NULL,
  PRIMARY KEY (workspace_id, id_injection)) WITHOUT ROWID;
CREATE TRIGGER IF NOT EXISTS retraits_no_update BEFORE UPDATE ON retraits
  BEGIN SELECT RAISE(ABORT, 'retraits en ajout seul'); END;
CREATE TRIGGER IF NOT EXISTS retraits_no_delete BEFORE DELETE ON retraits
  BEGIN SELECT RAISE(ABORT, 'retraits en ajout seul'); END;
CREATE TABLE IF NOT EXISTS suspensions (
  workspace_id TEXT NOT NULL, id_kumo TEXT NOT NULL, note_le INTEGER NOT NULL, levee_le INTEGER,
  PRIMARY KEY (workspace_id, id_kumo)) WITHOUT ROWID;
CREATE TRIGGER IF NOT EXISTS suspensions_no_delete BEFORE DELETE ON suspensions
  BEGIN SELECT RAISE(ABORT, 'suspensions en ajout seul'); END;
CREATE TRIGGER IF NOT EXISTS suspensions_levee_seule BEFORE UPDATE ON suspensions
  WHEN OLD.levee_le IS NOT NULL OR NEW.levee_le IS NULL OR NEW.workspace_id <> OLD.workspace_id
    OR NEW.id_kumo <> OLD.id_kumo OR NEW.note_le <> OLD.note_le
  BEGIN SELECT RAISE(ABORT, 'une suspension se leve une fois, rien d autre'); END;
CREATE TABLE IF NOT EXISTS arrets_ordre (
  rang INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, commande_id TEXT NOT NULL,
  operation TEXT NOT NULL CHECK (operation IN ('pause','reprise')), recu_le INTEGER NOT NULL);
CREATE UNIQUE INDEX IF NOT EXISTS arrets_ordre_reprise ON arrets_ordre (workspace_id, commande_id) WHERE operation='reprise';
CREATE INDEX IF NOT EXISTS arrets_ordre_ws ON arrets_ordre (workspace_id, operation, rang);
CREATE TRIGGER IF NOT EXISTS arrets_ordre_no_update BEFORE UPDATE ON arrets_ordre
  BEGIN SELECT RAISE(ABORT, 'ordre en ajout seul'); END;
CREATE TRIGGER IF NOT EXISTS arrets_ordre_no_delete BEFORE DELETE ON arrets_ordre
  BEGIN SELECT RAISE(ABORT, 'ordre en ajout seul'); END;
CREATE TABLE IF NOT EXISTS arrets_leves (workspace_id TEXT PRIMARY KEY, rang INTEGER NOT NULL) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS sources_vues (nom TEXT PRIMARY KEY, vu_le INTEGER NOT NULL) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS purge_etat (ouverte INTEGER NOT NULL);
INSERT INTO purge_etat SELECT 0 WHERE NOT EXISTS (SELECT 1 FROM purge_etat);
CREATE TRIGGER IF NOT EXISTS evenements_no_update BEFORE UPDATE ON evenements
  BEGIN SELECT RAISE(ABORT, 'evenement immuable'); END;
CREATE TRIGGER IF NOT EXISTS evenements_no_delete_recent BEFORE DELETE ON evenements
  WHEN (SELECT ouverte FROM purge_etat) = 0
  BEGIN SELECT RAISE(ABORT, 'evenement garde 30 jours'); END;
SQL);
    }

    private function now(): int
    {
        return ($this->horloge)();
    }

    /** @param \Closure():mixed $f */
    private function transaction(\Closure $f): mixed
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $r = $f();
            $this->pdo->exec('COMMIT');

            return $r;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Vrai si le nonce est nouveau (et le retient). Faux = rejeu. */
    public function retenirNonce(string $ws, string $nonce): bool
    {
        return (bool) $this->transaction(function () use ($ws, $nonce): bool {
            $this->pdo->prepare('DELETE FROM nonces WHERE vu_le < ?')->execute([$this->now() - self::RETENTION_NONCES]);
            $st = $this->pdo->prepare('INSERT OR IGNORE INTO nonces (workspace_id, nonce, vu_le) VALUES (?,?,?)');
            $st->execute([$ws, $nonce, $this->now()]);

            return $st->rowCount() === 1;
        });
    }

    public function etatCommande(string $ws, string $id): ?string
    {
        $st = $this->pdo->prepare('SELECT etat FROM commandes_etat WHERE workspace_id=? AND commande_id=?');
        $st->execute([$ws, $id]);
        $e = $st->fetchColumn();

        return $e === false ? null : (string) $e;
    }

    /**
     * Réserve le commande_id AVANT tout appel à KumoMTA (INSERT « en_cours » sous clé primaire, en transaction immédiate).
     * Une seule requête obtient « executer » ; les autres « attendre » (ou « rejouer » si déjà terminée, « conflit » si
     * le corps diffère). Un échec antérieur (« echec ») ou une réservation abandonnée se reprennent : le commande_id
     * n'est jamais perdu.
     *
     * @return array{action:'executer'|'attendre'|'conflit'|'rejouer',statut?:int,reponse?:string}
     */
    public function reserverCommande(string $ws, string $id, string $operation, string $empreinte): array
    {
        /** @var array{action:'executer'|'attendre'|'conflit'|'rejouer',statut?:int,reponse?:string} */
        return $this->transaction(function () use ($ws, $id, $operation, $empreinte): array {
            $st = $this->pdo->prepare('SELECT empreinte_corps, etat, maj_le FROM commandes_etat WHERE workspace_id=? AND commande_id=?');
            $st->execute([$ws, $id]);
            $r = $st->fetch();
            if ($r === false) {
                $this->pdo->prepare('INSERT INTO commandes_etat (workspace_id, commande_id, operation, empreinte_corps, etat, tentatives, maj_le) VALUES (?,?,?,?,?,1,?)')
                    ->execute([$ws, $id, $operation, $empreinte, 'en_cours', $this->now()]);

                return ['action' => 'executer'];
            }
            if (! hash_equals((string) $r['empreinte_corps'], $empreinte)) {
                return ['action' => 'conflit'];
            }
            if ($r['etat'] === 'ok') {
                $j = $this->pdo->prepare('SELECT statut, reponse FROM journal_commandes WHERE workspace_id=? AND commande_id=?');
                $j->execute([$ws, $id]);
                $f = $j->fetch();

                return ['action' => 'rejouer', 'statut' => (int) $f['statut'], 'reponse' => (string) $f['reponse']];
            }
            if ($r['etat'] === 'en_cours' && $this->now() - (int) $r['maj_le'] <= self::DELAI_RESERVATION) {
                return ['action' => 'attendre'];
            }
            // « echec » (réessai demandé par K1 avec le même identifiant) ou réservation abandonnée : on reprend.
            $this->pdo->prepare("UPDATE commandes_etat SET etat='en_cours', tentatives = tentatives + 1, maj_le=? WHERE workspace_id=? AND commande_id=?")
                ->execute([$this->now(), $ws, $id]);

            return ['action' => 'executer'];
        });
    }

    /** Succès : réponse définitive au journal (ajout seul) et état « ok », dans une même transaction. */
    public function terminerCommande(string $ws, string $id, string $operation, int $statut, string $reponse): void
    {
        $this->transaction(function () use ($ws, $id, $operation, $statut, $reponse): null {
            $st = $this->pdo->prepare('SELECT empreinte_corps FROM commandes_etat WHERE workspace_id=? AND commande_id=?');
            $st->execute([$ws, $id]);
            $empreinte = (string) $st->fetchColumn();
            $this->pdo->prepare('INSERT OR IGNORE INTO journal_commandes (workspace_id, commande_id, operation, empreinte_corps, statut, reponse, cree_le) VALUES (?,?,?,?,?,?,?)')
                ->execute([$ws, $id, $operation, $empreinte, $statut, $reponse, $this->now()]);
            $this->pdo->prepare("UPDATE commandes_etat SET etat='ok', maj_le=? WHERE workspace_id=? AND commande_id=? AND etat <> 'ok'")
                ->execute([$this->now(), $ws, $id]);

            return null;
        });
    }

    /** Échec (KumoMTA refuse ou panne) : le commande_id reste utilisable, le client peut rejouer. */
    public function echouerCommande(string $ws, string $id): void
    {
        $this->pdo->prepare("UPDATE commandes_etat SET etat='echec', maj_le=? WHERE workspace_id=? AND commande_id=? AND etat='en_cours'")
            ->execute([$this->now(), $ws, $id]);
    }

    /**
     * Réserve l'id_injection AVANT tout appel à KumoMTA (même schéma que les commandes). La table ne garde ni adresse ni
     * message : seulement l'empreinte du corps exact. « executer » = cette requête appelle le moteur ; « attendre » = une
     * autre est en cours ; « rejouer » = réponse déjà connue (un état « incertain » n'est JAMAIS ré-exécuté) ;
     * « conflit » = même id, autre corps ; « incertaine » = réservation abandonnée (processus disparu, peut-être après
     * l'appel du moteur) : jamais ré-exécutée. Seule une réservation RENDUE (instant = 0 : rien n'est parti) se reprend, avec
     * le corps présenté, même recomposé (le CRM change Message-ID et date à chaque passage).
     *
     * @return array{action:'executer'|'attendre'|'conflit'|'rejouer'|'incertaine',statut?:int,reponse?:string}
     */
    public function reserverInjection(string $ws, string $id, string $empreinte): array
    {
        /** @var array{action:'executer'|'attendre'|'conflit'|'rejouer'|'incertaine',statut?:int,reponse?:string} */
        return $this->transaction(function () use ($ws, $id, $empreinte): array {
            $st = $this->pdo->prepare('SELECT empreinte, etat, statut, reponse, instant FROM injections WHERE workspace_id=? AND id_injection=?');
            $st->execute([$ws, $id]);
            $r = $st->fetch();
            if ($r === false) {
                $this->pdo->prepare("INSERT INTO injections (workspace_id, id_injection, empreinte, etat, instant) VALUES (?,?,?,'en_cours',?)")
                    ->execute([$ws, $id, $empreinte, $this->now()]);

                return ['action' => 'executer'];
            }
            if ($r['etat'] === 'en_cours' && (int) $r['instant'] === 0) {
                $this->pdo->prepare("UPDATE injections SET instant=?, empreinte=? WHERE workspace_id=? AND id_injection=? AND etat='en_cours' AND instant=0")
                    ->execute([$this->now(), $empreinte, $ws, $id]);

                return ['action' => 'executer'];
            }
            if (! hash_equals((string) $r['empreinte'], $empreinte)) {
                return ['action' => 'conflit'];
            }
            if ($r['etat'] !== 'en_cours') {
                return ['action' => 'rejouer', 'statut' => (int) ($r['statut'] ?? 200), 'reponse' => (string) ($r['reponse'] ?? '{}')];
            }

            return ['action' => $this->now() - (int) $r['instant'] <= self::DELAI_RESERVATION ? 'attendre' : 'incertaine'];
        });
    }

    /** Issue connue : réponse définitive gardée pour le rejeu. Seule une ligne « en_cours » change. */
    public function terminerInjection(string $ws, string $id, string $etat, int $statut, string $reponse): void
    {
        $this->pdo->prepare("UPDATE injections SET etat=?, statut=?, reponse=?, instant=? WHERE workspace_id=? AND id_injection=? AND etat='en_cours'")
            ->execute([$etat, $statut, $reponse, $this->now(), $ws, $id]);
    }

    /** Rend la réservation sans rien effacer : reprenable tout de suite. SEULEMENT s'il est certain que rien n'est parti. */
    public function rendreInjection(string $ws, string $id): void
    {
        $this->pdo->prepare("UPDATE injections SET instant=0 WHERE workspace_id=? AND id_injection=? AND etat='en_cours'")
            ->execute([$ws, $id]);
    }

    /**
     * ENV-L1B : compte la place AVANT l'appel du moteur, en UNE transaction immédiate (pas de course entre requêtes).
     * Un plafond atteint pose la pause de l'espace ; seul `leverPauseAbus` (console du serveur) la lève.
     *
     * @param array{jour:int,heure:int,domaine_jour:int,global_jour:int} $plafonds
     * @return 'pause_abus'|'plafond'|'debit'|null motif du refus ; null : place prise
     */
    public function prendrePlace(string $ws, string $id, string $domaine, array $plafonds, int $debitMinute): ?string
    {
        return $this->transaction(function () use ($ws, $id, $domaine, $plafonds, $debitMinute): ?string {
            $st = $this->pdo->prepare('SELECT 1 FROM pauses_abus WHERE workspace_id=? AND leve_le IS NULL');
            $st->execute([$ws]);
            if ($st->fetchColumn() !== false) {
                return 'pause_abus';
            }
            $st = $this->pdo->prepare('SELECT 1 FROM compteurs_abus WHERE workspace_id=? AND id_injection=? AND rendu=0');
            $st->execute([$ws, $id]);
            if ($st->fetchColumn() !== false) {
                return null; // réservation reprise : déjà comptée
            }
            $n = $this->now();
            $jour = (new \DateTimeImmutable('@'.$n))->setTimezone(new \DateTimeZone('Europe/Paris'))->setTime(0, 0)->getTimestamp();
            $compte = function (int $depuis, string $filtre = '1', array $args = []): int {
                $st = $this->pdo->prepare('SELECT COUNT(*) FROM compteurs_abus WHERE rendu=0 AND instant >= ? AND '.$filtre);
                $st->execute([$depuis, ...$args]);

                return (int) $st->fetchColumn();
            };
            if ($compte($jour, 'workspace_id=?', [$ws]) >= $plafonds['jour']
                || $compte($n - $n % 3600, 'workspace_id=?', [$ws]) >= $plafonds['heure']
                || $compte($jour, 'domaine=?', [$domaine]) >= $plafonds['domaine_jour']
                || $compte($jour) >= $plafonds['global_jour']) {
                $this->pdo->prepare("INSERT INTO pauses_abus (workspace_id, motif, pose_le) VALUES (?,'plafond',?)")->execute([$ws, $n]);

                return 'plafond';
            }
            if ($compte($n - 59) >= $debitMinute) {
                return 'debit';
            }
            $this->pdo->prepare('INSERT INTO compteurs_abus (workspace_id, id_injection, domaine, instant, rendu) VALUES (?,?,?,?,0)
                ON CONFLICT (workspace_id, id_injection) DO UPDATE SET domaine=excluded.domaine, instant=excluded.instant, rendu=0')
                ->execute([$ws, $id, $domaine, $n]);

            return null;
        });
    }

    /** Rien n'a été accepté par le moteur : la place est rendue (la ligne reste). */
    public function rendrePlace(string $ws, string $id): void
    {
        $this->pdo->prepare('UPDATE compteurs_abus SET rendu=1 WHERE workspace_id=? AND id_injection=?')->execute([$ws, $id]);
    }

    public function leverPauseAbus(string $ws): int
    {
        $st = $this->pdo->prepare('UPDATE pauses_abus SET leve_le=? WHERE workspace_id=? AND leve_le IS NULL');
        $st->execute([$this->now(), $ws]);

        return $st->rowCount();
    }

    /**
     * Liste de retrait (C3-1) : inscrit les identifiants de CET espace, en ajout seul et en une transaction (tout ou rien).
     * Un identifiant déjà inscrit garde sa date d'origine. Aucune adresse, aucun message.
     *
     * @param list<string> $ids
     */
    public function inscrireRetraits(string $ws, array $ids): void
    {
        $this->transaction(function () use ($ws, $ids): null {
            $st = $this->pdo->prepare('INSERT OR IGNORE INTO retraits (workspace_id, id_injection, retire_le) VALUES (?,?,?)');
            foreach ($ids as $id) {
                $st->execute([$ws, $id, $this->now()]);
            }

            return null;
        });
    }

    /** Vrai si CET espace a réservé cette injection (quel qu'en soit l'état). */
    public function injectionConnue(string $ws, string $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM injections WHERE workspace_id=? AND id_injection=?');
        $st->execute([$ws, $id]);

        return $st->fetchColumn() !== false;
    }

    /** Note l'identifiant de suspension rendu par KumoMTA pour CET espace (C4-A). */
    public function noterSuspension(string $ws, string $idKumo): void
    {
        $this->transaction(function () use ($ws, $idKumo): null {
            $this->pdo->prepare('INSERT OR IGNORE INTO suspensions (workspace_id, id_kumo, note_le) VALUES (?,?,?)')
                ->execute([$ws, $idKumo, $this->now()]);

            return null;
        });
    }

    /**
     * Retient chaque nom d'une liste de sources VALIDE (ajout seul) : la pause les suspend même si le fichier devient faux.
     *
     * @param list<string> $noms
     */
    public function noterSources(array $noms): void
    {
        $st = $this->pdo->prepare('INSERT OR IGNORE INTO sources_vues (nom, vu_le) VALUES (?,?)');
        foreach (array_diff($noms, $this->sourcesVues()) as $nom) { // aucune écriture si tout est déjà connu
            $st->execute([$nom, $this->now()]);
        }
    }

    /** @return list<string> */
    public function sourcesVues(): array
    {
        $st = $this->pdo->prepare('SELECT nom FROM sources_vues ORDER BY nom');
        $st->execute();

        return array_values(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<string> suspensions notées et non levées de CET espace, jamais celles d'un autre */
    public function suspensionsActives(string $ws): array
    {
        $st = $this->pdo->prepare('SELECT id_kumo FROM suspensions WHERE workspace_id=? AND levee_le IS NULL ORDER BY note_le, id_kumo');
        $st->execute([$ws]);

        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function lever(string $ws, string $idKumo): void
    {
        $this->transaction(function () use ($ws, $idKumo): null {
            $this->pdo->prepare('UPDATE suspensions SET levee_le=? WHERE workspace_id=? AND id_kumo=? AND levee_le IS NULL')
                ->execute([$this->now(), $ws, $idKumo]);

            return null;
        });
    }

    /** Une pause prend un rang à CHAQUE exécution : rejouée après une reprise, elle arrête de nouveau (dans le doute, fermé). */
    public function noterPause(string $ws, string $id): void
    {
        $this->pdo->prepare("INSERT INTO arrets_ordre (workspace_id, commande_id, operation, recu_le) VALUES (?,?,'pause',?)")->execute([$ws, $id, $this->now()]);
    }

    /** Une reprise garde le rang de sa PREMIÈRE réception : renvoyée plus tard, elle ne lève pas un arrêt arrivé entre-temps. */
    public function rangReprise(string $ws, string $id): int
    {
        $this->pdo->prepare("INSERT OR IGNORE INTO arrets_ordre (workspace_id, commande_id, operation, recu_le) VALUES (?,?,'reprise',?)")->execute([$ws, $id, $this->now()]);
        $st = $this->pdo->prepare("SELECT rang FROM arrets_ordre WHERE workspace_id=? AND commande_id=? AND operation='reprise'");
        $st->execute([$ws, $id]);

        return (int) $st->fetchColumn();
    }

    public function pauseApres(string $ws, int $rang): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM arrets_ordre WHERE workspace_id=? AND operation='pause' AND rang > ? LIMIT 1");
        $st->execute([$ws, $rang]);

        return $st->fetchColumn() !== false;
    }

    /** Lève les arrêts reçus AVANT ce rang ; un arrêt plus récent reste. */
    public function leverArret(string $ws, int $rang): void
    {
        $this->pdo->prepare('INSERT INTO arrets_leves (workspace_id, rang) VALUES (?,?) ON CONFLICT (workspace_id) DO UPDATE SET rang = MAX(rang, excluded.rang)')->execute([$ws, $rang]);
    }

    /** @return list<string> espaces dont une pause n'est pas levée */
    public function espacesArretes(): array
    {
        return array_map('strval', $this->pdo->query("SELECT DISTINCT o.workspace_id FROM arrets_ordre o LEFT JOIN arrets_leves l ON l.workspace_id = o.workspace_id
            WHERE o.operation='pause' AND o.rang > COALESCE(l.rang, 0) ORDER BY o.workspace_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Met le fichier de KumoMTA d'accord avec la base, une écriture à la fois. Il ne perd un espace, et un fichier douteux n'est remplacé,
     * que par la reprise d'un humain ($repris). Un espace du fichier inconnu de la base (base perdue) y reste ; après un fichier douteux, tous les
     * espaces de la passerelle ($espaces) sauf $repris y entrent : la base a pu être perdue aussi, chacun attend sa propre reprise.
     * Réécrit même sans changement : l'écriture précédente a pu ne pas être confirmée par le disque.
     *
     * @param list<string> $espaces
     *
     * @return bool faux si un espace est arrêté par doute : fichier douteux (tous, laissé tel quel), ou arrêt inconnu de la base
     */
    public function ecrireArrets(Arret $arret, array $espaces, ?string $repris = null): bool
    {
        return (bool) $this->transaction(function () use ($arret, $espaces, $repris): bool {
            $connus = $arret->lire();
            if ($connus === null && $repris === null) {
                if (! $arret->accessible()) {
                    throw new \RuntimeException('arret_non_ecrit');
                }

                return false;
            }
            $demandes = $this->espacesArretes();
            $voulus = array_values(array_unique([...$demandes, ...array_diff($connus ?? $espaces, [$repris])]));
            sort($voulus, SORT_STRING);
            $arret->ecrire($voulus);

            return array_diff($voulus, $demandes) === [];
        });
    }

    /** @return resource|null verrou de l'espace pour les appels pause/reprise du moteur ; null s'il est pris, ou si son fichier ne s'ouvre pas
     *  (une pause suspend alors quand même, une reprise échoue). Rendu si le processus meurt. */
    public function verrouArret(string $ws)
    {
        $h = @fopen($this->fichier.'.'.$ws.'.verrou', 'c');

        return $h !== false && flock($h, LOCK_EX | LOCK_NB) ? $h : null;
    }

    /** Vrai si l'identifiant a été retiré dans cet espace depuis moins de RETENTION_RETRAITS. Jamais lu dans un autre espace. */
    public function estRetire(string $ws, string $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM retraits WHERE workspace_id=? AND id_injection=? AND retire_le > ?');
        $st->execute([$ws, $id, $this->now() - self::RETENTION_RETRAITS]);

        return $st->fetchColumn() !== false;
    }

    /** État public d'une injection de CET espace ; ligne absente ou simple réservation : `inconnu` (jamais d'indice sur un autre espace). */
    public function etatInjection(string $ws, string $id): string
    {
        if ($this->estRetire($ws, $id)) {
            return 'retire'; // le retrait prime sur tout état gardé : échec fermé
        }
        $st = $this->pdo->prepare('SELECT etat FROM injections WHERE workspace_id=? AND id_injection=?');
        $st->execute([$ws, $id]);
        $etat = $st->fetchColumn();

        return is_string($etat) && in_array($etat, ['en_file', 'refuse', 'incertain', 'retire'], true) ? $etat : 'inconnu';
    }

    public function nombreCommandes(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM journal_commandes')->fetchColumn();
    }

    /**
     * Ajoute un événement ; sa date est TOUJOURS celle de l'horloge (jamais fournie par l'appelant : la purge se fie
     * à l'ordre). Le type doit être lisible par K1 ; `id_injection`, s'il est donné, est une chaîne de 128 octets au plus.
     *
     * @param array<string,mixed> $donnees
     */
    public function ajouterEvenement(string $ws, string $type, array $donnees): int
    {
        if (preg_match(self::TYPE_EVENEMENT, $type) !== 1) {
            throw new \InvalidArgumentException('type d\'événement invalide');
        }
        if (isset($donnees['id_injection']) && (! is_string($donnees['id_injection']) || strlen($donnees['id_injection']) > 128)) {
            throw new \InvalidArgumentException('id_injection invalide');
        }

        return (int) $this->transaction(fn (): int => $this->insererEvenement($ws, $type, $donnees));
    }

    /** À appeler DANS une transaction : réserve le numéro suivant et écrit l'événement. */
    private function insererEvenement(string $ws, string $type, array $donnees): int
    {
        $this->pdo->prepare('INSERT OR IGNORE INTO sequences (workspace_id, dernier) VALUES (?,0)')->execute([$ws]);
        $this->pdo->prepare('UPDATE sequences SET dernier = dernier + 1 WHERE workspace_id=?')->execute([$ws]);
        $st = $this->pdo->prepare('SELECT dernier FROM sequences WHERE workspace_id=?');
        $st->execute([$ws]);
        $seq = (int) $st->fetchColumn();
        // L'encodage JSON peut échouer APRÈS la réservation : la transaction annule alors tout.
        $json = json_encode($donnees, JSON_THROW_ON_ERROR);
        $this->pdo->prepare('INSERT INTO evenements (workspace_id, sequence, type, donnees, cree_le) VALUES (?,?,?,?,?)')
            ->execute([$ws, $seq, $type, $json, $this->now()]);

        return $seq;
    }

    /**
     * K7 : ingestion ATOMIQUE d'un enregistrement du log hook (dédoublonnage, trou de source, compteur d'observation,
     * événement numéroté, journal) en UNE transaction : un arrêt brutal ne laisse ni doublon ni trou.
     * Les événements `rebond_dur` des $observationMax premiers (par espace) portent `observation=true`.
     * `action_auto` vaut toujours « aucune » : la passerelle n'agit jamais, K1 tire.
     *
     * Le numéro source (src_seq) est noté même pour un doublon (relais redémarré : le rejeu a un nouveau numéro) ; les
     * trous ne sont jugés qu'APRÈS un délai (voir trousSourceAnciens) : un désordre n'est jamais un trou.
     *
     * @param array{source:string,src_seq:int,id_kumo:string,type:string,id_injection:string,destinataire_empreinte:string,jeton:?string} $e
     * @return array{statut:'ingere'|'doublon',seq:?int}
     */
    public function ingererLoghook(string $ws, array $e, int $observationMax): array
    {
        /** @var array{statut:'ingere'|'doublon',seq:?int} */
        return $this->transaction(function () use ($ws, $e, $observationMax): array {
            $j = fn (string $genre, string $detail) => $this->pdo->prepare('INSERT INTO loghook_journal (workspace_id, genre, id_kumo, detail, cree_le) VALUES (?,?,?,?,?)')
                ->execute([$ws, $genre, $e['id_kumo'], $detail, $this->now()]);
            $vu = $this->pdo->prepare('INSERT OR IGNORE INTO loghook_vus (workspace_id, source, id_kumo, type) VALUES (?,?,?,?)');
            $vu->execute([$ws, $e['source'], $e['id_kumo'], $e['type']]);
            $this->pdo->prepare('INSERT OR IGNORE INTO loghook_src_vus (workspace_id, source, src_seq, vu_le) VALUES (?,?,?,?)')
                ->execute([$ws, $e['source'], $e['src_seq'], $this->now()]);
            if ($vu->rowCount() === 0) {
                $j('doublon', $e['type']);

                return ['statut' => 'doublon', 'seq' => null];
            }
            $this->pdo->prepare('INSERT INTO loghook_sources (workspace_id, source, dernier_src_seq) VALUES (?,?,?) ON CONFLICT (workspace_id, source) DO UPDATE SET dernier_src_seq = MAX(dernier_src_seq, excluded.dernier_src_seq)')
                ->execute([$ws, $e['source'], $e['src_seq']]);
            $donnees = [
                'id_injection' => $e['id_injection'], 'id_kumo' => $e['id_kumo'], 'source' => $e['source'], 'src_seq' => $e['src_seq'],
                'destinataire_empreinte' => $e['destinataire_empreinte'], 'action_auto' => 'aucune',
            ];
            if ($e['type'] === 'rebond_dur') {
                $this->pdo->prepare('INSERT OR IGNORE INTO loghook_compteurs (workspace_id, rebonds_durs) VALUES (?,0)')->execute([$ws]);
                $this->pdo->prepare('UPDATE loghook_compteurs SET rebonds_durs = rebonds_durs + 1 WHERE workspace_id=?')->execute([$ws]);
                $c = $this->pdo->prepare('SELECT rebonds_durs FROM loghook_compteurs WHERE workspace_id=?');
                $c->execute([$ws]);
                $n = (int) $c->fetchColumn();
                $donnees['observation'] = $n <= $observationMax;
                $j('rebond_dur', 'n='.$n.' observation='.($donnees['observation'] ? 'oui' : 'non'));
            }
            if ($e['type'] === 'reception' && $e['jeton'] !== null) {
                $j('jeton_en_attente', $e['jeton']);
            }
            $seq = $this->insererEvenement($ws, $e['type'], $donnees);
            $j('ingere', $e['type'].' seq='.$seq);

            return ['statut' => 'ingere', 'seq' => $seq];
        });
    }

    /**
     * Trous RÉELS du numéro source : un numéro absent alors qu'un numéro plus grand est connu depuis au moins $delai
     * secondes. Chaque trou n'est rendu (et journalisé) qu'une fois : la borne « vérifié jusqu'à » avance.
     *
     * @return list<array{0:int,1:int}>
     */
    public function trousSourceAnciens(string $ws, string $source, int $delai): array
    {
        /** @var list<array{0:int,1:int}> */
        return $this->transaction(function () use ($ws, $source, $delai): array {
            $b = $this->pdo->prepare('SELECT jusqu FROM loghook_verifie WHERE workspace_id=? AND source=?');
            $b->execute([$ws, $source]);
            $base = $b->fetchColumn();
            $l = $this->pdo->prepare('SELECT src_seq, vu_le FROM loghook_src_vus WHERE workspace_id=? AND source=? AND src_seq > ? ORDER BY src_seq LIMIT 5000');
            $l->execute([$ws, $source, $base === false ? 0 : (int) $base]);
            $lignes = $l->fetchAll(PDO::FETCH_NUM);
            if ($lignes === []) {
                return [];
            }
            $attendu = $base === false ? (int) $lignes[0][0] : (int) $base + 1; // le tout premier numéro vu fixe le départ
            $ok = $attendu - 1;
            $trous = [];
            foreach ($lignes as [$seq, $vuLe]) {
                $seq = (int) $seq;
                if ($seq > $attendu) {
                    if ($this->now() - (int) $vuLe < $delai) {
                        break;
                    }
                    $trous[] = [$attendu, $seq - 1];
                    $this->pdo->prepare('INSERT INTO loghook_journal (workspace_id, genre, id_kumo, detail, cree_le) VALUES (?,?,?,?,?)')
                        ->execute([$ws, 'trou_source', '-', $attendu.'-'.($seq - 1), $this->now()]);
                }
                $attendu = $seq + 1;
                $ok = $seq;
            }
            if ($ok > ($base === false ? -1 : (int) $base)) {
                $this->pdo->prepare('INSERT INTO loghook_verifie (workspace_id, source, jusqu) VALUES (?,?,?) ON CONFLICT (workspace_id, source) DO UPDATE SET jusqu = MAX(jusqu, excluded.jusqu)')
                    ->execute([$ws, $source, $ok]);
            }

            return $trous;
        });
    }

    /**
     * Jetons reçus (jeton_en_attente) dont la confirmation n'est pas encore journalisée : à rejouer tant que non confirmés.
     * Sont exclus : les jetons ABANDONNÉS (K6 les a refusés trop de fois : ils ne bloquent plus la tête de liste) et ceux
     * essayés il y a moins de $delaiRejeu secondes (une tentative à la fois, espacée).
     *
     * @return list<array{id_kumo:string,jeton:string}>
     */
    public function jetonsEnAttente(string $ws, int $limite, int $delaiRejeu = 0): array
    {
        $st = $this->pdo->prepare("SELECT a.id_kumo, a.detail FROM loghook_journal a WHERE a.workspace_id=? AND a.genre='jeton_en_attente'
            AND NOT EXISTS (SELECT 1 FROM loghook_journal c WHERE c.workspace_id=a.workspace_id AND c.genre='jeton_confirme' AND c.id_kumo=a.id_kumo)
            AND NOT EXISTS (SELECT 1 FROM loghook_journal c WHERE c.workspace_id=a.workspace_id AND c.genre='jeton_abandonne' AND c.id_kumo=a.id_kumo)
            AND NOT EXISTS (SELECT 1 FROM loghook_journal t WHERE t.workspace_id=a.workspace_id AND t.genre='jeton_tentative' AND t.id_kumo=a.id_kumo AND t.cree_le > ?)
            GROUP BY a.id_kumo ORDER BY MIN(a.id) LIMIT ?");
        $st->bindValue(1, $ws);
        $st->bindValue(2, $this->now() - $delaiRejeu, PDO::PARAM_INT);
        $st->bindValue(3, max(1, $limite), PDO::PARAM_INT);
        $st->execute();

        return array_map(static fn (array $l): array => ['id_kumo' => (string) $l[0], 'jeton' => (string) $l[1]], $st->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * Espaces qui ont au moins un jeton à rejouer (même sans trafic), du plus ancien au plus récent.
     *
     * @return list<string>
     */
    public const SQL_ESPACES_JETONS = "SELECT a.workspace_id FROM loghook_journal a INDEXED BY loghook_journal_genre_date
            WHERE a.genre='jeton_en_attente' AND a.cree_le > ?
            AND NOT EXISTS (SELECT 1 FROM loghook_journal c WHERE c.workspace_id=a.workspace_id AND c.genre IN ('jeton_confirme','jeton_abandonne') AND c.id_kumo=a.id_kumo)
            GROUP BY a.workspace_id ORDER BY MIN(a.id) LIMIT ?";

    /** Borné : seules les lignes des $fenetre dernières secondes sont lues (index genre+date), jamais tout le journal. */
    public function espacesAvecJetonsEnAttente(int $limite, int $fenetre = 2_592_000): array
    {
        $st = $this->pdo->prepare(self::SQL_ESPACES_JETONS);
        $st->bindValue(1, $this->now() - $fenetre, PDO::PARAM_INT);
        $st->bindValue(2, max(1, $limite), PDO::PARAM_INT);
        $st->execute();

        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Réserve le passage global (« lot ») : vrai pour UN seul appelant par intervalle, même avec des requêtes concurrentes
     * (UPDATE conditionnel atomique). Table en ajout seul (`CREATE TABLE IF NOT EXISTS`), aucune donnée touchée.
     */
    public function reserverPassageGlobal(string $nom, int $intervalle): bool
    {
        $maintenant = $this->now();
        $this->pdo->prepare('INSERT OR IGNORE INTO loghook_passages (nom, dernier) VALUES (?, 0)')->execute([$nom]);
        $st = $this->pdo->prepare('UPDATE loghook_passages SET dernier=? WHERE nom=? AND dernier <= ?');
        $st->execute([$maintenant, $nom, $maintenant - $intervalle]);

        return $st->rowCount() === 1;
    }

    /** Une réponse « non confirmé » de K6 pour ce jeton (ajout seul). Rend le nombre de tentatives, celle-ci comprise. */
    public function noterTentativeJeton(string $ws, string $idKumo): int
    {
        $this->journaliserLoghook($ws, 'jeton_tentative', $idKumo, '-');
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM loghook_journal WHERE workspace_id=? AND genre='jeton_tentative' AND id_kumo=?");
        $st->execute([$ws, $idKumo]);

        return (int) $st->fetchColumn();
    }

    /** Vrai si une tentative date de moins de $delai secondes, ou si le jeton est déjà abandonné. */
    public function jetonAEcarter(string $ws, string $idKumo, int $delai): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM loghook_journal WHERE workspace_id=? AND id_kumo=?
            AND (genre='jeton_abandonne' OR (genre='jeton_tentative' AND cree_le > ?)) LIMIT 1");
        $st->execute([$ws, $idKumo, $this->now() - $delai]);

        return $st->fetchColumn() !== false;
    }

    public function jetonDejaConfirme(string $ws, string $idKumo): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM loghook_journal WHERE workspace_id=? AND genre='jeton_confirme' AND id_kumo=? LIMIT 1");
        $st->execute([$ws, $idKumo]);

        return $st->fetchColumn() !== false;
    }

    /** Ajoute une ligne au journal du log hook (ajout seul). */
    public function journaliserLoghook(string $ws, string $genre, string $idKumo, string $detail): void
    {
        $this->pdo->prepare('INSERT INTO loghook_journal (workspace_id, genre, id_kumo, detail, cree_le) VALUES (?,?,?,?,?)')
            ->execute([$ws, $genre, $idKumo, $detail, $this->now()]);
    }

    public function dernierSequence(string $ws): int
    {
        $st = $this->pdo->prepare('SELECT dernier FROM sequences WHERE workspace_id=?');
        $st->execute([$ws]);

        return (int) ($st->fetchColumn() ?: 0);
    }

    /** @return list<array{sequence:int,type:string,donnees:mixed,cree_le:int}> */
    public function evenementsApres(string $ws, int $curseur, int $limite): array
    {
        $st = $this->pdo->prepare('SELECT sequence, type, donnees, cree_le FROM evenements WHERE workspace_id=? AND sequence>? ORDER BY sequence LIMIT ?');
        $st->execute([$ws, $curseur, $limite]);

        return array_map(fn (array $e): array => [
            'sequence' => (int) $e['sequence'], 'type' => $e['type'],
            'donnees' => json_decode($e['donnees'], true), 'cree_le' => (int) $e['cree_le'],
        ], $st->fetchAll());
    }

    /** Dernier numéro purgé de l'espace (0 = rien purgé). Un curseur plus petit a perdu des événements. */
    public function dernierPurge(string $ws): int
    {
        $st = $this->pdo->prepare('SELECT dernier_purge FROM purge_borne WHERE workspace_id=?');
        $st->execute([$ws]);

        return (int) ($st->fetchColumn() ?: 0);
    }

    /**
     * Plus petit curseur utilisable : le plus grand de (dernier numéro PURGÉ, séquence juste avant le plus ancien
     * événement encore rejouable, 72 h). Un curseur inférieur doit recevoir 410, jamais un 200 qui saute des numéros.
     */
    public function curseurMinimal(string $ws, int $fenetre): int
    {
        $st = $this->pdo->prepare('SELECT MAX(sequence) FROM evenements WHERE workspace_id=? AND cree_le < ?');
        $st->execute([$ws, $this->now() - $fenetre]);

        return max($this->dernierPurge($ws), (int) ($st->fetchColumn() ?: 0));
    }

    /** Curseur « depuis une date » : numéro juste avant le premier événement daté de $ts ou après. */
    public function curseurDepuis(string $ws, int $ts): int
    {
        $st = $this->pdo->prepare('SELECT MIN(sequence) FROM evenements WHERE workspace_id=? AND cree_le >= ?');
        $st->execute([$ws, $ts]);
        $premier = $st->fetchColumn();

        return $premier === null || $premier === false ? $this->dernierSequence($ws) : (int) $premier - 1;
    }

    /**
     * Trous de la séquence, sous forme de plages [de, à]. Le préfixe purgé (jusqu'à la borne de purge) n'est pas un
     * trou ; tout le reste doit être contigu jusqu'au dernier numéro réservé.
     *
     * @return list<array{0:int,1:int}>
     */
    public function trous(string $ws): array
    {
        $purge = $this->dernierPurge($ws);
        $dernier = $this->dernierSequence($ws);
        // Voie rapide, 100 % SQL (aucun numéro rapatrié en PHP) : (purge, dernier] est contigu si et seulement si
        // le nombre de lignes vaut dernier - purge, avec les bons extrêmes.
        $st = $this->pdo->prepare('SELECT COUNT(*), MIN(sequence), MAX(sequence) FROM evenements WHERE workspace_id=?');
        $st->execute([$ws]);
        [$n, $min, $max] = array_values($st->fetch(PDO::FETCH_NUM));
        if ((int) $n === $dernier - $purge && ($n === 0 || ((int) $min === $purge + 1 && (int) $max === $dernier))) {
            return [];
        }
        // Voie lente (anomalie seulement) : plages exactes calculées en SQL, puis queue.
        $st = $this->pdo->prepare('SELECT prec + 1, sequence - 1 FROM (SELECT sequence, LAG(sequence, 1, ?) OVER (ORDER BY sequence) AS prec FROM evenements WHERE workspace_id=?) WHERE sequence <> prec + 1');
        $st->execute([$purge, $ws]);
        $trous = array_map(static fn (array $l): array => [(int) $l[0], (int) $l[1]], $st->fetchAll(PDO::FETCH_NUM));
        if ($max !== null && (int) $max < $dernier) {
            $trous[] = [(int) $max + 1, $dernier];
        } elseif ($max === null && $dernier > $purge) {
            $trous[] = [$purge + 1, $dernier];
        }

        return $trous;
    }

    /**
     * Supprime les événements de plus de 30 jours, PAR NUMÉRO : seulement le préfixe contigu le plus ancien, jamais de
     * trou au milieu, et mémorise le dernier numéro purgé. INACTIF tant que PASSERELLE_PURGE_ACTIVE n'est pas « true »
     * (règle de rétention à valider avant activation) : ne fait alors rien et rend 0.
     */
    public function purger(): int
    {
        if (! $this->purgeActive) {
            return 0;
        }

        return (int) $this->transaction(function (): int {
            $limite = $this->now() - self::RETENTION_EVENEMENTS;
            $this->pdo->exec('UPDATE purge_etat SET ouverte = 1');
            $total = 0;
            $espaces = $this->pdo->query('SELECT DISTINCT workspace_id FROM evenements')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($espaces as $ws) {
                $st = $this->pdo->prepare('SELECT MIN(sequence) FROM evenements WHERE workspace_id=? AND cree_le >= ?');
                $st->execute([$ws, $limite]);
                $premierRecent = $st->fetchColumn();
                $st = $premierRecent === null || $premierRecent === false
                    ? $this->pdo->prepare('SELECT MAX(sequence) FROM evenements WHERE workspace_id=?')
                    : $this->pdo->prepare('SELECT MAX(sequence) FROM evenements WHERE workspace_id=? AND sequence < ?');
                $st->execute($premierRecent === null || $premierRecent === false ? [$ws] : [$ws, (int) $premierRecent]);
                $dernierASupprimer = $st->fetchColumn();
                if ($dernierASupprimer === null || $dernierASupprimer === false) {
                    continue;
                }
                $del = $this->pdo->prepare('DELETE FROM evenements WHERE workspace_id=? AND sequence <= ?');
                $del->execute([$ws, (int) $dernierASupprimer]);
                $total += $del->rowCount();
                $this->pdo->prepare('INSERT INTO purge_borne (workspace_id, dernier_purge) VALUES (?,?) ON CONFLICT (workspace_id) DO UPDATE SET dernier_purge = excluded.dernier_purge')
                    ->execute([$ws, (int) $dernierASupprimer]);
            }
            $this->pdo->exec('UPDATE purge_etat SET ouverte = 0');

            return $total;
        });
    }
}
