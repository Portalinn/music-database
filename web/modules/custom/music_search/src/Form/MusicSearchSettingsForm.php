<?php

namespace Drupal\music_search\Form;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\music_search\ApiCredentials;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configures providers and maps lookup values to existing node fields.
 */
class MusicSearchSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ApiCredentials $credentials,
    protected CacheBackendInterface $cache,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager'),
      new ApiCredentials($container->getParameter('app.root') . '/' . $container->getParameter('site.path')),
      $container->get('cache.default'),
    );
  }

  public function getFormId() {
    return 'music_search_settings_form';
  }

  protected function getEditableConfigNames() {
    return ['music_search.settings'];
  }

  /**
   * The importer uses the keys agreed in music_search.settings.yml.
   */
  private function mappingKeys(): array {
    return [
      'artist' => ['title', 'description', 'image', 'website', 'members', 'genres', 'spotify_id', 'discogs_id'],
      'album' => ['title', 'description', 'image', 'year', 'genres', 'label', 'artist', 'tracks', 'spotify_id', 'discogs_id'],
      'track' => ['title', 'duration', 'spotify_id', 'discogs_id'],
    ];
  }

  private function labels(): array {
    return [
      'title' => $this->t('Heiti'), 'description' => $this->t('Lýsing'),
      'image' => $this->t('Mynd'), 'website' => $this->t('Vefsíða'),
      'members' => $this->t('Meðlimir'), 'genres' => $this->t('Tónlistarstefnur'),
      'year' => $this->t('Útgáfuár'), 'label' => $this->t('Útgefandi'),
      'artist' => $this->t('Flytjandi'), 'tracks' => $this->t('Lög'),
      'duration' => $this->t('Lengd'), 'spotify_id' => $this->t('Spotify-auðkenni'),
      'discogs_id' => $this->t('Discogs-auðkenni'),
    ];
  }

  /**
   * Offer writable, compatible fields from the selected content type only.
   */
  private function fieldOptions(string $bundle, string $key): array {
    $options = ['' => $this->t('— Ekki vista —')];
    if ($bundle === '' || !$this->entityTypeManager->getStorage('node_type')->load($bundle)) {
      return $options;
    }
    foreach ($this->entityFieldManager->getFieldDefinitions('node', $bundle) as $name => $field) {
      if ($field->isComputed() || $field->isReadOnly() || ($name !== 'title' && !str_starts_with($name, 'field_'))) {
        continue;
      }
      $type = $field->getType();
      $target = $field->getSetting('target_type');
      $valid = match ($key) {
        'title' => in_array($type, ['string', 'string_long'], TRUE),
        'description' => in_array($type, ['text', 'text_long', 'text_with_summary', 'string_long', 'string'], TRUE),
        'image' => $type === 'entity_reference' && $target === 'media',
        'website' => $type === 'link',
        'genres' => $type === 'entity_reference' && $target === 'taxonomy_term',
        'artist', 'members', 'label', 'tracks' => $type === 'entity_reference' && $target === 'node',
        'year' => $type === 'integer',
        'duration' => in_array($type, ['integer', 'duration'], TRUE),
        'spotify_id', 'discogs_id' => in_array($type, ['string', 'integer'], TRUE),
        default => FALSE,
      };
      if ($valid) {
        $options[$name] = $field->getLabel() . ' (' . $name . ')';
      }
    }
    return $options;
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('music_search.settings');
    $form['api'] = ['#type' => 'details', '#title' => $this->t('API-stillingar'), '#open' => TRUE, '#tree' => TRUE];
    $form['api']['help'] = ['#markup' => '<p>' . $this->t('Lyklar eru vistaðir í settings.secrets.php á þessum vef, ekki í gagnagrunni eða útfluttum stillingum. Skildu reit auðan til að halda núverandi gildi.') . '</p>'];
    foreach (['spotify' => ['client_id' => 'Client ID', 'client_secret' => 'Client secret'], 'discogs' => ['token' => 'Token']] as $provider => $keys) {
      $effective = $this->configFactory->get($provider . '_lookup.settings');
      $form['api'][$provider] = ['#type' => 'fieldset', '#title' => ucfirst($provider)];
      foreach ($keys as $key => $label) {
        $form['api'][$provider][$key] = [
          '#type' => 'password', '#title' => $label, '#maxlength' => 512,
          '#attributes' => ['autocomplete' => 'new-password'],
          '#description' => $effective->get($key) ? $this->t('Gildi er þegar skráð. Það er ekki birt hér.') : $this->t('Ekkert gildi hefur verið skráð.'),
        ];
      }
      $form['api'][$provider]['clear'] = ['#type' => 'checkbox', '#title' => $this->t('Hreinsa skráða lykla fyrir @provider', ['@provider' => ucfirst($provider)])];
    }
    $form['mapping'] = ['#type' => 'container', '#tree' => TRUE, '#attributes' => ['id' => 'music-search-mapping']];
    $bundles = [];
    foreach ($this->entityTypeManager->getStorage('node_type')->loadMultiple() as $id => $type) {
      $bundles[$id] = $type->label() . ' (' . $id . ')';
    }
    $type_labels = ['artist' => $this->t('Flytjandi'), 'album' => $this->t('Plata'), 'track' => $this->t('Lag')];
    foreach ($this->mappingKeys() as $type => $keys) {
      $bundle = (string) ($form_state->getValue(['mapping', $type, 'bundle']) ?? $config->get("mapping.$type.bundle") ?? '');
      $form['mapping'][$type] = ['#type' => 'details', '#title' => $type_labels[$type], '#open' => TRUE];
      $form['mapping'][$type]['bundle'] = [
        '#type' => 'select', '#title' => $this->t('Efnisgerð'), '#options' => $bundles,
        '#empty_option' => $this->t('— Veldu efnisgerð —'), '#default_value' => $bundle, '#required' => TRUE,
        '#ajax' => ['callback' => '::refreshMapping', 'wrapper' => 'music-search-mapping'],
        '#limit_validation_errors' => [],
      ];
      foreach ($keys as $key) {
        $options = $this->fieldOptions($bundle, $key);
        $saved = $config->get("mapping.$type.$key") ?? '';
        $form['mapping'][$type][$key] = [
          '#type' => 'select', '#title' => $this->labels()[$key], '#options' => $options,
          '#default_value' => isset($options[$saved]) ? $saved : '',
          '#description' => $this->t('Veldu reit úr efnisgerðinni að ofan.'),
        ];
      }
    }
    $form['publish_imported'] = [
      '#type' => 'checkbox', '#title' => $this->t('Birta innflutt efni'),
      '#default_value' => $config->get('publish_imported'),
    ];
    return parent::buildForm($form, $form_state);
  }

  public function refreshMapping(array &$form, FormStateInterface $form_state): array {
    return $form['mapping'];
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    foreach ($this->mappingKeys() as $type => $keys) {
      $bundle = (string) $form_state->getValue(['mapping', $type, 'bundle']);
      $used = [];
      foreach ($keys as $key) {
        $field = (string) $form_state->getValue(['mapping', $type, $key]);
        if ($field !== '' && !isset($this->fieldOptions($bundle, $key)[$field])) {
          $form_state->setError($form['mapping'][$type][$key], $this->t('Veldu gildan reit í valinni efnisgerð.'));
        }
        elseif ($field !== '' && isset($used[$field])) {
          $form_state->setError($form['mapping'][$type][$key], $this->t('Sami reitur má ekki taka við tveimur mismunandi gildum.'));
        }
        $used[$field] = TRUE;
      }
      foreach (['title', 'spotify_id', 'discogs_id'] as $required) {
        if (!$form_state->getValue(['mapping', $type, $required])) {
          $form_state->setError($form['mapping'][$type][$required], $this->t('Velja þarf reit fyrir heiti og auðkenni beggja veitna.'));
        }
      }
    }
    foreach (['spotify', 'discogs'] as $provider) {
      $values = $form_state->getValue(['api', $provider]) ?? [];
      if (!empty($values['clear']) && count(array_filter(array_diff_key($values, ['clear' => TRUE]), fn($v) => trim((string) $v) !== ''))) {
        $form_state->setError($form['api'][$provider], $this->t('Veldu annaðhvort að hreinsa lykla eða slá inn ný gildi.'));
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $credentials = [];
    $changed = FALSE;
    foreach (['spotify' => ['client_id', 'client_secret'], 'discogs' => ['token']] as $provider => $keys) {
      $effective = $this->configFactory->get($provider . '_lookup.settings');
      foreach ($keys as $key) {
        $new = trim((string) $form_state->getValue(['api', $provider, $key]));
        $clear = (bool) $form_state->getValue(['api', $provider, 'clear']);
        $changed = $changed || $new !== '' || $clear;
        $credentials[$provider . '_lookup.settings'][$key] = $clear ? '' : ($new !== '' ? $new : (string) $effective->get($key));
      }
    }
    if ($changed) {
      try {
        $this->credentials->save($credentials);
        // A cached Spotify access token must not survive a credential change.
        $this->cache->delete('spotify_lookup:token');
      }
      catch (\RuntimeException $e) {
        $this->messenger()->addError($this->t('Ekki tókst að vista lykla. Athugaðu skrifréttindi á settings.secrets.php. Engar breytingar voru vistaðar á reitatengingum.'));
        return;
      }
    }
    $this->config('music_search.settings')
      ->set('mapping', $form_state->getValue('mapping'))
      ->set('publish_imported', (bool) $form_state->getValue('publish_imported'))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
