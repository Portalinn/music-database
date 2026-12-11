<?php

namespace Drupal\discogs_lookup;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\music_search\MusicLookupInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Looks up Discogs artists, releases and tracks using the shared data contract.
 *
 * Album IDs are release IDs. Discogs has no standalone track endpoint, so a
 * track ID is "release_id:position" (for example "249504:A1"). A track without
 * a position uses its zero-based, flattened tracklist index, e.g. "249504:@2".
 */
class DiscogsLookupService implements MusicLookupInterface {

  private const API = 'https://api.discogs.com/';
  private const USER_AGENT = 'MusicSearchDrupal/1.0 +https://github.com/Portalinn/music-database';

  private bool $rateLimited = FALSE;

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected ?CacheBackendInterface $cache = NULL,
  ) {}

  public function getProviderId(): string {
    return 'discogs';
  }

  public function getLabel(): string {
    return 'Discogs';
  }

  public function search(string $query, string $type): array {
    $query = trim($query);
    if ($query === '' || !in_array($type, ['artist', 'album', 'track'], TRUE)) {
      return [];
    }
    // Discogs requires authentication for database search. Do not send an
    // unauthenticated request repeatedly while the site is being configured.
    if (!$this->configFactory->get('discogs_lookup.settings')->get('token')) {
      return [];
    }
    $parameters = ['type' => $type === 'artist' ? 'artist' : 'release', 'per_page' => 10, 'page' => 1];
    $parameters[$type === 'track' ? 'track' : 'q'] = $query;
    $data = $this->request('database/search', $parameters);
    if ($data === NULL) {
      return [];
    }
    $results = [];
    // Track search expands at most three releases to keep API traffic bounded.
    $hits = array_slice($data['results'] ?? [], 0, $type === 'track' ? 3 : 10);
    foreach ($hits as $hit) {
      if (!is_array($hit) || !preg_match('/^[1-9][0-9]*$/D', (string) ($hit['id'] ?? ''))) {
        continue;
      }
      $id = (string) $hit['id'];
      if ($type === 'track') {
        $release = $this->request('releases/' . $id);
        if ($release === NULL) {
          continue;
        }
        foreach ($this->tracks($release, $id) as $track) {
          if (!$this->matches($track['title'], $query)) {
            continue;
          }
          $results[$track['id']] = [
            'provider' => 'discogs', 'id' => $track['id'], 'type' => 'track',
            'title' => $track['title'],
            'subtitle' => implode(' · ', array_filter([$this->artistName($release['artists'] ?? []), $release['title'] ?? NULL])),
            'image' => $this->image($release) ?? $this->safeUrl($hit['cover_image'] ?? $hit['thumb'] ?? NULL),
          ];
          if (count($results) === 10) {
            return array_values($results);
          }
        }
        continue;
      }
      $title = $this->text($hit['title'] ?? '');
      $artist = NULL;
      if ($type === 'album' && str_contains($title, ' - ')) {
        [$artist, $title] = explode(' - ', $title, 2);
      }
      if ($title === '') {
        continue;
      }
      $results[$id] = [
        'provider' => 'discogs', 'id' => $id, 'type' => $type,
        'title' => $type === 'artist' ? $this->cleanName($title) : $title,
        'subtitle' => implode(' · ', array_filter([$artist, $hit['year'] ?? NULL, $hit['country'] ?? NULL])),
        'image' => $this->safeUrl($hit['cover_image'] ?? $hit['thumb'] ?? NULL),
      ];
    }
    return array_values($results);
  }

  public function getDetails(string $id, string $type): ?array {
    if (!in_array($type, ['artist', 'album', 'track'], TRUE)) {
      return NULL;
    }
    $position = NULL;
    if ($type === 'track') {
      if (!preg_match('/^([1-9][0-9]*):(.+)$/D', $id, $matches)) {
        return NULL;
      }
      [, $release_id, $position] = $matches;
    }
    else {
      if (!preg_match('/^[1-9][0-9]*$/D', $id)) {
        return NULL;
      }
      $release_id = $id;
    }
    $data = $this->request(($type === 'artist' ? 'artists/' : 'releases/') . $release_id);
    if ($data === NULL || empty($data['id'])) {
      return NULL;
    }
    $details = [
      'provider' => 'discogs', 'id' => $id, 'type' => $type,
      'title' => '', 'artist_name' => NULL, 'artist_id' => NULL,
      'description' => NULL, 'year' => NULL, 'image' => $this->image($data),
      'genres' => [], 'label' => NULL, 'website' => NULL,
      'duration' => NULL, 'members' => [], 'tracks' => [],
    ];
    if ($type === 'artist') {
      $details['title'] = $this->cleanName($data['name'] ?? '');
      $details['description'] = $this->profile($data['profile'] ?? '');
      $details['members'] = array_values(array_filter(array_map(fn($member) => $this->cleanName($member['name'] ?? ''), $data['members'] ?? [])));
      foreach ($data['urls'] ?? [] as $url) {
        if ($safe = $this->safeUrl($url)) {
          $details['website'] = $safe;
          break;
        }
      }
      return $details;
    }
    $details['title'] = $this->text($data['title'] ?? '');
    $details['artist_name'] = $this->artistName($data['artists'] ?? []);
    $artist_id = (string) ($data['artists'][0]['id'] ?? '');
    $details['artist_id'] = preg_match('/^[1-9][0-9]*$/D', $artist_id) ? $artist_id : NULL;
    $details['year'] = !empty($data['year']) ? (int) $data['year'] : NULL;
    $details['description'] = $this->profile($data['notes'] ?? '');
    $details['genres'] = array_values(array_unique(array_filter(array_map(fn($genre) => $this->text($genre), array_merge($data['genres'] ?? [], $data['styles'] ?? [])))));
    $labels = array_unique(array_filter(array_map(fn($label) => $this->cleanName($label['name'] ?? ''), $data['labels'] ?? [])));
    $details['label'] = $labels ? implode(', ', $labels) : NULL;
    $tracks = $this->tracks($data, $release_id);
    if ($type === 'album') {
      $details['tracks'] = $tracks;
      return $details;
    }
    foreach ($tracks as $track) {
      if ($track['id'] === $id) {
        $details['title'] = $track['title'];
        $details['duration'] = $track['duration'];
        // A track's notes are not the album's release notes.
        $details['description'] = NULL;
        return $details;
      }
    }
    return NULL;
  }

  /**
   * Makes read-only requests without following URLs supplied by API responses.
   */
  private function request(string $path, array $query = []): ?array {
    if ($this->rateLimited) {
      return NULL;
    }
    $token = trim((string) $this->configFactory->get('discogs_lookup.settings')->get('token'));
    $cid = 'discogs_lookup:' . hash('sha256', $token . ':' . $path . ':' . json_encode($query));
    if ($cached = $this->cache?->get($cid)) {
      return $cached->data;
    }
    $headers = ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/vnd.discogs.v2.discogs+json'];
    if ($token !== '') {
      $headers['Authorization'] = 'Discogs token=' . $token;
    }
    try {
      $response = $this->httpClient->request('GET', self::API . $path, [
        'headers' => $headers, 'query' => $query,
        'timeout' => 10, 'connect_timeout' => 5,
        'http_errors' => FALSE, 'allow_redirects' => FALSE,
      ]);
      $status = $response->getStatusCode();
      if ($status !== 200) {
        if ($status === 429) {
          $this->rateLimited = TRUE;
        }
        // Never log exception messages, request headers or response bodies:
        // they may contain authentication material or private provider data.
        $this->loggerFactory->get('discogs_lookup')->warning('Discogs returned HTTP @status.', ['@status' => $status]);
        return NULL;
      }
      $data = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($data)) {
        return NULL;
      }
      $this->cache?->set($cid, $data, time() + 300);
      return $data;
    }
    catch (GuzzleException | \JsonException $e) {
      $this->loggerFactory->get('discogs_lookup')->warning('Discogs request failed or returned invalid JSON.');
      return NULL;
    }
  }

  /**
   * Flattens sub-tracks, omitting headings while keeping resolvable IDs.
   */
  private function tracks(array $release, string $id): array {
    $flat = [];
    $flatten = function (array $rows) use (&$flatten, &$flat): void {
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        if (!empty($row['sub_tracks'])) {
          $flatten($row['sub_tracks']);
        }
        elseif (($row['type_'] ?? 'track') === 'track' && !empty($row['title'])) {
          $flat[] = $row;
        }
      }
    };
    $flatten($release['tracklist'] ?? []);
    $positions = array_count_values(array_map(fn($track) => (string) ($track['position'] ?? ''), $flat));
    $tracks = [];
    foreach ($flat as $index => $track) {
      $position = (string) ($track['position'] ?? '');
      // Repeated or missing positions require an index to stay unambiguous.
      $reference = $position !== '' && !str_starts_with($position, '@') && $positions[$position] === 1 ? $position : '@' . $index;
      $tracks[] = [
        'title' => $this->text($track['title']),
        'duration' => $this->duration($track['duration'] ?? ''),
        'id' => $id . ':' . $reference,
      ];
    }
    return $tracks;
  }

  private function duration(string $duration): ?int {
    if (!preg_match('/^\d+:[0-5]\d(?::[0-5]\d)?$/D', trim($duration))) {
      return NULL;
    }
    $seconds = 0;
    foreach (explode(':', trim($duration)) as $part) {
      $seconds = $seconds * 60 + (int) $part;
    }
    return $seconds;
  }

  private function artistName(array $artists): ?string {
    $names = array_filter(array_map(fn($artist) => $this->cleanName($artist['name'] ?? ''), $artists));
    return $names ? implode(', ', $names) : NULL;
  }

  private function cleanName(string $name): string {
    return preg_replace('/\s+\(\d+\)$/', '', $this->text($name));
  }

  private function text(string $text): string {
    return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  }

  private function profile(string $text): ?string {
    $text = preg_replace('/\[(?:a|r|m|l)=(.*?)\]/i', '$1', $text);
    $text = preg_replace('/\[\/?(?:b|i|u|url|quote)(?:=[^\]]*)?\]/i', '', $text);
    return $this->text($text) ?: NULL;
  }

  private function safeUrl(?string $url): ?string {
    if (!$url || !filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], TRUE)) {
      return NULL;
    }
    return $url;
  }

  private function image(array $data): ?string {
    $images = $data['images'] ?? [];
    usort($images, fn($a, $b) => (($b['type'] ?? '') === 'primary') <=> (($a['type'] ?? '') === 'primary') ?: (($b['width'] ?? 0) * ($b['height'] ?? 0)) <=> (($a['width'] ?? 0) * ($a['height'] ?? 0)));
    foreach ($images as $image) {
      if ($url = $this->safeUrl($image['uri'] ?? NULL)) {
        return $url;
      }
    }
    return NULL;
  }

  private function matches(string $title, string $query): bool {
    $normalize = fn($text) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    $title = $normalize($title);
    $query = $normalize($query);
    return $title !== '' && ($title === $query || str_contains($title, $query) || str_contains($query, $title));
  }

}
