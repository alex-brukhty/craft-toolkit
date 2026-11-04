# Coding Style

Match the code around the change. This plugin has no ECS or PHPStan, and it doesn't follow the stricter Craft plugin conventions, so don't restyle code you aren't otherwise changing.

- `declare(strict_types=1)` is not used in this plugin.
- Docblocks are light. Add `@throws` and `@var` where they help, as existing methods do. Keep the `@property-read` service tags on `Toolkit` up to date.
- Typed properties and return types on new code.
- Early returns over `else`. Curly brackets always.
- New private methods don't need an underscore prefix. The code mixes both styles, so follow the file you are in.
- Read configuration through `Toolkit::getInstance()->getSettings()`.
- `App::env()` and `App::parseEnv()` for environment values, never `getenv()`.
