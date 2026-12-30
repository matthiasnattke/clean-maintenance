<?php
/**
 * Clean Maintenance – robots.txt and sitemap.
 *
 * Works with what WordPress already brings: the robots.txt that WordPress writes and its own
 * sitemap (wp-sitemap.xml). This file only adds rules, leaves out what should not be found
 * and lets the sitemap through while the maintenance page is shown.
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

/** Post meta: this post or page should not appear in search engines. */
const CLEAN_MAINTENANCE_NOINDEX_META = '_clean_maintenance_noindex';

/**
 * Keep only lines that look like robots.txt rules ("Field: value") or comments.
 *
 * @param string $text Raw text.
 * @return string Clean text, one rule per line.
 */
function clean_maintenance_clean_robots_rules( $text ) {
	$out = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( wp_strip_all_tags( $line ) );
		if ( '' === $line ) {
			continue;
		}
		if ( preg_match( '/^#/', $line ) || preg_match( '/^[A-Za-z][A-Za-z-]*\s*:\s*\S*/', $line ) ) {
			$out[] = substr( $line, 0, 500 );
		}
	}
	return implode( "\n", array_slice( $out, 0, 200 ) );
}

/**
 * Keys of the sitemap parts that can be left out: post:<type>, tax:<taxonomy>, users.
 *
 * @param mixed $in Raw list.
 * @return string[]
 */
function clean_maintenance_clean_sitemap_off( $in ) {
	$out = array();
	foreach ( (array) $in as $key ) {
		$key = strtolower( trim( (string) $key ) );
		if ( 'users' === $key || preg_match( '/^(post|tax):[a-z0-9_-]{1,32}$/', $key ) ) {
			$out[] = $key;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Add the site's own rules to the robots.txt that WordPress writes.
 *
 * @param string     $output robots.txt so far.
 * @param array|null $s      Settings.
 * @return string
 */
function clean_maintenance_robots_txt( $output, $s = null ) {
	$s     = $s ? $s : clean_maintenance_settings();
	$rules = clean_maintenance_clean_robots_rules( $s['robots_extra'] ?? '' );
	if ( '' === $rules ) {
		return $output;
	}
	return rtrim( (string) $output ) . "\n\n" . $rules . "\n";
}
add_filter( 'robots_txt', 'clean_maintenance_robots_txt', 20 );

/**
 * Leave out post types or taxonomies the site does not want in its sitemap.
 *
 * @param array      $items  Objects keyed by name, as WordPress passes them.
 * @param string     $prefix post | tax.
 * @param array|null $s      Settings.
 * @return array
 */
function clean_maintenance_sitemap_filter( $items, $prefix, $s = null ) {
	$s   = $s ? $s : clean_maintenance_settings();
	$off = clean_maintenance_clean_sitemap_off( $s['sitemap_off'] ?? array() );
	foreach ( array_keys( (array) $items ) as $name ) {
		if ( in_array( $prefix . ':' . $name, $off, true ) ) {
			unset( $items[ $name ] );
		}
	}
	return $items;
}
/**
 * Is the whole site closed right now (not only some areas)? Then the sitemap names only the
 * pages that stay open, so search engines learn just the addresses they can actually read.
 *
 * @param array|null $s Settings.
 * @return bool
 */
function clean_maintenance_sitemap_open_only( $s = null ) {
	$s = $s ? $s : clean_maintenance_settings();
	return 'areas' !== ( $s['scope'] ?? 'all' ) && clean_maintenance_is_active( $s );
}

/**
 * IDs of the published pages and posts that an exception keeps open while the site is closed.
 *
 * @param array|null $s Settings.
 * @return int[]
 */
function clean_maintenance_sitemap_open_ids( $s = null ) {
	static $ids = null;
	if ( null !== $ids ) {
		return $ids;
	}
	$s     = $s ? $s : clean_maintenance_settings();
	$lines = array_keys( clean_maintenance_exception_slugs( $s['exclude'] ?? '' ) );
	$ids   = array();
	if ( ! $lines ) {
		return $ids;
	}
	$home  = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$cands = get_posts(
		array(
			'post_type'      => array( 'page', 'post' ),
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'cm_all'         => true,
		)
	);
	foreach ( (array) $cands as $id ) {
		$path = clean_maintenance_request_path( (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ), $home );
		foreach ( $lines as $line ) {
			if ( clean_maintenance_path_matches( $path, $line ) ) {
				$ids[] = (int) $id;
				break;
			}
		}
	}
	return $ids;
}

add_filter(
	'wp_sitemaps_post_types',
	function ( $types ) {
		$types = clean_maintenance_sitemap_filter( $types, 'post' );
		if ( clean_maintenance_sitemap_open_only() ) {
			$types = array_intersect_key( $types, array_flip( array( 'page', 'post' ) ) );
		}
		return $types;
	}
);
add_filter(
	'wp_sitemaps_taxonomies',
	function ( $taxonomies ) {
		return clean_maintenance_sitemap_open_only() ? array() : clean_maintenance_sitemap_filter( $taxonomies, 'tax' );
	}
);
add_filter(
	'wp_sitemaps_add_provider',
	function ( $provider, $name ) {
		$s = clean_maintenance_settings();
		// While the whole site is closed: no authors, and no sitemaps of other plugins (such as a
		// second language), which do not know which pages stay open.
		if ( clean_maintenance_sitemap_open_only( $s ) && ! in_array( $name, array( 'posts', 'taxonomies' ), true ) ) {
			return false;
		}
		return 'users' === $name && in_array( 'users', clean_maintenance_clean_sitemap_off( $s['sitemap_off'] ?? array() ), true ) ? false : $provider;
	},
	10,
	2
);

/**
 * Posts that must not be in the sitemap: the maintenance page and everything switched to
 * "Hide from search engines".
 *
 * @param array|null $s Settings.
 * @return int[]
 */
function clean_maintenance_sitemap_hidden_ids( $s = null ) {
	static $ids = null;
	if ( null !== $ids ) {
		return $ids;
	}
	$s   = $s ? $s : clean_maintenance_settings();
	$ids = get_posts(
		array(
			'post_type'        => 'any',
			'post_status'      => 'any',
			'fields'           => 'ids',
			'posts_per_page'   => 1000,
			'no_found_rows'    => true,
			'meta_key'         => CLEAN_MAINTENANCE_NOINDEX_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small list, only when a sitemap is built.
			'meta_value'       => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$ids = array_map( 'intval', (array) $ids );
	if ( (int) $s['page'] ) {
		$ids[] = (int) $s['page'];
	}
	$ids = array_values( array_unique( array_merge( $ids, clean_maintenance_closed_page_ids( $s ) ) ) );
	return $ids;
}

// The front page is closed while the whole site is: leave its entry out.
add_filter(
	'wp_sitemaps_posts_show_on_front_entry',
	function ( $show ) {
		return clean_maintenance_sitemap_open_only() ? false : $show;
	}
);

add_filter(
	'wp_sitemaps_posts_query_args',
	function ( $args ) {
		$hidden = clean_maintenance_sitemap_hidden_ids();
		if ( clean_maintenance_sitemap_open_only() ) {
			$open             = array_values( array_diff( clean_maintenance_sitemap_open_ids(), $hidden ) );
			$args['post__in'] = $open ? $open : array( 0 ); // Nothing open: an empty sitemap.
		}
		if ( $hidden ) {
			$args['post__not_in'] = array_values( array_unique( array_merge( (array) ( $args['post__not_in'] ?? array() ), $hidden ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- short list of hidden pages.
		}
		return $args;
	}
);

// "Hide from search engines": noindex on the page itself.
add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( is_singular() && '1' === (string) get_post_meta( (int) get_queried_object_id(), CLEAN_MAINTENANCE_NOINDEX_META, true ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}
);

/**
 * Is this request for the sitemap (index, a part or its stylesheet)?
 *
 * @return bool
 */
function clean_maintenance_is_sitemap() {
	return '' !== (string) get_query_var( 'sitemap' ) || '' !== (string) get_query_var( 'sitemap-stylesheet' );
}

// The switch in the editor (document sidebar) for posts, pages and every public post type.
add_action(
	'init',
	function () {
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			register_post_meta(
				$type,
				CLEAN_MAINTENANCE_NOINDEX_META,
				array(
					'type'          => 'string',
					'single'        => true,
					'default'       => '',
					'show_in_rest'  => true,
					'auth_callback' => function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', (int) $post_id );
					},
					'sanitize_callback' => function ( $value ) {
						return '1' === (string) $value ? '1' : '';
					},
				)
			);
		}
	},
	20
);

add_action(
	'enqueue_block_editor_assets',
	function () {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! is_post_type_viewable( (string) $screen->post_type ) || 'attachment' === $screen->post_type ) {
			return;
		}
		wp_enqueue_script(
			'clean-maintenance-noindex',
			plugins_url( 'assets/noindex.js', CLEAN_MAINTENANCE_FILE ),
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-editor', 'wp-edit-post' ),
			clean_maintenance_asset_ver( 'noindex.js' ),
			true
		);
		wp_localize_script(
			'clean-maintenance-noindex',
			'cleanMaintenanceNoindex',
			array(
				'meta'  => CLEAN_MAINTENANCE_NOINDEX_META,
				'panel' => __( 'Search engines', 'clean-maintenance' ),
				'label' => __( 'Hide from search engines', 'clean-maintenance' ),
				'help'  => __( 'Not in the sitemap, and search engines are asked not to list it (noindex). The page itself stays open.', 'clean-maintenance' ),
			)
		);
	}
);
