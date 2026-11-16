<?php

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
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

final class GalleryAvailabilityTest extends TestCase {
  protected function tearDown(): void { Drupal::unsetContainer(); }

  public function testNoGalleryLocalTaskSkipsAllEligibilityWork(): void {
    require_once dirname(__DIR__, 3) . '/flat_gallery.module';
    Drupal::unsetContainer(); $tabs = ['tabs' => [[ 'other.view' => [] ]]];
    $cacheability = new CacheableMetadata();
    flat_gallery_menu_local_tasks_alter($tabs, 'flat_browser.repository', $cacheability);
    self::assertArrayHasKey('other.view', $tabs['tabs'][0]);
  }

  public function testGalleryTabAvailabilityVariesByUser(): void {
    require_once dirname(__DIR__, 3) . '/flat_gallery.module';
    $node = $this->createMock(NodeInterface::class);
    $node->method('getCacheContexts')->willReturn([]);
    $node->method('getCacheTags')->willReturn([]);
    $node->method('getCacheMaxAge')->willReturn(0);
    $route = $this->createMock(\Drupal\Core\Routing\RouteMatchInterface::class);
    $route->method('getParameter')->with('node')->willReturn($node);
    $container = new \Drupal\Core\DependencyInjection\ContainerBuilder();
    $container->set('current_route_match', $route);
    $container->set('cache_contexts_manager', new \Drupal\Core\Cache\Context\CacheContextsManager($container, ['user', 'user.permissions']));
    $container->set('flat_gallery.gallery_manager', new class {
      public function hasAccessibleItems(NodeInterface $node): bool { return FALSE; }
    });
    Drupal::setContainer($container);
    $tabs = ['tabs' => [['flat_gallery.view' => []]]];
    $cacheability = new CacheableMetadata();
    flat_gallery_menu_local_tasks_alter($tabs, 'flat_browser.repository', $cacheability);
    self::assertContains('user', $cacheability->getCacheContexts());
    self::assertArrayNotHasKey('flat_gallery.view', $tabs['tabs'][0]);
  }

  private function availability(bool $media_allowed, bool $file_allowed): bool {
    $config = $this->createMock(ConfigFactoryInterface::class); $settings = $this->createMock(ImmutableConfig::class);
    $data = ['child_relation_field' => 'field_member_of', 'max_items' => 1000, 'media_of_field' => 'field_media_of', 'iiif_identifier_source' => 'media_id'];
    $settings->method('get')->willReturnCallback(static fn($key) => $data[$key] ?? NULL); $config->method('get')->willReturn($settings);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $nodes = $this->createMock(EntityStorageInterface::class); $mediaStorage = $this->createMock(EntityStorageInterface::class);
    $entities->method('getStorage')->willReturnMap([['node', $nodes], ['media', $mediaStorage]]);
    $query = $this->createMock(QueryInterface::class);
    foreach (['accessCheck', 'condition', 'sort', 'range'] as $method) $query->method($method)->willReturnSelf();
    $query->method('execute')->willReturn(range(1, $media_allowed && $file_allowed ? 1000 : 10)); $nodes->method('getQuery')->willReturn($query);
    $nodes->expects(self::never())->method('loadMultiple');
    // Only the first child whose image passed media and file access is
    // loaded, to check that the child itself may be viewed.
    $child = $this->createMock(NodeInterface::class); $child->method('access')->willReturn(TRUE);
    $nodes->expects($media_allowed && $file_allowed ? self::once() : self::never())->method('load')->with(1)->willReturn($child);
    $media = $this->createMock(MediaInterface::class); $media->method('id')->willReturn(50); $media->method('access')->willReturn($media_allowed); $media->method('hasField')->willReturn(TRUE);
    $file = $this->createMock(FileInterface::class); $file->method('access')->willReturn($file_allowed); $file->method('getMimeType')->willReturn('image/jpeg'); $file->method('getFileUri')->willReturn('public://image.jpg'); $file->method('createFileUrl')->willReturn('/files/image.jpg');
    $item = $this->createMock(FieldItemInterface::class); $item->method('__get')->willReturnCallback(static fn($key) => $key === 'entity' ? $file : 1000);
    $image = $this->createMock(FieldItemListInterface::class); $image->method('first')->willReturn($item);
    $owner = $this->createMock(FieldItemListInterface::class); $owner->method('__get')->willReturn(1);
    $media->method('get')->willReturnCallback(static fn($key) => $key === 'field_media_of' ? $owner : $image);
    $source = $this->createMock(MediaSourceInterface::class); $source->method('getConfiguration')->willReturn(['source_field' => 'image']); $media->method('getSource')->willReturn($source);
    $mediaQuery = $this->createMock(QueryInterface::class);
    foreach (['accessCheck', 'sort'] as $method) $mediaQuery->method($method)->willReturnSelf();
    $mediaQuery->method('condition')->willReturnCallback(static function ($field, $value) use ($mediaQuery) { if ($field === 'field_media_of') self::assertSame(range(1, 10), $value); return $mediaQuery; });
    $mediaQuery->method('execute')->willReturn([50]); $mediaStorage->expects(self::once())->method('getQuery')->willReturn($mediaQuery);
    $mediaStorage->expects(self::once())->method('loadMultiple')->with([50])->willReturn([50 => $media]);
    $http = $this->createMock(ClientInterface::class); $http->expects(self::never())->method('request');
    $metadata = new CmdiMetadataProvider($http, $config, $entities, new NullLogger());
    $manager = new GalleryManager($entities, $config, $this->createMock(FileUrlGeneratorInterface::class), $metadata, new NullLogger());
    $parent = $this->createMock(NodeInterface::class); $parent->method('id')->willReturn(42);
    return $manager->hasAccessibleItems($parent);
  }

  public function testAccessibleFirstImageLoadsOnlyThatChild(): void {
    self::assertTrue($this->availability(TRUE, TRUE));
  }

  public function testDeniedMediaAndFileNeverExposeGalleryTab(): void {
    self::assertFalse($this->availability(FALSE, TRUE));
    self::assertFalse($this->availability(TRUE, FALSE));
  }
}
