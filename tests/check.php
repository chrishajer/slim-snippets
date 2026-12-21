<?php
/**
 * Self-check for Slim Snippets. Creates snippets, checks the activation gate,
 * the runner index and import/export, then deletes everything it made (on
 * shutdown, so a fatal error mid-run still cleans up).
 *
 * Run on a test site with the plugin active:
 *   wp eval-file tests/check.php --user=<admin>
 *
 * @package Slim_Snippets
 */

// Dev-only script, not shipped in release zips.
// phpcs:disable WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Security.EscapeOutput, WordPress.Arrays.ArrayDeclarationSpacing, Generic.Formatting.MultipleStatementAlignment, WordPress.Arrays.MultipleStatementAlignment

require_once dirname( SLIM_SNIPPETS_FILE ) . '/admin.php';

$slim_made    = array();
$slim_cs_rows = array(); // Rows added to Code Snippets' tables: array( table, id ).
$slim_users   = array();
$slim_fail    = 0;
$slim_admin   = get_current_user_id();
$slim_done    = false;

// Delete everything this script made, even if a check dies with a fatal error.
register_shutdown_function(
	function () use ( &$slim_made, &$slim_cs_rows, &$slim_users, $slim_admin, &$slim_done ) {
		global $wpdb;
		// A check that exits (Export sends a file) or dies never reaches the end.
		if ( ! $slim_done ) {
			echo "\nFAILED: the self-check ended early\n";
		}
		// Users are only made after wp-admin/includes/admin.php is loaded.
		foreach ( $slim_users as $id ) {
			is_multisite() ? wpmu_delete_user( $id ) : wp_delete_user( $id );
		}
		foreach ( $slim_cs_rows as list( $table, $id ) ) {
			$wpdb->delete( $table, array( 'id' => $id ) );
		}
		foreach ( $slim_made as $id ) {
			wp_delete_post( $id, true );
		}
		delete_transient( 'slim_snippets_notices_' . $slim_admin );
		slim_snippets_rebuild();
		foreach ( array( 'alpha', 'beta', 'One', 'Two', 'slim check count' ) as $name ) {
			$term = get_term_by( 'name', $name, 'slim_snippet_tag' );
			if ( $term && 0 === (int) $term->count ) {
				wp_delete_term( $term->term_id, 'slim_snippet_tag' );
			}
		}
	}
);

$check = function ( $ok, $label ) use ( &$slim_fail ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$slim_fail += $ok ? 0 : 1;
};

$make = function ( $code, $scope = 'global', $extra = array() ) use ( &$slim_made ) {
	$id          = wp_insert_post(
		wp_slash(
			array_merge(
				array(
					'post_type'    => 'slim_snippet',
					'post_status'  => 'draft',
					'post_title'   => 'slim check',
					'post_content' => $code,
					'meta_input'   => array( '_slim_snippets_scope' => $scope ),
				),
				$extra
			)
		)
	);
	$slim_made[] = $id;
	return $id;
};

$latest = function () {
	return (int) get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => 'any', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids' ) )[0];
};

$in_index = function ( $id ) {
	return in_array( $id, wp_list_pluck( (array) get_option( 'slim_snippets_active' ), 0 ), true );
};

// 1. Syntax error: not activated, error names the snippet line.
$id = $make( "add_filter( 'slim_check', '__return_true' );\nadd_filter( 'x' " );
list( $state, $text ) = slim_snippets_activate( $id );
$check( 'error' === $state && 'draft' === get_post_status( $id ) && false !== strpos( $text, 'snippet line' ), "syntax error blocks activation ($text)" );

// 2. Top-level throw: not activated.
$id = $make( "throw new RuntimeException( 'boom' );" );
list( $state, $text ) = slim_snippets_activate( $id );
$check( 'error' === $state && false !== strpos( $text, 'boom' ) && get_post_meta( $id, '_slim_snippets_error', true ), "throw blocks activation ($text)" );

// 3. Good snippet: active and indexed; deactivate removes it and stamps the time.
$good = $make( "<?php\nadd_filter( 'slim_check', '__return_true' );\n?>\n", 'global', array( 'post_excerpt' => 'Check <b>desc</b>', 'menu_order' => 7 ) );
wp_set_post_terms( $good, array( 'alpha', 'beta' ), 'slim_snippet_tag' );
$check( 0 === strpos( get_post_field( 'post_content', $good ), 'add_filter' ) && false === strpos( get_post_field( 'post_content', $good ), '?>' ), 'php open and close tags stripped' );
list( $state ) = slim_snippets_activate( $good );
$check( 'ok' === $state && 'publish' === get_post_status( $good ) && $in_index( $good ), 'good snippet activates and is indexed' );
slim_snippets_set_status( $good, 'draft' );
$check( ! $in_index( $good ) && get_post_meta( $good, '_slim_snippets_deactivated', true ), 'deactivate unindexes and stamps time' );
slim_snippets_activate( $good );

// 4. Publishing bad PHP directly (as WP-CLI would) is forced to draft.
$id = $make( 'this is not php', 'global', array( 'post_status' => 'publish' ) );
$check( 'draft' === get_post_status( $id ), 'direct publish of bad code forced to draft' );
$check( 10 === (int) get_post_field( 'menu_order', $id ), 'new snippet without a priority defaults to 10' );

// 5. Code survives kses-style filters byte for byte.
$code = "\$a = '<script>alert(1)</script>' . \"\\n\" . '<a href=\"x\" target=\"_blank\">';";
$id   = $make( $code );
$check( get_post_field( 'post_content', $id ) === $code, 'code saved raw' );

// 6. Single-use runs once and stays inactive.
$id = $make( "echo 'ran-once';", 'single-use' );
list( $state, $text ) = slim_snippets_activate( $id );
$check( 'ran' === $state && 'ran-once' === $text && 'draft' === get_post_status( $id ), 'single-use ran and stayed inactive' );

// 7. CSS is not linted as PHP and is indexed with its scope; priority orders the index.
$css   = $make( 'body { outline: 0; }', 'site-css', array( 'menu_order' => 3 ) );
$late  = $make( '// late', 'global', array( 'menu_order' => 20 ) );
list( $state ) = slim_snippets_activate( $css );
slim_snippets_activate( $late );
$ids   = wp_list_pluck( (array) get_option( 'slim_snippets_active' ), 0 );
$check( 'ok' === $state && array_search( $css, $ids, true ) < array_search( $good, $ids, true ) && array_search( $good, $ids, true ) < array_search( $late, $ids, true ), 'CSS activates; index sorted by priority' );

// 8. Runner keeps a snippet that throws at load time active and records the
// error, so a visitor cannot switch it off. Only this snippet
// runs: the site's own active snippets already ran when WordPress loaded.
$bad      = $make( "throw new LogicException( 'late boom' );" );
$only_bad = function () use ( $bad ) {
	return array( array( $bad, 'global', "throw new LogicException( 'late boom' );" ) );
};
slim_snippets_set_status( $bad, 'publish' );
add_filter( 'pre_option_slim_snippets_active', $only_bad );
slim_snippets_run();
remove_filter( 'pre_option_slim_snippets_active', $only_bad );
$check( 'publish' === get_post_status( $bad ) && false !== strpos( get_post_meta( $bad, '_slim_snippets_error', true ), 'late boom' ), 'runner keeps throwing snippet active, records error' );
slim_snippets_set_status( $bad, 'draft' );

// 9. Export then import round-trips every field; an active snippet comes back inactive.
$export = slim_snippets_export_data( array( $good ) );
list( $state ) = slim_snippets_import_snippet( $export['snippets'][0] );
$copy   = $latest();
$slim_made[] = $copy;
$again  = slim_snippets_export_data( array( $copy ) )['snippets'][0];
$fields = array( 'name', 'desc', 'code', 'tags', 'scope', 'priority' );
$check(
	'imported' === $state && true === $export['snippets'][0]['active'] && false === $again['active'] && ! $in_index( $copy )
	&& array_intersect_key( $again, array_flip( $fields ) ) === array_intersect_key( $export['snippets'][0], array_flip( $fields ) ),
	'export/import round trip; import is inactive'
);

// 10. Code Snippets export: default fields omitted, unsupported and trashed skipped.
$cs = json_decode(
	'{"generator":"Code Snippets v3.9.6","date_created":"2026-07-16 01:37","snippets":[
		{"id":109,"name":"CS sample","desc":"<p>From Code Snippets.</p>","code":"add_filter( \'slim_check_cs\', \'__return_true\' );","tags":["One","Two"],"active":true,"modified":"2026-07-16 02:05:00","revision":"3"},
		{"id":110,"name":"Shortcode","code":"<p>hi</p>","scope":"content"},
		{"id":111,"name":"Old","code":"// old","trashed":true}
	]}',
	true
);
$states = array();
foreach ( $cs['snippets'] as $snippet ) {
	$states[] = slim_snippets_import_snippet( $snippet, true )[0];
}
$cs_id       = $latest();
$slim_made[] = $cs_id;
$got         = slim_snippets_export_data( array( $cs_id ) )['snippets'][0];
$check(
	array( 'imported', 'skipped', 'skipped' ) === $states
	&& 'CS sample' === $got['name'] && 'From Code Snippets.' === $got['desc']
	&& array( 'One', 'Two' ) === $got['tags'] && 'global' === $got['scope'] && 10 === $got['priority']
	&& false === $got['active'] && ! $in_index( $cs_id ) && ! has_filter( 'slim_check_cs' ),
	'Code Snippets import maps fields and defaults, stays inactive, does not run'
);

// 11. Code Snippets description HTML becomes plain text; link URLs are kept.
$html = "<p>Use the <code>gform_x</code> filter &amp; more&nbsp;here.<br />Second line.</p>\n"
	. "<p>See <a href=\"https://example.com/a\">the docs</a> and <a href='https://example.com/b'>https://example.com/b</a>.</p>"
	. '<ul><li>One</li><li><strong>Two</strong></li></ul><p>It&#8217;s &lt;head&gt; time.</p>';
$want = "Use the gform_x filter & more here.\nSecond line.\n\n"
	. "See the docs (https://example.com/a) and https://example.com/b.\n\n"
	. "- One\n- Two\n\nIt\u{2019}s <head> time.";
$text = slim_snippets_html_to_text( $html );
$check( $want === $text, 'description HTML converted to text: ' . wp_json_encode( $text ) );
$check( '' === slim_snippets_html_to_text( '' ) && 'Plain text.' === slim_snippets_html_to_text( 'Plain text.' ), 'empty and plain descriptions unchanged' );
$text = slim_snippets_html_to_text( "Clear the rg_gforms_license_info_<key> cache.\n\nUse <b>bold</b> <pre-wrap> <limit> <li class=\"x\">as-is." );
$check( "Clear the rg_gforms_license_info_<key> cache.\n\nUse bold <pre-wrap> <limit>\n- as-is." === $text, 'typed placeholders kept, only formatting tags stripped: ' . wp_json_encode( $text ) );
$cases = array(
	"<p>Code:</p>\n<pre>if (x) {\n    y();\n}</pre>"                                         => "Code:\n\nif (x) {\n    y();\n}",
	"Steps:<ul>\n<li>a</li>\n<li>b</li>\n</ul>"                                                => "Steps:\n- a\n- b",
	'<ol><li>one<ul><li>sub</li></ul></li><li>two</li></ol>'                                   => "- one\n- sub\n- two",
	'a<hr />b<!-- more --><div>c</div>'                                                        => "a\n\nb\n\nc",
	'<table><tr><td>a</td><td>b</td></tr><tr><td>c</td></tr></table><p><small>x</small></p>' => "a b\nc\n\nx",
	'<a href="https://x.test/1" data-href="y">one</a> <a href=https://x.test/2>two</a>'      => 'one (https://x.test/1) two (https://x.test/2)',
	'<a href="https://x.test/b">x.test/b</a> <a href="https://x.test/">opt_<key></a>'         => 'https://x.test/b opt_<key> (https://x.test/)',
	"Intro\n\n<ul>\n<li>a</li>\n</ul>\n\nMore"                                               => "Intro\n\n- a\n\nMore",
	'<ul><li><p>a</p></li><li><p>b</p></li></ul>'                                              => "- a\n\n- b",
);
foreach ( $cases as $in => $want ) {
	$text = slim_snippets_html_to_text( $in );
	$check( $want === $text, 'converts ' . wp_json_encode( $in ) . ': ' . wp_json_encode( $text ) );
}

// 12. The edit screen escapes code and description exactly once, with the visual editor on or off.
$edit_id = $make( 'echo "a < b && c";', 'global', array( 'post_excerpt' => 'x < y & "z"' ) );
$edit_ok = true;
foreach ( array( '__return_true', '__return_false' ) as $rich ) {
	add_filter( 'user_can_richedit', $rich, 99 );
	clean_post_cache( $edit_id );
	ob_start();
	do_action( 'edit_form_after_title', get_post( $edit_id, OBJECT, 'edit' ) );
	$edit_html = ob_get_clean();
	remove_filter( 'user_can_richedit', $rich, 99 );
	$edit_ok = $edit_ok
		&& false !== strpos( $edit_html, '>' . esc_textarea( 'echo "a < b && c";' ) . '</textarea>' )
		&& false !== strpos( $edit_html, '>' . esc_textarea( 'x < y & "z"' ) . '</textarea>' );
}
$check( $edit_ok, 'editor textareas escaped once (visual editor on and off)' );

// 13. Add Snippet (post-new.php) shows the default content and description.
require_once ABSPATH . 'wp-admin/includes/post.php';
$fill = function () {
	return 'echo "pre & filled";';
};
add_filter( 'default_content', $fill );
add_filter( 'default_excerpt', $fill );
$new_post = get_default_post_to_edit( 'slim_snippet', true );
remove_filter( 'default_content', $fill );
remove_filter( 'default_excerpt', $fill );
$slim_made[] = $new_post->ID;
ob_start();
do_action( 'edit_form_after_title', $new_post );
$new_html = ob_get_clean();
$check( 2 === substr_count( $new_html, '>' . esc_textarea( 'echo "pre & filled";' ) . '</textarea>' ), 'new snippet shows default content and description' );

// 14. Descriptions are saved as typed even when kses filters posts (DISALLOW_UNFILTERED_HTML).
kses_init_filters();
slim_snippets_import_snippet( array( 'name' => 'kses', 'desc' => '<p>It&#8217;s &lt;head&gt; time, clear option_&lt;key&gt;</p>', 'code' => '// kses' ), true );
kses_init();
$kses_id     = $latest();
$slim_made[] = $kses_id;
$check( "It\u{2019}s <head> time, clear option_<key>" === get_post_field( 'post_excerpt', $kses_id ), 'kses does not strip the description: ' . wp_json_encode( get_post_field( 'post_excerpt', $kses_id ) ) );

// 15. Revisions keep the raw code and description too, so restoring one is safe under kses.
$rev_id = $make( "echo '<b>x</b>';", 'global', array( 'post_excerpt' => 'old' ) );
kses_init_filters();
wp_update_post( wp_slash( array( 'ID' => $rev_id, 'post_excerpt' => 'new option_<key>' ) ) );
kses_init();
$rev = current( wp_get_post_revisions( $rev_id ) );
$check( $rev && "echo '<b>x</b>';" === $rev->post_content && 'new option_<key>' === $rev->post_excerpt, 'revisions keep raw code and description: ' . wp_json_encode( $rev ? array( $rev->post_content, $rev->post_excerpt ) : null ) );

// 16. On a utf8mb3 column, emoji in the description become entities, as core does.
$utf8 = function ( $charset, $table, $column ) {
	return 'post_excerpt' === $column ? 'utf8' : $charset;
};
add_filter( 'pre_get_col_charset', $utf8, 10, 3 );
$emoji_id = $make( '// emoji', 'global', array( 'post_excerpt' => "Party \u{1F389}" ) );
remove_filter( 'pre_get_col_charset', $utf8, 10 );
$check( 'Party &#x1f389;' === get_post_field( 'post_excerpt', $emoji_id ), 'utf8mb3 description stores emoji as entities: ' . wp_json_encode( get_post_field( 'post_excerpt', $emoji_id ) ) );

// 17. Skip notes name the snippet.
$skip = slim_snippets_import_snippet( array( 'name' => 'My shortcode', 'code' => '<p>x</p>', 'scope' => 'content' ) );
$check( 'skipped' === $skip[0] && 0 === strpos( $skip[1], '"My shortcode": unsupported scope "content"' ), 'skip note names the snippet: ' . $skip[1] );

// 18. Import status: inactive, keep the file's status, or active. Run-once
// snippets never run; broken ones stay inactive with a note.
$file = array(
	'generator' => 'Code Snippets v3.9.6',
	'snippets'  => array(
		array( 'name' => 'imp on', 'code' => "add_filter( 'slim_imp_on', '__return_true' );", 'active' => true ),
		array( 'name' => 'imp off', 'code' => '// off' ),
		array( 'name' => 'imp once', 'code' => "echo 'imp-once-ran';", 'scope' => 'single-use', 'active' => true ),
		array( 'name' => 'imp trashed', 'code' => '// trashed', 'trashed' => true ),
		array( 'name' => 'imp broken', 'code' => 'this is not php', 'active' => true ),
	),
);
// Counts: active, inactive, left inactive by an error, in the Trash, skipped.
$want = array(
	'inactive' => array( 0, 4, 0, 0, 1 ),
	'keep'     => array( 1, 2, 1, 1, 0 ),
	'active'   => array( 2, 1, 1, 0, 1 ),
);
foreach ( $want as $mode => $expect ) {
	$before = $latest();
	ob_start();
	list( $counts, $notes ) = slim_snippets_import_files( array( array( 'snippets.json', $file ), array( 'other.json', array( 'nope' => 1 ) ) ), $mode );
	$out = ob_get_clean();
	// Deleted before the next mode, which would skip them as already here.
	foreach ( get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => array( 'publish', 'draft', 'trash' ), 'numberposts' => -1, 'fields' => 'ids' ) ) as $new_id ) {
		if ( $new_id > $before ) {
			wp_delete_post( $new_id, true );
		}
	}
	slim_snippets_rebuild();
	$got    = array( $counts['active'], $counts['inactive'], $counts['failed'], $counts['trash'], $counts['skipped'] - 1 );
	$broken = 'inactive' !== $mode && preg_grep( '/^"imp broken" left inactive: /', $notes );
	$check(
		$expect === $got && '' === $out && ( 'inactive' === $mode || $broken ) && in_array( '"other.json" is not a snippets export.', $notes, true ),
		"import status '$mode': " . wp_json_encode( $got ) . ' ' . wp_json_encode( $notes )
	);
}

// 19. A function or class declared twice is caught before the test run, also
// against an active snippet that does not run on this screen.
$fn1 = $make( 'function slim_check_dupe_fn() { return 1; }' );
$fn2 = $make( 'function slim_check_dupe_fn() { return 2; }' );
$grd = $make( "if ( ! function_exists( 'slim_check_dupe_fn' ) ) {\n\tfunction slim_check_dupe_fn() { return 3; }\n}\n\$a = stdClass::class;\n\$b = new class() {};\n\$c = function () {};\nclass Slim_Check_Class_A { function slim_check_dupe_fn() {} }" );
$fe1 = $make( 'function &slim_check_fe_fn() { static $v = 1; return $v; }', 'front-end' );
$fe2 = $make( 'function slim_check_fe_fn() {}' );
$ns1 = $make( "namespace SlimCheck;\nclass Dupe {}" );
$ns2 = $make( "namespace SlimCheck;\nclass Dupe {}" );
slim_snippets_set_status( $fe1, 'publish' ); // Active, but front-end code never ran here.
$r = array_map(
	function ( $id ) {
		return slim_snippets_activate( $id );
	},
	array( $fn1, $fn2, $grd, $fe2, $ns1, $ns2 )
);
$check(
	'ok' === $r[0][0] && 'error' === $r[1][0] && false !== strpos( $r[1][1], 'Cannot redeclare function slim_check_dupe_fn()' )
	&& 'ok' === $r[2][0] && 'error' === $r[3][0] && false !== strpos( $r[3][1], 'function slim_check_fe_fn()' )
	&& 'ok' === $r[4][0] && 'error' === $r[5][0] && false !== strpos( $r[5][1], 'class SlimCheck\\Dupe' ),
	'redeclared functions and classes blocked: ' . wp_json_encode( wp_list_pluck( $r, 1 ) )
);

// 20. The Snippet box takes the Publish box's place (Screen Options cannot hide it), and there is no Slug box.
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
set_current_screen( 'slim_snippet' );
register_and_do_post_meta_boxes( get_post( $edit_id ) );
$boxes = $GLOBALS['wp_meta_boxes']['slim_snippet'];
$check(
	isset( $boxes['side']['high']['submitdiv']['callback'] ) && 'slim_snippets_box' === $boxes['side']['high']['submitdiv']['callback']
	&& ! isset( $boxes['side']['core']['submitdiv'] ) && empty( $boxes['normal']['core']['slugdiv'] ),
	'Snippet box replaces the Publish box; no Slug box'
);

// 21. Code Snippets migration: an inactive copy already here is activated, not
// skipped; duplicates in Code Snippets are copied once, from the active one
// if either is, so it has the checkbox in the Active table;
// copies that redeclare an active snippet or an earlier copy stay inactive.
$cs_row = function ( $name, $code, $active ) {
	return array( 'name' => $name, 'description' => '', 'code' => $code, 'tags' => '', 'scope' => 'global', 'priority' => 10, 'active' => $active, 'condition_id' => 0 );
};
$cs_old  = $make( '// cs old', 'global', array( 'post_title' => 'cs old' ) );
$cs_live = $make( '// cs live', 'global', array( 'post_title' => 'cs live' ) );
$make( "// a\n// b", 'global', array( 'post_title' => 'cs crlf' ) );
slim_snippets_set_status( $cs_live, 'publish' );
$plan = slim_snippets_cs_plan(
	array(
		$cs_row( 'cs old', '// cs old', 1 ),
		$cs_row( 'cs twin', '// twin', 0 ),
		$cs_row( 'cs twin', '// twin', 1 ),
		$cs_row( 'cs live', '// cs live', 1 ),
		$cs_row( 'cs crlf', "// a\r\n// b\r\n", 1 ),
	)
);
$check(
	$cs_old === $plan[0]['existing'] && 'active' === $plan[0]['result']
	&& 'skip' === $plan[1]['result'] && 'active' === $plan[2]['result']
	&& 'skip' === $plan[3]['result'] && 'already in Slim Snippets' === $plan[3]['note']
	&& 0 < $plan[4]['existing'],
	'migration plan: ' . wp_json_encode( array_map( fn( $i ) => array( $i['result'], $i['note'], $i['existing'] ), $plan ) )
);
$taken = $make( 'function slim_check_cs_taken() {}' );
slim_snippets_set_status( $taken, 'publish' );
$cs = array(
	$make( 'function slim_check_cs_taken() {}' ),
	$make( 'function slim_check_cs_new() {}' ),
	$make( 'function slim_check_cs_new() {}' ),
	$make( 'this is not php' ),
	$make( 'body { color: red; }', 'site-css' ),
);
$errors = array_values( slim_snippets_cs_check( $cs ) );
$check(
	false !== strpos( $errors[0], 'Cannot redeclare function slim_check_cs_taken()' ) && '' === $errors[1]
	&& false !== strpos( $errors[2], 'Cannot redeclare function slim_check_cs_new()' ) && '' !== $errors[3] && '' === $errors[4],
	'migration copies checked for redeclaring: ' . wp_json_encode( $errors )
);

// 22. Updater: the latest release and its zip are offered (also when not newer,
// so WordPress shows the auto-updates toggle), with the readme.txt versions
// ("Tested up to: 7.1" is sent as 7.1.999, and View details shows the site's
// 7.1.x); another plugin's github.com
// update, a zip from anywhere else and a failed request are ignored. On a
// pre-release such as 7.2-RC5, the version is compared without the -RC5 part.
$slim_wp     = preg_replace( '/-.*$/', '', get_bloginfo( 'version' ) );
$slim_branch = implode( '.', array_slice( explode( '.', $slim_wp ), 0, 2 ) );
$slim_readme = "=== Slim Snippets ===\nTested up to: $slim_branch\nRequires at least: 6.0\nRequires PHP: 7.4\n\n"
	. "== Description ==\n\nA **bold** `<b>**x**</b>` [link](https://example.com/?a=1&b=2) [no](javascript:alert(1)).\n\n* one\n* two\n\n"
	. "== Frequently Asked Questions ==\n\n= Q <i>? =\n\n1. step\n2. next\n\n== Changelog ==\n\n= 9.0.0 =\n\n* old\n\n== Credits ==\n\nThanks.\n";
$slim_github = null;
$mock        = function ( $pre, $args, $url ) use ( &$slim_github, $slim_readme ) {
	if ( 'https://raw.githubusercontent.com/chrishajer/slim-snippets/v9.0.0/readme.txt' === $url ) {
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => $slim_readme, 'headers' => array(), 'cookies' => array() );
	}
	return false === strpos( $url, 'api.github.com/repos/chrishajer/slim-snippets/releases/latest' ) ? $pre : $slim_github;
};
$release     = function ( $zip ) {
	$body = array(
		'tag_name'     => 'v9.0.0',
		'body_html'    => '<p>notes</p>',
		'published_at' => '2026-12-06T18:00:00Z',
		'assets'       => array( array( 'name' => 'slim-snippets.zip', 'browser_download_url' => $zip ) ),
	);
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( $body ), 'headers' => array(), 'cookies' => array() );
};
add_filter( 'pre_http_request', $mock, 10, 3 );
$mine        = plugin_basename( SLIM_SNIPPETS_FILE );
$zip         = 'https://github.com/chrishajer/slim-snippets/releases/download/v9.0.0/slim-snippets.zip';
$slim_github = $release( $zip );
$up          = apply_filters( 'update_plugins_github.com', false, array(), $mine, array() );
$info        = slim_snippets_update_details( false, 'plugin_information', (object) array( 'slug' => 'slim-snippets' ) );
$other       = slim_snippets_update_check( false, array(), 'other/other.php' );
$slim_github = $release( 'https://example.com/slim-snippets.zip' );
$foreign     = slim_snippets_update_check( false, array(), $mine );
$slim_github = new WP_Error( 'http_request_failed', 'down' );
$down        = slim_snippets_update_check( false, array(), $mine );
$down_info   = slim_snippets_update_details( false, 'plugin_information', (object) array( 'slug' => 'slim-snippets' ) );
remove_filter( 'pre_http_request', $mock, 10 );
$check(
	is_array( $up ) && '9.0.0' === $up['version'] && $zip === $up['package']
	&& "$slim_branch.999" === $up['tested'] && '6.0' === $up['requires'] && '7.4' === $up['requires_php']
	&& '9.0.0' === $info->version && $slim_wp === $info->tested && '<p>notes</p>' === $info->sections['changelog']
	&& false === $other && false === $foreign && false === $down && is_wp_error( $down_info ),
	'updater: ' . wp_json_encode( array( $up, $other, $foreign, $down ) )
);

// 51. View details has a tab for each readme.txt section, in readme order, with
// the release notes as Changelog, and the release date. The readme is escaped
// (also inside backticks), and only https links are made, which say they
// open in a new tab.
$want = array(
	'description' => '<p>A <strong>bold</strong> <code>&lt;b&gt;**x**&lt;/b&gt;</code> <a href="https://example.com/?a=1&amp;b=2" target="_blank">link<span class="screen-reader-text"> (opens in a new tab)</span></a> [no](javascript:alert(1)).</p><ul><li>one</li><li>two</li></ul>',
	'faq'         => '<h4>Q &lt;i&gt;?</h4><ol><li>step</li><li>next</li></ol>',
	'credits'     => '<p>Thanks.</p>',
	'changelog'   => '<p>notes</p>',
);
$check(
	$want === $info->sections && '2026-12-06T18:00:00Z' === $info->last_updated,
	'details tabs from readme: ' . wp_json_encode( array( $info->sections, $info->last_updated ) )
);

// 54. The real readme.txt shows correctly in View details: every "= Heading ="
// line becomes a heading and every list line one item. The converter needs a
// blank line after each heading and one line per list item, so this fails a
// release whose readme the window would show wrong. A readme with a heading
// followed directly by text, or a wrapped list item, must fail.
$readme_ok   = function ( $readme ) {
	$body = strstr( $readme, '== Changelog ==', true );
	$body = false === $body ? $readme : $body;
	$html = implode( '', slim_snippets_readme_sections( $body ) );
	return preg_match_all( '/^=\s*[^=].*=\s*$/m', $body ) === substr_count( $html, '<h4>' )
		&& preg_match_all( '/^\s*(?:\*|\d+\.) /m', $body ) === substr_count( $html, '<li>' );
};
$real_readme = (string) file_get_contents( dirname( SLIM_SNIPPETS_FILE ) . '/readme.txt' );
$real_keys   = array_keys( slim_snippets_readme_sections( $real_readme ) );
$bad_readmes = array(
	"== FAQ ==\n\n= Question? =\nAnswer.\n",
	"== Description ==\n\n* one item that\n  wraps to a second line\n* two\n",
);
$check(
	$readme_ok( $real_readme ) && array( 'description', 'installation', 'faq', 'credits' ) === $real_keys
	&& array() === array_filter( $bad_readmes, $readme_ok ),
	'readme.txt headings and lists show correctly in View details: ' . wp_json_encode( array( $readme_ok( $real_readme ), $real_keys ) )
);

// 38. "Tested up to: 7.1" is sent as 7.1.999. Dashboard > Updates compares it
// with the site's version without -RC1 (7.1.6) and with the offered core update:
// 7.1.7 is tested, 7.2-RC1 is not. View details shows 7.1.6, which the window
// compares with 7.1.6-RC1.
$slim_real_wp          = $GLOBALS['wp_version'];
$GLOBALS['wp_version'] = '7.1.6-RC1';
$rc_mock               = function ( $pre, $args, $url ) use ( $release, $zip ) {
	if ( 'https://raw.githubusercontent.com/chrishajer/slim-snippets/v9.0.0/readme.txt' === $url ) {
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => "Tested up to: 7.1\n", 'headers' => array(), 'cookies' => array() );
	}
	return false === strpos( $url, 'api.github.com/repos/chrishajer/slim-snippets/releases/latest' ) ? $pre : $release( $zip );
};
add_filter( 'pre_http_request', $rc_mock, 10, 3 );
$rc_up   = slim_snippets_update_check( false, array(), $mine );
$rc_info = slim_snippets_update_details( false, 'plugin_information', (object) array( 'slug' => 'slim-snippets' ) );
remove_filter( 'pre_http_request', $rc_mock, 10 );
$GLOBALS['wp_version'] = $slim_real_wp;
$check(
	is_array( $rc_up ) && '7.1.999' === $rc_up['tested'] && version_compare( $rc_up['tested'], '7.1.6', '>=' )
	&& version_compare( $rc_up['tested'], '7.1.7', '>=' ) && ! version_compare( $rc_up['tested'], '7.2-RC1', '>=' )
	&& '7.1.6' === $rc_info->tested && version_compare( '7.1.6-RC1', $rc_info->tested, '<=' ),
	'tested up to 7.1 covers 7.1.x only: ' . wp_json_encode( array( $rc_up, $rc_info->tested ) )
);

// 23. Only the activation checks make a snippet active. Publishing or
// scheduling good code with wp_insert_post() (the WordPress importer, WP-CLI),
// changing an active snippet's code with wp_update_post() (another plugin) and
// restoring a revision all leave the snippet inactive and out of the index.
// Tools > Export leaves snippets out.
$gate_new    = $make( '// gate new', 'global', array( 'post_status' => 'publish' ) );
$gate_future = $make( '// gate future', 'global', array( 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
$gate_live   = $make( '// gate live' );
slim_snippets_activate( $gate_live );
$gate_was    = get_post_status( $gate_live );
wp_update_post( array( 'ID' => $gate_live, 'post_content' => '// gate changed' ) );
$gate_edited = get_post_status( $gate_live );
slim_snippets_activate( $gate_live );
$gate_revs   = wp_get_post_revisions( $gate_live );
$gate_rev    = $gate_revs ? reset( $gate_revs ) : null;
if ( $gate_rev ) {
	wp_restore_post_revision( $gate_rev->ID );
}
$check(
	'draft' === get_post_status( $gate_new ) && 'draft' === get_post_status( $gate_future )
	&& 'publish' === $gate_was && 'draft' === $gate_edited && $gate_rev && 'draft' === get_post_status( $gate_live )
	&& ! $in_index( $gate_new ) && ! $in_index( $gate_future ) && ! $in_index( $gate_live )
	&& ! get_post_type_object( 'slim_snippet' )->can_export,
	'only activation makes a snippet active: ' . wp_json_encode( array( get_post_status( $gate_new ), get_post_status( $gate_future ), $gate_was, $gate_edited, (bool) $gate_rev, get_post_status( $gate_live ) ) )
);

// 24. A notice's items are shown as an escaped bulleted list, between the
// message and the preformatted detail; a list-type detail (import and
// migration notes) is a second bulleted list.
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( 'edit-slim_snippet' );
delete_transient( 'slim_snippets_notices_' . get_current_user_id() );
slim_snippets_notice( 'warning', 'Migrated 3 snippets from Code Snippets:', 'note <b>', array( '2 active', '1 <inactive>' ) );
ob_start();
slim_snippets_admin_notices();
$notice_html = ob_get_clean();
slim_snippets_notice( 'warning', 'Imported 2 snippets:', array( '"a": note <i>', '"b": other' ), array( '1 active' ) );
ob_start();
slim_snippets_admin_notices();
$notes_html = ob_get_clean();
$check(
	false !== strpos( $notice_html, '<p>Migrated 3 snippets from Code Snippets:</p><ul class="ul-disc"><li>2 active</li><li>1 &lt;inactive&gt;</li></ul><pre style="white-space:pre-wrap">note &lt;b&gt;</pre>' )
	&& false !== strpos( $notes_html, '<p>Imported 2 snippets:</p><ul class="ul-disc"><li>1 active</li></ul><ul class="ul-disc"><li>&quot;a&quot;: note &lt;i&gt;</li><li>&quot;b&quot;: other</li></ul></div>' ),
	'notice items and notes render as bulleted lists: ' . trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $notes_html ) ) )
);
slim_snippets_notice( 'warning', 'Migrated 1 snippet:', array( 'Not migrated:' => array( '"a": x' ), 'Empty:' => array(), 'Replace <these>:' => array( array( 'Page <p>', 'http://example.com/?a=1&b=2' ), array( 'Widget', '' ) ) ) );
ob_start();
slim_snippets_admin_notices();
$groups_html = ob_get_clean();
$check(
	false !== strpos( $groups_html, '<p><strong>Migrated 1 snippet:</strong></p><p><strong>Not migrated:</strong></p><ul class="ul-disc"><li>&quot;a&quot;: x</li></ul><p><strong>Replace &lt;these&gt;:</strong></p><ul class="ul-disc"><li><a href="http://example.com/?a=1&#038;b=2">Page &lt;p&gt;</a></li><li>Widget</li></ul>' )
	&& false === strpos( $groups_html, 'Empty:' ),
	'notice notes in headed groups, with links: ' . trim( preg_replace( '/\s+/', ' ', $groups_html ) )
);

// 25. Code Snippets snippets that are not migrated because they are trashed
// or because of their scope are flagged for review with their Code Snippets
// ID, so the migration tables can link to them. Migrated ones are not. An
// active snippet with a Code Snippets condition is migrated inactive, and so
// is one imported from an export (conditionId there), with a note in its
// description: active, it would run everywhere.
$review_plan = slim_snippets_cs_plan(
	array(
		array_merge( $cs_row( 'cs html', '<p>hi</p>', 1 ), array( 'id' => 41, 'scope' => 'content' ) ),
		array_merge( $cs_row( 'cs cond', '// cond', 1 ), array( 'id' => 42, 'condition_id' => 7 ) ),
		array_merge( $cs_row( 'cs gone', '// gone', -1 ), array( 'id' => 43 ) ),
		array_merge( $cs_row( 'cs fine', '// fine', 1 ), array( 'id' => 44 ) ),
	)
);
$cond_file = array(
	'generator' => 'Code Snippets v4.1.1',
	'snippets'  => array( array( 'name' => 'imp cond', 'desc' => '<p>Mine.</p>', 'code' => '// imp cond', 'active' => true, 'conditionId' => 7 ) ),
);
$before                           = $latest();
list( $cond_counts, $cond_notes ) = slim_snippets_import_files( array( array( 'cond.json', $cond_file ) ), 'keep' );
$cond_id                          = $latest();
if ( $cond_id > $before ) {
	$slim_made[] = $cond_id;
}
$check(
	array( true, false, true, false ) === array_column( $review_plan, 'review' ) && array( 41, 42, 43, 44 ) === array_column( $review_plan, 'id' )
	&& array( 'skip', 'inactive', 'skip', 'active' ) === array_column( $review_plan, 'result' )
	&& array( false, true, false, false ) === array_column( $review_plan, 'conditional' )
	&& 7 === $review_plan[1]['snippet']['condition_id']
	&& 0 === $cond_counts['active'] && 1 === $cond_counts['inactive'] && 'draft' === get_post_status( $cond_id )
	&& array( '"imp cond": inactive, because it used a Code Snippets condition' ) === $cond_notes
	&& 0 === strpos( get_post_field( 'post_excerpt', $cond_id ), "Mine.\n\nThis snippet ran only where a Code Snippets condition allowed." ),
	'not-migrated snippets flagged for review; conditional ones copied inactive with a note: ' . wp_json_encode( array( array_column( $review_plan, 'review' ), array_column( $review_plan, 'result' ), $cond_counts, $cond_notes ) )
);

// What uses a Code Snippets shortcode, block, Elementor widget or function is
// listed on the migration page: post content, any custom field (page
// builders), widgets, Slim Snippets code and Code Snippets code. Nothing else is.
$embed_page = function ( $content, $meta = array() ) use ( &$slim_made ) {
	$id          = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'slim check embed', 'post_content' => $content, 'meta_input' => $meta ) ) );
	$slim_made[] = $id;
	return $id;
};
$embeds  = array(
	$embed_page( 'a [code_snippet id=3] b <!-- wp:code-snippets/content {"snippet_id":3} /--><!-- wp:code-snippets/source {"snippet_id":3} /-->' ),
	$embed_page( '<!-- wp:code-snippets/source {"snippet_id":3} /-->' ),
	$embed_page( '', array( '_elementor_data' => '[{"widgetType":"code-snippets-content"}]' ) ),
	$embed_page( '', array( '_fl_builder_data' => 'x [code_snippet_source id=4] y' ) ),
	$make( "echo do_shortcode( '[code_snippet id=5]' );" ),
);
$plain   = $embed_page( '[gallery] code_snippet', array( '_elementor_data' => '[{"widgetType":"text-editor"}]' ) );
// Widgets are named by title, type and widget area. One is on the site only
// in an area the theme registers (not in no area or Inactive widgets).
register_sidebar( array( 'id' => 'slim-check-area', 'name' => 'Slim Check Area' ) );
$widgets = array(
	'widget_block'     => fn() => array( 2 => array( 'content' => '<!-- wp:code-snippets/content {"snippet_id":3} /-->' ) ),
	'widget_text'      => fn() => array(
		3              => array( 'title' => 'slim check hours', 'text' => '[code_snippet id=6]' ),
		4              => array( 'title' => 'slim check plain', 'text' => 'hi' ),
		5              => array( 'title' => 'slim check shown', 'text' => '[code_snippet id=7]' ),
		'_multiwidget' => 1,
	),
	'sidebars_widgets' => fn() => array( 'wp_inactive_widgets' => array( 'text-3', 'text-4' ), 'slim-check-area' => array( 'text-5' ), 'array_version' => 3 ),
);
foreach ( $widgets as $option => $value ) {
	add_filter( 'pre_option_' . $option, $value );
}
$found = slim_snippets_cs_embeds(
	array(
		array( 'status' => 'active', 'snippet' => array( 'name' => 'cs caller', 'code' => '$s = Code_Snippets\get_snippet( 3 );' ) ),
		array( 'status' => 'inactive', 'id' => 9, 'snippet' => array( 'name' => 'cs off caller', 'code' => 'code_snippets();' ) ),
		array( 'status' => 'trash', 'snippet' => array( 'name' => 'cs gone caller', 'code' => 'code_snippets();' ) ),
		array( 'status' => 'active', 'snippet' => array( 'name' => 'cs plain', 'code' => '// code snippets' ) ),
	)
);
foreach ( $widgets as $option => $value ) {
	remove_filter( 'pre_option_' . $option, $value );
}
unregister_sidebar( 'slim-check-area' );
$links  = array_column( $found, 1 );
$labels = array_column( $found, 0 );
// What each one uses is counted, and custom fields are named: by edit link
// for posts, by label for the rest.
$uses_by_link  = array_column( $found, 2, 1 );
$uses_by_label = array_column( $found, 2, 0 );
$link_by_label = array_column( $found, 1, 0 );
$uses_want     = array( '1 shortcode, 2 blocks', '1 block', '1 Elementor widget in custom field _elementor_data', '1 shortcode in custom field _fl_builder_data', '1 shortcode' );
$uses_got      = array_map( fn( $id ) => isset( $uses_by_link[ get_edit_post_link( $id, 'raw' ) ] ) ? $uses_by_link[ get_edit_post_link( $id, 'raw' ) ] : null, $embeds );
$check(
	$uses_want === $uses_got && '1 block' === $uses_by_label['Block widget']
	&& '1 shortcode' === $uses_by_label['slim check hours (Text widget in Inactive widgets)']
	&& '1 shortcode' === $uses_by_label['slim check shown (Text widget in Slim Check Area)']
	&& '1 function call' === $uses_by_label['cs caller (Code Snippets snippet)'],
	'what each one uses is counted, custom fields named: ' . wp_json_encode( array( $uses_got, $uses_by_label ) )
);
$check(
	! array_diff( array_map( fn( $id ) => get_edit_post_link( $id, 'raw' ), $embeds ), $links ) && ! in_array( get_edit_post_link( $plain, 'raw' ), $links, true )
	&& in_array( 'slim check embed (Page, Draft)', $labels, true ) && in_array( 'slim check (Slim Snippets snippet, Inactive)', $labels, true )
	&& ! preg_grep( '/slim check plain/', $labels ) && ! preg_grep( '/^cs (gone caller|plain)/', $labels )
	&& '' === $link_by_label['cs caller (Code Snippets snippet)'] && false !== strpos( $link_by_label['cs off caller (Code Snippets snippet, Inactive)'], 'id=9' ),
	'uses of Code Snippets shortcodes, blocks, widgets and functions are listed: ' . wp_json_encode( array_values( array_diff( $labels, array( 'slim check embed (Page, Draft)' ) ) ) )
);
// Live on the site first (published, active, in a shown widget area), then
// the rest; each part by label.
$live_by_label = array_column( $found, 3, 0 );
$in_order      = true;
foreach ( array_slice( $found, 1 ) as $i => $item ) {
	$prev     = $found[ $i ];
	$in_order = $in_order && ( $prev[3] === $item[3] ? strnatcasecmp( $prev[0], $item[0] ) <= 0 : $prev[3] );
}
$check(
	$in_order && true === $live_by_label['slim check shown (Text widget in Slim Check Area)'] && true === $live_by_label['cs caller (Code Snippets snippet)']
	&& false === $live_by_label['slim check embed (Page, Draft)'] && false === $live_by_label['cs off caller (Code Snippets snippet, Inactive)']
	&& false === $live_by_label['slim check hours (Text widget in Inactive widgets)'],
	'live on the site first, then the rest, each by label: ' . wp_json_encode( array_map( fn( $item ) => ( $item[3] ? 'live ' : 'not live ' ) . $item[0], $found ) )
);
// They are split into lines on the site now and not, the name linked and
// what it uses after the link.
list( $live_lines, $later_lines ) = slim_snippets_cs_embed_lines( array( array( 'On', 'http://example.com/', '1 block', true ), array( 'Off', '', '1 shortcode', false ) ) );
ob_start();
slim_snippets_print_lists( array( array( 'Now (1)', $live_lines ), array( 'Later (1)', $later_lines ), array( 'Never (0)', array() ) ) );
$split_html = ob_get_clean();
$check(
	'<p><strong>Now (1)</strong></p><ul class="ul-disc"><li><a href="http://example.com/">On</a>: 1 block</li></ul><p><strong>Later (1)</strong></p><ul class="ul-disc"><li>Off: 1 shortcode</li></ul>' === $split_html,
	'on the site now and not, split under headings: ' . $split_html
);

// While Code Snippets is active, it runs its copies of the snippets first, so
// a Slim copy that declares a function or class that already exists is
// skipped at run time, with an error, instead of taking the site down; other
// snippets still run. Only checked here while Code Snippets is active.
$check(
	'function wp_die()' === slim_snippets_existing( 'function wp_die() {}' ) && 'class WP_Post' === slim_snippets_existing( 'class WP_Post {}' )
	&& '' === slim_snippets_existing( 'function slim_check_guard_new() {}' ),
	'declarations that already exist are found'
);
if ( defined( 'CODE_SNIPPETS_FILE' ) ) {
	$guard_ids = array( $make( 'function wp_die() {}' ), $make( "\$GLOBALS['slim_check_guard_ran'] = true;" ) );
	$guard     = fn() => array( array( $guard_ids[0], 'global', 'function wp_die() {}' ), array( $guard_ids[1], 'global', "\$GLOBALS['slim_check_guard_ran'] = true;" ) );
	add_filter( 'pre_option_slim_snippets_active', $guard );
	slim_snippets_run();
	remove_filter( 'pre_option_slim_snippets_active', $guard );
	$check(
		'Not run while the Code Snippets plugin is active: function wp_die() already exists' === get_post_meta( $guard_ids[0], '_slim_snippets_error', true )
		&& ! empty( $GLOBALS['slim_check_guard_ran'] ) && ! get_post_meta( $guard_ids[1], '_slim_snippets_error', true ),
		'Code Snippets active: a snippet that would redeclare is skipped, others run: ' . wp_json_encode( get_post_meta( $guard_ids[0], '_slim_snippets_error', true ) )
	);
}

// 26. Active CSS and JavaScript snippets are copied inactive from the free
// Code Snippets plugin, which never ran them, and active from Pro, which did.
$asset_rows = array(
	array_merge( $cs_row( 'cs css', 'body{}', 1 ), array( 'scope' => 'site-css' ) ),
	array_merge( $cs_row( 'cs js', 'void 0;', 1 ), array( 'scope' => 'site-footer-js' ) ),
	array_merge( $cs_row( 'cs css off', 'p{}', 0 ), array( 'scope' => 'admin-css' ) ),
	$cs_row( 'cs php', '// php', 1 ),
);
$free_plan = slim_snippets_cs_plan( $asset_rows, false );
$pro_plan  = slim_snippets_cs_plan( $asset_rows, true );
$check(
	array( 'inactive', 'inactive', 'inactive', 'active' ) === array_column( $free_plan, 'result' )
	&& array( true, true, false, false ) === array_column( $free_plan, 'free_asset' )
	&& array( 'active', 'active', 'inactive', 'active' ) === array_column( $pro_plan, 'result' )
	&& ! array_filter( array_column( $pro_plan, 'free_asset' ) ),
	'free Code Snippets CSS/JS copied inactive: ' . wp_json_encode( array( array_column( $free_plan, 'result' ), array_column( $pro_plan, 'result' ) ) )
);

// 27. Saving an active snippet that declares a function on the edit screen
// keeps it active. The save writes it inactive and activates it again before
// the index is rebuilt, so its own entry there is not a clash.
$resave = $make( 'function slim_check_resave() {}' );
slim_snippets_set_status( $resave, 'publish' ); // Indexed without running, as on the edit screen, where the runner skips it.
$_POST  = array(
	'slim_snippets_nonce'  => wp_create_nonce( 'slim_snippets_save' ),
	'post_ID'              => $resave,
	'slim_snippets_action' => 'save',
	'slim_snippets_scope'  => 'global',
);
wp_update_post( array( 'ID' => $resave, 'post_title' => 'slim check resaved' ) );
$_POST = array();
$check(
	'publish' === get_post_status( $resave ) && $in_index( $resave ) && ! get_post_meta( $resave, '_slim_snippets_error', true ),
	'saving an active snippet that declares a function keeps it active: ' . wp_json_encode( array( get_post_status( $resave ), get_post_meta( $resave, '_slim_snippets_error', true ) ) )
);

// 28. A tag's count includes inactive snippets and does not change when a
// snippet is activated or deactivated.
$tagged = $make( '// tagged' );
wp_set_post_terms( $tagged, array( 'slim check count' ), 'slim_snippet_tag' );
$tag_count = fn() => (int) get_term_by( 'name', 'slim check count', 'slim_snippet_tag' )->count;
$counts    = array( $tag_count() );
slim_snippets_set_status( $tagged, 'publish' );
$counts[] = $tag_count();
slim_snippets_set_status( $tagged, 'draft' );
$counts[] = $tag_count();
wp_trash_post( $tagged );
$counts[] = $tag_count();
$check( array( 1, 1, 1, 0 ) === $counts, 'tag count: inactive, active, inactive, trashed: ' . wp_json_encode( $counts ) );

// 29. Deleting the plugin with "Delete all snippets and tags" on deletes every
// snippet (with its meta, revisions and tag links), every tag and the
// options. It runs in a transaction that is rolled back, so the site's own
// snippets are never deleted, and is skipped where a table cannot roll back.
global $wpdb;
// phpcs:disable WordPress.DB -- Counts rows directly, inside a transaction.
$un_tables  = array( $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->options, $wpdb->usermeta );
$un_engines = $wpdb->get_col( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode( "','", $un_tables ) . "')" );
$un_count   = fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'slim_snippet'" );
$un_options = "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN ( 'slim_snippets_active', 'slim_snippets_testing', 'slim_snippets_version', 'slim_snippets_delete_data' )";
if ( count( $un_tables ) === count( $un_engines ) && array( 'InnoDB' ) === array_unique( $un_engines ) ) {
	$un_before  = array( $un_count(), (int) $wpdb->get_var( $un_options ) );
	$wpdb->query( 'START TRANSACTION' );
	$un_id      = $make( '$a = 1;' );
	wp_update_post( wp_slash( array( 'ID' => $un_id, 'post_content' => '$a = 2;' ) ) ); // Makes a revision.
	wp_set_object_terms( $un_id, 'slim check uninstall', 'slim_snippet_tag' );
	$un_made    = array( count( wp_get_post_revisions( $un_id ) ) > 0, count( wp_get_object_terms( $un_id, 'slim_snippet_tag' ) ) );
	update_option( 'slim_snippets_delete_data', true );
	update_user_meta( $slim_admin, 'slim_snippets_sort', 'title_asc' );
	defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SLIM_SNIPPETS_FILE ) );
	include dirname( SLIM_SNIPPETS_FILE ) . '/uninstall.php';
	$un_after   = array(
		$un_count(),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = {$un_id}" ),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = {$un_id}" ),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE object_id = {$un_id}" ),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'slim_snippet_tag'" ),
		(int) $wpdb->get_var( $un_options ),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = 'slim_snippets_sort'" ),
	);
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
	$un_restored = array( $un_count(), (int) $wpdb->get_var( $un_options ) );
	$check(
		array( true, 1 ) === $un_made && array( 0, 0, 0, 0, 0, 0, 0 ) === $un_after && $un_before === $un_restored,
		'uninstall deletes snippets, revisions, meta, tag links, tags, options and Sort order (rolled back): ' . wp_json_encode( array( $un_made, $un_after, $un_before, $un_restored ) )
	);
} else {
	echo 'SKIP uninstall: a table is not InnoDB, so it cannot be rolled back: ' . wp_json_encode( $un_engines ) . "\n";
}
// phpcs:enable WordPress.DB

// 34. Errors saved while Code Snippets was active are cleared (other errors
// stay), also when a snippets screen loads while Code Snippets is not loaded,
// but not on other screens. Code Snippets loaded is checked at the end, once
// CODE_SNIPPETS_FILE is defined.
$cs_stale  = $make( 'function slim_check_cs_stale() {}' );
$cs_other  = $make( '// slim check other error' );
$set_stale = function () use ( $cs_stale, $cs_other ) {
	update_post_meta( $cs_stale, '_slim_snippets_error', SLIM_SNIPPETS_CS_ERROR . ': function slim_check_cs_stale() already exists' );
	update_post_meta( $cs_other, '_slim_snippets_error', 'Exception: slim check' );
};
$errors_of = fn() => array( get_post_meta( $cs_stale, '_slim_snippets_error', true ), get_post_meta( $cs_other, '_slim_snippets_error', true ) );
$set_stale();
slim_snippets_clear_cs_errors();
$cleared = $errors_of();
$set_stale();
slim_snippets_clear_stale_cs_errors( (object) array( 'post_type' => 'post' ) );
$other_screen = $errors_of();
slim_snippets_clear_stale_cs_errors( (object) array( 'post_type' => 'slim_snippet' ) );
$on_screen = $errors_of();
$cs_early  = defined( 'CODE_SNIPPETS_FILE' ); // Code Snippets itself is active: the screen must keep them.
$check(
	array( '', 'Exception: slim check' ) === $cleared && '' !== $other_screen[0]
	&& ( $cs_early ? $on_screen[0] : '' === $on_screen[0] ) && 'Exception: slim check' === $on_screen[1],
	'Code Snippets errors cleared, also on the snippets screens; other errors kept: ' . wp_json_encode( array( $cleared, $other_screen, $on_screen ) )
);

// 30. While Code Snippets is active, an import activates nothing (the Trash is
// still kept), and activation sees Code Snippets' active snippets, front-end
// ones included, so a copy cannot redeclare one of their functions. On
// multisite that includes network snippets that are active everywhere or
// shared and activated on this site, but not other network snippets. This
// test defines CODE_SNIPPETS_FILE, so it must stay last.
$before             = $latest();
list( $cs_counts ) = slim_snippets_import_files( array( array( 'snippets.json', $file ) ), 'keep', false );
foreach ( get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => array( 'publish', 'draft', 'trash' ), 'numberposts' => -1, 'fields' => 'ids' ) ) as $new_id ) {
	if ( $new_id > $before ) { // Only what this import made: never the site's own snippets.
		$slim_made[] = $new_id;
	}
}
global $wpdb;
$cs_table = $wpdb->prefix . 'snippets';
$cs_live  = slim_snippets_table_exists( $cs_table );
$ms_table = $wpdb->base_prefix . 'ms_snippets';
$ms_live  = is_multisite() && slim_snippets_table_exists( $ms_table );
if ( $cs_live || $ms_live ) {
	defined( 'CODE_SNIPPETS_FILE' ) || define( 'CODE_SNIPPETS_FILE', WP_PLUGIN_DIR . '/code-snippets/code-snippets.php' );
}
$cs_insert = function ( $table, $code, $active ) use ( &$slim_cs_rows ) {
	global $wpdb;
	$wpdb->insert( $table, array( 'name' => 'slim check cs', 'description' => '', 'code' => $code, 'tags' => '', 'scope' => 'front-end', 'priority' => 10, 'active' => $active ) );
	$slim_cs_rows[] = array( $table, $wpdb->insert_id );
	return $wpdb->insert_id;
};
if ( $cs_live ) {
	$cs_insert( $cs_table, 'function slim_check_cs_front() {}', 1 );
	$cs_copy        = $make( 'function slim_check_cs_front() {}' );
	$cs_result      = slim_snippets_activate( $cs_copy );
}
$check(
	0 === $cs_counts['active'] && 0 === $cs_counts['failed'] && 1 === $cs_counts['trash']
	&& ( ! $cs_live || ( 'error' === $cs_result[0] && false !== strpos( $cs_result[1], 'slim_check_cs_front()' ) ) ),
	'Code Snippets active: import activates nothing, activation sees its snippets: ' . wp_json_encode( array( $cs_counts, $cs_live ? $cs_result : 'no Code Snippets table here' ) )
);
if ( $ms_live ) {
	$cs_insert( $ms_table, 'function slim_check_ms_network() {}', 1 );
	$ms_shared = $cs_insert( $ms_table, 'function slim_check_ms_shared() {}', 0 );
	$cs_insert( $ms_table, 'function slim_check_ms_off() {}', 0 );
	$ms_option = fn() => array( $ms_shared ); // This site activated the shared one only.
	add_filter( 'pre_option_active_shared_network_snippets', $ms_option );
	$ms_result = array_map( 'slim_snippets_redeclared', array( 'function slim_check_ms_network() {}', 'function slim_check_ms_shared() {}', 'function slim_check_ms_off() {}' ) );
	remove_filter( 'pre_option_active_shared_network_snippets', $ms_option );
	$check(
		'' !== $ms_result[0] && '' !== $ms_result[1] && '' === $ms_result[2],
		'multisite: activation sees active and shared network snippets: ' . wp_json_encode( $ms_result )
	);
}

// 31. HTML snippets skip the PHP checks and print as is. CSS and JavaScript
// that start with an HTML tag (after any HTML comments) stay inactive; a tag
// later in the code is fine. Active HTML snippets from the free Code Snippets
// plugin, which runs them, are copied active.
$html_code     = "<!-- slim check -->\n<meta name=\"slim-check\" content=\"1\">";
$html          = $make( $html_code, 'head-content' );
$html_state    = slim_snippets_activate( $html )[0];
ob_start();
slim_snippets_print( $html, 'head-content', $html_code );
$html_out      = ob_get_clean();
$tagged        = array(
	$make( "<!-- Google tag -->\n<script>void 0;</script>", 'site-head-js' ),
	$make( '<style>body{}</style>', 'site-css' ),
	$make( "void '<script src=\"x.js\"></script>';", 'site-footer-js' ),
	$make( "<!-- note -->\nbody { color: inherit; }", 'admin-css' ),
);
$tagged_states = array_map( fn( $id ) => slim_snippets_activate( $id )[0], $tagged );
// Re-saving a snippet that was already active keeps it active, with a warning.
$resaved       = $make( '<style>body{}</style>', 'site-css' );
$resave        = slim_snippets_activate( $resaved, true );
$tag_migrate   = array_values( slim_snippets_cs_check( array( $make( '<script>void 0;</script>', 'site-footer-js' ), $make( '<p>hi</p>', 'body-content' ) ) ) );
$html_plan     = slim_snippets_cs_plan( array( array_merge( $cs_row( 'cs html', '<meta name="slim-check-cs">', 1 ), array( 'scope' => 'footer-content' ) ) ), false );
$check(
	'ok' === $html_state && "\n$html_code\n" === $html_out
	&& array( 'error', 'error', 'ok', 'ok' ) === $tagged_states
	&& 'draft' === get_post_status( $tagged[0] ) && false !== strpos( get_post_meta( $tagged[0], '_slim_snippets_error', true ), 'HTML scope' )
	&& 'active' === $html_plan[0]['result'] && ! $html_plan[0]['free_asset']
	&& 'ok' === $resave[0] && false !== strpos( $resave[1], 'HTML scope' ) && 'publish' === get_post_status( $resaved )
	&& false !== strpos( $tag_migrate[0], 'HTML scope' ) && '' === $tag_migrate[1],
	'HTML snippets print as is; CSS/JS starting with a tag stay inactive unless already active; migration checks tags too; free HTML copied active: ' . wp_json_encode( array( $html_state, $tagged_states, $resave, $tag_migrate, $html_plan[0]['result'] ) )
);

// 32. The redeclare error says how to fix it.
$hint    = slim_snippets_redeclared( 'function wp_die() {}' );
$cs_hint = slim_snippets_cs_check( array( $make( 'function slim_check_cs_taken() {}' ) ) );
$cs_hint = reset( $cs_hint );
$check(
	false !== strpos( $hint, 'Cannot redeclare function wp_die()' ) && false !== strpos( $hint, 'function_exists()' ) && false !== strpos( $cs_hint, 'function_exists()' ),
	"redeclare error has a fix, also when migrating ($hint | $cs_hint)"
);

// 33. A snippet saved without a title is named "Snippet <ID>" (new, updated,
// or imported); a title is kept. Migration still sees an auto-named snippet
// as the copy of an untitled Code Snippets snippet with the same code.
$untitled = $make( '// slim check untitled', 'global', array( 'post_title' => '' ) );
$titled   = $make( '// slim check titled' );
wp_update_post( array( 'ID' => $titled, 'post_title' => '' ) );
$kept     = $make( '// slim check kept' );
wp_update_post( array( 'ID' => $kept, 'post_content' => '// slim check kept 2' ) );
slim_snippets_import_snippet( array( 'name' => '', 'code' => '// slim check imported untitled', 'scope' => 'global' ) );
$imported    = $latest();
$slim_made[] = $imported;
$named_plan  = slim_snippets_cs_plan( array( $cs_row( '', '// slim check untitled', 0 ) ) );
$titles      = array_map( 'get_the_title', array( $untitled, $titled, $kept, $imported ) );
$check(
	array( "Snippet $untitled", "Snippet $titled", 'slim check', "Snippet $imported" ) === $titles
	&& 'skip' === $named_plan[0]['result'],
	'untitled snippets named after their ID; migration matches them: ' . wp_json_encode( array( $titles, $named_plan[0]['result'], $named_plan[0]['note'] ) )
);

// 35. While Code Snippets is loaded, the snippets screens keep its errors.
// Needs CODE_SNIPPETS_FILE, defined by test 30 when its tables exist.
if ( defined( 'CODE_SNIPPETS_FILE' ) ) {
	$set_stale();
	slim_snippets_clear_stale_cs_errors( (object) array( 'post_type' => 'slim_snippet' ) );
	$cs_loaded = $errors_of();
	$check(
		'' !== $cs_loaded[0],
		'Code Snippets errors kept while it is loaded: ' . wp_json_encode( $cs_loaded )
	);
} else {
	echo "SKIP Code Snippets loaded: its tables are not here\n";
}

// 36. Snippet box buttons: Save comes first, because Enter in a field clicks the
// first submit button. Activate or Run Once only when inactive, Deactivate only when active.
$box_buttons = function ( $id ) {
	ob_start();
	slim_snippets_box( get_post( $id ) );
	preg_match_all( '#<button type="submit" name="slim_snippets_action" value="(\w+)"[^>]*>([^<]*)</button>#', ob_get_clean(), $m );
	return array_map( fn( $value, $text ) => "$value: $text", $m[1], $m[2] );
};
$box_on = $make( '// slim check box' );
slim_snippets_set_status( $box_on, 'publish' );
$box = array( $box_buttons( $make( '// slim check box' ) ), $box_buttons( $make( '// slim check box', 'single-use' ) ), $box_buttons( $box_on ) );
$check(
	array( array( 'save: Save', 'activate: Activate' ), array( 'save: Save', 'activate: Run Once' ), array( 'save: Save', 'deactivate: Deactivate' ) ) === $box,
	'Snippet box buttons, Save first: ' . wp_json_encode( $box )
);

// 37. Saving an active snippet after switching its scope to run once saves it
// inactive without running it, and the notice says to click Run Once.
$to_once = $make( "\$GLOBALS['slim_check_to_once'] = true;" );
slim_snippets_set_status( $to_once, 'publish' );
delete_transient( 'slim_snippets_notices_' . get_current_user_id() );
$_POST = array(
	'slim_snippets_nonce'  => wp_create_nonce( 'slim_snippets_save' ),
	'post_ID'              => $to_once,
	'slim_snippets_action' => 'save',
	'slim_snippets_scope'  => 'single-use',
);
wp_update_post( array( 'ID' => $to_once ) );
$_POST      = array();
$once_notes = wp_list_pluck( (array) get_transient( 'slim_snippets_notices_' . get_current_user_id() ), 1 );
$check(
	'draft' === get_post_status( $to_once ) && ! $in_index( $to_once ) && empty( $GLOBALS['slim_check_to_once'] ) && 'single-use' === slim_snippets_scope( $to_once )
	&& array( 'Snippet is inactive. Click Run Once to run it.' ) === $once_notes,
	'saving an active snippet switched to run once does not run it: ' . wp_json_encode( array( get_post_status( $to_once ), ! empty( $GLOBALS['slim_check_to_once'] ), $once_notes ) )
);

// 39. Deactivate with the scope switched to run once says only that the snippet
// is inactive: Run Once was not what the user asked about.
$off_once = $make( '// slim check off once' );
slim_snippets_set_status( $off_once, 'publish' );
delete_transient( 'slim_snippets_notices_' . get_current_user_id() );
$_POST = array(
	'slim_snippets_nonce'  => wp_create_nonce( 'slim_snippets_save' ),
	'post_ID'              => $off_once,
	'slim_snippets_action' => 'deactivate',
	'slim_snippets_scope'  => 'single-use',
);
wp_update_post( array( 'ID' => $off_once ) );
$_POST     = array();
$off_notes = wp_list_pluck( (array) get_transient( 'slim_snippets_notices_' . get_current_user_id() ), 1 );
$check(
	'draft' === get_post_status( $off_once ) && array( 'Snippet is inactive.' ) === $off_notes,
	'Deactivate with run once says Snippet is inactive: ' . wp_json_encode( $off_notes )
);

// 40. The Snippet box Status toggle shows the status, and is a switch named
// "Status" whose aria-checked matches. It is type="button", so Enter in a field
// still clicks Save.
$box_toggle = function ( $id ) {
	ob_start();
	slim_snippets_box( get_post( $id ) );
	preg_match( '#<button type="button" role="switch" aria-checked="(\w+)" aria-labelledby="slim-snippets-status-label" class="slim-toggle hide-if-no-js([^"]*)">.*?</span>(\w+)</button>#', ob_get_clean(), $m );
	return $m ? trim( $m[2] . " $m[3] checked=$m[1]" ) : '';
};
$toggles = array( $box_toggle( $make( '// slim check toggle' ) ), $box_toggle( $box_on ) );
$check(
	array( 'Inactive checked=false', 'is-on Active checked=true' ) === $toggles,
	'Snippet box Status toggle: ' . wp_json_encode( $toggles )
);

// 41. The Snippet box Export link downloads that snippet with the row action's URL,
// without the download attribute, so an error page shows instead of being saved.
ob_start();
slim_snippets_box( get_post( $box_on ) );
$box_html = ob_get_clean();
$check(
	false !== strpos( $box_html, '<a href="' . esc_url( slim_snippets_action_url( 'export', $box_on ) ) . '">Export saved version</a>' ),
	'Snippet box Export link'
);

// 42. The Snippet box error says what state the snippet is in: inactive (Activate or
// Run Once to test again), still active, or nothing extra for a Code Snippets clash.
// Both sentences for the state are printed; the one for the saved scope shows.
$box_error = function ( $id, $error ) {
	update_post_meta( $id, '_slim_snippets_error', $error );
	ob_start();
	slim_snippets_box( get_post( $id ) );
	return ob_get_clean();
};
$states = array(
	$box_error( $make( '// slim check error' ), 'x (snippet line 1)' ),
	$box_error( $make( '// slim check error', 'single-use' ), 'x (snippet line 1)' ),
	$box_error( $box_on, 'x (snippet line 1)' ),
	$box_error( $box_on, SLIM_SNIPPETS_CS_ERROR . ': function f() already exists' ),
);
delete_post_meta( $box_on, '_slim_snippets_error' );
$shown = function ( $html ) {
	preg_match_all( '#<span data-once="\\d">([^<]+)</span>#', $html, $m );
	return implode( ' | ', $m[1] );
};
$check(
	false !== strpos( $shown( $states[0] ), 'then click Activate to test it again.' )
	&& false !== strpos( $shown( $states[1] ), 'then click Run Once to test it again.' )
	&& false !== strpos( $shown( $states[2] ), 'Saving tests the code again' )
	&& false === strpos( $states[3], 'This snippet is' )
	&& 3 === count( array_filter( array_slice( $states, 0, 3 ), fn ( $html ) => 1 === preg_match_all( '#<span data-once="\\d">#', $html ) ) ),
	'Snippet box error state line: ' . wp_json_encode( array_map( $shown, $states ) )
);

// 43. An error thrown in a function another snippet declared names the line of this
// snippet that called it. Errors in this snippet's own code keep their own line.
$other = "function slim_check_other_throws() {\n\n\n\tthrow new Exception( 'other' );\n}";
slim_snippets_eval( $other );
$lines = array();
foreach ( array(
	"// 1\nslim_check_other_throws();",
	"function slim_check_own_throws() {\n\tthrow new Exception( 'own' );\n}\nslim_check_own_throws();",
	"// 1\n// 2\nthrow new Exception( 'top' );",
	"class Slim_Check_Own_Throws {\n\tstatic function go() {\n\t\tthrow new Exception( 'method' );\n\t}\n}\nSlim_Check_Own_Throws::go();",
) as $code ) {
	list( $error ) = slim_snippets_eval( $code );
	$lines[]       = $error ? slim_snippets_describe( $error, $code ) : 'no error';
}
$check(
	array( 'other (snippet line 2)', 'own (snippet line 2)', 'top (snippet line 3)', 'method (snippet line 3)' ) === $lines,
	'Error in another snippet names the calling line: ' . wp_json_encode( $lines )
);

// 44. The list's row actions are Edit, Duplicate, Export, then Trash. Quick Edit is removed.
$row = array_keys( apply_filters( 'post_row_actions', array( 'edit' => 'e', 'inline hide-if-no-js' => 'q', 'trash' => 't' ), get_post( $box_on ) ) );
$check( array( 'edit', 'slim_duplicate', 'slim_export', 'trash' ) === $row, 'Row actions order: ' . implode( ', ', $row ) );

// 45. Duplicate copies every field into an inactive snippet named "<name> (Copy)",
// and leaves the original active. The name is copied as stored, tags and "%2F"
// included. An untitled snippet's copy is named after the original's ID.
slim_snippets_activate( $good );
$dup         = slim_snippets_duplicate( $good );
$slim_made[] = $dup;
$orig        = slim_snippets_export_data( array( $good ) )['snippets'][0];
$got         = slim_snippets_export_data( array( $dup ) )['snippets'][0];
$fields      = array_flip( array( 'desc', 'code', 'tags', 'scope', 'priority' ) );
$check(
	is_int( $dup ) && 'draft' === get_post_status( $dup ) && ! $in_index( $dup ) && 'publish' === get_post_status( $good )
	&& $orig['name'] . ' (Copy)' === $got['name'] && array_intersect_key( $got, $fields ) === array_intersect_key( $orig, $fields ),
	'Duplicate: inactive copy with every field, original still active'
);
$named       = $make( '// named', 'admin', array( 'post_title' => 'Add <head> tag for %2F  URLs' ) );
$title       = get_post_field( 'post_title', $named );
$dup         = slim_snippets_duplicate( $named );
$slim_made[] = $dup;
$check(
	false !== strpos( $title, '<head>' ) && $title . ' (Copy)' === get_post_field( 'post_title', $dup ) && 'admin' === slim_snippets_scope( $dup ),
	'Duplicate keeps the name as stored: ' . get_post_field( 'post_title', $dup )
);
$untitled    = $make( 'body { color: red; }', 'site-css', array( 'post_title' => '' ) );
$dup         = slim_snippets_duplicate( $untitled );
$slim_made[] = $dup;
$check(
	"Snippet $untitled (Copy)" === get_post_field( 'post_title', $dup ) && 'site-css' === slim_snippets_scope( $dup ),
	'Duplicate of an untitled snippet: ' . get_post_field( 'post_title', $dup )
);

// 46. Duplicate refuses a snippet in the Trash, another post type, and more than one ID.
$trashed = $make( '// trashed' );
wp_trash_post( $trashed );
$page        = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'slim check page', 'post_status' => 'draft' ) );
$slim_made[] = $page;
$before      = $latest();
slim_snippets_do_action( 'slim_snippets_duplicate', array( $good, $named ) );
$notices = (array) get_transient( 'slim_snippets_notices_' . get_current_user_id() );
$check(
	is_wp_error( slim_snippets_duplicate( $trashed ) ) && is_wp_error( slim_snippets_duplicate( $page ) ) && is_wp_error( slim_snippets_duplicate( 0 ) )
	&& $before === $latest() && 'error' === end( $notices )[0],
	'Duplicate refuses a trashed snippet, a page, and several IDs'
);

// 47. The Trash view leaves out the empty Status column; the other views keep it.
$columns = function ( $view ) {
	$_GET['post_status'] = $view;
	$keys                = array_keys( apply_filters( 'manage_slim_snippet_posts_columns', array( 'cb' => '' ) ) );
	unset( $_GET['post_status'] );
	return $keys;
};
$check(
	! in_array( 'slim_status', $columns( 'trash' ), true ) && in_array( 'slim_status', $columns( null ), true ) && in_array( 'slim_status', $columns( 'draft' ), true ),
	'Status column is left out of the Trash view only'
);

// 48. Activate, Deactivate, Duplicate, Export, Import, and Migrate refuse an
// admin with a bad nonce, and an Editor and a Subscriber with a good one.
// wp_die() and redirects throw here instead of exiting, so a request that gets
// through fails the check (Export would end the script before ALL PASSED).
$admin  = get_current_user_id();
$target = $make( '// permission check' );
$before = $latest();
foreach ( array( 'editor', 'subscriber' ) as $role ) {
	$user = wp_insert_user( array( 'user_login' => 'slim_check_' . $role . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	if ( is_int( $user ) ) {
		$slim_users[] = $user;
	}
}
$stop = function ( $message ) {
	throw new RuntimeException( is_string( $message ) ? $message : 'wp_die' );
};
$die  = fn() => $stop;
add_filter( 'wp_die_handler', $die, PHP_INT_MAX );
add_filter( 'wp_redirect', $stop );
$_GET['ids'] = (string) $target;
$wrong       = array();
$depth       = count( $GLOBALS['wp_current_filter'] );
foreach ( array( 'activate' => 'row', 'deactivate' => 'row', 'duplicate' => 'row', 'export' => 'row', 'import' => 'import', 'migrate' => 'migrate' ) as $name => $nonce ) {
	foreach ( array_merge( array( $admin ), $slim_users ) as $user ) {
		wp_set_current_user( $user );
		$_REQUEST['_wpnonce'] = $admin === $user ? 'bad' : wp_create_nonce( "slim_snippets_$nonce" );
		try {
			do_action( "admin_post_slim_snippets_$name" );
			$got = 'not refused';
		} catch ( RuntimeException $e ) {
			$got = $e->getMessage();
		}
		// A throw skips do_action()'s cleanup, so drop the hooks it left as running.
		array_splice( $GLOBALS['wp_current_filter'], $depth );
		if ( false === strpos( $got, $admin === $user ? 'link you followed has expired' : 'not allowed' ) ) {
			$wrong[] = "$name as user $user: $got";
		}
	}
}
remove_filter( 'wp_die_handler', $die, PHP_INT_MAX );
remove_filter( 'wp_redirect', $stop );
unset( $_GET['ids'], $_REQUEST['_wpnonce'] );
wp_set_current_user( $admin );
$check(
	2 === count( $slim_users ) && ! $wrong && 'draft' === get_post_status( $target ) && $before === $latest(),
	'Bad nonce, Editor, and Subscriber are refused' . ( $wrong ? ': ' . implode( '; ', $wrong ) : '' )
);

// 49. Tags get core's tag messages ("Tag added."), and the Settings checkbox
// is in a fieldset whose legend is its row heading, as on core's settings.
$tag_messages = apply_filters( 'term_updated_messages', array( 'post_tag' => array( 1 => 'Tag added.' ) ) );
ob_start();
slim_snippets_settings_page();
$settings_html = ob_get_clean();
$check(
	'Tag added.' === ( $tag_messages['slim_snippet_tag'][1] ?? '' )
	&& preg_match( '#<fieldset>\s*<legend class="screen-reader-text"><span>Clean up</span></legend>\s*<label><input type="checkbox" name="slim_snippets_delete_data"#', $settings_html ),
	'Tag messages say Tag; Clean up checkbox has a legend'
);

// 50. PHP in an HTML snippet is refused, not printed: the opening tag is kept
// (from meta_input and from the edit screen's Scope field), activation and
// migration report it, re-saving an active one turns it off (unlike CSS or
// JavaScript with tags, which stays active), and <?xml is still allowed. A PHP
// snippet still loses its opening tag.
$php_html   = $make( "<?php echo 'slim check'; ?>\n<p>hi</p>", 'footer-content' );
$php_plain  = $make( "<?php\necho 'slim check';" );
$php_edit   = $make( '// slim check edit' );
$_POST['slim_snippets_scope'] = 'body-content';
$_POST['post_ID']             = (string) $php_edit;
wp_update_post( wp_slash( array( 'ID' => $php_edit, 'post_content' => '<?php echo 1; ?>' ) ) );
unset( $_POST['slim_snippets_scope'], $_POST['post_ID'] );
update_post_meta( $php_edit, '_slim_snippets_scope', 'body-content' );
$php_states = array_map(
	fn( $id ) => slim_snippets_activate( $id )[0],
	array( $php_html, $php_edit, $make( '<p><?= 1 ?></p>', 'head-content' ), $make( '<?xml version="1.0"?><svg></svg>', 'body-content' ) )
);
$php_resave = slim_snippets_activate( $make( '<p><?php echo 1; ?></p>', 'footer-content' ), true );
$php_cs     = array_values( slim_snippets_cs_check( array( $make( '<p><?php echo 1; ?></p>', 'footer-content' ) ) ) );
$check(
	0 === strpos( get_post_field( 'post_content', $php_html ), '<?php' ) && "echo 'slim check';" === get_post_field( 'post_content', $php_plain )
	&& '<?php echo 1; ?>' === get_post_field( 'post_content', $php_edit )
	&& array( 'error', 'error', 'error', 'ok' ) === $php_states && false !== strpos( get_post_meta( $php_html, '_slim_snippets_error', true ), 'PHP scope' )
	&& 'error' === $php_resave[0] && false !== strpos( $php_resave[1], 'PHP scope' ) && false !== strpos( $php_cs[0], 'PHP scope' ),
	'PHP in HTML snippets keeps its tag and is refused; <?xml allowed; PHP snippets lose the tag: ' . wp_json_encode( array( $php_states, $php_resave, $php_cs, get_post_field( 'post_content', $php_edit ) ) )
);

// 52. PHP without its opening tag is refused in HTML scopes too: a PHP snippet
// switched to an HTML scope (saving removed its tag), and a leftover from 1.7.3,
// which removed the tag from HTML snippets as well. HTML, plain text,
// JavaScript, and comments are not PHP.
$switched = $make( "<?php\nadd_action( 'wp_footer', function () {\n\techo '<!-- slim check -->';\n} );" );
update_post_meta( $switched, '_slim_snippets_scope', 'footer-content' );
$no_tag_states = array(
	slim_snippets_activate( $switched )[0],
	slim_snippets_activate( $make( 'echo 1; ', 'head-content' ), true )[0],
);
$not_php = array_filter(
	array(
		"<!-- Google tag -->\n<script async src=\"https://www.googletagmanager.com/gtag/js?id=G-X\"></script>\n<script>\n\twindow.dataLayer = window.dataLayer || [];\n</script>",
		'<meta name="robots" content="noindex" />',
		'<script type="application/ld+json">{"@type":"Organization"}</script>',
		'Call us; we answer.',
		'window.dataLayer = window.dataLayer || [];',
		'<!-- note -->',
		'/* note */',
		"  \n",
	),
	fn( $code ) => '' !== slim_snippets_tag_error( 'body-content', $code )
);
$check(
	0 === strpos( get_post_field( 'post_content', $switched ), 'add_action' ) && array( 'error', 'error' ) === $no_tag_states
	&& 'draft' === get_post_status( $switched ) && array() === $not_php,
	'PHP without its tag refused in HTML scopes (scope switch, 1.7.3 leftover); HTML, text, JS, comments allowed: ' . wp_json_encode( array( $no_tag_states, array_values( $not_php ) ) )
);

// 53. PHP in CSS and JavaScript: <?php and <?= are refused, also in an active
// snippet saved again, which turns off with a notice saying so (CSS with its own
// <style> tag stays active with a warning). A bare <?, as in JavaScript regular
// expressions, is fine there. In HTML any <? but <?xml is refused.
$tag_states = array(
	slim_snippets_activate( $make( "<? echo 'slim check'; ?>", 'footer-content' ) )[0],
	slim_snippets_activate( $make( '<p><?echo 1?></p>', 'footer-content' ) )[0],
	slim_snippets_activate( $make( "<?php echo 'red'; ?>\nbody { color: red; }", 'site-css' ) )[0],
	slim_snippets_activate( $make( 'var x = "<?= 1 ?>";', 'site-footer-js' ) )[0],
	slim_snippets_activate( $make( "<?php echo 'red'; ?>\nbody { color: red; }", 'site-css' ), true )[0],
	slim_snippets_activate( $make( '<style>body { color: red; }</style>', 'site-css' ), true )[0],
	slim_snippets_activate( $make( '<?xml version="1.0"?><svg></svg>', 'footer-content' ) )[0],
	slim_snippets_activate( $make( "<?php\n\$slim_check = 1;" ) )[0],
	slim_snippets_activate( $make( "var slim_a = /^<?([^>]*)>?$/;\nvar slim_b = s.split( '<? ' );", 'site-footer-js' ) )[0],
	slim_snippets_activate( $make( 'body { color: <?= 1 ?>; }', 'site-css' ) )[0],
	slim_snippets_activate( $make( '<p><?php echo 1; ?></p>', 'footer-content' ) )[0],
	slim_snippets_activate( $make( "var slim_x = '<?xml version=\"1.0\"?>';", 'site-footer-js' ) )[0],
	slim_snippets_activate( $make( '<style><?php echo 1; ?></style>', 'site-css' ), true )[0],
);
$to_off = $make( 'var slim_check = "<?= 1 ?>";', 'site-footer-js' );
slim_snippets_set_status( $to_off, 'publish' );
delete_transient( 'slim_snippets_notices_' . get_current_user_id() );
$_POST = array(
	'slim_snippets_nonce'  => wp_create_nonce( 'slim_snippets_save' ),
	'post_ID'              => $to_off,
	'slim_snippets_action' => 'save',
	'slim_snippets_scope'  => 'site-footer-js',
);
wp_update_post( array( 'ID' => $to_off ) );
$_POST     = array();
$off_notes = wp_list_pluck( (array) get_transient( 'slim_snippets_notices_' . get_current_user_id() ), 1 );
$check(
	array( 'error', 'error', 'error', 'error', 'error', 'ok', 'ok', 'ok', 'ok', 'error', 'error', 'ok', 'error' ) === $tag_states
	&& 'draft' === get_post_status( $to_off )
	&& array( '"slim check" was turned off: ' . slim_snippets_tag_error( 'site-footer-js', '<?= 1 ?>' ) ) === $off_notes
	&& slim_snippets_tag_error( 'site-footer-js', '<?= 1 ?>' ) === get_post_meta( $to_off, '_slim_snippets_error', true ),
	'PHP tags: HTML any <?, CSS and JS <?php and <?= (regex <? allowed); saving an active one turns it off and says so: ' . wp_json_encode( array( $tag_states, get_post_status( $to_off ), $off_notes ) )
);

// 55. An update is installed only if its zip is signed with one of the plugin's
// keys and is not older than the installed version. Everything else is refused
// and its download deleted. The check also covers an update from another URL
// and a zip another filter already supplied; other plugins' downloads make no
// request. WordPress's own trusted keys are not changed.
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
$sig_pair  = sodium_crypto_sign_keypair();
$sig_other = sodium_crypto_sign_keypair();
$sig_keys  = array( base64_encode( sodium_crypto_sign_publickey( $sig_pair ) ) );
$sig_files = array();
$sig_zip   = function ( $version ) use ( &$sig_files ) {
	$file        = wp_tempnam( 'slim-check.zip' );
	$sig_files[] = $file;
	unlink( $file );
	( new PclZip( $file ) )->create( array( array( PCLZIP_ATT_FILE_NAME => 'slim-snippets/slim-snippets.php', PCLZIP_ATT_FILE_CONTENT => "<?php\n/**\n * Version:           $version\n */\n" ) ) );
	return file_get_contents( $file );
};
$sign      = function ( $zip, $pair ) {
	return base64_encode( sodium_crypto_sign_detached( hash( 'sha384', $zip, true ), sodium_crypto_sign_secretkey( $pair ) ) ) . "\n";
};
$sig_new   = $sig_zip( '99.0.0' );
$sig_same  = $sig_zip( SLIM_SNIPPETS_VERSION );
$sig_old   = $sig_zip( '0.0.1' );
$sig_tamp  = $sig_new;
$sig_tamp[ strlen( $sig_tamp ) - 1 ] = chr( ord( $sig_tamp[ strlen( $sig_tamp ) - 1 ] ) ^ 1 );
$sig_body  = '';
$sig_sig   = null;
$sig_calls = array();
$sig_temp  = array();
$sig_mock  = function ( $pre, $args, $url ) use ( &$sig_body, &$sig_sig, &$sig_calls, &$sig_temp ) {
	$sig_calls[] = $url;
	$is_sig      = '.sig' === substr( $url, -4 );
	if ( $is_sig && is_wp_error( $sig_sig ) ) {
		return $sig_sig;
	}
	if ( ! empty( $args['filename'] ) ) {
		$sig_temp[] = $args['filename'];
		file_put_contents( $args['filename'], $sig_body );
	}
	$code = $is_sig && null === $sig_sig ? 404 : 200;
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => $is_sig ? (string) $sig_sig : '', 'headers' => array(), 'cookies' => array() );
};
$sig_up    = new WP_Upgrader( new Automatic_Upgrader_Skin() );
$sig_up->init();
$sig_mine  = array( 'plugin' => $mine );
$sig_run   = function ( $body, $sig, $package, $extra, $reply = false ) use ( &$sig_body, &$sig_sig, $sig_up, $sig_keys ) {
	$sig_body = $body;
	$sig_sig  = $sig;
	$got      = slim_snippets_checked_download( $reply, $package, $sig_up, $extra, $sig_keys );
	if ( is_string( $got ) && is_file( $got ) ) {
		$same = file_get_contents( $got ) === $body;
		unlink( $got );
		return $same ? 'ok' : 'wrong file';
	}
	return is_wp_error( $got ) ? $got->get_error_code() : $got;
};
$sig_filter = has_filter( 'wp_trusted_keys' );
add_filter( 'pre_http_request', $sig_mock, 10, 3 );
$sig_got   = array(
	'signed'         => $sig_run( $sig_new, $sign( $sig_new, $sig_pair ), $zip, $sig_mine ),
	'same version'   => $sig_run( $sig_same, $sign( $sig_same, $sig_pair ), $zip, $sig_mine ),
	'second line'    => $sig_run( $sig_new, $sign( $sig_new, $sig_other ) . $sign( $sig_new, $sig_pair ), $zip, $sig_mine ),
	'replaced reply' => $sig_run( $sig_new, $sign( $sig_new, $sig_pair ), $zip, $sig_mine, '/tmp/other.zip' ),
	'tampered'       => $sig_run( $sig_tamp, $sign( $sig_new, $sig_pair ), $zip, $sig_mine ),
	'wrong key'      => $sig_run( $sig_new, $sign( $sig_new, $sig_other ), $zip, $sig_mine ),
	'no signature'   => $sig_run( $sig_new, null, $zip, $sig_mine ),
	'garbage'        => $sig_run( $sig_new, '<html>', $zip, $sig_mine ),
	'request failed' => $sig_run( $sig_new, new WP_Error( 'http_request_failed', 'down' ), $zip, $sig_mine ),
	'old version'    => $sig_run( $sig_old, $sign( $sig_old, $sig_pair ), $zip, $sig_mine ),
	'not a zip'      => $sig_run( 'text', $sign( 'text', $sig_pair ), $zip, $sig_mine ),
	'other URL'      => $sig_run( $sig_new, null, 'https://example.com/a.zip', $sig_mine ),
	'install'        => $sig_run( $sig_new, null, $zip, array() ),
);
// The plugin's own hook, with its real keys.
$sig_sig   = $sign( $sig_new, $sig_pair );
$sig_body  = $sig_new;
$sig_hook  = apply_filters( 'upgrader_pre_download', false, $zip, $sig_up, $sig_mine );
$sig_calls = array();
$sig_skip  = array(
	$sig_run( $sig_new, null, 'https://example.com/other.zip', array( 'plugin' => 'other/other.php' ) ),
	$sig_run( $sig_new, null, 'https://github.com/other/slim-snippets/releases/download/v1/slim-snippets.zip', array() ),
	$sig_run( $sig_new, null, 'https://example.com/other.zip', array(), '/tmp/other.zip' ),
);
remove_filter( 'pre_http_request', $sig_mock, 10 );
$sig_left  = array_filter( array_unique( $sig_temp ), 'file_exists' );
array_map( 'wp_delete_file', array_merge( $sig_files, $sig_left ) );
$sig_want  = array(
	'signed'         => 'ok',
	'same version'   => 'ok',
	'second line'    => 'ok',
	'replaced reply' => 'ok',
	'tampered'       => 'signature_verification_failed',
	'wrong key'      => 'signature_verification_failed',
	'no signature'   => 'signature_verification_no_signature',
	'garbage'        => 'signature_verification_failed',
	'request failed' => 'http_request_failed',
	'old version'    => 'slim_snippets_old_version',
	'not a zip'      => 'slim_snippets_old_version',
	'other URL'      => 'signature_verification_no_signature',
	'install'        => 'signature_verification_no_signature',
);
$check(
	$sig_want === $sig_got && is_wp_error( $sig_hook ) && 'signature_verification_failed' === $sig_hook->get_error_code()
	&& array( false, false, '/tmp/other.zip' ) === $sig_skip && array() === $sig_calls
	&& array() === $sig_left && $sig_temp && has_filter( 'wp_trusted_keys' ) === $sig_filter,
	'only a signed zip that is not older is installed: ' . wp_json_encode( array( $sig_got, $sig_skip, $sig_calls, array_values( $sig_left ) ) )
);

// 56. The plugin has two different signing keys, each a valid Ed25519 public key.
$sig_raw = array_unique( array_map( 'base64_decode', SLIM_SNIPPETS_SIGNING_KEYS ) );
$check(
	2 === count( $sig_raw ) && array( 32, 32 ) === array_map( 'strlen', array_values( $sig_raw ) ),
	'two signing keys: ' . wp_json_encode( SLIM_SNIPPETS_SIGNING_KEYS )
);

// 57. Import fields: a missing field gets its default, and so does a blank or
// non-numeric priority. A priority is kept in the edit screen's range (0 to
// 2147483647). A scope or code of the wrong type skips the snippet with a
// note that names it; any other field of the wrong type counts as missing.
// None of it raises a PHP warning.
$fields = array(
	'missing'     => array( array( 'name' => 'f missing' ), array( 'global', '', '', 10 ) ),
	'blank'       => array( array( 'name' => 'f blank', 'code' => '', 'desc' => '', 'priority' => '' ), array( 'global', '', '', 10 ) ),
	'null'        => array( array( 'name' => 'f null', 'scope' => null, 'code' => null, 'desc' => null, 'priority' => null ), array( 'global', '', '', 10 ) ),
	'text prio'   => array( array( 'name' => 'f text', 'priority' => 'high' ), array( 'global', '', '', 10 ) ),
	'string prio' => array( array( 'name' => 'f string', 'priority' => '7' ), array( 'global', '', '', 7 ) ),
	'negative'    => array( array( 'name' => 'f negative', 'priority' => -5 ), array( 'global', '', '', 0 ) ),
	'fraction'    => array( array( 'name' => 'f fraction', 'priority' => 2.9 ), array( 'global', '', '', 2 ) ),
	'huge'        => array( array( 'name' => 'f huge', 'priority' => 1e20 ), array( 'global', '', '', 2147483647 ) ),
	'wrong types' => array( array( 'name' => array( 'x' ), 'desc' => array( 'x' ), 'priority' => array( 1 ), 'tags' => array( array( 'x' ), 'alpha' ) ), array( 'global', '', '', 10 ) ),
	'blank scope' => array( array( 'name' => 'f scope', 'scope' => '' ), array( 'skipped', '"f scope": unsupported scope ""' ) ),
	'array scope' => array( array( 'name' => 'f scope', 'scope' => array( 'global' ) ), array( 'skipped', '"f scope": unsupported scope ""' ) ),
	'array code'  => array( array( 'name' => 'f code', 'code' => array( 'x' ) ), array( 'skipped', '"f code": the code is not text' ) ),
);
$warn = array();
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
	function ( $no, $str ) use ( &$warn ) {
		$warn[] = $str;
		return true;
	},
	E_WARNING | E_NOTICE
);
$got = array();
$ids = array();
foreach ( $fields as $label => list( $in ) ) {
	list( $state, $note, $id ) = slim_snippets_import_snippet( $in );
	if ( $id ) {
		$slim_made[]  = $id;
		$ids[ $label ] = $id;
		$post          = get_post( $id );
		$got[ $label ] = array( slim_snippets_scope( $id ), $post->post_content, $post->post_excerpt, (int) $post->menu_order );
	} else {
		$got[ $label ] = array( $state, $note );
	}
}
restore_error_handler();
$odd = $ids['wrong types'] ?? 0;
$check(
	array_map( fn( $f ) => $f[1], $fields ) === $got && ! $warn
	&& slim_snippets_default_title( $odd ) === get_the_title( $odd ) && array( 'alpha' ) === wp_get_post_terms( $odd, 'slim_snippet_tag', array( 'fields' => 'names' ) ),
	'import field defaults and wrong types: ' . wp_json_encode( array( $got, $warn ) )
);

// 58. Nothing runs for a logged-out visitor (no nopriv or AJAX hooks). The
// Editor and Subscriber from check 48 have none of the snippet and tag
// capabilities, and a bulk action from the Editor is refused. Settings saves
// with the snippets capability. (Multisite: only super admins have
// manage_network_options, as slim_snippets_cap() intends.)
$open = preg_grep( '/^(admin_post_nopriv|wp_ajax|wp_ajax_nopriv)_slim/', array_keys( $GLOBALS['wp_filter'] ) );
$caps = array_diff( array_unique( array_merge( array_values( (array) get_post_type_object( 'slim_snippet' )->cap ), array_values( (array) get_taxonomy( 'slim_snippet_tag' )->cap ) ) ), array( 'read' ) );
$held = array();
foreach ( $slim_users as $user ) {
	foreach ( $caps as $cap ) {
		if ( user_can( $user, $cap ) ) {
			$held[] = "$user: $cap";
		}
	}
}
add_filter( 'wp_die_handler', $die, PHP_INT_MAX );
wp_set_current_user( $slim_users[0] );
try {
	apply_filters( 'handle_bulk_actions-edit-slim_snippet', '', 'slim_snippets_activate', array( $target ) );
	$bulk = 'not refused';
} catch ( RuntimeException $e ) {
	$bulk = $e->getMessage();
}
array_splice( $GLOBALS['wp_current_filter'], $depth );
remove_filter( 'wp_die_handler', $die, PHP_INT_MAX );
wp_set_current_user( $admin );
$check(
	! $open && array( slim_snippets_cap() ) === array_values( $caps ) && ! $held && false !== strpos( $bulk, 'not allowed' ) && 'draft' === get_post_status( $target )
	&& slim_snippets_cap() === apply_filters( 'option_page_capability_slim-snippets', 'manage_options' ),
	'no logged-out hooks, no snippet capabilities for Editor or Subscriber, bulk action refused: ' . wp_json_encode( array( $open, array_values( $caps ), $held, $bulk ) )
);

// 59. When GitHub answers with an error (rate limit, server error, a body that
// is not JSON) or readme.txt cannot be read, no update is offered: without the
// readme's Requires PHP, WordPress could install one the site cannot run. A
// zip that fails to download after its signature was read is refused.
$gh_api    = null;
$gh_readme = null;
$gh_reply  = function ( $code, $body = '' ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => $body, 'headers' => array(), 'cookies' => array() );
};
$gh_mock   = function ( $pre, $args, $url ) use ( &$gh_api, &$gh_readme ) {
	if ( false !== strpos( $url, 'raw.githubusercontent.com/chrishajer/slim-snippets/' ) ) {
		return $gh_readme;
	}
	return false !== strpos( $url, 'api.github.com/repos/chrishajer/slim-snippets/releases/latest' ) ? $gh_api : $pre;
};
add_filter( 'pre_http_request', $gh_mock, 10, 3 );
$gh_cases = array(
	'rate limit'   => array( $gh_reply( 403, '{"message":"API rate limit exceeded"}' ), $gh_reply( 200, $slim_readme ) ),
	'server error' => array( $gh_reply( 500, '' ), $gh_reply( 200, $slim_readme ) ),
	'not JSON'     => array( $gh_reply( 200, '<html>' ), $gh_reply( 200, $slim_readme ) ),
	'readme 404'   => array( $release( $zip ), $gh_reply( 404, '404: Not Found' ) ),
	'readme down'  => array( $release( $zip ), new WP_Error( 'http_request_failed', 'down' ) ),
	'all good'     => array( $release( $zip ), $gh_reply( 200, $slim_readme ) ),
);
$gh_got = array();
foreach ( $gh_cases as $label => list( $gh_api, $gh_readme ) ) {
	$offer            = slim_snippets_update_check( false, array(), $mine );
	$gh_got[ $label ] = is_array( $offer ) ? $offer['version'] : $offer;
}
// The signature reads fine, then the zip download fails.
$gh_zip   = function ( $pre, $args, $url ) use ( $gh_reply ) {
	return '.sig' === substr( $url, -4 ) ? $gh_reply( 200, "c2ln\n" ) : new WP_Error( 'http_request_failed', 'zip down' );
};
remove_filter( 'pre_http_request', $gh_mock, 10 );
add_filter( 'pre_http_request', $gh_zip, 10, 3 );
$gh_down = slim_snippets_checked_download( false, $zip, $sig_up, $sig_mine );
remove_filter( 'pre_http_request', $gh_zip, 10 );
$check(
	array( 'rate limit' => false, 'server error' => false, 'not JSON' => false, 'readme 404' => false, 'readme down' => false, 'all good' => '9.0.0' ) === $gh_got
	&& is_wp_error( $gh_down ) && 'zip down' === $gh_down->get_error_message(),
	'no update offered when GitHub fails; zip download failure refused: ' . wp_json_encode( array( $gh_got, is_wp_error( $gh_down ) ? $gh_down->get_error_message() : $gh_down ) )
);

// 60. Import reads only files PHP uploaded: a path to any other file (here
// wp-config.php) is not read. It, a file that did not arrive (over PHP's
// upload_max_filesize), and a file that is not JSON are named in the notice.
// An empty file slot adds no note.
$up_key   = 'slim_snippets_notices_' . $admin;
$up_files = $_FILES;
$_FILES   = array(
	'slim_snippets_files' => array(
		'name'     => array( 'config.json', 'big.json', '' ),
		'tmp_name' => array( ABSPATH . 'wp-config.php', '', '' ),
		'error'    => array( UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_NO_FILE ),
	),
);
$_REQUEST['_wpnonce'] = wp_create_nonce( 'slim_snippets_import' );
$before               = $latest();
delete_transient( $up_key );
add_filter( 'wp_redirect', $stop, 0 ); // Before WP-CLI's redirect warning.
try {
	do_action( 'admin_post_slim_snippets_import' );
} catch ( RuntimeException $e ) {
	unset( $e ); // The redirect after the import.
}
array_splice( $GLOBALS['wp_current_filter'], $depth );
remove_filter( 'wp_redirect', $stop, 0 );
$_FILES = $up_files;
unset( $_REQUEST['_wpnonce'] );
$up_notice = (array) get_transient( $up_key );
$up_notes  = isset( $up_notice[0][2] ) ? (array) $up_notice[0][2] : array();
delete_transient( $up_key );
list( , $bad_notes ) = slim_snippets_import_files( array( array( 'bad.json', json_decode( '{"snippets": [', true ) ) ), 'inactive' );
$check(
	$before === $latest() && 'warning' === ( $up_notice[0][0] ?? '' )
	&& array( '"config.json" could not be uploaded.', '"big.json" could not be uploaded.' ) === $up_notes
	&& array( '"bad.json" is not a snippets export.' ) === $bad_notes,
	'import reads only uploaded files; failed and malformed uploads are named: ' . wp_json_encode( array( $up_notice, $bad_notes ) )
);

// 61. A snippet already here (same name and code, active or inactive, line
// endings ignored) is not imported again, also when it is in the same file
// twice; an untitled one matches its "Snippet <ID>" copy. A snippet with the
// same name and other code is imported.
$rep_file = array(
	'snippets' => array(
		array( 'name' => 'rep one', 'code' => "// rep\n// one" ),
		array( 'name' => '', 'code' => '// rep untitled' ),
	),
);
$before = $latest();
list( $rep_first ) = slim_snippets_import_files( array( array( 'rep.json', $rep_file ) ), 'active' );
$rep_file['snippets'][0]['code'] = "// rep\r\n// one";
$rep_file['snippets'][]           = array( 'name' => 'rep one', 'code' => '// rep other' );
$rep_file['snippets'][]           = array( 'name' => 'rep one', 'code' => '// rep other' );
list( $rep_again, $rep_notes ) = slim_snippets_import_files( array( array( 'rep.json', $rep_file ) ), 'active' );
$rep_ids = array();
foreach ( get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => array( 'publish', 'draft' ), 'numberposts' => -1, 'fields' => 'ids' ) ) as $new_id ) {
	if ( $new_id > $before ) {
		$slim_made[] = $new_id;
		$rep_ids[]   = $new_id;
	}
}
$check(
	2 === $rep_first['active'] && 1 === $rep_again['active'] && 3 === $rep_again['skipped'] && 3 === count( $rep_ids )
	&& array( '"rep one": already in Slim Snippets', '"": already in Slim Snippets', '"rep one": already in Slim Snippets' ) === array_values( $rep_notes ),
	'importing again skips snippets already here: ' . wp_json_encode( array( $rep_first, $rep_again, $rep_notes ) )
);
foreach ( $rep_ids as $id ) {
	slim_snippets_set_status( $id, 'draft' );
}
// Names are kept as typed: "<head>", two spaces, and "%20" stay, and only
// control characters such as a line break become a space. A snippet is still
// skipped as a copy of its own export, and of a snippet imported before 1.9.0,
// whose name lost that text. Migrate keeps names the same way.
$rep_raw  = $make( '// rep raw name', 'global', array( 'post_title' => 'rep <head>  meta %20 x' ) );
$rep_back = slim_snippets_export_data( array( $rep_raw ) );
$rep_old  = $make( '// rep old import', 'global', array( 'post_title' => 'rep meta x' ) );
$before   = $latest();
list( $rep_raw_counts, $rep_raw_notes ) = slim_snippets_import_files(
	array(
		array( 'rep-raw.json', $rep_back ),
		array(
			'rep-new.json',
			array(
				'snippets' => array(
					array( 'name' => 'rep <head>  meta %20 x', 'code' => '// rep old import' ),
					array( 'name' => " rep <b>new</b>  %41\nline\t ", 'code' => '// rep new name' ),
				),
			),
		),
	),
	'inactive'
);
$rep_raw_new = array();
foreach ( get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => array( 'publish', 'draft' ), 'numberposts' => -1, 'fields' => 'ids' ) ) as $new_id ) {
	if ( $new_id > $before ) {
		$slim_made[]   = $new_id;
		$rep_raw_new[] = $new_id;
	}
}
$rep_cs = slim_snippets_cs_plan( array( $cs_row( "rep <i>cs</i>\r\nname", '// rep cs name', 1 ) ) );
$check(
	2 === $rep_raw_counts['skipped'] && 1 === count( $rep_raw_new )
	&& 'rep <b>new</b>  %41 line' === get_post_field( 'post_title', $rep_raw_new[0] ?? 0 )
	&& array( '"rep <head>  meta %20 x": already in Slim Snippets', '"rep <head>  meta %20 x": already in Slim Snippets' ) === array_values( $rep_raw_notes )
	&& 'rep <i>cs</i> name' === $rep_cs[0]['snippet']['name'],
	'imported and migrated names are kept as typed; copies are still skipped: ' . wp_json_encode( array( $rep_raw_counts, $rep_raw_notes, get_post_field( 'post_title', $rep_raw_new[0] ?? 0 ), $rep_cs[0]['snippet']['name'] ) )
);
// Two snippets with the same code whose names match once compared: the
// active one is the copy, whatever their dates, so Migrate does not activate
// the inactive one and run the code twice.
$rep_draft = $make( '// rep pair', 'global', array( 'post_title' => 'rep pair <x>', 'post_date' => '2001-01-01 00:00:00' ) );
$rep_live  = $make( '// rep pair', 'global', array( 'post_title' => 'rep pair' ) );
slim_snippets_set_status( $rep_live, 'publish' );
$rep_pair = slim_snippets_cs_plan( array( $cs_row( 'rep pair', '// rep pair', 1 ) ) );
slim_snippets_set_status( $rep_live, 'draft' );
$check(
	'skip' === $rep_pair[0]['result'] && 0 === $rep_pair[0]['existing'],
	'an active snippet is the copy over an older inactive one with the same name and code: ' . wp_json_encode( $rep_pair[0] )
);
// A name imported before 1.9.0 kept control characters such as DEL; its export
// still matches. With the title filters of a user who cannot post unfiltered
// HTML (kses turns "&" into "&amp;"), importing again still finds the copy.
$make( '// rep del', 'global', array( 'post_title' => "rep a\x7Fb" ) );
$rep_del_file = array( 'snippets' => array( array( 'name' => "rep a\x7Fb", 'code' => '// rep del' ) ) );
// A control byte that kses deletes, such as \x01, in a name imported before
// 1.9.0: saved as is, and saved through kses, which deleted it.
$make( '// rep ctrl', 'global', array( 'post_title' => "rep a\x01b" ) );
$rep_del_file['snippets'][] = array( 'name' => "rep a\x01b", 'code' => '// rep ctrl' );
$make( '// rep ctrl kses', 'global', array( 'post_title' => 'rep cd' ) );
$rep_del_file['snippets'][] = array( 'name' => "rep c\x01d", 'code' => '// rep ctrl kses' );
// Saved without the title filters, so "&" is stored as is.
$make( '// rep raw amp', 'global', array( 'post_title' => 'rep c & d' ) );
$rep_del_file['snippets'][] = array( 'name' => 'rep c & d', 'code' => '// rep raw amp' );
// An encoded tag, tab, and space match the typed ones.
$make( '// rep encoded', 'global', array( 'post_title' => "rep <head>\t meta" ) );
$rep_del_file['snippets'][] = array( 'name' => 'rep &lt;head&gt;&#9;&#32;meta', 'code' => '// rep encoded' );
kses_init_filters();
// A name gets the same key as typed and as the title filters save it, so
// whether a copy is found does not depend on who saved it or who imports.
list( $rep_key_of ) = slim_snippets_copies();
$rep_key_diff       = array();
foreach ( array( "a\x01b", "a\tb", "a\x7Fb", 'R&D <tag', 'a <b c', 'a & <b', 'a > b <c', 'a </ b', 'Hook <script>x</script>', 'x <3 y', 'a < b', 'a <b>bold</b>', '<!-- c --> n', 'a <x y="1"> b', 'a &copy; b', 'a & b', 'a &foo; b', 'a <<b>> c', 'a > b', "Tom's", 'a "q" b', '<style>p{}</style> s', 'a <p onclick=x>t</p>' ) as $rep_name ) {
	$rep_saved = wp_unslash( sanitize_post_field( 'post_title', wp_slash( $rep_name ), 0, 'db' ) );
	if ( $rep_key_of( $rep_name, '' ) !== $rep_key_of( $rep_saved, '' ) ) {
		$rep_key_diff[] = array( $rep_name, $rep_saved );
	}
}
$rep_amp_file = array( 'snippets' => array( array( 'name' => 'rep a & b', 'code' => '// rep amp' ) ) );
$before       = $latest();
list( $rep_amp_first ) = slim_snippets_import_files( array( array( 'rep-amp.json', $rep_amp_file ) ), 'inactive' );
list( $rep_amp_again ) = slim_snippets_import_files( array( array( 'rep-amp.json', $rep_amp_file ), array( 'rep-del.json', $rep_del_file ) ), 'inactive' );
kses_remove_filters();
$rep_amp_new = array();
foreach ( get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => array( 'publish', 'draft' ), 'numberposts' => -1, 'fields' => 'ids' ) ) as $new_id ) {
	if ( $new_id > $before ) {
		$slim_made[]   = $new_id;
		$rep_amp_new[] = $new_id;
	}
}
$rep_amp_id = $rep_amp_new[0] ?? 0;
$check(
	1 === $rep_amp_first['inactive'] && 'rep a &amp; b' === get_post_field( 'post_title', $rep_amp_id )
	&& 6 === $rep_amp_again['skipped'] && 0 === $rep_amp_again['inactive'] && 1 === count( $rep_amp_new ) && ! $rep_key_diff,
	'copies are found by the name as saved, also for a name with control characters: ' . wp_json_encode( array( $rep_amp_first, $rep_amp_again, get_post_field( 'post_title', $rep_amp_id ), $rep_key_diff ) )
);

// 62. Boundary values: priority 0 and 2147483647 are stored as is and order
// the active list; an empty PHP or CSS snippet can be activated; a 1,000
// character name and a 60,000 character description round-trip through
// export and import.
$edge_low  = $make( '// edge low', 'global', array( 'menu_order' => 0 ) );
$edge_high = $make( '// edge high', 'global', array( 'menu_order' => 2147483647 ) );
$edge_php  = $make( '' );
$edge_css  = $make( '', 'site-css' );
$edge_ok   = array();
foreach ( array( $edge_low, $edge_high, $edge_php, $edge_css ) as $id ) {
	$edge_ok[] = slim_snippets_activate( $id )[0];
}
$edge_order = array_values( array_intersect( array_column( (array) get_option( 'slim_snippets_active' ), 0 ), array( $edge_low, $edge_high ) ) );
foreach ( array( $edge_low, $edge_high, $edge_php, $edge_css ) as $id ) {
	slim_snippets_set_status( $id, 'draft' );
}
$edge_name = str_repeat( 'n', 1000 );
$edge_desc = str_repeat( "description line\n", 3529 ) . 'end';
$edge_long = $make( '// edge long', 'global', array( 'post_title' => $edge_name, 'post_excerpt' => $edge_desc ) );
$edge_data = slim_snippets_export_data( array( $edge_long ) );
list( , , $edge_copy ) = slim_snippets_import_snippet( $edge_data['snippets'][0] );
$slim_made[] = $edge_copy;
$check(
	array( 'ok', 'ok', 'ok', 'ok' ) === $edge_ok && array( $edge_low, $edge_high ) === $edge_order
	&& 0 === (int) get_post_field( 'menu_order', $edge_low ) && 2147483647 === (int) get_post_field( 'menu_order', $edge_high )
	&& $edge_name === get_post_field( 'post_title', $edge_copy ) && $edge_desc === get_post_field( 'post_excerpt', $edge_copy ),
	'boundary priorities, empty snippets, long name and description: ' . wp_json_encode( array( $edge_ok, $edge_order, strlen( get_post_field( 'post_excerpt', $edge_copy ) ) ) )
);

// 63. Safe mode, for a user who can manage snippets: the runner runs no
// snippet, and every admin screen says so with a link that turns it off. A
// Subscriber's request with the same parameter still runs snippets.
$safe_ran  = 0;
$safe_id   = $make( "\$GLOBALS['slim_check_safe'] = ( \$GLOBALS['slim_check_safe'] ?? 0 ) + 1;" );
$safe_only = fn() => array( array( $safe_id, 'global', "\$GLOBALS['slim_check_safe'] = ( \$GLOBALS['slim_check_safe'] ?? 0 ) + 1;" ) );
add_filter( 'pre_option_slim_snippets_active', $safe_only );
$safe_uri                            = $_SERVER['REQUEST_URI'] ?? null;
$_REQUEST['slim-snippets-safe-mode'] = '1';
$_SERVER['REQUEST_URI']              = '/wp-admin/edit.php?post_type=slim_snippet&slim-snippets-safe-mode=1';
slim_snippets_run();
$safe_admin = $GLOBALS['slim_check_safe'] ?? 0;
ob_start();
slim_snippets_admin_notices();
$safe_notice = ob_get_clean();
wp_set_current_user( $slim_users[1] );
slim_snippets_run();
$safe_sub = $GLOBALS['slim_check_safe'] ?? 0;
wp_set_current_user( $admin );
unset( $_REQUEST['slim-snippets-safe-mode'], $GLOBALS['slim_check_safe'] );
// Later checks run queries, which read the request URI.
$_SERVER['REQUEST_URI'] = $safe_uri;
if ( null === $safe_uri ) {
	unset( $_SERVER['REQUEST_URI'] );
}
remove_filter( 'pre_option_slim_snippets_active', $safe_only );
$check(
	0 === $safe_admin && 1 === $safe_sub && false !== strpos( $safe_notice, 'safe mode is on' )
	&& false !== strpos( $safe_notice, 'href="/wp-admin/edit.php?post_type=slim_snippet">Turn off safe mode' ),
	'safe mode runs no snippet, says so, and links out of it: ' . wp_json_encode( array( $safe_admin, $safe_sub, $safe_notice ) )
);

// 64. The Sort order screen option sorts the snippets list, and marks that
// column's arrow, until a column heading is clicked. Recently Active and
// search results keep their own order. No choice, or one that is not in the
// list, is ID, newest first. The choices are in alphabetical order, and only a
// listed choice with Screen Options' nonce is saved.
require_once ABSPATH . 'wp-admin/includes/post.php';
$sort_was   = get_user_meta( $slim_admin, 'slim_snippets_sort', true );
$sort_order = function ( $sort, $get = array() ) use ( $slim_admin, $wpdb ) {
	global $wp_query;
	null === $sort ? delete_user_meta( $slim_admin, 'slim_snippets_sort' ) : update_user_meta( $slim_admin, 'slim_snippets_sort', $sort );
	$_GET = $get + array( 'post_type' => 'slim_snippet' );
	wp_edit_posts_query( $_GET );
	$marked = array_filter( apply_filters( 'manage_edit-slim_snippet_sortable_columns', array() ), 'is_array' );
	$_GET   = array();
	$by     = trim( preg_replace( '/\s+/', ' ', strstr( strstr( $wp_query->request, 'ORDER BY' ), 'LIMIT', true ) ) );
	return array( str_replace( "{$wpdb->posts}.", '', $by ), $marked );
};
$sort_want = array(
	'id_desc'       => array( 'ORDER BY ID DESC', array( 'slim_id' => array( 'ID', false, '', '', 'desc' ) ) ),
	'id_asc'        => array( 'ORDER BY ID ASC', array( 'slim_id' => array( 'ID', false, '', '', 'asc' ) ) ),
	'modified_desc' => array( 'ORDER BY post_modified DESC, post_title ASC', array( 'slim_modified' => array( 'modified', false, '', '', 'desc' ) ) ),
	'modified_asc'  => array( 'ORDER BY post_modified ASC, post_title ASC', array( 'slim_modified' => array( 'modified', false, '', '', 'asc' ) ) ),
	'title_asc'     => array( 'ORDER BY post_title ASC', array( 'title' => array( 'title', false, '', '', 'asc' ) ) ),
	'title_desc'    => array( 'ORDER BY post_title DESC', array( 'title' => array( 'title', false, '', '', 'desc' ) ) ),
	'priority_desc' => array( 'ORDER BY menu_order DESC, post_title ASC', array( 'slim_priority' => array( 'menu_order', false, '', '', 'desc' ) ) ),
	'priority_asc'  => array( 'ORDER BY menu_order ASC, post_title ASC', array( 'slim_priority' => array( 'menu_order', false, '', '', 'asc' ) ) ),
);
$sort_got = array();
foreach ( array_keys( $sort_want ) as $sort ) {
	$sort_got[ $sort ] = $sort_order( $sort );
}
$sort_other = array(
	'none'     => $sort_order( null ),
	'invalid'  => $sort_order( 'bogus' ),
	'inactive' => $sort_order( 'priority_asc', array( 'post_status' => 'draft' ) ),
	'clicked'  => $sort_order( 'priority_asc', array( 'orderby' => 'title', 'order' => 'asc' ) ),
	'search'   => $sort_order( 'priority_asc', array( 's' => 'slim check' ) ),
	'recent'   => $sort_order( 'priority_asc', array( 'post_status' => 'draft', 'slim_recent' => '1' ) ),
);
// The panel's dropdown, with the current choice selected.
$sort_html   = apply_filters( 'screen_settings', '', WP_Screen::get( 'edit-slim_snippet' ) );
$sort_labels = preg_match_all( '#<option value="[a-z_]+"(?: selected=\'selected\')?>([^<]+)</option>#', $sort_html, $sort_m ) ? $sort_m[1] : array();
$sort_abc    = $sort_labels;
natcasesort( $sort_abc );
// Saving: a listed choice with the nonce, then a choice not in the list, then a wrong nonce.
$sort_saved = array();
foreach ( array( array( 'title_desc', wp_create_nonce( 'screen-options-nonce' ) ), array( 'bogus', wp_create_nonce( 'screen-options-nonce' ) ), array( 'id_asc', 'nope' ) ) as list( $value, $nonce ) ) {
	$_POST = array( 'slim_snippets_sort' => $value, 'screenoptionnonce' => $nonce );
	slim_snippets_save_sort();
	$sort_saved[] = get_user_meta( $slim_admin, 'slim_snippets_sort', true );
}
$_POST = array();
'' === $sort_was ? delete_user_meta( $slim_admin, 'slim_snippets_sort' ) : update_user_meta( $slim_admin, 'slim_snippets_sort', $sort_was );
$check(
	$sort_want === $sort_got
	&& $sort_got['id_desc'] === $sort_other['none'] && $sort_got['id_desc'] === $sort_other['invalid']
	&& $sort_got['priority_asc'] === $sort_other['inactive']
	&& array( 'ORDER BY post_title ASC', array() ) === $sort_other['clicked']
	&& false === strpos( $sort_other['search'][0], 'menu_order' ) && array() === $sort_other['search'][1]
	&& array( 'ORDER BY post_modified DESC', array() ) === $sort_other['recent']
	&& 8 === count( $sort_labels ) && array_values( $sort_abc ) === $sort_labels
	&& preg_match( '#<legend>Sort order</legend><label for="slim-snippets-sort">Default order:</label> <select id="slim-snippets-sort" name="slim_snippets_sort">.*<option value="priority_asc" selected=\'selected\'>#', $sort_html )
	&& array( 'title_desc', 'title_desc', 'title_desc' ) === $sort_saved,
	'Sort order screen option: ' . wp_json_encode( array( $sort_got, $sort_other, $sort_labels, $sort_saved ) )
);

$slim_done = true;
echo $slim_fail ? "\n$slim_fail FAILED\n" : "\nALL PASSED\n";
