<?php
/**
 * Plugin Name:       Multi-Bank Debt & Payment Tracker
 * Plugin URI:        https://github.com/maulinrozia/loan_calculator
 * Description:       Self-hosted multi-bank debt payoff calculator, Avalanche allocator, trap detector, and versioned audit log backed by your own WordPress SQL database. Nothing leaves your server.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Maulin Rozia & Contributors
 * Author URI:        https://github.com/maulinrozia
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       multi-bank-debt-tracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MBDT_VERSION', '1.0.0' );
define( 'MBDT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Create WordPress SQL tables on plugin activation.
 */
function mbdt_activate_plugin() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset_collate = $wpdb->get_charset_collate();
	$state_table     = $wpdb->prefix . 'mbdt_state';
	$versions_table  = $wpdb->prefix . 'mbdt_versions';

	$sql_state = "CREATE TABLE {$state_table} (
		user_id BIGINT(20) UNSIGNED NOT NULL,
		payload LONGTEXT NOT NULL,
		updated_at DATETIME NOT NULL,
		PRIMARY KEY  (user_id)
	) {$charset_collate};";

	$sql_versions = "CREATE TABLE {$versions_table} (
		id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		user_id BIGINT(20) UNSIGNED NOT NULL,
		payload LONGTEXT NOT NULL,
		source VARCHAR(32) NOT NULL DEFAULT 'manual',
		note VARCHAR(255) NOT NULL DEFAULT '',
		account_count INT(11) NOT NULL DEFAULT 0,
		history_count INT(11) NOT NULL DEFAULT 0,
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		KEY user_created (user_id, created_at)
	) {$charset_collate};";

	dbDelta( $sql_state );
	dbDelta( $sql_versions );
}
register_activation_hook( __FILE__, 'mbdt_activate_plugin' );

/**
 * Ensure tables exist if plugin was updated without reactivation.
 */
function mbdt_maybe_create_tables() {
	global $wpdb;
	$state_table = $wpdb->prefix . 'mbdt_state';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $state_table ) ) !== $state_table ) {
		mbdt_activate_plugin();
	}
}

/**
 * Permission callback: logged-in WordPress users only (personal SQL isolation per user_id).
 */
function mbdt_rest_permission() {
	return is_user_logged_in() && current_user_can( 'read' );
}

/**
 * Register REST API routes under /wp-json/mbdt/v1/.
 */
function mbdt_register_rest_routes() {
	register_rest_route(
		'mbdt/v1',
		'/state',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'mbdt_rest_get_state',
				'permission_callback' => 'mbdt_rest_permission',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'mbdt_rest_post_state',
				'permission_callback' => 'mbdt_rest_permission',
			),
		)
	);

	register_rest_route(
		'mbdt/v1',
		'/versions',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'mbdt_rest_get_versions',
				'permission_callback' => 'mbdt_rest_permission',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'mbdt_rest_restore_version',
				'permission_callback' => 'mbdt_rest_permission',
			),
		)
	);
}
add_action( 'rest_api_init', 'mbdt_register_rest_routes' );

/**
 * GET /wp-json/mbdt/v1/state
 */
function mbdt_rest_get_state() {
	global $wpdb;
	mbdt_maybe_create_tables();

	$user_id     = get_current_user_id();
	$state_table = $wpdb->prefix . 'mbdt_state';

	$payload = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT payload FROM {$state_table} WHERE user_id = %d",
			$user_id
		)
	);

	if ( empty( $payload ) ) {
		return new WP_REST_Response( new stdClass(), 200 );
	}

	$decoded = json_decode( $payload, true );
	if ( ! is_array( $decoded ) ) {
		return new WP_REST_Response( new stdClass(), 200 );
	}

	return new WP_REST_Response( $decoded, 200 );
}

/**
 * POST /wp-json/mbdt/v1/state
 */
function mbdt_rest_post_state( WP_REST_Request $request ) {
	global $wpdb;
	mbdt_maybe_create_tables();

	$parsed = $request->get_json_params();
	if ( ! is_array( $parsed ) ) {
		return new WP_REST_Response( array( 'error' => 'Invalid JSON payload' ), 400 );
	}

	$user_id        = get_current_user_id();
	$now_iso        = gmdate( 'c' );
	$now_mysql      = current_time( 'mysql', true );
	$source         = isset( $parsed['source'] ) && is_string( $parsed['source'] ) ? sanitize_key( $parsed['source'] ) : 'auto-sync';
	$note           = isset( $parsed['versionNote'] ) && is_string( $parsed['versionNote'] ) ? sanitize_text_field( substr( $parsed['versionNote'], 0, 255 ) ) : '';
	$accounts       = isset( $parsed['accounts'] ) && is_array( $parsed['accounts'] ) ? $parsed['accounts'] : array();
	$payment_hist   = isset( $parsed['paymentHistory'] ) && is_array( $parsed['paymentHistory'] ) ? $parsed['paymentHistory'] : array();
	$account_count  = count( $accounts );
	$history_count  = count( $payment_hist );

	$state_obj = array(
		'accounts'        => $accounts,
		'paymentHistory'  => $payment_hist,
		'primeRate'       => isset( $parsed['primeRate'] ) ? floatval( $parsed['primeRate'] ) : 4.70,
		'displayCurrency' => isset( $parsed['displayCurrency'] ) ? sanitize_text_field( $parsed['displayCurrency'] ) : 'CAD',
		'updatedAt'       => isset( $parsed['updatedAt'] ) && is_string( $parsed['updatedAt'] ) ? $parsed['updatedAt'] : $now_iso,
	);

	if ( ! empty( $parsed['credentials'] ) && is_array( $parsed['credentials'] ) && ! empty( $parsed['credentials']['username'] ) && ! empty( $parsed['credentials']['password'] ) ) {
		$state_obj['credentials'] = array(
			'username'     => sanitize_text_field( $parsed['credentials']['username'] ),
			'password'     => (string) $parsed['credentials']['password'],
			'isCustomized' => ! empty( $parsed['credentials']['isCustomized'] ),
		);
	}

	$state_payload  = wp_json_encode( $state_obj );
	$state_table    = $wpdb->prefix . 'mbdt_state';
	$versions_table = $wpdb->prefix . 'mbdt_versions';

	$wpdb->replace(
		$state_table,
		array(
			'user_id'    => $user_id,
			'payload'    => $state_payload,
			'updated_at' => $now_mysql,
		),
		array( '%d', '%s', '%s' )
	);

	$force_sources  = array( 'import', 'manual', 'restore', 'reset', 'security' );
	$create_version = in_array( $source, $force_sources, true );

	if ( ! $create_version ) {
		$latest_created = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT created_at FROM {$versions_table} WHERE user_id = %d ORDER BY id DESC LIMIT 1",
				$user_id
			)
		);
		if ( ! $latest_created || ( time() - strtotime( $latest_created . ' UTC' ) ) >= 300 ) {
			$create_version = true;
		}
	}

	if ( $create_version ) {
		$wpdb->insert(
			$versions_table,
			array(
				'user_id'       => $user_id,
				'payload'       => $state_payload,
				'source'        => $source,
				'note'          => $note,
				'account_count' => $account_count,
				'history_count' => $history_count,
				'created_at'    => $now_mysql,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%d', '%s' )
		);

		$old_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$versions_table} WHERE user_id = %d ORDER BY id DESC LIMIT 18446744073709551615 OFFSET 50",
				$user_id
			)
		);
		if ( ! empty( $old_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $old_ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$versions_table} WHERE id IN ({$placeholders})", $old_ids ) );
		}
	}

	return new WP_REST_Response(
		array(
			'ok'             => true,
			'updatedAt'      => $now_iso,
			'versionCreated' => $create_version,
		),
		200
	);
}

/**
 * GET /wp-json/mbdt/v1/versions
 */
function mbdt_rest_get_versions() {
	global $wpdb;
	mbdt_maybe_create_tables();

	$user_id        = get_current_user_id();
	$versions_table = $wpdb->prefix . 'mbdt_versions';

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, source, note, account_count, history_count, created_at FROM {$versions_table} WHERE user_id = %d ORDER BY id DESC LIMIT 50",
			$user_id
		),
		ARRAY_A
	);

	$versions = array_map(
		function ( $row ) {
			return array(
				'id'            => (int) $row['id'],
				'source'        => $row['source'],
				'note'          => $row['note'],
				'account_count' => (int) $row['account_count'],
				'history_count' => (int) $row['history_count'],
				'created_at'    => gmdate( 'c', strtotime( $row['created_at'] . ' UTC' ) ),
			);
		},
		$rows ? $rows : array()
	);

	return new WP_REST_Response( array( 'versions' => $versions ), 200 );
}

/**
 * POST /wp-json/mbdt/v1/versions (restore snapshot)
 */
function mbdt_rest_restore_version( WP_REST_Request $request ) {
	global $wpdb;
	mbdt_maybe_create_tables();

	$parsed     = $request->get_json_params();
	$version_id = isset( $parsed['versionId'] ) ? absint( $parsed['versionId'] ) : 0;
	if ( ! $version_id ) {
		return new WP_REST_Response( array( 'error' => 'versionId is required' ), 400 );
	}

	$user_id        = get_current_user_id();
	$state_table    = $wpdb->prefix . 'mbdt_state';
	$versions_table = $wpdb->prefix . 'mbdt_versions';

	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT id, payload, account_count, history_count FROM {$versions_table} WHERE id = %d AND user_id = %d",
			$version_id,
			$user_id
		),
		ARRAY_A
	);

	if ( ! $row ) {
		return new WP_REST_Response( array( 'error' => 'Version not found' ), 404 );
	}

	$now_iso   = gmdate( 'c' );
	$now_mysql = current_time( 'mysql', true );

	$wpdb->replace(
		$state_table,
		array(
			'user_id'    => $user_id,
			'payload'    => $row['payload'],
			'updated_at' => $now_mysql,
		),
		array( '%d', '%s', '%s' )
	);

	$wpdb->insert(
		$versions_table,
		array(
			'user_id'       => $user_id,
			'payload'       => $row['payload'],
			'source'        => 'restore',
			'note'          => 'Restored from v' . $row['id'],
			'account_count' => (int) $row['account_count'],
			'history_count' => (int) $row['history_count'],
			'created_at'    => $now_mysql,
		),
		array( '%d', '%s', '%s', '%s', '%d', '%d', '%s' )
	);

	return new WP_REST_Response(
		array(
			'ok'        => true,
			'updatedAt' => $now_iso,
			'payload'   => json_decode( $row['payload'], true ),
		),
		200
	);
}

/**
 * Add WordPress Admin menu page.
 */
function mbdt_register_admin_menu() {
	add_menu_page(
		__( 'Debt Tracker', 'multi-bank-debt-tracker' ),
		__( 'Debt Tracker', 'multi-bank-debt-tracker' ),
		'read',
		'multi-bank-debt-tracker',
		'mbdt_render_admin_page',
		'dashicons-chart-line',
		30
	);
}
add_action( 'admin_menu', 'mbdt_register_admin_menu' );

/**
 * Build isolated app iframe HTML.
 */
function mbdt_get_iframe_html( $height = 'calc(100vh - 95px)' ) {
	$app_url = wp_nonce_url(
		admin_url( 'admin-ajax.php?action=mbdt_render_app' ),
		'mbdt_render_app'
	);
	return sprintf(
		'<iframe src="%s" style="width:100%%;height:%s;min-height:760px;border:0;border-radius:12px;background:#f8fafc;" title="%s"></iframe>',
		esc_url( $app_url ),
		esc_attr( $height ),
		esc_attr__( 'Multi-Bank Debt & Payment Tracker', 'multi-bank-debt-tracker' )
	);
}

/**
 * Render WordPress Admin page.
 */
function mbdt_render_admin_page() {
	if ( ! is_user_logged_in() ) {
		return;
	}
	echo '<div class="wrap" style="margin:12px 16px 0 0;">';
	echo mbdt_get_iframe_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '</div>';
}

/**
 * Shortcode [debt_tracker] for private logged-in WordPress pages.
 */
function mbdt_shortcode_handler() {
	if ( ! is_user_logged_in() ) {
		return '<p>' . esc_html__( 'Please log in to WordPress to access your private Debt Tracker.', 'multi-bank-debt-tracker' ) . '</p>';
	}
	return mbdt_get_iframe_html( '860px' );
}
add_shortcode( 'debt_tracker', 'mbdt_shortcode_handler' );

/**
 * Serve standalone app HTML with injected WordPress REST API config & nonce.
 */
function mbdt_ajax_render_app() {
	if ( ! is_user_logged_in() || ! check_ajax_referer( 'mbdt_render_app', '_wpnonce', false ) ) {
		wp_die( esc_html__( 'Unauthorized.', 'multi-bank-debt-tracker' ), 403 );
	}

	$app_file = MBDT_PLUGIN_DIR . 'assets/app.html';
	if ( ! file_exists( $app_file ) ) {
		wp_die( esc_html__( 'App template not found.', 'multi-bank-debt-tracker' ), 500 );
	}

	$html   = file_get_contents( $app_file );
	$config = array(
		'baseUrl'   => untrailingslashit( rest_url( 'mbdt/v1' ) ),
		'nonce'     => wp_create_nonce( 'wp_rest' ),
		'syncLabel' => 'WordPress SQL Synced',
	);

	$inject = '<script>window.MBDT_API_CONFIG = ' . wp_json_encode( $config ) . ';</script>' . "\n</head>";
	$html   = str_replace( '</head>', $inject, $html );

	header( 'Content-Type: text/html; charset=utf-8' );
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit;
}
add_action( 'wp_ajax_mbdt_render_app', 'mbdt_ajax_render_app' );
