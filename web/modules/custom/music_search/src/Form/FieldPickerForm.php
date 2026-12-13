<?php

namespace Drupal\music_search\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\music_search\MusicImporter;
use Drupal\music_search\MusicSearchService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Lets the user choose the provider separately for each imported value.
 */
class FieldPickerForm extends FormBase {

  public function __construct(
    protected MusicSearchService $musicSearch,
    protected MusicImporter $importer,
    protected RequestStack $lookupRequests,
  ) {}

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('music_search.service'),
      $container->get('music_search.importer'),
      $container->get('request_stack'),
    );
  }

  public function getFormId() {
    return 'music_search_field_picker_form';
  }

  private function fields(string $type): array {
    $fields = [
      'title' => $this->t('Heiti'), 'description' => $this->t('Lýsing'),
      'image' => $this->t('Mynd'),
    ];
    return $fields + match ($type) {
      'artist' => ['website' => $this->t('Vefsíða'), 'members' => $this->t('Meðlimir'), 'genres' => $this->t('Tónlistarstefnur')],
      'album' => ['artist_name' => $this->t('Flytjandi'), 'year' => $this->t('Útgáfuár'), 'genres' => $this->t('Tónlistarstefnur'), 'label' => $this->t('Útgefandi'), 'tracks' => $this->t('Lagalisti')],
      'track' => ['duration' => $this->t('Lengd í sekúndum')],
    };
  }

  private function hasValue(mixed $value): bool {
    return $value !== NULL && $value !== '' && $value !== [];
  }

  private function preview(mixed $value): string {
    if (is_array($value)) {
      return implode("\n", array_map(fn($item) => is_array($item) ? ($item['title'] ?? '') . (isset($item['duration']) ? ' (' . $item['duration'] . ' s)' : '') : (string) $item, $value));
    }
    return (string) $value;
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#tree'] = TRUE;
    if ($this->lookupRequests->getCurrentRequest()->isMethod('POST')) {
      $form_state->setCached();
    }
    if (!$form_state->has('primary')) {
      $query = $this->lookupRequests->getCurrentRequest()->query;
      $provider = $query->get('provider');
      $type = $query->get('type');
      $id = $query->get('id');
      if (!in_array($provider, ['spotify', 'discogs'], TRUE) || !in_array($type, ['artist', 'album', 'track'], TRUE) || !is_string($id) || strlen($id) > 255) {
        $form['message'] = ['#plain_text' => $this->t('Ógild leitarniðurstaða. Farðu aftur í leitina.')];
        return $form;
      }
      $primary = $this->musicSearch->getDetails($provider, $id, $type);
      if (!$primary) {
        $form['message'] = ['#plain_text' => $this->t('Ekki tókst að sækja upplýsingar. Athugaðu API-stillingar og reyndu aftur úr leitinni.')];
        return $form;
      }
      $other = $provider === 'spotify' ? 'discogs' : 'spotify';
      $search = trim(($primary['artist_name'] ?? '') . ' ' . $primary['title']);
      $matches = $this->musicSearch->search($search, $type, $other);
      if (!$matches && !empty($primary['artist_name'])) {
        $matches = $this->musicSearch->search($primary['title'], $type, $other);
      }
      $options = [];
      foreach ($matches as $match) {
        // Never assume that the first fuzzy search hit is the same release.
        $options[$match['id']] = $match['title'] . (!empty($match['subtitle']) ? ' — ' . $match['subtitle'] : '');
      }
      $form_state->set('primary', $primary)->set('other_provider', $other)->set('match_options', $options);
    }
    $primary = $form_state->get('primary');
    $type = $primary['type'];
    $other = $form_state->get('other_provider');
    $form['intro'] = ['#plain_text' => $this->t('Veldu hvaða gögn á að vista frá hvorri veitu. Upplýsingar eru ekki vistaðar fyrr en þú ýtir á Vista.')];
    $form['selected'] = ['#type' => 'item', '#title' => $this->t('Valin niðurstaða'), '#plain_text' => ucfirst($primary['provider']) . ': ' . $primary['title']];
    $other_ready = $other === 'spotify'
      ? ($this->config('spotify_lookup.settings')->get('client_id') && $this->config('spotify_lookup.settings')->get('client_secret'))
      : $this->config('discogs_lookup.settings')->get('token');
    if (!$other_ready) {
      $form['comparison_notice'] = ['#markup' => '<p><strong>' . $this->t('API-lykla vantar fyrir @provider. Þú getur vistað gögn frá upphaflegu veitunni, en samanburður verður ekki aðgengilegur fyrr en tengingin er stillt.', ['@provider' => ucfirst($other)]) . '</strong></p>'];
    }

    $form['other_id'] = [
      '#type' => 'select', '#title' => $this->t('Samsvarandi færsla hjá @provider', ['@provider' => ucfirst($other)]),
      '#options' => ['' => $this->t('— Nota aðeins upphaflegu veituna —')] + $form_state->get('match_options'),
      '#default_value' => $form_state->get('other_id') ?? '',
      '#description' => $this->t('Veldu samsvarandi færslu og ýttu síðan á Sækja samanburð. Athugaðu flytjanda, útgáfuár og útgáfu; lík nöfn þýða ekki alltaf sömu færslu.'),
    ];
    $form['load'] = [
      '#type' => 'submit', '#value' => $this->t('Sækja samanburð'),
      '#submit' => ['::loadComparison'], '#limit_validation_errors' => [['other_id']],
    ];
    $details = [$primary['provider'] => $primary];
    if ($secondary = $form_state->get('secondary')) {
      $details[$other] = $secondary;
    }
    $form_state->set('provider_details', $details);
    $form['comparison_help'] = [
      '#type' => 'item',
      '#plain_text' => $secondary
        ? $this->t('Samanburðurinn er tilbúinn. Veldu hvaða veitu á að nota fyrir hvern reit og ýttu svo á Vista. Strik merkir að upplýsingar vanti hjá veitunni.')
        : $this->t('Til að sjá gögn frá báðum veitum skaltu velja samsvarandi færslu hér fyrir ofan og ýta á Sækja samanburð. Þú getur líka vistað aðeins gögn frá upphaflegu veitunni.'),
    ];
    $form['comparison'] = [
      '#type' => 'table', '#header' => [$this->t('Reitur'), 'Spotify', 'Discogs', $this->t('Nota')],
      '#empty' => $this->t('Engar upplýsingar fundust.'),
    ];
    foreach ($this->fields($type) as $field => $label) {
      $options = [];
      $form['comparison'][$field]['label'] = ['#plain_text' => $label];
      foreach (['spotify', 'discogs'] as $provider) {
        $value = $details[$provider][$field] ?? NULL;
        $form['comparison'][$field][$provider] = ['#plain_text' => $this->preview($value) ?: '—'];
        if ($field === 'image' && is_string($value) && filter_var($value, FILTER_VALIDATE_URL) && parse_url($value, PHP_URL_SCHEME) === 'https') {
          $form['comparison'][$field][$provider] = [
            '#theme' => 'image',
            '#uri' => $value,
            '#alt' => $this->t('Mynd af @title frá @provider', ['@title' => $details[$provider]['title'], '@provider' => ucfirst($provider)]),
            '#attributes' => [
              'style' => 'max-width: 160px; max-height: 160px; width: auto; height: auto;',
              'loading' => 'lazy',
              'referrerpolicy' => 'no-referrer',
            ],
          ];
        }
        if ($this->hasValue($value)) {
          $options[$provider] = ucfirst($provider);
        }
      }
      if (!in_array($field, ['title', 'artist_name'], TRUE)) {
        $options['skip'] = $this->t('Ekki vista');
      }
      $default = isset($options[$primary['provider']]) ? $primary['provider'] : array_key_first($options);
      $form['comparison'][$field]['source'] = [
        '#type' => 'radios', '#title' => $label, '#title_display' => 'invisible',
        '#options' => $options, '#default_value' => $default,
        '#parents' => ['choices', $field], '#required' => in_array($field, ['title', 'artist_name'], TRUE),
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#name' => 'save_music', '#value' => $this->t('Vista')];
    return $form;
  }

  public function loadComparison(array &$form, FormStateInterface $form_state): void {
    $id = (string) $form_state->getValue('other_id');
    $form_state->set('secondary', NULL)->set('other_id', $id);
    if ($id !== '' && isset($form_state->get('match_options')[$id])) {
      $primary = $form_state->get('primary');
      $secondary = $this->musicSearch->getDetails($form_state->get('other_provider'), $id, $primary['type']);
      if ($secondary) {
        $form_state->set('secondary', $secondary);
      }
      else {
        $this->messenger()->addWarning($this->t('Ekki tókst að sækja samanburðinn. Þú getur samt notað upphaflegu niðurstöðuna.'));
      }
    }
    // Radio choices must be rebuilt for the newly selected comparison.
    $input = $form_state->getUserInput() ?? [];
    unset($input['choices']);
    $form_state->setUserInput($input)->setRebuild();
  }

  public function validateForm(array &$form, FormStateInterface $form_state) {
    if (($form_state->getTriggeringElement()['#name'] ?? '') !== 'save_music') {
      return;
    }
    if (!$form_state->get('primary')) {
      $form_state->setErrorByName('', $this->t('Veldu fyrst niðurstöðu úr leitinni.'));
      return;
    }
    if ((string) $form_state->getValue('other_id') !== (string) $form_state->get('other_id')) {
      $form_state->setErrorByName('other_id', $this->t('Ýttu á Sækja samanburð áður en þú vistar breytt val.'));
    }
    $details = $form_state->get('provider_details');
    foreach ($form_state->getValue('choices') ?? [] as $field => $provider) {
      if ($provider !== 'skip' && !isset($details[$provider][$field])) {
        $form_state->setErrorByName('choices][' . $field, $this->t('Valin veita hefur ekki gögn fyrir þennan reit.'));
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $primary = $form_state->get('primary');
    $details = $form_state->get('provider_details');
    $values = [];
    foreach ($this->fields($primary['type']) as $field => $label) {
      $provider = $form_state->getValue(['choices', $field]);
      if (isset($details[$provider]) && $this->hasValue($details[$provider][$field] ?? NULL)) {
        $values[$field] = $details[$provider][$field];
        if ($field === 'artist_name') {
          $values['artist_id'] = $details[$provider]['artist_id'] ?? NULL;
        }
      }
    }
    // Album references need the artist even when the comparison lacks it.
    if ($primary['type'] === 'album' && empty($values['artist_name'])) {
      $values['artist_name'] = $primary['artist_name'] ?? NULL;
      $values['artist_id'] = $primary['artist_id'] ?? NULL;
    }
    $ids = [];
    foreach ($details as $provider => $data) {
      $ids[$provider] = $data['id'];
    }
    try {
      $node = $this->importer->import($primary['type'], $values, $ids);
      $this->messenger()->addStatus($this->t('Vistaði @title.', ['@title' => $node->label()]));
      $form_state->setRedirect('entity.node.canonical', ['node' => $node->id()]);
    }
    catch (\Exception $e) {
      $this->getLogger('music_search')->error('Music import failed (@class).', ['@class' => get_class($e)]);
      $this->messenger()->addError($this->t('Ekki tókst að vista gögnin. Athugaðu reitatengingar og reyndu aftur.'));
      $form_state->setRebuild();
    }
  }

}
