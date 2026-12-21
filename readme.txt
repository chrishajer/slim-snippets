=== Slim Snippets ===
Contributors: chrishajer
Tags: snippets, php, css, javascript, html
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run PHP, CSS, JavaScript, and HTML snippets without editing functions.php. Lightweight and fast, with no cloud services, upsells, or tracking.

== Description ==

* **PHP snippets** that run everywhere, only in the admin, only on the front end, or once.
* **CSS, JavaScript, and HTML snippets.** CSS goes in the front-end or admin head, JavaScript in the front-end head or footer, and HTML (such as a tracking code with its tags) is added as is to the front-end head, the start of the body (if the theme supports it), or the footer.
* **Syntax-highlighting editor** (the CodeMirror editor built into WordPress). The mode follows the snippet's scope, and Ctrl+S (Command+S on a Mac) saves.
* **Activation checks.** PHP is syntax-checked and test-run before activation. A snippet stays inactive, with the error shown, if its PHP throws an error, dies with a fatal error, or declares a function or class that already exists; if its CSS or JavaScript starts with an HTML tag such as `<script>`; or if its HTML contains PHP, or its CSS or JavaScript contains a PHP tag such as `<?php`, since PHP does not run there.
* **Errors after activation.** An error on a later page load is recorded and shown on the snippet.
* **Safe mode.** Stop all snippets with `define( 'SLIM_SNIPPETS_SAFE_MODE', true );` in `wp-config.php`, or stop them for your own requests only by adding `?slim-snippets-safe-mode=1` to any URL while logged in as a user who can manage snippets.
* **Fast.** Active snippets are stored in one autoloaded option, so running them adds no database queries.
* **Title, code, description, tags, and priority** for each snippet.
* **Status on/off toggle** on the snippets list and the edit screen. Run-once snippets get a Run Once button instead.
* **Duplicate** a snippet from the snippets list. The copy is inactive, with "(Copy)" after its name, and opens for editing.
* **Bulk actions** on the snippets list: Activate, Deactivate, and Export.
* **List views:** All, Active, Inactive, Recently Active (snippets deactivated in the last 7 days), and Trash.
* **Sorting, search, and revisions**, using WordPress functionality, plus a Sort order screen option for the order the snippets list opens in.
* **Import and export as JSON** in the same format as Code Snippets, so you can move PHP, CSS, JavaScript, and HTML snippets between the two plugins in either direction. Import several files at once, and choose whether the snippets arrive inactive (the default), keep the status from the file, or are all activated.
* **Migrate from Code Snippets** on the same site in one click: choose what to copy, and Slim Snippets copies it, keeps active snippets active (except those the FAQ lists), and deactivates Code Snippets. It also lists where Code Snippets shortcodes, blocks, widgets, or functions are used, so you can replace them first.
* **Clean up.** Deleting the plugin keeps your snippets unless "Delete all snippets and tags when the plugin is deleted" is turned on in Snippets > Settings.
* **Updates from GitHub**, through the Plugins and Updates screens or with auto-updates.

No custom database tables. Snippets are stored as a private post type, so the list, trash, search, sorting, and revisions are WordPress's own screens.

Only administrators can manage snippets. On multisite, only super admins can, because snippets run PHP.

If `wp-config.php` sets `DISALLOW_UNFILTERED_HTML` to true, nobody can manage snippets, because that setting bars even administrators from adding JavaScript. Active snippets keep running.

== Installation ==

1. Download `slim-snippets.zip` from the [latest release](https://github.com/chrishajer/slim-snippets/releases/latest) on GitHub.
2. In WordPress, go to Plugins > Add Plugin > Upload Plugin, choose the zip, and activate the plugin.
3. Go to Snippets > Add Snippet to add your first snippet, or to Snippets > Import / Export to migrate your snippets from the Code Snippets plugin.

== Frequently Asked Questions ==

= How do I move my snippets from Code Snippets? =

If the Code Snippets plugin is active on the same site, Slim Snippets can migrate them for you:

1. Go to Snippets > Import / Export. While the Code Snippets plugin is active, Migrate from Code Snippets is the first section.
2. Review the lists of active, inactive, and trashed snippets and what will happen to each. Every snippet that can be migrated is selected; clear the ones you do not want.
3. Click Migrate Selected Snippets and Deactivate Code Snippets. Slim Snippets copies the selected snippets, deactivates the Code Snippets plugin, and activates the copies of the snippets that were active in Code Snippets, except those listed below.

* **Not migrated:** trashed snippets, shortcode snippets, and Code Snippets conditions.
* **Copied inactive:** run-once snippets; CSS and JavaScript snippets from the free Code Snippets plugin, which does not run them; and snippets that use a condition (also on import), with a note in the description. Add the condition before activating.
* **Already in Slim Snippets** (same name and code): not copied again, but the copy is activated if it is inactive and the original is active.
* **HTML** head, body, and footer snippets migrate, and active ones stay active.
* **Fails a check:** a snippet with a syntax error, one that declares a function or class that already exists, CSS or JavaScript that starts with an HTML tag or contains a PHP tag, or HTML that contains PHP stays inactive and is named in the notice.
* **Network-activated Code Snippets (multisite):** the plugin is not deactivated, and every snippet is copied inactive.

The migration page lists where a Code Snippets shortcode, block, Elementor widget, or function is used, so you can replace it before Code Snippets is deactivated. Theme and plugin files and settings are not searched, so check those too.

The Code Snippets plugin and its snippets are not changed or deleted. To switch back, deactivate Slim Snippets first, then reactivate Code Snippets.

To move snippets from Code Snippets on another site, export them there and import the file:

1. On the other site, in Code Snippets, select the snippets you want to keep and choose the Export bulk action.
2. On this site, go to Snippets > Import / Export, upload the file, and choose the status after import.
3. If you imported them inactive, activate the snippets you want, one at a time or with the Activate bulk action.

A snippet with the same name and code as an active or inactive snippet in Slim Snippets is skipped, so importing a file again adds no copies.

If the Code Snippets plugin is active on this site, use the migration above instead. While it is active, imported snippets stay inactive, so no snippet runs twice.

= Why doesn't my PHP snippet's echo show up? =

PHP snippets run before the page starts, so anything they print is not added to the page, where it would come before `<!DOCTYPE html>` and could break AJAX and REST responses. To print on the page, use a hook such as `wp_footer`.

= A snippet broke my site. What now? =

Add `define( 'SLIM_SNIPPETS_SAFE_MODE', true );` to `wp-config.php`, fix or deactivate the snippet, then remove the line. On a single site, WordPress's recovery mode email also lets you log in with Slim Snippets paused.

= How do I get updates? =

Slim Snippets updates from its releases on GitHub, not from WordPress.org. Update checks go to api.github.com and raw.githubusercontent.com without your site's address, and downloads come from github.com. The `Update URI` header stops WordPress.org from offering an unrelated plugin with the same name. An update whose zip does not match its release's signature is refused while Slim Snippets is active. A zip you upload yourself is not checked.

= Can I add snippets with WP-CLI? =

Yes. Snippets are posts of type `slim_snippet`:

`wp post create code.php --post_type=slim_snippet --post_title="My snippet" --post_excerpt="What it does" --meta_input='{"_slim_snippets_scope":"global"}'`

That creates an inactive snippet, even with `--post_status=publish`, and `wp post update` makes an active snippet inactive. Activate snippets on the Snippets screen so they are checked first.

= What happens to my snippets if I delete the plugin? =

By default, they stay in the database, so reinstalling the plugin brings them back. Only the plugin's options and each user's Sort order screen option are removed. If "Delete all snippets and tags when the plugin is deleted" is turned on in Snippets > Settings, deleting the plugin also permanently deletes every snippet, including those in the Trash, with its revisions and tags. Export your snippets first if you want a copy.

== Credits ==

Slim Snippets is an independent plugin and copies no code, but it owes these ideas to [Code Snippets](https://wordpress.org/plugins/code-snippets/) (GPL-2.0-or-later):

* the JSON export format, used so files work in both plugins;
* the scope names;
* running snippets with `eval()` and output buffering on `plugins_loaded` at priority 1;
* skipping the snippet that is being saved, so testing it again cannot declare its functions twice;
* the single-use scope;
* a safe-mode constant and URL parameter, and keeping that parameter on admin links.

Thank you to the Code Snippets authors.

== Changelog ==

= 1.9.0 | 2026-12-21 =
* Added security enhancements.
* Added a Sort order screen option to the snippets list.
* Updated the code editor to load sooner.
* Fixed importing blank or invalid snippet fields.
* Fixed importing a file again adding copies of existing snippets.
* Fixed the import notice not naming a file that did not upload.
* Fixed snippet names losing text when imported or migrated.
* Fixed an update being offered when its requirements could not be read.

Older versions are listed in `changelog.txt`.
