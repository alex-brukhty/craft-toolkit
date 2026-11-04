# Toolkit: Craft CMS 5 Plugin

@.claude/rules/coding-style.md
@.claude/rules/architecture.md
@.claude/rules/git-workflow.md
@.claude/rules/security.md

Shared plugin (`alex-brukhty/craft-toolkit`, handle `_toolkit`) for page caching, image and video transforms, GA4 events, Cloudflare purging, Mailchimp, and Twig helpers. Requires Craft `^5.6` and PHP `>=8.2`.

## General

Be critical. We're equals, so push back when something doesn't make sense.

Do not excessively use emojis.

Do not include AI attribution in commits, PR descriptions, PR comments, issue comments, or generated code.

Do not include "Test plan" sections in PR descriptions.

## Release impact

There are no tags. About two dozen sites in `/Users/bru/Sites/` require `dev-master`, so anything pushed to `master` reaches each of them on its next `composer update`. One site (`jasmax`) uses `dev-craft-4` from the `craft-4` branch.

Treat changes to settings, Twig function signatures, console commands, and cache behavior as breaking unless they stay backward compatible. New settings need defaults that leave existing sites unchanged.

## Tools

This repo has no `.ddev`, ECS, PHPStan, Pest, or tests. Craft can't run from here, so run it through the test site.

Use `gh` for GitHub operations.

## Testing changes

The test site is `/Users/bru/Sites/monotone` (DDEV, PHP 8.3, MySQL 8). It installs the plugin as a copy in `vendor/`, so local edits don't reach it until synced:

```bash
# Quick syntax check, from this repo
php -l src/path/to/File.php

# Copy working-tree source into monotone (vendor/ is gitignored there)
rsync -a --delete /Users/bru/Sites/craft-toolkit/src/ /Users/bru/Sites/monotone/vendor/alex-brukhty/craft-toolkit/src/

# Run from /Users/bru/Sites/monotone
ddev start
ddev craft _toolkit/cache
tail -f storage/logs/web-*.log

# Put the locked version back when finished, from /Users/bru/Sites/monotone
ddev composer reinstall alex-brukhty/craft-toolkit
```

A new Composer dependency won't reach monotone through the sync. Say so when a change could not be run, rather than reporting it as working.

## Console commands

Run from a consuming site with `ddev craft`:

```bash
_toolkit/cache                          # Clear page cache
_toolkit/cache/warm                     # Start cache warming
_toolkit/cache/purge-cloudflare         # Purge the configured Cloudflare zone
_toolkit/run/transform-images           # Queue a transform job for untransformed images
_toolkit/run/remove-transform-images    # Delete transforms for all assets that have them
_toolkit/run/clean-videos               # Clear transformUrls on videos with stale values
```

Don't run these to test something unless the change needs it:

- `_toolkit/run` (the index action) creates entries from a list of titles.
- `_toolkit/cache/purge-cloudflare` calls the real Cloudflare API for whatever zone the site's env is configured with.
- `_toolkit/run/remove-transform-images` deletes transforms across the site.

## Plugin structure

```
src/
├── Toolkit.php          # Entry point: registers services, events, Twig extension
├── console/controllers/ # Console commands
├── controllers/         # Web controllers
├── events/              # PageViewEvent
├── helpers/             # FileHelper, DataBatcher
├── jobs/                # Queue jobs
├── models/              # Settings, MediaTransform
├── services/            # Cache, ImageTransform, Cloudflare, Analytics, Mailchimp
├── templates/           # CP utility template
├── twigextensions/      # Extensions.php: media, image, and helper Twig functions
└── utilities/           # CacheUtility
```

## Skills

For plugin PHP, use `craftcms` and `craft-php-guidelines`. For deeper work: `craft-debugger` for bugs, `craft-code-reviewer` for review, and `ddev` for the test site.

## Paths

- **Dev root**: `/Users/bru/Sites/`, the parent folder for all projects.
- **Research folder**: `/Users/bru/Sites/research/`, for temporary shallow clones used in plugin audits and pattern research. Delete clones after use.

## Permissions

`.claude/settings.local.json` pre-approves common DDEV, git, and read-only `gh` commands. It is gitignored, so each developer can adjust it locally. If commands are being blocked, check this file first.

## Documentation

- Plugin development: https://craftcms.com/docs/5.x/extend/
- Class reference: https://docs.craftcms.com/api/v5/
- Craft source: `vendor/craftcms/cms/src/`
