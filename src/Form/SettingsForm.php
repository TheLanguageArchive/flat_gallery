<?php

namespace Drupal\flat_gallery\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures FLAT Gallery integrations.
 */
final class SettingsForm extends ConfigFormBase {

  public function getFormId(): string {
    return 'flat_gallery_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return string[]
   *   Editable configuration object names.
   */
  protected function getEditableConfigNames(): array {
    return ['flat_gallery.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form array.
   *
   * @return array<string, mixed>
   *   The form array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('flat_gallery.settings');

    $form['viewer'] = [
      '#type' => 'details',
      '#title' => $this->t('Viewer'),
      '#open' => TRUE,
    ];
    $form['viewer']['viewer'] = [
      '#type' => 'radios',
      '#title' => $this->t('Viewer'),
      '#options' => [
        'openseadragon' => $this->t('OpenSeadragon'),
        'mirador' => $this->t('Mirador'),
      ],
      '#default_value' => $config->get('viewer') ?: 'openseadragon',
    ];
    $form['viewer']['openseadragon_js_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Fallback OpenSeadragon JavaScript URL'),
      '#description' => $this->t('Used only when the OpenSeadragon Viewer module is not installed and OpenSeadragon is not already available globally.'),
      '#default_value' => $config->get('openseadragon_js_url'),
    ];
    $form['viewer']['openseadragon_prefix_url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('OpenSeadragon image prefix URL'),
      '#description' => $this->t('Optional fallback directory containing OpenSeadragon control images.'),
      '#default_value' => $config->get('openseadragon_prefix_url'),
    ];
    $form['viewer']['mirador_js_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Fallback Mirador JavaScript URL'),
      '#description' => $this->t('Used only when Islandora Mirador is not installed and Mirador is not already available globally.'),
      '#default_value' => $config->get('mirador_js_url'),
    ];

    $form['islandora'] = [
      '#type' => 'details',
      '#title' => $this->t('Islandora entities'),
      '#open' => TRUE,
    ];
    $entity_fields = [
      'child_relation_field' => [$this->t('Child-to-parent relation field'), 'field_member_of'],
      'media_of_field' => [$this->t('Media-to-node relation field'), 'field_media_of'],
      'media_use_field' => [$this->t('Media use field'), 'field_media_use'],
      'node_pid_field' => [$this->t('Node PID field'), 'field_pid'],
    ];
    foreach ($entity_fields as $key => [$title, $default]) {
      $form['islandora'][$key] = [
        '#type' => 'textfield',
        '#title' => $title,
        '#default_value' => $config->get($key) ?: $default,
        '#required' => TRUE,
      ];
    }
    $form['islandora']['allowed_media_uses'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed media use labels'),
      '#description' => $this->t('One taxonomy-term label per line. Empty means all image media.'),
      '#default_value' => $config->get('allowed_media_uses'),
      '#rows' => 3,
    ];
    $form['islandora']['thumbnail_media_use'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Thumbnail media use label'),
      '#description' => $this->t('Taxonomy-term label of a thumbnail derivative to use for grid thumbnails. When a node has no such media, a Cantaloupe-generated thumbnail is used instead. Both are served through the access-checked gallery proxy.'),
      '#default_value' => $config->get('thumbnail_media_use'),
    ];
    $form['islandora']['max_items'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum gallery items'),
      '#default_value' => $config->get('max_items') ?: 250,
      '#min' => 1,
      '#max' => 5000,
    ];

    $form['iiif'] = [
      '#type' => 'details',
      '#title' => $this->t('Cantaloupe / IIIF Image API'),
      '#open' => TRUE,
    ];
    $form['iiif']['iiif_identifier_source'] = [
      '#type' => 'select',
      '#title' => $this->t('Cantaloupe identifier source'),
      '#options' => [
        'node_pid' => $this->t('Child node PID field'),
        'node_uuid' => $this->t('Child node UUID'),
        'media_field' => $this->t('Configured media field'),
        'media_id' => $this->t('Media entity ID'),
        'media_uuid' => $this->t('Media entity UUID'),
        'file_url' => $this->t('Absolute Drupal file URL (Islandora default)'),
        'file_uri' => $this->t('Drupal file URI'),
      ],
      '#default_value' => $config->get('iiif_identifier_source') ?: 'file_url',
    ];
    $form['iiif']['iiif_identifier_media_field'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Cantaloupe identifier media field'),
      '#default_value' => $config->get('iiif_identifier_media_field'),
      '#states' => [
        'visible' => [
          ':input[name="iiif_identifier_source"]' => ['value' => 'media_field'],
        ],
      ],
    ];
    $form['iiif']['iiif_api_version'] = [
      '#type' => 'select',
      '#title' => $this->t('Cantaloupe IIIF Image API version'),
      '#options' => ['2' => '2', '3' => '3'],
      '#default_value' => $config->get('iiif_api_version') ?: '2',
    ];
    $form['iiif']['iiif_info_url_template'] = [
      '#type' => 'textfield',
      '#title' => $this->t('IIIF info.json URL template'),
      '#description' => $this->t('Tokens: {identifier} (URL encoded), {identifier_raw}, {nid}, {mid}, {node_uuid}, {media_uuid}, {file_uri}, {file_uri_encoded}, {file_url}, {file_url_encoded}.'),
      '#default_value' => $config->get('iiif_info_url_template'),
      '#required' => TRUE,
    ];
    $form['iiif']['iiif_image_url_template'] = [
      '#type' => 'textfield',
      '#title' => $this->t('IIIF thumbnail URL template'),
      '#description' => $this->t('Usually a Cantaloupe IIIF Image API request such as full/!400,400/0/default.jpg.'),
      '#default_value' => $config->get('iiif_image_url_template'),
      '#required' => TRUE,
    ];
    $form['iiif']['iiif_full_url_template'] = [
      '#type' => 'textfield',
      '#title' => $this->t('IIIF full image URL template'),
      '#description' => $this->t('Used as the painting image in the generated IIIF Presentation manifest.'),
      '#default_value' => $config->get('iiif_full_url_template'),
      '#required' => TRUE,
    ];
    $form['metadata'] = [
      '#type' => 'details',
      '#title' => $this->t('CMDI metadata'),
      '#open' => TRUE,
    ];
    $form['metadata']['metadata_source'] = [
      '#type' => 'radios',
      '#title' => $this->t('Caption metadata source'),
      '#options' => [
        'fedora' => $this->t('Load CMDI directly from Fedora'),
        'search_api' => $this->t('Read indexed fields from Search API / Solr'),
        'none' => $this->t('No CMDI captions'),
      ],
      '#default_value' => $config->get('metadata_source') ?: 'fedora',
    ];
    $form['metadata']['fedora_rest_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Fedora REST base URL'),
      '#default_value' => $config->get('fedora_rest_url'),
    ];
    $form['metadata']['fedora_cmdi_suffix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('CMDI resource suffix'),
      '#default_value' => $config->get('fedora_cmdi_suffix') ?: '/CMD',
    ];
    foreach ([
      'search_api_index' => $this->t('Search API index ID'),
      'search_api_node_id_field' => $this->t('Search API node ID field'),
      'search_api_reference_field' => $this->t('Search API image reference/PID field'),
      'search_api_caption_field' => $this->t('Search API caption field'),
    ] as $key => $title) {
      $form['metadata'][$key] = [
        '#type' => 'textfield',
        '#title' => $title,
        '#default_value' => $config->get($key),
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The submitted form array.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $keys = [
      'viewer', 'openseadragon_js_url', 'openseadragon_prefix_url', 'mirador_js_url',
      'child_relation_field', 'media_of_field', 'media_use_field',
      'allowed_media_uses', 'thumbnail_media_use', 'node_pid_field', 'max_items',
      'iiif_identifier_source', 'iiif_identifier_media_field', 'iiif_api_version',
      'iiif_info_url_template', 'iiif_image_url_template', 'iiif_full_url_template',
      'metadata_source', 'fedora_rest_url', 'fedora_cmdi_suffix',
      'search_api_index', 'search_api_node_id_field',
      'search_api_reference_field', 'search_api_caption_field',
    ];
    $config = $this->config('flat_gallery.settings');
    foreach ($keys as $key) {
      $config->set($key, $form_state->getValue($key));
    }
    $config->save();
    parent::submitForm($form, $form_state);
  }

}
