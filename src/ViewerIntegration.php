<?php

namespace Drupal\flat_gallery;

use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;

/**
 * Resolves viewer libraries and settings from contributed viewer modules.
 */
final class ViewerIntegration {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly LanguageManagerInterface $languageManager,
    private readonly LibraryDiscoveryInterface $libraryDiscovery,
  ) {}

  /**
   * Returns libraries and browser settings for the selected viewer.
   *
   * @return array{libraries: list<string>, settings: array<string, mixed>}
   *   Viewer libraries and browser settings.
   */
  public function get(string $viewer): array {
    $fallback = $this->configFactory->get('flat_gallery.settings');

    if ($viewer === 'mirador') {
      $settings = [
        'miradorJsUrl' => $fallback->get('mirador_js_url') ?: '',
      ];
      $libraries = [];

      if ($this->moduleHandler->moduleExists('islandora_mirador')) {
        $libraries[] = 'islandora_mirador/mirador';
        $settings['miradorJsUrl'] = $this->getLibraryJsUrl('islandora_mirador', 'mirador');
        $settings['miradorOptions'] = $this->getMiradorOptions();
      }

      return ['libraries' => $libraries, 'settings' => $settings];
    }

    $settings = [
      'openseadragonJsUrl' => $fallback->get('openseadragon_js_url') ?: '',
      'openseadragonPrefixUrl' => $fallback->get('openseadragon_prefix_url') ?: '',
    ];
    $libraries = [];

    if ($this->moduleHandler->moduleExists('openseadragon')) {
      $js_url = $this->getLibraryJsUrl('openseadragon', 'openseadragon');
      $libraries[] = 'openseadragon/openseadragon';
      $settings['openseadragonJsUrl'] = $js_url;
      $settings['openseadragonPrefixUrl'] = preg_replace('@/[^/?]+(?:\?.*)?$@', '/images/', $js_url) ?: '';
      // The OpenSeadragon settings form saves user choices under "viewer_options"
      // and only ships install defaults in "default_options"; the effective
      // configuration is the former merged over the latter (mirrors that
      // module's own Config::getSettings()). Reading "default_options" alone
      // would ignore every change made in the admin UI.
      $osd = $this->configFactory->get('openseadragon.settings');
      $effective = ($osd->get('viewer_options') ?: []) + ($osd->get('default_options') ?: []);
      $settings['openseadragonOptions'] = $this->normalizeOptions($effective);
    }

    return ['libraries' => $libraries, 'settings' => $settings];
  }

  /**
   * Coerces OpenSeadragon option values into the types its API expects.
   *
   * The OpenSeadragon module persists boolean options such as showNavigator as
   * the strings "true"/"false". Passed through verbatim they reach the viewer as
   * strings, and JavaScript treats the non-empty string "false" as truthy — so
   * the navigator (and any other boolean option toggled off) would stay on
   * regardless of the configured value. Convert those strings back to real
   * booleans; everything else is left untouched so enum and numeric options are
   * preserved.
   *
   * @param array<string, mixed> $options
   *   Raw OpenSeadragon options.
   *
   * @return array<string, mixed>
   *   Normalized OpenSeadragon options.
   */
  private function normalizeOptions(array $options): array {
    foreach ($options as $key => $value) {
      if (is_array($value)) {
        $options[$key] = $this->normalizeOptions($value);
      }
      elseif (is_string($value) && in_array(strtolower($value), ['true', 'false'], TRUE)) {
        $options[$key] = strtolower($value) === 'true';
      }
    }
    return $options;
  }

  /**
   * Returns the primary JavaScript asset declared by a Drupal library.
   */
  private function getLibraryJsUrl(string $extension, string $library): string {
    $definition = $this->libraryDiscovery->getLibraryByName($extension, $library);
    $address = (string) ($definition['js'][0]['data'] ?? '');
    // A file of this site is listed relative to the web root; the browser needs
    // the address from the root of the host, whatever page it is on.
    if ($address !== '' && !preg_match('@^(https?:)?//@i', $address)) {
      return Url::fromUri('base:' . ltrim($address, '/'))->toString();
    }
    return $address;
  }

  /**
   * Maps Islandora Mirador's shared configuration to Mirador options.
   *
   * @return array<string, mixed>
   *   Mirador options.
   */
  private function getMiradorOptions(): array {
    $config = $this->configFactory->get('islandora_mirador.settings');
    $enabled_plugins = $config->get('mirador_enabled_plugins') ?: [];
    $image_tools_enabled = !empty($enabled_plugins['miradorImageToolsPlugin']);
    $text_overlay_enabled = !empty($enabled_plugins['textOverlayPlugin']);
    $options = [
      'selectedTheme' => $config->get('mirador_selected_theme') ?: 'light',
      'window' => [
        'imageToolsEnabled' => $image_tools_enabled,
        'imageToolsOpen' => $image_tools_enabled,
        'textOverlay' => [
          'enabled' => $text_overlay_enabled,
          'selectable' => $text_overlay_enabled,
          'visible' => FALSE,
        ],
      ],
    ];

    if ($config->get('mirador_language_support')) {
      $options['language'] = $this->languageManager->getCurrentLanguage()->getId();
    }

    $themes = [];
    foreach ([
      'light' => ['primary', 'secondary'],
      'dark' => ['primary', 'secondary'],
    ] as $theme => $colors) {
      foreach ($colors as $color) {
        $value = $config->get("mirador_theme_{$theme}_{$color}");
        if ($value) {
          $themes[$theme]['palette'][$color]['main'] = $value;
        }
      }
    }
    if ($themes) {
      $options['themes'] = $themes;
    }

    return $options;
  }

}
