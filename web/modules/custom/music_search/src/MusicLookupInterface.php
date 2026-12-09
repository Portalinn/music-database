<?php

namespace Drupal\music_search;

/**
 * Contract every lookup service (Spotify, Discogs, ...) implements.
 *
 * Search result shape (one per hit, it feeds the autocomplete):
 * @code
 * [
 *   'provider' => 'spotify',
 *   'id' => '4Z8W4fKeB5YxbusRsdQVPb',
 *   'type' => 'artist',        // artist | album | track
 *   'title' => 'Radiohead',
 *   'subtitle' => '1997 · OK Computer',
 *   'image' => 'https://...jpg', // or NULL
 * ]
 * @endcode
 *
 * Details shape. Same keys for every provider; a key a provider doesn't have
 * is NULL (or an empty array for list keys):
 * @code
 * [
 *   'provider' => 'spotify',
 *   'id' => '...',
 *   'type' => 'album',
 *   'title' => 'OK Computer',
 *   'artist_name' => 'Radiohead',   // album + track only
 *   'artist_id' => '...',           // provider ID of the main artist
 *   'description' => NULL,          // album description / artist bio
 *   'year' => 1997,
 *   'image' => 'https://...jpg',    // largest image URL
 *   'genres' => ['alternative rock'],
 *   'label' => 'Parlophone',        // publisher name
 *   'website' => NULL,              // artist only
 *   'duration' => 238,              // track only, in seconds
 *   'members' => ['Thom Yorke'],    // artist only
 *   'tracks' => [                   // album only
 *     ['title' => 'Airbag', 'duration' => 284, 'id' => '...'],
 *   ],
 * ]
 * @endcode
 */
interface MusicLookupInterface {

  /**
   * Machine name of the provider, e.g. 'spotify' or 'discogs'.
   */
  public function getProviderId(): string;

  /**
   * Human label, e.g. 'Spotify'.
   */
  public function getLabel(): string;

  /**
   * Free-text search.
   *
   * @param string $query
   *   What the user typed.
   * @param string $type
   *   'artist', 'album' or 'track'.
   *
   * @return array
   *   List of search result arrays (shape above), max 10.
   */
  public function search(string $query, string $type): array;

  /**
   * Full details for one item by the provider's own ID.
   *
   * @param string $id
   *   The provider's ID for the item.
   * @param string $type
   *   'artist', 'album' or 'track'.
   *
   * @return array|null
   *   A details array (shape above), or NULL if not found.
   */
  public function getDetails(string $id, string $type): ?array;

}
