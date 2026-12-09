<?php

namespace Drupal\discogs_lookup;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\music_search\MusicLookupInterface;
use GuzzleHttp\ClientInterface;

/**
 * Talks to the Discogs API.
 *
 * STUB: returns nothing yet so the service container builds. Steinar replaces
 * search() and getDetails() with the real calls in step B2.
 */
class DiscogsLookupService implements MusicLookupInterface {

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  public function getProviderId(): string {
    return 'discogs';
  }

  public function getLabel(): string {
    return 'Discogs';
  }

  public function search(string $query, string $type): array {
    return [];
  }

  public function getDetails(string $id, string $type): ?array {
    return NULL;
  }

}
