<?php

namespace Drupal\music_search\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\music_search\MusicSearchService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Searches either provider and lets the user choose a result before import.
 */
class SearchForm extends FormBase {

  public function __construct(protected MusicSearchService $musicSearch) {}

  public static function create(ContainerInterface $container) {
    return new static($container->get('music_search.service'));
  }

  public function getFormId() {
    return 'music_search_search_form';
  }

  private function ready(string $provider): bool {
    return match ($provider) {
      'spotify' => (bool) ($this->config('spotify_lookup.settings')->get('client_id') && $this->config('spotify_lookup.settings')->get('client_secret')),
      'discogs' => (bool) $this->config('discogs_lookup.settings')->get('token'),
      default => FALSE,
    };
  }

  private function searchKey(FormStateInterface $state): array {
    return [
      (string) $state->getValue('provider'),
      (string) $state->getValue('type'),
      trim((string) $state->getValue('query')),
    ];
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['intro'] = ['#markup' => '<p>' . $this->t('Leitaðu hjá Spotify eða Discogs. Veldu niðurstöðu og berðu síðan saman upplýsingar áður en þú vistar. Þessi leit sækir ný gögn; almenna leitin á forsíðunni leitar aðeins í vistuðu efni.') . '</p>'];
    foreach (['spotify' => 'Spotify', 'discogs' => 'Discogs'] as $provider => $label) {
      if (!$this->ready($provider)) {
        $form[$provider . '_notice'] = ['#markup' => '<p><strong>' . $this->t('@provider-tenging er ekki stillt. Skrá þarf API-lykla á stillingasíðu tónlistarleitar áður en hægt er að nota hana.', ['@provider' => $label]) . '</strong></p>'];
      }
    }
    if ($this->currentUser()->hasPermission('administer site configuration')) {
      $form['settings'] = ['#type' => 'link', '#title' => $this->t('Opna API-stillingar og reitatengingar'), '#url' => Url::fromRoute('music_search.settings')];
    }
    $form['provider'] = [
      '#type' => 'radios', '#title' => $this->t('Leita hjá'),
      '#options' => ['spotify' => 'Spotify', 'discogs' => 'Discogs'],
      '#default_value' => $this->ready('spotify') ? 'spotify' : 'discogs', '#required' => TRUE,
    ];
    $form['type'] = [
      '#type' => 'radios', '#title' => $this->t('Hvað viltu finna?'),
      '#options' => ['artist' => $this->t('Flytjanda'), 'album' => $this->t('Plötu'), 'track' => $this->t('Lag')],
      '#default_value' => 'artist', '#required' => TRUE,
    ];
    $form['query'] = [
      '#type' => 'textfield', '#title' => $this->t('Leitarorð'), '#required' => TRUE,
      '#description' => $this->t('Skrifaðu heiti eða nafn og ýttu á Leita. Fyrir lag á Discogs skaltu byrja á lagatitlinum.'),
    ];
    $form['search'] = [
      '#type' => 'submit', '#name' => 'search_music', '#value' => $this->t('Leita'),
      '#submit' => ['::searchResults'], '#limit_validation_errors' => [['provider'], ['type'], ['query']],
    ];
    $results = $form_state->get('search_results') ?? [];
    if ($results) {
      $options = [];
      foreach ($results as $id => $result) {
        $options[$id] = $result['title'] . (!empty($result['subtitle']) ? ' — ' . $result['subtitle'] : '');
      }
      $form['result'] = [
        '#type' => 'select', '#title' => $this->t('Leitarniðurstöður'),
        '#options' => $options, '#empty_option' => $this->t('— Veldu rétta niðurstöðu —'),
        '#description' => $this->t('Athugaðu flytjanda og útgáfu. Ef þú breytir leitinni þarftu að ýta aftur á Leita.'),
      ];
      $form['next'] = ['#type' => 'submit', '#name' => 'pick_music', '#value' => $this->t('Velja upplýsingar')];
    }
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    [$provider, $type, $query] = $this->searchKey($form_state);
    if (!$this->ready($provider)) {
      $form_state->setErrorByName('provider', $this->t('API-lykla vantar fyrir valda veitu. Skráðu þá í stillingum eða veldu hina veituna.'));
    }
    if (mb_strlen($query) < 2) {
      $form_state->setErrorByName('query', $this->t('Skrifaðu að minnsta kosti tvo stafi.'));
    }
    if (($form_state->getTriggeringElement()['#name'] ?? '') === 'pick_music') {
      if ($this->searchKey($form_state) !== $form_state->get('search_key')) {
        $form_state->setErrorByName('query', $this->t('Leitin hefur breyst. Ýttu aftur á Leita og veldu niðurstöðu.'));
      }
      if (!isset(($form_state->get('search_results') ?? [])[$form_state->getValue('result') ?? ''])) {
        $form_state->setErrorByName('result', $this->t('Veldu niðurstöðu úr listanum áður en þú heldur áfram.'));
      }
    }
  }

  public function searchResults(array &$form, FormStateInterface $form_state): void {
    [$provider, $type, $query] = $this->searchKey($form_state);
    $results = [];
    foreach ($this->musicSearch->search($query, $type, $provider) as $result) {
      $results[(string) $result['id']] = $result;
    }
    $form_state->set('search_results', $results)->set('search_key', $this->searchKey($form_state));
    // Do not carry a selection from the previous search into the new results.
    $input = $form_state->getUserInput();
    unset($input['result']);
    $form_state->setUserInput($input)->setValue('result', '')->setRebuild();
    if (!$results) {
      $this->messenger()->addWarning($this->t('Engar niðurstöður fengust frá @provider. Prófaðu önnur leitarorð. Ef ekkert finnst heldur skaltu athuga tengingu og API-lykla; veitan gæti líka takmarkað beiðnir.', ['@provider' => ucfirst($provider)]));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $form_state->setRedirect('music_search.pick', [], ['query' => [
      'provider' => $form_state->getValue('provider'),
      'id' => (string) $form_state->getValue('result'),
      'type' => $form_state->getValue('type'),
    ]]);
  }

}
