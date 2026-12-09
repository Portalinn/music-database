<?php

namespace Drupal\spotify_lookup;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\music_search\MusicLookupInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Talks to the Spotify Web API.
 *
 * This is the only class that sends requests to Spotify. It returns the
 * arrays described in MusicLookupInterface.
 */
class SpotifyLookupService implements MusicLookupInterface {

  /**
   * Where the access token is kept in the cache.
   */
  const TOKEN_CID = 'spotify_lookup:token';

  /**
   * Base URL of the Web API.
   */
  const API_URL = 'https://api.spotify.com/v1';

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected CacheBackendInterface $cache,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getProviderId(): string {
    return 'spotify';
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel(): string {
    return 'Spotify';
  }

  /**
   * {@inheritdoc}
   */
  public function search(string $query, string $type): array {
    $query = trim($query);
    if ($query === '' || !in_array($type, ['artist', 'album', 'track'])) {
      return [];
    }

    // Spotify allows at most 10 results per search since 2026.
    $data = $this->get('/search', [
      'q' => $query,
      'type' => $type,
      'limit' => 10,
    ]);
    if (empty($data[$type . 's']['items'])) {
      return [];
    }

    $results = [];
    foreach ($data[$type . 's']['items'] as $item) {
      if (empty($item['id'])) {
        continue;
      }
      $results[] = [
        'provider' => 'spotify',
        'id' => $item['id'],
        'type' => $type,
        'title' => $item['name'] ?? '',
        'subtitle' => $this->subtitle($item, $type),
        'image' => $this->smallestImage($item),
      ];
    }
    return $results;
  }

  /**
   * {@inheritdoc}
   */
  public function getDetails(string $id, string $type): ?array {
    if ($id === '') {
      return NULL;
    }

    switch ($type) {
      case 'artist':
        $data = $this->get('/artists/' . rawurlencode($id));
        return $data ? $this->artistDetails($data) : NULL;

      case 'album':
        $data = $this->get('/albums/' . rawurlencode($id));
        return $data ? $this->albumDetails($data) : NULL;

      case 'track':
        $data = $this->get('/tracks/' . rawurlencode($id));
        return $data ? $this->trackDetails($data) : NULL;
    }
    return NULL;
  }

  /**
   * Builds the details array for an artist.
   */
  protected function artistDetails(array $data): array {
    $details = $this->emptyDetails($data['id'], 'artist');
    $details['title'] = $data['name'] ?? '';
    $details['image'] = $this->largestImage($data);
    $details['genres'] = $data['genres'] ?? [];
    return $details;
  }

  /**
   * Builds the details array for an album, including all of its tracks.
   */
  protected function albumDetails(array $data): array {
    $details = $this->emptyDetails($data['id'], 'album');
    $details['title'] = $data['name'] ?? '';
    $details['artist_name'] = $data['artists'][0]['name'] ?? NULL;
    $details['artist_id'] = $data['artists'][0]['id'] ?? NULL;
    $details['year'] = $this->year($data['release_date'] ?? '');
    $details['image'] = $this->largestImage($data);
    $details['genres'] = $data['genres'] ?? [];

    // The album response holds the first page of tracks. If there are more,
    // keep asking for the next page until we have them all.
    $page = $data['tracks'] ?? [];
    $tracks = $page['items'] ?? [];
    $offset = count($tracks);
    while (!empty($page['next']) && $offset < 500) {
      $page = $this->get('/albums/' . rawurlencode($data['id']) . '/tracks', [
        'limit' => 50,
        'offset' => $offset,
      ]);
      if (empty($page['items'])) {
        break;
      }
      $tracks = array_merge($tracks, $page['items']);
      $offset = count($tracks);
    }

    foreach ($tracks as $track) {
      $details['tracks'][] = [
        'title' => $track['name'] ?? '',
        'duration' => $this->seconds($track['duration_ms'] ?? NULL),
        'id' => $track['id'] ?? NULL,
      ];
    }
    return $details;
  }

  /**
   * Builds the details array for a single track.
   */
  protected function trackDetails(array $data): array {
    $details = $this->emptyDetails($data['id'], 'track');
    $details['title'] = $data['name'] ?? '';
    $details['artist_name'] = $data['artists'][0]['name'] ?? NULL;
    $details['artist_id'] = $data['artists'][0]['id'] ?? NULL;
    $details['duration'] = $this->seconds($data['duration_ms'] ?? NULL);
    // A track has no picture or year of its own, so use the album's.
    if (!empty($data['album'])) {
      $details['year'] = $this->year($data['album']['release_date'] ?? '');
      $details['image'] = $this->largestImage($data['album']);
    }
    return $details;
  }

  /**
   * Returns a details array with every key set to "nothing".
   *
   * Spotify has no description, label, website or members, so those stay
   * empty and the user can take them from Discogs instead.
   */
  protected function emptyDetails(string $id, string $type): array {
    return [
      'provider' => 'spotify',
      'id' => $id,
      'type' => $type,
      'title' => '',
      'artist_name' => NULL,
      'artist_id' => NULL,
      'description' => NULL,
      'year' => NULL,
      'image' => NULL,
      'genres' => [],
      'label' => NULL,
      'website' => NULL,
      'duration' => NULL,
      'members' => [],
      'tracks' => [],
    ];
  }

  /**
   * Makes the second line of an autocomplete suggestion.
   */
  protected function subtitle(array $item, string $type): string {
    $artist = $item['artists'][0]['name'] ?? '';
    if ($type == 'album') {
      $year = $this->year($item['release_date'] ?? '');
      return trim($artist . ($year ? ' · ' . $year : ''));
    }
    if ($type == 'track') {
      $album = $item['album']['name'] ?? '';
      return trim($artist . ($album ? ' · ' . $album : ''));
    }
    return '';
  }

  /**
   * Spotify lists images biggest first, so the first one is the largest.
   */
  protected function largestImage(array $item): ?string {
    return $item['images'][0]['url'] ?? NULL;
  }

  /**
   * The last image is the smallest, which is enough for a thumbnail.
   */
  protected function smallestImage(array $item): ?string {
    $images = $item['images'] ?? $item['album']['images'] ?? [];
    if (empty($images)) {
      return NULL;
    }
    return end($images)['url'] ?? NULL;
  }

  /**
   * Gets the year from a date like "2011-11-15" or just "2011".
   */
  protected function year(string $date): ?int {
    $year = (int) substr($date, 0, 4);
    return $year > 0 ? $year : NULL;
  }

  /**
   * Turns milliseconds into whole seconds.
   */
  protected function seconds($ms): ?int {
    return is_numeric($ms) ? (int) round($ms / 1000) : NULL;
  }

  /**
   * Sends a GET request to the API and returns the decoded JSON.
   *
   * @return array
   *   The response data, or an empty array if something went wrong.
   */
  protected function get(string $path, array $query = []): array {
    $token = $this->getToken();
    if (!$token) {
      return [];
    }

    try {
      $response = $this->httpClient->request('GET', self::API_URL . $path, [
        'query' => $query,
        'headers' => ['Authorization' => 'Bearer ' . $token],
        'timeout' => 10,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
      return is_array($data) ? $data : [];
    }
    catch (GuzzleException $e) {
      // 401 means the token is no longer valid, so forget it.
      if ($e->getCode() == 401) {
        $this->cache->delete(self::TOKEN_CID);
      }
      $this->logger()->error('Spotify request to @path failed: @message', [
        '@path' => $path,
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Gets an access token with the client credentials flow.
   *
   * The token is valid for an hour, so it is cached and reused until a minute
   * before it runs out.
   */
  protected function getToken(): ?string {
    $cached = $this->cache->get(self::TOKEN_CID);
    if ($cached) {
      return $cached->data;
    }

    $config = $this->configFactory->get('spotify_lookup.settings');
    $id = $config->get('client_id');
    $secret = $config->get('client_secret');
    if (empty($id) || empty($secret)) {
      $this->logger()->warning('Spotify client ID or secret is missing.');
      return NULL;
    }

    try {
      $response = $this->httpClient->request('POST', 'https://accounts.spotify.com/api/token', [
        'form_params' => ['grant_type' => 'client_credentials'],
        'headers' => ['Authorization' => 'Basic ' . base64_encode($id . ':' . $secret)],
        'timeout' => 10,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
    }
    catch (GuzzleException $e) {
      $this->logger()->error('Could not get a Spotify token: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }

    if (empty($data['access_token'])) {
      return NULL;
    }
    $lifetime = max(60, (int) ($data['expires_in'] ?? 3600) - 60);
    $this->cache->set(self::TOKEN_CID, $data['access_token'], time() + $lifetime);
    return $data['access_token'];
  }

  /**
   * The logger channel for this module.
   */
  protected function logger() {
    return $this->loggerFactory->get('spotify_lookup');
  }

}
