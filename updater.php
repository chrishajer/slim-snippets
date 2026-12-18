<?php
/**
 * Updates from GitHub releases.
 *
 * The plugin's Update URI header points at github.com, so WordPress asks the
 * update_plugins_github.com filter, not WordPress.org, whether there is a new
 * version. The answer is the latest GitHub release and its slim-snippets.zip.
 * WordPress decides how often to check (every 12 hours, or sooner on the
 * Plugins and Updates screens), so nothing is cached here.
 *
 * Before an update is installed, its zip is checked against the release's
 * slim-snippets.zip.sig, made with a key that is not on GitHub.
 *
 * Loaded in the admin, in WP-Cron and in WP-CLI, where update checks run, and
 * wherever WordPress downloads an update.
 *
 * @package Slim_Snippets
 */

defined( 'ABSPATH' ) || exit;

const SLIM_SNIPPETS_REPO = 'chrishajer/slim-snippets';

/**
 * Public keys (Ed25519, base64) that a release can be signed with: the key used
 * for every release, and a backup for when that one is lost or has to be replaced.
 */
const SLIM_SNIPPETS_SIGNING_KEYS = array(
	'ulhFJzqtZ9CiPE/UWxGNzx0Z4e0QcbhS19Bp1fVrym4=',
	'SGrUiB0xYf4T77y36zc3U+i+T1cD9RzfZAdby40w4+s=',
);

add_filter( 'update_plugins_github.com', 'slim_snippets_update_check', 10, 3 );
add_filter( 'plugins_api', 'slim_snippets_update_details', 10, 3 );

/**
 * The latest release on GitHub. Drafts and pre-releases are never "latest".
 *
 * @return array|null Version, package (zip URL), notes (HTML), date
 *                    (published), readme (the release's readme.txt, or '')
 *                    and compat (tested, requires, requires_php from that
 *                    readme), or null when GitHub cannot be reached or the
 *                    release has no zip or readme.txt.
 */
function slim_snippets_latest_release() {
	// GitHub requires a user agent. WordPress's default one includes the site URL.
	$agent    = 'Slim-Snippets/' . SLIM_SNIPPETS_VERSION;
	$response = wp_remote_get(
		'https://api.github.com/repos/' . SLIM_SNIPPETS_REPO . '/releases/latest',
		array(
			'headers'    => array( 'Accept' => 'application/vnd.github.html+json' ),
			'user-agent' => $agent,
		)
	);
	$data     = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || empty( $data['tag_name'] ) || empty( $data['assets'] ) ) {
		return null;
	}

	// Only the zip built for the release, downloaded from this repository.
	// GitHub's source zip unpacks into a folder with the wrong name.
	$prefix  = 'https://github.com/' . SLIM_SNIPPETS_REPO . '/releases/download/';
	$package = '';
	foreach ( (array) $data['assets'] as $asset ) {
		$url = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';
		if ( isset( $asset['name'] ) && 'slim-snippets.zip' === $asset['name'] && 0 === strpos( $url, $prefix ) ) {
			$package = $url;
		}
	}
	if ( ! $package ) {
		return null;
	}

	// WordPress shows "Compatibility with WordPress" and blocks updates that
	// need a newer WordPress or PHP, using these readme.txt headers. Without
	// them an update could install on a site it cannot run on, so none is offered.
	$response = wp_remote_get(
		'https://raw.githubusercontent.com/' . SLIM_SNIPPETS_REPO . '/' . rawurlencode( $data['tag_name'] ) . '/readme.txt',
		array( 'user-agent' => $agent )
	);
	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}
	$readme  = wp_remote_retrieve_body( $response );
	$compat  = array();
	$headers = array(
		'tested'       => 'Tested up to',
		'requires'     => 'Requires at least',
		'requires_php' => 'Requires PHP',
	);
	foreach ( $headers as $key => $label ) {
		if ( preg_match( '/^' . $label . ':\s*([0-9.]+)\s*$/mi', $readme, $match ) ) {
			$compat[ $key ] = $match[1];
		}
	}
	return array(
		'version' => ltrim( (string) $data['tag_name'], 'vV' ),
		'package' => $package,
		'notes'   => isset( $data['body_html'] ) ? (string) $data['body_html'] : '',
		'date'    => isset( $data['published_at'] ) ? (string) $data['published_at'] : '',
		'readme'  => $readme,
		'compat'  => $compat,
	);
}

/**
 * Download this plugin's zip and check it before WordPress installs it. The zip
 * must be signed with one of the plugin's keys and must not be older than the
 * installed version, so an old release cannot be published again as a new one.
 * There is no setting to skip this. A zip uploaded by hand is not checked.
 *
 * @param false|string|WP_Error $reply      Result from an earlier filter.
 * @param string                $package    Zip URL or path.
 * @param WP_Upgrader           $upgrader   The upgrader, for its messages.
 * @param array                 $hook_extra What is updated: 'plugin' is the plugin file.
 * @param string[]              $keys       Public keys. Only the self-check passes its own.
 * @return false|string|WP_Error $reply for anything else, or the path to the
 *                               checked zip, or the reason it was refused.
 */
function slim_snippets_checked_download( $reply, $package, $upgrader, $hook_extra, $keys = SLIM_SNIPPETS_SIGNING_KEYS ) {
	$is_update = isset( $hook_extra['plugin'] ) && plugin_basename( SLIM_SNIPPETS_FILE ) === $hook_extra['plugin'];
	$is_ours   = 0 === stripos( (string) $package, 'https://github.com/' . SLIM_SNIPPETS_REPO . '/releases/download/' );
	if ( is_wp_error( $reply ) || ( ! $is_update && ! $is_ours ) ) {
		return $reply;
	}

	$response = wp_safe_remote_get( $package . '.sig', array( 'limit_response_size' => 10 * KB_IN_BYTES ) );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$signatures = 200 === wp_remote_retrieve_response_code( $response )
		? array_filter( array_map( 'trim', explode( "\n", wp_remote_retrieve_body( $response ) ) ) )
		: array();

	$zip = download_url( $package );
	if ( is_wp_error( $zip ) ) {
		return $zip;
	}

	// Only this plugin's keys, and only for this check: WordPress.org's key
	// cannot sign this plugin, and these keys cannot sign anything else.
	$only_ours = function () use ( $keys ) {
		return $keys;
	};
	add_filter( 'wp_trusted_keys', $only_ours, PHP_INT_MAX );
	$result = verify_file_signature( $zip, $signatures, 'slim-snippets.zip' );
	remove_filter( 'wp_trusted_keys', $only_ours, PHP_INT_MAX );

	if ( true === $result ) {
		// Read from the zip: once it is unpacked, WordPress may already have
		// deactivated the plugin for the update.
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$files   = ( new PclZip( $zip ) )->extract( PCLZIP_OPT_BY_NAME, 'slim-snippets/slim-snippets.php', PCLZIP_OPT_EXTRACT_AS_STRING );
		$header  = isset( $files[0]['content'] ) ? $files[0]['content'] : '';
		$version = preg_match( '/^ \* Version:\s*(\S+)/m', $header, $match ) ? $match[1] : '0';
		if ( version_compare( $version, SLIM_SNIPPETS_VERSION, '>=' ) ) {
			return $zip;
		}
		$result = new WP_Error( 'slim_snippets_old_version', $upgrader->strings['incompatible_archive'], "$version < " . SLIM_SNIPPETS_VERSION );
	}
	wp_delete_file( $zip );
	return $result;
}

/**
 * The readme.txt sections as HTML, keyed for the View details tabs, in readme
 * order. Changelog is left out: readme.txt has only the latest release, and
 * the window shows the release notes instead.
 *
 * Converts only the markup readme.txt uses, block by block (blocks are
 * separated by a blank line): "= Heading =", a "* " or "1. " list with one
 * item per line, or a paragraph; inside them **bold**, `code` and
 * [text](https://...) links.
 *
 * @param string $readme readme.txt from the release.
 * @return array HTML keyed by section: description, installation, faq, credits.
 */
function slim_snippets_readme_sections( $readme ) {
	$sections = array();
	$parts    = preg_split( '/^==\s*([^=].*?)\s*==\s*$/m', str_replace( "\r", '', $readme ), -1, PREG_SPLIT_DELIM_CAPTURE );
	for ( $i = 1; $i + 1 < count( $parts ); $i += 2 ) {
		// WordPress has titles for its own keys and title-cases other keys.
		$key = 'Frequently Asked Questions' === $parts[ $i ] ? 'faq' : str_replace( '-', '_', sanitize_title( $parts[ $i ] ) );
		if ( 'changelog' === $key ) {
			continue;
		}
		$html = '';
		foreach ( preg_split( '/\n\s*\n/', trim( $parts[ $i + 1 ] ) ) as $block ) {
			$lines = array_map( 'trim', explode( "\n", $block ) );
			if ( preg_match( '/^=\s*(.+?)\s*=$/', $block, $match ) ) {
				$html .= '<h4>' . slim_snippets_readme_inline( $match[1] ) . '</h4>';
			} elseif ( preg_match( '/^(\*|\d+\.) /', $block, $match ) ) {
				$tag   = '*' === $match[1] ? 'ul' : 'ol';
				$html .= "<$tag>";
				foreach ( $lines as $line ) {
					$html .= '<li>' . slim_snippets_readme_inline( preg_replace( '/^(\*|\d+\.) /', '', $line ) ) . '</li>';
				}
				$html .= "</$tag>";
			} else {
				$html .= '<p>' . slim_snippets_readme_inline( implode( ' ', $lines ) ) . '</p>';
			}
		}
		$sections[ $key ] = $html;
	}
	return $sections;
}

/**
 * Escape a line of readme.txt and convert its **bold**, `code` and links.
 * Text in backticks is shown as is.
 *
 * @param string $text One line or paragraph.
 * @return string HTML.
 */
function slim_snippets_readme_inline( $text ) {
	$parts = preg_split( '/`([^`]+)`/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	foreach ( $parts as $i => $part ) {
		$part        = esc_html( $part );
		$parts[ $i ] = $i % 2 ? "<code>$part</code>" : preg_replace_callback(
			// A new tab: GitHub and WordPress.org pages cannot load in the window's iframe.
			'/\[([^\]]+)\]\((https:\/\/[^)\s]+)\)/',
			function ( $link ) {
				return '<a href="' . $link[2] . '" target="_blank">' . $link[1] . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'slim-snippets' ) . '</span></a>';
			},
			preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $part )
		);
	}
	return implode( '', $parts );
}

/**
 * Tell WordPress about the latest release. It is returned even when it is not
 * newer: WordPress then lists the plugin as one that supports updates, which
 * shows the auto-updates toggle and the View details link.
 *
 * @param array|false $update      Update data from an earlier filter, or false.
 * @param array       $plugin_data Plugin headers.
 * @param string      $plugin_file Plugin path relative to the plugins folder.
 * @return array|false
 */
function slim_snippets_update_check( $update, $plugin_data, $plugin_file ) {
	// Other plugins can have a github.com Update URI too.
	if ( plugin_basename( SLIM_SNIPPETS_FILE ) !== $plugin_file ) {
		return $update;
	}
	$release = slim_snippets_latest_release();
	if ( ! $release ) {
		return $update;
	}
	// As on WordPress.org, "Tested up to: 7.1" covers every 7.1.x release.
	// Dashboard > Updates compares it with the site's version (without -RC1) and
	// with the offered core update, which can be newer (7.1.6) or a pre-release
	// (7.2-RC1, lower than 7.2): 7.1.999 covers all of 7.1.x and none of 7.2.
	$compat = $release['compat'];
	if ( isset( $compat['tested'] ) && preg_match( '/^\d+\.\d+$/', $compat['tested'] ) ) {
		$compat['tested'] .= '.999';
	}
	return array(
		'slug'    => 'slim-snippets',
		'version' => $release['version'],
		'package' => $release['package'],
		'url'     => 'https://github.com/' . SLIM_SNIPPETS_REPO,
		// Shown next to the plugin on Dashboard > Updates. Without http: or https:,
		// so a check run by WP-Cron or WP-CLI cannot store an http URL for an https screen.
		'icons'   => array( 'svg' => preg_replace( '#^https?:#', '', plugins_url( 'icon.svg', SLIM_SNIPPETS_FILE ) ) ),
	) + $compat;
}

/**
 * Fill the View details window from the latest release.
 *
 * @param false|object|array $result Result from an earlier filter.
 * @param string             $action Plugins API action.
 * @param object             $args   Plugins API arguments.
 * @return false|object|array|WP_Error
 */
function slim_snippets_update_details( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'slim-snippets' !== $args->slug ) {
		return $result;
	}
	$release = slim_snippets_latest_release();
	if ( ! $release ) {
		// Not false: WordPress would then show a WordPress.org plugin with the same slug.
		return new WP_Error( 'slim_snippets_github', __( 'Could not get the latest release from GitHub.', 'slim-snippets' ) );
	}
	// This window prints "Tested up to", so 7.1 is shown as the site's 7.1.x
	// version. It compares that with the site's full version: 7.1.6-RC1 is
	// lower than 7.1.6, so a release candidate counts as tested.
	$compat = $release['compat'];
	$wp     = preg_replace( '/-.*$/', '', get_bloginfo( 'version' ) );
	if ( isset( $compat['tested'] ) && 0 === strpos( $wp, $compat['tested'] . '.' ) ) {
		$compat['tested'] = $wp;
	}
	return (object) ( array(
		'name'          => 'Slim Snippets',
		'slug'          => 'slim-snippets',
		'version'       => $release['version'],
		'author'        => '<a href="https://github.com/chrishajer">Chris Hajer</a>',
		'homepage'      => 'https://github.com/' . SLIM_SNIPPETS_REPO,
		'download_link' => $release['package'],
		'last_updated'  => $release['date'],
		// WordPress filters this HTML with wp_kses() before showing it. It opens
		// the Description tab from the plugin row and Changelog from an update notice.
		'sections'      => slim_snippets_readme_sections( $release['readme'] ) + array( 'changelog' => $release['notes'] ),
	) + $compat );
}
