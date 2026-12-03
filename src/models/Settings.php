<?php

namespace alexbrukhty\crafttoolkit\models;

use craft\base\Model;

/**
 * Toolkit settings
 */
class Settings extends Model
{
    public const TRANSFORMER_IMAGE_WSRV = 'wsrvImage';
    public const TRANSFORMER_IMAGE_CLOUDFLARE = 'cloudflareImage';
    public const TRANSFORMER_VIDEO_CLOUDFLARE = 'cloudflareVideo';
    public bool $cacheEnabled = false;
    public array $cacheInclude = [];
    public array $cacheExclude = [];
    /**
     * What to clear when an element is saved. The element's own page and pages related to it always clear.
     * Empty (or `false`) clears the whole cache instead. `true` clears the element's own and related pages,
     * with no extra rules.
     *
     * A key is one of:
     * - `'section:news'`: entries in the `news` section
     * - `'type:news'`: entries of the `news` entry type, or Commerce products of that product type
     * - `'news'`: the element's section handle, or its type handle when it has no section
     * - `'shopifyProduct'`: Shopify products
     * Every key that matches applies, so an entry can pick up both a `section:` and a `type:` rule.
     *
     * A value is `'all'`, or an array of any of these:
     * - entries in a section: `'section:news'`
     * - entries of an entry type, or Commerce products of a product type: `'type:news'`
     * - a bare handle, matched against both sections and types: `'news'`
     * - a URI: `'/about'`
     * - a page and everything cached below it: `'/shop/*'`
     * - pages a template tagged with `{% do cacheTag('listing') %}`: `'#listing'`
     *
     * A value can also be a closure that receives the element and returns either of those:
     * `fn($product) => in_array('Donate', $product->tags) ? 'all' : ['/shop/*']`
     */
    public array|bool $cacheRelations = [];
    public array $additionalElementsToWatch = [];
    public array $excludeSiteIds = [];
    public string $cacheBasePath = '@webroot/static';
    public string $cloudflareToken = '';
    public string $cloudflareZone = '';
    public string $cloudflareDomain = '';
    public bool $cloudflareEnabled = false;
    public bool $imageTransformEnabled = false;
    public bool $videoTransformEnabled = false;
    public array $videoTransforms = [];
    public string $imageTransformAdapter = self::TRANSFORMER_IMAGE_WSRV;
    public string $videoTransformAdapter = self::TRANSFORMER_VIDEO_CLOUDFLARE;
    public array $imageTransformVolumes = [];
    public array $imageTransformFieldsOverride = [];
    public array $warmSiteIds = [];
    public string $sitemapUrl = 'sitemap.xml';
    // for use in dev mode only to make local images available for external API
    public string $imageTransformPublicUrl = '';
    public string $ga4MeasurementId = '';
    public string $ga4MeasurementSecret = '';
    public string $mailchimpApiKey = '';
    public string $mailchimpListId = '';
    public string $mailchimpHoneypotFieldHandle = 'zipCode';
}
