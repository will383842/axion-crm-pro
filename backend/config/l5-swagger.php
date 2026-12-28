<?php

use App\Http\Middleware\DocumentationReservee;
use App\Http\Middleware\SetCurrentWorkspace;

// Session, espace courant (les rôles s'y lisent), puis la garde de la documentation.
$reservee = ['web', SetCurrentWorkspace::class, DocumentationReservee::class];

return [
    'default' => 'default',
    'documentations' => [
        'default' => [
            'api' => ['title' => 'Axion CRM Pro API'],
            'routes' => ['api' => 'docs'],
            'paths' => [
                'use_absolute_path' => env('L5_SWAGGER_USE_ABSOLUTE_PATH', true),
                'docs_json' => 'api-docs.json',
                'docs_yaml' => 'api-docs.yaml',
                'format_to_use_for_docs' => env('L5_FORMAT_TO_USE_FOR_DOCS', 'json'),
                'annotations' => [base_path('app/Http/Controllers')],
            ],
        ],
    ],
    'defaults' => [
        'routes' => [
            'docs' => 'docs.json',
            'oauth2_callback' => 'api/oauth2-callback',
            'middleware' => [
                'api' => $reservee,
                'asset' => $reservee,
                'docs' => $reservee,
                'oauth2_callback' => [],
            ],
            'group_options' => [],
        ],
        'paths' => [
            'docs' => storage_path('api-docs'),
            'views' => base_path('resources/views/vendor/l5-swagger'),
            'base' => env('L5_SWAGGER_BASE_PATH', null),
            'swagger_ui_assets_path' => env('L5_SWAGGER_UI_ASSETS_PATH', 'vendor/swagger-api/swagger-ui/dist/'),
            'excludes' => [],
        ],
        'scanOptions' => [
            'analyser' => null,
            'analysis' => null,
            'processors' => [],
            'pattern' => null,
            'exclude' => [],
            'open_api_spec_version' => env('L5_SWAGGER_OPEN_API_SPEC_VERSION', '3.0.0'),
        ],
        'securityDefinitions' => [
            'securitySchemes' => [
                'sanctumCookie' => [
                    'type' => 'apiKey',
                    'in' => 'cookie',
                    'name' => 'axion_crm_session',
                ],
            ],
        ],
        'generate_always' => env('L5_SWAGGER_GENERATE_ALWAYS', false),
        'generate_yaml_copy' => env('L5_SWAGGER_GENERATE_YAML_COPY', false),
        'proxy' => false,
        'additional_config_url' => null,
        'operations_sort' => env('L5_SWAGGER_OPERATIONS_SORT', null),
        'validator_url' => null,
        'ui' => [
            'display' => [
                'dark_mode' => true,
                'doc_expansion' => env('L5_SWAGGER_UI_DOC_EXPANSION', 'none'),
                'filter' => env('L5_SWAGGER_UI_FILTERS', true),
            ],
        ],
        'constants' => [
            'L5_SWAGGER_CONST_HOST' => env('L5_SWAGGER_CONST_HOST', 'https://api.localhost'),
        ],
    ],
];
