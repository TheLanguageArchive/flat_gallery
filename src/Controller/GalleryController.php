<?php

namespace Drupal\flat_gallery\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\flat_gallery\GalleryManager;
use Drupal\flat_gallery\ViewerIntegration;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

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
    return (string) $node->label();
  }

  /**
   * Serves the gallery for a node.
   *
   * The same route backs three situations:
   * - The AJAX dialog fetch from the FLAT Browser's "Gallery" button (the modal
   *   content) — render the viewer directly.
   * - A normal full-page visit while the FLAT Browser is installed — render the
   *   browser so the page keeps its navigation chrome, and signal the browser
   *   JS to pop the gallery open (or show a friendly notice when the user has no
   *   accessible images, instead of a hard 403).
   * - A full-page visit without the FLAT Browser — render the standalone viewer.
   */
  /**
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   A render array or response.
   */
  public function view(NodeInterface $node): array|Response {
    $is_dialog = in_array(
      \Drupal::request()->query->get('_wrapper_format'),
      ['drupal_modal', 'drupal_dialog', 'drupal_dialog.off_canvas'],
      TRUE
    );
    // The children's access decisions: the Internal Page Cache ignores
    // max-age 0 but honours tags, e.g. when a child is made visible later.
    $cacheability = new CacheableMetadata();
    $has_items = $this->galleryManager->hasAccessibleItems($node, $cacheability);

    if ($is_dialog) {
      $build = $has_items ? $this->buildGalleryRender($node, $cacheability) : $this->buildNoItemsMessage($node);
    }
    elseif (\Drupal::moduleHandler()->moduleExists('flat_browser')) {
      $build = $this->buildBrowserPage($node, $has_items);
    }
    else {
      $build = $has_items ? $this->buildGalleryRender($node, $cacheability) : $this->buildNoItemsMessage($node);
    }

    if (is_array($build)) {
      CacheableMetadata::createFromRenderArray($build)->merge($cacheability)->applyTo($build);
    }
    return $build;
  }

  /**
   * Renders the IIIF viewer for a node (the standalone page / modal content).
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function buildGalleryRender(NodeInterface $node, CacheableMetadata $cacheability): array {
    $config = $this->flatGalleryConfigFactory->get('flat_gallery.settings');
    $items = $this->galleryManager->getItems($node, $cacheability);
    $viewer = $config->get('viewer') ?: 'openseadragon';
    $integration = $this->viewerIntegration->get($viewer);
    $libraries = array_merge($integration['libraries'], ['flat_gallery/gallery']);
    $manifest_url = Url::fromRoute('flat_gallery.manifest', ['node' => $this->nodeFid($node)], ['absolute' => TRUE])->toString();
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

  /**
   * Renders the FLAT Browser for a node, hosting the gallery.
   *
   * Proxies to the browser controller (mirroring FlatBrowserBlock::build()) and
   * either flags the gallery to auto-open or swaps the results panel for a
   * friendly notice when the user has no accessible images.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   A render array or response.
   */
  private function buildBrowserPage(NodeInterface $node, bool $has_items): array|Response {
    /** @var \Drupal\flat_browser\Controller\BrowserController $controller */
    $controller = \Drupal::classResolver()
      ->getInstanceFromDefinition('\Drupal\flat_browser\Controller\BrowserController');
    $build = $controller->page($node);

    // page() can short-circuit to a Response (e.g. a redirect); pass it through.
    if ($build instanceof Response) {
      return $build;
    }

    if ($has_items) {
      // Tell the browser JS to pop the gallery open on load.
      $build['#attached']['drupalSettings']['flatBrowser']['openGallery'] = (int) $node->id();
    }
    else {
      // No images this user may see: replace the results panel with a notice and
      // hide the gallery entry point, keeping the tree/breadcrumb usable. Mirrors
      // FlatBrowserBlock::buildAccessDeniedLayout().
      $notice = '<div class="flat-browser-access-denied" role="alert" style="padding:24px;">'
        . '<h2>' . $this->t('No images available') . '</h2>'
        . '<p>' . $this->t('None of the images in this gallery are available to you. Use the tree on the left to browse to another item.') . '</p>'
        . '</div>';
      $build['#results_html'] = ['#markup' => Markup::create($notice)];
      $build['#show_tabs'] = FALSE;
      if (isset($build['#action_buttons']) && is_array($build['#action_buttons'])) {
        $build['#action_buttons']['gallery_url'] = NULL;
      }
    }

    // Per-user decision (openGallery flag / notice) — never cache across users.
    $build['#cache']['contexts'][] = 'user.permissions';
    $build['#cache']['max-age'] = 0;

    return $build;
  }

  /**
   * A small "no accessible images" notice for the standalone / modal contexts.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function buildNoItemsMessage(NodeInterface $node): array {
    $html = '<div class="flat-gallery-empty" role="alert" style="padding:24px;">'
      . '<h2>' . $this->t('No images available') . '</h2>'
      . '<p>' . $this->t('None of the images in this gallery are available to you.') . '</p>'
      . '</div>';
    return [
      '#markup' => Markup::create($html),
      '#cache' => [
        'contexts' => ['user.permissions'],
        'tags' => $node->getCacheTags(),
        'max-age' => 0,
      ],
    ];
  }

  public function manifest(NodeInterface $node): JsonResponse {
    $manifest_url = Url::fromRoute('flat_gallery.manifest', ['node' => $this->nodeFid($node)], ['absolute' => TRUE])->toString();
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

  /**
   * Returns the Fedora identifier used by public gallery routes.
   */
  private function nodeFid(NodeInterface $node): string {
    $fid = $node->hasField('field_fid') ? (string) $node->get('field_fid')->value : '';
    if ($fid === '') {
      throw new \UnexpectedValueException(sprintf('Node %s has no field_fid value.', $node->id()));
    }
    return (string) preg_replace('/#.*$/', '', $fid);
  }

}
