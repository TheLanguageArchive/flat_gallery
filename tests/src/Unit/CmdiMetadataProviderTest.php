<?php

namespace Drupal\Tests\flat_gallery\Unit;

use Drupal\flat_gallery\Metadata\CmdiMetadataProvider;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Tests FLAT CMDI image-description mapping.
 */
#[Group('flat_gallery')]
final class CmdiMetadataProviderTest extends UnitTestCase {

  public function testParseMapsDescriptionsByFlatUri(): void {
    $provider = new CmdiMetadataProvider(
      $this->createMock(ClientInterface::class),
      $this->createMock('Drupal\Core\Config\ConfigFactoryInterface'),
      $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface'),
      new NullLogger(),
    );
    $xml = <<<'XML'
<CMD xmlns="http://www.clarin.eu/cmd/">
  <Resources>
    <ResourceProxyList>
      <ResourceProxy id="image-1">
        <ResourceType mimetype="image/tiff">Resource</ResourceType>
        <ResourceRef flatURI="tla:123">https://example.test/image</ResourceRef>
      </ResourceProxy>
    </ResourceProxyList>
  </Resources>
  <Components>
    <Image ref="image-1">
      <Description>Front view</Description>
      <Description>Archive scan</Description>
    </Image>
  </Components>
</CMD>
XML;

    self::assertSame([
      'tla:123' => ['Front view', 'Archive scan'],
    ], $provider->parse($xml));
  }

  public function testParseRejectsInvalidXml(): void {
    $provider = new CmdiMetadataProvider(
      $this->createMock(ClientInterface::class),
      $this->createMock('Drupal\Core\Config\ConfigFactoryInterface'),
      $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface'),
      new NullLogger(),
    );

    self::assertSame([], $provider->parse('<CMD>'));
  }

}
