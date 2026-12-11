<?php

namespace Drupal\music_search;

/**
 * Stores API credentials in the site's ignored settings override file.
 */
class ApiCredentials {

  public function __construct(protected string $sitePath) {}

  public function getPath(): string {
    return $this->sitePath . '/settings.secrets.php';
  }

  /**
   * Updates only our assignments, preserving unrelated site secrets.
   */
  public function save(array $values): void {
    $allowed = [
      'spotify_lookup.settings' => ['client_id', 'client_secret'],
      'discogs_lookup.settings' => ['token'],
    ];
    $lines = [];
    foreach ($values as $config => $settings) {
      foreach ($settings as $key => $value) {
        if (!in_array($key, $allowed[$config] ?? [], TRUE) || !is_string($value)) {
          throw new \InvalidArgumentException('Unsupported credential.');
        }
        $lines[] = '$config[' . var_export($config, TRUE) . '][' . var_export($key, TRUE) . '] = ' . var_export($value, TRUE) . ';';
      }
    }
    if (!$lines) {
      return;
    }
    $path = $this->getPath();
    if (is_link($path)) {
      throw new \RuntimeException('The secrets file must not be a symbolic link.');
    }
    $handle = @fopen($path, 'c+');
    if (!$handle) {
      throw new \RuntimeException('Cannot open the secrets file.');
    }
    try {
      if (!flock($handle, LOCK_EX)) {
        throw new \RuntimeException('Cannot lock the secrets file.');
      }
      $contents = stream_get_contents($handle);
      if ($contents === FALSE) {
        throw new \RuntimeException('Cannot read the secrets file.');
      }
      if ($contents === '') {
        $contents = "<?php\n";
      }
      // Append overrides so custom, pre-existing PHP remains untouched. Keep
      // only the latest generated block to avoid retaining replaced secrets.
      $start = '// BEGIN MUSIC SEARCH API CREDENTIALS';
      $end = '// END MUSIC SEARCH API CREDENTIALS';
      $contents = preg_replace('/\n?' . preg_quote($start, '/') . '.*?' . preg_quote($end, '/') . '\n?/s', '', $contents);
      $contents = preg_replace('/\?>\s*$/', '', $contents);
      $contents = rtrim($contents) . "\n\n$start\n" . implode("\n", $lines) . "\n$end\n";
      // Preserve earlier generated assignments not present in this update.
      // The caller supplies all currently effective credentials.
      $temporary = tempnam(dirname($path), '.music-search-');
      if ($temporary === FALSE) {
        throw new \RuntimeException('Cannot create the secrets file.');
      }
      try {
        if (!chmod($temporary, 0600) || file_put_contents($temporary, $contents) !== strlen($contents) || !rename($temporary, $path)) {
          throw new \RuntimeException('Cannot save the secrets file.');
        }
      }
      finally {
        if (file_exists($temporary)) {
          unlink($temporary);
        }
      }
    }
    finally {
      flock($handle, LOCK_UN);
      fclose($handle);
    }
  }

}
