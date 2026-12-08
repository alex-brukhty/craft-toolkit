<?php

namespace alexbrukhty\crafttoolkit\services;

use alexbrukhty\crafttoolkit\jobs\ClearCacheJob;
use alexbrukhty\crafttoolkit\jobs\WarmCacheJob;
use alexbrukhty\crafttoolkit\Toolkit;
use alexbrukhty\crafttoolkit\utilities\CacheUtility;
use alexbrukhty\crafttoolkit\models\Settings;
use Closure;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\errors\SiteNotFoundException;
use craft\events\DeleteElementEvent;
use craft\events\RegisterCacheOptionsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\helpers\App;
use craft\helpers\ElementHelper;
use craft\helpers\FileHelper;
use craft\helpers\Html;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Structures;
use craft\services\Utilities;
use craft\utilities\ClearCaches;
use craft\web\Response;
use GuzzleHttp\Promise\Promise;
use Ryssbowh\PhpCacheWarmer\Warmer;
use vipnytt\SitemapParser;
use vipnytt\SitemapParser\Exceptions\SitemapParserException;
use yii\base\ErrorException;
use yii\base\Event;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\caching\TagDependency;
use yii\db\Query;
use yii\web\Response as ResponseAlias;
use Illuminate\Support\Collection;

class CacheService
{
    private const CLEAR_JOB_KEY_PREFIX = 'toolkit:clear:';

    // Short, because a rolled back save leaves the key behind with no job to delete it.
    // If a job waits longer than this, the worst case is one duplicate job.
    private const CLEAR_JOB_KEY_TTL = 60;

    private const MAX_URI_LENGTH = 255;

    private const CACHE_TAG_KEY_PREFIX = 'toolkit:tag:';

    // Invalidates every tag list at once, when the whole page cache is cleared
    private const CACHE_TAG_DEPENDENCY = 'toolkit:tags';

    // Seconds to wait for another request to finish updating a tag's page list
    private const CACHE_TAG_LOCK_TIMEOUT = 5;

    // Where tags were kept before they moved to the data cache. Left out of file scans
    // until the folder goes with the next full cache clear.
    private const LEGACY_CACHE_TAGS_FOLDER = '.tags';

    private bool $enabled;
    private string $cacheBasePath;
    private bool $isGuestRequest = false;

    /**
     * @var array<string, bool>
     */
    private array $pageTags = [];

    public function __construct() {
        $this->enabled = $this->getSettings()->cacheEnabled ?? false;
        $cacheBasePath = $this->getSettings()->cacheBasePath ?? '@webroot/static';
        $this->cacheBasePath = FileHelper::normalizePath(App::parseEnv($cacheBasePath));
    }

    public function getSettings(): Settings
    {
        return Toolkit::getInstance()->getSettings();
    }

    public function registerEvents(): void
    {
        if ($this->enabled) {
            // Check this before headers go out, since it can open the session
            Event::on(Response::class, ResponseAlias::EVENT_BEFORE_SEND,
                function() {
                    $request = Craft::$app->getRequest();
                    $this->isGuestRequest = $request->getIsSiteRequest()
                        && $request->getIsGet()
                        && Craft::$app->getUser()->getIsGuest();
                }
            );

            Event::on(Response::class, ResponseAlias::EVENT_AFTER_SEND,
                function(Event $event) {
                    /** @var Response $response */
                    $request = Craft::$app->getRequest();
                    $response = $event->sender;

                    if (!$this->isGuestRequest
                        || !$request->getIsSiteRequest()
                        || $request->getQueryString()
                        || !$request->getIsGet()
                        || $request->getIsConsoleRequest()
                        || $request->getIsActionRequest()
                        || $request->getIsPreview()
                    ) {
                        return;
                    }

                    if ($response === null || $response->content === null) {
                        return;
                    }

                    if ($response->getIsOk() === false) {
                        return;
                    }

                    if ($response->format !== ResponseAlias::FORMAT_HTML
                        && $response->format !== 'template') {
                        return;
                    }

                    if (!$this->enabled) {
                        return;
                    }

                    $uri = $request->getFullUri();
                    $site = Craft::$app->getSites()->getCurrentSite();

                    if (!$this->isCacheablePage($uri, $response->content)) {
                        return;
                    }

                    if (in_array($site->id, $this->getSettings()->excludeSiteIds ?? [], true)) {
                        return;
                    }

                    $excludePattern = $this->getSettings()->cacheExclude ?? [];

                    if (
                        count($excludePattern)
                        && $this->matchesUriPatterns(
                            $uri,
                            $excludePattern
                        )
                    ) {
                        return;
                    }

                    $includePattern = $this->getSettings()->cacheInclude ?? [];

                    if (
                        count($includePattern)
                        && !$this->matchesUriPatterns(
                            $uri,
                            $includePattern
                        )
                    ) {
                        return;
                    }

                    $this->saveCache($response->content, $request->getAbsoluteUrl(), $site->baseUrl, $site->id);
                },
                append: false,
            );

            $events = [
                Elements::EVENT_AFTER_SAVE_ELEMENT,
                Elements::EVENT_AFTER_RESAVE_ELEMENT,
                Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI,
                Elements::EVENT_AFTER_DELETE_ELEMENT,
                Elements::EVENT_AFTER_RESTORE_ELEMENT,
            ];

            foreach ($events as $event) {
                Event::on(Elements::class, $event,
                    function(mixed $event) {
                        $this->queueClearForElement($event->element);
                    }
                );
            }

            // A hard deleted element can't be looked up by the job, so get its URLs first
            Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT,
                function(DeleteElementEvent $event) {
                    if ($event->hardDelete) {
                        $this->queueClearForHardDelete($event->element);
                    }
                }
            );

            $structureEvent = version_compare(Craft::$app->getVersion(), '5.9.0', '>=')
                ? Structures::EVENT_AFTER_UPDATE_ELEMENT
                : Structures::EVENT_AFTER_MOVE_ELEMENT;

            Event::on(Structures::class, $structureEvent,
                function(mixed $event) {
                    $this->queueClearForElement($event->element);
                }
            );
        }

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES,
                function(RegisterComponentTypesEvent $event) {
                    $event->types[] = CacheUtility::class;
                }
            );
        }
    }

    /**
     * Whether a rendered page is safe to write to the cache.
     */
    private function isCacheablePage(string $uri, string $content): bool
    {
        // Transform generation URLs are only meant to be requested until the transform exists
        if (str_contains(stripslashes($content), 'assets/generate-transform')) {
            return false;
        }

        if (strlen($uri) > self::MAX_URI_LENGTH) {
            return false;
        }

        // /About would get its own copy of /about, which nothing ever clears
        if ($uri !== mb_strtolower($uri)) {
            return false;
        }

        foreach (explode('/', $uri) as $segment) {
            if (preg_match('/^(\.|%2e)+$/i', $segment)) {
                return false;
            }
        }

        return true;
    }

    private function shouldClearForElement(ElementInterface $element): bool
    {
        $settings = $this->getSettings();
        if (
            ElementHelper::isDraftOrRevision($element)
            || in_array($element->siteId, $settings->excludeSiteIds ?? [], true)
            || ($element instanceof Asset && $element->getScenario() === Asset::SCENARIO_INDEX)
        ) {
            return false;
        }

        return in_array($element::class, $settings->additionalElementsToWatch ?? [], true)
            || (
                ($this->usesRelations() || $element->url)
                && (
                    $element::class === Entry::class
                    || $element::class === 'craft\\commerce\\elements\\Product'
                    || $element::class === 'craft\\shopify\\elements\\Product'
                    || $element::class === Asset::class
                )
            );
    }

    private function queueClearForHardDelete(ElementInterface $element): void
    {
        if (!$this->shouldClearForElement($element)) {
            return;
        }

        $urls = [];
        $elements = $element::find()->id($element->id)->siteId('*')->status(null)->trashed(null)->all();
        foreach ($elements as $siteElement) {
            if ($siteElement->url) {
                $urls[$siteElement->url] = $siteElement->siteId;
            }
        }

        if (count($urls) > 0) {
            Queue::push(new ClearCacheJob(['urls' => $urls]));
        }
    }

    private function queueClearForElement(ElementInterface $element): void
    {
        if (!$this->shouldClearForElement($element)) {
            return;
        }

        $clearAll = !$this->usesRelations();

        // Saving a page can save many nested entries, which all resolve to the same page
        $target = $clearAll ? $element : $element->getRootOwner();
        $key = self::CLEAR_JOB_KEY_PREFIX . ($clearAll ? 'all' : $target->id);

        if (!Craft::$app->getCache()->add($key, true, self::CLEAR_JOB_KEY_TTL)) {
            return;
        }

        Queue::push(new ClearCacheJob([
            'elementId' => $target->id,
            'elementClass' => $target::class,
            'mutexKey' => $key,
        ]));
    }

    public function registerClearCaches(): void
    {
        Event::on(ClearCaches::class, ClearCaches::EVENT_REGISTER_CACHE_OPTIONS,
            function(RegisterCacheOptionsEvent $event) {
                $event->options[] = [
                    'key' => '_toolkit',
                    'label' => 'Static HTML Cache',
                    'action' => [$this, 'clearAllCache'],
                ];
            }
        );
    }

    public function matchesUriPatterns(string $uri, array $siteUriPatterns): bool
    {

        foreach ($siteUriPatterns as $uriPattern) {
            // Replace a blank string with the homepage with query strings allowed
            if ($uriPattern == '') {
                $uriPattern = '^(\?.*)?$';
            }

            // Replace "*" with 0 or more characters as otherwise it'll throw an error
            if ($uriPattern == '*') {
                $uriPattern = '.*';
            }

            // Trim slashes
            $uriPattern = trim($uriPattern, '/');

            // Escape delimiters, removing already escaped delimiters first
            // https://github.com/putyourlightson/craft-blitz/issues/261
            $uriPattern = str_replace(['\/', '/'], ['/', '\/'], $uriPattern);

            if (preg_match('/' . $uriPattern . '/', trim($uri, '/'))) {
                return true;
            }
        }

        return false;
    }

    private function cacheFilePath(string $uri, $siteUrl = ''): string
    {
        $url = str_replace($siteUrl, '', $uri);
        $urlIsFile = str_contains($url, '.');
        $host = preg_replace('/^(http|https):\/\//i', '', $siteUrl);
        return FileHelper::normalizePath($this->cacheBasePath . DIRECTORY_SEPARATOR . $host . DIRECTORY_SEPARATOR . ($urlIsFile ? $url : $url.'/index.html'));
    }

    private function saveCache(string $content, string $url, $baseUrl, int $siteId): void
    {
        $uri = str_replace($baseUrl, '', $url);
        $uri = str_replace('__home__', '',  $uri);
        $urlIsFile = str_contains($uri, '.');

        try {
            if (!$urlIsFile) {
                $content .= '<!-- Cached on ' . date('c') . ' -->';
            }
            $path = $this->cacheFilePath($uri, $baseUrl);
            // Tags go first, so a page never exists in the cache without them
            $this->saveCacheTags($url, $siteId);
            FileHelper::writeToFile($path, $content);
        } catch (Exception|ErrorException|InvalidArgumentException $exception) {
            Craft::$app->log->logger->log($exception->getMessage(), 'warning', 'static-cache');
        }
    }

    /**
     * Tags the page being rendered, so it can be cleared by that tag later.
     *
     * @param string|string[] $tags
     */
    public function addCacheTags(string|array $tags): void
    {
        foreach ((array)$tags as $tag) {
            $this->pageTags[(string)$tag] = true;
        }
    }

    /**
     * Clears every cached page that was rendered with any of these tags.
     *
     * @param string[] $tags
     * @throws ErrorException
     */
    public function clearCacheByTags(array $tags): void
    {
        $cache = Craft::$app->getCache();
        $urls = [];

        foreach ($tags as $tag) {
            // Taking the list under the lock means a page tagged from here on starts a new one
            $pages = $this->withCacheTagLock($tag, function(string $key) use ($cache) {
                $pages = $cache->get($key);
                $cache->delete($key);
                return $pages;
            });

            if (is_array($pages)) {
                $urls += $pages;
            }
        }

        if (count($urls) > 0) {
            $this->clearCacheByUrls($urls);
        }
    }

    private function saveCacheTags(string $url, int $siteId): void
    {
        $cache = Craft::$app->getCache();

        foreach (array_keys($this->pageTags) as $tag) {
            $this->withCacheTagLock($tag, function(string $key) use ($cache, $url, $siteId) {
                $pages = $cache->get($key);
                $pages = is_array($pages) ? $pages : [];

                if (($pages[$url] ?? null) === $siteId) {
                    return;
                }

                $pages[$url] = $siteId;
                // No expiry, since the pages stay cached until they're cleared
                $cache->set($key, $pages, 0, new TagDependency(['tags' => self::CACHE_TAG_DEPENDENCY]));
            });
        }
    }

    /**
     * Runs a read-modify-write on a tag's page list while holding its lock, so parallel
     * requests don't drop each other's pages. Returns null if the lock wasn't acquired.
     */
    private function withCacheTagLock(string $tag, Closure $callback): mixed
    {
        $key = self::CACHE_TAG_KEY_PREFIX . sha1($tag);
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($key, self::CACHE_TAG_LOCK_TIMEOUT)) {
            Craft::warning("Could not lock cache tag \"$tag\"", 'static-cache');
            return null;
        }

        try {
            return $callback($key);
        } finally {
            $mutex->release($key);
        }
    }

    /**
     * @throws ErrorException
     */
    public function clearCacheByUrls($urls = [], $siteUrl = ''): void
    {
        $sites = Craft::$app->getSites();

        // Accept a plain list of URLs as well as url => siteId
        if (array_is_list($urls)) {
            $urls = array_fill_keys(array_filter($urls), null);
        }

        if (App::devMode()) {
            Craft::info('Clearing cache for site url ' . json_encode($urls, JSON_PRETTY_PRINT), 'toolkit');
        }

        $purgeUrls = [];

        foreach ($urls as $url => $siteId) {
            if (!$url) {
                continue;
            }

            $site = ($siteId ? $sites->getSiteById($siteId, true) : null) ?? $sites->getPrimarySite();
            $url = str_replace('__home__', '', $url);

            // CDN purgers take full URLs
            if (str_starts_with($url, '/')) {
                $url = UrlHelper::siteUrl(ltrim($url, '/'), null, null, $site->id);
            }

            $path = $this->cacheFilePath($url, $siteUrl ?: $site->baseUrl);
            if ($path) {
                $this->delete($path);
                if (basename($path) === 'index.html') {
                    $this->deletePaginationPages(dirname($path));
                }
            }

            $purgeUrls[] = $url;
        }

        Toolkit::getInstance()->getCdnPurger()?->purgeUrls($purgeUrls);
    }

    /**
     * @throws Exception|ErrorException
     */
    public function clearCacheByElement(Element $element): void
    {
        $urls = Collection::make();
        $site = Craft::$app->getSites()->getSiteById($element->siteId);
        $productElementClass = 'craft\\commerce\\elements\\Product';
        $shopifyProductElementClass = 'craft\\shopify\\elements\\Product';
        /* @var Element|null $productElement */
        $productElement = class_exists($productElementClass) ? $productElementClass : null;
        /* @var Element|null $shopifyProductElement */
        $shopifyProductElement = class_exists($shopifyProductElementClass) ? $shopifyProductElementClass : null;
        $cacheRelations = $this->getSettings()->cacheRelations;

        if ($this->usesRelations()) {
            foreach ($this->getNestedOwnerUrls(Entry::find()->relatedTo($element), $element->siteId) as $url) {
                $urls->put($url, $element->siteId);
            }

            $queries = [Entry::find()->relatedTo($element)];
            if ($productElement) {
                $queries[] = $productElement::find()->relatedTo($element);
            }
            if ($shopifyProductElement) {
                $queries[] = $shopifyProductElement::find()->relatedTo($element);
            }
            foreach ($queries as $query) {
                foreach ($this->getUrlsForQuery($query, $element->siteId) as $url) {
                    $urls->put($url, $element->siteId);
                }
            }
            if ($element::class !== Asset::class) {
                $url = $element->getRootOwner()->url ?? $element->url;
                if ($url) {
                    $urls->put($url, $element->siteId);
                }

                // `true` clears related pages only, with no rules
                $rule = is_array($cacheRelations) ? $this->getRelationRule($element, $cacheRelations) : [];
                if ($rule === 'all') {
                    $this->clearAllCache();
                    return;
                }

                if (count($rule) > 0) {
                    $handles = array_filter($rule, fn ($item) => !str_starts_with($item, '/') && !str_starts_with($item, '#'));
                    $uris = array_filter($rule, fn ($item) => str_starts_with($item, '/') && !str_ends_with($item, '/*'));
                    $wildcards = array_filter($rule, fn ($item) => str_starts_with($item, '/') && str_ends_with($item, '/*'));
                    $tags = array_filter($rule, fn ($item) => str_starts_with($item, '#'));

                    // Tagged pages can belong to any site, so they clear by their own site
                    $this->clearCacheByTags(array_map(fn ($tag) => substr($tag, 1), $tags));

                    foreach ($wildcards as $wildcard) {
                        foreach ($this->clearCacheUnder($wildcard, $site->baseUrl) as $url) {
                            $urls->put($url, $element->siteId);
                        }
                    }

                    // `section:news` and `type:news` name one or the other, a bare `news` names both
                    $sectionHandles = [];
                    $typeHandles = [];
                    foreach ($handles as $handle) {
                        if (str_starts_with($handle, 'section:')) {
                            $sectionHandles[] = substr($handle, 8);
                        } elseif (str_starts_with($handle, 'type:')) {
                            $typeHandles[] = substr($handle, 5);
                        } else {
                            $sectionHandles[] = $handle;
                            $typeHandles[] = $handle;
                        }
                    }

                    $queries = [];
                    if (count($sectionHandles) > 0) {
                        $queries[] = Entry::find()->section($sectionHandles);
                    }
                    if (count($typeHandles) > 0) {
                        $queries[] = Entry::find()->type($typeHandles);
                        if ($productElement) {
                            $queries[] = $productElement::find()->type($typeHandles);
                        }
                    }

                    foreach ($queries as $query) {
                        foreach ($this->getUrlsForQuery($query, $element->siteId) as $url) {
                            $urls->put($url, $element->siteId);
                        }
                    }

                    foreach ($uris as $uri) {
                        $urls->put($uri, $element->siteId);
                    }
                }
            }

            $this->clearCacheByUrls($urls->all(), $site->baseUrl);
        } else {
            $this->clearAllCache();
        }
    }

    /**
     * Whether saving an element clears its own and related pages, rather than the whole cache.
     */
    private function usesRelations(): bool
    {
        $cacheRelations = $this->getSettings()->cacheRelations;

        return $cacheRelations === true || (is_array($cacheRelations) && count($cacheRelations) > 0);
    }

    /**
     * Collects the `cacheRelations` rules that match an element: `section:<handle>`, `type:<handle>`,
     * and the bare key (its section handle, else its type handle, or `shopifyProduct`).
     *
     * @return string|string[] `'all'`, or the merged rule items
     */
    private function getRelationRule(ElementInterface $element, array $cacheRelations): string|array
    {
        $sectionHandle = $element->section->handle ?? null;
        $typeHandle = $element->type->handle ?? null;

        $keys = [];
        if ($element::class === 'craft\\shopify\\elements\\Product') {
            $keys[] = 'shopifyProduct';
        } else {
            $keys[] = $sectionHandle ?? $typeHandle;
            if ($sectionHandle) {
                $keys[] = 'section:' . $sectionHandle;
            }
            if ($typeHandle) {
                $keys[] = 'type:' . $typeHandle;
            }
        }

        $items = [];
        foreach (array_unique(array_filter($keys)) as $key) {
            if (!isset($cacheRelations[$key])) {
                continue;
            }

            $rule = $cacheRelations[$key];
            if ($rule instanceof Closure) {
                $rule = $rule($element);
            }

            if ($rule === 'all') {
                return 'all';
            }

            array_push($items, ...(array)$rule);
        }

        return array_values(array_unique($items));
    }

    /**
     * Nested entries (Matrix, CKEditor) have no URL of their own, so this resolves them to the page they live on.
     *
     * @return string[]
     */
    private function getNestedOwnerUrls(ElementQueryInterface $query, int $siteId): array
    {
        $urls = [];
        /** @var Entry[] $entries */
        $entries = $query
            ->siteId($siteId)
            ->uri(':empty:')
            ->andWhere(['not', ['entries.primaryOwnerId' => null]])
            ->all();

        foreach ($entries as $entry) {
            $url = $entry->getRootOwner()->getUrl();
            if ($url) {
                $urls[$url] = true;
            }
        }

        return array_keys($urls);
    }

    /**
     * Gets element URLs for a site without loading the elements themselves.
     *
     * @return string[]
     */
    private function getUrlsForQuery(ElementQueryInterface $query, int $siteId): array
    {
        $uris = $query
            ->siteId($siteId)
            ->uri(':notempty:')
            ->select(['elements_sites.uri'])
            ->column();

        return array_map(
            fn(string $uri) => Html::encodeSpaces(
                UrlHelper::siteUrl($uri === Element::HOMEPAGE_URI ? '' : $uri, null, null, $siteId)
            ),
            $uris
        );
    }

    /**
     * Deletes a page and everything cached below it, for a rule like `/shop/*`.
     *
     * @return string[] The deleted URLs, when they're needed for a CDN purge
     */
    private function clearCacheUnder(string $wildcard, string $siteUrl): array
    {
        $host = preg_replace('/^(http|https):\/\//i', '', $siteUrl);
        $root = FileHelper::normalizePath($this->cacheBasePath . DIRECTORY_SEPARATOR . $host);
        $path = FileHelper::normalizePath($root . DIRECTORY_SEPARATOR . substr($wildcard, 0, -1));

        if (!is_dir($path) || !str_starts_with($path . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) {
            return [];
        }

        $urls = $this->getCachedUrlsForPurge($path);
        FileHelper::removeDirectory($path);

        return $urls;
    }

    /**
     * Gets the URLs of cached files in a directory, if a CDN needs to be told about them.
     *
     * @return string[]
     */
    private function getCachedUrlsForPurge(string $path): array
    {
        if (!Toolkit::getInstance()->getCdnPurger() || !is_dir($path)) {
            return [];
        }

        $trailingSlash = Craft::$app->getConfig()->getGeneral()->addTrailingSlashesToUrls;
        $prefixLength = strlen($this->cacheBasePath) + 1;
        $urls = [];

        foreach (FileHelper::findFiles($path, ['except' => [self::LEGACY_CACHE_TAGS_FOLDER . '/']]) as $file) {
            $url = substr($file, $prefixLength);
            if (basename($url) === 'index.html') {
                $url = dirname($url);
                // A path with no slash is a site's homepage
                $url .= $trailingSlash || !str_contains($url, '/') ? '/' : '';
            }
            $urls[] = 'https://' . $url;
        }

        return $urls;
    }

    public function clearAllCache(): void
    {
        try {
            $urls = $this->getCachedUrlsForPurge($this->cacheBasePath);
            FileHelper::removeDirectory($this->cacheBasePath);
            TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG_DEPENDENCY);
            Toolkit::getInstance()->getCdnPurger()?->purgeUrls($urls);
        } catch (ErrorException $exception) {
            Craft::$app->log->logger->log($exception->getMessage(), 'warning', 'static-cache');
        }
    }

    private function delete(string $filePath): void
    {
        FileHelper::unlink($filePath);
    }

    public function getCachedPageCount(): int
    {
        $path = $this->cacheBasePath;
        if (!is_dir($path)) {
            return 0;
        }

        return count(FileHelper::findFiles($path, [
//            'except' => [some . '/'],
            'only' => ['index.html'],
        ]));
    }

    /**
     * Deletes the cached pagination pages directly under a page's cache directory.
     *
     * @throws ErrorException
     */
    private function deletePaginationPages(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $pages = FileHelper::findDirectories($path, ['recursive' => false]);
        foreach ($pages as $page) {
            if (preg_match('#/p\d+$#', $page) === 1) {
                FileHelper::removeDirectory($page);
            }
        }
    }

    /**
     * @throws SiteNotFoundException
     * @throws SitemapParserException
     */
    public function getUrlsToWarm(): array
    {
        $settings = $this->getSettings();
        $parser = new SitemapParser(SitemapParser::DEFAULT_USER_AGENT);
        $data = [];
        $sitesIds = count($settings->warmSiteIds) > 0 ? $settings->warmSiteIds : [Craft::$app->sites->getCurrentSite()->id];
        foreach ($sitesIds as $id) {
            if (!$url = Craft::$app->sites->getSiteById($id)->getBaseUrl()) {
                continue;
            }
            $parser->parseRecursive($url.$settings->sitemapUrl);
            $data = array_merge($data, array_keys($parser->getUrls()));
        }

        return $data;
    }

    public function warmUrls($urls, $concurrent = 10): Promise
    {
        $warmer = new Warmer($concurrent);
        $warmer->addUrls($urls);
        return $warmer->warm();
    }

    public function warmUrlsJob()
    {
        $jobIsRunning = Collection::make(
                (new Query())
                    ->select(['description'])
                    ->from([Table::QUEUE])
                    ->cache(0)
                    ->all()
            )->filter(fn($el) => str_contains($el['description'], 'Warming Urls'))->count() > 1;

        if (!$jobIsRunning) {
            Queue::push(new WarmCacheJob([
                'description' => 'Warming Urls',
            ]));
            return false;
        }
        return true;
    }

    /**
     * @throws Exception
     * @throws ErrorException
     */
    public function writeLog($message): void
    {
        $folder = FileHelper::normalizePath(App::parseEnv('@webroot'));
        $path = "$folder/log.txt";
        $read = file_get_contents($path) ?? '';
        FileHelper::writeToFile($path, $read.PHP_EOL.$message);
    }
}
