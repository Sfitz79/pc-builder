<?php

/*
|--------------------------------------------------------------------------
| Vercel Serverless Entry Point
|--------------------------------------------------------------------------
|
| Vercel only serves functions from the `api/` directory. This file hands
| every request to Laravel's normal public/index.php front controller.
|
| IMPORTANT: The PHP runtime runs this file with SCRIPT_NAME set to
| /api/index.php. If we left that as-is, Request::capture() would treat
| "/api" as the app's base directory and strip it from every URL - turning
| "/api/build/recommend" into "/build/recommend" (which breaks the API routes
| and 405s against the GET share-slug route build/{shareSlug}). We therefore
| normalise SCRIPT_NAME/SCRIPT_FILENAME to the web root so Laravel resolves
| the real URL. This is safe because Vercel's catch-all route sends every
| path (/api/*, /builder/*, /) through this single entry point.
|
*/

// Runtime defaults in vercel.json are not exposed to this legacy PHP function.
$runtimeDefaults = [
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'APP_CONFIG_CACHE' => '/tmp/config.php',
    'APP_EVENTS_CACHE' => '/tmp/events.php',
    'APP_PACKAGES_CACHE' => '/tmp/packages.php',
    'APP_ROUTES_CACHE' => '/tmp/routes.php',
    'APP_SERVICES_CACHE' => '/tmp/services.php',
    'VIEW_COMPILED_PATH' => '/tmp',
    'LOG_CHANNEL' => 'stderr',
    'SESSION_DRIVER' => 'cookie',
    'CACHE_STORE' => 'array',
    'QUEUE_CONNECTION' => 'sync',
];

foreach ($runtimeDefaults as $name => $value) {
    if (getenv($name) === false || getenv($name) === '') {
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

// Normalise the server path so Laravel sees the app mounted at the web root.
$_SERVER['SCRIPT_NAME']   = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/../public/index.php';
$_SERVER['PHP_SELF']      = '/index.php';

require __DIR__ . '/../public/index.php';
