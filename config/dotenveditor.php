<?php

/*
| DotenvEditor is used only as a class, by the installer, to write .env. Its service
| provider is not loaded (composer.json extra.laravel.dont-discover), because it also
| registers an /admin/env web editor for .env, which this app never uses and must not
| expose. The class still reads its paths from here.
*/

return [
    'pathToEnv'       => base_path('.env'),
    'backupPath'      => resource_path('backups/dotenv-editor/'),
    'filePermissions' => env('FILE_PERMISSIONS', 0755),
    'activated'       => false,
    'middleware'      => 'web',
];
