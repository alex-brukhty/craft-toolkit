# Git Workflow

- Default branch is `master`, and pushing to it reaches consuming sites (see "Release impact" in `CLAUDE.md`). `dev` and `craft-4` also exist. `craft-4` is what `jasmax` installs.
- Commit subjects are short and lowercase, describing the change: `cf cache purge fix`, `clear cache job fix`. Not conventional commits.
- Subject line only for most commits. Add a body only when the why isn't obvious.
- No AI attribution in commit messages. No "Co-Authored-By" lines referencing AI tools.
- Run `php -l` on changed PHP files before committing. Exercise behavior changes in the test site.
- If `composer.json` changes, update `composer.lock` in the same commit.
- All comments, commit messages, and documentation in English.
