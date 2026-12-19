# Slim Snippets

A lean code snippets plugin for WordPress. Snippets are the private post type `slim_snippet`; active code is cached in the option `slim_snippets_active` and run at `plugins_loaded` priority 1. PHP 7.4 to 8.5.

## Checks

- `bash scripts/check.sh` lints every PHP file. With `SLIM_WP_PATH=/path/to/wordpress`, it also runs `tests/check.php` on that site, which must have this plugin active. CI runs both (Lint PHP 7.4, Lint PHP 8.5, Self-check), and `main` requires all three.
- Do not install phpcs, WPCS, or Plugin Check anywhere; the maintainer chose not to.

## Workflow

- Branch from an up-to-date `main`: `fix/<N>-short-name` or `feature/<N>-short-name`. `main` takes changes only through a pull request, and every commit must be signed.
- The maintainer files issues and merges pull requests. Draft issue text locally; never merge.
- Releases happen on Sundays only, so the sites that update from GitHub are not updated several times a day. Fix and feature PRs do not bump the version or edit the changelog; put the changelog line in the PR description. The Sunday release PR collects them. A fix for a security issue, or for a bug that breaks sites, can go out on another day, but ask the maintainer first.
- To release, use the `release` skill (`.claude/skills/release/SKILL.md`).
- A security fix gets a generic branch name, commit messages, and PR title, and no public issue.
- Do not update the plugin on any site after a release unless asked.

## Writing rules (changelog.txt, readme.txt, README.md, release notes, UI strings)

- Changelog line order in each entry: Security, Added, Updated, Fixed, Removed.
- A security fix is only ever `* Added security enhancements.`, with no details.
- One short past-tense line per change, with no examples or explanations.
- Use the Oxford comma in lists of three or more.
- Never mention Code Snippets Pro. The Pro migration code stays; only the docs are silent about it.
- The Status column control is an "on/off toggle", never a "switch" (except where it describes what screen readers announce).
- readme.txt holds only the current release's changelog and stays under 10 KB; changelog.txt has every release.
- Bug issue drafts use the Gravity Forms Bug Report headings without QA: Describe the bug, Steps to reproduce, Expected behavior, Proposed solution, Screenshots, Environment, Additional context.
