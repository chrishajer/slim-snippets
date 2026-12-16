<?php
/**
 * Plugin Name:       Slim Snippets
 * Plugin URI:        https://github.com/chrishajer/slim-snippets
 * Description:       Run PHP, CSS, JavaScript, and HTML snippets without editing functions.php. Migrate from the Code Snippets plugin or import its exports.
 * Version:           1.8.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Chris Hajer
 * Author URI:        https://github.com/chrishajer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       slim-snippets
 * Update URI:        https://github.com/chrishajer/slim-snippets
 *
 * Several ideas, the scope names and the import/export format come from
 * Code Snippets (GPL-2.0-or-later),
 * https://wordpress.org/plugins/code-snippets/. See "Credits" in readme.txt.
 *
 * @package Slim_Snippets
 */

defined( 'ABSPATH' ) || exit;

define( 'SLIM_SNIPPETS_VERSION', '1.8.0' );
define( 'SLIM_SNIPPETS_FILE', __FILE__ );

/**
 * Scopes that print their code into the page instead of running it as PHP,
 * mapped to the hook they print on.
 */
const SLIM_SNIPPETS_OUTPUT_HOOKS = array(
	'site-css'       => 'wp_head',
	'admin-css'      => 'admin_head',
	'site-head-js'   => 'wp_head',
	'site-footer-js' => 'wp_footer',
	'head-content'   => 'wp_head',
	'body-content'   => 'wp_body_open',
	'footer-content' => 'wp_footer',
);

/**
 * Start of the error saved on a snippet that was skipped because Code Snippets
 * is active (see slim_snippets_run()).
 */
const SLIM_SNIPPETS_CS_ERROR = 'Not run while the Code Snippets plugin is active';

/**
 * Capability needed to manage snippets. On multisite only super admins may
 * run PHP, because site admins do not have unfiltered_html. A site that sets
 * DISALLOW_UNFILTERED_HTML does not want anyone adding JavaScript or PHP, so
 * nobody may manage snippets there (active ones keep running).
 *
 * @return string
 */
function slim_snippets_cap() {
	if ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ) {
		return 'do_not_allow';
	}
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * Whether a scope holds PHP (as opposed to CSS, JavaScript, or HTML).
 *
 * @param string $scope Scope name.
 * @return bool
 */
function slim_snippets_is_php( $scope ) {
	return ! array_key_exists( $scope, SLIM_SNIPPETS_OUTPUT_HOOKS );
}

/**
 * Whether a scope holds HTML, printed as is.
 *
 * @param string $scope Scope name.
 * @return bool
 */
function slim_snippets_is_html( $scope ) {
	return '-content' === substr( $scope, -strlen( '-content' ) );
}

/**
 * Why CSS, JavaScript, or HTML cannot be added as written.
 *
 * CSS or JavaScript pasted with its own tags (tracking codes come that way,
 * often after an HTML comment) is printed inside the <style> or <script> tag
 * added around it, so it would not run, and nothing would say so.
 *
 * PHP in HTML, CSS, or JavaScript does not run either: it is printed into the
 * page, where anyone can read it in the page source. In HTML any opening tag
 * counts, including the short <? form; an XML declaration (<?xml, as at the
 * start of inline SVG) is fine. CSS and JavaScript are checked only for the
 * tags slim_snippets_has_php_tag() finds. HTML is also checked for PHP without
 * its opening tag, which saving removes from PHP snippets, so a PHP snippet
 * switched to an HTML scope has none. CSS and JavaScript are not, because most
 * JavaScript parses as PHP.
 *
 * @param string $scope Scope name.
 * @param string $code  Snippet code.
 * @return string Error message, or '' when the code is fine.
 */
function slim_snippets_tag_error( $scope, $code ) {
	if ( slim_snippets_is_php( $scope ) ) {
		return '';
	}
	if ( slim_snippets_has_php_tag( $code ) || ( slim_snippets_is_html( $scope ) && ( preg_match( '/<\?(?!xml\b)/i', $code ) || slim_snippets_is_php_code( $code ) ) ) ) {
		return __( 'HTML, CSS, and JavaScript snippets cannot contain PHP. It would not run, and visitors could read it in the page source. Move the PHP to a snippet with a PHP scope.', 'slim-snippets' );
	}
	if ( slim_snippets_is_html( $scope ) || ! preg_match( '/^\s*(?:<!--.*?-->\s*)*<[a-z]/is', $code ) ) {
		return '';
	}
	return __( 'The code starts with an HTML tag, such as <script> or <style>. Remove the opening and closing tags, which Slim Snippets adds for CSS and JavaScript, or choose an HTML scope to add the code as it is.', 'slim-snippets' );
}

/**
 * Whether code has a <?php or <?= tag, the realistic mistake of pasting PHP
 * into a CSS or JavaScript snippet. A bare <? does not count: it is common in
 * JavaScript regular expressions, such as /^<?([^>]*)>?$/.
 *
 * @param string $code Snippet code.
 * @return bool
 */
function slim_snippets_has_php_tag( $code ) {
	return (bool) preg_match( '/<\?(?:php\b|=)/i', $code );
}

/**
 * Whether code without an opening tag is PHP: it parses as PHP and is more
 * than comments. HTML, plain text, and JavaScript do not parse as PHP.
 *
 * @param string $code Snippet code.
 * @return bool
 */
function slim_snippets_is_php_code( $code ) {
	// ponytail: a bare "https://..." line parses as a goto label and a comment,
	// and plain text such as "Home; About; Contact;" parses as constants, so
	// both count as PHP; neither is likely in a page's head, body, or footer.
	if ( '' === trim( $code ) || ! function_exists( 'token_get_all' ) ) {
		return false;
	}
	try {
		$tokens = token_get_all( "<?php\n" . $code, TOKEN_PARSE );
	} catch ( CompileError $e ) {
		return false;
	}
	foreach ( $tokens as $token ) {
		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Error for a function or class that is declared twice.
 *
 * @param string $label For example "function my_helper()" or "class My_Class".
 * @return string
 */
function slim_snippets_redeclare_error( $label ) {
	/* translators: %s: for example "function my_helper()" or "class My_Class" */
	return sprintf( __( 'Cannot redeclare %s. It already exists in another snippet, a plugin, or the theme. Rename it, or wrap it in a function_exists() or class_exists() check.', 'slim-snippets' ), $label );
}

/**
 * Scope of a snippet.
 *
 * @param int $id Snippet ID.
 * @return string
 */
function slim_snippets_scope( $id ) {
	$scope = get_post_meta( $id, '_slim_snippets_scope', true );
	return $scope ? $scope : 'global';
}

add_action( 'init', 'slim_snippets_register' );

/**
 * Register the snippet post type and its tag taxonomy.
 */
function slim_snippets_register() {
	$cap = slim_snippets_cap();

	register_post_type(
		'slim_snippet',
		array(
			'labels'              => array(
				'name'               => __( 'Snippets', 'slim-snippets' ),
				'singular_name'      => __( 'Snippet', 'slim-snippets' ),
				'add_new'            => __( 'Add Snippet', 'slim-snippets' ),
				'add_new_item'       => __( 'Add Snippet', 'slim-snippets' ),
				'edit_item'          => __( 'Edit Snippet', 'slim-snippets' ),
				'new_item'           => __( 'New Snippet', 'slim-snippets' ),
				'search_items'       => __( 'Search Snippets', 'slim-snippets' ),
				'not_found'          => __( 'No snippets found.', 'slim-snippets' ),
				'not_found_in_trash' => __( 'No snippets found in Trash.', 'slim-snippets' ),
				'all_items'          => __( 'All Snippets', 'slim-snippets' ),
				'menu_name'          => __( 'Snippets', 'slim-snippets' ),
			),
			'public'              => false,
			'show_ui'             => true,
			'show_in_rest'        => false,
			'exclude_from_search' => true,
			'rewrite'             => false,
			'query_var'           => false,
			'menu_icon'           => 'dashicons-editor-code',
			// Tools > Export would put snippet code in the export file, and the
			// WordPress importer is not the place to bring snippets in. Use the
			// Import / Export page.
			'can_export'          => false,
			'supports'            => array( 'title', 'revisions' ),
			'map_meta_cap'        => false,
			'capabilities'        => array_fill_keys(
				array(
					'edit_post',
					'read_post',
					'delete_post',
					'edit_posts',
					'edit_others_posts',
					'edit_private_posts',
					'edit_published_posts',
					'delete_posts',
					'delete_others_posts',
					'delete_private_posts',
					'delete_published_posts',
					'publish_posts',
					'read_private_posts',
					'create_posts',
				),
				$cap
			),
		)
	);

	register_taxonomy(
		'slim_snippet_tag',
		'slim_snippet',
		array(
			'labels'            => array(
				'name'          => __( 'Tags', 'slim-snippets' ),
				'singular_name' => __( 'Tag', 'slim-snippets' ),
			),
			'public'            => false,
			'show_ui'           => true,
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'rewrite'           => false,
			'query_var'         => false,
			'capabilities'      => array_fill_keys( array( 'manage_terms', 'edit_terms', 'delete_terms', 'assign_terms' ), $cap ),
		)
	);
}

// A tag's count is the number of snippets in the Trash or not: inactive
// snippets are drafts, and the count links to the All view, which lists
// both. Counting drafts also keeps counts right when a snippet is activated
// or deactivated, which changes its status without recounting.
add_filter(
	'update_post_term_count_statuses',
	function ( $statuses, $taxonomy ) {
		return 'slim_snippet_tag' === $taxonomy->name ? array( 'publish', 'draft' ) : $statuses;
	},
	10,
	2
);

/**
 * Safe mode: the SLIM_SNIPPETS_SAFE_MODE constant, or ?slim-snippets-safe-mode=1
 * for a user who can manage snippets. Idea from Code Snippets.
 *
 * @return bool
 */
function slim_snippets_safe_mode() {
	if ( defined( 'SLIM_SNIPPETS_SAFE_MODE' ) && SLIM_SNIPPETS_SAFE_MODE ) {
		return true;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch, capability checked.
	return ! empty( $_REQUEST['slim-snippets-safe-mode'] ) && current_user_can( slim_snippets_cap() );
}

// Keep safe mode on while clicking around wp-admin. Idea from Code Snippets.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only adds the same flag to links.
if ( ! empty( $_REQUEST['slim-snippets-safe-mode'] ) ) {
	add_filter(
		'admin_url',
		function ( $url, $path ) {
			// Leave bare admin_url() alone: callers append paths to it.
			return '' === $path ? $url : add_query_arg( 'slim-snippets-safe-mode', 1, $url );
		},
		10,
		2
	);
}

/**
 * ID of the snippet being saved from the edit screen in this request, if any.
 * The runner skips it, so re-testing it on save cannot hit "Cannot redeclare".
 * Idea from Code Snippets.
 *
 * @return int
 */
function slim_snippets_editing_id() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- The save itself is nonce-checked; this only skips one snippet for this request.
	if (
		is_admin()
		&& isset( $GLOBALS['pagenow'], $_POST['action'], $_POST['post_type'], $_POST['post_ID'] )
		&& 'post.php' === $GLOBALS['pagenow']
		&& 'editpost' === $_POST['action']
		&& 'slim_snippet' === $_POST['post_type']
		&& current_user_can( slim_snippets_cap() )
	) {
		return (int) $_POST['post_ID'];
	}
	// phpcs:enable
	return 0;
}

// Same timing as Code Snippets, so snippets moved over behave the same.
add_action( 'plugins_loaded', 'slim_snippets_run', 1 );

/**
 * Run the active snippets. They come from one autoloaded option, so this
 * costs no database queries.
 */
function slim_snippets_run() {
	if ( slim_snippets_safe_mode() ) {
		return;
	}

	$skip  = slim_snippets_editing_id();
	$admin = is_admin();
	$hooks = SLIM_SNIPPETS_OUTPUT_HOOKS;
	// Code Snippets active again next to this plugin (say, after migrating) runs
	// its copies of these snippets first: it loads first, at the same hook and
	// priority. Running a copy that declares the same function or class again
	// would be a fatal error that try/catch cannot stop, and would take the
	// whole site down, so that copy is skipped. Only checked in that case.
	$cs = defined( 'CODE_SNIPPETS_FILE' ) && function_exists( 'token_get_all' );

	foreach ( (array) get_option( 'slim_snippets_active', array() ) as list( $id, $scope, $code ) ) {
		if ( $id === $skip ) {
			continue;
		}

		if ( isset( $hooks[ $scope ] ) ) {
			add_action(
				$hooks[ $scope ],
				static function () use ( $id, $scope, $code ) {
					slim_snippets_print( $id, $scope, $code );
				}
			);
			continue;
		}

		if ( ( 'admin' === $scope && ! $admin ) || ( 'front-end' === $scope && $admin ) ) {
			continue;
		}

		$exists = $cs ? slim_snippets_existing( $code ) : '';
		if ( $exists ) {
			// Not translated: like the other run-time errors, this is written before
			// translations load. The first error is kept until the next save, or
			// until Code Snippets is gone (slim_snippets_clear_stale_cs_errors()).
			add_post_meta( $id, '_slim_snippets_error', SLIM_SNIPPETS_CS_ERROR . ': ' . $exists . ' already exists', true );
			continue;
		}

		// A single-use snippet published outside the edit screen (WP-CLI, say):
		// deactivate first so it runs only once.
		if ( 'single-use' === $scope ) {
			slim_snippets_set_status( $id, 'draft' );
		}

		list( $error ) = slim_snippets_eval( $code );
		if ( $error ) {
			// Record the error, but keep the snippet active: any visitor can make
			// code throw (with ?param[]=x, say) and must not be able to switch a
			// snippet off. Only the first error is kept until the next save, so
			// visitors cannot cause a database write on every request.
			add_post_meta( $id, '_slim_snippets_error', slim_snippets_describe( $error, $code ), true );
		}
	}
}

/**
 * Delete the errors saved on snippets that were skipped while Code Snippets
 * was active. Once it is off, those snippets run again, so the errors are out
 * of date.
 */
function slim_snippets_clear_cs_errors() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Finds the snippets; delete_post_meta() clears their caches.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_slim_snippets_error' AND meta_value LIKE %s", $wpdb->esc_like( SLIM_SNIPPETS_CS_ERROR ) . '%' ) );
	foreach ( $ids as $id ) {
		delete_post_meta( (int) $id, '_slim_snippets_error' );
	}
}

/**
 * Clear those errors on the snippets screens, where they are shown, once Code
 * Snippets is no longer loaded. That covers every way it can go: deactivated,
 * network-deactivated (each site clears its own), or its folder deleted, which
 * deactivates it without the deactivated_plugin hook.
 *
 * @param WP_Screen $screen Current admin screen.
 */
function slim_snippets_clear_stale_cs_errors( $screen ) {
	if ( 'slim_snippet' === $screen->post_type && ! defined( 'CODE_SNIPPETS_FILE' ) ) {
		slim_snippets_clear_cs_errors();
	}
}
add_action( 'current_screen', 'slim_snippets_clear_stale_cs_errors' );

/**
 * Print a CSS, JavaScript, or HTML snippet.
 *
 * @param int    $id    Snippet ID.
 * @param string $scope Scope name.
 * @param string $code  CSS, JavaScript, or HTML.
 */
function slim_snippets_print( $id, $scope, $code ) {
	if ( slim_snippets_is_html( $scope ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML written by an administrator, printed as is like Code Snippets does.
		echo "\n", $code, "\n";
	} elseif ( '-css' === substr( $scope, -4 ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS written by an administrator.
		printf( "<style id=\"slim-snippet-%d\">\n%s\n</style>\n", (int) $id, $code );
	} else {
		wp_print_inline_script_tag( $code, array( 'id' => 'slim-snippet-' . (int) $id ) );
	}
}

/**
 * Run PHP code, discarding or returning its output.
 *
 * @param string $code PHP code without an opening tag.
 * @return array{0: ?Throwable, 1: string} Error, if one was thrown, and the output.
 */
function slim_snippets_eval( $code ) {
	$error = null;
	ob_start();
	try {
		eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Running snippets is what this plugin does.
	} catch ( Throwable $e ) {
		$error = $e;
	}
	return array( $error, (string) ob_get_clean() );
}

/**
 * One-line description of an error, pointing at the snippet line when the
 * error happened in the snippet's code.
 *
 * @param Throwable $e    Error thrown while slim_snippets_eval() ran the snippet.
 * @param string    $code The snippet's code.
 * @return string
 */
function slim_snippets_describe( Throwable $e, $code = '' ) {
	$where = basename( $e->getFile() ) . ':' . $e->getLine();
	if ( false !== strpos( $e->getFile(), "eval()'d code" ) ) {
		// Every snippet's code is "eval()'d code", so the error may be in a function
		// another snippet declared. Then name the line of this snippet that made the
		// call: the frame just inside eval, which is just inside slim_snippets_eval().
		$trace = $e->getTrace();
		$k     = array_search( 'slim_snippets_eval', array_column( $trace, 'function' ), true );
		$line  = $e->getLine();
		if ( $k > 1 && isset( $trace[ $k - 2 ]['line'] ) ) {
			$key = strtolower( isset( $trace[0]['class'] ) ? 'class:' . $trace[0]['class'] : 'function:' . $trace[0]['function'] );
			if ( ! isset( slim_snippets_declarations( $code )[ $key ] ) ) {
				$line = $trace[ $k - 2 ]['line'];
			}
		}
		$where = 'snippet line ' . $line;
	}
	return rtrim( $e->getMessage(), '.' ) . ' (' . $where . ')';
}

/**
 * Syntax-check PHP without running it.
 *
 * @param string $code PHP code without an opening tag.
 * @return string Error message, or '' when the code parses.
 */
function slim_snippets_lint( $code ) {
	if ( ! function_exists( 'token_get_all' ) ) {
		return '';
	}
	try {
		token_get_all( "<?php\n" . $code, TOKEN_PARSE );
	} catch ( CompileError $e ) {
		return rtrim( $e->getMessage(), '.' ) . ' (snippet line ' . ( $e->getLine() - 1 ) . ')';
	}
	return '';
}

/**
 * Functions and classes the snippet declares at the top level, keyed
 * "function:name" or "class:name" (lowercase, with the namespace).
 * Declarations inside a block, such as an `if ( ! function_exists() )` guard,
 * are left out because they are conditional.
 *
 * @param string $code Snippet code that parses.
 * @return array<string, string> Key => label such as "function foo()".
 */
function slim_snippets_declarations( $code ) {
	// ponytail: braced namespaces ("namespace X { }") and alternative-syntax ifs
	// are not followed; a redeclaration there still ends in the fatal-error marker.
	$skip   = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG );
	$names  = array( T_STRING, T_NS_SEPARATOR, defined( 'T_NAME_QUALIFIED' ) ? T_NAME_QUALIFIED : T_STRING );
	$kinds  = array( T_CLASS, T_INTERFACE, T_TRAIT, defined( 'T_ENUM' ) ? T_ENUM : T_CLASS );
	$tokens = array();
	foreach ( token_get_all( "<?php\n" . $code ) as $t ) {
		if ( ! is_array( $t ) || ! in_array( $t[0], $skip, true ) ) {
			$tokens[] = is_array( $t ) ? $t : array( $t, $t );
		}
	}

	$found = array();
	$depth = 0;
	$ns    = '';
	foreach ( $tokens as $i => list( $id ) ) {
		if ( '{' === $id || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
			++$depth;
			continue;
		}
		if ( '}' === $id ) {
			--$depth;
			continue;
		}
		$prev = $i ? $tokens[ $i - 1 ][0] : null;
		$next = isset( $tokens[ $i + 1 ] ) ? $tokens[ $i + 1 ] : array( null, '' );
		if ( $depth || T_USE === $prev ) {
			continue;
		}
		if ( T_NAMESPACE === $id && T_NS_SEPARATOR !== $next[0] ) {
			$ns = '';
			$j  = $i + 1;
			while ( isset( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], $names, true ) ) {
				$ns .= $tokens[ $j++ ][1];
			}
			$ns = '' === $ns ? '' : $ns . '\\';
		} elseif ( T_FUNCTION === $id ) {
			// Match the text: PHP 8.1+ gives "&" its own token types.
			$name = '&' === $next[1] && isset( $tokens[ $i + 2 ] ) ? $tokens[ $i + 2 ] : $next;
			if ( T_STRING === $name[0] ) {
				$found[ 'function:' . strtolower( $ns . $name[1] ) ] = 'function ' . $ns . $name[1] . '()';
			}
		} elseif ( in_array( $id, $kinds, true ) && T_STRING === $next[0] && T_DOUBLE_COLON !== $prev && T_NEW !== $prev ) {
			$found[ 'class:' . strtolower( $ns . $next[1] ) ] = $tokens[ $i ][1] . ' ' . $ns . $next[1];
		}
	}
	return $found;
}

/**
 * Whether the snippet declares a function or class that already exists, in
 * the code that is loaded, in any active snippet, or in an active snippet of
 * an active Code Snippets plugin (an active front-end snippet does not run on
 * admin screens, so function_exists() alone would miss it). Declaring it
 * again is a fatal error that try/catch cannot stop.
 *
 * @param string $code Snippet code that parses.
 * @param int    $id   The snippet being activated. Its own entry in the index
 *                     is skipped: saving an active snippet on the edit screen
 *                     activates it again before the index is rebuilt.
 * @return string Error message, or '' when nothing is declared twice.
 */
function slim_snippets_redeclared( $code, $id = 0 ) {
	global $wpdb;
	$taken = array();
	foreach ( (array) get_option( 'slim_snippets_active', array() ) as list( $other_id, $scope, $other ) ) {
		if ( (int) $other_id !== (int) $id && slim_snippets_is_php( $scope ) ) {
			$taken += slim_snippets_declarations( $other );
		}
	}
	// While Code Snippets is active it runs its own active snippets too, its
	// front-end ones only on the front end, so a clash would not show here and
	// would take the site down there. On multisite it also runs the network
	// snippets that are active on every site, and the shared ones this site
	// activated (Code Snippets' DB::is_network_snippet_enabled()).
	if ( defined( 'CODE_SNIPPETS_FILE' ) ) {
		$codes = array();
		$table = $wpdb->prefix . 'snippets';
		if ( slim_snippets_table_exists( $table ) ) {
			$codes = $wpdb->get_col( "SELECT code FROM {$table} WHERE active = 1 AND scope IN ( 'global', 'admin', 'front-end' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code Snippets' own table, no input.
		}
		$table = $wpdb->base_prefix . 'ms_snippets';
		if ( is_multisite() && slim_snippets_table_exists( $table ) ) {
			$shared = array_map( 'intval', (array) get_option( 'active_shared_network_snippets', array() ) );
			$shared = implode( ',', array_merge( array( 0 ), $shared ) );
			$codes  = array_merge( $codes, $wpdb->get_col( "SELECT code FROM {$table} WHERE scope IN ( 'global', 'admin', 'front-end' ) AND ( active = 1 OR ( active <> -1 AND id IN ( {$shared} ) ) )" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code Snippets' own table; the IDs are integers.
		}
		foreach ( $codes as $other ) {
			$taken += slim_snippets_declarations( $other );
		}
	}
	$exists = slim_snippets_existing( $code );
	foreach ( slim_snippets_declarations( $code ) as $key => $label ) {
		$exists = $exists ? $exists : ( isset( $taken[ $key ] ) ? $label : '' );
	}
	return $exists ? slim_snippets_redeclare_error( $exists ) : '';
}

/**
 * The first function or class the snippet declares that already exists in
 * the code that is loaded now.
 *
 * @param string $code Snippet code that parses.
 * @return string For example "function my_helper()", or '' when none exists.
 */
function slim_snippets_existing( $code ) {
	foreach ( slim_snippets_declarations( $code ) as $key => $label ) {
		list( $kind, $name ) = explode( ':', $key, 2 );
		if ( 'function' === $kind ? function_exists( $name ) : ( class_exists( $name ) || interface_exists( $name ) || trait_exists( $name ) ) ) {
			return $label;
		}
	}
	return '';
}

/**
 * Whether a database table exists. Used for Code Snippets' tables, which are
 * there only if Code Snippets was ever activated.
 *
 * @param string $table Full table name.
 * @return bool
 */
function slim_snippets_table_exists( $table ) {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema check, nothing to cache.
}

/**
 * Activate a snippet, but only if it parses and runs without an error.
 * A single-use snippet runs once here and stays inactive.
 *
 * A function or class declared twice is caught before the test run. If the
 * code still dies with an uncatchable fatal error, the request ends here: the snippet is still inactive, its code
 * is already saved, and the leftover slim_snippets_testing option is reported
 * on the next visit to a snippets screen.
 *
 * @param int  $id         Snippet ID.
 * @param bool $was_active Whether the snippet was active before this save.
 * @return array{0: string, 1: string} State ('ok', 'ran' or 'error') and a message, a warning or the output.
 */
function slim_snippets_activate( $id, $was_active = false ) {
	$post = get_post( $id );
	if ( ! $post || 'slim_snippet' !== $post->post_type || 'trash' === $post->post_status ) {
		return array( 'error', __( 'Snippet not found.', 'slim-snippets' ) );
	}
	if ( 'publish' === $post->post_status ) {
		return array( 'ok', '' );
	}

	$scope   = slim_snippets_scope( $id );
	$message = '';
	$warning = '';
	$output  = '';
	if ( slim_snippets_is_php( $scope ) ) {
		$message = slim_snippets_lint( $post->post_content );
		$message = $message ? $message : slim_snippets_redeclared( $post->post_content, $id );
		if ( ! $message ) {
			static $shutdown = false;
			if ( ! $shutdown ) {
				register_shutdown_function( 'slim_snippets_activation_shutdown' );
				$shutdown = true;
			}
			update_option( 'slim_snippets_testing', $id, false );
			list( $error, $output ) = slim_snippets_eval( $post->post_content );
			delete_option( 'slim_snippets_testing' );
			$message = $error ? slim_snippets_describe( $error, $post->post_content ) : '';
		}
	} else {
		$message = slim_snippets_tag_error( $scope, $post->post_content );
		// A CSS or JavaScript snippet that was already active stays active with
		// a warning: CSS saved with its tags before this check still applies all
		// but its first rule, and turning it off on a plain save would drop all
		// of it. A snippet with PHP is turned off, because while it is active,
		// visitors can read the PHP in the page source.
		$warning = $was_active && ! slim_snippets_is_html( $scope ) && ! slim_snippets_has_php_tag( $post->post_content ) ? $message : '';
		$message = $warning ? '' : $message;
	}

	if ( $message ) {
		update_post_meta( $id, '_slim_snippets_error', $message );
		return array( 'error', $message );
	}
	delete_post_meta( $id, '_slim_snippets_error' );

	if ( 'single-use' === $scope ) {
		return array( 'ran', $output );
	}

	slim_snippets_set_status( $id, 'publish' );
	return array( 'ok', $warning );
}

/**
 * Record the message of a fatal error that ended a test run. WordPress's own
 * fatal error handler runs first and does not exit, so this still runs.
 */
function slim_snippets_activation_shutdown() {
	$error = error_get_last();
	$id    = (int) get_option( 'slim_snippets_testing' );
	if ( $id && $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
		update_post_meta( $id, '_slim_snippets_error', $error['message'] . ' (fatal error; left inactive)' );
	}
}

/**
 * Change a snippet's status directly, without going through wp_update_post()
 * and its hooks, then rebuild the list of active snippets.
 *
 * @param int    $id      Snippet ID.
 * @param string $status  'publish' (active) or 'draft' (inactive).
 * @param string $error   Error to record, if any.
 * @param bool   $rebuild Rebuild the list now; false when the caller rebuilds once after a batch.
 */
function slim_snippets_set_status( $id, $status, $error = '', $rebuild = true ) {
	global $wpdb;

	if ( 'slim_snippet' !== get_post_type( $id ) ) {
		return;
	}

	$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cache cleared below.
	clean_post_cache( $id );

	if ( 'draft' === $status ) {
		update_post_meta( $id, '_slim_snippets_deactivated', time() );
	}
	if ( $error ) {
		update_post_meta( $id, '_slim_snippets_error', $error );
	}
	if ( $rebuild ) {
		slim_snippets_rebuild();
	}
}

register_activation_hook( __FILE__, 'slim_snippets_rebuild' );
add_action( 'save_post_slim_snippet', 'slim_snippets_rebuild', 99, 0 );
add_action(
	'deleted_post',
	function ( $id, $post ) {
		if ( $post && 'slim_snippet' === $post->post_type ) {
			slim_snippets_rebuild();
		}
	},
	10,
	2
);

/**
 * Store the active snippets, in run order, in one autoloaded option.
 */
function slim_snippets_rebuild() {
	$active = array();
	$posts  = get_posts(
		array(
			'post_type'   => 'slim_snippet',
			'post_status' => 'publish',
			'numberposts' => -1,
			'orderby'     => array(
				'menu_order' => 'ASC',
				'ID'         => 'ASC',
			),
		)
	);
	foreach ( $posts as $post ) {
		$active[] = array( $post->ID, slim_snippets_scope( $post->ID ), $post->post_content );
	}
	update_option( 'slim_snippets_active', $active, true );
}

/**
 * Title given to a snippet saved without one.
 *
 * @param int $id Snippet ID.
 * @return string For example "Snippet 12".
 */
function slim_snippets_default_title( $id ) {
	/* translators: %d: snippet ID */
	return sprintf( __( 'Snippet %d', 'slim-snippets' ), $id );
}

// A snippet saved without a title (edit screen, WP-CLI, import, migration)
// is named after its ID, so lists and notices can tell it apart. The ID is
// only known after the insert, so the title is set here, before the edit
// screen's activation notices (priority 10) name the snippet.
add_action(
	'save_post_slim_snippet',
	function ( $id, $post ) {
		global $wpdb;
		if ( '' !== trim( $post->post_title ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		$wpdb->update( $wpdb->posts, array( 'post_title' => slim_snippets_default_title( $id ) ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Avoids a second save and its hooks; cache cleared below.
		clean_post_cache( $id );
	},
	5,
	2
);

add_filter( 'wp_insert_post_data', 'slim_snippets_insert_data', 10, 3 );

/**
 * Scope a snippet is being saved with: from meta_input (import, migration,
 * Duplicate), from the edit screen's Scope field, or else the one it has now.
 *
 * @param int   $id          Snippet ID (the snippet's, for a revision); 0 when new.
 * @param array $unsanitized Post array as passed to wp_insert_post().
 * @return string
 */
function slim_snippets_saving_scope( $id, $unsanitized ) {
	if ( isset( $unsanitized['meta_input']['_slim_snippets_scope'] ) ) {
		return (string) $unsanitized['meta_input']['_slim_snippets_scope'];
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WordPress checks the edit screen's nonce before saving; this only decides whether to keep a PHP tag.
	if ( $id && isset( $_POST['slim_snippets_scope'], $_POST['post_ID'] ) && (int) $_POST['post_ID'] === (int) $id ) {
		return sanitize_key( wp_unslash( $_POST['slim_snippets_scope'] ) );
	}
	// phpcs:enable
	return slim_snippets_scope( $id );
}

/**
 * Applies to every write (edit screen, WP-CLI, import, revisions): keep the
 * code and description exactly as written, pin the created date, and never
 * make a snippet active.
 *
 * @param array $data        Slashed post data about to be saved.
 * @param array $postarr     Sanitized post array.
 * @param array $unsanitized Post array as passed in, before sanitizing.
 * @return array
 */
function slim_snippets_insert_data( $data, $postarr, $unsanitized ) {
	global $wpdb;

	// Revisions are copies of a snippet, so they keep the raw code and
	// description too. Restoring one must not bring back filtered text.
	$revision = 'revision' === $data['post_type'] && 'slim_snippet' === get_post_type( $data['post_parent'] );
	if ( 'slim_snippet' !== $data['post_type'] && ! $revision ) {
		return $data;
	}

	// Code is not HTML: skip kses and the other content filters. PHP runs
	// without its opening tag, so that is removed. An HTML snippet keeps it, so
	// the activation check can refuse the PHP instead of printing it as text.
	if ( isset( $unsanitized['post_content'] ) ) {
		$code = str_replace( "\r\n", "\n", wp_unslash( $unsanitized['post_content'] ) );
		if ( slim_snippets_is_php( slim_snippets_saving_scope( $revision ? $data['post_parent'] : ( $postarr['ID'] ?? 0 ), $unsanitized ) ) && preg_match( '/^\s*<\?php\s/i', $code ) ) {
			$code = preg_replace( array( '/^\s*<\?php\s+/i', '/\?>\s*$/' ), '', $code );
		}
		$data['post_content'] = wp_slash( $code );
	}

	// The description is plain text and is escaped wherever it is shown. Keep
	// it as typed, so kses (DISALLOW_UNFILTERED_HTML, WP-CLI without --user)
	// cannot delete text like "option_<key>".
	// Like core, emoji become entities where the column is utf8mb3.
	if ( isset( $unsanitized['post_excerpt'] ) ) {
		$desc                 = $unsanitized['post_excerpt'];
		$data['post_excerpt'] = 'utf8' === $wpdb->get_col_charset( $wpdb->posts, 'post_excerpt' ) ? wp_encode_emoji( $desc ) : $desc;
	}

	if ( $revision ) {
		return $data;
	}

	// New snippets default to priority 10, like Code Snippets.
	if ( empty( $postarr['ID'] ) && ! isset( $unsanitized['menu_order'] ) ) {
		$data['menu_order'] = 10;
	}

	// Drafts have a "floating" date that moves on every save. Pin it so the
	// Created column means created.
	if ( '0000-00-00 00:00:00' === $data['post_date_gmt'] && 'auto-draft' !== $data['post_status'] ) {
		$data['post_date_gmt'] = get_gmt_from_date( $data['post_date'] );
	}

	// Only slim_snippets_set_status(), after the activation checks, makes a
	// snippet active. Any other write that would publish or schedule one (the
	// WordPress importer, a revision restore, WP-CLI, another plugin calling
	// wp_update_post()) saves it inactive instead, so new code never runs
	// without the syntax check, the test run and the redeclare check.
	if ( ! in_array( $data['post_status'], array( 'draft', 'trash', 'auto-draft' ), true ) ) {
		$data['post_status'] = 'draft';
	}

	return $data;
}

if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}

// Update checks run in the admin, in WP-Cron and in WP-CLI.
if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	require_once __DIR__ . '/updater.php';
}

// Hooked everywhere, because a site management tool can run an update outside
// those. Last, so a zip from another plugin's filter is not used unchecked.
add_filter(
	'upgrader_pre_download',
	function ( $reply, $package, $upgrader, $hook_extra = array() ) {
		require_once __DIR__ . '/updater.php';
		return slim_snippets_checked_download( $reply, $package, $upgrader, $hook_extra );
	},
	PHP_INT_MAX,
	4
);
