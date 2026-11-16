<?php

namespace Drupal\flat_gallery;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\flat_gallery\Metadata\CmdiMetadataProvider;
use Drupal\file\FileInterface;
use Drupal\islandora_iiif\IiifInfo;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds normalized gallery items from Islandora nodes and media entities.
 *
 * @phpstan-type GalleryItem array{
 *   node_id: int,
 *   media_id: int,
 *   label: string|\Drupal\Core\StringTranslation\TranslatableMarkup,
 *   reference: string,
 *   identifier_raw: string,
 *   file_uri: string,
 *   mime_type: string,
 *   info_url: string,
 *   thumbnail_url: string,
 *   image_url: string,
 *   width: int,
 *   height: int,
 *   descriptions: list<string>
 * }
 */
final class GalleryManager {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly CmdiMetadataProvider $metadataProvider,
    private readonly LoggerInterface $logger,
    // Decorated by flat_iiif_auth to mint the per-user "<token>~<resource>"
    // identifier the Cantaloupe delegate requires. Optional so the gallery still
    // builds (falling back to the URL templates) when islandora_iiif is absent.
    private readonly ?IiifInfo $iiifInfo = NULL,
  ) {}

  /**
   * Returns the accessible image items belonging to a compound node.
   *
   * Only children the user may view contribute items: media and file access
   * apply the read policy to the files, but not the child item's own
   * visibility rules or publication status.
   *
   * @param \Drupal\node\NodeInterface $parent
   *   The compound (or single-image) node.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface|null $cacheability
   *   Receives the cacheability of the access checks and queries involved.
   *
   * @return list<GalleryItem>
   *   Gallery items.
   */
  public function getItems(NodeInterface $parent, ?RefinableCacheableDependencyInterface $cacheability = NULL): array {
    $items = $this->collectItems($parent, $cacheability);
    if (!$items) {
      return [];
    }

    $descriptions = $this->metadataProvider->getDescriptions($parent, $items);
    foreach ($items as &$item) {
      $keys = [
        $item['reference'],
        $item['identifier_raw'],
        'info:fedora/' . $item['reference'],
        str_replace('info:fedora/', '', $item['reference']),
      ];
      foreach ($keys as $key) {
        if (isset($descriptions[$key])) {
          $item['descriptions'] = $descriptions[$key];
          break;
        }
      }
    }
    return $items;
  }

  /**
   * Determines whether the current user can view any gallery image.
   *
   * This skips the metadata lookup performed by getItems() so it stays cheap
   * enough to drive the visibility of the gallery tab on every node page.
   * A child node is loaded only once one of its images passed media and file
   * access, to check that the child itself may be viewed.
   *
   * @param \Drupal\node\NodeInterface $parent
   *   The compound (or single-image) node.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface|null $cacheability
   *   Receives the cacheability of the access checks and queries involved.
   */
  public function hasAccessibleItems(NodeInterface $parent, ?RefinableCacheableDependencyInterface $cacheability = NULL): bool {
    $node_storage = $this->entityTypeManager->getStorage('node');
    $child_ids = $this->childIds($parent, $node_storage, $cacheability);
    $source = (string) $this->configFactory->get('flat_gallery.settings')->get('iiif_identifier_source');
    foreach (array_chunk($child_ids, 10) as $batch) {
      $media = $this->loadMedia($batch);
      foreach ($batch as $child_id) {
        $node_media = $media[$child_id] ?? [];
        usort($node_media, fn(MediaInterface $a, MediaInterface $b): int => $this->mediaUseRank($a) <=> $this->mediaUseRank($b));
        $child = NULL;
        foreach ($node_media as $media_entity) {
          if (!$this->allowed($media_entity, $cacheability) || !$this->isAllowedMediaUse($media_entity)) continue;
          $source_item = $this->getImageSourceItem($media_entity, $cacheability);
          if (!$source_item || !($file = $source_item->entity) instanceof FileInterface) continue;
          // A hidden or unpublished child must not reveal its images. The
          // parent is already in memory.
          $child ??= $this->viewableChild($child_id, $parent, $node_storage, $cacheability);
          if ($child === FALSE) break;
          $identifier = match ($source) {
            'media_id' => (string) $media_entity->id(),
            'media_uuid' => $media_entity->uuid(),
            'file_uri' => (string) $file->getFileUri(),
            'file_url' => method_exists($file, 'createFileUrl')
              ? $file->createFileUrl(FALSE) : $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()),
            'media_field' => $this->getFieldValue($media_entity, (string) $this->configFactory->get('flat_gallery.settings')->get('iiif_identifier_media_field')),
            default => NULL,
          };
          if ($identifier !== NULL) {
            if ($identifier !== '') return TRUE;
            continue;
          }
          // Node UUID/PID identifiers are read from the child itself.
          if ($this->buildItem($child, $media_entity, $cacheability)) return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Loads a gallery child, or FALSE when it is missing or the user may not view it.
   */
  private function viewableChild(int|string $child_id, NodeInterface $parent, $node_storage, ?RefinableCacheableDependencyInterface $cacheability): NodeInterface|false {
    $child = (string) $child_id === (string) $parent->id() ? $parent : $node_storage->load($child_id);
    return $child instanceof NodeInterface && $this->allowed($child, $cacheability) ? $child : FALSE;
  }

  /**
   * Checks view access, collecting the decision's cacheability.
   *
   * For nodes this applies flat_permissions' read policy, visibility and
   * published-status rules, which the entity query's accessCheck() does not
   * (that only applies node grants).
   */
  private function allowed(EntityInterface $entity, ?RefinableCacheableDependencyInterface $cacheability): bool {
    $result = $entity->access('view', NULL, TRUE);
    if ($result instanceof AccessResultInterface) {
      $cacheability?->addCacheableDependency($result);
      return $result->isAllowed();
    }
    return (bool) $result;
  }

  /** @return int[] */
  private function childIds(NodeInterface $parent, $node_storage, ?RefinableCacheableDependencyInterface $cacheability = NULL): array {
    // The children and their media are found by entity queries: any new,
    // moved or re-published child or media can change the gallery.
    $cacheability?->addCacheTags(['node_list', 'media_list']);
    $config = $this->configFactory->get('flat_gallery.settings');
    $child_field = (string) $config->get('child_relation_field');
    $limit = max(1, (int) $config->get('max_items'));
    try {
      $query = $node_storage->getQuery()->accessCheck(TRUE)->condition('status', 1)->sort('title')->range(0, $limit);
      if ($child_field !== '') $query->condition($child_field, $parent->id());
      $ids = array_values($query->execute());
      return $ids ?: [(int) $parent->id()];
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not find gallery child nodes: @message', ['@message' => $e->getMessage()]);
      return [];
    }
  }

  /**
   * Builds the accessible, viewer-neutral items without descriptions.
   *
   * @param \Drupal\node\NodeInterface $parent
   *   The compound (or single-image) node to collect images for.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface|null $cacheability
   *   Receives the cacheability of the access checks and queries involved.
   *
   * @return list<GalleryItem>
   *   Gallery items.
   */
  private function collectItems(NodeInterface $parent, ?RefinableCacheableDependencyInterface $cacheability = NULL): array {
    $node_storage = $this->entityTypeManager->getStorage('node');
    $child_ids = $this->childIds($parent, $node_storage, $cacheability);

    $items = [];
    foreach (array_chunk($child_ids, max(1, count($child_ids))) as $batch) {
      $children = $node_storage->loadMultiple($batch);
      $media = $this->loadMedia($batch);
      foreach ($children as $child) {
        $node_media = $media[$child->id()] ?? [];
        // Skip children the user may not view (hidden by their policy, or
        // unpublished) before any of their titles or images are used. Only
        // children with media are checked.
        if (!$node_media || !$child instanceof NodeInterface || !$this->allowed($child, $cacheability)) {
          continue;
        }
        usort($node_media, fn(MediaInterface $a, MediaInterface $b): int => $this->mediaUseRank($a) <=> $this->mediaUseRank($b));
        foreach ($node_media as $media_entity) {
          if (!$this->allowed($media_entity, $cacheability) || !$this->isAllowedMediaUse($media_entity)) {
            continue;
          }
          $item = $this->buildItem($child, $media_entity, $cacheability);
          if ($item) {
            // Prefer a dedicated Islandora thumbnail derivative; the browser
            // fetches its access-controlled file URL directly, falling back to
            // the Cantaloupe-generated thumbnail from buildItem() otherwise.
            $thumbnail_url = $this->findThumbnailUrl($node_media, $cacheability);
            if ($thumbnail_url !== '') {
              $item['thumbnail_url'] = $thumbnail_url;
            }
            $items[] = $item;
            break;
          }
        }
      }

    }
    return $items;
  }

  /**
   * Groups media entities by their owning Islandora node.
   *
   * @param int[] $node_ids
   *   Node IDs to load media for.
   *
   * @return array<int|string, list<\Drupal\media\MediaInterface>>
   *   Media grouped by owner node ID.
   */
  private function loadMedia(array $node_ids): array {
    $field = (string) $this->configFactory->get('flat_gallery.settings')->get('media_of_field');
    try {
      $storage = $this->entityTypeManager->getStorage('media');
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('status', 1)
        ->condition($field, $node_ids, 'IN')
        ->sort('name')
        ->execute();
      $grouped = [];
      foreach ($storage->loadMultiple($ids) as $media) {
        if ($media instanceof MediaInterface && $media->hasField($field) && !$media->get($field)->isEmpty()) {
          $grouped[$media->get($field)->target_id][] = $media;
        }
      }
      return $grouped;
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not find gallery media: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Checks an optional Islandora media-use allowlist.
   */
  private function isAllowedMediaUse(MediaInterface $media): bool {
    return $this->mediaUseRank($media) < PHP_INT_MAX;
  }

  /**
   * Ranks media by the configured use-label order.
   */
  private function mediaUseRank(MediaInterface $media): int {
    $config = $this->configFactory->get('flat_gallery.settings');
    $field = (string) $config->get('media_use_field');
    $allowed = preg_split('/\R/', (string) $config->get('allowed_media_uses'), -1, PREG_SPLIT_NO_EMPTY);
    $allowed = array_map(static fn(string $value): string => strtolower(trim($value)), $allowed ?: []);
    if (!$allowed || !$media->hasField($field) || $media->get($field)->isEmpty()) {
      return 0;
    }
    foreach ($media->get($field)->referencedEntities() as $term) {
      $rank = array_search(strtolower(trim($term->label())), $allowed, TRUE);
      if ($rank !== FALSE) {
        return $rank;
      }
    }
    return PHP_INT_MAX;
  }

  /**
   * Converts an image media entity to the viewer-neutral item structure.
   *
   * @return GalleryItem|null
   *   The gallery item, or NULL when no image source is available.
   */
  private function buildItem(NodeInterface $node, MediaInterface $media, ?RefinableCacheableDependencyInterface $cacheability = NULL): ?array {
    $source_item = $this->getImageSourceItem($media, $cacheability);
    if (!$source_item) {
      return NULL;
    }
    $file = $source_item->entity;
    if (!($file instanceof FileInterface)) {
      return NULL;
    }

    $file_uri = (string) $file->getFileUri();
    $file_url = method_exists($file, 'createFileUrl')
      ? $file->createFileUrl(FALSE)
      : $this->fileUrlGenerator->generateAbsoluteString($file_uri);
    $identifier = $this->getIiifIdentifier($node, $media, $file_uri, $file_url);
    if ($identifier === '') {
      return NULL;
    }

    $config = $this->configFactory->get('flat_gallery.settings');
    $tokens = [
      '{identifier}' => urlencode($identifier),
      '{identifier_raw}' => $identifier,
      '{nid}' => (string) $node->id(),
      '{mid}' => (string) $media->id(),
      '{node_uuid}' => $node->uuid(),
      '{media_uuid}' => $media->uuid(),
      '{file_uri}' => $file_uri,
      '{file_uri_encoded}' => urlencode($file_uri),
      '{file_url}' => $file_url,
      '{file_url_encoded}' => urlencode($file_url),
    ];
    // Prefer the authorized Cantaloupe base ("<token>~<resource>") so the
    // delegate's pre_authorize accepts the request — exactly as the standalone
    // OpenSeadragon viewer does. Fall back to the static URL templates only when
    // no Cantaloupe-backed identifier can be minted (e.g. non-Fedora files, or
    // islandora_iiif not installed).
    $iiif_base = $this->buildCantaloupeBaseUrl($file);
    if ($iiif_base !== NULL) {
      $full_size = (string) $config->get('iiif_api_version') === '3' ? 'max' : 'full';
      $info_url = $iiif_base . '/info.json';
      $thumbnail_url = $iiif_base . '/full/!400,400/0/default.jpg';
      $image_url = $iiif_base . '/full/' . $full_size . '/0/default.jpg';
    }
    else {
      $info_url = strtr((string) $config->get('iiif_info_url_template'), $tokens);
      $thumbnail_url = strtr((string) $config->get('iiif_image_url_template'), $tokens);
      $image_url = strtr((string) $config->get('iiif_full_url_template'), $tokens);
    }
    $reference = $this->getFieldValue($node, (string) $config->get('node_pid_field')) ?: $identifier;

    return [
      'node_id' => (int) $node->id(),
      'media_id' => (int) $media->id(),
      'label' => $node->label() ?: $media->label(),
      'reference' => $reference,
      'identifier_raw' => $identifier,
      'file_uri' => $file_uri,
      'mime_type' => (string) $file->getMimeType(),
      'info_url' => $info_url,
      'thumbnail_url' => $thumbnail_url,
      'image_url' => $image_url,
      'width' => max(1, (int) ($source_item->width ?? 1000)),
      'height' => max(1, (int) ($source_item->height ?? 1000)),
      'descriptions' => [],
    ];
  }

  /**
   * Returns the accessible image source field item of a media entity.
   *
   * Validates the configured source field, file-access, and that the file is
   * an image, returning the field item (which also carries width/height).
   */
  private function getImageSourceItem(MediaInterface $media, ?RefinableCacheableDependencyInterface $cacheability = NULL): ?object {
    $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$source_field || !$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
      return NULL;
    }
    $source_item = $media->get($source_field)->first();
    $file = $source_item?->entity;
    if (!$file instanceof EntityInterface || !$this->allowed($file, $cacheability) || !str_starts_with((string) $file->getMimeType(), 'image/')) {
      return NULL;
    }
    return $source_item;
  }

  /**
   * Finds the URL of an Islandora "Thumbnail Image" derivative for a node.
   *
   * Returns the absolute file URL of the first accessible media whose media-use
   * term matches the configured thumbnail label, or an empty string. The URL is
   * served by Drupal's access-controlled file path, so the browser only loads
   * it when the viewer is allowed to.
   *
   * @param list<\Drupal\media\MediaInterface> $node_media
   *   Media entities belonging to one node.
   */
  private function findThumbnailUrl(array $node_media, ?RefinableCacheableDependencyInterface $cacheability = NULL): string {
    $config = $this->configFactory->get('flat_gallery.settings');
    $label = strtolower(trim((string) $config->get('thumbnail_media_use')));
    $field = (string) $config->get('media_use_field');
    if ($label === '' || $field === '') {
      return '';
    }
    foreach ($node_media as $media) {
      if (!$media->hasField($field) || $media->get($field)->isEmpty() || !$this->allowed($media, $cacheability)) {
        continue;
      }
      foreach ($media->get($field)->referencedEntities() as $term) {
        if (strtolower(trim($term->label())) !== $label) {
          continue;
        }
        $file = $this->getImageSourceItem($media, $cacheability)?->entity;
        if ($file instanceof FileInterface) {
          return method_exists($file, 'createFileUrl')
            ? $file->createFileUrl(FALSE)
            : $this->fileUrlGenerator->generateAbsoluteString((string) $file->getFileUri());
        }
      }
    }
    return '';
  }

  /**
   * Builds the authorized Cantaloupe IIIF base URL for a file.
   *
   * Mirrors the standalone viewer: flat_iiif_auth's decorated IiifInfo mints a
   * short-lived, per-user "<token>~<resource>" identifier that the Cantaloupe
   * delegate verifies. Returns NULL when no such identifier applies, so callers
   * can fall back to the configured URL templates.
   */
  private function buildCantaloupeBaseUrl(FileInterface $file): ?string {
    if (!$this->iiifInfo || !method_exists($this->iiifInfo, 'buildCantaloupeIdentifier')) {
      return NULL;
    }
    $identifier = $this->iiifInfo->buildCantaloupeIdentifier($file);
    if (!$identifier) {
      return NULL;
    }
    $iiif_server = (string) $this->configFactory->get('islandora_iiif.settings')->get('iiif_server');
    if ($iiif_server === '') {
      return NULL;
    }
    return rtrim($iiif_server, '/') . '/' . urlencode($identifier);
  }

  /**
   * Resolves the identifier Cantaloupe uses for an image.
   */
  private function getIiifIdentifier(NodeInterface $node, MediaInterface $media, string $file_uri, string $file_url): string {
    $config = $this->configFactory->get('flat_gallery.settings');
    return match ($config->get('iiif_identifier_source')) {
      'media_id' => (string) $media->id(),
      'media_uuid' => $media->uuid(),
      'node_uuid' => $node->uuid(),
      'file_uri' => $file_uri,
      'file_url' => $file_url,
      'media_field' => $this->getFieldValue($media, (string) $config->get('iiif_identifier_media_field')),
      default => $this->getFieldValue($node, (string) $config->get('node_pid_field')),
    };
  }

  /**
   * Reads the first scalar value from a configurable entity field.
   */
  private function getFieldValue(ContentEntityInterface $entity, string $field): string {
    if ($field === '' || !$entity->hasField($field) || $entity->get($field)->isEmpty()) {
      return '';
    }
    $item = $entity->get($field)->first();
    return trim((string) ($item->value ?? $item->target_id ?? ''));
  }

}
