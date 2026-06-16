# FLAT Gallery

Drupal 10/11 gallery for the current Islandora architecture.

The module discovers image media entities related to child Islandora nodes,
delivers their images through Cantaloupe's IIIF Image API, and can display the
result with either OpenSeadragon or Mirador. It does not use Tuque or load image
datastreams through Fedora.

## Architecture

- Drupal nodes define the compound-object hierarchy.
- Drupal media entities are the canonical source of image files and access.
- Cantaloupe provides `info.json`, thumbnails, and full image responses.
- CMDI captions can be loaded directly from Fedora or read from fields indexed
  by Search API/Solr.
- The module generates a IIIF Presentation 3 manifest for Mirador.
- A shared gallery grid navigates both viewers. OpenSeadragon changes sequence
  pages directly; Mirador opens the selected canvas from the same manifest.

## Routes

- `/node/{node}/gallery`: gallery page
- `/node/{node}/gallery/manifest`: generated IIIF Presentation 3 manifest
- `/admin/config/flat/gallery`: configuration

## Configuration

Configure these values after enabling the module:

1. Set the child relation field, normally `field_member_of`.
2. Set the media relation field, normally `field_media_of`.
3. Select how Cantaloupe resolves images. The default matches Islandora IIIF:
   the URL-encoded absolute Drupal file URL. PID, UUID, media ID, media field,
   and Drupal file URI resolvers are also supported.
4. Replace all example IIIF URL templates with URLs for the deployed Cantaloupe
   server. `{identifier}` is URL encoded; `{identifier_raw}` is not.
5. Select OpenSeadragon or Mirador. When OpenSeadragon Viewer or Islandora
   Mirador is enabled, FLAT Gallery uses that module's configured library and
   shared viewer settings automatically. Otherwise provide a fallback
   JavaScript URL or make `OpenSeadragon`/`Mirador` available globally.
6. Select a CMDI metadata mode.

Allowed media-use labels are ordered preferences. The default selects an image
`Service File` and falls back to an `Original File`, matching Islandora's usual
display behavior.

Grid thumbnails prefer a dedicated derivative: if a node has a media tagged with
the configured thumbnail media-use label (`Thumbnail Image` by default), the
browser loads that media's access-controlled file URL directly. Otherwise the
thumbnail is a Cantaloupe-generated derivative from the IIIF thumbnail template.

For IIIF Image API 2, a typical set of templates is:

```text
https://images.example.org/iiif/2/{identifier}/info.json
https://images.example.org/iiif/2/{identifier}/full/!400,400/0/default.jpg
https://images.example.org/iiif/2/{identifier}/full/full/0/default.jpg
```

The URL templates also support `{nid}`, `{mid}`, `{node_uuid}`, `{media_uuid}`,
`{file_uri}`, `{file_uri_encoded}`, `{file_url}`, and `{file_url_encoded}`.

## CMDI modes

### Direct Fedora mode

The module requests:

```text
{fedora_rest_url}/{parent PID}{fedora_cmdi_suffix}
```

It parses FLAT CMDI `ResourceProxy` entries for images and joins descriptions to
gallery items using `flatURI` or the resource reference value.

FLAT's Fedora is fronted by Syn, which rejects unauthenticated requests with a
`401`. When the Islandora `jwt` module is installed, FLAT Gallery mints a token
for the current user and sends it as a `Bearer` Authorization header, the same
way Islandora authenticates to Fedora. Install and configure `jwt` to use this
mode, or configure Syn to allow anonymous reads of the `CMD` datastream.

### Search API / Solr mode

This mode expects image reference and caption fields to be present on indexed
child-node documents. The Fedora XML metadata processor in `flat_browser` can
be configured to create the required indexed fields. Configure the Search API
index ID and the node ID, image reference, and caption field IDs in FLAT
Gallery.

## Access

Node, media, and file access checks are applied when building the gallery, and
inaccessible images are omitted.

Images are delivered directly from the browser to Cantaloupe using the
configured IIIF URLs — FLAT Gallery does not proxy image bytes. Access control
for the images themselves is therefore enforced by the Cantaloupe deployment.
In the TLA stack this is handled by Cantaloupe's delegate, which forwards the
viewer's credentials to a Drupal permission gateway (`_flat_permissions`) and
resolves the Fedora source for the `_flysystem/fedora/...` identifier. To use
that mechanism, set the Cantaloupe identifier source to the absolute Drupal file
URL (`file_url`) so identifiers match the delegate's configured source prefix,
and point the IIIF URL templates at the public Cantaloupe endpoint the browser
can reach.

## Legacy source

The `includes/` and `theme/` directories contain the retired Drupal 7 PHP
implementation for migration reference. Drupal 11 does not load them.

## Frontend development

The gallery frontend is plain JavaScript loaded directly by Drupal through
`flat_gallery.libraries.yml`. It uses Drupal behaviors, `once()`, native DOM
APIs, and small OpenSeadragon/Mirador adapters in `js/flat-gallery.js`.

There is no TypeScript, Node.js, Webpack, or frontend build step.
