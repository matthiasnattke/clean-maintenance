<?php
/**
 * Clean Maintenance – the plan (mode "plan").
 *
 * A plan is a row of steps, each from a moment on: the whole site closed with a few pages open,
 * the site open with a few areas closed, or everything open. Every step can show a maintenance
 * page of its own. The step that applies right now is laid over the settings, so everything else
 * (front end, lists, sitemap, status) works as with the single settings of older versions.
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

/**
 * Kinds of steps.
 *
 * closed: the whole site shows the maintenance page, the pages in "open" stay reachable.
 * areas:  the site is open, the paths in "areas" and posts published before "before" are closed.
 * open:   everything is open – the maintenance mode is over.
 *
 * @return string[]
 */
function clean_maintenance_step_kinds() {
	return array( 'closed', 'areas', 'open' );
}

/**
 * A path as stored: "/" for the front page, otherwise "/a/b" in lower case.
 *
 * @param string $path Path, slug or address.
 * @return string '' when it is no path.
 */
function clean_maintenance_clean_path( $path ) {
	$path = trim( (string) $path );
	if ( '' === $path || preg_match( '/\s/', $path ) ) {
		return '';
	}
	$path = (string) wp_parse_url( $path, PHP_URL_PATH );
	$path = trim( strtolower( $path ), '/' );
	return '' === $path ? '/' : '/' . preg_replace( '#/+#', '/', $path );
}

/**
 * Clean steps from the form or from the stored value, sorted by their moment.
 *
 * @param mixed $in Raw steps.
 * @return array<int,array{from:string,kind:string,areas:string[],before:string,open:string[],page:int}>
 */
function clean_maintenance_clean_steps( $in ) {
	$out = array();
	foreach ( is_array( $in ) ? $in : array() as $raw ) {
		if ( ! is_array( $raw ) ) {
			continue;
		}
		$kind = sanitize_key( $raw['kind'] ?? '' );
		if ( ! in_array( $kind, clean_maintenance_step_kinds(), true ) ) {
			continue;
		}
		$from = sanitize_text_field( $raw['from'] ?? '' );
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $from ) ? $from : '';
		$lists = array();
		foreach ( array( 'areas', 'open' ) as $key ) {
			$items = $raw[ $key ] ?? array();
			$items = is_array( $items ) ? $items : preg_split( '/\R/', (string) $items );
			$clean = array();
			foreach ( $items as $item ) {
				$p = clean_maintenance_clean_path( sanitize_text_field( (string) $item ) );
				if ( '' !== $p && ! in_array( $p, $clean, true ) ) {
					$clean[] = $p;
				}
			}
			$lists[ $key ] = $clean;
		}
		$before = (string) ( $raw['before'] ?? '' );
		$out[]  = array(
			'from'   => $from,
			'kind'   => $kind,
			'areas'  => 'areas' === $kind ? $lists['areas'] : array(),
			'before' => 'areas' === $kind && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $before ) ? $before : '',
			'open'   => 'closed' === $kind ? array_values( array_diff( $lists['open'], array( '/' ) ) ) : array(),
			'page'   => 'open' === $kind ? 0 : absint( $raw['page'] ?? 0 ),
		);
	}
	// "From now on" first, then by moment; the same moment twice keeps the later step.
	usort(
		$out,
		function ( $a, $b ) {
			return strcmp( $a['from'], $b['from'] );
		}
	);
	$seen = array();
	foreach ( $out as $i => $step ) {
		if ( isset( $seen[ $step['from'] ] ) ) {
			unset( $out[ $seen[ $step['from'] ] ] );
		}
		$seen[ $step['from'] ] = $i;
	}
	return array_values( $out );
}

/**
 * Index of the step that applies at a moment, -1 before the first.
 *
 * @param array             $steps Clean steps.
 * @param int|null          $now   Moment, default now.
 * @param DateTimeZone|null $tz    Time zone.
 * @return int
 */
function clean_maintenance_step_index( array $steps, $now = null, $tz = null ) {
	$now = null === $now ? time() : (int) $now;
	$at  = -1;
	foreach ( $steps as $i => $step ) {
		$from = '' === $step['from'] ? 0 : clean_maintenance_ts( $step['from'], $tz );
		if ( $from <= $now ) {
			$at = $i;
		}
	}
	return $at;
}

/**
 * Lay the step that applies right now over the settings.
 *
 * Adds plan_step (index, -1 before the first step), plan_next (moment of the next change, 0 for none)
 * and plan_steps (the clean steps). The settings keep everything else.
 *
 * @param array             $s   Stored settings with mode "plan".
 * @param int|null          $now Moment, default now.
 * @param DateTimeZone|null $tz  Time zone.
 * @return array
 */
function clean_maintenance_apply_plan( array $s, $now = null, $tz = null ) {
	$now   = null === $now ? time() : (int) $now;
	$steps = clean_maintenance_clean_steps( $s['steps'] ?? array() );
	$i     = clean_maintenance_step_index( $steps, $now, $tz );
	$step  = $i >= 0 ? $steps[ $i ] : array( 'kind' => 'open' );
	$next  = isset( $steps[ $i + 1 ] ) ? clean_maintenance_ts( $steps[ $i + 1 ]['from'], $tz ) : 0;

	$s['plan']       = 1;
	$s['plan_steps'] = $steps;
	$s['plan_step']  = $i;
	$s['plan_next']  = $next;
	$s['start']      = '';
	$s['end']        = '';
	if ( 'closed' === $step['kind'] ) {
		$s['mode']    = 'on';
		$s['scope']   = 'all';
		$s['exclude'] = rtrim( (string) $s['exclude'] ) . ( $step['open'] ? "\n" . implode( "\n", array_map( 'clean_maintenance_exception_line', $step['open'] ) ) : '' ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- setting name.
	} elseif ( 'areas' === $step['kind'] ) {
		$s['mode']         = 'on';
		$s['scope']        = 'areas';
		$s['areas']        = implode( "\n", $step['areas'] );
		$s['areas_before'] = $step['before'];
	} else {
		$s['mode'] = 'off';
	}
	if ( ! empty( $step['page'] ) ) {
		$s['page']   = (int) $step['page'];
		$s['design'] = 'page';
	}
	return $s;
}

/**
 * A stored path as a line of the exceptions ("/a/b" → "a/b").
 *
 * @param string $path Path.
 * @return string
 */
function clean_maintenance_exception_line( $path ) {
	return trim( (string) $path, '/' );
}

/**
 * Steps that do what the settings of older versions do – the starting point of the plan.
 *
 * "On" becomes one step, "scheduled" a step at the start and an open step at the end, and every
 * "until" of a closed area a step of its own from which the area is open.
 *
 * @param array             $s  Stored settings.
 * @param DateTimeZone|null $tz Time zone.
 * @return array
 */
function clean_maintenance_steps_from_settings( array $s, $tz = null ) {
	if ( 'plan' === ( $s['mode'] ?? '' ) ) {
		return clean_maintenance_clean_steps( $s['steps'] ?? array() );
	}
	if ( ! in_array( $s['mode'] ?? 'off', array( 'on', 'scheduled' ), true ) ) {
		return array();
	}
	$z     = $tz ? $tz : wp_timezone();
	$start = 'scheduled' === $s['mode'] ? (string) $s['start'] : '';
	$end   = 'scheduled' === $s['mode'] ? (string) $s['end'] : '';
	$steps = array();
	if ( 'areas' === ( $s['scope'] ?? 'all' ) ) {
		$areas = clean_maintenance_parse_areas( $s['areas'] ?? '', $z );
		$times = array();
		foreach ( $areas as $a ) {
			if ( $a['until'] && $a['until'] > time() ) {
				$times[] = $a['until'];
			}
		}
		$times = array_unique( $times );
		sort( $times );
		$moments = array_merge( array( 0 ), $times );
		foreach ( $moments as $m ) {
			$paths = array();
			foreach ( $areas as $a ) {
				if ( ! $a['until'] || $a['until'] > max( $m, time() ) ) {
					$paths[] = $a['path'];
				}
			}
			$steps[] = array(
				'from'   => $m ? wp_date( 'Y-m-d\TH:i', $m, $z ) : $start,
				'kind'   => $paths || '' !== (string) $s['areas_before'] ? 'areas' : 'open',
				'areas'  => $paths,
				'before' => (string) $s['areas_before'],
				'page'   => 0,
			);
		}
	} else {
		$steps[] = array(
			'from' => $start,
			'kind' => 'closed',
		);
	}
	if ( '' !== $end ) {
		$steps[] = array(
			'from' => $end,
			'kind' => 'open',
		);
	}
	return clean_maintenance_clean_steps( $steps );
}

/**
 * Short name of a kind of step.
 *
 * @param string $kind Kind.
 * @return string
 */
function clean_maintenance_kind_label( $kind ) {
	$labels = array(
		'closed' => __( 'Closed, with open pages', 'clean-maintenance' ),
		'areas'  => __( 'Open, with closed areas', 'clean-maintenance' ),
		'open'   => __( 'Everything open', 'clean-maintenance' ),
	);
	return $labels[ $kind ] ?? $kind;
}

/**
 * Status sentence of a plan, for clean_maintenance_status().
 *
 * @param array             $s  Settings with the plan laid over them.
 * @param DateTimeZone|null $tz Time zone.
 * @return array( active?, sentence, state key )
 */
function clean_maintenance_plan_status( array $s, $tz = null ) {
	$z     = $tz ? $tz : wp_timezone();
	$steps = $s['plan_steps'];
	$i     = (int) $s['plan_step'];
	$on    = 'on' === $s['mode'];
	$fmt   = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
	if ( ! $steps ) {
		return array( false, __( 'Off', 'clean-maintenance' ), 'off' );
	}
	$now  = $i >= 0 ? clean_maintenance_kind_label( $steps[ $i ]['kind'] ) : __( 'Not started yet', 'clean-maintenance' );
	$text = $now;
	if ( $s['plan_next'] ) {
		/* translators: 1: date and time, 2: what applies from then. */
		$text .= ' – ' . sprintf( __( 'from %1$s: %2$s', 'clean-maintenance' ), wp_date( $fmt, (int) $s['plan_next'], $z ), clean_maintenance_kind_label( $steps[ $i + 1 ]['kind'] ) );
	}
	$key = $on ? 'on' : ( $s['plan_next'] ? 'planned' : 'ended' );
	return array( $on, $text, $key );
}
