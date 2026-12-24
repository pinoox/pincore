<?php

use Pinoox\Support\SystemConfig;

return [
    /*
    |--------------------------------------------------------------------------
    | Project paths
    |--------------------------------------------------------------------------
    |
    | Aliases: ~, ~config (framework), ~project (deploy), ~pincore, ~pinker, ~pinx, ~storage.
    | Framework config: pincore/config — project override: {project}/platform/*.config.php
    |
    */
    'config' => SystemConfig::env('PINOOX_CONFIG_PATH', '~pincore/config'),
    'pinker_config' => SystemConfig::env('PINOOX_PINKER_CONFIG_PATH', '~pinker/bake/platform'),
    'system' => SystemConfig::env('PINOOX_CONFIG_PATH', '~pincore/config'),
    'apps' => SystemConfig::env('PINOOX_APPS_PATH', 'apps'),
    'pinker' => SystemConfig::env('PINOOX_PINKER_PATH', 'pinker'),
    'pinx' => SystemConfig::env('PINOOX_PINX_PATH', '~/pinx'),
    'storage' => SystemConfig::env('PINOOX_STORAGE_PATH', 'storage'),

    'project_config' => SystemConfig::env('PINOOX_PROJECT_CONFIG_PATH', '~/platform'),
    'project_registry' => SystemConfig::env('PINOOX_PROJECT_REGISTRY_PATH', '~/platform/apps.config.php'),
    'project_router' => SystemConfig::env('PINOOX_PROJECT_ROUTER_PATH', '~/platform/app-router.config.php'),
    'project_domain' => SystemConfig::env('PINOOX_PROJECT_DOMAIN_PATH', '~/platform/domain.config.php'),
    'project_pinoox' => SystemConfig::env('PINOOX_PROJECT_PINOOX_PATH', '~/platform/pinoox.config.php'),
    'project_pincore' => SystemConfig::env('PINOOX_PROJECT_PINCORE_PATH', '~pincore/config/pincore.config.php'),

    'platform_lang' => SystemConfig::env('PINOOX_PLATFORM_LANG_PATH', '~pincore/lang'),

    'platform_database' => SystemConfig::env('PINOOX_PLATFORM_DATABASE_PATH', '~pincore/database'),
    'platform_migrations' => SystemConfig::env('PINOOX_PLATFORM_MIGRATIONS_PATH', '~pincore/database/migrations'),
    'platform_seeders' => SystemConfig::env('PINOOX_PLATFORM_SEEDERS_PATH','~pincore/database/seeders'),
    'platform_factories' => SystemConfig::env('PINOOX_PLATFORM_FACTORIES_PATH', '~pincore/database/factories'),

    'platform_patches' => SystemConfig::env('PINOOX_PLATFORM_PATCHES_PATH', '~pincore/patches'),
    'platform_models' => SystemConfig::env('PINOOX_PLATFORM_MODELS_PATH', '~pincore/Model'),

    'stubs' => SystemConfig::env('PINOOX_STUBS_PATH', '~pincore/stubs'),
    'app_file' => SystemConfig::env('PINOOX_APP_FILE', 'app.php'),

    'app_database' => SystemConfig::env('PINOOX_APP_DATABASE_PATH', 'database'),
    'app_migrations' => SystemConfig::env('PINOOX_APP_MIGRATIONS_PATH', 'database/migrations'),
    'app_seeders' => SystemConfig::env('PINOOX_APP_SEEDERS_PATH', 'database/seeders'),
    'app_factories' => SystemConfig::env('PINOOX_APP_FACTORIES_PATH', 'database/factories'),

    'app_patches' => SystemConfig::env('PINOOX_APP_PATCHES_PATH', 'patches'),
    'app_lang' => SystemConfig::env('PINOOX_APP_LANG_PATH', 'lang'),
    'app_config' => SystemConfig::env('PINOOX_APP_CONFIG_PATH', 'config'),
    'wizard_tmp' => SystemConfig::env('PINOOX_WIZARD_TMP_PATH', '~pinker/wizard_tmp'),
    'pinion_uploads' => SystemConfig::env('PINOOX_PINION_UPLOADS_PATH', '~storage/pinion'),
    'package_manual' => SystemConfig::env('PINOOX_PACKAGE_MANUAL_PATH', '~storage/downloads/packages/manual'),
];
