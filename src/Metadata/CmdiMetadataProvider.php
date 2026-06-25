<?php

namespace Drupal\flat_gallery\Metadata;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\jwt\Authentication\Provider\JwtAuth;
use Drupal\node\NodeInterface;
use Drupal\search_api\IndexInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Loads image captions from Fedora CMDI or indexed Search API fields.
 *
 * @phpstan-type GalleryItem array{node_id: int|string, reference?: string, identifier_raw?: string}
 * @phpstan-type DescriptionMap array<string, list<string>>
 */
final class CmdiMetadataProvider {

  /**
   * Parsed CMDI description maps for this request, keyed by Fedora URL.
   *
   * @var array<string, DescriptionMap>
   */
  private array $fedoraCache = [];

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerInterface $logger,
    private readonly ?JwtAuth $jwtAuth = NULL,
  ) {}

  /**
   * Returns descriptions keyed by PID/reference.
   *
   * @param list<GalleryItem> $items
   *   Gallery items to match against indexed captions.
   *
   * @return DescriptionMap
   *   Descriptions keyed by PID/reference.
   */
  public function getDescriptions(NodeInterface $parent, array $items): array {
    $config = $this->configFactory->get('flat_gallery.settings');
    return match ($config->get('metadata_source')) {
      'search_api' => $this->fromSearchApi($items),
      'none' => [],
      default => $this->fromFedora($parent),
    };
  }

  /**
   * Loads and parses the parent object's CMDI datastream from Fedora.
   *
   * @return DescriptionMap
   *   Descriptions keyed by PID/reference.
   */
  private function fromFedora(NodeInterface $parent): array {
    $config = $this->configFactory->get('flat_gallery.settings');
    $pid_field = (string) $config->get('node_pid_field');
    if (!$parent->hasField($pid_field) || $parent->get($pid_field)->isEmpty()) {
      return [];
    }

    $pid = (string) $parent->get($pid_field)->value;
    $url = rtrim((string) $config->get('fedora_rest_url'), '/') . '/' .
      ltrim($pid, '/') . (string) $config->get('fedora_cmdi_suffix');

    // The CMD datastream is fetched and parsed once per request; getItems() can
    // run several times in a single request (page, manifest, image proxy), so
    // cache the result — including failures — to avoid repeated Fedora calls.
    if (array_key_exists($url, $this->fedoraCache)) {
      return $this->fedoraCache[$url];
    }

    try {
      $response = $this->httpClient->request('GET', $url, [
        // A Fedora binary (the CMD datastream) is returned with its own stored
        // MIME type; a narrow Accept header makes fcrepo answer 406, so accept
        // anything and let parse() validate the XML.
        'headers' => ['Accept' => '*/*'] + $this->authHeaders(),
        'timeout' => 8,
      ]);
      return $this->fedoraCache[$url] = $this->parse((string) $response->getBody());
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not load CMDI from @url: @message', [
        '@url' => $url,
        '@message' => $e->getMessage(),
      ]);
      return $this->fedoraCache[$url] = [];
    }
  }

  /**
   * Builds the Authorization header Fedora/Syn expects, when JWT is available.
   *
   * FLAT's Fedora is fronted by Syn, which rejects unauthenticated reads with a
   * 401. The Islandora "jwt" module mints a token for the current user; without
   * it, the request is left unauthenticated and Syn must allow anonymous reads.
   *
   * @return array<string, string>
   *   HTTP headers to add to the Fedora request.
   */
  private function authHeaders(): array {
    if ($this->jwtAuth === NULL) {
      return [];
    }
    try {
      $token = $this->jwtAuth->generateToken();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not generate Fedora JWT: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
    return is_string($token) && $token !== ''
      ? ['Authorization' => 'Bearer ' . $token]
      : [];
  }

  /**
   * Reads configured caption and reference fields from a Search API index.
   *
   * @param list<GalleryItem> $items
   *   Gallery items whose node IDs should be queried.
   *
   * @return DescriptionMap
   *   Descriptions keyed by PID/reference.
   */
  private function fromSearchApi(array $items): array {
    $config = $this->configFactory->get('flat_gallery.settings');
    $index_id = (string) $config->get('search_api_index');
    if ($index_id === '' || !$this->entityTypeManager->hasDefinition('search_api_index')) {
      return [];
    }

    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface || !$items) {
      return [];
    }

    try {
      $node_ids = [];
      foreach ($items as $item) {
        $node_ids[] = (int) $item['node_id'];
      }
      $node_ids = array_values(array_unique($node_ids));
      $id_field = (string) $config->get('search_api_node_id_field');
      $reference_field = (string) $config->get('search_api_reference_field');
      $caption_field = (string) $config->get('search_api_caption_field');
      if ($id_field === '' || $reference_field === '' || $caption_field === '') {
        return [];
      }
      $query = $index->query()->addCondition($id_field, $node_ids, 'IN');
      $query->range(0, count($node_ids));
      $descriptions = [];
      foreach ($query->execute()->getResultItems() as $result) {
        $references = $result->getField($reference_field)?->getValues() ?? [];
        $captions = $result->getField($caption_field)?->getValues() ?? [];
        foreach ($references as $reference) {
          $descriptions[(string) $reference] = array_values(array_filter(array_map('strval', $captions)));
        }
      }
      return $descriptions;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not load indexed CMDI captions: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Parses the ResourceProxy-to-Description mapping used by FLAT CMDI.
   *
   * @return DescriptionMap
   *   Descriptions keyed by PID/reference.
   */
  public function parse(string $xml): array {
    if (trim($xml) === '') {
      return [];
    }

    $document = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    $loaded = $document->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
      return [];
    }

    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('cmd', 'http://www.clarin.eu/cmd/');
    $proxy_map = [];
    foreach ($xpath->query('//cmd:ResourceProxy[cmd:ResourceType[starts-with(@mimetype, "image/")]]') ?: [] as $proxy) {
      if (!$proxy instanceof \DOMElement) {
        continue;
      }
      $id = $proxy->getAttribute('id');
      $references = $xpath->query('./cmd:ResourceRef', $proxy);
      if (!$references) {
        continue;
      }
      $reference = $references->item(0);
      if (!$reference instanceof \DOMElement) {
        continue;
      }
      $flat_uri = $reference->getAttribute('flatURI');
      $value = $flat_uri !== '' ? $flat_uri : trim($reference->textContent);
      if ($id !== '' && $value !== '') {
        $proxy_map[$id] = $value;
      }
    }

    $descriptions = [];
    foreach ($xpath->query('//*[@ref]') ?: [] as $referencing_node) {
      if (!$referencing_node instanceof \DOMElement) {
        continue;
      }
      $ref = $referencing_node->getAttribute('ref');
      if (!$ref || !isset($proxy_map[$ref])) {
        continue;
      }
      foreach ($xpath->query('.//*[local-name()="Description"]', $referencing_node) ?: [] as $description) {
        if (!$description instanceof \DOMElement) {
          continue;
        }
        $value = trim($description->textContent);
        if ($value !== '') {
          $descriptions[$proxy_map[$ref]][] = $value;
        }
      }
    }

    return $descriptions;
  }

}
