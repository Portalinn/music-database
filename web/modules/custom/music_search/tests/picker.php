<?php

/**
 * @file
 * Run: ddev drush php:script web/modules/custom/music_search/tests/picker.php
 * Uses mocked providers, the real importer and a rolled-back DB transaction.
 */

use Drupal\Core\Form\FormState;
use Drupal\music_search\Form\FieldPickerForm;
use Drupal\music_search\MusicLookupInterface;
use Drupal\music_search\MusicSearchService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class PickerTestProvider implements MusicLookupInterface {
  public function __construct(private string $provider, private array $data) {}
  public function getProviderId(): string { return $this->provider; }
  public function getLabel(): string { return ucfirst($this->provider); }
  public function search(string $query, string $type): array {
    return [['provider' => $this->provider, 'id' => $this->data['id'], 'type' => $type, 'title' => $this->data['title'], 'subtitle' => 'Test', 'image' => NULL]];
  }
  public function getDetails(string $id, string $type): ?array {
    return $id === $this->data['id'] ? $this->data : NULL;
  }
}

function checkPicker(bool $condition, string $message): void {
  if (!$condition) { throw new RuntimeException($message); }
}

$storage = \Drupal::entityTypeManager()->getStorage('node');
$before = (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute();
$transaction = \Drupal::database()->startTransaction();
\Drupal::service('account_switcher')->switchTo(\Drupal\user\Entity\User::load(1));
try {
  $spotify = [
    'provider' => 'spotify', 'type' => 'album', 'id' => str_repeat('S', 22),
    'title' => 'B4 test album Spotify', 'artist_name' => 'B4 test Spotify artist',
    'artist_id' => str_repeat('P', 22), 'image' => NULL,
    'genres' => ['Spotify test genre'], 'label' => 'Spotify test label',
    'year' => 2000, 'tracks' => [],
  ];
  $discogs = [
    'provider' => 'discogs', 'type' => 'album', 'id' => '987654321',
    'title' => 'B4 test album Discogs', 'artist_name' => 'B4 test Discogs artist',
    'artist_id' => '987654320', 'image' => NULL,
    'genres' => ['B4 Discogs genre'], 'label' => 'B4 Discogs label',
    'year' => 2001,
    'tracks' => [['title' => 'B4 test song', 'duration' => 125, 'id' => '987654321:A1']],
  ];
  $service = new MusicSearchService(new PickerTestProvider('spotify', $spotify), new PickerTestProvider('discogs', $discogs));
  $requests = new RequestStack();
  $requests->push(new Request(['provider' => 'spotify', 'id' => $spotify['id'], 'type' => 'album']));
  $picker = new FieldPickerForm($service, \Drupal::service('music_search.importer'), $requests);
  $renderable = \Drupal::formBuilder()->getForm($picker);
  $html = (string) \Drupal::service('renderer')->renderInIsolation($renderable);
  checkPicker(str_contains($html, 'Sækja samanburð') && str_contains($html, 'save_music') && str_contains($html, 'B4 test album Spotify'), 'Full Form API rendering failed.');
  echo "PASS: complete Form API form renders with comparison and save controls.\n";
  $state = (new FormState())->setRequestMethod('POST');
  $form = $picker->buildForm([], $state);
  checkPicker(count($state->get('provider_details')) === 1, 'Fuzzy match was accepted automatically.');
  $state->setValue('other_id', $discogs['id']);
  $picker->loadComparison($form, $state);
  $form = $picker->buildForm([], $state);
  $choices = ['title' => 'spotify', 'description' => 'skip', 'image' => 'skip', 'artist_name' => 'discogs', 'year' => 'discogs', 'genres' => 'discogs', 'label' => 'discogs', 'tracks' => 'discogs'];
  $state->setRebuild(FALSE)->setValue('choices', $choices)->setTriggeringElement(['#name' => 'save_music']);
  $picker->validateForm($form, $state);
  checkPicker(!$state->hasAnyErrors(), implode('; ', $state->getErrors()));
  $picker->submitForm($form, $state);
  $route = $state->getRedirect();
  checkPicker($route !== NULL && $route->getRouteName() === 'entity.node.canonical', 'Picker did not redirect to saved node.');
  $node = $storage->load($route->getRouteParameters()['node']);
  checkPicker($node->label() === $spotify['title'], 'Title did not come from Spotify.');
  checkPicker($node->field_discogs_id->value === $discogs['id'] && $node->field_spotify_id->value === $spotify['id'], 'Both IDs were not saved.');
  checkPicker($node->field_genre->entity->label() === 'B4 Discogs genre', 'Genres did not come from Discogs.');
  checkPicker($node->field_publisher->entity->label() === 'B4 Discogs label', 'Publisher did not come from Discogs.');
  checkPicker($node->field_artist->entity->label() === $discogs['artist_name'], 'Artist reference missing.');
  checkPicker($node->field_artist->entity->field_discogs_id->value === $discogs['artist_id'], 'Artist ID missing.');
  $song = $node->field_songs->entity;
  checkPicker($song->field_discogs_id->value === '987654321:A1' && $song->field_spotify_id->isEmpty(), 'Discogs track ID assigned to wrong provider.');
  echo "PASS: mixed fields, both provider IDs, artist reference and track IDs.\n";
  $count = (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute();
  $picker->submitForm($form, $state);
  checkPicker($count === (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute(), 'Repeat import created duplicates.');
  echo "PASS: repeat import creates no duplicate nodes.\n";
  $invalid = clone $state;
  $invalid->clearErrors();
  $invalid->setValue('other_id', 'another-release');
  $picker->validateForm($form, $invalid);
  checkPicker($invalid->hasAnyErrors(), 'Changed but unloaded comparison was accepted.');
  echo "PASS: changed comparison requires reload.\n";
}
finally {
  \Drupal::service('search_api.post_request_indexing')->destruct();
  $transaction->rollBack();
  \Drupal::service('account_switcher')->switchBack();
  $storage->resetCache();
}
checkPicker($before === (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute(), 'Test content was left behind.');
echo "PASS: test transaction rolled back; no fixture nodes remain.\n";
