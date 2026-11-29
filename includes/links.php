<?php
/**
 * Clean Maintenance – links on pages that stay reachable during maintenance.
 *
 * A visitor who reaches an excepted page (e.g. "projects") would otherwise see a menu, a logo
 * and a footer whose links all end at the maintenance page. While the visitor is limited, links
 * in the header and footer that lead to blocked pages are left out (list entries) or turned into
 * plain text (logo, single links). Setting "links": reachable (default) keeps the reachable
 * links, hide leaves out every link to this site in the header and footer.
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

/**
 * Does the visitor see the site with limits – maintenance is on and only excepted pages open?
 * Logged-in users with a role that may see the site, the access pass and allowed networks see
 * everything, so nothing is changed for them.
 *
 * @param array|null $s Settings.
 * @return bool
 */
function clean_maintenance_limited_view( $s = null ) {
	static $cache = null;
	if ( null === $s && null !== $cache ) {
		return $cache;
	}
	$own = $s ? $s : clean_maintenance_settings();
	$out = clean_maintenance_is_active( $own ) && ! clean_maintenance_bypass( $own )
		&& ! clean_maintenance_has_pass() && ! clean_maintenance_network_allowed( clean_maintenance_client_ip() );
	if ( null === $s ) {
		$cache = $out;
	}
	return $out;
}

/**
 * Is a path open during maintenance by the site's exception list? Same rules as for requests:
 * whole path segments, IP and comment lines ignored. The dashboard and the login stay open.
 *
 * @param string $path Path below the site's home path, e.g. "/projekte/".
 * @param array  $s    Settings.
 * @return bool
 */
function clean_maintenance_path_reachable( $path, $s ) {
	$path = '/' . ltrim( strtolower( (string) $path ), '/' );
	if ( 0 === strpos( $path, '/wp-login.php' ) || 0 === strpos( $path, '/wp-admin' ) ) {
		return true;
	}
	foreach ( preg_split( '/\R/', (string) $s['exclude'] ) as $line ) {
		$line = trim( preg_replace( '/#.*$/', '', $line ) );
		if ( '' === $line || clean_maintenance_is_ip_rule( $line ) ) {
			continue;
		}
		if ( clean_maintenance_path_matches( $path, $line ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Does a link lead somewhere the visitor can open right now? Links to other hosts, anchors on
 * the same page and everything for unlimited visitors count as reachable.
 *
 * @param string     $url  Link target (absolute, root-relative or "#…").
 * @param array|null $s    Settings.
 * @param string     $home Home URL of the site (for tests).
 * @return bool
 */
function clean_maintenance_url_reachable( $url, $s = null, $home = '' ) {
	$s    = $s ? $s : clean_maintenance_settings();
	$url  = trim( html_entity_decode( (string) $url, ENT_QUOTES ) );
	$home = $home ? $home : home_url( '/' );
	if ( '' === $url || '#' === $url[0] || preg_match( '/^(mailto|tel|sms|javascript):/i', $url ) ) {
		return true;
	}
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( $host && strtolower( $host ) !== strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) ) ) {
		return true;
	}
	if ( ! $host && '/' !== $url[0] ) {
		return true; // Relative to the current page, e.g. "?page=2" – stays on an open page.
	}
	$path = clean_maintenance_request_path( (string) wp_parse_url( $url, PHP_URL_PATH ), (string) wp_parse_url( $home, PHP_URL_PATH ) );
	if ( 'hide' === ( $s['links'] ?? 'reachable' ) ) {
		return false;
	}
	/**
	 * Lets other plugins mark a link as reachable during maintenance.
	 *
	 * @param bool   $reachable Reachable by the exception list.
	 * @param string $url       Link target.
	 * @param array  $s         Settings.
	 */
	return (bool) apply_filters( 'clean_maintenance_url_reachable', clean_maintenance_path_reachable( $path, $s ), $url, $s );
}

/**
 * Remove or unlink links that lead to blocked pages in a piece of HTML: a list entry that holds
 * nothing but such a link disappears, a language switch (hreflang) disappears, a single link to
 * the home page (logo, site title) stays, any other such link becomes plain text with its classes. A menu that keeps only one entry is no menu any
 * more: it gives way to a short link to that entry – on that very page to nothing.
 *
 * @param string     $html    HTML.
 * @param array|null $s       Settings.
 * @param string     $home    Home URL of the site (for tests).
 * @param string     $current Path of the current page (for tests).
 * @return string
 */
function clean_maintenance_filter_links( $html, $s = null, $home = '', $current = null ) {
	$s       = $s ? $s : clean_maintenance_settings();
	$home    = $home ? $home : home_url( '/' );
	$current = null !== $current ? $current : clean_maintenance_request_path( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/', (string) wp_parse_url( $home, PHP_URL_PATH ) );
	$out     = preg_replace_callback(
		'#<li\b[^>]*>((?:(?!<li\b|</li>).)*)</li>#is',
		function ( $m ) use ( $s, $home ) {
			if ( 1 === preg_match_all( '#<a\b[^>]*\bhref=(["\'])(.*?)\1#is', $m[1], $links ) && ! clean_maintenance_url_reachable( $links[2][0], $s, $home ) ) {
				return '';
			}
			return $m[0];
		},
		(string) $html
	);
	$out     = preg_replace_callback(
		'#<a\b([^>]*)>(.*?)</a>#is',
		function ( $m ) use ( $s, $home ) {
			if ( ! preg_match( '#\bhref=(["\'])(.*?)\1#is', $m[1], $h ) || clean_maintenance_url_reachable( $h[2], $s, $home ) ) {
				return $m[0];
			}
			$path = clean_maintenance_request_path( (string) wp_parse_url( html_entity_decode( $h[2], ENT_QUOTES ), PHP_URL_PATH ), (string) wp_parse_url( $home, PHP_URL_PATH ) );
			if ( '/' === $path && 'hide' !== ( $s['links'] ?? 'reachable' ) && ! preg_match( '#\bhreflang=#i', $m[1] ) ) {
				return $m[0]; // Logo and site title keep leading home – to the maintenance page, which can point on.
			}
			if ( preg_match( '#\bhreflang=#i', $m[1] ) ) {
				return ''; // A language switch to a blocked translation.
			}
			$attrs = preg_replace( '#\s(href|hreflang|rel|target|aria-current|data-[\w-]+)=(["\']).*?\2#is', '', $m[1] );
			return '<span' . $attrs . '>' . $m[2] . '</span>';
		},
		(string) $out
	);
	// A menu (nav with a list) that keeps a single entry becomes a hint.
	return preg_replace_callback(
		'#<nav\b[^>]*>((?:(?!</nav>).)*)</nav>#is',
		function ( $m ) use ( $home, $current ) {
			if ( 1 !== preg_match_all( '#<li\b#i', $m[1] ) || ! preg_match( '#<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>#is', $m[1], $a ) ) {
				return $m[0];
			}
			// Language switches in the menu (to open translations) stay next to the hint.
			preg_match_all( '#<a\\b[^>]*\\bhreflang=[^>]*>.*?</a>#is', $m[1], $langs );
			$keep  = implode( '', $langs[0] );
			$label = trim( wp_strip_all_tags( $a[3] ) );
			$path  = clean_maintenance_request_path( (string) wp_parse_url( html_entity_decode( $a[2], ENT_QUOTES ), PHP_URL_PATH ), (string) wp_parse_url( $home, PHP_URL_PATH ) );
			if ( rtrim( $path, '/' ) === rtrim( (string) $current, '/' ) || '' === $label ) {
				return $keep ? '<div class="cm-limited-nav">' . $keep . '</div>' : '';
			}
			/* translators: %s: name of the page the link leads to, e.g. "Projects" (kept as its own element so translation plugins translate it like the menu). */
			return '<div class="cm-limited-nav"><p class="cm-limited-hint"><a href="' . esc_url( html_entity_decode( $a[2], ENT_QUOTES ) ) . '">' . sprintf( esc_html__( 'See %s', 'clean-maintenance' ), '<span class="cm-limited-label">' . esc_html( $label ) . '</span>' ) . '</a></p>' . $keep . '</div>';
		},
		(string) $out
	);
}

// Header and footer of block themes (template parts), including blocks of the theme itself.
add_filter(
	'render_block',
	function ( $html, $block ) {
		if ( 'core/template-part' !== ( $block['blockName'] ?? '' ) || ! clean_maintenance_limited_view() ) {
			return $html;
		}
		return clean_maintenance_filter_links( $html );
	},
	20,
	2
);

// Classic menus.
add_filter(
	'wp_nav_menu_objects',
	function ( $items ) {
		if ( ! clean_maintenance_limited_view() ) {
			return $items;
		}
		$gone = array();
		$keep = array();
		foreach ( (array) $items as $item ) {
			if ( in_array( (int) $item->menu_item_parent, $gone, true ) || ! clean_maintenance_url_reachable( (string) $item->url ) ) {
				$gone[] = (int) $item->ID;
				continue;
			}
			$keep[] = $item;
		}
		return $keep;
	}
);

add_filter(
	'body_class',
	function ( $classes ) {
		if ( clean_maintenance_limited_view() ) {
			$classes[] = 'cm-limited';
		}
		return $classes;
	}
);
