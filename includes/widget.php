<?php
/**
 * Dashboard widget of a site: status, quick switch, maintenance page and design – the
 * everyday settings without leaving the dashboard.
 *
 * @package CleanMaintenance
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'wp_dashboard_setup',
	function () {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'clean_maintenance_site', __( 'Maintenance mode', 'clean-maintenance' ), 'clean_maintenance_site_widget' );
		}
	}
);

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( 'index.php' === $hook && ! is_network_admin() && current_user_can( 'manage_options' ) ) {
			wp_enqueue_style( 'clean-maintenance-admin', plugins_url( 'assets/admin.css', CLEAN_MAINTENANCE_FILE ), array(), clean_maintenance_asset_ver( 'admin.css' ) );
			wp_enqueue_script( 'clean-maintenance-widget', plugins_url( 'assets/admin.js', CLEAN_MAINTENANCE_FILE ), array( 'jquery' ), clean_maintenance_asset_ver( 'admin.js' ), true );
			wp_localize_script(
				'clean-maintenance-widget',
				'cleanMaintenance',
				array_merge(
					clean_maintenance_ajax_data( 'clean_maintenance_widget' ),
					array(
						'pages'     => rest_url( 'wp/v2/pages' ),
						'restNonce' => wp_create_nonce( 'wp_rest' ),
						'search'    => __( 'Search pages …', 'clean-maintenance' ),
						'none'      => __( 'No page found.', 'clean-maintenance' ),
						'simple'    => __( '– simple notice with the site title –', 'clean-maintenance' ),
						'recent'    => __( 'Recently edited', 'clean-maintenance' ),
						'states'    => array(
							'draft'   => __( 'Draft', 'clean-maintenance' ),
							'private' => __( 'Private', 'clean-maintenance' ),
							'pending' => __( 'Pending', 'clean-maintenance' ),
							'future'  => __( 'Scheduled', 'clean-maintenance' ),
						),
					)
				)
			);
		}
	}
);

/**
 * The status pill of the current site and, while maintenance is on, what it shows.
 *
 * @return string HTML.
 */
function clean_maintenance_widget_pill() {
	$s      = clean_maintenance_settings();
	$status = clean_maintenance_status( $s );
	$html   = '<p class="cm-pill' . ( $status[0] ? ' is-active' : '' ) . ' cm-state-' . esc_attr( $status[2] ) . '"><span class="cm-dot" aria-hidden="true"></span>' . esc_html( $status[1] ) . '</p>';
	if ( $status[0] ) {
		ob_start();
		clean_maintenance_page_links_html( clean_maintenance_page_links( $s ), 'classic' === $s['design'] ? 'type' : 'page' );
		$html .= '<p class="cm-site-shows cm-widget-shows">' . ob_get_clean() . '</p>';
	}
	return '<div class="cm-widget-state">' . $html . '</div>';
}

/**
 * Saves what the widget shows, keeping all other settings.
 *
 * @param array $p Unslashed form data.
 */
function clean_maintenance_widget_apply( array $p ) {
	$s = clean_maintenance_raw_settings(); // Stored values: the plan stays a plan.
	foreach ( array( 'mode', 'start', 'end', 'design', 'page', 'c_heading', 'c_text' ) as $key ) {
		if ( isset( $p[ $key ] ) ) {
			$s[ $key ] = $p[ $key ];
		}
	}
	update_option( 'clean_maintenance', clean_maintenance_sanitize( $s ) );
}

/**
 * The widget.
 */
function clean_maintenance_site_widget() {
	$s      = clean_maintenance_raw_settings();
	$pages  = get_pages(
		array(
			'post_status' => array( 'publish', 'private', 'draft' ),
			'sort_column' => 'post_title',
		)
	);
	$saved  = isset( $_GET['cm-widget'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice.
	$modes  = array(
		'off'       => __( 'Off', 'clean-maintenance' ),
		'on'        => __( 'On', 'clean-maintenance' ),
		'scheduled' => __( 'Scheduled', 'clean-maintenance' ),
	);
	if ( 'plan' === $s['mode'] ) {
		$modes = array(
			'off'  => __( 'Off', 'clean-maintenance' ),
			'plan' => __( 'Plan', 'clean-maintenance' ),
		);
	}
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cm-widget cm-site-widget">
		<?php wp_nonce_field( 'clean_maintenance_widget' ); ?>
		<input type="hidden" name="action" value="clean_maintenance_widget">
		<?php echo clean_maintenance_widget_pill(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
		<?php if ( $saved ) : ?>
			<p class="cm-widget-saved"><?php esc_html_e( 'Saved.', 'clean-maintenance' ); ?></p>
		<?php endif; ?>

		<fieldset class="cm-segment cm-widget-modes">
			<legend class="screen-reader-text"><?php esc_html_e( 'Mode', 'clean-maintenance' ); ?></legend>
			<?php foreach ( $modes as $v => $label ) : ?>
				<label><input type="radio" name="mode" value="<?php echo esc_attr( $v ); ?>" <?php checked( $s['mode'], $v ); ?>><span><?php echo esc_html( $label ); ?></span></label>
			<?php endforeach; ?>
		</fieldset>
		<div class="cm-row cm-widget-when">
			<label class="cm-field"><span><?php esc_html_e( 'Start', 'clean-maintenance' ); ?></span><input type="datetime-local" name="start" value="<?php echo esc_attr( $s['start'] ); ?>"></label>
			<label class="cm-field"><span><?php esc_html_e( 'End', 'clean-maintenance' ); ?></span><input type="datetime-local" name="end" value="<?php echo esc_attr( $s['end'] ); ?>"></label>
		</div>

		<fieldset class="cm-segment cm-widget-design">
			<legend class="screen-reader-text"><?php esc_html_e( 'Design', 'clean-maintenance' ); ?></legend>
			<label><input type="radio" name="design" value="page" <?php checked( $s['design'], 'page' ); ?>><span><?php esc_html_e( 'Page from WordPress', 'clean-maintenance' ); ?></span></label>
			<label><input type="radio" name="design" value="classic" <?php checked( $s['design'], 'classic' ); ?>><span><?php esc_html_e( 'Classic', 'clean-maintenance' ); ?></span></label>
		</fieldset>
		<div class="cm-widget-page cm-page-picker">
			<label class="cm-field" for="cm-widget-page"><span><?php esc_html_e( 'Maintenance page', 'clean-maintenance' ); ?></span></label>
			<?php // With JavaScript the list becomes a search; without it this list is used. ?>
			<select id="cm-widget-page" name="page">
				<option value="0"><?php esc_html_e( '– simple notice with the site title –', 'clean-maintenance' ); ?></option>
				<?php foreach ( $pages as $p ) : ?>
					<?php $state = 'publish' === $p->post_status ? '' : ' (' . get_post_status_object( $p->post_status )->label . ')'; ?>
					<option value="<?php echo esc_attr( (string) $p->ID ); ?>" <?php selected( (int) $s['page'], $p->ID ); ?>><?php echo esc_html( get_the_title( $p ) . $state ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="cm-widget-classic">
			<label class="cm-field"><span><?php esc_html_e( 'Heading', 'clean-maintenance' ); ?></span><input type="text" name="c_heading" value="<?php echo esc_attr( $s['c_heading'] ); ?>" class="widefat"></label>
			<label class="cm-field"><span><?php esc_html_e( 'Text', 'clean-maintenance' ); ?></span><textarea name="c_text" rows="2" class="widefat"><?php echo esc_textarea( $s['c_text'] ); ?></textarea></label>
		</div>

		<p class="cm-widget-actions">
			<?php submit_button( __( 'Save', 'clean-maintenance' ), 'primary', 'submit', false ); ?>
			<a href="<?php echo esc_url( add_query_arg( 'cm-preview', '1', home_url( '/' ) ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'clean-maintenance' ); ?></a>
			<a href="<?php echo esc_url( admin_url( 'options-general.php?page=clean-maintenance' ) ); ?>"><?php esc_html_e( 'All settings', 'clean-maintenance' ); ?></a>
		</p>
	</form>
	<?php
}

add_action(
	'admin_post_clean_maintenance_widget',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'clean-maintenance' ) );
		}
		check_admin_referer( 'clean_maintenance_widget' );
		clean_maintenance_widget_apply( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Everything goes through clean_maintenance_sanitize().
		wp_safe_redirect( add_query_arg( 'cm-widget', '1', admin_url( 'index.php' ) ) . '#clean_maintenance_site' );
		exit;
	}
);

// The same without reloading the dashboard.
add_action(
	'wp_ajax_clean_maintenance_widget_save',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'clean_maintenance_widget' );
		clean_maintenance_widget_apply( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Everything goes through clean_maintenance_sanitize().
		wp_send_json_success(
			array(
				'pill'   => clean_maintenance_widget_pill(),
				'active' => clean_maintenance_is_active( clean_maintenance_settings() ),
			)
		);
	}
);
