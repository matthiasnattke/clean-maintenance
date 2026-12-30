<?php
/**
 * Clean Maintenance – tests without dependencies.
 *
 *   php tests/run.php
 *
 * Exit code 0 when all tests pass, 1 otherwise.
 *
 * @package CleanMaintenance
 */

// phpcs:disable

require __DIR__ . '/bootstrap.php';

$cm_pass = 0;
$cm_fail = array();

function test( $name, callable $fn ) {
	global $cm_pass, $cm_fail;
	$GLOBALS['cm_test_options']         = array();
	$GLOBALS['cm_test_is_feed']         = false;
	$GLOBALS['cm_test_settings_errors'] = array();
	try {
		$fn();
		++$cm_pass;
		echo "  ✓ {$name}\n";
	} catch ( Throwable $e ) {
		$cm_fail[] = $name;
		echo "  ✗ {$name}\n    " . $e->getMessage() . "\n";
	}
}

function same( $expected, $actual, $label = '' ) {
	if ( $expected !== $actual ) {
		throw new Exception( ( $label ? $label . ': ' : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function settings( array $over = array() ) {
	return array_merge( clean_maintenance_defaults(), $over );
}

function at( $offset ) {
	return ( new DateTimeImmutable( '@' . ( time() + $offset ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' );
}

echo "Settings and scheduling\n";

test( 'Defaults contain all keys', function () {
	$d = clean_maintenance_defaults();
	foreach ( array( 'mode', 'start', 'end', 'page', 'exclude', 'roles', 'rest', 'rest_allow', 'design' ) as $k ) {
		same( true, array_key_exists( $k, $d ), $k );
	}
	same( 'off', $d['mode'] );
	same( 'maintenance', $d['rest'] );
} );

test( 'Calendar value is read in the site time zone', function () {
	$expected = ( new DateTimeImmutable( '2026-11-10 14:30', new DateTimeZone( 'Europe/Berlin' ) ) )->getTimestamp();
	same( $expected, clean_maintenance_ts( '2026-11-10T14:30' ) );
	same( 0, clean_maintenance_ts( '' ) );
	same( 0, clean_maintenance_ts( 'no date' ) );
} );

test( 'Mode off and on', function () {
	same( false, clean_maintenance_is_active( settings( array( 'mode' => 'off' ) ) ) );
	same( true, clean_maintenance_is_active( settings( array( 'mode' => 'on' ) ) ) );
} );

test( 'Scheduled: running, planned, ended, without period', function () {
	same( true, clean_maintenance_is_active( settings( array( 'mode' => 'scheduled', 'start' => at( -3600 ), 'end' => at( 3600 ) ) ) ), 'running' );
	same( false, clean_maintenance_is_active( settings( array( 'mode' => 'scheduled', 'start' => at( 7200 ) ) ) ), 'planned' );
	same( false, clean_maintenance_is_active( settings( array( 'mode' => 'scheduled', 'end' => at( -7200 ) ) ) ), 'ended' );
	same( true, clean_maintenance_is_active( settings( array( 'mode' => 'scheduled', 'end' => at( 7200 ) ) ) ), 'end only' );
	same( false, clean_maintenance_is_active( settings( array( 'mode' => 'scheduled' ) ) ), 'without period' );
} );

test( 'Status returns the right state keys', function () {
	same( 'off', clean_maintenance_status( settings() )[2] );
	same( 'on', clean_maintenance_status( settings( array( 'mode' => 'on' ) ) )[2] );
	same( 'active', clean_maintenance_status( settings( array( 'mode' => 'scheduled', 'start' => at( -60 ), 'end' => at( 3600 ) ) ) )[2] );
	same( 'planned', clean_maintenance_status( settings( array( 'mode' => 'scheduled', 'start' => at( 7200 ) ) ) )[2] );
	same( 'ended', clean_maintenance_status( settings( array( 'mode' => 'scheduled', 'start' => at( -7200 ), 'end' => at( -3600 ) ) ) )[2] );
	same( true, false !== strpos( clean_maintenance_status( settings( array( 'mode' => 'scheduled', 'start' => at( 7200 ) ) ) )[1], 'from' ), 'text names the start' );
} );

test( 'Stored settings are merged with the defaults', function () {
	update_option( 'clean_maintenance', array( 'mode' => 'on' ) );
	$s = clean_maintenance_settings( 7 ); // Own site ID so the static cache does not apply.
	same( 'on', $s['mode'] );
	same( 'maintenance', $s['rest'] );
} );

echo "\nExceptions and bots\n";

test( 'A slug from the exception list is let through', function () {
	$_SERVER['REQUEST_URI'] = '/725-jahre-peitz/';
	same( true, clean_maintenance_excluded( settings( array( 'exclude' => "feed\n725-jahre-peitz # parade" ) ) ) );
	$_SERVER['REQUEST_URI'] = '/blog/';
	same( false, clean_maintenance_excluded( settings( array( 'exclude' => "feed\n725-jahre-peitz" ) ) ) );
} );

test( 'Exceptions match whole path segments, never the query string', function () {
	$s = settings( array( 'exclude' => "feed\nlogin\nshop\nshop/cart" ) );
	foreach ( array( '/any-page/?login', '/?feed', '/secret/?x=wp-login', '/workshop/', '/shop-draft/', '/?shop', '/blog/#shop' ) as $uri ) {
		$_SERVER['REQUEST_URI'] = $uri;
		same( false, clean_maintenance_excluded( $s ), $uri );
	}
	foreach ( array( '/shop/', '/shop', '/shop/cart/item?x=1', '/Login/' ) as $uri ) {
		$_SERVER['REQUEST_URI'] = $uri;
		same( true, clean_maintenance_excluded( $s ), $uri );
	}
	same( '/shop/', clean_maintenance_request_path( '/sub/shop/?a=1', '/sub/' ), 'site in a subdirectory' );
	same( false, in_array( 'login', preg_split( '/\R/', clean_maintenance_defaults()['exclude'] ), true ), 'no login in the defaults' );
} );

test( 'Comments and blank lines are ignored', function () {
	$_SERVER['REQUEST_URI'] = '/irgendwas/';
	same( false, clean_maintenance_excluded( settings( array( 'exclude' => "# just a comment\n\n   " ) ) ) );
} );

test( 'IP address from the exception list', function () {
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
	same( true, clean_maintenance_excluded( settings( array( 'exclude' => '203.0.113.7' ) ) ) );
	$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
	same( false, clean_maintenance_excluded( settings( array( 'exclude' => '203.0.113.7' ) ) ) );
} );

test( 'The feed is detected via is_feed', function () {
	$_SERVER['REQUEST_URI']     = '/?feed=rss2';
	$GLOBALS['cm_test_is_feed'] = true;
	same( true, clean_maintenance_excluded( settings( array( 'exclude' => 'feed' ) ) ) );
} );

test( 'Search engine bots are detected', function () {
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	same( true, clean_maintenance_is_bot() );
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Safari/605.1.15';
	same( false, clean_maintenance_is_bot() );
} );

echo "\nAddress ranges\n";

test( 'IPv4 ranges match only inside the range', function () {
	same( true, clean_maintenance_ip_matches( '192.168.178.33', '192.168.178.0/24' ), 'home network' );
	same( false, clean_maintenance_ip_matches( '192.168.179.1', '192.168.178.0/24' ), 'next network' );
	same( true, clean_maintenance_ip_matches( '10.8.0.5', '10.8.0.0/24' ), 'VPN' );
	same( true, clean_maintenance_ip_matches( '10.8.0.5', '10.0.0.0/8' ), 'wide range' );
	same( true, clean_maintenance_ip_matches( '203.0.113.7', '203.0.113.7' ), 'single address' );
	same( false, clean_maintenance_ip_matches( '203.0.113.8', '203.0.113.7/32' ), 'host mask' );
	same( true, clean_maintenance_ip_matches( '203.0.113.130', '203.0.113.128/25' ), 'odd mask' );
	same( false, clean_maintenance_ip_matches( '203.0.113.127', '203.0.113.128/25' ), 'odd mask outside' );
} );

test( 'IPv6 ranges and mixed families', function () {
	same( true, clean_maintenance_ip_matches( '2001:db8:1234:5600::42', '2001:db8:1234:5600::/56' ) );
	same( false, clean_maintenance_ip_matches( '2001:db8:1234:5700::42', '2001:db8:1234:5600::/56' ) );
	same( false, clean_maintenance_ip_matches( '192.168.178.33', '2001:db8::/32' ), 'IPv4 vs. IPv6 range' );
	same( false, clean_maintenance_ip_matches( '', '192.168.178.0/24' ), 'no address' );
} );

test( 'Invalid rules are not treated as addresses', function () {
	same( true, clean_maintenance_is_ip_rule( '192.168.178.0/24' ) );
	same( true, clean_maintenance_is_ip_rule( '2001:db8::/128' ) );
	same( false, clean_maintenance_is_ip_rule( '192.168.178.0/33' ) );
	same( false, clean_maintenance_is_ip_rule( '725-jahre-peitz' ) );
	same( false, clean_maintenance_is_ip_rule( '10.8.0.0/abc' ) );
} );

test( 'A range in the exception list lets the whole network through', function () {
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['REMOTE_ADDR'] = '192.168.178.33';
	same( true, clean_maintenance_excluded( settings( array( 'exclude' => "feed\n192.168.178.0/24 # home" ) ) ) );
	$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
	same( false, clean_maintenance_excluded( settings( array( 'exclude' => "feed\n192.168.178.0/24 # home" ) ) ) );
} );

test( 'Home address: IPv4 exactly, IPv6 within the prefix', function () {
	$home = array( '198.51.100.20', '2001:db8:4400:7e00::1' );
	same( true, clean_maintenance_host_matches( '198.51.100.20', $home ), 'IPv4 of the router' );
	same( false, clean_maintenance_host_matches( '198.51.100.21', $home ), 'other IPv4' );
	same( true, clean_maintenance_host_matches( '2001:db8:4400:7e07:abcd::9', $home, 56 ), 'device in the /56' );
	same( false, clean_maintenance_host_matches( '2001:db8:4400:7e07:abcd::9', $home, 64 ), 'other /64' );
	same( false, clean_maintenance_host_matches( '2001:db8:4400:7f00::9', $home, 56 ), 'outside the /56' );
	same( false, clean_maintenance_host_matches( '198.51.100.20', array() ), 'nothing resolved' );
} );

test( 'Pasted URLs become a bare host name', function () {
	same( 'jjnrknqfpjr5zu7i.myfritz.net', clean_maintenance_normalize_host( 'https://jjnrknqfpjr5zu7i.myfritz.net:42243' ) );
	same( 'abc.myfritz.net', clean_maintenance_normalize_host( '  HTTPS://Abc.MyFritz.net:42243/#/login?x=1 ' ) );
	same( 'abc.myfritz.net', clean_maintenance_normalize_host( 'abc.myfritz.net:8443' ) );
	same( 'abc.myfritz.net', clean_maintenance_normalize_host( 'http://user:pw@abc.myfritz.net/' ) );
	same( 'home.example.org', clean_maintenance_normalize_host( 'home.example.org.' ) );
	same( '', clean_maintenance_normalize_host( 'https://192.168.178.1:443' ) );
	same( '', clean_maintenance_normalize_host( 'not a host' ) );
} );

test( 'Router reports: only global prefixes and public IPv4 count', function () {
	same( '2a00:aaaa:adc0:700::/56', clean_maintenance_clean_prefix( ' 2A00:AAAA:ADC0:700::/56 ' ) );
	same( '', clean_maintenance_clean_prefix( '2001:db8::/16' ), 'too wide' );
	same( '', clean_maintenance_clean_prefix( '2a00:aaaa::/32' ), 'wider than a home network' );
	same( '', clean_maintenance_clean_prefix( '2001:db8::1' ), 'no length' );
	same( '', clean_maintenance_clean_prefix( 'fd00::/56' ), 'private' );
	same( '', clean_maintenance_clean_prefix( '<ip6lanprefix>' ), 'placeholder not replaced' );
	same( '8.8.4.4', clean_maintenance_clean_v4( '8.8.4.4' ) );
	same( '', clean_maintenance_clean_v4( '100.64.12.1' ), 'carrier-grade NAT' );
	same( '', clean_maintenance_clean_v4( '192.0.0.2' ), 'DS-Lite' );
	same( '', clean_maintenance_clean_v4( '192.168.178.1' ), 'private' );
	$home = array( 'prefix' => '2a00:aaaa:adc0:700::/56', 'v4' => '', 'time' => time() );
	same( true, clean_maintenance_home_matches( '2a00:aaaa:adc0:7e7::9', $home ), 'device at home' );
	same( false, clean_maintenance_home_matches( '2a00:aaaa:ad80::60e', $home ), 'router internet side' );
	same( false, clean_maintenance_home_matches( '8.8.4.4', $home ), 'no IPv4 reported' );
} );

test( 'Separate IPv4 and IPv6 calls of the router are merged', function () {
	$t = time();
	$r = clean_maintenance_merge_home_report( array(), '', '94.0.2.10', $t );
	$r = clean_maintenance_merge_home_report( $r, '2a00:aaaa:adc0:7e7::/64', '', $t + 1 );
	same( array( 'prefix' => '2a00:aaaa:adc0:7e7::/64', 'v4' => '94.0.2.10', 'time' => $t + 1, 'prefix_time' => $t + 1, 'v4_time' => $t ), $r );
	same( true, clean_maintenance_home_matches( '94.0.2.10', $r ), 'IPv4 still let through' );
	$r = clean_maintenance_merge_home_report( $r, '', '94.0.2.11', $t + 2 );
	same( '94.0.2.11', $r['v4'], 'new IPv4 replaces the old one' );
	same( '2a00:aaaa:adc0:7e7::/64', $r['prefix'], 'prefix kept' );
} );

test( 'Access pass: cookie value is derived from the secret', function () {
	same( '', clean_maintenance_pass_value( '' ), 'no secret, no pass' );
	same( clean_maintenance_pass_value( 'abc' ), clean_maintenance_pass_value( 'abc' ), 'stable' );
	same( false, clean_maintenance_pass_value( 'abc' ) === clean_maintenance_pass_value( 'abd' ), 'a new secret revokes' );
	same( false, false !== strpos( clean_maintenance_pass_value( 'abc' ), 'abc' ), 'secret not in the cookie' );
	$_COOKIE['clean_maintenance_pass'] = clean_maintenance_pass_value( 'abc' );
	same( false, clean_maintenance_has_pass(), 'single site has no pass secret' );
	unset( $_COOKIE['clean_maintenance_pass'] );
} );

test( 'Host names and private ranges are recognised', function () {
	same( true, clean_maintenance_is_hostname( 'abc123.myfritz.net' ) );
	same( false, clean_maintenance_is_hostname( '192.168.178.1' ) );
	same( false, clean_maintenance_is_hostname( 'localhost' ) );
	same( false, clean_maintenance_is_hostname( 'not a host' ) );
	same( true, clean_maintenance_is_private_ip( '192.168.178.33' ) );
	same( true, clean_maintenance_is_private_ip( 'fd00::1' ) );
	same( false, clean_maintenance_is_private_ip( '8.8.8.8' ) );
	same( true, clean_maintenance_list_has_private( "# home\n192.168.178.0/24 # VPN" ) );
	same( false, clean_maintenance_list_has_private( "203.0.113.7\n# 10.0.0.0/8" ) );
} );

test( 'IP lists keep only valid rules and comments', function () {
	same( "192.168.178.0/24 # home\n# VPN\n10.8.0.0/24", clean_maintenance_sanitize_ip_list( "192.168.178.0/24 # home\n# VPN\n10.8.0.0/24\nnonsense\n10.0.0.0/99" ) );
	same( true, clean_maintenance_ip_in_list( '10.8.0.9', "# VPN\n10.8.0.0/24" ) );
	same( false, clean_maintenance_ip_in_list( '10.9.0.9', "# VPN\n10.8.0.0/24" ) );
} );

echo "\nREST-API\n";

test( 'Public namespaces', function () {
	$allow = clean_maintenance_defaults()['rest_allow'];
	same( true, clean_maintenance_rest_route_allowed( '/oembed/1.0/embed', $allow ), 'oembed' );
	same( true, clean_maintenance_rest_route_allowed( 'podlove-web-player/5.10.0', $allow ), 'podlove-web-player via podlove' );
	same( true, clean_maintenance_rest_route_allowed( '/jetpack/v4/connection', $allow ), 'jetpack' );
	same( false, clean_maintenance_rest_route_allowed( '/wp/v2/users', $allow ), 'wp/v2/users' );
	same( false, clean_maintenance_rest_route_allowed( '/', $allow ), 'index' );
	same( false, clean_maintenance_rest_route_allowed( '', $allow ), 'empty' );
	same( false, clean_maintenance_rest_route_allowed( '/oembedx/1.0/x', $allow ), 'only whole names' );
	same( false, clean_maintenance_rest_route_allowed( '/podlovex/v1', $allow ), 'only whole names or name-…' );
} );

test( 'A reported home address runs out when it is not reported again', function () {
	$t   = 1000000;
	$ttl = clean_maintenance_home_ttl();
	$r   = clean_maintenance_merge_home_report( array(), '', '94.0.2.10', $t );
	same( true, clean_maintenance_home_matches( '94.0.2.10', $r, $t + $ttl ), 'still valid' );
	same( false, clean_maintenance_home_matches( '94.0.2.10', $r, $t + $ttl + 1 ), 'expired' );
	// The connection became IPv6-only: only prefix reports come in, the old IPv4 address runs out on its own.
	$r = clean_maintenance_merge_home_report( $r, '2a00:aaaa:adc0:7e7::/64', '', $t + $ttl );
	same( true, clean_maintenance_home_matches( '2a00:aaaa:adc0:7e7::5', $r, $t + $ttl + 5 ), 'the new prefix counts' );
	same( false, clean_maintenance_home_matches( '94.0.2.10', $r, $t + $ttl + 5 ), 'the old IPv4 is gone' );
	same( true, clean_maintenance_home_matches( '94.0.2.10', array( 'prefix' => '', 'v4' => '94.0.2.10', 'time' => $t ), $t + 60 ), 'older save with one time' );
	same( false, clean_maintenance_home_matches( '94.0.2.10', array( 'prefix' => '', 'v4' => '94.0.2.10', 'time' => 0 ), $t ), 'never reported' );
} );

test( 'Crawlers are named by their search engine', function () {
	same( 'google', clean_maintenance_crawler_family( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ) );
	same( 'bing', clean_maintenance_crawler_family( 'Mozilla/5.0 (compatible; bingbot/2.0)' ) );
	same( '', clean_maintenance_crawler_family( 'facebookexternalhit/1.1' ), 'link previews cannot be checked' );
	same( '', clean_maintenance_crawler_family( 'Mozilla/5.0 evilbot' ), 'unknown robot' );
	same( '', clean_maintenance_crawler_family( '' ) );
	same( false, clean_maintenance_verified_crawler( '203.0.113.9', 'Mozilla/5.0 evilbot' ), 'no lookup for an unknown robot' );
	same( '2a000db8000000aa/64', clean_maintenance_ip_bucket( '2a00:db8:0:aa:1:2:3:4' ), 'IPv6 by /64' );
	same( clean_maintenance_ip_bucket( '2a00:db8:0:aa::1' ), clean_maintenance_ip_bucket( '2a00:db8:0:aa:ffff::2' ), 'same customer' );
	same( 'cb0000/24', clean_maintenance_ip_bucket( '203.0.0.9' ), 'IPv4 by /24' );
} );

test( 'Crawler host names', function () {
	same( true, clean_maintenance_crawler_host( 'crawl-66-249-66-1.googlebot.com', 'google' ) );
	same( false, clean_maintenance_crawler_host( 'crawl-66-249-66-1.googlebot.com', 'bing' ), 'wrong search engine' );
	same( true, clean_maintenance_crawler_host( 'google-proxy-66-249-84-1.google.com' ) );
	same( false, clean_maintenance_crawler_host( 'host.example.google.com' ), 'google.com in general' );
	same( false, clean_maintenance_crawler_host( '12-34-56-78.bc.googleusercontent.com' ), 'rented cloud machine' );
	same( false, clean_maintenance_crawler_host( 'bot.duckduckgo.com' ) );
	same( false, clean_maintenance_crawler_host( 'x.ecosia.org' ) );
	same( true, clean_maintenance_crawler_host( 'baiduspider-1-2-3-4.crawl.baidu.com' ) );
	same( false, clean_maintenance_crawler_host( 'www.baidu.com' ), 'only the crawler names' );
	same( true, clean_maintenance_crawler_host( 'x.applebot.apple.com', 'apple' ) );
	same( false, clean_maintenance_crawler_host( 'x.apple.com' ) );
} );

test( 'A query string cannot make an exception open other content', function () {
	same( true, clean_maintenance_query_selects_content( '/kontakt/?page_id=12' ) );
	same( true, clean_maintenance_query_selects_content( '/kontakt/?x=1&P=12' ) );
	same( false, clean_maintenance_query_selects_content( '/kontakt/?utm_source=a' ) );
	same( false, clean_maintenance_query_selects_content( '/kontakt/' ) );
} );

test( 'Crawler host names (basics)', function () {
	same( true, clean_maintenance_crawler_host( 'crawl-66-249-66-1.googlebot.com' ) );
	same( true, clean_maintenance_crawler_host( 'msnbot-157-55-39-1.search.msn.com' ) );
	same( false, clean_maintenance_crawler_host( 'googlebot.com.evil.example' ) );
	same( false, clean_maintenance_crawler_host( 'evilgooglebot.com' ) );
} );

test( 'Comments, blank lines and slashes in the list', function () {
	same( true, clean_maintenance_rest_route_allowed( '/wp/v2/posts', "# comment\n\n /wp/v2/ # posts" ) );
	same( false, clean_maintenance_rest_route_allowed( '/wp/v2/posts', '# wp/v2' ) );
} );

test( 'Lock depending on the setting', function () {
	same( false, clean_maintenance_rest_locked( settings( array( 'rest' => 'off', 'mode' => 'on' ) ) ), 'open' );
	same( true, clean_maintenance_rest_locked( settings( array( 'rest' => 'maintenance', 'mode' => 'on' ) ) ), 'during maintenance' );
	same( false, clean_maintenance_rest_locked( settings( array( 'rest' => 'maintenance', 'mode' => 'off' ) ) ), 'without maintenance' );
	same( true, clean_maintenance_rest_locked( settings( array( 'rest' => 'always', 'mode' => 'off' ) ) ), 'always' );
} );

echo "\nInput sanitizing\n";

test( 'Invalid values fall back to safe defaults', function () {
	$out = clean_maintenance_sanitize(
		array(
			'mode'        => 'broken',
			'start'       => '10.11.2026',
			'rest'        => 'maybe',
			'bg_color'    => 'red',
			'roles'       => array( 'editor', 'hacker' ),
			'meta_robots' => 'whatever',
			'design'      => 'colourful',
			'page'        => '-5',
		)
	);
	same( 'off', $out['mode'] );
	same( '', $out['start'] );
	same( 'maintenance', $out['rest'] );
	same( '', $out['bg_color'] );
	same( array( 'editor' ), $out['roles'] );
	same( 'index', $out['meta_robots'] );
	same( 'page', $out['design'] );
	same( 5, $out['page'] );
} );

test( 'Valid values are kept', function () {
	$out = clean_maintenance_sanitize(
		array(
			'mode'       => 'scheduled',
			'start'      => '2026-11-10T08:00',
			'end'        => '2026-11-10T18:00',
			'rest'       => 'always',
			'rest_allow' => "oembed\npodlove",
			'bg_color'   => '#BFE1FF',
			'notice'     => '1',
		)
	);
	same( 'scheduled', $out['mode'] );
	same( '2026-11-10T08:00', $out['start'] );
	same( 'always', $out['rest'] );
	same( "oembed\npodlove", $out['rest_allow'] );
	same( '#BFE1FF', $out['bg_color'] );
	same( 1, $out['notice'] );
	same( array(), $GLOBALS['cm_test_settings_errors'] );
} );

test( 'End before start adds a settings error', function () {
	clean_maintenance_sanitize( array( 'mode' => 'scheduled', 'start' => '2026-11-10T18:00', 'end' => '2026-11-10T08:00' ) );
	same( array( 'when' ), $GLOBALS['cm_test_settings_errors'] );
} );

test( 'Short link rules are cleaned', function () {
	same( array( 'during' => 'redirect', 'dead' => 'never' ), clean_maintenance_sanitize_short_link_rules( null ) );
	same( array( 'during' => 'pause', 'dead' => 'temporary' ), clean_maintenance_sanitize_short_link_rules( array( 'during' => 'pause', 'dead' => 'temporary' ) ) );
	same( array( 'during' => 'redirect', 'dead' => 'never' ), clean_maintenance_sanitize_short_link_rules( array( 'during' => 'x', 'dead' => 'y' ) ) );
	$GLOBALS['cm_test_options']['clean_maintenance_short_links'] = array( 'during' => 'open', 'dead' => 'always' );
	same( array( 'during' => 'open', 'dead' => 'always' ), clean_maintenance_short_link_rules() );
} );

echo "\nLinks on open pages\n";

test( 'Links to excepted pages stay, links to blocked pages go', function () {
	$s = settings( array( 'exclude' => "feed\nprojekte # open\n203.0.113.7" ) );
	$h = 'https://example.org/';
	same( true, clean_maintenance_url_reachable( '/projekte/', $s, $h ) );
	same( true, clean_maintenance_url_reachable( 'https://example.org/projekte/clean/', $s, $h ) );
	same( false, clean_maintenance_url_reachable( 'https://example.org/', $s, $h ), 'home page' );
	same( false, clean_maintenance_url_reachable( '/about/', $s, $h ) );
	same( false, clean_maintenance_url_reachable( '/projekte-alt/', $s, $h ), 'whole segments only' );
	same( false, clean_maintenance_url_reachable( '/en/projekte/', $s, $h ), 'without a translation plugin /en/ is just a path' );
	$GLOBALS['cm_test_options']['trp_settings'] = array( 'url-slugs' => array( 'de_DE' => 'de', 'en_US' => 'en' ) );
	same( true, clean_maintenance_url_reachable( '/en/projekte/', $s, $h ), 'translation of an open page' );
	same( false, clean_maintenance_url_reachable( '/en/', $s, $h ), 'translated home page stays blocked' );
	$_SERVER['REQUEST_URI'] = '/en/projekte/clean/';
	same( true, clean_maintenance_excluded( $s ), 'the request itself' );
	unset( $GLOBALS['cm_test_options']['trp_settings'] );
	same( true, clean_maintenance_url_reachable( 'https://github.com/x', $s, $h ), 'other host' );
	same( true, clean_maintenance_url_reachable( '#top', $s, $h ) );
	same( true, clean_maintenance_url_reachable( 'mailto:a@example.org', $s, $h ) );
	same( true, clean_maintenance_url_reachable( '/wp-login.php', $s, $h ) );
} );

test( 'Option "hide" leaves out every link to the site', function () {
	$s = settings( array( 'exclude' => 'projekte', 'links' => 'hide' ) );
	same( false, clean_maintenance_url_reachable( '/projekte/', $s, 'https://example.org/' ) );
	same( true, clean_maintenance_url_reachable( 'https://github.com/x', $s, 'https://example.org/' ) );
} );

test( 'Menu entries disappear, the logo keeps leading home, the language switch goes', function () {
	$s    = settings( array( 'exclude' => "projekte\nkontakt" ) );
	$html = '<a class="cb-logo" href="https://example.org/" rel="home"><svg></svg><span>Blog</span></a>'
		. '<nav><ul class="nav"><li><a href="https://example.org/" aria-current="page">Blog</a></li><li class="x"><a href="/projekte/">Projekte</a></li><li><a href="/kontakt/">Kontakt</a></li></ul>'
		. '<a class="cb-lang" href="https://example.org/en/" hreflang="en">EN</a></nav><a href="https://github.com/x">GitHub</a>';
	$out  = clean_maintenance_filter_links( $html, $s, 'https://example.org/', '/projekte/' );
	same( '<a class="cb-logo" href="https://example.org/" rel="home"><svg></svg><span>Blog</span></a><nav><ul class="nav"><li class="x"><a href="/projekte/">Projekte</a></li><li><a href="/kontakt/">Kontakt</a></li></ul></nav><a href="https://github.com/x">GitHub</a>', $out );
} );

test( 'A menu with a single entry left becomes a hint, the language switch stays', function () {
	$GLOBALS['cm_test_options']['trp_settings'] = array( 'url-slugs' => array( 'de_DE' => 'de', 'en_US' => 'en' ) );
	$s    = settings( array( 'exclude' => 'projekte' ) );
	$html = '<nav aria-label="Menu"><ul><li><a href="/">Blog</a></li><li><a href="/projekte/">Projekte</a></li></ul><a class="cb-lang" href="/en/projekte/" hreflang="en">EN</a></nav>';
	same( '<div class="cm-limited-nav"><p class="cm-limited-hint"><a href="/projekte/">Projekte</a></p><a class="cb-lang" href="/en/projekte/" hreflang="en">EN</a></div>', clean_maintenance_filter_links( $html, $s, 'https://example.org/', '/projekte/clean-passkeys/' ), 'on a sub-page: link to the entry' );
	same( '<div class="cm-limited-nav"><a class="cb-lang" href="/en/projekte/" hreflang="en">EN</a></div>', clean_maintenance_filter_links( $html, $s, 'https://example.org/', '/projekte/' ), 'on the entry itself: only the language switch' );
	unset( $GLOBALS['cm_test_options']['trp_settings'] );
} );

echo "\nRobots.txt and sitemap\n";

test( 'robots.txt: only rules and comments are kept, added below WordPress\'s lines', function () {
	same( "User-agent: GPTBot\nDisallow: /\n# keep out", clean_maintenance_clean_robots_rules( "User-agent: GPTBot\r\n\nDisallow: /\nnonsense line\n<b>x</b>\n# keep out" ) );
	$wp = "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: https://example.org/wp-sitemap.xml\n";
	same( $wp, clean_maintenance_robots_txt( $wp, settings() ), 'nothing added without own rules' );
	same( rtrim( $wp ) . "\n\nUser-agent: GPTBot\nDisallow: /\n", clean_maintenance_robots_txt( $wp, settings( array( 'robots_extra' => "User-agent: GPTBot\nDisallow: /" ) ) ) );
} );

test( 'Sitemap: chosen parts are left out, unknown keys dropped', function () {
	same( array( 'tax:post_tag', 'users', 'post:page' ), clean_maintenance_clean_sitemap_off( array( 'tax:post_tag', 'users', 'evil', 'post:page', 'users', 'tax:a b' ) ) );
	$types = array( 'post' => 1, 'page' => 2, 'podcast' => 3 );
	same( array( 'post' => 1, 'podcast' => 3 ), clean_maintenance_sitemap_filter( $types, 'post', settings( array( 'sitemap_off' => array( 'post:page', 'tax:post' ) ) ) ) );
	same( array( 'category' => 1 ), clean_maintenance_sitemap_filter( array( 'category' => 1, 'post_tag' => 2, 'post_format' => 3 ), 'tax', settings() ), 'default: tags and formats out' );
} );

test( 'Sitemap settings: form, saved value and defaults', function () {
	$form = clean_maintenance_sanitize( array( 'sitemap_all' => 'post:post,post:page,tax:category,tax:post_tag,users', 'sitemap_on' => array( 'post:post', 'tax:category', 'evil' ) ) );
	same( array( 'post:page', 'tax:post_tag', 'users' ), $form['sitemap_off'], 'form' );
	same( 0, $form['sitemap_open'], 'unticked in the form' );
	$again = clean_maintenance_sanitize( array( 'sitemap_off' => array( 'post:page' ), 'mode' => 'on' ) );
	same( array( 'post:page' ), $again['sitemap_off'], 'saved value passing through (network switch)' );
	same( 1, $again['sitemap_open'], 'kept on when only the mode changes' );
	$old = clean_maintenance_sanitize( array( 'mode' => 'off' ) );
	same( array( 'tax:post_tag', 'tax:post_format', 'users' ), $old['sitemap_off'], 'defaults for sites saved before' );
	same( "Disallow: /tmp/", clean_maintenance_sanitize( array( 'robots_extra' => "Disallow: /tmp/\n<script>" ) )['robots_extra'] );
} );

test( 'Sitemap requests are recognised (they stay reachable during maintenance)', function () {
	same( false, clean_maintenance_is_sitemap() );
	$GLOBALS['cm_test_query_vars'] = array( 'sitemap' => 'index' );
	same( true, clean_maintenance_is_sitemap() );
	$GLOBALS['cm_test_query_vars'] = array( 'sitemap-stylesheet' => 'sitemap' );
	same( true, clean_maintenance_is_sitemap() );
	$GLOBALS['cm_test_query_vars'] = array();
} );

test( 'Single-use access link: once, on its host, only with a whole key', function () {
	$key  = str_repeat( 'aB3x', 8 );
	$name = 'clean_maintenance_once_' . hash( 'sha256', $key );
	$GLOBALS['cm_test_transients'] = array( $name => array( 'host' => 'example.org' ) );
	same( false, clean_maintenance_take_once( 'short', 'example.org' ) );
	same( false, clean_maintenance_take_once( strrev( $key ), 'example.org' ) );
	same( true, clean_maintenance_take_once( $key, 'Example.org' ) );
	same( false, clean_maintenance_take_once( $key, 'example.org' ), 'second use' );
	$GLOBALS['cm_test_transients'] = array( $name => array( 'host' => 'example.org' ) );
	same( false, clean_maintenance_take_once( $key, 'other.example' ), 'other site' );
	same( '', clean_maintenance_once_link( 'https://example.org/a/', 1 ), 'no multisite, no pass' );
} );

echo "\nOnly certain areas\n";

test( 'Closed areas: front page, paths with everything below, language prefix, opening by date', function () {
	$until = clean_maintenance_ts( '2027-01-01T00:00' );
	$s     = settings( array( 'mode' => 'on', 'scope' => 'areas', 'areas' => "/ until 2027-01-01 00:00\n# note\nshop/old # later\n/Lab/\nnot a path" ) );
	same( 3, count( clean_maintenance_parse_areas( $s['areas'] ) ) );
	same( $until, clean_maintenance_closed_area( '/', $s, $until - 60 )['until'], 'front page closed' );
	same( '/', clean_maintenance_closed_area( '/page/2/', $s, $until - 60 )['path'], 'second page of the front page' );
	same( null, clean_maintenance_closed_area( '/', $s, $until ), 'front page opens by itself' );
	same( '/shop/old', clean_maintenance_closed_area( '/shop/old/thing/', $s )['path'] );
	same( null, clean_maintenance_closed_area( '/shop/', $s ) );
	same( null, clean_maintenance_closed_area( '/shop/older/', $s ), 'whole segments only' );
	same( '/lab', clean_maintenance_closed_area( '/lab/', $s )['path'] );
	same( null, clean_maintenance_closed_area( '/lab/', settings() ), 'empty by default' );
} );

test( 'Posts before a date are closed, pages and newer posts are open', function () {
	$s    = settings( array( 'mode' => 'on', 'scope' => 'areas', 'areas_before' => '2012-01-01' ) );
	$post = function ( $date, $type = 'post' ) {
		return (object) array( 'post_type' => $type, 'post_date' => $date, 'post_parent' => 0 );
	};
	same( true, clean_maintenance_post_closed( $post( '2011-12-31 23:59:59' ), $s ) );
	same( false, clean_maintenance_post_closed( $post( '2012-01-01 00:00:00' ), $s ) );
	same( false, clean_maintenance_post_closed( $post( '2008-01-01 00:00:00', 'page' ), $s ) );
	same( false, clean_maintenance_post_closed( $post( '2008-01-01 00:00:00' ), array( 'mode' => 'off' ) + $s ), 'mode off' );
	same( false, clean_maintenance_post_closed( $post( '2008-01-01 00:00:00' ), array( 'scope' => 'all' ) + $s ), 'whole site: nothing special' );
} );

test( 'Exceptions name single posts by the end of their path', function () {
	same( array( '2007/01/21/Willkommen' => 'willkommen', 'about' => 'about' ), clean_maintenance_exception_slugs( "2007/01/21/Willkommen/ # start\n192.168.178.0/24\n2011\nabout\n" ) );
} );

test( 'Links to open pages stay, links to closed areas go', function () {
	$s = settings( array( 'mode' => 'on', 'scope' => 'areas', 'areas' => 'shop' ) );
	same( true, clean_maintenance_path_reachable( '/about/', $s ) );
	same( false, clean_maintenance_path_reachable( '/shop/', $s ) );
} );

test( 'Form values of the areas are checked', function () {
	$out = clean_maintenance_sanitize( array( 'mode' => 'on', 'scope' => 'areas', 'areas' => "/ until 2027-01-01 00:00\nshop", 'areas_before' => '2012-01-01' ) );
	same( array( 'areas', "/ until 2027-01-01 00:00\nshop", '2012-01-01' ), array( $out['scope'], $out['areas'], $out['areas_before'] ) );
	$out = clean_maintenance_sanitize( array( 'scope' => 'x', 'areas_before' => '1.1.2012' ) );
	same( array( 'all', '' ), array( $out['scope'], $out['areas_before'] ) );
} );

echo "\nPlan\n";

test( 'Steps are cleaned and sorted, only the first may start right away', function () {
	$steps = clean_maintenance_clean_steps( array(
		array( 'from' => '2027-01-01T00:00', 'kind' => 'areas', 'areas' => array( 'Shop/', '/', 'two words' ), 'before' => '2012-01-01', 'open' => array( 'x' ), 'page' => '5' ),
		array( 'from' => '', 'kind' => 'closed', 'open' => array( 'impressum', '/', 'impressum' ), 'areas' => array( 'y' ), 'page' => 7 ),
		array( 'from' => '2027-02-01T00:00', 'kind' => 'open', 'page' => 9 ),
		array( 'from' => 'soon', 'kind' => 'nonsense' ),
	) );
	same( 3, count( $steps ) );
	same( array( '', 'closed', array( '/impressum' ), array(), 7 ), array( $steps[0]['from'], $steps[0]['kind'], $steps[0]['open'], $steps[0]['areas'], $steps[0]['page'] ) );
	same( array( array( '/shop', '/' ), '2012-01-01', array(), 5 ), array( $steps[1]['areas'], $steps[1]['before'], $steps[1]['open'], $steps[1]['page'] ) );
	same( 0, $steps[2]['page'] );
	$out = clean_maintenance_sanitize( array( 'mode' => 'plan', 'steps' => array( array( 'kind' => 'closed' ), array( 'kind' => 'open' ) ) ) );
	same( array( 'plan', 1, array( 'steps' ) ), array( $out['mode'], count( $out['steps'] ), $GLOBALS['cm_test_settings_errors'] ) );
	same( 'off', clean_maintenance_sanitize( array( 'mode' => 'plan' ) )['mode'] );
} );

test( 'The step of the moment is laid over the settings, with the next change', function () {
	$s = settings( array(
		'mode'    => 'plan',
		'page'    => 3,
		'exclude' => 'feed',
		'steps'   => array(
			array( 'from' => '', 'kind' => 'closed', 'open' => array( 'impressum' ), 'page' => 4 ),
			array( 'from' => at( 3600 ), 'kind' => 'areas', 'areas' => array( '/' ), 'before' => '2012-01-01' ),
			array( 'from' => at( 7200 ), 'kind' => 'open' ),
		),
	) );
	$now = clean_maintenance_apply_plan( $s );
	same( array( 'on', 'all', "feed\nimpressum", 4, 0 ), array( $now['mode'], $now['scope'], $now['exclude'], $now['page'], $now['plan_step'] ) );
	same( clean_maintenance_ts( at( 3600 ) ), $now['plan_next'] );
	same( true, clean_maintenance_is_active( $s ) );
	$later = clean_maintenance_apply_plan( $s, time() + 3700 );
	same( array( 'on', 'areas', '/', '2012-01-01', 3 ), array( $later['mode'], $later['scope'], $later['areas'], $later['areas_before'], $later['page'] ) );
	same( null, clean_maintenance_closed_area( '/about', $later ) );
	same( '/', clean_maintenance_closed_area( '/', $later )['path'] );
	$end = clean_maintenance_apply_plan( $s, time() + 7300 );
	same( array( 'off', 0 ), array( $end['mode'], $end['plan_next'] ) );
	$before = clean_maintenance_apply_plan( settings( array( 'mode' => 'plan', 'steps' => array( array( 'from' => at( 600 ), 'kind' => 'closed' ) ) ) ) );
	same( array( 'off', -1 ), array( $before['mode'], $before['plan_step'] ) );
	same( 'planned', clean_maintenance_status( $before )[2] );
} );

test( 'Older settings become steps', function () {
	$soon = at( 86400 );
	$st   = clean_maintenance_steps_from_settings( settings( array( 'mode' => 'on', 'scope' => 'areas', 'areas' => "/ until " . str_replace( 'T', ' ', $soon ) . "\nshop", 'areas_before' => '2012-01-01' ) ) );
	same( 2, count( $st ) );
	same( array( '', array( '/', '/shop' ) ), array( $st[0]['from'], $st[0]['areas'] ) );
	same( array( $soon, array( '/shop' ), '2012-01-01' ), array( $st[1]['from'], $st[1]['areas'], $st[1]['before'] ) );
	$st = clean_maintenance_steps_from_settings( settings( array( 'mode' => 'scheduled', 'start' => at( 60 ), 'end' => at( 120 ) ) ) );
	same( array( 'closed', 'open' ), array( $st[0]['kind'], $st[1]['kind'] ) );
	same( array(), clean_maintenance_steps_from_settings( settings( array( 'mode' => 'off' ) ) ) );
} );

echo "\nVersion\n";

test( 'Version number matches everywhere', function () {
	$root   = dirname( __DIR__ );
	$main   = file_get_contents( $root . '/clean-maintenance.php' );
	$readme = file_get_contents( $root . '/readme.txt' );
	preg_match( '/^ \* Version:\s+(\S+)/m', $main, $h );
	preg_match( "/define\( 'CLEAN_MAINTENANCE_VERSION', '([^']+)' \)/", $main, $c );
	preg_match( '/^Stable tag:\s+(\S+)/m', $readme, $r );
	same( $h[1], $c[1], 'constant' );
	same( $h[1], $r[1], 'Stable tag in readme.txt' );
	same( 1, preg_match( '/^= ' . preg_quote( $h[1], '/' ) . ' =$/m', $readme ), 'changelog entry' );
} );

echo "\n" . $cm_pass . ' passed, ' . count( $cm_fail ) . " failed\n";
exit( $cm_fail ? 1 : 0 );
