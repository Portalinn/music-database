<?php

/**
 * @file
 * Run: ddev drush php:script web/modules/custom/music_search/modules/discogs_lookup/tests/lookup.php
 *
 * Uses isolated in-memory settings and mocked HTTP; no real keys or API calls.
 */

use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Config\ConfigFactory;
use Drupal\Core\Config\MemoryStorage;
use Drupal\discogs_lookup\DiscogsLookupService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\EventDispatcher\EventDispatcher;

function expectDiscogs(bool $condition, string $message): void {
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

function discogsFixture(array $responses, array &$history, string $token = 'test-token'): DiscogsLookupService {
  $storage = new MemoryStorage();
  $storage->write('discogs_lookup.settings', ['token' => $token]);
  $factory = new class($storage, new EventDispatcher(), \Drupal::service('config.typed')) extends ConfigFactory {
    // Test fixtures must not inherit the real site's settings.php secrets.
    public function get($name) { return $this->getEditable($name); }
  };
  $stack = HandlerStack::create(new MockHandler($responses));
  $stack->push(Middleware::history($history));
  return new DiscogsLookupService(new Client(['handler' => $stack]), $factory, \Drupal::service('logger.factory'), new MemoryBackend(\Drupal::time()));
}

function discogsJson(array $data): Response {
  return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
}

$release = [
  'id' => 123, 'title' => 'Debut', 'year' => 1993,
  'artists' => [['id' => 42, 'name' => 'Björk']],
  'labels' => [['name' => 'One Little Indian (2)'], ['name' => 'One Little Indian (2)']],
  'genres' => ['Electronic'], 'styles' => ['Downtempo', 'Electronic'],
  'notes' => '[b]Release notes[/b]',
  'images' => [['type' => 'secondary', 'width' => 1000, 'height' => 1000, 'uri' => 'https://images.example/secondary.jpg'], ['type' => 'primary', 'uri' => 'https://images.example/front.jpg']],
  'tracklist' => [
    ['type_' => 'heading', 'title' => 'Side A'],
    ['type_' => 'track', 'position' => 'A1', 'title' => 'Human Behaviour', 'duration' => '4:12'],
    ['type_' => 'index', 'title' => 'Suite', 'sub_tracks' => [
      ['type_' => 'track', 'title' => 'First part', 'duration' => '1:02:03'],
      ['type_' => 'track', 'title' => 'Second part', 'duration' => ''],
    ]],
  ],
];
$history = [];
$service = discogsFixture([discogsJson(['results' => [['id' => 42, 'title' => 'Björk (2)', 'thumb' => 'javascript:bad']]])], $history);
$hits = $service->search('Björk', 'artist');
expectDiscogs($hits[0]['title'] === 'Björk' && $hits[0]['id'] === '42' && $hits[0]['image'] === NULL, 'Artist search normalization failed.');
expectDiscogs($history[0]['request']->getHeaderLine('Authorization') === 'Discogs token=test-token', 'Token not sent in Authorization header.');
expectDiscogs(!str_contains((string) $history[0]['request']->getUri(), 'test-token'), 'Token leaked in URL.');
expectDiscogs($history[0]['request']->getHeaderLine('User-Agent') !== '', 'Missing User-Agent.');
$service->search('Björk', 'artist');
expectDiscogs(count($history) === 1, 'Identical search not cached.');
echo "PASS: artist search, safe URLs, auth header and cache.\n";

$history = [];
$service = discogsFixture([discogsJson(['results' => [['id' => 123, 'title' => 'Björk - Debut', 'year' => 1993]]]), discogsJson($release)], $history);
$hits = $service->search('Debut', 'album');
expectDiscogs($hits[0]['title'] === 'Debut' && str_contains($hits[0]['subtitle'], 'Björk'), 'Album search title mismatch.');
$album = $service->getDetails('123', 'album');
expectDiscogs($album['label'] === 'One Little Indian', 'Publisher missing.');
expectDiscogs($album['genres'] === ['Electronic', 'Downtempo'], 'Genre merging failed.');
expectDiscogs($album['image'] === 'https://images.example/front.jpg', 'Primary image not preferred.');
expectDiscogs(count($album['tracks']) === 3 && $album['tracks'][0]['duration'] === 252, 'Tracklist or duration incorrect.');
expectDiscogs($album['tracks'][1]['duration'] === 3723 && $album['tracks'][2]['duration'] === NULL, 'Long or unknown duration incorrect.');
foreach ($album['tracks'] as $track) {
  $detail = $service->getDetails($track['id'], 'track');
  expectDiscogs($detail['title'] === $track['title'] && $detail['duration'] === $track['duration'], 'Album track ID cannot be resolved.');
}
expectDiscogs($service->getDetails('123:missing', 'track') === NULL, 'Missing track accepted.');
expectDiscogs(count($history) === 2, 'Release details not reused from cache.');
echo "PASS: albums, publisher, genres, images, nested tracks, resolvable IDs and durations.\n";

$history = [];
$service = discogsFixture([discogsJson(['results' => [['id' => 123, 'title' => 'Björk - Debut']]]), discogsJson($release)], $history);
$hits = $service->search('Human Behaviour', 'track');
expectDiscogs(count($hits) === 1 && $hits[0]['id'] === '123:A1', 'Track search failed.');
parse_str($history[0]['request']->getUri()->getQuery(), $parameters);
expectDiscogs($parameters['track'] === 'Human Behaviour' && $parameters['type'] === 'release', 'Wrong track search parameters.');
echo "PASS: track search uses Discogs release tracklists.\n";

$history = [];
$service = discogsFixture([discogsJson(['id' => 42, 'name' => 'Björk', 'profile' => '[b]Singer[/b] [a=Sugarcubes]', 'members' => [['name' => 'Member (2)']], 'urls' => ['javascript:bad', 'https://bjork.com/']])], $history);
$artist = $service->getDetails('42', 'artist');
expectDiscogs($artist['description'] === 'Singer Sugarcubes' && $artist['website'] === 'https://bjork.com/' && $artist['members'] === ['Member'], 'Artist details incorrect.');
expectDiscogs(count($artist) === 15, 'Shared details contract has wrong keys.');
echo "PASS: artist biography, members and website.\n";

foreach ([401, 404, 429, 500] as $status) {
  $history = [];
  $service = discogsFixture([new Response($status)], $history);
  expectDiscogs($service->getDetails('42', 'artist') === NULL, 'HTTP failure not handled.');
  if ($status === 429) {
    expectDiscogs($service->getDetails('43', 'artist') === NULL && count($history) === 1, 'Rate limit ignored.');
  }
}
$history = [];
$service = discogsFixture([new Response(200, [], 'not-json')], $history);
expectDiscogs($service->getDetails('42', 'artist') === NULL, 'Invalid JSON not handled.');
$history = [];
$service = discogsFixture([], $history, '');
expectDiscogs($service->search('Björk', 'artist') === [], 'Search without token should be skipped.');
expectDiscogs($service->getDetails('../users/me', 'artist') === NULL, 'Unsafe ID accepted.');
expectDiscogs($service->search('test', 'invalid') === [] && $service->getDetails('42', 'invalid') === NULL, 'Invalid type accepted.');
expectDiscogs($history === [], 'Invalid input caused an HTTP call.');
echo "PASS: missing token, invalid IDs/types, HTTP failures, rate limiting and invalid JSON.\n";
