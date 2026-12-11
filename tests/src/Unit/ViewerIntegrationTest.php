<?php

namespace Drupal\Tests\flat_gallery\Unit;

use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Utility\UnroutedUrlAssemblerInterface;
use Drupal\flat_gallery\ViewerIntegration;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests viewer module integration discovery.
 */
#[Group('flat_gallery')]
final class ViewerIntegrationTest extends UnitTestCase {

  public function testOpenSeadragonModuleSettingsOverrideFallbackUrl(): void {
    $integration = new ViewerIntegration(
      $this->configFactory([
        'flat_gallery.settings' => [
          'openseadragon_js_url' => 'https://fallback.example/osd.js',
          'openseadragon_prefix_url' => '/fallback/images/',
        ],
        'openseadragon.settings' => [
          'default_options' => ['showNavigator' => FALSE, 'blendTime' => 0.5],
        ],
      ]),
      $this->moduleHandler(['openseadragon']),
      $this->createMock(LanguageManagerInterface::class),
      $this->libraryDiscovery([
        'openseadragon/openseadragon' => 'https://cdn.example/openseadragon.js',
      ]),
    );

    self::assertSame([
      'libraries' => ['openseadragon/openseadragon'],
      'settings' => [
        'openseadragonJsUrl' => 'https://cdn.example/openseadragon.js',
        'openseadragonPrefixUrl' => 'https://cdn.example/images/',
        'openseadragonOptions' => [
          'showNavigator' => FALSE,
          'blendTime' => 0.5,
        ],
      ],
    ], $integration->get('openseadragon'));
  }

  public function testLibraryServedByThisSiteGetsAnAddressFromTheRootOfTheHost(): void {
    // A library file of this site is listed relative to the web root. As the
    // address in the page settings it has to work from any page, so it gets
    // the base path in front, and the toolbar images are looked up next to it.
    $assembler = $this->createMock(UnroutedUrlAssemblerInterface::class);
    $assembler->method('assemble')->willReturnCallback(
      static fn (string $uri): string => '/archive/' . substr($uri, strlen('base:')),
    );
    $container = new ContainerBuilder();
    $container->set('unrouted_url_assembler', $assembler);
    \Drupal::setContainer($container);

    $integration = new ViewerIntegration(
      $this->configFactory(['flat_gallery.settings' => [], 'openseadragon.settings' => []]),
      $this->moduleHandler(['openseadragon']),
      $this->createMock(LanguageManagerInterface::class),
      $this->libraryDiscovery([
        'openseadragon/openseadragon' => 'modules/custom/flat_local_assets/vendor/openseadragon/openseadragon.min.js',
      ]),
    );

    $settings = $integration->get('openseadragon')['settings'];
    self::assertSame('/archive/modules/custom/flat_local_assets/vendor/openseadragon/openseadragon.min.js', $settings['openseadragonJsUrl']);
    self::assertSame('/archive/modules/custom/flat_local_assets/vendor/openseadragon/images/', $settings['openseadragonPrefixUrl']);
  }

  public function testMiradorModuleSuppliesSharedSettings(): void {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('nl');
    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $language_manager->method('getCurrentLanguage')->willReturn($language);

    $integration = new ViewerIntegration(
      $this->configFactory([
        'flat_gallery.settings' => ['mirador_js_url' => 'https://fallback.example/mirador.js'],
        'islandora_mirador.settings' => [
          'mirador_enabled_plugins' => [
            'miradorImageToolsPlugin' => 'miradorImageToolsPlugin',
            'textOverlayPlugin' => '',
          ],
          'mirador_language_support' => TRUE,
          'mirador_selected_theme' => 'dark',
          'mirador_theme_light_primary' => '#111111',
          'mirador_theme_light_secondary' => '',
          'mirador_theme_dark_primary' => '#222222',
          'mirador_theme_dark_secondary' => '#333333',
        ],
      ]),
      $this->moduleHandler(['islandora_mirador']),
      $language_manager,
      $this->libraryDiscovery([
        'islandora_mirador/mirador' => 'https://cdn.example/mirador.js',
      ]),
    );

    $result = $integration->get('mirador');

    self::assertSame(['islandora_mirador/mirador'], $result['libraries']);
    self::assertSame('https://cdn.example/mirador.js', $result['settings']['miradorJsUrl']);
    self::assertSame('nl', $result['settings']['miradorOptions']['language']);
    self::assertSame('dark', $result['settings']['miradorOptions']['selectedTheme']);
    self::assertTrue($result['settings']['miradorOptions']['window']['imageToolsEnabled']);
    self::assertFalse($result['settings']['miradorOptions']['window']['textOverlay']['enabled']);
    self::assertSame(
      '#333333',
      $result['settings']['miradorOptions']['themes']['dark']['palette']['secondary']['main'],
    );
  }

  public function testFallbackUrlsAreUsedWithoutViewerModules(): void {
    $integration = new ViewerIntegration(
      $this->configFactory([
        'flat_gallery.settings' => [
          'mirador_js_url' => 'https://fallback.example/mirador.js',
        ],
      ]),
      $this->moduleHandler([]),
      $this->createMock(LanguageManagerInterface::class),
      $this->libraryDiscovery([]),
    );

    self::assertSame([
      'libraries' => [],
      'settings' => ['miradorJsUrl' => 'https://fallback.example/mirador.js'],
    ], $integration->get('mirador'));
  }

  /**
   * Creates a config factory backed by simple arrays.
   *
   * @param array<string, array<string, mixed>> $configs
   *   Config values keyed by config object name.
   */
  private function configFactory(array $configs): ConfigFactoryInterface {
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturnCallback(function (string $name) use ($configs): ImmutableConfig {
      $config = $this->createMock(ImmutableConfig::class);
      $values = $configs[$name] ?? [];
      $config->method('get')->willReturnCallback(
        static fn(string $key): mixed => $values[$key] ?? NULL,
      );
      return $config;
    });
    return $factory;
  }

  /**
   * Creates a module handler with the requested enabled modules.
   *
   * @param string[] $enabled
   *   Enabled module names.
   */
  private function moduleHandler(array $enabled): ModuleHandlerInterface {
    $handler = $this->createMock(ModuleHandlerInterface::class);
    $handler->method('moduleExists')->willReturnCallback(
      static fn(string $module): bool => in_array($module, $enabled, TRUE),
    );
    return $handler;
  }

  /**
   * Creates library discovery data with one JavaScript asset per library.
   *
   * @param array<string, string> $libraries
   *   JavaScript URLs keyed by extension/library.
   */
  private function libraryDiscovery(array $libraries): LibraryDiscoveryInterface {
    $discovery = $this->createMock(LibraryDiscoveryInterface::class);
    $discovery->method('getLibraryByName')->willReturnCallback(
      static function (string $extension, string $library) use ($libraries): array {
        $url = $libraries["$extension/$library"] ?? NULL;
        return $url ? ['js' => [['data' => $url]]] : [];
      },
    );
    return $discovery;
  }

}
