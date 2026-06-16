<?php

namespace Drupal\flat_gallery\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\flat_gallery\GalleryManager;
use Drupal\flat_gallery\ViewerIntegration;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Displays galleries and their IIIF Presentation 3 manifests.
 *
 * Image delivery goes straight from the browser to Cantaloupe using the
 * configured IIIF URLs. Access control and Fedora source resolution are handled
 * by the deployment's Cantaloupe delegate, which forwards the viewer's
 * credentials to Drupal's permission gateway — so this module does not proxy
 * image bytes itself.
 */
final class GalleryController extends ControllerBase {

  public function __construct(
    private readonly GalleryManager $galleryManager,
    private readonly ConfigFactoryInterface $flatGalleryConfigFactory,
    private readonly ViewerIntegration $viewerIntegration,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flat_gallery.gallery_manager'),
      $container->get('config.factory'),
      $container->get('flat_gallery.viewer_integration'),
    );
  }

  public function title(NodeInterface $node): string {
    return (string) $this->t('@title gallery', ['@title' => $node->label()]);
  }

  /**
   * Grants access only when the user can view at least one gallery image.
   *
   * This drives both the gallery page and the visibility of its local task,
   * so the "Gallery" tab is hidden when nothing is accessible to the user.
   */
  public function access(NodeInterface $node, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->galleryManager->hasAccessibleItems($node))
      ->addCacheableDependency($node)
      ->addCacheContexts(['user.permissions'])
      ->setCacheMaxAge(0);
  }

  public function view(NodeInterface $node): array {
    $config = $this->flatGalleryConfigFactory->get('flat_gallery.settings');
    $items = $this->galleryManager->getItems($node);
    $viewer = $config->get('viewer') ?: 'openseadragon';
    $integration = $this->viewerIntegration->get($viewer);
    $libraries = array_merge($integration['libraries'], ['flat_gallery/gallery']);
    $manifest_url = Url::fromRoute('flat_gallery.manifest', ['node' => $node->id()], ['absolute' => TRUE])->toString();
    $viewer_settings = $integration['settings'] + [
      'items' => array_map(static fn(array $item, int $delta): array => [
        'label' => $item['label'],
        'descriptions' => $item['descriptions'],
        'infoUrl' => $item['info_url'],
        'imageUrl' => $item['image_url'],
        'canvasId' => $manifest_url . '/canvas/' . ($delta + 1),
      ], $items, array_keys($items)),
    ];
    return [
      '#theme' => 'flat_gallery',
      '#node' => $node,
      '#items' => $items,
      '#viewer' => $viewer,
      '#manifest_url' => $manifest_url,
      '#attached' => [
        'library' => $libraries,
        'drupalSettings' => [
          'flatGallery' => $viewer_settings,
        ],
      ],
      '#cache' => [
        'contexts' => ['user.permissions'],
        'tags' => $node->getCacheTags(),
        'max-age' => 0,
      ],
    ];
  }

  public function manifest(NodeInterface $node): JsonResponse {
    $manifest_url = Url::fromRoute('flat_gallery.manifest', ['node' => $node->id()], ['absolute' => TRUE])->toString();
    $items = [];
    foreach ($this->galleryManager->getItems($node) as $delta => $item) {
      $canvas_id = $manifest_url . '/canvas/' . ($delta + 1);
      $annotation_id = $canvas_id . '/annotation/1';
      $body = [
        'id' => $item['image_url'],
        'type' => 'Image',
        'format' => 'image/jpeg',
        'width' => $item['width'],
        'height' => $item['height'],
      ];
      $items[] = [
        'id' => $canvas_id,
        'type' => 'Canvas',
        'label' => ['none' => [$item['label']]],
        'metadata' => array_map(static fn(string $description): array => [
          'label' => ['en' => ['Description']],
          'value' => ['none' => [$description]],
        ], $item['descriptions']),
        'thumbnail' => [[
          'id' => $item['thumbnail_url'],
          'type' => 'Image',
          'format' => 'image/jpeg',
        ]],
        'width' => $item['width'],
        'height' => $item['height'],
        'items' => [[
          'id' => $canvas_id . '/page/1',
          'type' => 'AnnotationPage',
          'items' => [[
            'id' => $annotation_id,
            'type' => 'Annotation',
            'motivation' => 'painting',
            'body' => $body,
            'target' => $canvas_id,
          ]],
        ]],
      ];
    }

    $response = new JsonResponse([
      '@context' => 'http://iiif.io/api/presentation/3/context.json',
      'id' => $manifest_url,
      'type' => 'Manifest',
      'label' => ['none' => [$node->label()]],
      'items' => $items,
    ]);
    $response->headers->set('Content-Type', 'application/ld+json');
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

}
