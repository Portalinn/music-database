<?php

namespace Drupal\music_search\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * The music search page: choose a type, type a name, pick a suggestion.
 */
class SearchForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'music_search_search_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $type = $form_state->getValue('type') ?: 'artist';

    $form['type'] = [
      '#type' => 'radios',
      '#title' => $this->t('What are you looking for?'),
      '#options' => [
        'artist' => $this->t('Artist'),
        'album' => $this->t('Album'),
        'track' => $this->t('Song'),
      ],
      '#default_value' => $type,
      // The autocomplete URL contains the type, so the search field has to be
      // rebuilt when the type changes.
      '#ajax' => [
        'callback' => '::updateSearchField',
        'wrapper' => 'music-search-query',
      ],
    ];

    $form['query'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Search Spotify'),
      '#description' => $this->t('Start typing and pick one of the suggestions.'),
      '#required' => TRUE,
      '#autocomplete_route_name' => 'music_search.autocomplete',
      '#autocomplete_route_parameters' => ['type' => $type],
      '#prefix' => '<div id="music-search-query">',
      '#suffix' => '</div>',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Next'),
    ];

    return $form;
  }

  /**
   * AJAX callback: returns the rebuilt search field.
   */
  public function updateSearchField(array &$form, FormStateInterface $form_state) {
    return $form['query'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    // Only the AJAX call from the radios has no "Next" click; skip it.
    if ($form_state->getTriggeringElement()['#type'] != 'submit') {
      return;
    }
    // A picked suggestion looks like "spotify:4Z8W4fKeB5YxbusRsdQVPb".
    $value = trim((string) $form_state->getValue('query'));
    if (!preg_match('/^(spotify|discogs):([A-Za-z0-9]+)$/', $value)) {
      $form_state->setErrorByName('query', $this->t('Please pick one of the suggestions from the list.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    [$provider, $id] = explode(':', trim($form_state->getValue('query')), 2);

    // The picker route (B4) is not enabled until FieldPickerForm exists, so
    // the URL is built from the path instead of the route name.
    $form_state->setRedirectUrl(Url::fromUserInput('/admin/content/music-search/pick', [
      'query' => [
        'provider' => $provider,
        'id' => $id,
        'type' => $form_state->getValue('type'),
      ],
    ]));
  }

}
