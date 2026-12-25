<?php

namespace App\Envoi\Desinscription;

use App\Crm\Doublons\VerrousContacts;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Met une adresse (par son empreinte) à l'écart : un lien par adresse (réutilisé au rejeu), puis UNE opposition
 * (`EnregistrerOpposition`, idempotente). N'efface rien, ne lit ni n'écrit d'adresse en clair. Le canal dit d'où vient le geste.
 *
 * Adresse de REPLI (adresse générale, un seul message) : l'opposition vaut AUSSI pour le SIREN de l'entreprise, pour qu'aucun
 * contact nommé ajouté plus tard ne soit prospecté. Sans SIREN exploitable, la trace par entreprise (`ArretParEntrepriseL1`) fait foi.
 * Échec fermé : l'adresse est opposée D'ABORD ; les SIREN s'écrivent ensuite en UNE transaction (tout ou rien). Une erreur
 * n'est jamais avalée : elle remonte, l'adresse reste opposée, et le rejeu (idempotent) reprend l'écriture des SIREN.
 */
final class OpposerAdresse
{
    public function __construct(private readonly EnregistrerOpposition $opposition) {}

    public function executer(string $ws, string $empreinte, string $canal): void
    {
        $reference = VerrousContacts::rejouer(fn (): string => DB::transaction(function () use ($ws, $empreinte): string {
            VerrouDuRefus::prendre(VerrouDuRefus::adresse($ws, $empreinte));
            $lien = DB::table('envoi_liens_desinscription')->where('workspace_id', $ws)->where('empreinte_adresse', $empreinte)->orderBy('id')->first();
            if ($lien !== null) {
                return (string) $lien->reference;
            }
            $reference = (string) Str::uuid();
            DB::table('envoi_liens_desinscription')->insert([
                'workspace_id' => $ws, 'reference' => $reference, 'empreinte_adresse' => $empreinte, 'portee' => 'business',
            ]);

            return $reference;
        }), VerrousContacts::STOP_PERDU);
        $this->opposition->executer($ws, $reference, $canal);
        $this->opposerLesEntreprisesDeRepli($ws, $empreinte);
    }

    /**
     * Clic sur le lien de désinscription (L6b) : l'adresse du lien est DÉJÀ opposée par `EnregistrerOpposition` ; il reste l'écriture des SIREN
     * de repli, la même que pour le STOP (une seule implémentation). Référence inconnue de l'espace : rien. Une erreur remonte (échec fermé).
     */
    public function pourReference(string $ws, string $reference): void
    {
        $empreinte = WorkspaceContext::run($ws, fn () => DB::table('envoi_liens_desinscription')
            ->where('workspace_id', $ws)->where('reference', $reference)->value('empreinte_adresse'));
        if ($empreinte !== null) {
            $this->opposerLesEntreprisesDeRepli($ws, (string) $empreinte);
        }
    }

    /** SIREN des entreprises dont CETTE adresse est une inscription de repli (tous statuts), inscrits au registre en une transaction. */
    private function opposerLesEntreprisesDeRepli(string $ws, string $empreinte): void
    {
        WorkspaceContext::run($ws, function () use ($ws, $empreinte): void {
            $sirens = DB::table('envoi_inscriptions as i')
                ->join('companies as c', fn ($j) => $j->on('c.id', '=', 'i.entreprise_id')->on('c.workspace_id', '=', 'i.workspace_id'))
                ->where('i.workspace_id', $ws)->where('i.empreinte_adresse', $empreinte)->where('i.repli_generique', true)
                ->whereNotNull('c.siren')->distinct()->orderBy('c.siren')->pluck('c.siren')->map(fn ($s): string => trim((string) $s))->all();
            if ($sirens === []) {
                return;
            }
            VerrousContacts::rejouer(fn () => DB::transaction(function () use ($ws, $sirens): void {
                $registre = new RegistreOppositionManuel;
                foreach ($sirens as $siren) {
                    try {
                        $registre->inscrire($ws, 'organisation', $siren, 'Opposition reçue sur l’adresse générale de repli', 'systeme');
                    } catch (InvalidArgumentException) {
                        // SIREN inexploitable (clé de contrôle fausse) : le registre ne peut le porter ; la trace par entreprise fait foi.
                    }
                }
            }), VerrousContacts::STOP_PERDU);
        });
    }
}
