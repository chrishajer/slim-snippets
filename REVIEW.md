# Review guide

What counts as a real problem in this plugin, in order of weight:

1. **The update check accepts an unsigned or wrongly signed zip.** `updater.php` must refuse any release whose `slim-snippets.zip.sig` is missing or does not verify. Any path around that check is critical.
2. **Code runs that should not.** An inactive (draft) snippet runs, a snippet runs in the wrong scope, safe mode does not stop the runner, or a user without `slim_snippets_cap()` can save, import, or activate code (including when `DISALLOW_UNFILTERED_HTML` is set).
3. **A site goes down.** A fatal error on activation, update, or uninstall; a snippet error that is not caught and recorded; a broken snippet that stays active.
4. **Snippets are lost or changed.** Import, export, migration from Code Snippets, duplicate, revisions, and uninstall must keep every field.
5. **Missing nonce or capability checks** on any admin action, and output that is not escaped.
6. **PHP 7.4 incompatibility** that `php -l` misses (functions or behavior added after 7.4).
7. **A dev-only file ships.** The release zip is `git archive`; new dev-only paths need `export-ignore` in `.gitattributes`.

Rules for findings:

- Cite the file and line for each finding, and say what input or state triggers it.
- Skip what CI already checks (`php -l` and `tests/check.php`) and pure formatting.
- Changelog and readme lines follow CLAUDE.md's writing rules; flag a line that breaks them.
- Report at most five nits, after the real findings.
