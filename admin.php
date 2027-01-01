<?php
/**
 * Admin screens: editor, list table, row and bulk actions, import and export.
 *
 * @package Slim_Snippets
 */

defined( 'ABSPATH' ) || exit;

// A "Snippets" link before Deactivate on the Plugins screen.
add_filter(
	'plugin_action_links_' . plugin_basename( SLIM_SNIPPETS_FILE ),
	function ( $links ) {
		if ( current_user_can( slim_snippets_cap() ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'edit.php?post_type=slim_snippet' ) ), esc_html__( 'Snippets', 'slim-snippets' ) ) );
		}
		return $links;
	}
);

/**
 * Scope names and labels. The names match Code Snippets, so imports map 1:1.
 *
 * @return array<string, string>
 */
function slim_snippets_scopes() {
	return array(
		'global'         => __( 'PHP: everywhere', 'slim-snippets' ),
		'admin'          => __( 'PHP: admin only', 'slim-snippets' ),
		'front-end'      => __( 'PHP: front-end only', 'slim-snippets' ),
		'single-use'     => __( 'PHP: run once', 'slim-snippets' ),
		'site-css'       => __( 'CSS: front-end', 'slim-snippets' ),
		'admin-css'      => __( 'CSS: admin', 'slim-snippets' ),
		'site-head-js'   => __( 'JS: front-end head', 'slim-snippets' ),
		'site-footer-js' => __( 'JS: front-end footer', 'slim-snippets' ),
		'head-content'   => __( 'HTML: front-end head', 'slim-snippets' ),
		'body-content'   => __( 'HTML: front-end body open', 'slim-snippets' ),
		'footer-content' => __( 'HTML: front-end footer', 'slim-snippets' ),
	);
}

/**
 * Whether the current admin screen belongs to this plugin.
 *
 * @return bool
 */
function slim_snippets_is_screen() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	return $screen && 'slim_snippet' === $screen->post_type;
}

/*
 * Notices.
 */

/**
 * Queue a notice for the current user's next snippets screen.
 *
 * @param string       $type    success, error, warning or info.
 * @param string       $message Message text.
 * @param string|array $detail  Optional detail after the items: a string is
 *                              shown preformatted (a snippet's output), a
 *                              list of lines as a bulleted list (import
 *                              notes), and heading => lines as bulleted
 *                              lists under headings (migration notes). A
 *                              line is text, or array( text, URL ) for a
 *                              link; '' as the URL is no link.
 * @param string[]     $items   Optional lines shown as a bulleted list after the message.
 */
function slim_snippets_notice( $type, $message, $detail = '', $items = array() ) {
	$key       = 'slim_snippets_notices_' . get_current_user_id();
	$notices   = get_transient( $key );
	$notices   = is_array( $notices ) ? $notices : array();
	$notices[] = array( $type, $message, $detail, $items );
	set_transient( $key, $notices, HOUR_IN_SECONDS );
}

/**
 * A snippet's name for notices. A snippet saved before untitled snippets got
 * a title has none, so it gets the same title here.
 *
 * @param int $id Snippet ID.
 * @return string
 */
function slim_snippets_name( $id ) {
	$name = get_post_field( 'post_title', $id );
	return '' === $name ? slim_snippets_default_title( $id ) : $name;
}

/**
 * Turn an activation result into notices.
 *
 * @param int   $id         Snippet ID.
 * @param array $result     Result of slim_snippets_activate().
 * @param bool  $was_active Whether the snippet was active before this save.
 * @return bool Whether the snippet is now active.
 */
function slim_snippets_report( $id, $result, $was_active = false ) {
	list( $state, $text ) = $result;
	$name                 = slim_snippets_name( $id );

	if ( 'error' === $state && $was_active ) {
		/* translators: 1: snippet name, 2: error message */
		slim_snippets_notice( 'error', sprintf( __( '"%1$s" was turned off: %2$s', 'slim-snippets' ), $name, $text ) );
	} elseif ( 'error' === $state ) {
		/* translators: 1: snippet name, 2: error message */
		slim_snippets_notice( 'error', sprintf( __( '"%1$s" was not activated: %2$s', 'slim-snippets' ), $name, $text ) );
	} elseif ( 'ran' === $state ) {
		/* translators: %s: snippet name */
		slim_snippets_notice( 'success', sprintf( __( '"%s" ran once and stays inactive.', 'slim-snippets' ), $name ), $text );
	} elseif ( $text ) {
		/* translators: 1: snippet name, 2: warning */
		slim_snippets_notice( 'warning', sprintf( __( '"%1$s" is still active, but: %2$s', 'slim-snippets' ), $name, $text ) );
	}
	return 'ok' === $state;
}

add_action( 'admin_notices', 'slim_snippets_admin_notices' );

/**
 * Show safe mode on every screen; show queued notices on snippets screens.
 */
function slim_snippets_admin_notices() {
	if ( slim_snippets_safe_mode() && current_user_can( slim_snippets_cap() ) ) {
		$off = defined( 'SLIM_SNIPPETS_SAFE_MODE' ) && SLIM_SNIPPETS_SAFE_MODE
			? esc_html__( 'Remove SLIM_SNIPPETS_SAFE_MODE from wp-config.php to turn it off.', 'slim-snippets' )
			: sprintf( '<a href="%s">%s</a>', esc_url( remove_query_arg( 'slim-snippets-safe-mode' ) ), esc_html__( 'Turn off safe mode', 'slim-snippets' ) );
		printf(
			'<div class="notice notice-warning"><p>%s %s</p></div>',
			esc_html__( 'Slim Snippets safe mode is on: snippets are not running.', 'slim-snippets' ),
			$off // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);
	}

	// While Code Snippets is active, point to the migration (not on the page that has it).
	$screen = get_current_screen();
	if ( defined( 'CODE_SNIPPETS_FILE' ) && $screen && current_user_can( slim_snippets_cap() ) && current_user_can( 'activate_plugins' ) && ( 'plugins' === $screen->id || ( slim_snippets_is_screen() && false === strpos( $screen->id, 'slim-snippets-import' ) ) ) ) {
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'The Code Snippets plugin is active. Slim Snippets can copy its snippets and deactivate Code Snippets in one step.', 'slim-snippets' ),
			esc_url( admin_url( 'edit.php?post_type=slim_snippet&page=slim-snippets-import#migrate' ) ),
			esc_html__( 'Review and migrate', 'slim-snippets' )
		);
	}

	if ( ! slim_snippets_is_screen() ) {
		return;
	}

	// A test run that died with a fatal error leaves this option behind.
	$id = (int) get_option( 'slim_snippets_testing' );
	if ( $id ) {
		delete_option( 'slim_snippets_testing' );
		if ( ! get_post_meta( $id, '_slim_snippets_error', true ) ) {
			update_post_meta( $id, '_slim_snippets_error', __( 'Fatal error while activating; left inactive. See the PHP error log.', 'slim-snippets' ) );
		}
		/* translators: %s: snippet name */
		slim_snippets_notice( 'error', sprintf( __( '"%s" caused a fatal error while activating and was left inactive.', 'slim-snippets' ), slim_snippets_name( $id ) ), get_post_meta( $id, '_slim_snippets_error', true ) );
	}

	$key     = 'slim_snippets_notices_' . get_current_user_id();
	$notices = get_transient( $key );
	if ( ! is_array( $notices ) ) {
		return;
	}
	delete_transient( $key );

	foreach ( $notices as $notice ) {
		list( $type, $message, $detail, $items ) = array_pad( $notice, 4, array() );
		// With headed lists below it (migration notes), the message is bold like the headings.
		$headed = is_array( $detail ) && array_filter( array_keys( $detail ), 'is_string' );
		printf( $headed ? '<div class="notice notice-%s is-dismissible"><p><strong>%s</strong></p>' : '<div class="notice notice-%s is-dismissible"><p>%s</p>', esc_attr( $type ), esc_html( $message ) );
		// The items, then a list-type detail (import notes) or headed lists
		// (migration notes), as bulleted lists. A string detail, such as a
		// snippet's output, stays preformatted.
		$lists = array( array( '', $items ) );
		if ( $headed ) {
			foreach ( $detail as $heading => $lines ) {
				$lists[] = array( $heading, $lines );
			}
		} elseif ( is_array( $detail ) ) {
			$lists[] = array( '', $detail );
		}
		slim_snippets_print_lists( $lists );
		if ( is_string( $detail ) && '' !== $detail ) {
			printf( '<pre style="white-space:pre-wrap">%s</pre>', esc_html( $detail ) );
		}
		echo '</div>';
	}
}

/**
 * Print bulleted lists, each under a heading unless it is ''. Empty lists
 * are left out.
 *
 * @param array[] $lists Each array( heading, lines ). A line is text, or
 *                       array( text, URL, text after the link ); '' as the
 *                       URL is no link.
 */
function slim_snippets_print_lists( $lists ) {
	foreach ( $lists as list( $heading, $lines ) ) {
		if ( ! $lines ) {
			continue;
		}
		if ( '' !== $heading ) {
			printf( '<p><strong>%s</strong></p>', esc_html( $heading ) );
		}
		echo '<ul class="ul-disc">';
		foreach ( $lines as $line ) {
			list( $text, $url, $after ) = array_pad( (array) $line, 3, '' );
			echo '<li>' . ( $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>' : esc_html( $text ) ) . esc_html( $after ) . '</li>';
		}
		echo '</ul>';
	}
}

/*
 * Edit screen.
 */

/**
 * The code editor settings, or false when there is no code editor (the user
 * turned syntax highlighting off, or a filter removed the settings). Enqueues
 * the editor once, so the scripts, the help text, and the editor agree.
 *
 * @return array|false
 */
function slim_snippets_code_editor() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = wp_enqueue_code_editor( array( 'type' => 'text/x-php' ) );
	}
	return $settings;
}

/**
 * Code editor language for each scope that is not PHP.
 *
 * @return string[] Scope => CodeMirror mode.
 */
function slim_snippets_modes() {
	return array(
		'site-css'       => 'css',
		'admin-css'      => 'css',
		'site-head-js'   => 'javascript',
		'site-footer-js' => 'javascript',
		'head-content'   => 'htmlmixed',
		'body-content'   => 'htmlmixed',
		'footer-content' => 'htmlmixed',
	);
}

/**
 * The tags Slim Snippets prints around CSS and JavaScript, shown above and
 * below the code, and the help sentence for screen readers.
 *
 * @return array[] Mode => array( opening tag, closing tag, help sentence ).
 */
function slim_snippets_tags() {
	return array(
		'css'        => array( '<style>', '</style>', __( 'Slim Snippets adds the <style> and </style> tags around this code.', 'slim-snippets' ) ),
		'javascript' => array( '<script>', '</script>', __( 'Slim Snippets adds the <script> and </script> tags around this code.', 'slim-snippets' ) ),
	);
}

add_action(
	'add_meta_boxes_slim_snippet',
	function () {
		// Reuse the Publish box's ID: Screen Options never lists it, so the
		// Save buttons cannot be hidden. A new priority replaces the core box
		// (the same 'core' priority would keep it). Snippets have no URL, so no
		// Slug box.
		add_meta_box( 'submitdiv', __( 'Snippet', 'slim-snippets' ), 'slim_snippets_box', 'slim_snippet', 'side', 'high' );
		remove_meta_box( 'slugdiv', 'slim_snippet', 'normal' );
	}
);

add_action(
	'edit_form_after_title',
	function ( $post ) {
		if ( 'slim_snippet' !== $post->post_type ) {
			return;
		}
		// On post.php, $post is already escaped for editing (always the excerpt,
		// and the content when the visual editor is off), so take a raw copy and
		// escape each value once. On post-new.php, $post is raw already and holds
		// the default content and excerpt, so filter() returns it unchanged.
		$raw   = $post->filter( 'raw' );
		$code  = $raw->post_content;
		$desc  = $raw->post_excerpt;
		$modes = slim_snippets_modes();
		$tags  = slim_snippets_tags();
		$scope = slim_snippets_scope( $post->ID );
		$tag   = isset( $modes[ $scope ], $tags[ $modes[ $scope ] ] ) ? $tags[ $modes[ $scope ] ] : array( '', '', '' );
		// The lines above the code box are printed as they will be once the
		// scripts run, so the box does not move down when they do.
		?>
		<div id="slim-snippets-editor">
			<p><label for="slim-snippets-code" id="slim-snippets-code-label"><strong><?php esc_html_e( 'Code', 'slim-snippets' ); ?></strong></label></p>
			<?php // Only with the code editor: the plain textarea needs no keyboard help. Without JavaScript, core's hide-if-no-js hides it; the script hides it if the editor fails. ?>
			<p id="slim-snippets-code-help" class="description hide-if-no-js"<?php echo slim_snippets_code_editor() ? '' : ' hidden'; ?>><?php esc_html_e( 'In the code editor, the Tab key enters a tab character. To move out of the editor, press the Esc key and then the Tab key. To save, press Ctrl+S (Command+S on a Mac).', 'slim-snippets' ); ?></p>
			<?php
			// CSS and JavaScript are printed inside a <style> or <script> tag. The tag
			// shows above and below the code, so it is not pasted in as well, and the
			// scope script changes it with the scope. Screen readers skip the tag lines
			// and get the help sentence instead. The code editor goes right after the
			// textarea, so above the closing line.
			?>
			<p id="slim-snippets-tag-help" class="description"<?php echo $tag[2] ? '' : ' hidden'; ?>><?php echo esc_html( $tag[2] ); ?></p>
			<div id="slim-snippets-tag-open" class="slim-snippets-tag" dir="ltr" aria-hidden="true"<?php echo $tag[0] ? '' : ' hidden'; ?>><?php echo esc_html( $tag[0] ); ?></div>
			<textarea id="slim-snippets-code" name="content" class="widefat code" rows="20" spellcheck="false" aria-describedby="slim-snippets-tag-help"><?php echo esc_textarea( $code ); ?></textarea>
			<?php
			// Start the code editor here instead of at jQuery ready, which waits for every
			// footer script, so the plain text shows only briefly. code-editor.js loads in
			// the head. The name for screen readers is set here too; the scope, keyboard,
			// and error parts still wait for ready. The error notice comes later in the
			// page (Snippet box), so PHP says whether it will be there.
			$settings = slim_snippets_code_editor();
			if ( $settings ) {
				$settings['codemirror']['mode'] = isset( $modes[ $scope ] ) ? $modes[ $scope ] : 'text/x-php';
				$described                      = 'slim-snippets-code-help slim-snippets-tag-help' . ( get_post_meta( $post->ID, '_slim_snippets_error', true ) ? ' slim-snippets-error' : '' );
				wp_print_inline_script_tag(
					sprintf(
						'( function ( $ ) {
							var settings = %1$s;
							// Esc then Tab (or Shift+Tab) leaves the editor. Core\'s defaults do nothing,
							// which would trap keyboard users inside it.
							settings.onTabNext = function () { $( "#slim-snippets-desc" ).trigger( "focus" ); };
							settings.onTabPrevious = function () { $( "#title" ).trigger( "focus" ); };
							var editor;
							try {
								editor = wp.codeEditor.initialize( "slim-snippets-code", settings ).codemirror;
							} catch ( e ) {
								window.console && console.error( e );
								return;
							}
							// Name and describe the editor for screen readers, as core\'s file editors do.
							$( editor.display.lineDiv ).attr( {
								role: "textbox",
								"aria-multiline": "true",
								"aria-labelledby": "slim-snippets-code-label",
								"aria-describedby": %2$s
							} );
							$( "#slim-snippets-code-label" ).on( "click", function () { editor.focus(); } );
						} )( jQuery );',
						wp_json_encode( $settings ),
						wp_json_encode( $described )
					)
				);
			}
			?>
			<div id="slim-snippets-tag-close" class="slim-snippets-tag" dir="ltr" aria-hidden="true"<?php echo $tag[1] ? '' : ' hidden'; ?>><?php echo esc_html( $tag[1] ); ?></div>
			<p><label for="slim-snippets-desc"><strong><?php esc_html_e( 'Description', 'slim-snippets' ); ?></strong></label></p>
			<textarea id="slim-snippets-desc" name="excerpt" class="widefat" rows="7"><?php echo esc_textarea( $desc ); ?></textarea>
		</div>
		<?php
	}
);

/**
 * Side box: scope, priority, status and the save buttons. Replaces the
 * Publish box, whose Publish/Draft wording does not fit snippets.
 *
 * @param WP_Post $post Snippet.
 */
function slim_snippets_box( $post ) {
	$scope    = slim_snippets_scope( $post->ID );
	$active   = 'publish' === $post->post_status;
	$priority = 'auto-draft' === $post->post_status ? 10 : (int) $post->menu_order;
	$error    = get_post_meta( $post->ID, '_slim_snippets_error', true );
	$state    = $active ? __( 'Active', 'slim-snippets' ) : __( 'Inactive', 'slim-snippets' );

	wp_nonce_field( 'slim_snippets_save', 'slim_snippets_nonce' );
	?>
	<?php
	// The toggle clicks Activate or Deactivate below (see the 'post' script), so it
	// saves the code too. Not a submit button: Enter in a field would click it, not
	// Save. Without JavaScript, the status shows as text.
	?>
	<p class="slim-snippets-status">
		<strong id="slim-snippets-status-label"><?php esc_html_e( 'Status', 'slim-snippets' ); ?></strong>
		<?php // A switch named "Status": screen readers say on or off from aria-checked, so the Active or Inactive text is not part of the name. ?>
		<button type="button" role="switch" aria-checked="<?php echo $active ? 'true' : 'false'; ?>" aria-labelledby="slim-snippets-status-label" class="slim-toggle hide-if-no-js<?php echo ( $active ? ' is-on' : '' ) . ( $error ? ' has-error' : '' ); ?>"><span class="slim-toggle-track" aria-hidden="true"></span><?php echo esc_html( $state ); ?></button>
		<strong class="hide-if-js"><?php echo esc_html( $state ); ?></strong>
		<?php // Shown under the toggle, and read out with it, while it is unavailable (see the 'post' script). ?>
		<span class="description" id="slim-snippets-status-help" hidden><?php esc_html_e( 'A run-once snippet does not stay active. Click Run Once to run it.', 'slim-snippets' ); ?></span>
	</p>
	<?php if ( $error ) : ?>
		<div class="notice notice-error inline" id="slim-snippets-error">
			<p><?php echo esc_html( $error ); ?></p>
			<?php
			// What state the error left the snippet in, and what to do next. A Code
			// Snippets clash already says why the snippet does not run. Only PHP keeps
			// an error while active (one a request hit), and Save turns it off if the
			// test fails.
			?>
			<?php if ( 0 !== strpos( $error, SLIM_SNIPPETS_CS_ERROR ) ) : ?>
				<?php
				// One sentence for other scopes and one for run once; the 'post' script
				// shows the one that matches the Scope menu. Saving an active snippet with
				// the run-once scope stores it inactive without testing it.
				$next = $active
					? array(
						__( 'This snippet is still active. Saving tests the code again, and turns the snippet off if the test fails.', 'slim-snippets' ),
						__( 'This snippet is still active. Saving turns it off without testing it. Then click Run Once to run it.', 'slim-snippets' ),
					)
					: array(
						__( 'This snippet is inactive. Fix the code, then click Activate to test it again.', 'slim-snippets' ),
						__( 'This snippet is inactive. Fix the code, then click Run Once to test it again.', 'slim-snippets' ),
					);
				?>
				<p class="description" id="slim-snippets-error-next">
					<?php foreach ( $next as $once => $sentence ) : ?>
						<span data-once="<?php echo (int) $once; ?>"<?php echo ( 1 === $once ) !== ( 'single-use' === $scope ) ? ' hidden' : ''; ?>><?php echo esc_html( $sentence ); ?></span>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<p>
		<label for="slim-snippets-scope"><strong><?php esc_html_e( 'Scope', 'slim-snippets' ); ?></strong></label><br>
		<select id="slim-snippets-scope" name="slim_snippets_scope">
			<?php
			// Group by language: "PHP: everywhere" goes in the PHP group. The options keep
			// the prefix, as the closed select shows only the option.
			$groups = array();
			foreach ( slim_snippets_scopes() as $value => $label ) {
				$groups[ (string) strstr( $label, ':', true ) ][ $value ] = $label;
			}
			?>
			<?php foreach ( $groups as $group => $options ) : ?>
				<?php if ( '' !== $group ) : ?>
					<optgroup label="<?php echo esc_attr( $group ); ?>">
				<?php endif; ?>
				<?php foreach ( $options as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $scope, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
				<?php if ( '' !== $group ) : ?>
					</optgroup>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
	</p>
	<p>
		<label for="slim-snippets-priority"><strong><?php esc_html_e( 'Priority', 'slim-snippets' ); ?></strong></label><br>
		<input type="number" id="slim-snippets-priority" name="menu_order" value="<?php echo esc_attr( $priority ); ?>" min="0" max="2147483647" step="1" class="small-text" aria-describedby="slim-snippets-priority-desc">
		<span class="description" id="slim-snippets-priority-desc"><?php esc_html_e( 'Lower runs earlier.', 'slim-snippets' ); ?></span>
	</p>
	<?php if ( 'auto-draft' !== $post->post_status ) : ?>
		<?php
		// Export downloads the saved snippet, not unsaved edits, so the label says so.
		// The download keeps the page open. No download attribute: with it, an error
		// page (an expired link, say) would be saved as a file instead of shown.
		// Kept out of the footer, away from Move to Trash.
		?>
		<p class="slim-snippets-export"><a href="<?php echo esc_url( slim_snippets_action_url( 'export', $post->ID ) ); ?>"><?php esc_html_e( 'Export saved version', 'slim-snippets' ); ?></a></p>
	<?php endif; ?>
	<?php // Core's footer IDs: Move to Trash on the left and the buttons on the right, as in the Publish box. ?>
	<div id="major-publishing-actions">
		<?php if ( 'auto-draft' !== $post->post_status ) : ?>
			<?php // With EMPTY_TRASH_DAYS set to 0 there is no Trash, and the link deletes the snippet, as in core's Publish box. ?>
			<div id="delete-action"><a class="submitdelete" style="color:#b32d2e" href="<?php echo esc_url( get_delete_post_link( $post->ID ) ); ?>"><?php echo EMPTY_TRASH_DAYS ? esc_html__( 'Move to Trash', 'slim-snippets' ) : esc_html__( 'Delete Permanently', 'slim-snippets' ); ?></a></div>
		<?php endif; ?>
		<div id="publishing-action">
			<?php // Activate, Run Once, and Deactivate save the code too. Save stays the first submit button, because Enter in a field clicks it. ?>
			<button type="submit" name="slim_snippets_action" value="save" class="button<?php echo $active ? ' button-primary' : ''; ?>"><?php esc_html_e( 'Save', 'slim-snippets' ); ?></button>
			<?php if ( ! $active ) : ?>
				<button type="submit" name="slim_snippets_action" value="activate" class="button button-primary"><?php echo 'single-use' === $scope ? esc_html__( 'Run Once', 'slim-snippets' ) : esc_html__( 'Activate', 'slim-snippets' ); ?></button>
			<?php else : ?>
				<?php // A link below Save, not a button beside it where Activate was, so it is not clicked out of habit. ?>
				<p class="slim-snippets-deactivate"><button type="submit" name="slim_snippets_action" value="deactivate" class="button-link"><?php esc_html_e( 'Deactivate', 'slim-snippets' ); ?></button></p>
			<?php endif; ?>
		</div>
	</div>
	<?php
}

/**
 * Whether this request is a valid edit-screen save of the given snippet.
 *
 * @param int $id Snippet ID.
 * @return bool
 */
function slim_snippets_form_ok( $id ) {
	return isset( $_POST['slim_snippets_nonce'], $_POST['post_ID'] )
		&& (int) $_POST['post_ID'] === (int) $id
		&& wp_verify_nonce( sanitize_key( wp_unslash( $_POST['slim_snippets_nonce'] ) ), 'slim_snippets_save' )
		&& current_user_can( slim_snippets_cap() );
}

// Edit-screen saves always write the snippet as inactive first, so the code is
// stored even if testing it kills the request. save_post then activates it.
add_filter(
	'wp_insert_post_data',
	function ( $data, $postarr ) {
		$id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( 'slim_snippet' !== $data['post_type'] || ! slim_snippets_form_ok( $id ) ) {
			return $data;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in slim_snippets_form_ok().
		$action     = isset( $_POST['slim_snippets_action'] ) ? sanitize_key( wp_unslash( $_POST['slim_snippets_action'] ) ) : 'save';
		$was_active = 'publish' === get_post_status( $id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in slim_snippets_form_ok().
		$run_once = isset( $_POST['slim_snippets_scope'] ) && 'single-use' === sanitize_key( wp_unslash( $_POST['slim_snippets_scope'] ) );

		// Saving keeps an active snippet active, except one with the run-once scope
		// (just switched, or stored that way by WP-CLI): kept active, it would run on
		// the next request, so it is stored inactive and waits for a click on Run Once.
		$GLOBALS['slim_snippets_pending'][ $id ] = array(
			'activate'   => 'activate' === $action || ( 'save' === $action && $was_active && ! $run_once ),
			'was_active' => $was_active,
			'action'     => $action,
		);

		$data['post_status'] = 'draft';
		return $data;
	},
	20,
	2
);

add_action(
	'save_post_slim_snippet',
	function ( $id ) {
		if ( ! slim_snippets_form_ok( $id ) || ! isset( $GLOBALS['slim_snippets_pending'][ $id ] ) ) {
			return;
		}
		$pending = $GLOBALS['slim_snippets_pending'][ $id ];
		unset( $GLOBALS['slim_snippets_pending'][ $id ] );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in slim_snippets_form_ok().
		$scope = isset( $_POST['slim_snippets_scope'] ) ? sanitize_key( wp_unslash( $_POST['slim_snippets_scope'] ) ) : 'global';
		update_post_meta( $id, '_slim_snippets_scope', array_key_exists( $scope, slim_snippets_scopes() ) ? $scope : 'global' );
		delete_post_meta( $id, '_slim_snippets_error' );

		if ( $pending['was_active'] ) {
			update_post_meta( $id, '_slim_snippets_deactivated', time() );
		}
		// Only say so when the status changed; re-saving an active snippet just says "Snippet saved".
		if ( $pending['activate'] ) {
			if ( slim_snippets_report( $id, slim_snippets_activate( $id, $pending['was_active'] ), $pending['was_active'] ) && ! $pending['was_active'] ) {
				slim_snippets_notice( 'success', __( 'Snippet is active.', 'slim-snippets' ) );
			}
		} elseif ( $pending['was_active'] ) {
			// Saving with the run-once scope stores it inactive (see wp_insert_post_data above).
			// A click on Deactivate gets the plain notice, whatever the scope.
			slim_snippets_notice( 'success', 'save' === $pending['action'] && 'single-use' === $scope ? __( 'Snippet is inactive. Click Run Once to run it.', 'slim-snippets' ) : __( 'Snippet is inactive.', 'slim-snippets' ) );
		}
	}
);

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! slim_snippets_is_screen() ) {
			return;
		}

		// Autosave would read an empty #content and could overwrite the code.
		wp_dequeue_script( 'autosave' );

		// Core removes the padding of the Publish box (#submitdiv), whose ID the
		// Snippet box reuses. Give it the side padding the other boxes have. The
		// footer (#major-publishing-actions, styled by core) runs to the box edges.
		// It is a flex row here: before WordPress 7.0 core floats its parts and
		// needs a clearing div. The buttons are a flex row too, so the footer's
		// baseline is the Save text and Move to Trash lines up with it at any
		// button height, with Deactivate below. Save sits on white, as core's Save
		// Draft does: the secondary button text is under 4.5:1 on the grey footer.
		// On small screens, an invisible ::before makes the toggle and links easier
		// to tap without moving anything or growing their focus outline.
		slim_snippets_toggle_style();
		wp_add_inline_style( 'wp-admin', '#poststuff #submitdiv .inside{margin:6px 0 0;padding:0 12px}#submitdiv .slim-snippets-status{display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px}#slim-snippets-status-help{flex-basis:100%}#submitdiv #major-publishing-actions{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;row-gap:8px;margin:20px -12px 0;padding:10px 12px}#submitdiv #delete-action{float:none}#submitdiv #delete-action a{display:inline-block}#submitdiv #publishing-action{display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center;column-gap:4px;float:none;margin-left:auto}#submitdiv #publishing-action .button:not(.button-primary):not(:hover):not(:active){background:#fff}#submitdiv .slim-snippets-deactivate{flex-basis:100%;margin:6px 0 0;text-align:right}@media screen and (max-width:782px){#submitdiv .slim-toggle,#submitdiv .slim-snippets-export a,#submitdiv .slim-snippets-deactivate .button-link{position:relative}#submitdiv .slim-toggle::before,#submitdiv .slim-snippets-export a::before,#submitdiv .slim-snippets-deactivate .button-link::before{content:"";position:absolute;inset:-12px -4px}#submitdiv .slim-snippets-deactivate{margin-top:12px}}#slim-snippets-editor .slim-snippets-tag{margin:4px 0;font-family:Consolas,Monaco,monospace;color:#646970}' );

		$modes = slim_snippets_modes();

		// Follow the scope: name the button, and show the <style> or <script> tag
		// around CSS and JavaScript. Also ask before leaving with unsaved changes.
		// Not in the code editor script below, which does not load when the user
		// turned syntax highlighting off.
		wp_add_inline_script(
			'post',
			sprintf(
				'jQuery( function ( $ ) {
					var labels = %1$s, modes = %2$s, tags = %3$s, scope = $( "#slim-snippets-scope" ), toggle = $( "#submitdiv .slim-toggle" );
					// The Status toggle clicks the Activate or Deactivate button, whichever the box shows.
					toggle.on( "click", function () {
						if ( "true" !== toggle.attr( "aria-disabled" ) ) {
							$( "#submitdiv button[value=activate], #submitdiv button[value=deactivate]" ).trigger( "click" );
						}
					} );
					function sync() {
						var tag = tags[ modes[ scope.val() ] ] || [ "", "", "" ];
						// A run-once snippet never stays active, so the toggle cannot turn it on. Run Once runs it.
						// aria-disabled, not disabled: the toggle stays in the Tab order, and says why it is unavailable.
						var once = ! toggle.hasClass( "is-on" ) && "single-use" === scope.val();
						toggle.attr( { "aria-disabled": once ? "true" : null, "aria-describedby": once ? "slim-snippets-status-help" : null } );
						$( "#slim-snippets-status-help" ).prop( "hidden", ! once );
						$( "#submitdiv button[value=activate]" ).text( labels[ "single-use" === scope.val() ? 1 : 0 ] );
						$( "#slim-snippets-error-next [data-once]" ).each( function () {
							this.hidden = ( "1" === this.getAttribute( "data-once" ) ) !== ( "single-use" === scope.val() );
						} );
						$( "#slim-snippets-tag-open" ).text( tag[0] ).prop( "hidden", ! tag[0] );
						$( "#slim-snippets-tag-close" ).text( tag[1] ).prop( "hidden", ! tag[1] );
						$( "#slim-snippets-tag-help" ).text( tag[2] ).prop( "hidden", ! tag[2] );
					}
					scope.on( "change", sync );
					sync();
					// Ask before leaving with unsaved changes. Core asks only when autosave
					// runs, which is off here.
					var fields = $( "#title, #slim-snippets-code, #slim-snippets-desc, #slim-snippets-scope, #slim-snippets-priority, [name^=tax_input], [name^=newtag]" );
					function state() {
						$( "#slim-snippets-editor .CodeMirror" ).each( function () { this.CodeMirror.save(); } );
						return fields.serialize();
					}
					// A submit counts as saved, so leaving the page for the save does not ask.
					// If another handler stops the submit, nothing was saved. If the user
					// stops the request instead, later changes still ask.
					// One submit at a time, as in core\'s Publish box: a double-click on Run Once
					// would run the code twice. Coming back to the page from the browser history
					// allows the next one.
					var saved = state(), sent = false;
					$( "#post" ).on( "submit", function ( event ) {
						if ( sent ) {
							event.preventDefault();
							return;
						}
						var before = saved;
						saved = state();
						sent = true;
						setTimeout( function () {
							if ( event.isDefaultPrevented() || ( event.originalEvent && event.originalEvent.defaultPrevented ) ) {
								saved = before;
								sent = false;
							}
						} );
					} );
					window.addEventListener( "pageshow", function () { sent = false; } );
					window.addEventListener( "beforeunload", function ( event ) {
						if ( state() !== saved ) {
							event.preventDefault();
							event.returnValue = "";
						}
					} );
				} );',
				wp_json_encode( array( __( 'Activate', 'slim-snippets' ), __( 'Run Once', 'slim-snippets' ) ) ),
				wp_json_encode( $modes ),
				// wp_json_encode() writes "</" as "<\/", so the tags cannot end this inline script.
				wp_json_encode( slim_snippets_tags() )
			)
		);

		if ( ! slim_snippets_code_editor() ) {
			return; // The user turned syntax highlighting off: plain textarea.
		}
		wp_add_inline_script(
			'code-editor',
			sprintf(
				'jQuery( function ( $ ) {
					var modes = %s;
					// The editor was started right after the textarea (edit_form_after_title).
					var box = $( "#slim-snippets-editor .CodeMirror" )[0];
					if ( ! box ) {
						// Plain textarea: its Tab key and Ctrl+S work as usual, so the help would be wrong.
						$( "#slim-snippets-code-help" ).prop( "hidden", true );
						return;
					}
					var editor = box.CodeMirror;
					// Ctrl+S or Cmd+S in the editor clicks Save instead of opening the browser\'s Save Page dialog.
					var save = function () { $( "#submitdiv button[value=save]" ).trigger( "click" ); };
					editor.addKeyMap( { "Ctrl-S": save, "Cmd-S": save } );
					// Highlight the code as the scope\'s language.
					var scope = $( "#slim-snippets-scope" );
					function mode() { editor.setOption( "mode", modes[ scope.val() ] || "text/x-php" ); }
					scope.on( "change", mode );
					mode();
					// Mark the line the error names, such as "(snippet line 5)", until the code changes.
					var line = /\\(snippet line (\\d+)\\)/.exec( $( "#slim-snippets-error p" ).first().text() );
					if ( line && line[1] > 0 && line[1] <= editor.lineCount() ) {
						var marked = editor.addLineClass( line[1] - 1, "background", "slim-snippets-error-line" );
						editor.on( "change", function unmark() {
							editor.removeLineClass( marked, "background", "slim-snippets-error-line" );
							editor.off( "change", unmark );
						} );
					}
				} );',
				wp_json_encode( $modes )
			)
		);
		// The textarea gets the editor's height, so the box keeps its size when the editor replaces it.
		// On small screens a shorter editor keeps the Snippet box, below it, within reach.
		// The keyboard help stays on touch devices: a tablet can have a keyboard.
		// High Contrast mode drops background colors, so the error line gets an outline there.
		wp_add_inline_style( 'code-editor', '#slim-snippets-editor{margin-top:1em}#slim-snippets-code,#slim-snippets-editor .CodeMirror{height:60vh;min-height:300px}#slim-snippets-editor .CodeMirror{border:1px solid #c3c4c7}#slim-snippets-editor .CodeMirror-focused{border-color:#2271b1;box-shadow:0 0 0 1px #2271b1;outline:2px solid transparent}#slim-snippets-editor .slim-snippets-error-line{background:rgba(214,54,56,.2)}@media (forced-colors:active){#slim-snippets-editor .slim-snippets-error-line{outline:2px solid Highlight;outline-offset:-2px}}@media screen and (max-width:782px){#slim-snippets-code,#slim-snippets-editor .CodeMirror{height:40vh;min-height:200px}}' );
	}
);

add_filter(
	'post_updated_messages',
	function ( $messages ) {
		$messages['slim_snippet'] = array_fill( 0, 11, __( 'Snippet saved.', 'slim-snippets' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$messages['slim_snippet'][5] = isset( $_GET['revision'] )
			/* translators: %s: date and time of the revision */
			? sprintf( __( 'Snippet restored to revision from %s.', 'slim-snippets' ), wp_post_revision_title( (int) $_GET['revision'], false ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: false;
		return $messages;
	}
);

add_filter(
	'bulk_post_updated_messages',
	function ( $messages, $counts ) {
		$messages['slim_snippet'] = array(
			/* translators: %s: number of snippets */
			'updated'   => _n( '%s snippet updated.', '%s snippets updated.', $counts['updated'], 'slim-snippets' ),
			/* translators: %s: number of snippets */
			'locked'    => _n( '%s snippet not updated, somebody is editing it.', '%s snippets not updated, somebody is editing them.', $counts['locked'], 'slim-snippets' ),
			/* translators: %s: number of snippets */
			'deleted'   => _n( '%s snippet permanently deleted.', '%s snippets permanently deleted.', $counts['deleted'], 'slim-snippets' ),
			/* translators: %s: number of snippets */
			'trashed'   => _n( '%s snippet moved to the Trash.', '%s snippets moved to the Trash.', $counts['trashed'], 'slim-snippets' ),
			/* translators: %s: number of snippets */
			'untrashed' => _n( '%s snippet restored from the Trash (inactive).', '%s snippets restored from the Trash (inactive).', $counts['untrashed'], 'slim-snippets' ),
		);
		return $messages;
	},
	10,
	2
);

/*
 * Tags screens. Tags only group and filter snippets, so the description that
 * WordPress offers for every term has no use: hide its column on the Tags
 * screen and its field there and on the Edit Tag screen.
 */

add_filter(
	'manage_edit-slim_snippet_tag_columns',
	function ( $columns ) {
		unset( $columns['description'] );
		return $columns;
	}
);

/**
 * Hide the Description field of the Add New Tag and Edit Tag forms.
 */
function slim_snippets_hide_tag_description() {
	echo '<style>.term-description-wrap{display:none}</style>';
}
add_action( 'slim_snippet_tag_pre_add_form', 'slim_snippets_hide_tag_description' );
add_action( 'slim_snippet_tag_pre_edit_form', 'slim_snippets_hide_tag_description' );

// Say "Tag added." and "Tag updated." as core does for post tags, not "Item added.".
add_filter(
	'term_updated_messages',
	function ( $messages ) {
		if ( isset( $messages['post_tag'] ) ) {
			$messages['slim_snippet_tag'] = $messages['post_tag'];
		}
		return $messages;
	}
);

/*
 * List screen.
 */

add_filter(
	'manage_slim_snippet_posts_columns',
	function ( $columns ) {
		$columns = array(
			'cb'                        => $columns['cb'],
			'slim_status'               => __( 'Status', 'slim-snippets' ),
			'title'                     => __( 'Name', 'slim-snippets' ),
			'slim_scope'                => __( 'Scope', 'slim-snippets' ),
			'slim_priority'             => __( 'Priority', 'slim-snippets' ),
			'taxonomy-slim_snippet_tag' => __( 'Tags', 'slim-snippets' ),
			'slim_id'                   => __( 'ID', 'slim-snippets' ),
			'slim_created'              => __( 'Created', 'slim-snippets' ),
			'slim_modified'             => __( 'Modified', 'slim-snippets' ),
		);
		// Trashed snippets have no on/off state, so the column would be empty.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View check.
		if ( isset( $_GET['post_status'] ) && 'trash' === $_GET['post_status'] ) {
			unset( $columns['slim_status'] );
		}
		return $columns;
	}
);

add_action(
	'manage_slim_snippet_posts_custom_column',
	function ( $column, $id ) {
		switch ( $column ) {
			case 'slim_status':
				slim_snippets_status_cell( get_post( $id ) );
				break;
			case 'slim_scope':
				$scopes = slim_snippets_scopes();
				$scope  = slim_snippets_scope( $id );
				echo esc_html( isset( $scopes[ $scope ] ) ? $scopes[ $scope ] : $scope );
				break;
			case 'slim_priority':
				echo (int) get_post_field( 'menu_order', $id );
				break;
			case 'slim_id':
				echo (int) $id;
				break;
			case 'slim_created':
				// The site's Date Format and Time Format from Settings > General.
				echo esc_html( get_the_date( '', $id ) . ' ' . get_the_time( '', $id ) );
				break;
			case 'slim_modified':
				echo esc_html( get_the_modified_date( '', $id ) . ' ' . get_the_modified_time( '', $id ) );
				break;
		}
	},
	10,
	2
);

/**
 * Status column: an on/off toggle that activates or deactivates the snippet. It links
 * to the same admin-post action as the bulk actions, so activating still runs
 * every check. A run-once snippet never stays active, so it gets a Run Once
 * button instead.
 *
 * @param WP_Post $post Snippet.
 */
function slim_snippets_status_cell( $post ) {
	if ( 'trash' === $post->post_status ) {
		return;
	}
	$name   = slim_snippets_name( $post->ID );
	$active = 'publish' === $post->post_status;

	if ( ! $active && 'single-use' === slim_snippets_scope( $post->ID ) ) {
		printf(
			'<a class="button button-small" href="%s">%s<span class="screen-reader-text"> "%s"</span></a>',
			esc_url( slim_snippets_action_url( 'activate', $post->ID ) ),
			esc_html__( 'Run Once', 'slim-snippets' ),
			esc_html( $name )
		);
		return;
	}

	$class = ( $active ? ' is-on' : '' ) . ( get_post_meta( $post->ID, '_slim_snippets_error', true ) ? ' has-error' : '' );
	/* translators: %s: snippet name */
	$action = $active ? __( 'Deactivate "%s"', 'slim-snippets' ) : __( 'Activate "%s"', 'slim-snippets' );
	printf(
		'<a class="slim-toggle%s" href="%s"><span class="slim-toggle-track" aria-hidden="true"></span>%s<span class="screen-reader-text">: %s</span></a>',
		esc_attr( $class ),
		esc_url( slim_snippets_action_url( $active ? 'deactivate' : 'activate', $post->ID ) ),
		$active ? esc_html__( 'Active', 'slim-snippets' ) : esc_html__( 'Inactive', 'slim-snippets' ),
		esc_html( sprintf( $action, $name ) )
	);
}

/**
 * Styles for the Status toggle: a link on the snippets list, a button in the
 * Snippet box on the edit screen.
 */
function slim_snippets_toggle_style() {
	// Grey when inactive, blue when active, red after an error. The button's padding keeps
	// its focus ring off the text; the negative margin keeps the toggle in place.
	wp_add_inline_style( 'wp-admin', '.slim-toggle{display:inline-flex;align-items:center;gap:6px;color:#50575e;text-decoration:none}.slim-toggle.is-on{color:#1d2327}.slim-toggle-track{position:relative;flex:none;width:28px;height:16px;border-radius:8px;background:#8c8f94}.slim-toggle-track::after{content:"";position:absolute;top:2px;left:2px;width:12px;height:12px;border-radius:50%;background:#fff}.is-on .slim-toggle-track{background:#2271b1}.is-on .slim-toggle-track::after{left:14px}.has-error .slim-toggle-track{background:#d63638}.slim-toggle:not([aria-disabled=true]):hover .slim-toggle-track{filter:brightness(.85)}button.slim-toggle{margin:-2px -4px;padding:2px 4px;border:0;background:none;font:inherit;cursor:pointer}button.slim-toggle:focus{box-shadow:0 0 0 2px #2271b1;outline:2px solid transparent}button.slim-toggle[aria-disabled=true]{cursor:default}button.slim-toggle[aria-disabled=true] .slim-toggle-track{opacity:.5}' );

	// High Contrast mode would paint the track and knob in the page color; draw them in system colors.
	wp_add_inline_style( 'wp-admin', '@media (forced-colors:active){.slim-toggle-track{forced-color-adjust:none;background:Canvas;outline:1px solid CanvasText}.slim-toggle-track::after{background:CanvasText}.is-on .slim-toggle-track{background:Highlight;outline-color:Highlight}.is-on .slim-toggle-track::after{background:HighlightText}}' );
}

add_filter(
	'manage_edit-slim_snippet_sortable_columns',
	function ( $columns ) {
		$columns = array_merge(
			$columns,
			array(
				'slim_priority' => 'menu_order',
				'slim_id'       => 'ID',
				'slim_created'  => 'date',
				'slim_modified' => 'modified',
			)
		);
		// Show the Sort order screen option's arrow before any heading is clicked (WordPress 6.3+).
		$sort = slim_snippets_list_sort();
		if ( $sort ) {
			list( , $column, $field, $order ) = slim_snippets_sort_choices()[ $sort ];
			$columns[ $column ]               = array( $field, false, '', '', strtolower( $order ) );
		}
		return $columns;
	}
);

// Published/Draft read as Active/Inactive on the snippets list (this request only).
add_action(
	'load-edit.php',
	function () {
		global $wp_post_statuses;
		if ( ! slim_snippets_is_screen() ) {
			return;
		}
		/* translators: %s: number of snippets */
		$wp_post_statuses['publish']->label_count = _n_noop( 'Active <span class="count">(%s)</span>', 'Active <span class="count">(%s)</span>', 'slim-snippets' );
		/* translators: %s: number of snippets */
		$wp_post_statuses['draft']->label_count = _n_noop( 'Inactive <span class="count">(%s)</span>', 'Inactive <span class="count">(%s)</span>', 'slim-snippets' );

		// Grey "No description" in Extended view (core prints the excerpt as bare text, so style the cell).
		wp_add_inline_style( 'wp-admin', '.table-view-excerpt .slim-snippets-no-desc .column-title{color:#646970;font-style:italic}.table-view-excerpt .slim-snippets-no-desc .column-title strong{color:#50575e}.table-view-excerpt .slim-snippets-no-desc .column-title :is(strong,.row-actions){font-style:normal}' );

		slim_snippets_toggle_style();
		wp_add_inline_style( 'wp-admin', '.column-slim_status{width:8em}' );

		// On small screens core labels each cell with its column name, placed for cells after Name only; the toggle already says Active or Inactive.
		wp_add_inline_style( 'wp-admin', '@media screen and (max-width:782px){#the-list td.column-slim_status::before{content:none}}' );
	}
);

// Extended view shows the Description under the title. Without one, core would
// build an excerpt from the code (texturized, so quotes turn curly); show a
// placeholder instead, and nothing in Compact view.
add_filter(
	'get_the_excerpt',
	function ( $excerpt, $post ) {
		if ( 'slim_snippet' !== $post->post_type ) {
			return $excerpt;
		}
		if ( '' !== trim( $post->post_excerpt ) ) {
			return $post->post_excerpt;
		}
		return isset( $GLOBALS['mode'] ) && 'excerpt' === $GLOBALS['mode'] ? __( 'No description', 'slim-snippets' ) : '';
	},
	20,
	2
);

add_filter(
	'post_class',
	function ( $classes, $css_class, $post_id ) {
		if ( 'slim_snippet' === get_post_type( $post_id ) && '' === trim( get_post_field( 'post_excerpt', $post_id ) ) ) {
			$classes[] = 'slim-snippets-no-desc';
		}
		return $classes;
	},
	10,
	3
);

add_filter(
	'display_post_states',
	function ( $states, $post ) {
		if ( 'slim_snippet' !== $post->post_type ) {
			return $states;
		}
		unset( $states['draft'] );
		if ( 'draft' === $post->post_status ) {
			$states['slim_inactive'] = __( 'Inactive', 'slim-snippets' );
		}
		if ( get_post_meta( $post->ID, '_slim_snippets_error', true ) ) {
			$states['slim_error'] = __( 'Error', 'slim-snippets' );
		}
		return $states;
	},
	10,
	2
);

/**
 * Query args for inactive snippets deactivated in the last 7 days.
 *
 * @return array
 */
function slim_snippets_recent_args() {
	return array(
		'post_status' => 'draft',
		'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- Small table, admin only.
			array(
				'key'     => '_slim_snippets_deactivated',
				'value'   => time() - WEEK_IN_SECONDS,
				'compare' => '>=',
				'type'    => 'NUMERIC',
			),
		),
	);
}

/**
 * Once per version, on the first admin page load after an update.
 */
function slim_snippets_upgrade() {
	if ( SLIM_SNIPPETS_VERSION === get_option( 'slim_snippets_version' ) ) {
		return;
	}
	// Before 1.2.6, tag counts left out inactive snippets and were not updated
	// on activation, so most were 0.
	$tags = get_terms(
		array(
			'taxonomy'   => 'slim_snippet_tag',
			'hide_empty' => false,
			'fields'     => 'tt_ids',
		)
	);
	if ( $tags && ! is_wp_error( $tags ) ) {
		wp_update_term_count_now( $tags, 'slim_snippet_tag' );
	}
	update_option( 'slim_snippets_version', SLIM_SNIPPETS_VERSION, true );
}
add_action( 'admin_init', 'slim_snippets_upgrade' );

// A tag link in the Tags column filters the list by that tag. Show the filter
// as the current view, so the list does not look unchanged; All clears it.
add_filter(
	'views_edit-slim_snippet',
	function ( $views ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- View filter.
		$tag = isset( $_GET['taxonomy'], $_GET['term'] ) && 'slim_snippet_tag' === $_GET['taxonomy']
			? get_term_by( 'slug', sanitize_text_field( wp_unslash( $_GET['term'] ) ), 'slim_snippet_tag' )
			: false;
		// phpcs:enable
		if ( $tag ) {
			$views['slim_tag'] = sprintf(
				'<a href="%s" class="current" aria-current="page">%s <span class="count">(%d)</span></a>',
				esc_url( admin_url( 'edit.php?post_type=slim_snippet&taxonomy=slim_snippet_tag&term=' . rawurlencode( $tag->slug ) ) ),
				/* translators: %s: tag name */
				esc_html( sprintf( __( 'Tag: %s', 'slim-snippets' ), $tag->name ) ),
				$GLOBALS['wp_query']->found_posts
			);
		}
		return $views;
	}
);

add_filter(
	'views_edit-slim_snippet',
	function ( $views ) {
		$args  = array(
			'post_type'   => 'slim_snippet',
			'numberposts' => -1,
			'fields'      => 'ids',
		);
		$count = count( get_posts( array_merge( slim_snippets_recent_args(), $args ) ) );
		if ( ! $count ) {
			return $views;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View filter.
		$current = ! empty( $_GET['slim_recent'] );
		$link    = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( admin_url( 'edit.php?post_type=slim_snippet&post_status=draft&slim_recent=1' ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Recently Active', 'slim-snippets' ),
			$count
		);

		$out = array();
		foreach ( $views as $key => $view ) {
			if ( $current ) {
				$view = str_replace( array( ' class="current"', ' aria-current="page"' ), '', $view );
			}
			$out[ $key ] = $view;
			if ( 'draft' === $key ) {
				$out['slim_recent'] = $link;
			}
		}
		if ( ! isset( $out['slim_recent'] ) ) {
			$out['slim_recent'] = $link;
		}
		return $out;
	}
);

add_action(
	'pre_get_posts',
	function ( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'slim_snippet' !== $query->get( 'post_type' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View filter.
		if ( ! empty( $_GET['slim_recent'] ) ) {
			foreach ( slim_snippets_recent_args() as $key => $value ) {
				$query->set( $key, $value );
			}
		}
		$sort = slim_snippets_list_sort();
		if ( $sort ) {
			list( , , $field, $order ) = slim_snippets_sort_choices()[ $sort ];
			$orderby                   = array( $field => $order );
			if ( 'ID' !== $field && 'title' !== $field ) {
				$orderby['title'] = 'ASC'; // Snippets with the same priority or time, by name.
			}
			$query->set( 'orderby', $orderby );
		}
	}
);

/**
 * Orders for the snippets list's Sort order screen option, by label: label,
 * column, query orderby (also the column's sortable orderby), and direction.
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
 */
function slim_snippets_sort_choices() {
	$choices = array(
		'id_desc'       => array( __( 'ID, newest first', 'slim-snippets' ), 'slim_id', 'ID', 'DESC' ),
		'id_asc'        => array( __( 'ID, oldest first', 'slim-snippets' ), 'slim_id', 'ID', 'ASC' ),
		'modified_desc' => array( __( 'Modified, newest first', 'slim-snippets' ), 'slim_modified', 'modified', 'DESC' ),
		'modified_asc'  => array( __( 'Modified, oldest first', 'slim-snippets' ), 'slim_modified', 'modified', 'ASC' ),
		'title_asc'     => array( __( 'Name, A to Z', 'slim-snippets' ), 'title', 'title', 'ASC' ),
		'title_desc'    => array( __( 'Name, Z to A', 'slim-snippets' ), 'title', 'title', 'DESC' ),
		'priority_desc' => array( __( 'Priority, highest first', 'slim-snippets' ), 'slim_priority', 'menu_order', 'DESC' ),
		'priority_asc'  => array( __( 'Priority, lowest first', 'slim-snippets' ), 'slim_priority', 'menu_order', 'ASC' ),
	);
	uasort( $choices, fn( $a, $b ) => strnatcasecmp( $a[0], $b[0] ) ); // Alphabetical once translated.
	return $choices;
}

/**
 * The current user's Sort order screen option.
 *
 * @return string A key of slim_snippets_sort_choices().
 */
function slim_snippets_user_sort() {
	$sort = get_user_meta( get_current_user_id(), 'slim_snippets_sort', true );
	return is_string( $sort ) && isset( slim_snippets_sort_choices()[ $sort ] ) ? $sort : 'id_desc';
}

/**
 * The Sort order screen option, when it applies to this request: not after a
 * column heading is clicked, in Recently Active (newest turned off first), or
 * in search results (core puts title matches first).
 *
 * @return string A key of slim_snippets_sort_choices(), or '' when it does not apply.
 */
function slim_snippets_list_sort() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View check.
	if ( ! empty( $_GET['orderby'] ) || ! empty( $_GET['slim_recent'] ) || ( isset( $_GET['s'] ) && '' !== $_GET['s'] ) ) {
		return '';
	}
	return slim_snippets_user_sort();
}

// Sort order in Screen Options on the snippets list, after Pagination.
add_filter(
	'screen_settings',
	function ( $settings, $screen ) {
		if ( 'edit-slim_snippet' !== $screen->id ) {
			return $settings;
		}
		$options = '';
		foreach ( slim_snippets_sort_choices() as $key => $choice ) {
			$options .= '<option value="' . esc_attr( $key ) . '"' . selected( $key, slim_snippets_user_sort(), false ) . '>' . esc_html( $choice[0] ) . '</option>';
		}
		return $settings . '<fieldset class="screen-options"><legend>' . esc_html__( 'Sort order', 'slim-snippets' ) . '</legend>'
			. '<label for="slim-snippets-sort">' . esc_html__( 'Default order:', 'slim-snippets' ) . '</label> '
			. '<select id="slim-snippets-sort" name="slim_snippets_sort">' . $options . '</select></fieldset>';
	},
	10,
	2
);

/**
 * Save the Sort order screen option. Core saves the form's other field (items
 * per page) and redirects before admin_init, so this runs on wp_loaded.
 */
function slim_snippets_save_sort() {
	if ( ! isset( $_POST['slim_snippets_sort'], $_POST['screenoptionnonce'] )
		|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['screenoptionnonce'] ) ), 'screen-options-nonce' )
		|| ! current_user_can( slim_snippets_cap() ) ) {
		return;
	}
	$sort = sanitize_key( wp_unslash( $_POST['slim_snippets_sort'] ) );
	if ( isset( slim_snippets_sort_choices()[ $sort ] ) ) {
		update_user_meta( get_current_user_id(), 'slim_snippets_sort', $sort );
	}
}
add_action( 'wp_loaded', 'slim_snippets_save_sort' );

// Search tag names too. Core already searches the name, code and description.
add_filter(
	'posts_search',
	function ( $search, $query ) {
		global $wpdb;
		if ( '' === $search || ! is_admin() || ! $query->is_main_query() || 'slim_snippet' !== $query->get( 'post_type' ) ) {
			return $search;
		}
		$tags = $wpdb->prepare(
			"{$wpdb->posts}.ID IN (SELECT tr.object_id FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			WHERE tt.taxonomy = 'slim_snippet_tag' AND t.name LIKE %s)",
			'%' . $wpdb->esc_like( $query->get( 's' ) ) . '%'
		);
		// Concatenate rather than use $tags as a preg_replace() replacement, where
		// "$0" or "\\" in the search term would be read as references.
		return ' AND ( ' . $tags . ' OR (' . preg_replace( '/^\s*AND\s*\(/', '', $search, 1 ) . ')';
	},
	10,
	2
);

/**
 * URL for a row action.
 *
 * @param string     $action activate, deactivate, duplicate, or export.
 * @param int|string $ids    Snippet ID(s), comma separated, or 'all'.
 * @return string
 */
function slim_snippets_action_url( $action, $ids ) {
	return wp_nonce_url( admin_url( 'admin-post.php?action=slim_snippets_' . $action . '&ids=' . $ids ), 'slim_snippets_row' );
}

add_filter(
	'post_row_actions',
	function ( $actions, $post ) {
		if ( 'slim_snippet' !== $post->post_type ) {
			return $actions;
		}
		unset( $actions['inline hide-if-no-js'] ); // Quick Edit could change the status without the checks.
		if ( 'trash' === $post->post_status ) {
			return $actions;
		}

		// Activate and Deactivate are the toggle in the Status column.
		$link = function ( $action, $label ) use ( $post ) {
			return sprintf(
				'<a href="%s">%s<span class="screen-reader-text"> "%s"</span></a>',
				esc_url( slim_snippets_action_url( $action, $post->ID ) ),
				esc_html( $label ),
				esc_html( slim_snippets_name( $post->ID ) )
			);
		};

		// Edit first, as the most used, then Duplicate, Export, and core's Trash.
		$edit = isset( $actions['edit'] ) ? array( 'edit' => $actions['edit'] ) : array();
		return $edit + array(
			'slim_duplicate' => $link( 'duplicate', __( 'Duplicate', 'slim-snippets' ) ),
			'slim_export'    => $link( 'export', __( 'Export', 'slim-snippets' ) ),
		) + $actions;
	},
	10,
	2
);

add_filter(
	'bulk_actions-edit-slim_snippet',
	function ( $actions ) {
		unset( $actions['edit'] ); // Bulk Edit could change the status without the checks.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View check.
		if ( isset( $_GET['post_status'] ) && 'trash' === $_GET['post_status'] ) {
			return $actions;
		}
		return array(
			'slim_snippets_activate'   => __( 'Activate', 'slim-snippets' ),
			'slim_snippets_deactivate' => __( 'Deactivate', 'slim-snippets' ),
			'slim_snippets_export'     => __( 'Export', 'slim-snippets' ),
		) + $actions;
	}
);

add_filter(
	'handle_bulk_actions-edit-slim_snippet',
	function ( $redirect, $action, $ids ) {
		slim_snippets_do_action( $action, $ids );
		return $redirect;
	},
	10,
	3
);

foreach ( array( 'activate', 'deactivate', 'duplicate', 'export' ) as $slim_snippets_action ) {
	add_action(
		'admin_post_slim_snippets_' . $slim_snippets_action,
		function () use ( $slim_snippets_action ) {
			check_admin_referer( 'slim_snippets_row' );
			$ids = isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '';
			if ( 'all' === $ids ) {
				$ids = get_posts(
					array(
						'post_type'   => 'slim_snippet',
						'post_status' => array( 'publish', 'draft' ),
						'numberposts' => -1,
						'fields'      => 'ids',
						'orderby'     => 'ID',
						'order'       => 'ASC',
					)
				);
			}
			slim_snippets_do_action( 'slim_snippets_' . $slim_snippets_action, wp_parse_id_list( $ids ) );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=slim_snippet' ) );
			exit;
		}
	);
}
unset( $slim_snippets_action );

/**
 * Run a row or bulk action. Export sends a file and exits; Duplicate opens
 * the copy's edit screen and exits.
 *
 * @param string $action Action name.
 * @param int[]  $ids    Snippet IDs.
 */
function slim_snippets_do_action( $action, $ids ) {
	if ( ! current_user_can( slim_snippets_cap() ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage snippets.', 'slim-snippets' ), 403 );
	}
	$ids = array_filter( array_map( 'absint', (array) $ids ) );

	switch ( $action ) {
		case 'slim_snippets_export':
			slim_snippets_download( $ids );
			break;

		// A row action: exactly one snippet.
		case 'slim_snippets_duplicate':
			$id   = 1 === count( $ids ) ? (int) reset( $ids ) : 0;
			$copy = slim_snippets_duplicate( $id );
			if ( is_wp_error( $copy ) ) {
				/* translators: %s: reason */
				slim_snippets_notice( 'error', sprintf( __( 'The snippet was not duplicated: %s', 'slim-snippets' ), $copy->get_error_message() ) );
				break;
			}
			/* translators: 1: name of the copy, 2: name of the original snippet */
			slim_snippets_notice( 'success', sprintf( __( '"%1$s" is an inactive copy of "%2$s".', 'slim-snippets' ), slim_snippets_name( $copy ), slim_snippets_name( $id ) ) );
			wp_safe_redirect( admin_url( 'post.php?post=' . $copy . '&action=edit' ) );
			exit;

		// One snippet is named in the notice, so a screen reader user hears which one changed.
		case 'slim_snippets_activate':
			$done = array();
			foreach ( $ids as $id ) {
				if ( slim_snippets_report( $id, slim_snippets_activate( $id ) ) ) {
					$done[] = $id;
				}
			}
			if ( 1 === count( $done ) ) {
				/* translators: %s: snippet name */
				slim_snippets_notice( 'success', sprintf( __( '"%s" is now active.', 'slim-snippets' ), slim_snippets_name( $done[0] ) ) );
			} elseif ( $done ) {
				/* translators: %d: number of snippets */
				slim_snippets_notice( 'success', sprintf( _n( '%d snippet activated.', '%d snippets activated.', count( $done ), 'slim-snippets' ), count( $done ) ) );
			}
			break;

		case 'slim_snippets_deactivate':
			$done = array();
			foreach ( $ids as $id ) {
				if ( 'publish' === get_post_status( $id ) && 'slim_snippet' === get_post_type( $id ) ) {
					slim_snippets_set_status( $id, 'draft' );
					$done[] = $id;
				}
			}
			if ( 1 === count( $done ) ) {
				/* translators: %s: snippet name */
				slim_snippets_notice( 'success', sprintf( __( '"%s" is now inactive.', 'slim-snippets' ), slim_snippets_name( $done[0] ) ) );
			} else {
				/* translators: %d: number of snippets */
				slim_snippets_notice( 'success', sprintf( _n( '%d snippet deactivated.', '%d snippets deactivated.', count( $done ), 'slim-snippets' ), count( $done ) ) );
			}
			break;
	}
}

/*
 * Export and import. The JSON matches Code Snippets' export, so files move
 * both ways between the two plugins.
 */

/**
 * Build export data.
 *
 * @param int[] $ids Snippet IDs.
 * @return array
 */
function slim_snippets_export_data( $ids ) {
	$snippets = array();
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( ! $post || 'slim_snippet' !== $post->post_type ) {
			continue;
		}
		$tags       = wp_get_post_terms( $post->ID, 'slim_snippet_tag', array( 'fields' => 'names' ) );
		$snippets[] = array(
			'id'       => $post->ID,
			'name'     => $post->post_title,
			'desc'     => str_replace( "\r\n", "\n", $post->post_excerpt ),
			'code'     => str_replace( "\r\n", "\n", $post->post_content ),
			'tags'     => is_array( $tags ) ? $tags : array(),
			'scope'    => slim_snippets_scope( $post->ID ),
			'priority' => (int) $post->menu_order,
			'active'   => 'publish' === $post->post_status,
			'modified' => $post->post_modified,
		);
	}
	return array(
		'generator'    => 'Slim Snippets v' . SLIM_SNIPPETS_VERSION,
		'date_created' => gmdate( 'Y-m-d H:i' ),
		'snippets'     => $snippets,
	);
}

/**
 * Send snippets as a JSON download and exit.
 *
 * @param int[] $ids Snippet IDs.
 */
function slim_snippets_download( $ids ) {
	$data  = slim_snippets_export_data( $ids );
	$title = 1 === count( $data['snippets'] ) ? $data['snippets'][0]['name'] : get_bloginfo( 'name' );
	$file  = sanitize_file_name( strtolower( $title ) . '.slim-snippets.json' );

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $file . '"' );
	echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	exit;
}

/**
 * Convert a Code Snippets description (HTML from its visual editor) to the
 * plain text Slim Snippets uses. Paragraphs become blank-line breaks, list
 * items become "- " lines, and links keep their URL in parentheses.
 *
 * @param string $html Description HTML.
 * @return string Plain text.
 */
function slim_snippets_html_to_text( $html ) {
	// One line break next to a block tag is source layout, not text. A blank
	// line is a paragraph break (descriptions saved without <p> tags), so it
	// keeps one newline. Inside <pre>, whitespace is text and is not trimmed.
	$block = 'p|div|ul|ol|li|h[1-6]|blockquote|table|thead|tbody|tfoot|tr|td|th|hr|figure|figcaption';
	$ws    = '[ \t]*\n?[ \t]*';
	$text  = preg_replace(
		array( '#<!--.*?-->#s', '#' . $ws . '(</?(?:' . $block . ')(?=[\s/>])[^>]*>)' . $ws . '#i', '#' . $ws . '(<pre(?=[\s>])[^>]*>)|(</pre>)' . $ws . '#i' ),
		array( '', '$1', '$1$2' ),
		str_replace( "\r\n", "\n", (string) $html )
	);
	$text  = preg_replace_callback(
		'#<a\s(?:[^>]*?\s)?href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))[^>]*>(.*?)</a>#is',
		function ( $m ) {
			$url   = $m[1] . $m[2] . $m[3];
			$plain = array_map( 'html_entity_decode', array( trim( wp_strip_all_tags( $m[4] ) ), $url ) );
			$same  = in_array( $plain[0], array( '', $plain[1], preg_replace( '#^[a-z]+:(//)?#i', '', $plain[1] ) ), true );
			return $same ? $url : $m[4] . ' (' . $url . ')';
		},
		$text
	);
	// Line breaks for blocks. "</li>" goes first so a nested list's "\n" and
	// the next "<li>" merge into one line break.
	$text = preg_replace(
		array( '#[ \t]*<br\s*/?>\n?#i', '#</li>#i', '#<tr(?=[\s/>])[^>]*>|</(?:ul|ol)>#i', '#\n?<li(?=[\s/>])[^>]*>#i', '#</t[dh]>#i', '#</?(?:p|div|h[1-6]|blockquote|pre|table|hr|figure)(?=[\s/>])[^>]*>#i' ),
		array( "\n", '', "\n", "\n- ", ' ', "\n\n" ),
		$text
	);
	// Strip only the formatting tags an editor produces. Anything else, like
	// the placeholder in "option_<key>", is text the author typed.
	$text = preg_replace( '#</?(?:a|abbr|b|blockquote|cite|code|del|div|em|figcaption|figure|font|h[1-6]|hr|i|img|ins|kbd|li|mark|ol|p|pre|q|s|small|span|strong|sub|sup|table|tbody|td|tfoot|th|thead|tr|u|ul)(?=[\s/>])[^>]*>#i', '', $text );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = str_replace( "\xC2\xA0", ' ', $text ); // Non-breaking spaces from &nbsp;.
	// "<li><p>a</p>" puts the item text on the line after its "- ": join them.
	$text = preg_replace( array( '/^- \n+/m', '/[ \t]+\n/', "/\n{3,}/" ), array( '- ', "\n", "\n\n" ), $text );
	return trim( $text );
}

/**
 * Whether a Code Snippets snippet ran only where a Code Snippets condition
 * allowed. Slim Snippets has no conditions, so such a snippet is copied
 * inactive: active, it would run everywhere.
 *
 * @param array $snippet Code Snippets table row or export entry.
 * @return bool
 */
function slim_snippets_has_condition( $snippet ) {
	return ! empty( $snippet['condition_id'] ) || ! empty( $snippet['conditionId'] );
}

/**
 * Snippets here (active or inactive), keyed by name and code, to tell whether
 * an import or migration would add a copy of one. Line endings are ignored:
 * saving in the editor turns "\r\n" into "\n". Names are compared without
 * control characters, tags, extra spaces, or "%xx" text, so a snippet imported
 * before 1.9.0, when names lost them, still matches its export. Entities are
 * decoded first, so "&" and "&amp;" match whether or not a name was saved with
 * the title filters of a user who cannot post unfiltered HTML, and an encoded
 * tag such as "&lt;head&gt;" is taken out like a typed one. Every name first
 * gets the title filter kses applies for a user who cannot post unfiltered
 * HTML, after slim_snippets_clean_name() (which takes out control characters
 * as kses does, but keeps line breaks, tabs, and DEL as a space), so the key
 * depends only on the name and code, not on who saved the snippet or who is
 * signed in. When two snippets have the same key, an active one is
 * kept, so Migrate never activates an inactive copy of code that already runs.
 *
 * @return array{0: callable, 1: WP_Post[]} The key function (name, code) and the snippets by key.
 */
function slim_snippets_copies() {
	$decode = fn( $text ) => html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$key_of = fn( $name, $code ) => $decode( sanitize_text_field( slim_snippets_clean_name( $decode( wp_kses( slim_snippets_clean_name( $name ), 'title_save_pre' ) ) ) ) ) . "\0" . trim( str_replace( array( "\r\n", "\r" ), "\n", $code ) );
	$have   = array();
	$add    = function ( $key, $post ) use ( &$have ) {
		if ( ! isset( $have[ $key ] ) || 'publish' === $post->post_status ) {
			$have[ $key ] = $post;
		}
	};
	foreach ( get_posts( array( 'post_type' => 'slim_snippet', 'post_status' => array( 'publish', 'draft' ), 'numberposts' => -1 ) ) as $post ) {
		$add( $key_of( $post->post_title, $post->post_content ), $post );
		// An untitled snippet was saved as "Snippet <ID>": it is still a copy of
		// an untitled snippet with the same code.
		if ( slim_snippets_default_title( $post->ID ) === $post->post_title ) {
			$add( $key_of( '', $post->post_content ), $post );
		}
	}
	return array( $key_of, $have );
}

/**
 * A snippet name from an import file or Code Snippets, kept as typed, as the
 * edit screen keeps it: only invalid UTF-8 and control characters are taken
 * out. Line breaks, tabs, and DEL become a space. The other control
 * characters are removed, as kses removes them (wp_kses_no_null()), so a
 * name gets the same copy key whether or not kses saved it. WordPress still
 * filters it when it is saved by a user who cannot post unfiltered HTML.
 *
 * @param mixed $name The name from the file or the Code Snippets table.
 * @return string
 */
function slim_snippets_clean_name( $name ) {
	$name = is_scalar( $name ) ? wp_check_invalid_utf8( (string) $name ) : '';
	$name = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]+/', '', $name );
	return trim( (string) preg_replace( '/[\t\n\r\x7F]+/', ' ', $name ) );
}

/**
 * Import one snippet from Slim Snippets or Code Snippets export data, as an
 * inactive snippet (or into the Trash). Activating is up to the caller.
 *
 * @param array $snippet            One entry of the export's "snippets" array.
 * @param bool  $from_code_snippets Whether the file came from Code Snippets, whose descriptions are HTML.
 * @param bool  $keep_trash         Import snippets that are trashed in the export into the Trash instead of skipping them.
 * @return array{0: string, 1: string, 2: int} State ('imported', 'trash', 'skipped' or 'error'), a note, and the new ID.
 */
function slim_snippets_import_snippet( $snippet, $from_code_snippets = false, $keep_trash = false ) {
	// A missing field gets its default. A field of the wrong type is not cast
	// to "Array": a bad scope or code skips the snippet, anything else is
	// treated as missing.
	$scope = $snippet['scope'] ?? 'global';
	$scope = is_string( $scope ) ? $scope : '';
	$name  = slim_snippets_clean_name( $snippet['name'] ?? '' );
	if ( ! empty( $snippet['trashed'] ) && ! $keep_trash ) {
		/* translators: %s: snippet name */
		return array( 'skipped', sprintf( __( '"%s": in the Trash when it was exported', 'slim-snippets' ), $name ), 0 );
	}
	if ( ! array_key_exists( $scope, slim_snippets_scopes() ) ) {
		/* translators: 1: snippet name, 2: scope name from the export file */
		return array( 'skipped', sprintf( __( '"%1$s": unsupported scope "%2$s"', 'slim-snippets' ), $name, $scope ), 0 );
	}
	$code = $snippet['code'] ?? '';
	if ( ! is_string( $code ) ) {
		/* translators: %s: snippet name */
		return array( 'skipped', sprintf( __( '"%s": the code is not text', 'slim-snippets' ), $name ), 0 );
	}

	$desc = $snippet['desc'] ?? $snippet['description'] ?? '';
	$desc = is_string( $desc ) ? $desc : '';
	$desc = $from_code_snippets ? slim_snippets_html_to_text( $desc ) : $desc;
	if ( slim_snippets_has_condition( $snippet ) ) {
		$desc = trim( $desc . "\n\n" . __( 'This snippet ran only where a Code Snippets condition allowed. Add that condition to the snippet before activation.', 'slim-snippets' ) );
	}
	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'slim_snippet',
				'post_status'  => 'draft',
				'post_title'   => $name,
				'post_excerpt' => $desc,
				'post_content' => $code,
				// The edit screen's range. Blank or not a number: the default.
				'menu_order'   => is_numeric( $snippet['priority'] ?? null ) ? (int) min( 2147483647, max( 0, (float) $snippet['priority'] ) ) : 10,
				'meta_input'   => array( '_slim_snippets_scope' => $scope ),
			)
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		return array( 'error', '"' . $name . '": ' . $id->get_error_message(), 0 );
	}

	$tags = isset( $snippet['tags'] ) ? $snippet['tags'] : array();
	$tags = is_array( $tags ) ? $tags : explode( ',', (string) $tags );
	wp_set_post_terms( $id, array_filter( array_map( 'sanitize_text_field', $tags ) ), 'slim_snippet_tag' );

	if ( ! empty( $snippet['trashed'] ) ) {
		wp_trash_post( $id );
		return array( 'trash', '', $id );
	}
	return array( 'imported', '', $id );
}

/**
 * Copy a snippet as an inactive snippet named "<name> (Copy)", the suffix
 * WordPress uses when it duplicates a post. Same code, description, scope,
 * priority, and tags. The name is copied as stored, not sanitized like an
 * imported one, so text like "<head>" stays.
 *
 * @param int $id Snippet ID.
 * @return int|WP_Error The copy's ID.
 */
function slim_snippets_duplicate( $id ) {
	$post = $id ? get_post( $id ) : null;
	if ( ! $post || 'slim_snippet' !== $post->post_type || 'trash' === $post->post_status ) {
		return new WP_Error( 'slim_snippets_not_found', __( 'Snippet not found.', 'slim-snippets' ) );
	}
	$copy = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'slim_snippet',
				'post_status'  => 'draft',
				/* translators: %s: snippet name */
				'post_title'   => sprintf( __( '%s (Copy)', 'slim-snippets' ), slim_snippets_name( $id ) ),
				'post_excerpt' => $post->post_excerpt,
				'post_content' => $post->post_content,
				'menu_order'   => $post->menu_order,
				'meta_input'   => array( '_slim_snippets_scope' => slim_snippets_scope( $id ) ),
			)
		),
		true
	);
	if ( ! is_wp_error( $copy ) ) {
		wp_set_post_terms( $copy, wp_get_post_terms( $id, 'slim_snippet_tag', array( 'fields' => 'ids' ) ), 'slim_snippet_tag' );
	}
	return $copy;
}

/**
 * Import the snippets of decoded export files and set their status.
 *
 * @param array  $files    Uploaded files, each array( file name, decoded JSON ).
 * @param string $status   'inactive' (every snippet inactive), 'keep' (the
 *                         status in the file, including the Trash) or 'active'
 *                         (activate every snippet).
 * @param bool   $activate False imports every snippet inactive whatever the
 *                         status (while Code Snippets is active and running
 *                         the originals); the Trash is still kept.
 * @return array{0: array<string, int>, 1: string[]} Counts and notes.
 */
function slim_snippets_import_files( $files, $status, $activate = true ) {
	$counts = array_fill_keys( array( 'active', 'inactive', 'failed', 'trash', 'skipped' ), 0 );
	$notes  = array();
	$queue  = array();
	// Importing a file again would add a second copy of each snippet, and an
	// active copy that only adds hooks would run twice.
	list( $key_of, $have ) = slim_snippets_copies();
	foreach ( $files as list( $file, $data ) ) {
		if ( false === $data ) {
			++$counts['skipped'];
			/* translators: %s: file name */
			$notes[] = sprintf( __( '"%s" could not be uploaded.', 'slim-snippets' ), $file );
			continue;
		}
		if ( ! isset( $data['snippets'] ) || ! is_array( $data['snippets'] ) ) {
			++$counts['skipped'];
			/* translators: %s: file name */
			$notes[] = sprintf( __( '"%s" is not a snippets export.', 'slim-snippets' ), $file );
			continue;
		}
		$from_cs = isset( $data['generator'] ) && 0 === strpos( (string) $data['generator'], 'Code Snippets' );
		foreach ( $data['snippets'] as $snippet ) {
			if ( ! is_array( $snippet ) ) {
				++$counts['skipped'];
				/* translators: %s: file name */
				$notes[] = sprintf( __( '"%s" has a snippet that is not valid.', 'slim-snippets' ), $file );
				continue;
			}
			$name = slim_snippets_clean_name( $snippet['name'] ?? '' );
			$code = $snippet['code'] ?? '';
			$key  = is_string( $code ) ? $key_of( $name, $code ) : '';
			if ( isset( $have[ $key ] ) ) {
				++$counts['skipped'];
				/* translators: %s: snippet name */
				$notes[] = sprintf( __( '"%s": already in Slim Snippets', 'slim-snippets' ), $name );
				continue;
			}
			list( $state, $note, $id ) = slim_snippets_import_snippet( $snippet, $from_cs, 'keep' === $status );
			if ( $id && $key ) {
				$have[ $key ] = $id;
			}
			if ( 'imported' !== $state ) {
				++$counts[ 'trash' === $state ? 'trash' : 'skipped' ];
				$notes[] = $note;
				continue;
			}
			// An import never runs a run-once snippet, or a snippet without its condition.
			$cond   = slim_snippets_has_condition( $snippet );
			$wanted = $activate && ! $cond && ( 'active' === $status || ( 'keep' === $status && ! empty( $snippet['active'] ) ) );
			if ( $cond ) {
				/* translators: %s: snippet name */
				$notes[] = sprintf( __( '"%s": inactive, because it used a Code Snippets condition', 'slim-snippets' ), slim_snippets_name( $id ) );
			}
			if ( $wanted && 'single-use' !== slim_snippets_scope( $id ) ) {
				$queue[] = $id;
			} else {
				++$counts['inactive'];
			}
		}
	}

	// Activate only once everything is imported, so a failure cannot cut the import short.
	foreach ( $queue as $id ) {
		list( $state, $text ) = slim_snippets_activate( $id );
		if ( 'ok' === $state ) {
			++$counts['active'];
		} else {
			++$counts['failed']; // Imported, but left inactive.
			/* translators: 1: snippet name, 2: error message */
			$notes[] = sprintf( __( '"%1$s" left inactive: %2$s', 'slim-snippets' ), slim_snippets_name( $id ), $text );
		}
	}
	return array( $counts, array_filter( $notes ) );
}

add_action(
	'admin_menu',
	function () {
		add_submenu_page(
			'edit.php?post_type=slim_snippet',
			__( 'Import / Export Snippets', 'slim-snippets' ),
			__( 'Import / Export', 'slim-snippets' ),
			slim_snippets_cap(),
			'slim-snippets-import',
			'slim_snippets_import_page',
			2 // After All Snippets and Add Snippet, before Tags.
		);
		add_submenu_page(
			'edit.php?post_type=slim_snippet',
			__( 'Snippets Settings', 'slim-snippets' ),
			__( 'Settings', 'slim-snippets' ),
			slim_snippets_cap(),
			'slim-snippets-settings',
			'slim_snippets_settings_page'
		);
	}
);

add_action(
	'admin_init',
	function () {
		register_setting(
			'slim-snippets',
			'slim_snippets_delete_data',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);
	}
);
// options.php checks manage_options unless told otherwise.
add_filter( 'option_page_capability_slim-snippets', 'slim_snippets_cap' );

/**
 * Settings page. uninstall.php reads the setting.
 */
function slim_snippets_settings_page() {
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Snippets Settings', 'slim-snippets' ); ?></h1>
		<?php settings_errors(); // Core shows "Settings saved." only on the Settings menu's own screens. ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'slim-snippets' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Clean up', 'slim-snippets' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Clean up', 'slim-snippets' ); ?></span></legend>
							<label><input type="checkbox" name="slim_snippets_delete_data" value="1"<?php checked( (bool) get_option( 'slim_snippets_delete_data' ) ); ?> aria-describedby="slim-snippets-delete-data-desc<?php echo is_multisite() ? ' slim-snippets-delete-data-site' : ''; ?>"> <?php esc_html_e( 'Delete all snippets and tags when the plugin is deleted', 'slim-snippets' ); ?></label>
							<p class="description" id="slim-snippets-delete-data-desc">
								<?php
								echo wp_kses_post(
									sprintf(
										/* translators: %s: link to the Export section of the Import / Export page */
										__( 'Every snippet, including those in the Trash, is deleted with its revisions and tags. This cannot be undone. To keep a copy, %s first.', 'slim-snippets' ),
										'<a href="' . esc_url( admin_url( 'edit.php?post_type=slim_snippet&page=slim-snippets-import#export' ) ) . '">' . esc_html__( 'export your snippets', 'slim-snippets' ) . '</a>'
									)
								);
								?>
							</p>
							<?php if ( is_multisite() ) : ?>
								<p class="description" id="slim-snippets-delete-data-site"><?php esc_html_e( 'This applies to this site only.', 'slim-snippets' ); ?></p>
							<?php endif; ?>
						</fieldset>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/**
 * Import / Export page.
 */
function slim_snippets_import_page() {
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Import / Export Snippets', 'slim-snippets' ); ?></h1>

		<?php
		// Migrating deactivates a plugin, so only users who may do that see it.
		if ( defined( 'CODE_SNIPPETS_FILE' ) && current_user_can( 'activate_plugins' ) ) {
			slim_snippets_cs_section();
		}
		?>

		<h2><?php esc_html_e( 'Import', 'slim-snippets' ); ?></h2>
		<p><?php esc_html_e( 'Upload one or more JSON files exported from Slim Snippets or Code Snippets. Drop them on the box below or choose them.', 'slim-snippets' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="slim_snippets_import">
			<?php wp_nonce_field( 'slim_snippets_import' ); ?>
			<style>
				/* The whole input is the drop zone; the browse button looks like a WP .button. */
				#slim-snippets-files{box-sizing:border-box;width:100%;max-width:600px;padding:48px 24px;border:2px dashed #c3c4c7;border-radius:4px;background:#fff;cursor:pointer}
				#slim-snippets-files:hover,#slim-snippets-files:focus{border-color:#2271b1}
				/* A transparent outline still shows in High Contrast mode, where border colors are replaced. */
				#slim-snippets-files:focus{box-shadow:0 0 0 1px #2271b1;outline:2px solid transparent}
				#slim-snippets-files::file-selector-button{margin-right:10px;padding:0 10px;min-height:30px;font-size:13px;line-height:2.15384615;color:#2271b1;background:#f6f7f7;border:1px solid #2271b1;border-radius:3px;cursor:pointer}
				#slim-snippets-files::file-selector-button:hover{color:#0a4b78;background:#f0f0f1;border-color:#0a4b78}
			</style>
			<p><label for="slim-snippets-files"><strong><?php esc_html_e( 'JSON files to import', 'slim-snippets' ); ?></strong></label><br><input type="file" id="slim-snippets-files" name="slim_snippets_files[]" accept=".json,application/json" multiple required></p>
			<fieldset>
				<legend><strong><?php esc_html_e( 'Status after import', 'slim-snippets' ); ?></strong></legend>
				<?php
				// While Code Snippets is active it runs the originals, so the import
				// handler activates nothing. Offer only the choice that will happen.
				$cs_active = defined( 'CODE_SNIPPETS_FILE' );
				if ( $cs_active ) :
					?>
					<div class="notice notice-warning inline" id="slim-snippets-status-warning"><p>
						<?php
						// A network-activated plugin can only be deactivated in the Network
						// Admin, and migrating does not deactivate it.
						if ( is_plugin_active_for_network( plugin_basename( CODE_SNIPPETS_FILE ) ) ) {
							$warning = sprintf(
								/* translators: %s: link to the Network Admin Plugins screen */
								__( 'The Code Snippets plugin is network-activated, so snippets can only be imported inactive. To keep their status or activate them, deactivate Code Snippets on the %s first.', 'slim-snippets' ),
								'<a href="' . esc_url( network_admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Network Admin Plugins screen', 'slim-snippets' ) . '</a>'
							);
						} else {
							$warning = sprintf(
								/* translators: 1: link to the Plugins screen, 2: link to the Migrate from Code Snippets section */
								__( 'The Code Snippets plugin is active, so snippets can only be imported inactive. To keep their status or activate them, deactivate Code Snippets on the %1$s first, or use %2$s at the top of this page.', 'slim-snippets' ),
								'<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Plugins screen', 'slim-snippets' ) . '</a>',
								'<a href="#migrate">' . esc_html__( 'Migrate from Code Snippets', 'slim-snippets' ) . '</a>'
							);
						}
						echo wp_kses_post( $warning );
						?>
					</p></div>
				<?php endif; ?>
				<p><label><?php // The other choices are disabled and skipped by the arrow keys, so the only one a keyboard user reaches says why. ?><input type="radio" name="slim_snippets_status" value="inactive" checked<?php echo $cs_active ? ' aria-describedby="slim-snippets-status-warning"' : ''; ?>> <?php esc_html_e( 'Inactive: import every snippet inactive, so nothing runs until you activate it', 'slim-snippets' ); ?></label></p>
				<p><label<?php echo $cs_active ? ' style="color:#8c8f94"' : ''; ?>><input type="radio" name="slim_snippets_status" value="keep"<?php disabled( $cs_active ); ?>> <?php esc_html_e( 'Keep the status from the file: activate the active snippets, keep the inactive ones inactive, and put trashed snippets in the Trash', 'slim-snippets' ); ?></label></p>
				<p><label<?php echo $cs_active ? ' style="color:#8c8f94"' : ''; ?>><input type="radio" name="slim_snippets_status" value="active"<?php disabled( $cs_active ); ?>> <?php esc_html_e( 'Active: activate every snippet', 'slim-snippets' ); ?></label></p>
			</fieldset>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'Activating runs the usual checks. A snippet with an error, or one that declares a function or class that already exists, stays inactive and is listed in the notice.', 'slim-snippets' ); ?></li>
				<li><?php esc_html_e( 'Run-once snippets are always imported inactive, so an import never runs them.', 'slim-snippets' ); ?></li>
				<li><?php esc_html_e( 'Trashed snippets are not imported unless you keep the status from the file.', 'slim-snippets' ); ?></li>
				<li><?php esc_html_e( 'A snippet with the same name and code as an active or inactive snippet in Slim Snippets is skipped.', 'slim-snippets' ); ?></li>
				<li><strong><?php esc_html_e( 'Get ready-made snippets.', 'slim-snippets' ); ?></strong>
					<?php
					printf(
						/* translators: %s: link to the Slim Snippets Library */
						esc_html__( 'Read a snippet\'s code in the %s, then download its JSON file and upload it here.', 'slim-snippets' ),
						'<a href="https://github.com/chrishajer/slim-snippets-library">' . esc_html__( 'Slim Snippets Library', 'slim-snippets' ) . '</a>'
					);
					?>
				</li>
				<li><strong><?php esc_html_e( 'Migrating from Code Snippets?', 'slim-snippets' ); ?></strong> <?php esc_html_e( 'If the Code Snippets plugin is active on this site, use Migrate from Code Snippets at the top of this page.', 'slim-snippets' ); ?></li>
			</ul>
			<?php submit_button( __( 'Import', 'slim-snippets' ) ); ?>
		</form>

		<h2 id="export"><?php esc_html_e( 'Export', 'slim-snippets' ); ?></h2>
		<ul class="ul-disc">
			<li><?php esc_html_e( 'To export one snippet, click Export saved version in the Snippet box on its edit screen. Or go to the All Snippets screen, hover over the snippet or tab to it, and click Export under its name.', 'slim-snippets' ); ?></li>
			<li><?php esc_html_e( 'To export several snippets, select them on the All Snippets screen, choose Export from the Bulk actions menu, and click Apply.', 'slim-snippets' ); ?></li>
			<li><?php esc_html_e( 'To export every snippet that is not in the Trash, click Export All Snippets below.', 'slim-snippets' ); ?></li>
		</ul>
		<p><a class="button" href="<?php echo esc_url( slim_snippets_action_url( 'export', 'all' ) ); ?>"><?php esc_html_e( 'Export All Snippets', 'slim-snippets' ); ?></a></p>
	</div>
	<?php
}

add_action(
	'admin_post_slim_snippets_import',
	function () {
		check_admin_referer( 'slim_snippets_import' );
		if ( ! current_user_can( slim_snippets_cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage snippets.', 'slim-snippets' ), 403 );
		}

		$status = isset( $_POST['slim_snippets_status'] ) ? sanitize_key( wp_unslash( $_POST['slim_snippets_status'] ) ) : '';
		$status = in_array( $status, array( 'keep', 'active' ), true ) ? $status : 'inactive';
		$files  = array();
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- tmp_name is checked with is_uploaded_file(); the name is only shown, escaped, in the notice.
		$names = isset( $_FILES['slim_snippets_files']['name'] ) ? (array) $_FILES['slim_snippets_files']['name'] : array();
		foreach ( isset( $_FILES['slim_snippets_files']['tmp_name'] ) ? (array) $_FILES['slim_snippets_files']['tmp_name'] : array() as $i => $tmp ) {
			// phpcs:enable
			$name = isset( $names[ $i ] ) ? sanitize_text_field( $names[ $i ] ) : '';
			if ( '' === $name && '' === $tmp ) {
				continue; // No file chosen.
			}
			// A file over PHP's upload_max_filesize arrives with an error and no tmp file.
			$files[] = array( $name, is_uploaded_file( $tmp ) ? json_decode( (string) file_get_contents( $tmp ), true ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local uploaded file.
		}

		// While Code Snippets is active it still runs the originals: an active copy
		// would run twice, or take the site down if it declares a function or class.
		$cs_active              = defined( 'CODE_SNIPPETS_FILE' );
		list( $counts, $notes ) = slim_snippets_import_files( $files, $status, ! $cs_active );
		$total                  = $counts['active'] + $counts['inactive'] + $counts['failed'] + $counts['trash'];
		$items                  = array(
			/* translators: %d: number of snippets */
			sprintf( _n( '%d active', '%d active', $counts['active'], 'slim-snippets' ), $counts['active'] ),
			/* translators: %d: number of snippets */
			sprintf( _n( '%d inactive', '%d inactive', $counts['inactive'], 'slim-snippets' ), $counts['inactive'] ),
		);
		if ( $counts['failed'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d left inactive because of an error, listed below', '%d left inactive because of an error, listed below', $counts['failed'], 'slim-snippets' ), $counts['failed'] );
		}
		if ( $counts['trash'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d in the Trash', '%d in the Trash', $counts['trash'], 'slim-snippets' ), $counts['trash'] );
		}
		if ( $counts['skipped'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d skipped, listed below', '%d skipped, listed below', $counts['skipped'], 'slim-snippets' ), $counts['skipped'] );
		}
		if ( $cs_active && 'inactive' !== $status ) {
			$items[] = __( 'None were activated, because the Code Snippets plugin is active. Deactivate it, then activate the snippets you want.', 'slim-snippets' );
		}
		slim_snippets_notice(
			$notes || ( $cs_active && 'inactive' !== $status ) ? 'warning' : 'success',
			/* translators: %d: number of snippets */
			sprintf( _n( 'Imported %d snippet:', 'Imported %d snippets:', $total, 'slim-snippets' ), $total ),
			$notes,
			$items
		);
		wp_safe_redirect( admin_url( 'edit.php?post_type=slim_snippet' ) );
		exit;
	}
);

/*
 * Migrate from Code Snippets on the same site.
 */

/**
 * What migrating from the active Code Snippets would do with each of its
 * snippets. Reads Code Snippets' own table and changes nothing.
 *
 * @param array[]|null $rows Rows of Code Snippets' table; null reads the table.
 * @return array[] One row per Code Snippets snippet: 'snippet' (export-style
 *                 array), 'status' in Code Snippets ('active', 'inactive' or
 *                 'trash'), 'result' ('active', 'inactive' or 'skip'), 'note'
 *                 (why it is skipped, or ''), 'existing' (ID of the inactive
 *                 Slim Snippets copy to activate instead of copying again, or 0),
 *                 'id' (the snippet's ID in Code Snippets), 'review' (true
 *                 when the snippet is not migrated because it is trashed or
 *                 its scope is not supported, so its code would be lost from
 *                 view once Code Snippets is deactivated), 'free_asset'
 *                 (true when it is an active CSS or JavaScript snippet that the
 *                 free Code Snippets plugin never ran, so it is copied inactive)
 *                 and 'conditional' (true when it uses a Code Snippets
 *                 condition, so it is copied inactive).
 *
 * @param bool|null    $pro  Whether Code Snippets Pro is the plugin migrated from;
 *                           null reads CODE_SNIPPETS_PRO.
 */
function slim_snippets_cs_plan( $rows = null, $pro = null ) {
	global $wpdb;
	if ( null === $rows ) {
		$table = $wpdb->prefix . 'snippets';
		if ( ! defined( 'CODE_SNIPPETS_FILE' ) || ! slim_snippets_table_exists( $table ) ) {
			return array();
		}
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}snippets ORDER BY priority, id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code Snippets' own table, no input.
	}

	// Snippets already copied (same name and code) are not copied again. Values
	// are a Slim Snippets post, or the index of an earlier row of this plan.
	list( $key_of, $have ) = slim_snippets_copies();
	// A network-active Code Snippets is not deactivated here, so nothing may be activated.
	$can_activate = ! defined( 'CODE_SNIPPETS_FILE' ) || ! is_plugin_active_for_network( plugin_basename( CODE_SNIPPETS_FILE ) );
	// CSS and JavaScript snippets are Pro features: the free plugin keeps them,
	// but never runs them. Copying them active would start code that never ran.
	$pro = null === $pro ? defined( 'CODE_SNIPPETS_PRO' ) && CODE_SNIPPETS_PRO : $pro;

	$plan = array();
	foreach ( (array) $rows as $row ) {
		$name     = slim_snippets_clean_name( $row['name'] );
		$status   = (int) $row['active'] < 0 ? 'trash' : ( (int) $row['active'] ? 'active' : 'inactive' );
		// HTML snippets are not Pro-only: the free plugin runs them too.
		$free_css = ! $pro && 'active' === $status && isset( SLIM_SNIPPETS_OUTPUT_HOOKS[ $row['scope'] ] ) && ! slim_snippets_is_html( $row['scope'] );
		$cond     = slim_snippets_has_condition( $row );
		$active   = $can_activate && 'active' === $status && 'single-use' !== $row['scope'] && ! $free_css && ! $cond;
		$key      = $key_of( $name, $row['code'] );
		$dup      = isset( $have[ $key ] ) ? $have[ $key ] : null;
		$note     = '';
		$existing = 0;
		$review   = false;
		if ( 'trash' === $status ) {
			$note   = __( 'in the Code Snippets Trash', 'slim-snippets' );
			$review = true;
		} elseif ( ! array_key_exists( $row['scope'], slim_snippets_scopes() ) ) {
			/* translators: %s: Code Snippets scope name */
			$note   = sprintf( __( 'scope "%s" is not supported', 'slim-snippets' ), $row['scope'] );
			$review = true;
		} elseif ( is_int( $dup ) ) {
			$twin = __( 'duplicate of another Code Snippets snippet with the same name and code', 'slim-snippets' );
			if ( $active && 'active' !== $plan[ $dup ]['result'] ) {
				// Copy the active one, so it is the one listed in the Active
				// table with a checkbox, and skip the earlier inactive one.
				$plan[ $dup ]['result']     = 'skip';
				$plan[ $dup ]['note']       = $twin;
				$plan[ $dup ]['free_asset'] = false;
			} else {
				$note = $twin;
			}
		} elseif ( $dup && $active && 'draft' === $dup->post_status ) {
			$existing = $dup->ID; // Inactive copy, from an earlier import: activate it, or this snippet runs nowhere.
		} elseif ( $dup ) {
			$note = __( 'already in Slim Snippets', 'slim-snippets' );
		}
		if ( ! $note ) {
			$have[ $key ] = count( $plan );
		}
		$plan[] = array(
			'snippet'     => array(
				'name'         => $name,
				'desc'         => $row['description'],
				'code'         => $row['code'],
				'tags'         => $row['tags'],
				'scope'        => $row['scope'],
				'priority'     => $row['priority'],
				'condition_id' => $cond ? (int) $row['condition_id'] : 0,
			),
			'status'      => $status,
			'result'      => $note ? 'skip' : ( $active ? 'active' : 'inactive' ),
			'note'        => $note,
			'existing'    => $existing,
			'id'          => isset( $row['id'] ) ? (int) $row['id'] : 0,
			'review'      => $review,
			'free_asset'  => $free_css && ! $note,
			'conditional' => $cond && ! $note,
		);
	}
	return $plan;
}

/**
 * The edit screen of a snippet in Code Snippets, which must be active.
 *
 * @param int $id Snippet ID in Code Snippets.
 * @return string URL.
 */
function slim_snippets_cs_edit_url( $id ) {
	$edit = function_exists( 'Code_Snippets\code_snippets' ) ? \Code_Snippets\code_snippets()->get_menu_url( 'edit' ) : admin_url( 'admin.php?page=edit-snippet' );
	return add_query_arg( 'id', (int) $id, $edit );
}

/**
 * Where something outside Code Snippets shows or calls a Code Snippets
 * snippet: its shortcodes, blocks, Elementor widgets or PHP functions. Once
 * Code Snippets is deactivated, a shortcode shows as plain text, a block or
 * widget shows nothing, and a call to one of its functions fails.
 *
 * Searched: the content and custom fields of every post type (page builders
 * keep their layouts in custom fields), Slim Snippets snippets included;
 * widgets; and the code of the given Code Snippets snippets. Theme and plugin
 * files are not searched.
 *
 * @param array[] $plan Rows of slim_snippets_cs_plan(), whose code is searched too.
 * @return array[] Each array( label, edit URL or '' when there is no screen
 *                 to link to, what it uses and where, for example
 *                 "2 blocks; 1 shortcode in custom field _elementor_data",
 *                 whether it is live ). What is live on the site comes first:
 *                 published posts, active snippets and widgets in an area the
 *                 theme shows. Drafts, private and scheduled posts, inactive
 *                 snippets and hidden widgets follow. Each part is by label.
 */
function slim_snippets_cs_embeds( $plan = array() ) {
	global $wpdb, $wp_registered_sidebars;
	$kinds   = array(
		'[code_snippet'                => 'shortcode',
		'<!-- wp:code-snippets/'       => 'block',
		'"widgetType":"code-snippets-' => 'widget',
		'code_snippets('               => 'function',
		'Code_Snippets\\'              => 'function',
	);
	$needles = array_keys( $kinds );
	// What a text uses, counted, for example "1 shortcode, 2 blocks"; '' for nothing.
	$what    = function ( $text ) use ( $kinds ) {
		$text   = strtolower( (string) $text );
		$counts = array();
		foreach ( $kinds as $needle => $kind ) {
			$counts[ $kind ] = ( isset( $counts[ $kind ] ) ? $counts[ $kind ] : 0 ) + substr_count( $text, strtolower( $needle ) );
		}
		$words = array(
			/* translators: %d: number of shortcodes */
			'shortcode' => _n( '%d shortcode', '%d shortcodes', $counts['shortcode'], 'slim-snippets' ),
			/* translators: %d: number of blocks */
			'block'     => _n( '%d block', '%d blocks', $counts['block'], 'slim-snippets' ),
			/* translators: %d: number of Elementor widgets */
			'widget'    => _n( '%d Elementor widget', '%d Elementor widgets', $counts['widget'], 'slim-snippets' ),
			/* translators: %d: number of calls to Code Snippets functions */
			'function'  => _n( '%d function call', '%d function calls', $counts['function'], 'slim-snippets' ),
		);
		$parts = array();
		foreach ( array_filter( $counts ) as $kind => $count ) {
			$parts[] = sprintf( $words[ $kind ], $count );
		}
		return implode( ', ', $parts );
	};
	$likes   = array_map( fn( $needle ) => '%' . $wpdb->esc_like( $needle ) . '%', $needles );
	$match   = fn( $column ) => '(' . implode( ' OR ', array_fill( 0, count( $likes ), "$column LIKE %s" ) ) . ')';
	$content = $match( 'post_content' );
	$meta    = $match( 'meta_value' );
	// Revisions are not live content. Drafts are: they may be published later.
	// ponytail: full scan of posts and postmeta; it runs only on the Import /
	// Export page while Code Snippets is active, and once after migrating.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The interpolated parts are table names and "column LIKE %s" placeholders.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			WHERE post_type NOT IN ( 'revision', 'snippet_revision' )
			AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
			AND ( $content OR ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE $meta ) )
			ORDER BY post_type, post_title",
			array_merge( $likes, $likes )
		)
	);
	// phpcs:enable

	$found = array();
	foreach ( $ids as $id ) {
		$title = wp_strip_all_tags( get_the_title( $id ) );
		$about = array();
		if ( 'slim_snippet' === get_post_type( $id ) ) {
			$about[] = __( 'Slim Snippets snippet', 'slim-snippets' );
			if ( 'publish' !== get_post_status( $id ) ) {
				$about[] = __( 'Inactive', 'slim-snippets' );
			}
		} else {
			$type   = get_post_type_object( get_post_type( $id ) );
			$status = 'publish' === get_post_status( $id ) ? null : get_post_status_object( get_post_status( $id ) );
			if ( $type ) {
				$about[] = $type->labels->singular_name; // For example "Page".
			}
			if ( $status ) {
				$about[] = $status->label; // For example "Draft" or "Scheduled".
			}
		}
		// The content shows in the editor; custom fields (page builder layouts) do not, so they are named.
		$uses = array( $what( get_post_field( 'post_content', $id ) ) );
		foreach ( get_post_meta( $id ) as $key => $values ) {
			$in_field = $what( implode( ' ', $values ) );
			if ( '' !== $in_field ) {
				/* translators: 1: for example "1 shortcode", 2: custom field name, for example "_elementor_data" */
				$uses[] = sprintf( __( '%1$s in custom field %2$s', 'slim-snippets' ), $in_field, $key );
			}
		}
		$found[] = array(
			( '' === $title ? __( '(no title)', 'slim-snippets' ) : $title ) . ( $about ? ' (' . implode( ', ', $about ) . ')' : '' ),
			(string) get_edit_post_link( $id, 'raw' ), // '' for a post type without an edit screen.
			implode( '; ', array_filter( $uses ) ),
			'publish' === get_post_status( $id ),
		);
	}

	// Each widget by its title, type and widget area, for example
	// "Opening hours (Text widget in Footer)". Widget IDs are "<type>-<number>".
	// A widget shows on the site only in an area the active theme registers.
	$areas = (array) get_option( 'sidebars_widgets', array() );
	$link  = current_theme_supports( 'widgets' ) ? admin_url( 'widgets.php' ) : '';
	$types = array(
		'block'       => __( 'Block widget', 'slim-snippets' ),
		'text'        => __( 'Text widget', 'slim-snippets' ),
		'custom_html' => __( 'Custom HTML widget', 'slim-snippets' ),
	);
	foreach ( $types as $base => $type ) {
		foreach ( (array) get_option( 'widget_' . $base, array() ) as $number => $widget ) {
			$uses = is_int( $number ) ? $what( maybe_serialize( $widget ) ) : '';
			if ( '' === $uses ) {
				continue;
			}
			$about = array( $type );
			$shown = false;
			foreach ( $areas as $area => $members ) {
				if ( in_array( $base . '-' . $number, (array) $members, true ) ) {
					$shown = 'wp_inactive_widgets' !== $area && isset( $wp_registered_sidebars[ $area ] );
					$name  = 'wp_inactive_widgets' === $area ? __( 'Inactive widgets', 'slim-snippets' ) : ( isset( $wp_registered_sidebars[ $area ]['name'] ) ? $wp_registered_sidebars[ $area ]['name'] : $area );
					/* translators: 1: for example "Text widget", 2: widget area, for example "Footer" */
					$about = array( sprintf( __( '%1$s in %2$s', 'slim-snippets' ), $type, $name ) );
				}
			}
			// "Opening hours (Text widget in Footer)", or without a title "Text widget in Footer".
			$title   = isset( $widget['title'] ) ? trim( wp_strip_all_tags( (string) $widget['title'] ) ) : '';
			$head    = '' === $title ? array_shift( $about ) : $title;
			$found[] = array( $head . ( $about ? ' (' . implode( ', ', $about ) . ')' : '' ), $link, $uses, $shown );
		}
	}

	foreach ( $plan as $item ) {
		$uses = 'trash' === $item['status'] ? '' : $what( $item['snippet']['code'] );
		if ( '' !== $uses ) {
			$about   = 'active' === $item['status'] ? __( 'Code Snippets snippet', 'slim-snippets' ) : __( 'Code Snippets snippet, Inactive', 'slim-snippets' );
			$found[] = array(
				$item['snippet']['name'] . ' (' . $about . ')',
				empty( $item['id'] ) ? '' : slim_snippets_cs_edit_url( $item['id'] ),
				$uses,
				'active' === $item['status'],
			);
		}
	}
	usort( $found, fn( $a, $b ) => $a[3] === $b[3] ? strnatcasecmp( $a[0], $b[0] ) : ( $a[3] ? -1 : 1 ) );
	return $found;
}

/**
 * The results of slim_snippets_cs_embeds() as list lines for
 * slim_snippets_print_lists(): the name linked, then what it uses.
 *
 * @param array[] $embeds Results of slim_snippets_cs_embeds().
 * @return array[] array( lines on the site now, lines not on the site now ).
 */
function slim_snippets_cs_embed_lines( $embeds ) {
	$lines = array( array(), array() );
	foreach ( $embeds as list( $label, $link, $uses, $live ) ) {
		$lines[ $live ? 0 : 1 ][] = array( $label, $link, $uses ? ': ' . $uses : '' );
	}
	return $lines;
}

/**
 * Why each Code Snippets copy cannot be activated, without running it. The
 * copies skip the test run and function_exists(): Code Snippets already ran
 * the same code in this request, so those would always fail. What is checked
 * is that the code parses and declares nothing that an active Slim Snippets
 * snippet, or an earlier copy in the list, already declares, and that CSS or
 * JavaScript does not start with an HTML tag.
 *
 * @param int[] $ids Snippet IDs, in activation order.
 * @return array<int, string> ID => error, '' when it can be activated.
 */
function slim_snippets_cs_check( $ids ) {
	$taken = array();
	foreach ( (array) get_option( 'slim_snippets_active', array() ) as list( , $scope, $code ) ) {
		if ( slim_snippets_is_php( $scope ) ) {
			$taken += slim_snippets_declarations( $code );
		}
	}
	$errors = array();
	foreach ( $ids as $id ) {
		$scope = slim_snippets_scope( $id );
		$code  = get_post_field( 'post_content', $id );
		$error = slim_snippets_tag_error( $scope, $code );
		if ( slim_snippets_is_php( $scope ) ) {
			$error = slim_snippets_lint( $code );
			$found = $error ? array() : slim_snippets_declarations( $code );
			$clash = array_intersect_key( $found, $taken );
			if ( $clash ) {
				$error = slim_snippets_redeclare_error( reset( $clash ) );
			} else {
				$taken += $found;
			}
		}
		$errors[ $id ] = $error;
	}
	return $errors;
}

/**
 * Migrate section of the Import / Export page, shown while Code Snippets is active.
 * Snippets are listed in three tables by their status in Code Snippets. Every
 * snippet that can be migrated has a checkbox, checked by default; WordPress's
 * common.js gives each table's header checkbox its check-all behavior.
 */
function slim_snippets_cs_section() {
	$plan    = slim_snippets_cs_plan();
	$todo    = count( array_filter( $plan, fn( $item ) => 'skip' !== $item['result'] ) );
	$scopes  = slim_snippets_scopes();
	$labels  = array(
		'active'   => __( 'Active', 'slim-snippets' ),
		'inactive' => __( 'Inactive', 'slim-snippets' ),
		'trash'    => __( 'Trash', 'slim-snippets' ),
	);
	$network = is_plugin_active_for_network( plugin_basename( CODE_SNIPPETS_FILE ) );
	$review  = array_filter( array_column( $plan, 'review' ) );
	$assets  = array_filter( array_column( $plan, 'free_asset' ) );
	$conds   = array_filter( array_column( $plan, 'conditional' ) );
	?>
	<h2 id="migrate"><?php esc_html_e( 'Migrate from Code Snippets', 'slim-snippets' ); ?></h2>
	<ul class="ul-disc">
		<li><?php esc_html_e( 'The Code Snippets plugin is active on this site. Migrating copies the selected snippets into Slim Snippets and then deactivates Code Snippets, so the same snippets do not run in both plugins.', 'slim-snippets' ); ?></li>
		<?php if ( $todo ) : ?>
		<li>
			<?php
			esc_html_e( 'Every snippet that can be migrated is selected. A snippet you clear is not copied.', 'slim-snippets' );
			if ( ! $network ) {
				echo ' ' . esc_html__( 'If it is active, it stops running when Code Snippets is deactivated.', 'slim-snippets' );
			}
			?>
		</li>
		<?php endif; ?>
		<li>
			<?php
			esc_html_e( 'Snippets that are active in Code Snippets are active in Slim Snippets after migrating, except run-once snippets, which are copied inactive.', 'slim-snippets' );
			if ( $assets ) {
				echo ' ' . esc_html__( 'CSS and JavaScript snippets are copied inactive too, because the free Code Snippets plugin does not run them.', 'slim-snippets' );
			}
			if ( $conds ) {
				echo ' ' . esc_html__( 'Snippets that use a Code Snippets condition are copied inactive too, because Slim Snippets has no conditions. A note in their description says to add that condition to the snippet before activation.', 'slim-snippets' );
			}
			?>
		</li>
		<li><?php esc_html_e( 'The Code Snippets plugin and its snippets are not changed or deleted. To switch back, deactivate Slim Snippets first, then reactivate Code Snippets. With both plugins active, the same snippets run twice, and a snippet that declares a function or class causes a fatal error.', 'slim-snippets' ); ?></li>
		<?php if ( $review && ! $network ) : ?>
			<li><?php esc_html_e( 'Snippets with a "View snippet" link below are not migrated. Once the Code Snippets plugin is deactivated, the active ones stop running and none of them can be viewed there. Open each one before you migrate.', 'slim-snippets' ); ?></li>
		<?php endif; ?>
		<?php if ( $network ) : ?>
			<li><strong><?php esc_html_e( 'The Code Snippets plugin is network-activated, so it is not deactivated here and every snippet is copied inactive.', 'slim-snippets' ); ?></strong></li>
		<?php endif; ?>
	</ul>
	<?php
	// Network-activated, Code Snippets keeps running, so its shortcodes keep working.
	if ( ! $network ) :
		$embeds = slim_snippets_cs_embeds( $plan );
		/* translators: %s: example PHP code */
		$elsewhere = sprintf( __( 'Theme files, plugin files, and theme and plugin settings are not searched, so check them too for code such as %s.', 'slim-snippets' ), 'do_shortcode( \'[code_snippet id=…]\' ), code_snippets() or Code_Snippets\\get_snippet()' );
		// A warning even when nothing is found: theme and plugin files still need checking.
		?>
		<div class="notice notice-warning inline">
			<?php if ( $embeds ) : ?>
				<p><strong><?php esc_html_e( 'Replace these before you migrate', 'slim-snippets' ); ?></strong></p>
				<p><?php esc_html_e( 'They use a Code Snippets shortcode, block, Elementor widget, or function. Once the Code Snippets plugin is deactivated, a shortcode will show as plain text, a block or widget will show nothing, and a call to one of its functions will fail. Those not on the site now will break only once they are published, activated, or placed in a widget area the theme shows.', 'slim-snippets' ); ?></p>
				<?php
				list( $live, $later ) = slim_snippets_cs_embed_lines( $embeds );
				slim_snippets_print_lists(
					array(
						/* translators: %d: number of items */
						array( sprintf( __( 'On the site now (%d)', 'slim-snippets' ), count( $live ) ), $live ),
						/* translators: %d: number of items */
						array( sprintf( __( 'Not on the site now (%d)', 'slim-snippets' ), count( $later ) ), $later ),
					)
				);
				?>
				<p><?php echo esc_html( __( 'Searched: the content and custom fields of posts, pages, and other post types (page builders such as Elementor included), widgets, and snippet code.', 'slim-snippets' ) . ' ' . $elsewhere ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html( __( 'No Code Snippets shortcodes, blocks, Elementor widgets, or functions were found in the content and custom fields of posts, pages, and other post types (page builders such as Elementor included), in widgets, or in snippet code.', 'slim-snippets' ) . ' ' . $elsewhere ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ( ! $plan ) : ?>
		<p><?php esc_html_e( 'Code Snippets has no snippets on this site.', 'slim-snippets' ); ?></p>
		<?php
		return;
	endif;
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="slim_snippets_migrate">
		<?php
		wp_nonce_field( 'slim_snippets_migrate' );
		foreach ( $labels as $status => $heading ) :
			$items = array_filter( $plan, fn( $item ) => $status === $item['status'] );
			if ( ! $items ) {
				continue;
			}
			// Only tables with a snippet that can be migrated get checkboxes.
			$pick = 'trash' !== $status && array_filter( $items, fn( $item ) => 'skip' !== $item['result'] );
			?>
			<h3>
				<?php
				/* translators: 1: Active, Inactive or Trash, 2: number of snippets */
				echo esc_html( sprintf( __( '%1$s (%2$d)', 'slim-snippets' ), $heading, count( $items ) ) );
				?>
			</h3>
			<table class="wp-list-table widefat striped" style="max-width:1000px">
				<thead>
					<tr>
						<?php if ( $pick ) : ?>
							<td class="manage-column column-cb check-column">
								<input type="checkbox" id="slim-snippets-cs-all-<?php echo esc_attr( $status ); ?>" checked>
								<label for="slim-snippets-cs-all-<?php echo esc_attr( $status ); ?>"><span class="screen-reader-text">
									<?php
									echo esc_html( 'active' === $status ? __( 'Select all active snippets', 'slim-snippets' ) : __( 'Select all inactive snippets', 'slim-snippets' ) );
									?>
								</span></label>
							</td>
						<?php endif; ?>
						<th scope="col"><?php esc_html_e( 'Snippet', 'slim-snippets' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Scope', 'slim-snippets' ); ?></th>
						<th scope="col"><?php esc_html_e( 'After migrating', 'slim-snippets' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $items as $item ) :
						$name = '' === $item['snippet']['name'] ? __( '(no title)', 'slim-snippets' ) : $item['snippet']['name'];
						?>
						<tr>
							<?php if ( $pick ) : ?>
								<th scope="row" class="check-column">
									<?php if ( 'skip' !== $item['result'] ) : ?>
										<input type="checkbox" name="slim_snippets_cs[]" value="<?php echo (int) $item['id']; ?>" id="slim-snippets-cs-<?php echo (int) $item['id']; ?>" checked>
										<label for="slim-snippets-cs-<?php echo (int) $item['id']; ?>"><span class="screen-reader-text">
											<?php
											/* translators: %s: snippet name */
											echo esc_html( sprintf( __( 'Migrate "%s"', 'slim-snippets' ), $name ) );
											?>
										</span></label>
									<?php endif; ?>
								</th>
							<?php endif; ?>
							<td><?php echo esc_html( $name ); ?></td>
							<td><?php echo esc_html( isset( $scopes[ $item['snippet']['scope'] ] ) ? $scopes[ $item['snippet']['scope'] ] : $item['snippet']['scope'] ); ?></td>
							<td>
								<?php
								if ( 'skip' === $item['result'] ) {
									/* translators: %s: reason, for example "already in Slim Snippets" */
									echo esc_html( sprintf( __( 'Not migrated: %s', 'slim-snippets' ), $item['note'] ) );
									// Its code is out of reach once Code Snippets is deactivated: link to it so the
									// site owner can see what it does and how to replace it.
									if ( $item['review'] && $item['id'] ) {
										printf(
											'. <a href="%s" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text"> %s</span><span aria-hidden="true" class="dashicons dashicons-external" style="font-size:16px;width:16px;height:16px;vertical-align:text-bottom;text-decoration:none"></span></a>',
											esc_url( slim_snippets_cs_edit_url( $item['id'] ) ),
											esc_html__( 'View snippet', 'slim-snippets' ),
											esc_html__( '(opens in a new tab)', 'slim-snippets' )
										);
									}
								} elseif ( $item['existing'] ) {
									esc_html_e( 'Active (activates the copy already in Slim Snippets)', 'slim-snippets' );
								} elseif ( $item['conditional'] ) {
									esc_html_e( 'Inactive (it used a Code Snippets condition: add that condition to the snippet before activation)', 'slim-snippets' );
								} elseif ( $item['free_asset'] ) {
									esc_html_e( 'Inactive (CSS and JavaScript snippets do not run in the free Code Snippets plugin)', 'slim-snippets' );
								} elseif ( 'active' === $item['status'] && 'single-use' === $item['snippet']['scope'] ) {
									esc_html_e( 'Inactive (run-once snippets are copied inactive)', 'slim-snippets' );
								} else {
									echo esc_html( $labels[ $item['result'] ] );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		endforeach;
		$label = $network
			? __( 'Migrate Selected Snippets', 'slim-snippets' )
			: __( 'Migrate Selected Snippets and Deactivate Code Snippets', 'slim-snippets' );
		// Text, not a disabled button: a disabled button is skipped by the Tab key and does not say why.
		if ( $todo ) {
			submit_button( $label );
		} else {
			echo '<p><strong>' . esc_html__( 'None of these snippets can be migrated.', 'slim-snippets' ) . '</strong></p>';
		}
		?>
	</form>
	<?php
}

add_action(
	'admin_post_slim_snippets_migrate',
	function () {
		check_admin_referer( 'slim_snippets_migrate' );
		if ( ! current_user_can( slim_snippets_cap() ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to migrate snippets.', 'slim-snippets' ), 403 );
		}
		$back = admin_url( 'edit.php?post_type=slim_snippet' );
		if ( ! defined( 'CODE_SNIPPETS_FILE' ) ) {
			slim_snippets_notice( 'error', __( 'The Code Snippets plugin is not active, so there is nothing to migrate.', 'slim-snippets' ) );
			wp_safe_redirect( $back );
			exit;
		}
		// Code Snippets IDs of the snippets checked on the migrate form. If none
		// of them can be migrated now (nothing was checked, or the snippets
		// changed since the page loaded), change nothing, and say so.
		$selected = isset( $_POST['slim_snippets_cs'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['slim_snippets_cs'] ) ) : array();
		$plan     = slim_snippets_cs_plan();
		if ( ! array_filter( $plan, fn( $item ) => 'skip' !== $item['result'] && in_array( $item['id'], $selected, true ) ) ) {
			slim_snippets_notice( 'error', __( 'No snippets that can be migrated were selected, so nothing was migrated and the Code Snippets plugin is still active.', 'slim-snippets' ) );
			// No #migrate: the notice is above that heading, at the top of the page.
			wp_safe_redirect( admin_url( 'edit.php?post_type=slim_snippet&page=slim-snippets-import' ) );
			exit;
		}

		$counts = array_fill_keys( array( 'active', 'inactive', 'failed', 'trash', 'skipped', 'unselected' ), 0 );
		$notes  = array(); // Not migrated.
		$failed = array(); // Copied, but left inactive because of an error.
		$conds  = array(); // Copied inactive because they used a condition.
		$embeds = array(); // What still uses Code Snippets.
		$queue  = array();
		foreach ( $plan as $item ) {
			// Trashed snippets are only counted; listing them would bury the notes that matter.
			if ( 'trash' === $item['status'] ) {
				++$counts['trash'];
				continue;
			}
			if ( 'skip' === $item['result'] ) {
				++$counts['skipped'];
				$notes[] = '"' . $item['snippet']['name'] . '": ' . $item['note'];
				continue;
			}
			if ( ! in_array( $item['id'], $selected, true ) ) {
				++$counts['unselected'];
				continue;
			}
			if ( $item['existing'] ) {
				$queue[] = $item['existing'];
				continue;
			}
			list( $state, $note, $id ) = slim_snippets_import_snippet( $item['snippet'], true );
			if ( 'imported' !== $state ) {
				++$counts['skipped'];
				$notes[] = $note;
			} elseif ( 'active' === $item['result'] ) {
				$queue[] = $id;
			} else {
				++$counts['inactive'];
				if ( $item['conditional'] ) {
					$conds[] = array( '"' . slim_snippets_name( $id ) . '"', (string) get_edit_post_link( $id, 'raw' ) );
				}
			}
		}

		// Check the copies first, then deactivate Code Snippets and activate them
		// with one rebuild, so the time with neither running is as short as possible.
		$errors = slim_snippets_cs_check( $queue );
		foreach ( array_filter( $errors ) as $id => $error ) {
			update_post_meta( $id, '_slim_snippets_error', $error );
			++$counts['failed']; // Copied, but left inactive.
			/* translators: 1: snippet name, 2: error message */
			$failed[] = array( sprintf( __( '"%1$s": %2$s', 'slim-snippets' ), slim_snippets_name( $id ), $error ), (string) get_edit_post_link( $id, 'raw' ) );
		}
		$file = plugin_basename( CODE_SNIPPETS_FILE );
		if ( ! is_plugin_active_for_network( $file ) ) {
			deactivate_plugins( $file );
			// The copies are Slim Snippets snippets now, so only posts are searched, not the plan.
			$embeds = slim_snippets_cs_embeds();
		}
		foreach ( array_keys( $errors, '', true ) as $id ) {
			delete_post_meta( $id, '_slim_snippets_error' );
			slim_snippets_set_status( $id, 'publish', '', false );
			++$counts['active'];
		}
		slim_snippets_rebuild();

		$total = $counts['active'] + $counts['inactive'] + $counts['failed'];
		$items = array(
			/* translators: %d: number of snippets */
			sprintf( _n( '%d active', '%d active', $counts['active'], 'slim-snippets' ), $counts['active'] ),
			/* translators: %d: number of snippets */
			sprintf( _n( '%d inactive', '%d inactive', $counts['inactive'], 'slim-snippets' ), $counts['inactive'] ),
		);
		if ( $counts['failed'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d left inactive because of an error, listed below', '%d left inactive because of an error, listed below', $counts['failed'], 'slim-snippets' ), $counts['failed'] );
		}
		if ( $counts['trash'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d not migrated because it is in the Code Snippets Trash', '%d not migrated because they are in the Code Snippets Trash', $counts['trash'], 'slim-snippets' ), $counts['trash'] );
		}
		if ( $counts['unselected'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d not migrated because it was not selected', '%d not migrated because they were not selected', $counts['unselected'], 'slim-snippets' ), $counts['unselected'] );
		}
		if ( $counts['skipped'] ) {
			/* translators: %d: number of snippets */
			$items[] = sprintf( _n( '%d not migrated, listed below', '%d not migrated, listed below', $counts['skipped'], 'slim-snippets' ), $counts['skipped'] );
		}
		if ( ! is_plugin_active( $file ) ) {
			$items[] = __( 'The Code Snippets plugin is deactivated', 'slim-snippets' );
		}
		$groups               = array(
			__( 'Not migrated:', 'slim-snippets' ) => array_values( array_filter( $notes ) ),
			__( 'Left inactive because of an error:', 'slim-snippets' ) => $failed,
			__( 'Copied inactive because they used a Code Snippets condition. Add that condition to the snippet before activation:', 'slim-snippets' ) => $conds,
		);
		list( $live, $later ) = slim_snippets_cs_embed_lines( $embeds );
		/* translators: %d: number of items */
		$groups[ sprintf( __( 'Replace these, on the site now (%d): they still use Code Snippets, which is now deactivated:', 'slim-snippets' ), count( $live ) ) ] = $live;
		/* translators: %d: number of items */
		$groups[ sprintf( __( 'Replace these, not on the site now (%d): they still use Code Snippets and will break once published, activated, or placed in a widget area the theme shows:', 'slim-snippets' ), count( $later ) ) ] = $later;
		slim_snippets_notice(
			array_filter( $groups ) ? 'warning' : 'success',
			/* translators: %d: number of snippets */
			sprintf( _n( 'Migrated %d snippet from Code Snippets:', 'Migrated %d snippets from Code Snippets:', $total, 'slim-snippets' ), $total ),
			$groups,
			$items
		);
		wp_safe_redirect( $back );
		exit;
	}
);
