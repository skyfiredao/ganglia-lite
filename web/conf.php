<?php declare(strict_types=1);

/**
 * Ganglia-Lite Configuration Loader
 *
 * Load order:
 * 1. conf_default.php — defines all default $conf settings
 * 2. conf_local.php (optional) — user overrides for deployment-specific settings
 *
 * To customize: copy conf_local.php.example to conf_local.php and edit values.
 */

// ---------------------------------------------------------------------------
// Security bootstrap — suppress error display, set safe HTTP headers
// ---------------------------------------------------------------------------
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'unsafe-inline'; object-src 'none'; frame-ancestors 'none'");

// Load all default configuration
require_once __DIR__ . '/conf_default.php';

// Load local overrides if present
$conf_local = __DIR__ . '/conf_local.php';
if (is_file($conf_local)) {
    require_once $conf_local;
}
