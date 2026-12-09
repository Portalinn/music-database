<?php

namespace Drupal\music_search;

/**
 * The one place the forms go to for search results and details.
 *
 * This class doesn't send any requests itself. It asks the lookup services
 * (Spotify, Discogs) and passes their answers on.
 */
class MusicSearchService {

  /**
   * The lookup services, keyed by provider ID ('spotify', 'discogs').
   *
   * @var \Drupal\music_search\MusicLookupInterface[]
   */
  protected array $providers = [];

  /**
   * Takes any number of lookup services; services.yml decides which.
   */
  public function __construct(MusicLookupInterface ...$providers) {
    foreach ($providers as $provider) {
      $this->providers[$provider->getProviderId()] = $provider;
    }
  }

  /**
   * Returns all lookup services, keyed by provider ID.
   *
   * @return \Drupal\music_search\MusicLookupInterface[]
   */
  public function getProviders(): array {
    return $this->providers;
  }

  /**
   * Searches one provider. The search form uses Spotify.
   *
   * @return array
   *   Search result arrays, see MusicLookupInterface.
   */
  public function search(string $query, string $type, string $provider = 'spotify'): array {
    if (!isset($this->providers[$provider])) {
      return [];
    }
    return $this->providers[$provider]->search($query, $type);
  }

  /**
   * Gets the full details of one item from one provider.
   *
   * @return array|null
   *   A details array, or NULL if the provider or item doesn't exist.
   */
  public function getDetails(string $provider, string $id, string $type): ?array {
    if (!isset($this->providers[$provider])) {
      return NULL;
    }
    return $this->providers[$provider]->getDetails($id, $type);
  }

  /**
   * Finds the same item in another provider.
   *
   * Used by the field picker: after the user picks something from Spotify,
   * this finds the matching Discogs entry (or the other way around).
   *
   * The best hit is a result with exactly the same title (not case
   * sensitive) whose subtitle also mentions the artist. If none, a result
   * with the same title. If none, the first result.
   *
   * @param string $provider
   *   The provider to search in, e.g. 'discogs'.
   * @param string $title
   *   The title of the item the user picked.
   * @param string $type
   *   'artist', 'album' or 'track'.
   * @param string|null $artistName
   *   The artist, for albums and tracks. Makes the search more precise.
   *
   * @return array|null
   *   One search result array, or NULL if nothing was found.
   */
  public function findMatch(string $provider, string $title, string $type, ?string $artistName = NULL): ?array {
    $query = $artistName ? $artistName . ' ' . $title : $title;
    $results = $this->search($query, $type, $provider);

    // Searching with the artist name can find nothing, so try the title alone.
    if (empty($results) && $artistName) {
      $results = $this->search($title, $type, $provider);
    }
    if (empty($results)) {
      return NULL;
    }

    $title = mb_strtolower(trim($title));
    $sameTitle = NULL;
    foreach ($results as $result) {
      if (mb_strtolower(trim($result['title'])) !== $title) {
        continue;
      }
      if ($artistName && str_contains(mb_strtolower($result['subtitle'] ?? ''), mb_strtolower($artistName))) {
        return $result;
      }
      if ($sameTitle === NULL) {
        $sameTitle = $result;
      }
    }
    return $sameTitle ?? $results[0];
  }

}
