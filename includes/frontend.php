<?php
/**
 * Clean Maintenance – output on the website.
 *
 * Shows the chosen page (without header and footer) with background instead of the site.
 * HTTP 503 with Retry-After so search engines treat the break as temporary.
 * Excluded: dashboard, login, robots.txt, listed slugs/IP addresses and logged-in users
 * with the chosen roles (network administrators always).
 * Preview for administrators: ?cm-preview=1
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

/**
 * May the current user see the normal site?
 *
 * @param array $s Settings.
 * @return bool
 */
function clean_maintenance_bypass( $s ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	if ( is_super_admin() ) {
		return true;
	}
	return (bool) array_intersect( (array) wp_get_current_user()->roles, (array) $s['roles'] );
}

/**
 * Exceptions: one slug or IP address per line; "#" starts a comment.
 *
 * @param array $s Settings.
 * @return bool
 */
function clean_maintenance_excluded( $s ) {
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '/';
	$ip  = clean_maintenance_client_ip();
	if ( clean_maintenance_network_allowed( $ip ) || clean_maintenance_has_pass() ) {
		return true;
	}
	/**
	 * Lets other plugins exempt the current request from the maintenance page – Clean Short
	 * Links does so for targets of short links when the site's rule says so.
	 *
	 * @param bool  $excluded Exempt.
	 * @param array $s        Settings.
	 */
	if ( apply_filters( 'clean_maintenance_excluded', false, $s ) ) {
		return true;
	}
	$path = clean_maintenance_request_path( $uri, (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	foreach ( preg_split( '/\R/', (string) $s['exclude'] ) as $line ) {
		$line = trim( preg_replace( '/#.*$/', '', $line ) );
		if ( '' === $line ) {
			continue;
		}
		if ( clean_maintenance_is_ip_rule( $line ) ) {
			if ( clean_maintenance_ip_matches( $ip, $line ) ) {
				return true;
			}
			continue;
		}
		if ( 'feed' === strtolower( $line ) ) {
			if ( is_feed() ) {
				return true;
			}
			continue;
		}
		if ( ! clean_maintenance_query_selects_content( $uri ) && clean_maintenance_path_matches( $path, $line ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Does the query string pick a post or page by itself (?p=, ?page_id=)? WordPress then shows
 * that content whatever the path says, so a path exception must not open it.
 *
 * @param string $uri Request URI.
 * @return bool
 */
function clean_maintenance_query_selects_content( $uri ) {
	$query = (string) wp_parse_url( '/' . ltrim( (string) $uri, '/' ), PHP_URL_QUERY );
	if ( '' === $query ) {
		return false;
	}
	parse_str( $query, $vars );
	return (bool) array_intersect( array_map( 'strtolower', array_keys( $vars ) ), array( 'p', 'page_id', 'attachment_id', 'pagename' ) );
}

/**
 * The path of a request below the site's home path – without query string or fragment, so
 * "?login" or "#feed" can never open a page.
 *
 * @param string $uri       Request URI.
 * @param string $home_path Path of the site's home URL.
 * @return string E.g. "/shop/cart/".
 */
function clean_maintenance_request_path( $uri, $home_path ) {
	$path = strtolower( rawurldecode( (string) wp_parse_url( '/' . ltrim( (string) $uri, '/' ), PHP_URL_PATH ) ) );
	$home = '/' . trim( strtolower( (string) $home_path ), '/' );
	if ( '/' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
		$path = substr( $path, strlen( $home ) );
	}
	$path = '/' . ltrim( $path, '/' );
	// A translation is the same page: "/en/projects/" counts as "/projects/".
	foreach ( clean_maintenance_language_slugs() as $slug ) {
		if ( $path === '/' . $slug || 0 === strpos( $path, '/' . $slug . '/' ) ) {
			return '/' . ltrim( substr( $path, strlen( $slug ) + 1 ), '/' );
		}
	}
	return $path;
}

/**
 * Language prefixes of the site's translations (TranslatePress, Polylang), e.g. array( 'en' ),
 * so an exception covers a page in every language.
 *
 * @return string[]
 */
function clean_maintenance_language_slugs() {
	$slugs = array();
	$trp   = get_option( 'trp_settings', array() );
	if ( is_array( $trp ) && ! empty( $trp['url-slugs'] ) && is_array( $trp['url-slugs'] ) ) {
		$slugs = array_values( $trp['url-slugs'] );
	}
	if ( function_exists( 'pll_languages_list' ) ) {
		$slugs = array_merge( $slugs, (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
	}
	/**
	 * Language prefixes in URLs that an exception should look through.
	 *
	 * @param string[] $slugs E.g. array( 'en', 'fr' ).
	 */
	$slugs = (array) apply_filters( 'clean_maintenance_language_slugs', $slugs );
	return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'trim', array_map( 'strval', $slugs ) ) ), 'strlen' ) ) );
}

/**
 * Does an exception (a slug or a path such as "shop/cart") cover this path? Only whole path
 * segments count: "shop" opens /shop/ and /shop/cart/, but not /workshop/ or /shop-draft/.
 *
 * @param string $path Request path from clean_maintenance_request_path().
 * @param string $line Exception.
 * @return bool
 */
function clean_maintenance_path_matches( $path, $line ) {
	$line = trim( strtolower( (string) wp_parse_url( trim( (string) $line ), PHP_URL_PATH ) ), '/' );
	if ( '' === $line ) {
		return false;
	}
	$path = rtrim( (string) $path, '/' ) . '/';
	return 0 === strpos( $path, '/' . $line . '/' );
}

/**
 * Detect search engine and preview bots by user agent.
 *
 * @return bool
 */
function clean_maintenance_is_bot() {
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
	return '' !== $ua && (bool) preg_match( '/bot\b|bot\/|crawl|slurp|spider|mediapartners|facebookexternalhit|embedly|quora link preview|outbrain|pinterest|vkshare|w3c_validator/', $ua );
}

/**
 * Send 503 and Retry-After (not in preview).
 *
 * @param array $s       Settings.
 * @param bool  $preview Preview mode.
 */
function clean_maintenance_send_headers( $s, $preview ) {
	nocache_headers();
	if ( $preview ) {
		return;
	}
	$end    = 'scheduled' === $s['mode'] ? clean_maintenance_ts( $s['end'] ) : (int) ( $GLOBALS['clean_maintenance_until'] ?? 0 );
	$end    = $end ? $end : (int) ( $s['plan_next'] ?? 0 ); // The next step of the plan.
	$status = (int) ( $GLOBALS['clean_maintenance_status'] ?? 503 );
	status_header( $status );
	if ( 503 === $status ) {
		header( 'Retry-After: ' . ( $end > time() ? max( 60, $end - time() ) : HOUR_IN_SECONDS ) );
	}
}

/**
 * Maintenance page in the style of the theme.
 *
 * @param array $s       Settings.
 * @param bool  $preview Preview mode.
 */
function clean_maintenance_render( $s, $preview = false ) {
	do_action( 'clean_maintenance_render' ); // Lets other plugins hide extras such as mobile bars.
	$page = (int) $s['page'] ? get_post( (int) $s['page'] ) : null;
	if ( $page && ( 'page' !== $page->post_type || 'trash' === $page->post_status || '' !== $page->post_password ) ) {
		$page = null; // Never reveal a protected or deleted page – the simple notice instead.
	}

	clean_maintenance_send_headers( $s, $preview );

	// Render the content first so block and layout styles end up in the head.
	if ( $page ) {
		global $wp_query, $wp_the_query;
		$wp_query     = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the maintenance page replaces the main query.
			array(
				'page_id'     => $page->ID,
				'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			)
		);
		$wp_the_query = $wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $wp_query->have_posts() ) {
			$wp_query->the_post();
		}
		$content = apply_filters( 'the_content', $page->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
	} else {
		/**
		 * Name shown on the simple default maintenance notice.
		 *
		 * @param string $name Site title.
		 */
		$name    = apply_filters( 'clean_maintenance_site_name', get_bloginfo( 'name' ) );
		$content = '<h1 class="wp-block-heading has-text-align-center">' . esc_html( $name ) . '</h1>'
			. '<p class="has-text-align-center">' . esc_html__( 'This website is currently being updated. Please check back soon.', 'clean-maintenance' ) . '</p>';
	}

	if ( 'noindex' === $s['meta_robots'] ) {
		add_filter(
			'wp_robots',
			function ( $r ) {
				return array_merge(
					$r,
					array(
						'noindex'  => true,
						'nofollow' => true,
					)
				);
			}
		);
	}

	$img   = (int) $s['bg_image'] ? wp_get_attachment_image_url( (int) $s['bg_image'], 'full' ) : '';
	$color = (string) $s['bg_color'];
	$bg    = ( $color ? $color : 'transparent' ) . ( $img ? ' url(' . esc_url( $img ) . ') center / cover no-repeat fixed' : '' );
	?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php if ( ! current_theme_supports( 'title-tag' ) ) : ?>
<title><?php echo esc_html( wp_get_document_title() ); ?></title>
	<?php endif; ?>
	<?php wp_head(); ?>
<style id="cm-maintenance-css">
body.cm-maintenance{margin:0;min-height:100vh;<?php echo ( $color || $img ) ? 'background:' . esc_attr( $bg ) . ';' : ''; ?>}
.cm-maintenance .cm-page{min-height:100vh;box-sizing:border-box;display:flex;flex-direction:column;justify-content:center;padding-block:var(--wp--preset--spacing--60,4rem)}
</style>
</head>
<body <?php body_class( 'cm-maintenance' ); ?>>
	<?php wp_body_open(); ?>
<div class="wp-site-blocks">
<main class="cm-page wp-block-group has-global-padding is-layout-constrained">
	<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered page content. ?>
</main>
</div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
	exit;
}

/**
 * Classic maintenance page: standalone, without theme – heading, text, background colour or image.
 *
 * @param array $s       Settings.
 * @param bool  $preview Preview mode.
 */
function clean_maintenance_render_classic( $s, $preview = false ) {
	do_action( 'clean_maintenance_render' );
	clean_maintenance_send_headers( $s, $preview );
	header( 'Content-Type: text/html; charset=UTF-8' );
	$img  = (int) $s['bg_image'] ? wp_get_attachment_image_url( (int) $s['bg_image'], 'full' ) : '';
	$name = get_bloginfo( 'name' );
	$desc = get_bloginfo( 'description' );
	$css  = '*{margin:0;padding:0;border:0;font-size:100%;font:inherit;vertical-align:baseline;text-decoration:none}'
		. 'body{line-height:1}em,i{font-style:italic}b,strong{font-weight:700}'
		. 'ol,ul{width:600px;margin:0 auto;text-align:left}ol li{list-style-type:decimal}ul li{list-style:disc}'
		. 'a{color:inherit;text-decoration:underline}body,html{min-height:100%}'
		. 'body{background-color:#fff;color:#1b1f23;font-family:Helvetica Neue,Arial,sans-serif}'
		. '.wrap{width:605px;margin:100px auto 0;text-align:center}'
		. '.wrap h1{font-size:30px;font-weight:700;margin:0 0 90px}'
		. '.wrap h2{font-size:24px;font-weight:400;line-height:45px;margin:0 0 80px}'
		. '.wrap h2 img{max-width:100%;height:auto}'
		. '.wrap .footer_links{color:#616161;margin:0 0 50px}.wrap .footer_links a{color:#000}'
		. '@media only screen and (max-width:550px){.wrap{width:90%;margin:50px auto 0}.wrap h1{margin:0 0 50px}.wrap h2{font-size:18px}ol,ul{width:80%}}';
	if ( $s['c_heading_color'] ) {
		$css .= '.wrap h1{color:' . $s['c_heading_color'] . '}';
	}
	if ( $s['c_text_color'] ) {
		$css .= '.wrap h2{color:' . $s['c_text_color'] . '}';
	}
	if ( $s['bg_color'] ) {
		$css .= 'body{background-color:' . $s['bg_color'] . '}';
	}
	if ( $img ) {
		$css .= '.background{background:url("' . esc_url( $img ) . '") no-repeat center top fixed;background-size:cover}';
	}
	?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="UTF-8">
<title><?php echo esc_html( $s['c_title'] ); ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="author" content="<?php echo esc_attr( $name ); ?>" />
<meta name="description" content="<?php echo esc_attr( $name . ( $desc ? ' - ' . $desc : '' ) ); ?>" />
<meta name="robots" content="<?php echo esc_attr( 'noindex' === $s['meta_robots'] ? 'noindex, nofollow' : 'index, follow' ); ?>" />
<style id="cm-classic-css"><?php echo wp_strip_all_tags( $css ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- colours are sanitized hex values. ?></style>
</head>
<body class="<?php echo esc_attr( $img ? 'background' : '' ); ?>">
<div class="wrap" role="main">
	<?php if ( '' !== $s['c_heading'] ) : ?>
<h1><?php echo esc_html( $s['c_heading'] ); ?></h1>
	<?php endif; ?>
	<?php if ( '' !== trim( $s['c_text'] ) ) : ?>
<h2><?php echo wp_kses_post( $s['c_text'] ); ?></h2>
	<?php endif; ?>
	<?php if ( ! empty( $s['c_admin_link'] ) ) : ?>
<div class="footer_links"><a href="<?php echo esc_url( admin_url() ); ?>"><?php esc_html_e( 'Dashboard', 'clean-maintenance' ); ?></a></div>
	<?php endif; ?>
</div>
</body>
</html>
	<?php
	exit;
}

/**
 * Would the current visitor see the maintenance page right now?
 *
 * @param array|null $s Settings.
 * @return bool
 */
function clean_maintenance_blocks_visitor( $s = null ) {
	$s = $s ? $s : clean_maintenance_settings();
	if ( ! clean_maintenance_is_active( $s ) || clean_maintenance_bypass( $s ) ) {
		return false;
	}
	if ( is_feed() && is_singular() && clean_maintenance_limited_view( $s ) && clean_maintenance_post_closed( get_queried_object(), $s ) ) {
		return true; // The comment feed of a closed post, even when feeds are excepted.
	}
	if ( is_robots() || ( ! empty( $s['sitemap_open'] ) && clean_maintenance_is_sitemap() ) || clean_maintenance_excluded( $s ) ) {
		return false;
	}
	if ( 'areas' === ( $s['scope'] ?? 'all' ) && ! clean_maintenance_request_closed( $s ) ) {
		return false;
	}
	return ! ( ! empty( $s['bypass_bots'] ) && clean_maintenance_is_bot() && clean_maintenance_verified_crawler( clean_maintenance_client_ip(), isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' ) );
}

/**
 * Which search engine does a user agent claim to be? Only crawlers that can be checked by
 * their address are known; everything else (link previews, other robots) gets no pass and
 * costs no DNS lookup.
 *
 * @param string $ua User agent.
 * @return string google, bing, apple, yandex, yahoo, baidu, petal or ''.
 */
function clean_maintenance_crawler_family( $ua ) {
	$ua  = strtolower( (string) $ua );
	$map = array(
		'google' => 'googlebot|googleother|google-inspectiontool|adsbot-google|mediapartners-google|apis-google|storebot-google|feedfetcher-google|google-read-aloud',
		'bing'   => 'bingbot|msnbot|adidxbot|bingpreview',
		'apple'  => 'applebot',
		'yandex' => 'yandex',
		'yahoo'  => 'slurp',
		'baidu'  => 'baiduspider',
		'petal'  => 'petalbot',
	);
	foreach ( $map as $family => $pattern ) {
		if ( 1 === preg_match( '/' . $pattern . '/', $ua ) ) {
			return $family;
		}
	}
	return '';
}

/**
 * Bucket of an address for the "not verified" answers: the /64 of an IPv6 address (one
 * customer), the /24 of an IPv4 address.
 *
 * @param string $ip Client address.
 * @return string
 */
function clean_maintenance_ip_bucket( $ip ) {
	$bin = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input just gives false.
	if ( false === $bin ) {
		return '';
	}
	return bin2hex( substr( $bin, 0, 16 === strlen( $bin ) ? 8 : 3 ) ) . ( 16 === strlen( $bin ) ? '/64' : '/24' );
}

/**
 * May another reverse DNS lookup be made right now? A lookup blocks the PHP worker until
 * the name server of the address answers, and every answer is remembered – so the number of
 * new lookups is limited, and after a slow one there are none for a while.
 *
 * @return bool
 */
function clean_maintenance_lookup_allowed() {
	if ( get_site_transient( 'clean_maintenance_bot_slow' ) ) {
		return false;
	}
	$window = get_site_transient( 'clean_maintenance_bot_budget' );
	$window = is_array( $window ) && isset( $window[0], $window[1] ) && time() - (int) $window[0] < MINUTE_IN_SECONDS ? $window : array( time(), 0 );
	if ( (int) $window[1] >= 6 ) {
		return false;
	}
	set_site_transient( 'clean_maintenance_bot_budget', array( $window[0], (int) $window[1] + 1 ), MINUTE_IN_SECONDS );
	return true;
}

/**
 * Does an address really belong to the search engine the user agent claims? A user agent
 * can be faked, so the name of the address (reverse DNS) must be a crawler name of that
 * search engine and resolve back to the same address. A confirmed address is remembered
 * for a day; "not verified" is remembered for an hour per customer address range, and when
 * the limit of new lookups is used up, the answer is "not verified" without being kept.
 *
 * @param string $ip Client address.
 * @param string $ua User agent.
 * @return bool
 */
function clean_maintenance_verified_crawler( $ip, $ua = '' ) {
	$family = clean_maintenance_crawler_family( $ua );
	if ( '' === $ip || '' === $family ) {
		return false;
	}
	$yes = 'clean_maintenance_bot_' . md5( $ip . '|' . $family );
	$no  = 'clean_maintenance_nobot_' . md5( clean_maintenance_ip_bucket( $ip ) . '|' . $family );
	if ( '1' === get_site_transient( $yes ) ) {
		return true;
	}
	if ( false !== get_site_transient( $no ) || ! clean_maintenance_lookup_allowed() ) {
		return false;
	}
	$start = microtime( true );
	$ok    = false;
	$host  = strtolower( (string) gethostbyaddr( $ip ) );
	if ( $host && $host !== $ip && clean_maintenance_crawler_host( $host, $family ) ) {
		$back = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? clean_maintenance_resolve_v6( $host ) : (array) gethostbynamel( $host );
		$ok   = in_array( inet_pton( $ip ), array_map( 'inet_pton', array_filter( $back ) ), true );
	}
	if ( microtime( true ) - $start > 3 ) {
		set_site_transient( 'clean_maintenance_bot_slow', '1', 5 * MINUTE_IN_SECONDS );
	}
	if ( $ok ) {
		set_site_transient( $yes, '1', DAY_IN_SECONDS );
	} else {
		set_site_transient( $no, '0', HOUR_IN_SECONDS );
	}
	return $ok;
}

/**
 * Is a host name a crawler name of a search engine (reverse DNS)? Only the domains the
 * search engines name for their crawlers count – not their cloud or hosting domains
 * (googleusercontent.com, google.com in general), where anyone can rent a machine.
 *
 * @param string $host   Host name from reverse DNS.
 * @param string $family One search engine (see clean_maintenance_crawler_family()), or '' for any.
 * @return bool
 */
function clean_maintenance_crawler_host( $host, $family = '' ) {
	$host     = strtolower( (string) $host );
	$patterns = array(
		'google' => '/(\.googlebot\.com|^(google-proxy|rate-limited-proxy)-[0-9a-z-]+\.google\.com)$/',
		'bing'   => '/\.search\.msn\.com$/',
		'apple'  => '/\.applebot\.apple\.com$/',
		'yandex' => '/\.yandex\.(ru|net|com)$/',
		'yahoo'  => '/\.crawl\.yahoo\.net$/',
		'baidu'  => '/\.crawl\.baidu\.(com|jp)$/',
		'petal'  => '/\.petalsearch\.com$/',
	);
	if ( '' !== $family ) {
		return isset( $patterns[ $family ] ) && 1 === preg_match( $patterns[ $family ], $host );
	}
	foreach ( $patterns as $pattern ) {
		if ( 1 === preg_match( $pattern, $host ) ) {
			return true;
		}
	}
	return false;
}

/**
 * IPv6 addresses of a host name.
 *
 * @param string $host Host name.
 * @return string[]
 */
function clean_maintenance_resolve_v6( $host ) {
	$out = array();
	foreach ( (array) dns_get_record( $host, DNS_AAAA ) as $r ) {
		if ( ! empty( $r['ipv6'] ) ) {
			$out[] = $r['ipv6'];
		}
	}
	return $out;
}

/**
 * Shows the maintenance page in the chosen design and ends the request – also for other
 * plugins, e.g. Clean Short Links for short links that do not work.
 *
 * @param int $status HTTP status, 503 by default.
 */
function clean_maintenance_show_page( $status = 503 ) {
	$s = clean_maintenance_settings();

	$GLOBALS['clean_maintenance_status'] = (int) $status;
	if ( 'classic' === $s['design'] ) {
		clean_maintenance_render_classic( $s, false );
	}
	clean_maintenance_render( $s, false );
}

add_action(
	'template_redirect',
	function () {
		$s       = clean_maintenance_settings();
		$preview = isset( $_GET['cm-preview'] ) && ( current_user_can( 'manage_options' ) || clean_maintenance_has_pass() || clean_maintenance_network_allowed( clean_maintenance_client_ip() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview switch.
		if ( ! $preview && ! clean_maintenance_blocks_visitor( $s ) ) {
			return;
		}
		if ( 'classic' === $s['design'] ) {
			clean_maintenance_render_classic( $s, $preview );
		}
		clean_maintenance_render( $s, $preview );
	},
	0
);

/**
 * Show the notice in the admin bar? (Setting "notice", never in the network admin.)
 *
 * @return bool
 */
function clean_maintenance_show_flag() {
	if ( is_network_admin() || ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	$s = clean_maintenance_settings();
	return ! empty( $s['notice'] ) && clean_maintenance_is_active( $s );
}

// Red notice in the admin bar while maintenance mode is active on this site – with a quick switch.
add_action(
	'admin_bar_menu',
	function ( $bar ) {
		if ( ! clean_maintenance_show_flag() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'cm-maintenance',
				'title' => clean_maintenance_areas_only() ? esc_html__( 'Some areas closed', 'clean-maintenance' ) : esc_html__( 'Maintenance mode active', 'clean-maintenance' ),
				'href'  => admin_url( 'options-general.php?page=clean-maintenance' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'cm-maintenance',
				'id'     => 'cm-maintenance-off',
				'title'  => esc_html__( 'Turn off maintenance mode', 'clean-maintenance' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=clean_maintenance_off' ), 'clean_maintenance_off' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'cm-maintenance',
				'id'     => 'cm-maintenance-settings',
				'title'  => esc_html__( 'Settings', 'clean-maintenance' ),
				'href'   => admin_url( 'options-general.php?page=clean-maintenance' ),
			)
		);
	},
	100
);

// The quick switch works without reloading: a small script, only while the notice is shown.
function clean_maintenance_flag_script() {
	if ( ! clean_maintenance_show_flag() ) {
		return;
	}
	$js = <<<'JS'
( function ( ajax ) {
	var link = document.querySelector( '#wp-admin-bar-cm-maintenance-off a' );
	if ( ! link || ! window.fetch ) {
		return;
	}
	link.addEventListener( 'click', function ( e ) {
		e.preventDefault();
		var body = new URLSearchParams( { action: 'clean_maintenance_off', _wpnonce: new URL( link.href ).searchParams.get( '_wpnonce' ) } );
		fetch( ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( r ) {
				if ( ! r || ! r.success ) {
					throw new Error();
				}
				var node = document.getElementById( 'wp-admin-bar-cm-maintenance' );
				if ( node ) {
					node.remove();
				}
				document.dispatchEvent( new CustomEvent( 'clean-maintenance-off', { detail: r.data } ) );
			} )
			.catch( function () {
				window.location.href = link.href;
			} );
	} );
}( %s ) );
JS;
	wp_print_inline_script_tag( sprintf( $js, wp_json_encode( admin_url( 'admin-ajax.php' ) ) ) );
}
add_action( 'admin_footer', 'clean_maintenance_flag_script' );
add_action( 'wp_footer', 'clean_maintenance_flag_script' );

add_action(
	'wp_ajax_clean_maintenance_off',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'clean_maintenance_off' );
		clean_maintenance_set_mode( get_current_blog_id(), 'off' );
		wp_send_json_success( array( 'pill' => function_exists( 'clean_maintenance_widget_pill' ) ? clean_maintenance_widget_pill() : '' ) );
	}
);

// Quick switch: turn off maintenance mode for this site and go back.
add_action(
	'admin_post_clean_maintenance_off',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'clean-maintenance' ) );
		}
		check_admin_referer( 'clean_maintenance_off' );
		clean_maintenance_set_mode( get_current_blog_id(), 'off' );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? remove_query_arg( 'cm-preview', $back ) : admin_url() );
		exit;
	}
);

/**
 * Colour of the admin bar notice.
 */
function clean_maintenance_flag_style() {
	if ( clean_maintenance_show_flag() ) {
		wp_add_inline_style( 'admin-bar', '#wpadminbar #wp-admin-bar-cm-maintenance>.ab-item{background:#e4572e;color:#fff}' );
	}
}
add_action( 'wp_enqueue_scripts', 'clean_maintenance_flag_style', 20 );
add_action( 'admin_enqueue_scripts', 'clean_maintenance_flag_style', 20 );

// Dashboard: logged-in users without a matching role are redirected during maintenance.
add_action(
	'admin_init',
	function () {
		if ( wp_doing_ajax() || ! is_user_logged_in() ) {
			return;
		}
		$s = clean_maintenance_settings();
		if ( ! clean_maintenance_is_active( $s ) || is_super_admin() || current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( array_intersect( (array) wp_get_current_user()->roles, (array) $s['backend_roles'] ) ) {
			return;
		}
		wp_safe_redirect( $s['redirect'] ? $s['redirect'] : home_url( '/' ) );
		exit;
	}
);

/*
 * -------------------------------------------------------------------------
 * Lock the REST API for visitors who are not logged in (setting "rest").
 * -------------------------------------------------------------------------
 */

/**
 * Is the REST API currently locked for visitors who are not logged in?
 *
 * @param array|null $s Settings.
 * @return bool
 */
function clean_maintenance_rest_locked( $s = null ) {
	$s = $s ? $s : clean_maintenance_settings();
	$m = isset( $s['rest'] ) ? $s['rest'] : 'maintenance';
	return 'always' === $m || ( 'maintenance' === $m && clean_maintenance_is_active( $s ) );
}

/**
 * Does a REST route belong to one of the namespaces that stay public?
 *
 * @param string $route      Route such as "/wp/v2/users" or "oembed/1.0/embed".
 * @param string $allow_list One namespace per line, "#" starts a comment.
 * @return bool
 */
function clean_maintenance_rest_route_allowed( $route, $allow_list ) {
	$route = '/' . ltrim( (string) $route, '/' );
	foreach ( preg_split( '/\R/', (string) $allow_list ) as $line ) {
		$line = trim( preg_replace( '/#.*$/', '', $line ), " \t/" );
		if ( '' !== $line && 1 === preg_match( '#^/' . preg_quote( $line, '#' ) . '(?:$|[/-])#', $route ) ) {
			return true;
		}
	}
	return false;
}

add_filter(
	'rest_authentication_errors',
	function ( $result ) {
		// Runs after core's cookie check (priority 100): a login cookie without a valid REST
		// nonce no longer counts as logged in here. Being logged in is not enough either – on a
		// network every user is logged in on every site, so the same rules as for the front end
		// apply: people who may see the site or edit content, the access pass, allowed addresses.
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$s = clean_maintenance_settings();
		if ( ! clean_maintenance_rest_locked( $s ) ) {
			return $result;
		}
		if ( is_user_logged_in() && ( clean_maintenance_bypass( $s ) || current_user_can( 'edit_posts' ) ) ) {
			return $result;
		}
		// Requests the Jetpack connection signed with the site's own key (WordPress.com tools).
		$jp = 'Automattic\\Jetpack\\Connection\\Rest_Authentication';
		if ( true === $result && class_exists( $jp ) && method_exists( $jp, 'is_signed_with_blog_token' ) && $jp::is_signed_with_blog_token() ) {
			return $result;
		}
		if ( clean_maintenance_network_allowed( clean_maintenance_client_ip() ) || clean_maintenance_has_pass() ) {
			return $result;
		}
		$qv = isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) ? (array) $GLOBALS['wp']->query_vars : array();
		if ( clean_maintenance_rest_route_allowed( (string) ( $qv['rest_route'] ?? '' ), (string) ( $s['rest_allow'] ?? '' ) ) ) {
			return $result;
		}
		return new WP_Error( 'rest_login_required', __( 'The REST API is only available to logged-in users.', 'clean-maintenance' ), array( 'status' => 401 ) );
	},
	110
);

add_action(
	'init',
	function () {
		if ( ! clean_maintenance_rest_locked() ) {
			return;
		}
		remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
		remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		remove_action( 'xmlrpc_rsd_apis', 'rest_output_rsd' );
	}
);
