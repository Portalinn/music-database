<?php

/**
 * Run with ddev drush php:script web/modules/custom/music_search/tests/search.php.
 * Tests provider selection and trusted results without external API calls.
 */

use Drupal\Core\Form\FormState;
use Drupal\music_search\Form\SearchForm;
use Drupal\music_search\MusicLookupInterface;
use Drupal\music_search\MusicSearchService;

class SearchTestProvider implements MusicLookupInterface {
  public array $calls = [];
  public function __construct(private string $provider) {}
  public function getProviderId(): string { return $this->provider; }
  public function getLabel(): string { return ucfirst($this->provider); }
  public function search(string $query, string $type): array {
    $this->calls[] = [$query, $type];
    return [['provider' => $this->provider, 'id' => '123:A2', 'type' => $type, 'title' => 'Test song', 'subtitle' => 'Test artist']];
  }
  public function getDetails(string $id, string $type): ?array { return NULL; }
}
class SearchTestForm extends SearchForm {
  protected function config($name) {
    $storage = new \Drupal\Core\Config\MemoryStorage();
    $config = new \Drupal\Core\Config\Config($name, $storage, new \Symfony\Component\EventDispatcher\EventDispatcher(), \Drupal::service('config.typed'));
    return $config->setData($name === 'discogs_lookup.settings' ? ['token' => 'test-only-token'] : []);
  }
}

function searchCheck(bool $ok, string $message): void {
  if (!$ok) { throw new RuntimeException($message); }
  echo "PASS: $message\n";
}
$spotify = new SearchTestProvider('spotify');
$discogs = new SearchTestProvider('discogs');
$form = new SearchTestForm(new MusicSearchService($spotify, $discogs));
$state = (new FormState())->setValues(['provider' => 'discogs', 'type' => 'track', 'query' => 'Test song']);
$state->setUserInput([]);
$state->setTriggeringElement(['#name' => 'search_music']);
$elements = [];
$form->validateForm($elements, $state);
searchCheck(!$state->hasAnyErrors(), 'Configured Discogs can be searched.');
$form->searchResults($elements, $state);
searchCheck(count($discogs->calls) === 1 && !$spotify->calls, 'Search calls the selected provider only.');
$state->setValue('result', '123:A2')->setTriggeringElement(['#name' => 'pick_music']);
$form->validateForm($elements, $state);
searchCheck(!$state->hasAnyErrors(), 'Compound Discogs track ID can be selected.');
$state->setRebuild(FALSE);
$form->submitForm($elements, $state);
searchCheck($state->getRedirect()->getOption('query')['id'] === '123:A2', 'Chosen track ID reaches the picker intact.');
$state->setValue('query', 'Different song');
$form->validateForm($elements, $state);
searchCheck(isset($state->getErrors()['query']), 'Changed search cannot reuse stale results.');
$state->clearErrors();
$state->setValue('query', 'Test song')->setValue('result', 'not-in-results');
$form->validateForm($elements, $state);
searchCheck(isset($state->getErrors()['result']), 'Unlisted result is rejected.');
$state->clearErrors();
$state->setValue('provider', 'spotify')->setTriggeringElement(['#name' => 'search_music']);
$form->validateForm($elements, $state);
searchCheck(isset($state->getErrors()['provider']), 'Missing credentials produce a clear validation error.');
