<?php

namespace Drupal\music_search;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\node\NodeInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Saves the values the user picked as Artist, Album and Song nodes.
 *
 * This is the only class in the module that creates content. Field names come
 * from the music_search.settings config, so it also works on other sites.
 */
class MusicImporter {

  /**
   * Folder for the downloaded images.
   */
  const IMAGE_FOLDER = 'public://music_search';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected FileSystemInterface $fileSystem,
    protected ClientInterface $httpClient,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Creates a node from the picked values, or updates it if it exists.
   *
   * @param string $type
   *   'artist', 'album' or 'track'.
   * @param array $values
   *   The chosen values, with the details keys from MusicLookupInterface.
   *   Empty values are skipped, so they never erase what is already saved.
   * @param array $ids
   *   ['spotify' => '...', 'discogs' => '...']. Either may be NULL.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  public function import(string $type, array $values, array $ids): NodeInterface {
    if (!$this->mapping($type, 'bundle')) {
      throw new \InvalidArgumentException("There is no content type mapped for '$type'.");
    }
    $title = trim($values['title'] ?? '');

    $artist = NULL;
    if ($type == 'album' && !empty($values['artist_name'])) {
      $artist = $this->getArtist($values['artist_name'], $values['artist_id'] ?? NULL);
    }

    $node = $this->findById($type, $ids);
    if (!$node && $title !== '') {
      $node = $this->findByTitle($type, $title, $ids, $artist);
    }
    if (!$node) {
      if ($title === '') {
        throw new \InvalidArgumentException('A title is needed to create new content.');
      }
      $node = $this->newNode($type, $title);
    }

    $this->setField($node, $type, 'title', mb_substr($title, 0, 255));
    $this->setField($node, $type, 'year', $values['year'] ?? NULL);
    $this->setDuration($node, $type, $values['duration'] ?? NULL);
    $this->setField($node, $type, 'description', $this->formattedText($values['description'] ?? NULL));
    $this->setField($node, $type, 'spotify_id', $ids['spotify'] ?? NULL);
    $this->setField($node, $type, 'discogs_id', $ids['discogs'] ?? NULL);

    $website = $values['website'] ?? '';
    if (UrlHelper::isValid($website, TRUE)) {
      $this->setField($node, $type, 'website', ['uri' => $website]);
    }

    // The checks with fieldName() avoid creating terms, images and other
    // nodes that there is no field for.
    if ($this->fieldName($node, $type, 'genres')) {
      $this->setField($node, $type, 'genres', $this->getGenres($values['genres'] ?? []));
    }
    if ($this->fieldName($node, $type, 'image') && !empty($values['image'])) {
      $this->setField($node, $type, 'image', $this->getImage($values['image'], $node->label()));
    }
    if ($this->fieldName($node, $type, 'members')) {
      $members = [];
      foreach (array_unique(array_filter($values['members'] ?? [])) as $name) {
        $members[] = $this->getArtist($name)->id();
      }
      $this->setField($node, $type, 'members', $members);
    }
    if ($this->fieldName($node, $type, 'label') && !empty($values['label'])) {
      $this->setField($node, $type, 'label', $this->getPublisher($node, $type, $values['label']));
    }
    if ($this->fieldName($node, $type, 'tracks')) {
      $this->setField($node, $type, 'tracks', $this->getSongs($node, $type, $values['tracks'] ?? []));
    }
    if ($artist) {
      $this->setField($node, $type, 'artist', $artist->id());
    }

    $this->publish($node);
    $node->save();
    return $node;
  }

  /**
   * Reads one value from the field mapping config.
   */
  protected function mapping(string $type, string $key): ?string {
    return $this->configFactory->get('music_search.settings')->get("mapping.$type.$key") ?: NULL;
  }

  /**
   * Gets the mapped field name, or NULL if the node doesn't have the field.
   */
  protected function fieldName(NodeInterface $node, string $type, string $key): ?string {
    $field = $this->mapping($type, $key);
    return $field && $node->hasField($field) ? $field : NULL;
  }

  /**
   * Puts a value in the mapped field. Does nothing if the value is empty.
   */
  protected function setField(NodeInterface $node, string $type, string $key, mixed $value): void {
    $field = $this->fieldName($node, $type, $key);
    if ($field && !empty($value)) {
      $node->set($field, $value);
    }
  }

  /**
   * Starts a new node. It is not saved yet.
   */
  protected function newNode(string $type, string $title): NodeInterface {
    return $this->entityTypeManager->getStorage('node')->create([
      'type' => $this->mapping($type, 'bundle'),
      'title' => mb_substr($title, 0, 255),
      'status' => 0,
    ]);
  }

  /**
   * Publishes the node if "publish_imported" is on in the settings.
   */
  protected function publish(NodeInterface $node): void {
    if (!$this->configFactory->get('music_search.settings')->get('publish_imported')) {
      return;
    }
    $node->setPublished();
    // With Content Moderation the state decides if the node is published.
    if ($node->hasField('moderation_state') && $node->get('moderation_state')->value) {
      $node->set('moderation_state', 'published');
    }
  }

  /**
   * Finds a node by its Spotify ID, or else by its Discogs ID.
   */
  protected function findById(string $type, array $ids): ?NodeInterface {
    foreach (['spotify', 'discogs'] as $provider) {
      $field = $this->mapping($type, $provider . '_id');
      if ($field && !empty($ids[$provider])) {
        $nodes = $this->findNodes($this->mapping($type, 'bundle'), $field, $ids[$provider]);
        if ($nodes) {
          return reset($nodes);
        }
      }
    }
    return NULL;
  }

  /**
   * Finds content that was made by hand and has no external ID yet.
   *
   * An album must also have the same artist. Songs are skipped here, because
   * two different songs often have the same name.
   */
  protected function findByTitle(string $type, string $title, array $ids, ?NodeInterface $artist = NULL): ?NodeInterface {
    if ($type == 'track' || ($type == 'album' && !$artist)) {
      return NULL;
    }
    foreach ($this->findNodes($this->mapping($type, 'bundle'), 'title', $title) as $node) {
      if ($this->hasOtherId($node, $type, $ids)) {
        continue;
      }
      if ($type == 'album') {
        $field = $this->fieldName($node, $type, 'artist');
        if (!$field || $node->get($field)->target_id != $artist->id()) {
          continue;
        }
      }
      return $node;
    }
    return NULL;
  }

  /**
   * Checks if the node already belongs to a different Spotify or Discogs item.
   */
  protected function hasOtherId(NodeInterface $node, string $type, array $ids): bool {
    foreach (array_filter($ids) as $provider => $id) {
      $field = $this->fieldName($node, $type, $provider . '_id');
      if ($field && !$node->get($field)->isEmpty() && $node->get($field)->value != $id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Loads the nodes of one content type where a field has a certain value.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The nodes, oldest first.
   */
  protected function findNodes(string $bundle, string $field, string $value): array {
    $storage = $this->entityTypeManager->getStorage('node');
    // No access check: an unpublished node also counts as a duplicate.
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundle)
      ->condition($field, $value)
      ->sort('nid')
      ->execute();
    return $storage->loadMultiple($ids);
  }

  /**
   * Works out which provider an ID is from and returns it as an $ids array.
   *
   * Discogs IDs are digits, optionally followed by a colon and track position.
   * Spotify IDs are 22 letters and digits.
   */
  protected function idsFrom(?string $id): array {
    if (!$id) {
      return [];
    }
    return preg_match('/^[1-9][0-9]*(?::.+)?$/D', $id) ? ['discogs' => $id] : ['spotify' => $id];
  }

  /**
   * Adds external IDs to a node that doesn't have them.
   *
   * @return bool
   *   TRUE if something was added, so the node has to be saved.
   */
  protected function addMissingIds(NodeInterface $node, string $type, array $ids): bool {
    $changed = FALSE;
    foreach ($ids as $provider => $id) {
      $field = $this->fieldName($node, $type, $provider . '_id');
      if ($field && $node->get($field)->isEmpty()) {
        $node->set($field, $id);
        $changed = TRUE;
      }
    }
    return $changed;
  }

  /**
   * Finds an artist, or creates one with only a name and an ID.
   */
  protected function getArtist(string $name, ?string $id = NULL): NodeInterface {
    $ids = $this->idsFrom($id);
    $artist = $this->findById('artist', $ids) ?? $this->findByTitle('artist', $name, $ids);
    $is_new = !$artist;
    if ($is_new) {
      $artist = $this->newNode('artist', $name);
      $this->publish($artist);
    }
    if ($this->addMissingIds($artist, 'artist', $ids) || $is_new) {
      $artist->save();
    }
    return $artist;
  }

  /**
   * Finds or creates the publisher and returns its node ID.
   *
   * The content type is read from the settings of the reference field.
   */
  protected function getPublisher(NodeInterface $node, string $type, string $name): ?int {
    $field = $node->getFieldDefinition($this->fieldName($node, $type, 'label'));
    $bundles = $field->getSetting('handler_settings')['target_bundles'] ?? [];
    $bundle = reset($bundles);
    if (!$bundle) {
      return NULL;
    }
    $found = $this->findNodes($bundle, 'title', $name);
    $publisher = reset($found);
    if (!$publisher) {
      $publisher = $this->entityTypeManager->getStorage('node')->create([
        'type' => $bundle,
        'title' => mb_substr($name, 0, 255),
        'status' => 0,
      ]);
      $this->publish($publisher);
      $publisher->save();
    }
    return (int) $publisher->id();
  }

  /**
   * Finds or creates a song for every track on an album.
   *
   * @return array
   *   The node IDs, in the same order as on the album.
   */
  protected function getSongs(NodeInterface $album, string $type, array $tracks): array {
    // Songs that are already on the album can be matched by title, because
    // Discogs tracks have no ID of their own.
    $on_album = [];
    foreach ($album->get($this->fieldName($album, $type, 'tracks'))->referencedEntities() as $song) {
      $on_album[$song->id()] = $song;
    }

    $song_ids = [];
    foreach ($tracks as $track) {
      $title = trim($track['title'] ?? '');
      if ($title === '') {
        continue;
      }
      $ids = $this->idsFrom($track['id'] ?? NULL);
      $song = $this->findById('track', $ids);
      if (!$song) {
        foreach ($on_album as $nid => $candidate) {
          if (!in_array($nid, $song_ids) && mb_strtolower($candidate->label()) === mb_strtolower($title)) {
            $song = $candidate;
            break;
          }
        }
      }

      $is_new = !$song;
      if ($is_new) {
        $song = $this->newNode('track', $title);
        $this->setDuration($song, 'track', $track['duration'] ?? NULL);
        $this->publish($song);
      }
      if ($this->addMissingIds($song, 'track', $ids) || $is_new) {
        $song->save();
      }
      $song_ids[] = $song->id();
    }
    return $song_ids;
  }

  /**
   * Finds or creates the genre terms and returns their IDs.
   */
  protected function getGenres(array $names): array {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $term_ids = [];
    foreach ($names as $name) {
      $name = trim($name);
      if ($name === '') {
        continue;
      }
      $found = $storage->loadByProperties(['vid' => 'music_genre', 'name' => $name]);
      $term = reset($found);
      if (!$term) {
        $term = $storage->create(['vid' => 'music_genre', 'name' => $name]);
        $term->save();
      }
      $term_ids[$term->id()] = $term->id();
    }
    return array_values($term_ids);
  }

  /**
   * Downloads an image into the media library and returns the media ID.
   *
   * The file is named after its URL, so importing the same image again uses
   * the one that is already there.
   */
  protected function getImage(string $url, string $name): ?int {
    $files = $this->entityTypeManager->getStorage('file');
    $media = $this->entityTypeManager->getStorage('media');
    $path = self::IMAGE_FOLDER . '/' . md5($url);

    $file_ids = $files->getQuery()
      ->accessCheck(FALSE)
      ->condition('uri', $path . '.', 'STARTS_WITH')
      ->execute();
    if ($file_ids) {
      $found = $media->loadByProperties([
        'bundle' => 'image',
        'field_media_image.target_id' => reset($file_ids),
      ]);
      if ($found) {
        return (int) reset($found)->id();
      }
    }

    try {
      $data = (string) $this->httpClient->request('GET', $url, ['timeout' => 15])->getBody();
      $info = @getimagesizefromstring($data);
      $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
      ];
      $extension = $extensions[$info['mime'] ?? ''] ?? NULL;
      if (!$extension) {
        $this->logger()->warning('@url is not an image that can be used.', ['@url' => $url]);
        return NULL;
      }
      $folder = self::IMAGE_FOLDER;
      $this->fileSystem->prepareDirectory($folder, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $uri = $this->fileSystem->saveData($data, $path . '.' . $extension, FileExists::Replace);
    }
    catch (GuzzleException | FileException $e) {
      // The rest of the import still works without the image.
      $this->logger()->error('Could not save the image @url: @message', [
        '@url' => $url,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }

    $file = $file_ids ? $files->load(reset($file_ids)) : $files->create(['uri' => $uri]);
    $file->setPermanent();
    $file->save();

    $image = $media->create([
      'bundle' => 'image',
      'name' => $name,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => $name],
    ]);
    $image->save();
    return (int) $image->id();
  }

  /**
   * Saves a length given in seconds.
   *
   * A duration field needs a value like PT4M44S. Other fields, for example a
   * number field on another site, get the seconds as they are.
   */
  protected function setDuration(NodeInterface $node, string $type, mixed $seconds): void {
    $seconds = (int) $seconds;
    $field = $this->fieldName($node, $type, 'duration');
    if (!$field || $seconds <= 0) {
      return;
    }
    if ($node->getFieldDefinition($field)->getType() == 'duration') {
      $duration = sprintf('PT%dM%dS', intdiv($seconds, 60), $seconds % 60);
      $node->set($field, ['duration' => $duration]);
    }
    else {
      $node->set($field, $seconds);
    }
  }

  /**
   * Makes plain text ready for a formatted text field.
   */
  protected function formattedText(?string $text): ?array {
    $text = trim((string) $text);
    if ($text === '') {
      return NULL;
    }
    return ['value' => nl2br(Html::escape($text)), 'format' => 'basic_html'];
  }

  /**
   * The logger channel for this module.
   */
  protected function logger() {
    return $this->loggerFactory->get('music_search');
  }

}
