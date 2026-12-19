---
name: release
description: Cut a Slim Snippets release - release branch, version bump, changelog, PR, signed zip, GitHub release. Sundays only unless the maintainer says otherwise.
disable-model-invocation: true
---

# Release Slim Snippets

Ask the maintainer before each push, PR, release, and site change. Releases are immutable: once published, the zip can't be replaced, the tag can't move, and a deleted release burns its version number. Check everything before `gh release create`.

If the maintainer's full release checklist is available on this machine (Claude memory names its path), follow it; it adds the pre-release scans and post-release checks. The steps below are the core.

## 1. Release branch

1. Set `NEW` (this version) and `PREV` (`gh release list -L1`). Releases happen on Sunday; on another day, remind the maintainer once, then do what they say.
2. `git switch main && git pull`, then `git switch -c release/$NEW`.
3. Collect the week's changelog lines from the descriptions of the PRs merged since `v$PREV`: `gh pr list --state merged --search "merged:>=$(git log -1 --format=%cs v$PREV)"`.

## 2. Bump and changelog (the last commit on the branch)

1. Set `$NEW` in the plugin header `Version:`, the `SLIM_SNIPPETS_VERSION` constant, and readme.txt `Stable tag`. Check with `git grep -n -E "Version:|SLIM_SNIPPETS_VERSION'|Stable tag" -- slim-snippets.php readme.txt`.
2. Add the entry `= $NEW | YYYY-MM-DD =` to changelog.txt, and replace the previous entry in readme.txt with it (readme.txt keeps only the current release and stays under 10 KB).
3. Follow CLAUDE.md's writing rules: Security, Added, Updated, Fixed, Removed order; a security fix is only `* Added security enhancements.`; short lines; Oxford comma; no Pro mentions.
4. Run `bash scripts/check.sh` (with `SLIM_WP_PATH` set for the self-check).

## 3. Pull request

1. Push `release/$NEW` and open a PR to `main`, ready for review, with the changelog lines in the body.
2. Wait for the required checks (Lint PHP 7.4, Lint PHP 8.5, Self-check) and the other PR scans.
3. The maintainer merges. Then `git switch main && git pull`.

## 4. Build, check, and sign the zip

1. Build from main into a scratch folder outside the repo: `git archive --format=zip --prefix=slim-snippets/ -o "$X/slim-snippets.zip" main`.
2. `unzip -Z1 "$X/slim-snippets.zip"` lists only `slim-snippets/` and the shipped files (admin.php, changelog.txt, icon.svg, LICENSE, readme.txt, slim-snippets.php, uninstall.php, updater.php). `unzip -p "$X/slim-snippets.zip" slim-snippets/slim-snippets.php | grep -m1 Version:` shows `$NEW`.
3. Sign it with the maintainer's signing script (kept outside the repo; macOS asks the maintainer to allow the key). It writes `slim-snippets.zip.sig` and prints "Signature OK". Don't rebuild the zip after signing.
4. **Never publish without the `.sig`.** Sites refuse an update without a valid signature, and a file can't be added to a published release.

## 5. Publish

1. `gh release create v$NEW "$X/slim-snippets.zip" "$X/slim-snippets.zip.sig" --target main --title $NEW --notes "<the changelog bullets>"`.
2. If it fails partway, `gh release list` shows the draft it left; a draft can still be fixed or deleted.
3. `git fetch --tags`, then check that `v$NEW` is on the merge commit and that `gh release view v$NEW` lists both files.
4. Don't update any site unless the maintainer asks.
