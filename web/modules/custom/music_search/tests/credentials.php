<?php

/**
 * @file
 * Run with: ddev exec php web/modules/custom/music_search/tests/credentials.php
 */

require_once dirname(__DIR__) . '/src/ApiCredentials.php';

use Drupal\music_search\ApiCredentials;

function check(bool $condition, string $message): void {
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

$directory = sys_get_temp_dir() . '/music-search-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$store = new ApiCredentials($directory);
$read = static function (string $path): array {
  $config = [];
  include $path;
  return $config;
};

try {
  file_put_contents($store->getPath(), "<?php\n\$settings['unrelated'] = TRUE;\n");
  $values = [
    'spotify_lookup.settings' => ['client_id' => 'example', 'client_secret' => "fake-'quoted\\value"],
    'discogs_lookup.settings' => ['token' => 'example-token'],
  ];
  $store->save($values);
  check($read($store->getPath()) === $values, 'Credential round trip failed.');
  check((fileperms($store->getPath()) & 0777) === 0600, 'File is not private.');
  check(str_contains(file_get_contents($store->getPath()), "unrelated"), 'Other settings were removed.');
  $values['spotify_lookup.settings']['client_secret'] = 'replacement';
  $store->save($values);
  check($read($store->getPath()) === $values, 'Replacement failed.');
  check(substr_count(file_get_contents($store->getPath()), 'BEGIN MUSIC SEARCH') === 1, 'Old generated block was retained.');
  $values['discogs_lookup.settings']['token'] = '';
  $store->save($values);
  check($read($store->getPath()) === $values, 'Clearing a credential failed.');
  $rejected = FALSE;
  try {
    $store->save(['system.site' => ['name' => 'not-allowed']]);
  }
  catch (InvalidArgumentException) {
    $rejected = TRUE;
  }
  check($rejected, 'Unsupported settings were accepted.');
  echo "PASS: save, replace, clear, escaping, unrelated settings and private permissions.\n";
}
finally {
  unlink($store->getPath());
  rmdir($directory);
}
