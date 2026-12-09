<?php

/**
 * @file
 * Local development settings (DDEV). Safe to commit: contains no secrets.
 */

// Show every error while developing.
error_reporting(E_ALL);
ini_set('display_errors', TRUE);
ini_set('display_startup_errors', TRUE);
$config['system.logging']['error_level'] = 'verbose';

// Don't aggregate/minify CSS and JS locally.
$config['system.performance']['css']['preprocess'] = FALSE;
$config['system.performance']['js']['preprocess'] = FALSE;

// Config sync lives OUTSIDE the web root, so it can be committed safely.
$settings['config_sync_directory'] = $app_root . '/../config/sync';

// Dev-only modules are never exported to config.
$settings['config_exclude_modules'] = ['devel', 'stage_file_proxy'];

// Only answer on *.ddev.site hostnames.
$settings['trusted_host_patterns'] = [
  '^.+\.ddev\.site$',
];

// API keys live in settings.secrets.php, which git ignores (the repo is public).
// Copy settings.secrets.example.php to settings.secrets.php and fill it in.
if (file_exists(__DIR__ . '/settings.secrets.php')) {
  include __DIR__ . '/settings.secrets.php';
}
