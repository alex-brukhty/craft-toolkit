# Architecture

- Business logic lives in services. Controllers and console commands stay thin: validate, delegate, respond.
- Services are registered in `Toolkit::config()` and reached as `Toolkit::getInstance()->cacheService`. They are plain classes that read settings in their constructor, so they run early in plugin init. Keep constructors cheap: no element queries or network calls.
- Event listeners are attached from `Toolkit::attachEventHandlers()`, through each service's `registerEvents()`. Element queries and Twig loading wait for `Craft::$app->onInit()`.
- Settings are config-only. There is no CP settings screen: sites set values in `config/_toolkit.php`, usually from env vars. Adding a setting means a public property with a safe default on `models/Settings.php`.
- There are no migrations, records, or custom element types. The plugin keeps state in files (`cacheBasePath`, default `@webroot/static`) and in the queue. Adding a table is a significant change, so raise it first.
- Long-running work goes in `src/jobs/` and is pushed with `craft\helpers\Queue`. Queue workers run in the primary site context, so use `site('*')` or an explicit site on element queries.
- Page cache writes happen in `CacheService` on `Response::EVENT_AFTER_SEND`, for site GET requests with no query string. Check any change here against preview, action, and logged-in requests, since a mistake serves wrong pages on every site that has caching enabled.
- Scope element queries by site, section, or owner. Eager-load relations in code that loops over elements.
