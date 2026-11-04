# Security

- New web controller actions need `requirePostRequest()` if they change anything, and `requirePermission()` or `requireAdmin()` if they touch protected resources. Logged-in alone isn't enough, because front-end users are logged in too.
- `$allowAnonymous` lists specific actions, never `true` on a new controller. Anonymous endpoints need rate or abuse protection in mind, such as Mailchimp's honeypot.
- Never trust values from anonymous requests when building cache paths, URLs passed to external APIs, or file paths.
- Tokens and API keys (`cloudflareToken`, `ga4MeasurementSecret`, `mailchimpApiKey`) come from site config, normally env vars. Never hardcode, log, or return them in responses.
- All user input goes through query builder parameters, never raw SQL interpolation.
- No secrets in `CLAUDE.md`, committed files, or log output. Don't copy values from a consuming site's `.env` or `config/_toolkit.php` into this repo.
