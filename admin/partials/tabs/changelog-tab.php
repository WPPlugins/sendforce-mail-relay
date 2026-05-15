<?php
/**
 * Changelog helpers — parse + format readme.txt for inline display.
 *
 * Since 1.0.27 the changelog is rendered as a collapsible accordion inside
 * the "What's New" tab (upcoming-tab.php) rather than as a standalone tab,
 * so users only see one navigation entry. This file contains the parser
 * functions both tabs use. Direct visits to `?tab=changelog` still resolve
 * to the same upcoming-tab.php view (back-compat alias in dashboard-page.php).
 *
 * @package SendForce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read and parse the plugin's readme.txt changelog section.
 *
 * Cached per-request via a static. readme.txt is plugin code that doesn't
 * change between requests, so no transient is needed.
 *
 * @return array List of release entries, newest first:
 *               [ ['version' => '1.0.27', 'bullets' => [ 'Bullet 1', … ] ], … ]
 */
if ( ! function_exists( 'sendforce_parse_changelog' ) ) {
	function sendforce_parse_changelog() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$path = SENDFORCE_PLUGIN_DIR . 'readme.txt';
		if ( ! is_readable( $path ) ) {
			$cache = array();
			return $cache;
		}

		$contents = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// Extract the `== Changelog ==` … `== <next section> ==` block.
		if ( ! preg_match( '/==\s*Changelog\s*==\s*\n(.+?)(?:\n==\s|\z)/s', $contents, $m ) ) {
			$cache = array();
			return $cache;
		}
		$block = $m[1];

		// Split on `= X.Y[.Z] =` headings.
		$pattern = '/^=\s*([0-9]+(?:\.[0-9]+){1,2})\s*=\s*$/m';
		if ( ! preg_match_all( $pattern, $block, $matches, PREG_OFFSET_CAPTURE ) ) {
			$cache = array();
			return $cache;
		}

		$releases = array();
		$count    = count( $matches[0] );
		for ( $i = 0; $i < $count; $i++ ) {
			$version = $matches[1][ $i ][0];
			$start   = $matches[0][ $i ][1] + strlen( $matches[0][ $i ][0] );
			$end     = ( $i + 1 < $count ) ? $matches[0][ $i + 1 ][1] : strlen( $block );
			$body    = trim( substr( $block, $start, $end - $start ) );

			// Pull bullet lines.
			$bullets = array();
			foreach ( explode( "\n", $body ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				if ( 0 === strpos( $line, '*' ) ) {
					$line = ltrim( $line, '* ' );
				}
				$bullets[] = $line;
			}

			$releases[] = array(
				'version' => $version,
				'bullets' => $bullets,
			);
		}

		$cache = $releases;
		return $cache;
	}
}

/**
 * Render readme.txt's inline formatting safely:
 *  - `**bold**`  → <strong>
 *  - `` `code` `` → <code>
 *
 * @param string $line Raw line text.
 * @return string Safe HTML.
 */
if ( ! function_exists( 'sendforce_format_changelog_line' ) ) {
	function sendforce_format_changelog_line( $line ) {
		$html = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line );
		$html = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $html );
		return wp_kses_post( $html );
	}
}
