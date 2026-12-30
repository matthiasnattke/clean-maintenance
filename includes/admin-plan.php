<?php
/**
 * Clean Maintenance – the plan on the settings page: what is closed right now, and the steps.
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

/**
 * Name of a path for people: "Front page", the title of the page, or the path itself.
 *
 * @param string $path Stored path.
 * @return string
 */
function clean_maintenance_path_label( $path ) {
	if ( '/' === $path ) {
		return __( 'Front page', 'clean-maintenance' );
	}
	$page = get_page_by_path( trim( $path, '/' ), OBJECT, array( 'page', 'post' ) );
	return $page && '' !== $page->post_title ? $page->post_title : $path;
}

/**
 * Number of published posts before a date.
 *
 * @param string $date YYYY-MM-DD.
 * @return int
 */
function clean_maintenance_count_before( $date ) {
	global $wpdb;
	static $cache = array();
	if ( ! isset( $cache[ $date ] ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kept for the request.
		$cache[ $date ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_date < %s", $date . ' 00:00:00' ) );
	}
	return $cache[ $date ];
}

/**
 * What the step editor offers: pages to choose, years for older posts, moments to start.
 *
 * @param array $steps Current steps (their own paths are offered as well).
 * @return array
 */
function clean_maintenance_plan_context( array $steps ) {
	global $wpdb;
	$paths = array( '/' => __( 'Front page', 'clean-maintenance' ) );
	foreach ( (array) get_pages( array( 'parent' => 0, 'post_status' => 'publish', 'sort_column' => 'menu_order,post_title', 'number' => 40 ) ) as $p ) {
		$paths[ '/' . get_page_uri( $p ) ] = '' !== $p->post_title ? $p->post_title : '/' . get_page_uri( $p );
	}
	foreach ( $steps as $step ) {
		foreach ( array_merge( $step['areas'], $step['open'] ) as $path ) {
			if ( ! isset( $paths[ $path ] ) ) {
				$paths[ $path ] = clean_maintenance_path_label( $path );
			}
		}
	}

	// Years: "before 2012" closes everything published until the end of 2011.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per page view.
	$first = (int) $wpdb->get_var( "SELECT YEAR(MIN(post_date)) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish'" );
	$years = array();
	$z     = wp_timezone();
	$year  = (int) wp_date( 'Y', time(), $z );
	if ( $first ) {
		for ( $y = $year + 1; $y > $first; $y-- ) {
			$date = sprintf( '%04d-01-01', $y );
			$n    = clean_maintenance_count_before( $date );
			if ( $n ) {
				$years[ $date ] = sprintf(
					/* translators: 1: year, 2: number of posts. */
					_n( 'Posts before %1$s (%2$s post)', 'Posts before %1$s (%2$s posts)', $n, 'clean-maintenance' ),
					$y,
					number_format_i18n( $n )
				);
			}
		}
	}
	foreach ( $steps as $step ) {
		if ( '' !== $step['before'] && ! isset( $years[ $step['before'] ] ) ) {
			$n                       = clean_maintenance_count_before( $step['before'] );
			$years[ $step['before'] ] = sprintf(
				/* translators: 1: date, 2: number of posts. */
				_n( 'Posts before %1$s (%2$s post)', 'Posts before %1$s (%2$s posts)', $n, 'clean-maintenance' ),
				wp_date( get_option( 'date_format' ), clean_maintenance_ts( $step['before'] . 'T00:00' ), $z ),
				number_format_i18n( $n )
			);
		}
	}

	// Moments to start a step: a few that come up again and again.
	$now   = new DateTimeImmutable( 'now', $z );
	$when  = array(
		'hour'     => array( __( 'Next full hour', 'clean-maintenance' ), $now->modify( '+1 hour' )->setTime( (int) $now->modify( '+1 hour' )->format( 'H' ), 0 ) ),
		'tonight'  => array( __( 'Tonight, 0:00', 'clean-maintenance' ), $now->modify( 'tomorrow' ) ),
		'monday'   => array( __( 'Next Monday, 0:00', 'clean-maintenance' ), $now->modify( 'next monday' )->setTime( 0, 0 ) ),
		'month'    => array( __( 'First of next month', 'clean-maintenance' ), $now->modify( 'first day of next month' )->setTime( 0, 0 ) ),
		'new-year' => array( __( 'New Year, 0:00', 'clean-maintenance' ), $now->setDate( (int) $now->format( 'Y' ) + 1, 1, 1 )->setTime( 0, 0 ) ),
	);
	foreach ( $when as $k => $w ) {
		$when[ $k ] = array( $w[0], $w[1]->format( 'Y-m-d\TH:i' ) );
	}

	return array(
		'paths' => $paths,
		'years' => $years,
		'when'  => $when,
		'pages' => get_pages(
			array(
				'post_status' => array( 'publish', 'private', 'draft' ),
				'sort_column' => 'post_title',
			)
		),
	);
}

/**
 * The moment of a step for people.
 *
 * @param string $from Stored moment, '' for right away.
 * @return string
 */
function clean_maintenance_from_label( $from ) {
	if ( '' === $from ) {
		return __( 'Right away', 'clean-maintenance' );
	}
	return wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), clean_maintenance_ts( $from ), wp_timezone() );
}

/**
 * Short summary of a step: what is closed or open, and which maintenance page shows.
 *
 * @param array $step Clean step.
 * @param array $s    Settings (for the maintenance page of the appearance).
 * @return string[] Lines.
 */
function clean_maintenance_step_summary( array $step, array $s ) {
	$lines = array();
	if ( 'closed' === $step['kind'] ) {
		$lines[] = __( 'Everything shows the maintenance page.', 'clean-maintenance' );
		if ( $step['open'] ) {
			/* translators: %s: list of pages. */
			$lines[] = sprintf( __( 'Open: %s', 'clean-maintenance' ), implode( ', ', array_map( 'clean_maintenance_path_label', $step['open'] ) ) );
		}
	} elseif ( 'areas' === $step['kind'] ) {
		$closed = array_map( 'clean_maintenance_path_label', $step['areas'] );
		if ( '' !== $step['before'] ) {
			$n        = clean_maintenance_count_before( $step['before'] );
			$closed[] = sprintf(
				/* translators: 1: number of posts, 2: date. */
				_n( '%1$s post before %2$s', '%1$s posts before %2$s', $n, 'clean-maintenance' ),
				number_format_i18n( $n ),
				wp_date( get_option( 'date_format' ), clean_maintenance_ts( $step['before'] . 'T00:00' ), wp_timezone() )
			);
		}
		/* translators: %s: list of closed areas. */
		$lines[] = $closed ? sprintf( __( 'Closed: %s', 'clean-maintenance' ), implode( ', ', $closed ) ) : __( 'Nothing is closed.', 'clean-maintenance' );
	} else {
		$lines[] = __( 'The maintenance mode is over.', 'clean-maintenance' );
	}
	if ( 'open' !== $step['kind'] ) {
		$page = (int) ( $step['page'] ? $step['page'] : ( 'page' === $s['design'] ? $s['page'] : 0 ) );
		/* translators: %s: title of the maintenance page. */
		$lines[] = sprintf( __( 'Maintenance page: %s', 'clean-maintenance' ), $page ? get_the_title( $page ) : ( 'classic' === $s['design'] ? __( 'Classic design', 'clean-maintenance' ) : __( 'simple notice', 'clean-maintenance' ) ) );
	}
	return $lines;
}

/**
 * What changes from one step to the next, for people.
 *
 * @param array|null $a Step before (null: nothing closed).
 * @param array      $b Step after.
 * @return string[] Lines.
 */
function clean_maintenance_step_change( $a, array $b ) {
	if ( ! $a || $a['kind'] !== $b['kind'] ) {
		return array( clean_maintenance_kind_label( $b['kind'] ) );
	}
	$lines = array();
	$fmt   = get_option( 'date_format' );
	$label = function ( $date ) use ( $fmt ) {
		return wp_date( $fmt, clean_maintenance_ts( $date . 'T00:00' ), wp_timezone() );
	};
	if ( 'areas' === $b['kind'] ) {
		$opens  = array_map( 'clean_maintenance_path_label', array_diff( $a['areas'], $b['areas'] ) );
		$closes = array_map( 'clean_maintenance_path_label', array_diff( $b['areas'], $a['areas'] ) );
		if ( $a['before'] !== $b['before'] ) {
			if ( '' === $a['before'] ) {
				/* translators: %s: date. */
				$closes[] = sprintf( __( 'posts before %s', 'clean-maintenance' ), $label( $b['before'] ) );
			} elseif ( '' === $b['before'] ) {
				$opens[] = __( 'all older posts', 'clean-maintenance' );
			} else {
				$range = sprintf(
					/* translators: 1: date, 2: date. */
					__( 'posts from %1$s to before %2$s', 'clean-maintenance' ),
					$label( min( $a['before'], $b['before'] ) ),
					$label( max( $a['before'], $b['before'] ) )
				);
				if ( $b['before'] < $a['before'] ) {
					$opens[] = $range;
				} else {
					$closes[] = $range;
				}
			}
		}
	} else {
		$opens  = array_map( 'clean_maintenance_path_label', array_diff( $b['open'], $a['open'] ) );
		$closes = array_map( 'clean_maintenance_path_label', array_diff( $a['open'], $b['open'] ) );
	}
	$opens  = array_filter( $opens );
	$closes = array_filter( $closes );
	if ( $opens ) {
		/* translators: %s: list of pages. */
		$lines[] = sprintf( __( 'opens: %s', 'clean-maintenance' ), implode( ', ', $opens ) );
	}
	if ( $closes ) {
		/* translators: %s: list of pages. */
		$lines[] = sprintf( __( 'closes: %s', 'clean-maintenance' ), implode( ', ', $closes ) );
	}
	if ( (int) $a['page'] !== (int) $b['page'] ) {
		$lines[] = __( 'another maintenance page', 'clean-maintenance' );
	}
	return $lines ? $lines : array( __( 'nothing changes', 'clean-maintenance' ) );
}

/**
 * "Right now": what visitors get at this moment, and when it changes next.
 *
 * @param array $raw Stored settings.
 */
function clean_maintenance_now_panel( array $raw ) {
	$s     = clean_maintenance_apply_plan( array_merge( $raw, array( 'mode' => 'plan', 'steps' => clean_maintenance_steps_from_settings( $raw ) ) ) );
	$steps = 'off' === $raw['mode'] ? array() : $s['plan_steps'];
	$i     = 'off' === $raw['mode'] ? -1 : (int) $s['plan_step'];
	$step  = $i >= 0 ? $steps[ $i ] : null;
	?>
	<div class="cm-now cm-now-<?php echo esc_attr( $step ? $step['kind'] : 'open' ); ?>">
		<p class="cm-now-label"><?php esc_html_e( 'Right now', 'clean-maintenance' ); ?></p>
		<p class="cm-now-title"><?php echo esc_html( $step ? clean_maintenance_kind_label( $step['kind'] ) : __( 'The site is open', 'clean-maintenance' ) ); ?></p>
		<?php if ( $step && 'closed' === $step['kind'] ) : ?>
			<p><?php esc_html_e( 'Visitors see the maintenance page everywhere.', 'clean-maintenance' ); ?></p>
			<?php
			$open = array_map( 'clean_maintenance_path_label', $step['open'] );
			foreach ( clean_maintenance_exception_slugs( $raw['exclude'] ) as $line => $slug ) {
				if ( 'feed' !== $line ) {
					$open[] = clean_maintenance_path_label( '/' . $line );
				}
			}
			if ( $open ) :
				?>
				<ul class="cm-now-list cm-now-open">
					<?php foreach ( array_unique( $open ) as $label ) : ?>
						<li><?php echo esc_html( $label ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		<?php elseif ( $step && 'areas' === $step['kind'] ) : ?>
			<p><?php esc_html_e( 'Visitors can use the site. These areas show the maintenance page:', 'clean-maintenance' ); ?></p>
			<ul class="cm-now-list cm-now-closed">
				<?php foreach ( $step['areas'] as $path ) : ?>
					<li><a href="<?php echo esc_url( home_url( '/' === $path ? '/' : $path . '/' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( clean_maintenance_path_label( $path ) ); ?></a></li>
				<?php endforeach; ?>
				<?php if ( '' !== $step['before'] ) : ?>
					<li>
						<?php
						$n = clean_maintenance_count_before( $step['before'] );
						echo esc_html(
							sprintf(
								/* translators: 1: number of posts, 2: date. */
								_n( '%1$s post published before %2$s – also missing in lists, search, feeds and the sitemap', '%1$s posts published before %2$s – also missing in lists, search, feeds and the sitemap', $n, 'clean-maintenance' ),
								number_format_i18n( $n ),
								wp_date( get_option( 'date_format' ), clean_maintenance_ts( $step['before'] . 'T00:00' ), wp_timezone() )
							)
						);
						?>
					</li>
				<?php endif; ?>
				<?php if ( ! $step['areas'] && '' === $step['before'] ) : ?>
					<li><?php esc_html_e( 'nothing', 'clean-maintenance' ); ?></li>
				<?php endif; ?>
			</ul>
		<?php elseif ( 'off' === $raw['mode'] ) : ?>
			<p><?php esc_html_e( 'The maintenance mode is off. Nothing is closed.', 'clean-maintenance' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Nothing is closed at the moment.', 'clean-maintenance' ); ?></p>
		<?php endif; ?>
		<?php if ( $step && 'open' !== $step['kind'] ) : ?>
			<?php $summary = clean_maintenance_step_summary( $step, $raw ); ?>
			<p class="cm-now-page"><?php echo esc_html( (string) end( $summary ) ); ?></p>
		<?php endif; ?>
		<?php if ( 'off' !== $raw['mode'] && $s['plan_next'] ) : ?>
			<p class="cm-now-next">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: date and time, 2: what changes then. */
						__( 'Next change: %1$s – %2$s', 'clean-maintenance' ),
						clean_maintenance_from_label( $steps[ $i + 1 ]['from'] ),
						implode( '; ', clean_maintenance_step_change( $step, $steps[ $i + 1 ] ) )
					)
				);
				?>
			</p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Chips to choose paths, with the paths already chosen ticked.
 *
 * @param string $name   Field name.
 * @param array  $chosen Chosen paths.
 * @param array  $paths  Path => label.
 * @param bool   $front  Offer the front page.
 */
function clean_maintenance_path_chips( $name, array $chosen, array $paths, $front ) {
	?>
	<div class="cm-chips cm-path-chips" data-name="<?php echo esc_attr( $name ); ?>">
		<?php
		foreach ( $paths as $path => $label ) :
			if ( '/' === $path && ! $front ) {
				continue;
			}
			?>
			<label class="cm-chip" title="<?php echo esc_attr( $path ); ?>"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $path ); ?>" <?php checked( in_array( $path, $chosen, true ) ); ?>><span><?php echo esc_html( $label ); ?></span></label>
		<?php endforeach; ?>
		<span class="cm-path-add">
			<input type="text" class="cm-path-input" list="cm-plan-paths" placeholder="<?php esc_attr_e( 'Other path, e.g. shop', 'clean-maintenance' ); ?>" aria-label="<?php esc_attr_e( 'Other path', 'clean-maintenance' ); ?>">
			<button type="button" class="button cm-path-button"><?php esc_html_e( 'Add', 'clean-maintenance' ); ?></button>
		</span>
	</div>
	<?php
}

/**
 * One step of the plan as a form.
 *
 * @param string $i     Index in the form (a number, or __i__ in the template).
 * @param array  $step  Clean step.
 * @param array  $ctx   From clean_maintenance_plan_context().
 * @param array  $state 'current' and/or 'past' as keys.
 */
function clean_maintenance_step_editor( $i, array $step, array $ctx, array $state = array() ) {
	$n     = 'clean_maintenance[steps][' . $i . ']';
	$kinds = array(
		'closed' => array( 'cup', clean_maintenance_kind_label( 'closed' ), __( 'Maintenance page everywhere – the pages you choose stay open.', 'clean-maintenance' ) ),
		'areas'  => array( 'key', clean_maintenance_kind_label( 'areas' ), __( 'The site is open – only the areas you choose are closed.', 'clean-maintenance' ) ),
		'open'   => array( 'power', clean_maintenance_kind_label( 'open' ), __( 'The maintenance mode ends.', 'clean-maintenance' ) ),
	);
	$class = 'cm-step cm-kind-' . $step['kind'] . ( isset( $state['current'] ) ? ' is-current' : '' ) . ( isset( $state['past'] ) ? ' is-past' : '' );
	?>
	<li class="<?php echo esc_attr( $class ); ?>" data-index="<?php echo esc_attr( $i ); ?>">
		<div class="cm-step-head">
			<span class="cm-step-dot" aria-hidden="true"></span>
			<div class="cm-step-when">
				<label class="cm-field"><span><?php esc_html_e( 'From', 'clean-maintenance' ); ?></span>
					<span><input type="datetime-local" class="cm-step-from" name="<?php echo esc_attr( $n ); ?>[from]" value="<?php echo esc_attr( $step['from'] ); ?>"><span class="cm-from-now"><?php esc_html_e( 'right away', 'clean-maintenance' ); ?></span></span>
				</label>
				<div class="cm-when-chips">
					<button type="button" class="cm-when-chip cm-when-now" data-when=""><?php esc_html_e( 'Right away', 'clean-maintenance' ); ?></button>
					<?php foreach ( $ctx['when'] as $w ) : ?>
						<button type="button" class="cm-when-chip" data-when="<?php echo esc_attr( $w[1] ); ?>"><?php echo esc_html( $w[0] ); ?></button>
					<?php endforeach; ?>
				</div>
			</div>
			<?php if ( isset( $state['current'] ) ) : ?>
				<span class="cm-step-badge"><?php esc_html_e( 'applies now', 'clean-maintenance' ); ?></span>
			<?php elseif ( isset( $state['past'] ) ) : ?>
				<span class="cm-step-badge is-past"><?php esc_html_e( 'over', 'clean-maintenance' ); ?></span>
			<?php endif; ?>
			<button type="button" class="button-link cm-step-remove" aria-label="<?php esc_attr_e( 'Remove step', 'clean-maintenance' ); ?>"><?php esc_html_e( 'Remove', 'clean-maintenance' ); ?></button>
		</div>

		<fieldset class="cm-tiles cm-tiles-3 cm-step-kinds">
			<legend class="screen-reader-text"><?php esc_html_e( 'What applies then?', 'clean-maintenance' ); ?></legend>
			<?php foreach ( $kinds as $v => $m ) : ?>
				<label class="cm-tile cm-tile-small">
					<input type="radio" class="cm-step-kind" name="<?php echo esc_attr( $n ); ?>[kind]" value="<?php echo esc_attr( $v ); ?>" <?php checked( $step['kind'], $v ); ?>>
					<span class="cm-tile-ico"><?php echo clean_maintenance_icon( $m[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<span class="cm-tile-title"><?php echo esc_html( $m[1] ); ?></span>
					<span class="cm-tile-text"><?php echo esc_html( $m[2] ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>

		<div class="cm-step-panel cm-for-areas">
			<p class="cm-field"><span><?php esc_html_e( 'Closed areas', 'clean-maintenance' ); ?></span></p>
			<?php clean_maintenance_path_chips( $n . '[areas]', $step['areas'], $ctx['paths'], true ); ?>
			<label class="cm-field cm-before"><span><?php esc_html_e( 'Older posts', 'clean-maintenance' ); ?></span>
				<select name="<?php echo esc_attr( $n ); ?>[before]">
					<option value=""><?php esc_html_e( 'All posts open', 'clean-maintenance' ); ?></option>
					<?php foreach ( $ctx['years'] as $date => $label ) : ?>
						<option value="<?php echo esc_attr( $date ); ?>" <?php selected( $step['before'], $date ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<p class="cm-help"><?php esc_html_e( 'A page closes with everything below it. Closed posts also disappear from lists, search, archives, feeds and the sitemap.', 'clean-maintenance' ); ?></p>
		</div>

		<div class="cm-step-panel cm-for-closed">
			<p class="cm-field"><span><?php esc_html_e( 'Stay open', 'clean-maintenance' ); ?></span></p>
			<?php clean_maintenance_path_chips( $n . '[open]', $step['open'], $ctx['paths'], false ); ?>
			<p class="cm-help"><?php esc_html_e( 'In addition to the exceptions under “Access”, which always apply.', 'clean-maintenance' ); ?></p>
		</div>

		<div class="cm-step-panel cm-for-closed cm-for-areas">
			<label class="cm-field"><span><?php esc_html_e( 'Maintenance page', 'clean-maintenance' ); ?></span>
				<select name="<?php echo esc_attr( $n ); ?>[page]">
					<option value="0"><?php esc_html_e( 'As under “Appearance”', 'clean-maintenance' ); ?></option>
					<?php foreach ( $ctx['pages'] as $p ) : ?>
						<option value="<?php echo (int) $p->ID; ?>" <?php selected( (int) $step['page'], (int) $p->ID ); ?>><?php echo esc_html( ( $p->post_title ? $p->post_title : '#' . $p->ID ) . ( 'publish' !== $p->post_status ? ' (' . $p->post_status . ')' : '' ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
	</li>
	<?php
}

/**
 * The card "Status": off or a plan, what applies right now, and the steps.
 *
 * @param array $raw Stored settings.
 */
function clean_maintenance_plan_card( array $raw ) {
	$steps = clean_maintenance_steps_from_settings( $raw );
	if ( ! $steps ) {
		$steps = array(
			array(
				'from'   => '',
				'kind'   => 'closed',
				'areas'  => array(),
				'before' => '',
				'open'   => array(),
				'page'   => 0,
			),
		);
	}
	$ctx  = clean_maintenance_plan_context( $steps );
	$now  = clean_maintenance_step_index( $steps );
	$on   = 'off' !== $raw['mode'];
	$blank = array(
		'from'   => '',
		'kind'   => 'open',
		'areas'  => array(),
		'before' => '',
		'open'   => array(),
		'page'   => 0,
	);
	?>
	<section class="cm-card" id="cm-sec-status">
		<h2><?php echo clean_maintenance_icon( 'power' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php esc_html_e( 'Status', 'clean-maintenance' ); ?></h2>

		<?php clean_maintenance_now_panel( $raw ); ?>

		<fieldset class="cm-tiles cm-tiles-2 cm-sub">
			<legend class="screen-reader-text"><?php esc_html_e( 'Mode', 'clean-maintenance' ); ?></legend>
			<label class="cm-tile cm-tile-off">
				<input type="radio" name="clean_maintenance[mode]" value="off" <?php checked( ! $on ); ?>>
				<span class="cm-tile-ico"><?php echo clean_maintenance_icon( 'power' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<span class="cm-tile-title"><?php esc_html_e( 'Off', 'clean-maintenance' ); ?></span>
				<span class="cm-tile-text"><?php esc_html_e( 'Visitors see the normal site. The plan below is kept.', 'clean-maintenance' ); ?></span>
			</label>
			<label class="cm-tile cm-tile-plan">
				<input type="radio" name="clean_maintenance[mode]" value="plan" <?php checked( $on ); ?>>
				<span class="cm-tile-ico"><?php echo clean_maintenance_icon( 'calendar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<span class="cm-tile-title"><?php esc_html_e( 'On, as planned', 'clean-maintenance' ); ?></span>
				<span class="cm-tile-text"><?php esc_html_e( 'The steps below apply one after another, each from its moment.', 'clean-maintenance' ); ?></span>
			</label>
		</fieldset>

		<div class="cm-plan cm-sub">
			<p class="cm-field"><span><?php esc_html_e( 'Plan', 'clean-maintenance' ); ?></span></p>
			<ol class="cm-steps" data-next="<?php echo count( $steps ); ?>">
				<?php
				foreach ( $steps as $k => $step ) {
					$state = array();
					if ( $on && $k === $now ) {
						$state['current'] = 1;
					} elseif ( $on && $k < $now ) {
						$state['past'] = 1;
					}
					clean_maintenance_step_editor( (string) $k, $step, $ctx, $state );
				}
				?>
			</ol>
			<div class="cm-step-add">
				<span><?php esc_html_e( 'Add a step:', 'clean-maintenance' ); ?></span>
				<button type="button" class="button cm-add-step" data-kind="closed"><?php echo esc_html( clean_maintenance_kind_label( 'closed' ) ); ?></button>
				<button type="button" class="button cm-add-step" data-kind="areas"><?php echo esc_html( clean_maintenance_kind_label( 'areas' ) ); ?></button>
				<button type="button" class="button cm-add-step" data-kind="open"><?php echo esc_html( clean_maintenance_kind_label( 'open' ) ); ?></button>
			</div>
			<p class="cm-help">
				<?php
				/* translators: %s: time zone of the site, e.g. Europe/Berlin. */
				echo esc_html( sprintf( __( 'Each step applies from its moment until the next one starts (time zone of the site: %s). Only the first step may start right away. A step that is over can be removed.', 'clean-maintenance' ), wp_timezone_string() ) );
				?>
			</p>
			<template id="cm-step-template"><?php clean_maintenance_step_editor( '__i__', $blank, $ctx ); ?></template>
			<datalist id="cm-plan-paths">
				<?php foreach ( (array) get_pages( array( 'post_status' => 'publish', 'number' => 300 ) ) as $p ) : ?>
					<option value="<?php echo esc_attr( get_page_uri( $p ) ); ?>"><?php echo esc_html( $p->post_title ); ?></option>
				<?php endforeach; ?>
			</datalist>
		</div>
	</section>
	<?php
}
