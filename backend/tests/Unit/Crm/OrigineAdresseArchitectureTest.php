<?php

declare(strict_types=1);

/*
 * L'origine d'une adresse d'entreprise (« site de l'entreprise », « annuaire public ») se note par la règle commune
 * (`PreuveOrigineAdresse` / `TraceLectureAdresse`). Deux listes FERMÉES, lues dans le code (commentaires ignorés). Un nouveau fichier, ou
 * un nouvel usage, rougit : passez par `TraceLectureAdresse` ; n'ajoutez une ligne ici qu'en disant pourquoi ce n'est pas une écriture
 * qui contourne la règle.
 */

/** @return array<string, string> fichier de `app/` => son code, sans commentaires ni blancs */
function oaarSources(): array
{
    $racine = dirname(__DIR__, 3) . '/app';
    $sources = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        $code = '';
        foreach (PhpToken::tokenize((string) file_get_contents($f->getPathname())) as $t) {
            $code .= $t->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE]) ? '' : $t->text;
        }
        $sources[substr($f->getPathname(), strlen($racine) + 1)] = $code;
    }
    ksort($sources);

    return $sources;
}

it('les origines que le message sait dire ne sont nommées qu’aux endroits connus, autant de fois que prévu', function () {
    $motif = '/EmailSiteVerifie::ORIGINE\b|ORIGINE_SITE_VERIFIE\b|[\'"]site-verifie[\'"]|ORIGINE_ANNUAIRE\b|EnrichissementAnnuaire::ORIGINE\b|[\'"]annuaire-service-public[\'"]/';
    $vus = array_filter(array_map(static fn (string $code): int => (int) preg_match_all($motif, $code), oaarSources()));

    expect($vus)->toBe([
        'Console/Commands/CrmEntreprisesEmailSiteVerifie.php' => 1, // proposition seulement
        'Console/Commands/CrmEntreprisesOrigineAdresse.php' => 4, // rattrapage : écrit d'après la règle, et sait défaire
        'Console/Commands/CrmEntreprisesTelephoneSiteVerifie.php' => 2, // téléphone
        'Console/Commands/MediaEnrich.php' => 1, // nom d'une option, sans rapport
        'Crm/Annuaire/EnrichissementAnnuaire.php' => 2, // l'annuaire est lui-même la source
        'Crm/Medias/EcritureMediasRegion.php' => 1, // proposition seulement
        'Crm/Propositions/Propositions.php' => 8, // acceptation d'une adresse : par la règle
        'Crm/Sites/ArbitrageClaude.php' => 1, // site Internet, pas une adresse
        'Crm/Sites/EmailSiteVerifie.php' => 1, // la constante
        'Crm/Sites/ExtractionClaude.php' => 2, // téléphone et proposition : l'adresse est écrite `collected`
        'Crm/Sites/TraceLectureAdresse.php' => 3, // LA pose, d'après la règle
        'Crm/Taxonomy.php' => 1, // liste des origines
        'Envoi/Campagnes/AdresseGeneraleFiche.php' => 3, // lecture seule
        'Envoi/Campagnes/MesureAdressesGenerales.php' => 1, // lecture seule
    ]);
});

it('les fichiers qui touchent à la fois l’adresse générale et les origines sont tous connus', function () {
    $vus = array_keys(array_filter(oaarSources(), static fn (string $code): bool => str_contains($code, 'email_generic') && str_contains($code, 'field_origins')));

    // Aucun n'écrit « site vérifié » sur une adresse hors de la règle. `FusionFiches` recopie, avec la valeur, une marque DÉJÀ posée.
    expect($vus)->toBe([
        'Console/Commands/CrmEntreprisesEmailSiteVerifie.php',
        'Console/Commands/CrmEntreprisesOrigineAdresse.php',
        'Console/Commands/CrmEntreprisesTelephoneSiteVerifie.php',
        'Console/Commands/CrmImportFederations.php',
        'Crm/Annuaire/EnrichissementAnnuaire.php',
        'Crm/Doublons/FusionFiches.php',
        'Crm/Entreprises/ContactsOsmSiret.php',
        'Crm/Medias/EcritureMediasRegion.php',
        'Crm/Pharmacies/ContactsOsm.php',
        'Crm/Propositions/Propositions.php',
        'Crm/Scraping/ScrapedRecordIngestService.php',
        'Crm/Sites/EmailSiteVerifie.php',
        'Crm/Sites/ExtractionClaude.php',
        'Crm/Sites/FicheEnvoyable.php',
        'Crm/Sites/PerimetreEnrichissement.php',
        'Crm/Sites/PreuveOrigineAdresse.php',
        'Crm/Sites/TelephoneSiteVerifie.php',
        'Crm/Sites/TraceLectureAdresse.php',
        'Envoi/Campagnes/AdresseGeneraleFiche.php',
        'Envoi/Campagnes/MesureAdressesGenerales.php',
        'Envoi/Creation/ApercuAdresseGenerale.php',
        'Envoi/Sequence/LecteurFicheDb.php',
        'Http/Controllers/Api/CompaniesController.php',
        'Http/Controllers/Api/Crm/PropositionsController.php',
        'Services/Waterfall/WaterfallOrchestrator.php',
    ]);
});
