<?php

use App\Mail\MagicLinkMail;
use Tests\TestCase;

uses(TestCase::class);

/** Les contenus servis hors de l'écran du CRM (courriel, pages publiques, pages d'erreur) gardent les couleurs de la charte. */
dataset('gabarits en couleurs', [
    'courriel de connexion' => ['resources/views/emails/magic-link.blade.php'],
    'notice de collecte' => ['resources/views/public/notice-collecte.blade.php'],
    'page de désinscription' => ['app/Envoi/Desinscription/DesinscriptionController.php'],
    'pages d’erreur' => ['resources/views/errors/minimal.blade.php'],
]);

it('n’emploie aucune couleur hors de la charte', function (string $chemin) {
    $permises = [
        '#faf8f3', '#f7f3ea', '#ffffff', '#f0e9da', '#e6dcc4', '#f5e3d8', '#2a2520', '#3d362f',
        '#14100e', '#b23f16', '#8c3010', '#eb8560', '#1a1815', '#524b41', '#5a4f44', '#b5aa9c',
    ];
    $source = (string) file_get_contents(base_path($chemin));

    preg_match_all('/(?<![&\w])#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{3,4})\b/i', $source, $trouvees);
    expect($trouvees[0])->not->toBeEmpty()
        ->and(array_values(array_diff(array_map('strtolower', $trouvees[0]), $permises)))->toBe([]);

    // Ni notation fonctionnelle, ni couleur nommée : elles échapperaient à la liste ci-dessus.
    expect($source)->not->toMatch('/\b(rgba?|hsla?|oklch)\(/i')
        ->not->toMatch('/(color|background|border|outline)[a-z-]*\s*[:=][^;{}"\']*\b(white|black|gr[ae]y|silver|blue|navy|indigo|violet|purple|red|green|orange)\b/i');
})->with('gabarits en couleurs');

it('rend le courriel de connexion : un seul bouton, le lien, l’en-tête et le pied, sans ressource distante', function () {
    $courriel = new MagicLinkMail('https://app.example.test/magic-link/verify?token=jeton-essai', 15);
    $html = $courriel->render();

    expect(substr_count($html, 'class="bouton"'))->toBe(1)
        ->and(substr_count($html, 'href="https://app.example.test/magic-link/verify?token=jeton-essai"'))->toBe(2)
        ->and($html)->toContain('Axion-IA.com')->toContain('AXION IA SAS')->toContain('15 minutes')
        ->toContain('prefers-color-scheme: dark')
        ->not->toMatch('/<img|<link|@import|url\(/i');

    $courriel->assertSeeInText('https://app.example.test/magic-link/verify?token=jeton-essai')
        ->assertSeeInText('Axion-IA.com')->assertSeeInText('AXION IA SAS');
});

it('sert une page d’erreur aux couleurs de la charte', function () {
    $this->get('/adresse-qui-n-existe-pas')->assertNotFound()->assertSee('#faf8f3', false)->assertSee('404');
});
