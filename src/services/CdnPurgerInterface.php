<?php

namespace alexbrukhty\crafttoolkit\services;

/**
 * A CDN that page cache clears are passed on to. The active one is picked by the `cdnPurgeProvider` setting.
 */
interface CdnPurgerInterface
{
    /**
     * @param string[] $urls Full URLs
     */
    public function purgeUrls(array $urls = []): mixed;

    /**
     * Purges everything the CDN has cached for the site.
     */
    public function purgeEverything(): mixed;

    /**
     * Adds a purge option to the CP's Clear Caches utility.
     */
    public function registerClearCaches(): void;
}
