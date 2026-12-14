=== Slim Snippets ===
Contributors: chrishajer
Tags: snippets, php, css, javascript, html
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.7.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run PHP, CSS, JavaScript, and HTML snippets without editing functions.php. Lightweight and fast, with no cloud services, upsells, or tracking.

== Description ==

Slim Snippets keeps the parts of a snippets plugin that matter and leaves out the rest.

* **PHP snippets** that run everywhere, only in the admin, only on the front end, or once.
* **CSS, JavaScript, and HTML snippets.** CSS is added to the front-end or admin head, and JavaScript to the front-end head or footer. HTML, such as a tracking code with its tags, is added as is to the front-end head, the start of the body (if the theme supports it), or the footer.
* **Syntax-highlighting editor** (the CodeMirror editor built into WordPress). The mode follows the snippet's scope, and Ctrl+S (Command+S on a Mac) saves.
* **Activation checks.** PHP is syntax-checked and test-run before it is activated. If it throws an error, dies with a fatal error, or declares a function or class that already exists, it stays inactive and the error is shown. So does CSS or JavaScript that starts with an HTML tag, such as `<script>`, and HTML, CSS, or JavaScript that contains PHP, which does not run there.
* **Errors after activation.** If an active snippet throws an error on a later page load, the error is recorded and shown on the snippet.
* **Safe mode.** Stop all snippets with `define( 'SLIM_SNIPPETS_SAFE_MODE', true );` in `wp-config.php`, or stop them for your own requests only by adding `?slim-snippets-safe-mode=1` to any URL while logged in as a user who can manage snippets.
* **Fast.** Active snippets are stored in one autoloaded option, so running them adds no database queries.
* **Title, code, description, tags, and priority** for each snippet.
* **Status on/off toggle** on the snippets list and on the edit screen: click it to activate or deactivate a snippet. Run-once snippets get a Run Once button instead.
* **Duplicate** a snippet from the snippets list. The copy is inactive, with "(Copy)" after its name, and opens for editing.
* **Bulk actions** on the snippets list: Activate, Deactivate, and Export.
* **List views:** All, Active, Inactive, Recently Active (snippets deactivated in the last 7 days), and Trash.
* **Sorting, search, and revisions**, using WordPress functionality.
* **Import and export as JSON** in the same format as Code Snippets, so you can move PHP, CSS, JavaScript, and HTML snippets between the two plugins in either direction. Import several files at once, and choose whether the snippets arrive inactive (the default), keep the status from the file, or are all activated.
* **Migrate from Code Snippets** on the same site with one click: review and choose what will be copied, then Slim Snippets copies it, deactivates the Code Snippets plugin, and keeps active snippets active, except those the FAQ lists. The migration page also lists where Code Snippets shortcodes, blocks, widgets, or functions are used, so you can replace them first.
* **Clean up.** By default, deleting the plugin keeps your snippets. An option on Snippets > Settings deletes all snippets and tags when the plugin is deleted.
* **Updates from GitHub.** New releases update like any other plugin: from the Plugins or Updates screen, or automatically with auto-updates turned on.

No custom database tables. Snippets are stored as a private post type, so the list, trash, search, sorting, and revisions are WordPress's own screens.

Only administrators can manage snippets. On multisite, only super admins can, because snippets run PHP.

If `wp-config.php` sets `DISALLOW_UNFILTERED_HTML` to true, nobody can manage snippets. That setting stops even administrators from adding their own JavaScript, and snippets add JavaScript and PHP. Snippets that are already active keep running.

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

Trashed snippets, shortcode snippets, and Code Snippets conditions are not migrated. A snippet that is already in Slim Snippets (same name and code) is not copied again; if that copy is inactive and the snippet is active in Code Snippets, the copy is activated. HTML snippets for the head, body, and footer are migrated too, and active ones stay active. Run-once snippets are copied inactive, and so are CSS and JavaScript snippets from the free Code Snippets plugin, which does not run them. Snippets that use a condition are copied (and imported) inactive, with a note in their description; add that condition to the snippet before activation. The migration page also lists where a Code Snippets shortcode, block, Elementor widget, or function is used, so you can replace it before the Code Snippets plugin is deactivated and it stops working. Theme and plugin files and settings are not searched, so check those too.

A snippet with a syntax error, one that declares a function or class that already exists, CSS or JavaScript that starts with an HTML tag, or an HTML, CSS, or JavaScript snippet that contains PHP stays inactive and is named in the notice. The Code Snippets plugin and its snippets are not changed or deleted. To switch back, deactivate Slim Snippets first, then reactivate Code Snippets. If the Code Snippets plugin is network-activated on multisite, it is not deactivated and every snippet is copied inactive.

To move snippets from Code Snippets on another site, export them there and import the file:

1. On the other site, in Code Snippets, select the snippets you want to keep and choose the Export bulk action.
2. On this site, go to Snippets > Import / Export, upload the file, and choose the status after import.
3. If you imported them inactive, activate the snippets you want, one at a time or with the Activate bulk action.

If the Code Snippets plugin is already active on this site, use the migration above instead. While the Code Snippets plugin is active, imported snippets are left inactive, so no snippet runs twice.

= Why doesn't my PHP snippet's echo show up? =

PHP snippets run before the page starts, so anything they print is not added to the page, where it would come before `<!DOCTYPE html>` and could break AJAX and REST responses. To print on the page, use a hook such as `wp_footer`.

= A snippet broke my site. What now? =

Add `define( 'SLIM_SNIPPETS_SAFE_MODE', true );` to `wp-config.php`, fix or deactivate the snippet, then remove the line. On a single site, WordPress's recovery mode email also lets you log in with Slim Snippets paused.

= How do I get updates? =

Slim Snippets updates from its releases on GitHub, not from WordPress.org, and shows them on the Plugins and Updates screens like other plugin updates. Update checks go to api.github.com and raw.githubusercontent.com and do not include your site's address. Updates download from github.com. The `Update URI` header stops WordPress.org from offering an unrelated plugin with the same name.

= Can I add snippets with WP-CLI? =

Yes. Snippets are posts of type `slim_snippet`:

`wp post create code.php --post_type=slim_snippet --post_title="My snippet" --post_excerpt="What it does" --meta_input='{"_slim_snippets_scope":"global"}'`

That creates an inactive snippet, even with `--post_status=publish`, and `wp post update` makes an active snippet inactive. Activate snippets on the Snippets screen so they are checked first.

= What happens to my snippets if I delete the plugin? =

By default, they stay in the database, so reinstalling the plugin brings them back. Deleting the plugin removes only its own options. If Delete all snippets and tags when the plugin is deleted is turned on in Snippets > Settings, deleting the plugin also deletes every snippet, including those in the Trash, with its revisions and tags. This cannot be undone, so export your snippets first if you want a copy.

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

= 1.7.3 | 2026-12-06 =
* Updated the Clean up setting so screen readers read its heading.
* Fixed tag notices saying "Item" instead of "Tag".

Older versions are listed in `changelog.txt`.
