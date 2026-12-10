<?php

namespace Drupal\music_search\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\music_search\MusicSearchService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Gives the search field its suggestions while the user types.
 */
class AutocompleteController extends ControllerBase {

  public function __construct(protected MusicSearchService $musicSearch) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('music_search.service'));
  }

  /**
   * Returns Spotify results for what the user typed, as JSON.
   *
   * Drupal's autocomplete puts "value" into the field when a suggestion is
   * picked and shows "label" in the list.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, with the typed text in ?q=.
   * @param string $type
   *   'artist', 'album' or 'track' (checked by the route).
   */
  public function handle(Request $request, string $type) {
    $query = trim((string) $request->query->get('q'));
    $suggestions = [];

    // Two letters is too little to search for.
    if (mb_strlen($query) >= 2) {
      foreach ($this->musicSearch->search($query, $type, 'spotify') as $result) {
        $label = $result['title'];
        if (!empty($result['subtitle'])) {
          $label .= ' - ' . $result['subtitle'];
        }
        $suggestions[] = [
          'value' => $result['provider'] . ':' . $result['id'],
          'label' => $label,
        ];
      }
    }

    return new JsonResponse($suggestions);
  }

}
