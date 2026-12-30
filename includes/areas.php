<?php
/**
 * Clean Maintenance – only certain areas are paused (setting "scope" = areas).
 *
 * The other way round: the site is open, and only the listed paths and posts published before
 * a date show the maintenance page. So a site can open step by step. Posts that are still
 * closed do not appear in lists, search, archives, feeds and the sitemap either.
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

/**
 * The closed paths: one per line, "/" is the front page, "#" starts a comment, optional
 * "until 2027-01-01 00:00" opens the area by itself (time zone of the site; the German "bis" works too).
 *
 * @param string            $text Setting "areas".
 * @param DateTimeZone|null $tz   Time zone.
 * @return array<int,array{path:string,until:int}>
 */
function clean_maintenance_parse_areas( $text, $tz = null ) {
	$out = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( preg_replace( '/(^|\s)#.*$/', '', $line ) );
		if ( '' === $line ) {
			continue;
		}
		$until = 0;
		if ( preg_match( '/^(\S+)\s+(?:until|bis)\s+(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}))?$/i', $line, $m ) ) {
			$line  = $m[1];
			$until = clean_maintenance_ts( $m[2] . 'T' . ( $m[3] ?? '00:00' ), $tz );
		}
		if ( preg_match( '/\s/', $line ) ) {
			continue; // Neither a path nor a path with a date.
		}
		$path  = '/' . trim( strtolower( (string) wp_parse_url( $line, PHP_URL_PATH ) ), '/' );
		$out[] = array(
			'path'  => $path,
			'until' => $until,
		);
	}
	return $out;
}

/**
 * Are only certain areas paused right now?
 *
 * @param array|null $s Settings.
 * @return bool
 */
function clean_maintenance_areas_only( $s = null ) {
	$s = $s ? $s : clean_maintenance_settings();
	return 'areas' === ( $s['scope'] ?? 'all' ) && clean_maintenance_is_active( $s );
}

/**
 * The closed area a path lies in.
 *
 * @param string   $path Path from clean_maintenance_request_path().
 * @param array    $s    Settings.
 * @param int|null $now  Current time (for tests).
 * @return array{path:string,until:int}|null
 */
function clean_maintenance_closed_area( $path, $s, $now = null ) {
	$now  = null === $now ? time() : $now;
	$path = '/' . ltrim( strtolower( (string) $path ), '/' );
	foreach ( clean_maintenance_parse_areas( $s['areas'] ?? '' ) as $a ) {
		if ( $a['until'] && $now >= $a['until'] ) {
			continue;
		}
		if ( '/' === $a['path'] ? ( '/' === $path || 1 === preg_match( '#^/page/\d+/?$#', $path ) ) : clean_maintenance_path_matches( $path, $a['path'] ) ) {
			return $a;
		}
	}
	return null;
}

/**
 * Posts published before this moment are closed – as local time for the database, '' for none.
 *
 * @param array|null $s Settings.
 * @return string E.g. "2012-01-01 00:00:00".
 */
function clean_maintenance_closed_before( $s = null ) {
	$s = $s ? $s : clean_maintenance_settings();
	$d = (string) ( $s['areas_before'] ?? '' );
	return clean_maintenance_areas_only( $s ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d . ' 00:00:00' : '';
}

/**
 * Older posts that are open all the same because their address is in the list of exceptions.
 *
 * @param array|null $s Settings.
 * @return int[]
 */
function clean_maintenance_open_ids( $s = null ) {
	static $cache = array();
	$s    = $s ? $s : clean_maintenance_settings();
	$list = (string) ( $s['exclude'] ?? '' );
	$key  = get_current_blog_id() . '|' . md5( $list );
	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}
	$cache[ $key ] = array();
	$slugs         = clean_maintenance_exception_slugs( $list );
	if ( ! $slugs ) {
		return array();
	}
	$home  = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$posts = get_posts(
		array(
			'post_name__in'  => array_values( array_unique( $slugs ) ),
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'no_found_rows'  => true,
			'cm_all'         => 1,
		)
	);
	foreach ( $posts as $post ) {
		$path = clean_maintenance_request_path( (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH ), $home );
		foreach ( array_keys( $slugs ) as $line ) {
			if ( clean_maintenance_path_matches( $path, $line ) ) {
				$cache[ $key ][] = (int) $post->ID;
				break;
			}
		}
	}
	return $cache[ $key ];
}

/**
 * Last part of every path in the list of exceptions – the slug, if the path leads to a post.
 *
 * @param string $text Setting "exclude".
 * @return array<string,string> Path => slug.
 */
function clean_maintenance_exception_slugs( $text ) {
	$out = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( trim( preg_replace( '/#.*$/', '', $line ) ), '/' );
		if ( '' !== $line && ! clean_maintenance_is_ip_rule( $line ) && preg_match( '#(?:^|/)([^/\s]+)$#', $line, $m ) && ! is_numeric( $m[1] ) ) {
			$out[ $line ] = strtolower( $m[1] );
		}
	}
	return $out;
}

/**
 * Is a post closed because of its date? Attachments follow the post they belong to.
 *
 * @param mixed      $post Post object.
 * @param array|null $s    Settings.
 * @return bool
 */
function clean_maintenance_post_closed( $post, $s = null ) {
	$before = clean_maintenance_closed_before( $s );
	if ( '' === $before || ! is_object( $post ) || empty( $post->post_type ) ) {
		return false;
	}
	if ( in_array( $post->post_type, array( 'attachment', 'revision' ), true ) ) {
		return ! empty( $post->post_parent ) && clean_maintenance_post_closed( get_post( (int) $post->post_parent ), $s );
	}
	return 'post' === $post->post_type && (string) $post->post_date < $before && ! in_array( (int) ( $post->ID ?? 0 ), clean_maintenance_open_ids( $s ), true );
}

/**
 * Does the current visitor get lists without the closed posts? Search engines always do.
 *
 * @return bool
 */
function clean_maintenance_hides_posts() {
	return '' !== clean_maintenance_closed_before() && ( clean_maintenance_is_sitemap() || clean_maintenance_limited_view() );
}

/**
 * SQL condition that leaves out the closed posts – also for themes with queries of their own.
 *
 * @param string $table Table name or alias of the posts table.
 * @return string '' when nothing is hidden, otherwise " AND NOT ( … )".
 */
function clean_maintenance_hidden_sql( $table ) {
	global $wpdb;
	if ( ! clean_maintenance_hides_posts() ) {
		return '';
	}
	$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
	$open  = clean_maintenance_open_ids();
	$open  = $open ? " AND {$table}.ID NOT IN (" . implode( ',', array_map( 'intval', $open ) ) . ')' : '';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is reduced to letters, digits and underscores, the IDs are integers.
	return $wpdb->prepare( " AND NOT ( {$table}.post_type = 'post' AND {$table}.post_date < %s{$open} )", clean_maintenance_closed_before() );
}

/**
 * Is the page the visitor asked for closed?
 *
 * @param array $s Settings.
 * @return bool
 */
function clean_maintenance_request_closed( $s ) {
	$uri    = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '/';
	$home   = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$object = is_singular() ? get_queried_object() : null;
	if ( $object && clean_maintenance_post_closed( $object, $s ) ) {
		return true;
	}
	$paths = array( clean_maintenance_request_path( $uri, $home ) );
	if ( $object && ! is_front_page() ) {
		$paths[] = clean_maintenance_request_path( (string) wp_parse_url( (string) get_permalink( $object ), PHP_URL_PATH ), $home ); // Also for ?p=12.
	}
	foreach ( $paths as $path ) {
		$area = clean_maintenance_closed_area( $path, $s );
		// The address of the front page also carries the search (/?s=…) and the feed (/?feed=…).
		if ( $area && ( '/' !== $area['path'] || ( ( is_front_page() || is_home() ) && ! is_feed() ) ) ) {
			$GLOBALS['clean_maintenance_until'] = $area['until'];
			return true;
		}
	}
	// An archive whose posts are all closed (e.g. a year) is closed as well, not "nothing found".
	return clean_maintenance_closed_archive( $s );
}

/**
 * Is this an archive that is empty only because its posts are closed?
 *
 * @param array $s Settings.
 * @return bool
 */
function clean_maintenance_closed_archive( $s ) {
	global $wp_query;
	$before = clean_maintenance_closed_before( $s );
	if ( '' === $before || ! is_object( $wp_query ) || ! empty( $wp_query->posts ) || is_feed() ) {
		return false;
	}
	$year = (int) get_query_var( 'year' );
	if ( $year ) {
		$from = sprintf( '%04d-%02d-%02d', $year, max( 1, (int) get_query_var( 'monthnum' ) ), max( 1, (int) get_query_var( 'day' ) ) );
		return '' === (string) get_query_var( 'name' ) && $from < substr( $before, 0, 10 );
	}
	return ( is_category() || is_tag() || is_tax() || is_author() ) && ! is_paged();
}

/**
 * Pages in closed areas, for the sitemap.
 *
 * @param array $s Settings.
 * @return int[]
 */
function clean_maintenance_closed_page_ids( $s ) {
	$ids = array();
	if ( ! clean_maintenance_areas_only( $s ) ) {
		return $ids;
	}
	foreach ( clean_maintenance_parse_areas( $s['areas'] ?? '' ) as $a ) {
		$path = trim( $a['path'], '/' );
		if ( $a['until'] && time() >= $a['until'] ) {
			continue;
		}
		if ( '' === $path ) {
			$ids[] = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
			continue;
		}
		$page = get_page_by_path( $path, OBJECT, array( 'page', 'post' ) );
		if ( $page ) {
			$ids[] = (int) $page->ID;
			if ( 'page' === $page->post_type ) {
				foreach ( (array) get_pages( array( 'child_of' => $page->ID ) ) as $child ) {
					$ids[] = (int) $child->ID;
				}
			}
		}
	}
	return array_values( array_filter( $ids ) );
}

/**
 * Leave the closed posts out of a query.
 *
 * @param WP_Query $q Query.
 */
function clean_maintenance_hide_in_query( $q ) {
	if ( ( is_admin() && ! wp_doing_ajax() ) || $q->is_singular() || $q->get( 'cm_all' ) || ! clean_maintenance_hides_posts() ) {
		return;
	}
	$types = $q->get( 'post_type' );
	$types = $types ? (array) $types : array( $q->is_search() || $q->is_tax() ? 'any' : 'post' );
	if ( ! array_intersect( $types, array( 'post', 'any' ) ) ) {
		return;
	}
	if ( ! $q->get( 'suppress_filters' ) ) {
		$q->set( 'cm_hide', 1 ); // Added to the WHERE clause below.
		return;
	}
	// No filters allowed: leave them out by ID.
	$hidden = clean_maintenance_hidden_ids();
	$in     = array_map( 'intval', (array) $q->get( 'post__in' ) );
	if ( $in ) {
		$left = array_values( array_diff( $in, $hidden ) );
		$q->set( 'post__in', $left ? $left : array( 0 ) );
	} else {
		$q->set( 'post__not_in', array_values( array_unique( array_merge( array_map( 'intval', (array) $q->get( 'post__not_in' ) ), $hidden ) ) ) );
	}
}
add_action( 'pre_get_posts', 'clean_maintenance_hide_in_query', 100 );

add_filter(
	'posts_where',
	function ( $where, $q ) {
		global $wpdb;
		return $q->get( 'cm_hide' ) ? $where . clean_maintenance_hidden_sql( $wpdb->posts ) : $where;
	},
	20,
	2
);

/**
 * IDs of the closed posts.
 *
 * @return int[]
 */
function clean_maintenance_hidden_ids() {
	static $ids = array();
	global $wpdb;
	$key = get_current_blog_id() . '|' . clean_maintenance_closed_before();
	if ( ! isset( $ids[ $key ] ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kept for the request.
		$ids[ $key ] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_date < %s", clean_maintenance_closed_before() ) ) );
		$ids[ $key ] = array_values( array_diff( $ids[ $key ], clean_maintenance_open_ids() ) );
	}
	return $ids[ $key ];
}

// "Previous" and "next" do not lead into a closed area.
foreach ( array( 'get_previous_post_where', 'get_next_post_where' ) as $clean_maintenance_hook ) {
	add_filter(
		$clean_maintenance_hook,
		function ( $where ) {
			return $where . clean_maintenance_hidden_sql( 'p' );
		}
	);
}
unset( $clean_maintenance_hook );

// List of months and years.
add_filter(
	'getarchives_where',
	function ( $where ) {
		global $wpdb;
		return $where . clean_maintenance_hidden_sql( $wpdb->posts );
	}
);

/**
 * Categories and tags whose published posts are all closed, also counting the terms below them.
 *
 * @return int[]
 */
function clean_maintenance_closed_term_ids() {
	static $ids = array();
	global $wpdb;
	$key = get_current_blog_id() . '|' . clean_maintenance_closed_before();
	if ( isset( $ids[ $key ] ) ) {
		return $ids[ $key ];
	}
	$open_ids = clean_maintenance_open_ids();
	$open_sql = $open_ids ? ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $open_ids ) ) . ')' : '';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only; kept for the request.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT tt.term_id AS id, tt.parent AS parent, SUM( CASE WHEN p.post_type = 'post' AND p.post_date < %s$open_sql THEN 0 ELSE 1 END ) AS open_posts FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_status = 'publish' GROUP BY tt.term_id, tt.parent", clean_maintenance_closed_before() ) );
	$list = array();
	$open = array();
	foreach ( $rows as $r ) {
		if ( (int) $r->open_posts ) {
			$open[] = (int) $r->id;
			// A category stays when one below it has open posts.
			$open = array_merge( $open, (int) $r->parent ? array_merge( array( (int) $r->parent ), get_ancestors( (int) $r->parent, 'category', 'taxonomy' ) ) : array() );
		} else {
			$list[] = (int) $r->id;
		}
	}
	$ids[ $key ] = array_values( array_diff( $list, $open ) );
	return $ids[ $key ];
}

// Lists of categories and tags (also in the sitemap) leave them out, like empty ones.
add_filter(
	'terms_clauses',
	function ( $clauses, $taxonomies, $args ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || empty( $args['hide_empty'] ) || ! clean_maintenance_hides_posts() ) {
			return $clauses;
		}
		$closed = clean_maintenance_closed_term_ids();
		if ( $closed ) {
			$clauses['where'] .= ' AND t.term_id NOT IN (' . implode( ',', array_map( 'intval', $closed ) ) . ')';
		}
		return $clauses;
	},
	10,
	3
);

// REST API and embeds: a closed post does not answer visitors.
add_filter(
	'rest_request_before_callbacks',
	function ( $response, $handler, $request ) {
		if ( ! is_wp_error( $response ) && preg_match( '#^/wp/v2/posts/(\d+)#', (string) $request->get_route(), $m ) && clean_maintenance_limited_view() && ! current_user_can( 'edit_posts' ) && clean_maintenance_post_closed( get_post( (int) $m[1] ) ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'This post is not available at the moment.', 'clean-maintenance' ), array( 'status' => 404 ) );
		}
		return $response;
	},
	10,
	3
);
add_filter(
	'oembed_request_post_id',
	function ( $post_id ) {
		return $post_id && clean_maintenance_limited_view() && clean_maintenance_post_closed( get_post( (int) $post_id ) ) ? 0 : $post_id;
	}
);
