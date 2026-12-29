<?php

use App\Crm\Affaires\Affaires;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/*
 * Contrats `openapi/crm/audiences.yaml` et `affaires.yaml` : chaque route décrite existe, et ce que le code rend est nommé.
 */
uses(TestCase::class);

test('les contrats des segments et des affaires suivent les routes', function () {
    $routes = [];
    foreach (Route::getRoutes() as $route) {
        foreach ($route->methods() as $methode) {
            $routes[] = $methode . ' ' . $route->uri();
        }
    }
    $segments = Yaml::parseFile(base_path('openapi/crm/audiences.yaml'));
    $affaires = Yaml::parseFile(base_path('openapi/crm/affaires.yaml'));

    foreach ($segments['paths'] + $affaires['paths'] as $chemin => $operations) {
        foreach (array_diff(array_keys($operations), ['parameters']) as $methode) {
            expect($routes)->toContain(strtoupper($methode) . ' api/v1' . $chemin);
        }
    }

    expect($segments['components']['schemas']['AudienceVersionnee']['required'])->toContain('version')
        ->and($segments['paths']['/audiences/{audience}']['put']['responses'])->toHaveKeys([409, 428])
        ->and($segments['paths']['/audiences/{audience}/refresh']['post']['responses'])->toHaveKeys([409, 428])
        ->and($affaires['paths']['/crm/affaires']['get']['responses'][200]['content']['application/json']['schema']['properties']['limite']['enum'])->toBe([Affaires::LIMITE])
        ->and($affaires['components']['schemas']['Etape']['enum'])->toBe(Affaires::ETAPES)
        ->and($affaires['components']['schemas']['Affaire']['properties']['gagnee_le'] ?? null)->toMatchArray(['type' => ['string', 'null'], 'format' => 'date']);
});
