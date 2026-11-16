<?php

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\file\FileInterface;
use Drupal\flat_gallery\GalleryManager;
use Drupal\flat_gallery\Metadata\CmdiMetadataProvider;
use Drupal\media\MediaInterface;
use Drupal\media\MediaSourceInterface;
use Drupal\node\NodeInterface;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Gallery children must pass node view access (Low, #21).
 *
 * The child entity query's accessCheck() only applies node grants, and media
 * and file access only apply the read policy to files. A child hidden by its
 * own visibility rule (or unpublished) must not show its title and image in
 * the parent's gallery or IIIF manifest.
 */
final class GalleryChildAccessTest extends TestCase {

  private const PARENT = 100;

  /** @var array<int, bool> Child node view access by node ID. */
  private array $nodeAccess = [];
  /** @var int[] Node IDs passed to load(). */
  private array $loaded = [];

  protected function setUp(): void {
    $container = new ContainerBuilder();
    $contexts = $this->createMock(CacheContextsManager::class);
    $contexts->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $contexts);
    \Drupal::setContainer($container);
  }

  protected function tearDown(): void {
    \Drupal::unsetContainer();
  }

  private function child(int $nid): NodeInterface {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn($nid);
    $node->method('label')->willReturn("Child $nid");
    $node->method('uuid')->willReturn("uuid-$nid");
    $node->method('hasField')->willReturn(FALSE);
    $node->method('access')->willReturnCallback(fn() => $this->nodeAccess[$nid]
      ? AccessResult::allowed()->addCacheTags(["node:$nid"])->addCacheContexts(['user'])
      : AccessResult::forbidden()->addCacheTags(["node:$nid", 'node:' . self::PARENT])->addCacheContexts(['user']));
    return $node;
  }

  private function media(int $mid, int $owner): MediaInterface {
    $file = $this->createMock(FileInterface::class);
    $file->method('access')->willReturn(AccessResult::allowed()->addCacheTags(["file:$mid"]));
    $file->method('getMimeType')->willReturn('image/jpeg');
    $file->method('getFileUri')->willReturn("public://image-$mid.jpg");
    $file->method('createFileUrl')->willReturn("/files/image-$mid.jpg");
    $item = $this->createMock(FieldItemInterface::class);
    $item->method('__get')->willReturnCallback(static fn($key) => $key === 'entity' ? $file : 1000);
    $image = $this->createMock(FieldItemListInterface::class);
    $image->method('first')->willReturn($item);
    $image->method('isEmpty')->willReturn(FALSE);
    $of = $this->createMock(FieldItemListInterface::class);
    $of->method('isEmpty')->willReturn(FALSE);
    $of->method('__get')->willReturn($owner);
    $source = $this->createMock(MediaSourceInterface::class);
    $source->method('getConfiguration')->willReturn(['source_field' => 'field_media_image']);
    $media = $this->createMock(MediaInterface::class);
    $media->method('id')->willReturn($mid);
    $media->method('uuid')->willReturn("media-$mid");
    $media->method('label')->willReturn("Image $mid");
    $media->method('access')->willReturn(AccessResult::allowed()->addCacheTags(["media:$mid"]));
    $media->method('hasField')->willReturnCallback(static fn($field) => in_array($field, ['field_media_of', 'field_media_image'], TRUE));
    $media->method('get')->willReturnCallback(static fn($field) => $field === 'field_media_of' ? $of : $image);
    $media->method('getSource')->willReturn($source);
    return $media;
  }

  /**
   * A gallery manager over the given children, each with one image.
   *
   * @param int[] $children
   *   Child node IDs, in gallery order.
   */
  private function manager(array $children): GalleryManager {
    $data = [
      'child_relation_field' => 'field_member_of', 'max_items' => 250, 'media_of_field' => 'field_media_of',
      'iiif_identifier_source' => 'file_url', 'metadata_source' => 'none',
      'iiif_info_url_template' => '{identifier}/info.json', 'iiif_image_url_template' => '{identifier}/thumb.jpg',
      'iiif_full_url_template' => '{identifier}/full.jpg',
    ];
    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('get')->willReturnCallback(static fn($key) => $data[$key] ?? NULL);
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->method('get')->willReturn($settings);

    $nodes = array_combine($children, array_map(fn($nid) => $this->child($nid), $children));
    $media = [];
    foreach ($children as $nid) {
      $media[$nid + 1000] = $this->media($nid + 1000, $nid);
    }
    $nodeQuery = $this->createMock(QueryInterface::class);
    foreach (['accessCheck', 'condition', 'sort', 'range'] as $method) {
      $nodeQuery->method($method)->willReturnSelf();
    }
    $nodeQuery->method('execute')->willReturn($children);
    $nodeStorage = $this->createMock(EntityStorageInterface::class);
    $nodeStorage->method('getQuery')->willReturn($nodeQuery);
    $nodeStorage->method('load')->willReturnCallback(function ($nid) use ($nodes) {
      $this->loaded[] = (int) $nid;
      return $nodes[$nid] ?? NULL;
    });
    $nodeStorage->method('loadMultiple')->willReturnCallback(fn(array $ids) => array_intersect_key($nodes, array_flip($ids)));

    $mediaQuery = $this->createMock(QueryInterface::class);
    $owners = [];
    foreach (['accessCheck', 'sort'] as $method) {
      $mediaQuery->method($method)->willReturnSelf();
    }
    $mediaQuery->method('condition')->willReturnCallback(static function ($field, $value) use ($mediaQuery, &$owners) {
      if ($field === 'field_media_of') {
        $owners = $value;
      }
      return $mediaQuery;
    });
    $mediaQuery->method('execute')->willReturnCallback(static function () use (&$owners) {
      return array_map(static fn($nid) => $nid + 1000, $owners);
    });
    $mediaStorage = $this->createMock(EntityStorageInterface::class);
    $mediaStorage->method('getQuery')->willReturn($mediaQuery);
    $mediaStorage->method('loadMultiple')->willReturnCallback(fn(array $ids) => array_intersect_key($media, array_flip($ids)));

    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->willReturnMap([['node', $nodeStorage], ['media', $mediaStorage]]);
    $http = $this->createMock(ClientInterface::class);
    $http->expects(self::never())->method('request');
    return new GalleryManager($entities, $config, $this->createMock(FileUrlGeneratorInterface::class),
      new CmdiMetadataProvider($http, $config, $entities, new NullLogger()), new NullLogger());
  }

  private function parent(): NodeInterface {
    $parent = $this->createMock(NodeInterface::class);
    $parent->method('id')->willReturn(self::PARENT);
    return $parent;
  }

  public function testHiddenChildrenContributeNoItems(): void {
    $this->nodeAccess = [1 => FALSE, 2 => TRUE, 3 => FALSE];
    $cacheability = new CacheableMetadata();
    $items = $this->manager([1, 2, 3])->getItems($this->parent(), $cacheability);

    self::assertSame([2], array_column($items, 'node_id'));
    self::assertSame(['Child 2'], array_column($items, 'label'));
    self::assertStringNotContainsString('image-1001', json_encode($items));

    // Making a hidden child visible (or adding children) invalidates the result.
    foreach (['node:1', 'node:2', 'node:3', 'node:' . self::PARENT, 'media:1002', 'file:1002', 'node_list', 'media_list'] as $tag) {
      self::assertContains($tag, $cacheability->getCacheTags());
    }
    self::assertContains('user', $cacheability->getCacheContexts());
  }

  public function testGalleryTabIgnoresImagesOfHiddenChildren(): void {
    $this->nodeAccess = [1 => FALSE, 3 => FALSE];
    $cacheability = new CacheableMetadata();
    self::assertFalse($this->manager([1, 3])->hasAccessibleItems($this->parent(), $cacheability));
    self::assertContains('node:3', $cacheability->getCacheTags());
    self::assertContains('node_list', $cacheability->getCacheTags());
  }

  public function testGalleryTabLoadsOnlyChildrenWhoseImagesAreAccessible(): void {
    $this->nodeAccess = [1 => FALSE, 2 => TRUE, 3 => TRUE];
    self::assertTrue($this->manager([1, 2, 3])->hasAccessibleItems($this->parent()));
    // Stops at the first visible child; child 3 is never loaded.
    self::assertSame([1, 2], $this->loaded);
  }

}
