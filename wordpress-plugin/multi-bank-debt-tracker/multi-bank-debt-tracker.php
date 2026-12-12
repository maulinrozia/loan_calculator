<?php
/**
 * Plugin Name:       Multi-Bank Debt & Payment Tracker
 * Plugin URI:        https://github.com/maulinrozia/loan_calculator
 * Description:       Self-hosted multi-bank debt payoff calculator, Avalanche allocator, trap detector, and versioned audit log backed by your own WordPress SQL database. Tied to your WordPress login with per-user private workspaces, sharing, and AI Agent token access. Nothing leaves your server.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Maulin Rozia
 * Author URI:        https://github.com/maulinrozia
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       multi-bank-debt-payment-tracker
 * GitHub Plugin URI: https://github.com/maulinrozia/loan_calculator
 * Primary Branch:    main
 * Release Asset:     true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MBDT_VERSION', '1.0.0' );
define( 'MBDT_DB_VERSION', '1.2.0' );
define( 'MBDT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

if ( is_admin() && file_exists( MBDT_PLUGIN_DIR . 'includes/class-mbdt-github-updater.php' ) ) {
	require_once MBDT_PLUGIN_DIR . 'includes/class-mbdt-github-updater.php';
	new MBDT_GitHub_Updater( __FILE__, MBDT_VERSION );
}

/**
 * Create WordPress SQL tables on plugin activation.
 */
function mbdt_activate_plugin() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset_collate = $wpdb->get_charset_collate();
	$state_table     = $wpdb->prefix . 'mbdt_state';
	$versions_table  = $wpdb->prefix . 'mbdt_versions';
	$shares_table    = $wpdb->prefix . 'mbdt_shares';
	$tokens_table    = $wpdb->prefix . 'mbdt_agent_tokens';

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

	$sql_shares = "CREATE TABLE {$shares_table} (
		id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		owner_user_id BIGINT(20) UNSIGNED NOT NULL,
		shared_with_user_id BIGINT(20) UNSIGNED NOT NULL,
		permission VARCHAR(16) NOT NULL DEFAULT 'edit',
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY owner_target (owner_user_id, shared_with_user_id),
		KEY shared_target (shared_with_user_id)
	) {$charset_collate};";

	$sql_tokens = "CREATE TABLE {$tokens_table} (
		id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		user_id BIGINT(20) UNSIGNED NOT NULL,
		label VARCHAR(100) NOT NULL,
		token_hash CHAR(64) NOT NULL,
		token_prefix VARCHAR(16) NOT NULL,
		scope VARCHAR(16) NOT NULL DEFAULT 'write',
		expires_at DATETIME NULL DEFAULT NULL,
		last_used_at DATETIME NULL DEFAULT NULL,
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY token_hash (token_hash),
		KEY user_id (user_id)
	) {$charset_collate};";

	dbDelta( $sql_state );
	dbDelta( $sql_versions );
	dbDelta( $sql_shares );
	dbDelta( $sql_tokens );
	update_option( 'mbdt_db_version', MBDT_DB_VERSION );
}
register_activation_hook( __FILE__, 'mbdt_activate_plugin' );

/**
 * Ensure tables exist if plugin was updated without reactivation.
 */
function mbdt_maybe_create_tables() {
	if ( get_option( 'mbdt_db_version' ) !== MBDT_DB_VERSION ) {
		mbdt_activate_plugin();
	}
}

/**
 * Recursively sanitize nested JSON arrays/objects from REST requests.
 *
 * @param mixed $data Raw decoded JSON value.
 * @return mixed Sanitized value.
 */
function mbdt_sanitize_recursive( $data ) {
	if ( is_array( $data ) ) {
		$clean = array();
		foreach ( $data as $key => $value ) {
			$clean_key           = is_int( $key ) ? $key : sanitize_text_field( (string) $key );
			$clean[ $clean_key ] = mbdt_sanitize_recursive( $value );
		}
		return $clean;
	}
	if ( is_bool( $data ) || is_int( $data ) || is_float( $data ) || is_null( $data ) ) {
		return $data;
	}
	return sanitize_textarea_field( (string) $data );
}

/**
 * Resolve and authorize target workspace ID for the logged-in WordPress user.
 *
 * @param int  $requested_id Target workspace owner user ID (0 = own workspace).
 * @param bool $require_edit Whether write access is required.
 * @return array|WP_Error
 */
function mbdt_resolve_workspace( $requested_id = 0, $require_edit = false ) {
	global $wpdb;
	mbdt_maybe_create_tables();

	$current_user_id = get_current_user_id();
	$target_id       = absint( $requested_id );
	if ( 0 === $target_id || $target_id === $current_user_id ) {
		return array(
			'workspace_id' => $current_user_id,
			'permission'   => 'owner',
		);
	}

	$shares_table = $wpdb->prefix . 'mbdt_shares';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$permission = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT permission FROM {$shares_table} WHERE owner_user_id = %d AND shared_with_user_id = %d",
			$target_id,
			$current_user_id
		)
	);

	if ( empty( $permission ) ) {
		return new WP_Error(
			'mbdt_forbidden',
			__( 'You do not have access to this workspace.', 'multi-bank-debt-payment-tracker' ),
			array( 'status' => 403 )
		);
	}

	if ( $require_edit && 'edit' !== $permission ) {
		return new WP_Error(
			'mbdt_read_only',
			__( 'This shared workspace is view-only.', 'multi-bank-debt-payment-tracker' ),
			array( 'status' => 403 )
		);
	}

	return array(
		'workspace_id' => $target_id,
		'permission'   => $permission,
	);
}

/**
 * Extract Bearer or X-MBDT-Agent-Token from REST request and validate against hashed tokens.
 * Works even when the WordPress user is logged out.
 *
 * @param WP_REST_Request $request       Incoming request.
 * @param bool            $require_write Whether write scope is required.
 * @return array|WP_Error
 */
function mbdt_authenticate_agent_token( WP_REST_Request $request, $require_write = false ) {
	global $wpdb;
	mbdt_maybe_create_tables();

	$raw_token = '';
	$auth      = $request->get_header( 'authorization' );
	if ( is_string( $auth ) && preg_match( '/^\s*Bearer\s+(.+)\s*$/i', $auth, $m ) ) {
		$raw_token = trim( $m[1] );
	}
	if ( '' === $raw_token ) {
		$alt = $request->get_header( 'x-mbdt-agent-token' );
		if ( is_string( $alt ) ) {
			$raw_token = trim( $alt );
		}
	}

	if ( '' === $raw_token ) {
		return new WP_Error(
			'mbdt_missing_token',
			__( 'Missing AI Agent Bearer token.', 'multi-bank-debt-payment-tracker' ),
			array( 'status' => 401 )
		);
	}

	$token_hash   = hash( 'sha256', $raw_token );
	$tokens_table = $wpdb->prefix . 'mbdt_agent_tokens';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT id, user_id, token_hash, scope, expires_at FROM {$tokens_table} WHERE token_hash = %s LIMIT 1",
			$token_hash
		),
		ARRAY_A
	);

	if ( ! $row || ! hash_equals( $row['token_hash'], $token_hash ) ) {
		return new WP_Error(
			'mbdt_invalid_token',
			__( 'Invalid or revoked AI Agent token.', 'multi-bank-debt-payment-tracker' ),
			array( 'status' => 401 )
		);
	}

	if ( ! empty( $row['expires_at'] ) && strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
		return new WP_Error(
			'mbdt_expired_token',
			__( 'AI Agent token has expired.', 'multi-bank-debt-payment-tracker' ),
			array( 'status' => 401 )
		);
	}

	if ( $require_write && 'write' !== $row['scope'] ) {
		return new WP_Error(
			'mbdt_read_only_token',
			__( 'This AI Agent token has read-only scope.', 'multi-bank-debt-payment-tracker' ),
			array( 'status' => 403 )
		);
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->update(
		$tokens_table,
		array( 'last_used_at' => current_time( 'mysql', true ) ),
		array( 'id' => (int) $row['id'] ),
		array( '%s' ),
		array( '%d' )
	);

	return array(
		'token_id' => (int) $row['id'],
		'user_id'  => (int) $row['user_id'],
		'scope'    => $row['scope'],
	);
}

/**
 * Permission callback: logged-in WordPress users only (personal SQL isolation per user_id).
 */
function mbdt_rest_permission() {
	return is_user_logged_in() && current_user_can( 'read' );
}

/**
 * Permission callback for AI Agent read endpoints (token validated inside callback).
 */
function mbdt_agent_read_permission( WP_REST_Request $request ) {
	$auth = mbdt_authenticate_agent_token( $request, false );
	if ( is_wp_error( $auth ) ) {
		return $auth;
	}
	$request->set_param( '_mbdt_agent_auth', $auth );
	return true;
}

/**
 * Permission callback for AI Agent write endpoints (token validated with write scope).
 */
function mbdt_agent_write_permission( WP_REST_Request $request ) {
	$auth = mbdt_authenticate_agent_token( $request, true );
	if ( is_wp_error( $auth ) ) {
		return $auth;
	}
	$request->set_param( '_mbdt_agent_auth', $auth );
	return true;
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

	register_rest_route(
		'mbdt/v1',
		'/workspaces',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'mbdt_rest_get_workspaces',
			'permission_callback' => 'mbdt_rest_permission',
		)
	);

	register_rest_route(
		'mbdt/v1',
		'/shares',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'mbdt_rest_add_share',
			'permission_callback' => 'mbdt_rest_permission',
		)
	);

	register_rest_route(
		'mbdt/v1',
		'/shares/(?P<target_id>\d+)',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => 'mbdt_rest_delete_share',
			'permission_callback' => 'mbdt_rest_permission',
		)
	);

	// AI Agent secure Bearer-token endpoints (work even when user is logged out).
	register_rest_route(
		'mbdt/v1',
		'/agent/state',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'mbdt_agent_get_state',
				'permission_callback' => 'mbdt_agent_read_permission',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'mbdt_agent_post_state',
				'permission_callback' => 'mbdt_agent_write_permission',
			),
		)
	);

	register_rest_route(
		'mbdt/v1',
		'/agent/versions',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'mbdt_agent_get_versions',
				'permission_callback' => 'mbdt_agent_read_permission',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'mbdt_agent_restore_version',
				'permission_callback' => 'mbdt_agent_write_permission',
			),
		)
	);

	register_rest_route(
		'mbdt/v1',
		'/agent/openapi.json',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'mbdt_agent_openapi_spec',
			'permission_callback' => '__return_true',
		)
	);
}
add_action( 'rest_api_init', 'mbdt_register_rest_routes' );

/**
 * Shared helper: read state for a given workspace user_id.
 *
 * @param int $workspace_id Workspace owner user ID.
 * @return WP_REST_Response
 */
function mbdt_db_read_state_response( $workspace_id ) {
	global $wpdb;
	$state_table = $wpdb->prefix . 'mbdt_state';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$payload = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT payload FROM {$state_table} WHERE user_id = %d",
			$workspace_id
		)
	);

	if ( empty( $payload ) ) {
		return new WP_REST_Response( new stdClass(), 200 );
	}

	$decoded = json_decode( $payload, true );
	if ( ! is_array( $decoded ) ) {
		return new WP_REST_Response( new stdClass(), 200 );
	}

	unset( $decoded['credentials'] );
	return new WP_REST_Response( $decoded, 200 );
}

/**
 * Shared helper: write state & snapshot version for a workspace user_id.
 *
 * @param int    $workspace_id   Workspace owner user ID.
 * @param array  $parsed         Decoded JSON payload.
 * @param string $default_source Default snapshot source label.
 * @return WP_REST_Response
 */
function mbdt_db_write_state_response( $workspace_id, $parsed, $default_source = 'auto-sync' ) {
	global $wpdb;

	$now_iso       = gmdate( 'c' );
	$now_mysql     = current_time( 'mysql', true );
	$source        = isset( $parsed['source'] ) && is_string( $parsed['source'] ) ? sanitize_key( $parsed['source'] ) : $default_source;
	$note          = isset( $parsed['versionNote'] ) && is_string( $parsed['versionNote'] ) ? sanitize_text_field( substr( $parsed['versionNote'], 0, 255 ) ) : '';
	$accounts      = isset( $parsed['accounts'] ) && is_array( $parsed['accounts'] ) ? mbdt_sanitize_recursive( $parsed['accounts'] ) : array();
	$payment_hist  = isset( $parsed['paymentHistory'] ) && is_array( $parsed['paymentHistory'] ) ? mbdt_sanitize_recursive( $parsed['paymentHistory'] ) : array();
	$account_count = count( $accounts );
	$history_count = count( $payment_hist );

	$state_obj = array(
		'accounts'        => $accounts,
		'paymentHistory'  => $payment_hist,
		'primeRate'       => isset( $parsed['primeRate'] ) ? floatval( $parsed['primeRate'] ) : 4.70,
		'displayCurrency' => isset( $parsed['displayCurrency'] ) ? sanitize_text_field( $parsed['displayCurrency'] ) : 'CAD',
		'updatedAt'       => isset( $parsed['updatedAt'] ) && is_string( $parsed['updatedAt'] ) ? sanitize_text_field( $parsed['updatedAt'] ) : $now_iso,
	);

	$state_payload  = wp_json_encode( $state_obj );
	$state_table    = $wpdb->prefix . 'mbdt_state';
	$versions_table = $wpdb->prefix . 'mbdt_versions';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->replace(
		$state_table,
		array(
			'user_id'    => $workspace_id,
			'payload'    => $state_payload,
			'updated_at' => $now_mysql,
		),
		array( '%d', '%s', '%s' )
	);

	$force_sources  = array( 'import', 'manual', 'restore', 'reset', 'ai-agent' );
	$create_version = in_array( $source, $force_sources, true );

	if ( ! $create_version ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$latest_created = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT created_at FROM {$versions_table} WHERE user_id = %d ORDER BY id DESC LIMIT 1",
				$workspace_id
			)
		);
		if ( ! $latest_created || ( time() - strtotime( $latest_created . ' UTC' ) ) >= 300 ) {
			$create_version = true;
		}
	}

	if ( $create_version ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$versions_table,
			array(
				'user_id'       => $workspace_id,
				'payload'       => $state_payload,
				'source'        => $source,
				'note'          => $note,
				'account_count' => $account_count,
				'history_count' => $history_count,
				'created_at'    => $now_mysql,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%d', '%s' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$old_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$versions_table} WHERE user_id = %d ORDER BY id DESC LIMIT 18446744073709551615 OFFSET 50",
				$workspace_id
			)
		);
		if ( ! empty( $old_ids ) ) {
			foreach ( $old_ids as $old_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $versions_table, array( 'id' => (int) $old_id ), array( '%d' ) );
			}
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
 * Shared helper: list versions for a workspace user_id.
 *
 * @param int $workspace_id Workspace owner user ID.
 * @return WP_REST_Response
 */
function mbdt_db_list_versions_response( $workspace_id ) {
	global $wpdb;
	$versions_table = $wpdb->prefix . 'mbdt_versions';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, source, note, account_count, history_count, created_at FROM {$versions_table} WHERE user_id = %d ORDER BY id DESC LIMIT 50",
			$workspace_id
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
 * Shared helper: restore a snapshot for a workspace user_id.
 *
 * @param int $workspace_id Workspace owner user ID.
 * @param int $version_id   Version row ID.
 * @return WP_REST_Response
 */
function mbdt_db_restore_version_response( $workspace_id, $version_id ) {
	global $wpdb;
	$state_table    = $wpdb->prefix . 'mbdt_state';
	$versions_table = $wpdb->prefix . 'mbdt_versions';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT id, payload, account_count, history_count FROM {$versions_table} WHERE id = %d AND user_id = %d",
			$version_id,
			$workspace_id
		),
		ARRAY_A
	);

	if ( ! $row ) {
		return new WP_REST_Response( array( 'error' => 'Version not found' ), 404 );
	}

	$now_iso   = gmdate( 'c' );
	$now_mysql = current_time( 'mysql', true );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->replace(
		$state_table,
		array(
			'user_id'    => $workspace_id,
			'payload'    => $row['payload'],
			'updated_at' => $now_mysql,
		),
		array( '%d', '%s', '%s' )
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	$wpdb->insert(
		$versions_table,
		array(
			'user_id'       => $workspace_id,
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
 * GET /wp-json/mbdt/v1/workspaces
 */
function mbdt_rest_get_workspaces() {
	global $wpdb;
	mbdt_maybe_create_tables();

	$current_user = wp_get_current_user();
	$user_id      = (int) $current_user->ID;
	$shares_table = $wpdb->prefix . 'mbdt_shares';

	$own_label  = $current_user->display_name ? $current_user->display_name : $current_user->user_login;
	$workspaces = array(
		array(
			'id'         => $user_id,
			'label'      => sprintf( 'My Workspace (%s)', $own_label ),
			'isOwn'      => true,
			'permission' => 'owner',
		),
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$incoming = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT owner_user_id, permission FROM {$shares_table} WHERE shared_with_user_id = %d ORDER BY id ASC",
			$user_id
		),
		ARRAY_A
	);
	if ( is_array( $incoming ) ) {
		foreach ( $incoming as $row ) {
			$owner = get_userdata( (int) $row['owner_user_id'] );
			if ( ! $owner ) {
				continue;
			}
			$owner_name   = $owner->display_name ? $owner->display_name : $owner->user_login;
			$perm_label   = ( 'edit' === $row['permission'] ) ? 'Can Edit' : 'View Only';
			$workspaces[] = array(
				'id'         => (int) $owner->ID,
				'label'      => sprintf( '%s (%s)', $owner_name, $perm_label ),
				'isOwn'      => false,
				'permission' => $row['permission'],
			);
		}
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$outgoing = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT shared_with_user_id, permission FROM {$shares_table} WHERE owner_user_id = %d ORDER BY id ASC",
			$user_id
		),
		ARRAY_A
	);
	$shares   = array();
	if ( is_array( $outgoing ) ) {
		foreach ( $outgoing as $row ) {
			$target = get_userdata( (int) $row['shared_with_user_id'] );
			if ( ! $target ) {
				continue;
			}
			$shares[] = array(
				'userId'      => (int) $target->ID,
				'userLogin'   => $target->user_login,
				'displayName' => $target->display_name ? $target->display_name : $target->user_login,
				'permission'  => $row['permission'],
			);
		}
	}

	$available_users = array();
	if ( current_user_can( 'list_users' ) ) {
		$wp_users = get_users(
			array(
				'exclude' => array( $user_id ),
				'orderby' => 'display_name',
				'fields'  => array( 'ID', 'user_login', 'display_name' ),
			)
		);
		foreach ( $wp_users as $u ) {
			$available_users[] = array(
				'id'          => (int) $u->ID,
				'userLogin'   => $u->user_login,
				'displayName' => $u->display_name ? $u->display_name : $u->user_login,
			);
		}
	}

	return new WP_REST_Response(
		array(
			'currentUser'    => array(
				'id'          => $user_id,
				'login'       => $current_user->user_login,
				'displayName' => $own_label,
			),
			'workspaces'     => $workspaces,
			'shares'         => $shares,
			'availableUsers' => $available_users,
		),
		200
	);
}

/**
 * POST /wp-json/mbdt/v1/shares
 */
function mbdt_rest_add_share( WP_REST_Request $request ) {
	global $wpdb;
	mbdt_maybe_create_tables();

	$parsed     = $request->get_json_params();
	$target_raw = isset( $parsed['targetUser'] ) ? sanitize_text_field( (string) $parsed['targetUser'] ) : '';
	$permission = ( isset( $parsed['permission'] ) && 'view' === $parsed['permission'] ) ? 'view' : 'edit';

	if ( '' === $target_raw ) {
		return new WP_REST_Response( array( 'error' => 'Target WordPress user is required.' ), 400 );
	}

	$target_user = null;
	if ( ctype_digit( $target_raw ) ) {
		$target_user = get_userdata( absint( $target_raw ) );
	}
	if ( ! $target_user ) {
		$target_user = get_user_by( 'login', $target_raw );
	}
	if ( ! $target_user && is_email( $target_raw ) ) {
		$target_user = get_user_by( 'email', $target_raw );
	}

	if ( ! $target_user ) {
		return new WP_REST_Response( array( 'error' => 'WordPress user not found.' ), 404 );
	}

	$owner_id = get_current_user_id();
	if ( (int) $target_user->ID === $owner_id ) {
		return new WP_REST_Response( array( 'error' => 'You already own your workspace.' ), 400 );
	}

	$shares_table = $wpdb->prefix . 'mbdt_shares';
	$now_mysql    = current_time( 'mysql', true );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->replace(
		$shares_table,
		array(
			'owner_user_id'       => $owner_id,
			'shared_with_user_id' => (int) $target_user->ID,
			'permission'          => $permission,
			'created_at'          => $now_mysql,
		),
		array( '%d', '%d', '%s', '%s' )
	);

	return new WP_REST_Response( array( 'ok' => true ), 200 );
}

/**
 * DELETE /wp-json/mbdt/v1/shares/<target_id>
 */
function mbdt_rest_delete_share( WP_REST_Request $request ) {
	global $wpdb;
	mbdt_maybe_create_tables();

	$owner_id     = get_current_user_id();
	$target_id    = absint( $request['target_id'] );
	$shares_table = $wpdb->prefix . 'mbdt_shares';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete(
		$shares_table,
		array(
			'owner_user_id'       => $owner_id,
			'shared_with_user_id' => $target_id,
		),
		array( '%d', '%d' )
	);

	return new WP_REST_Response( array( 'ok' => true ), 200 );
}

/**
 * Browser session REST handlers.
 */
function mbdt_rest_get_state( WP_REST_Request $request ) {
	$access = mbdt_resolve_workspace( $request->get_param( 'workspace_id' ), false );
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	return mbdt_db_read_state_response( $access['workspace_id'] );
}

function mbdt_rest_post_state( WP_REST_Request $request ) {
	$parsed = $request->get_json_params();
	if ( ! is_array( $parsed ) ) {
		return new WP_REST_Response( array( 'error' => 'Invalid JSON payload' ), 400 );
	}
	$req_ws = isset( $parsed['workspaceId'] ) ? $parsed['workspaceId'] : $request->get_param( 'workspace_id' );
	$access = mbdt_resolve_workspace( $req_ws, true );
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	return mbdt_db_write_state_response( $access['workspace_id'], $parsed, 'auto-sync' );
}

function mbdt_rest_get_versions( WP_REST_Request $request ) {
	$access = mbdt_resolve_workspace( $request->get_param( 'workspace_id' ), false );
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	return mbdt_db_list_versions_response( $access['workspace_id'] );
}

function mbdt_rest_restore_version( WP_REST_Request $request ) {
	$parsed     = $request->get_json_params();
	$req_ws     = isset( $parsed['workspaceId'] ) ? $parsed['workspaceId'] : $request->get_param( 'workspace_id' );
	$access     = mbdt_resolve_workspace( $req_ws, true );
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	$version_id = isset( $parsed['versionId'] ) ? absint( $parsed['versionId'] ) : 0;
	if ( ! $version_id ) {
		return new WP_REST_Response( array( 'error' => 'versionId is required' ), 400 );
	}
	return mbdt_db_restore_version_response( $access['workspace_id'], $version_id );
}

/**
 * AI Agent Bearer-token REST handlers (work even when user is logged out).
 */
function mbdt_agent_get_state( WP_REST_Request $request ) {
	$auth = $request->get_param( '_mbdt_agent_auth' );
	return mbdt_db_read_state_response( (int) $auth['user_id'] );
}

function mbdt_agent_post_state( WP_REST_Request $request ) {
	$auth   = $request->get_param( '_mbdt_agent_auth' );
	$parsed = $request->get_json_params();
	if ( ! is_array( $parsed ) ) {
		return new WP_REST_Response( array( 'error' => 'Invalid JSON payload' ), 400 );
	}
	if ( empty( $parsed['source'] ) ) {
		$parsed['source'] = 'ai-agent';
	}
	if ( empty( $parsed['versionNote'] ) ) {
		$parsed['versionNote'] = 'Updated by connected AI Agent';
	}
	return mbdt_db_write_state_response( (int) $auth['user_id'], $parsed, 'ai-agent' );
}

function mbdt_agent_get_versions( WP_REST_Request $request ) {
	$auth = $request->get_param( '_mbdt_agent_auth' );
	return mbdt_db_list_versions_response( (int) $auth['user_id'] );
}

function mbdt_agent_restore_version( WP_REST_Request $request ) {
	$auth       = $request->get_param( '_mbdt_agent_auth' );
	$parsed     = $request->get_json_params();
	$version_id = isset( $parsed['versionId'] ) ? absint( $parsed['versionId'] ) : 0;
	if ( ! $version_id ) {
		return new WP_REST_Response( array( 'error' => 'versionId is required' ), 400 );
	}
	return mbdt_db_restore_version_response( (int) $auth['user_id'], $version_id );
}

/**
 * GET /wp-json/mbdt/v1/agent/openapi.json
 * Allows any OpenAPI-compatible AI Agent (ChatGPT Actions, LangChain, CrewAI, etc.) to auto-discover endpoints.
 */
function mbdt_agent_openapi_spec() {
	$base_url = untrailingslashit( rest_url( 'mbdt/v1/agent' ) );
	return new WP_REST_Response(
		array(
			'openapi'    => '3.0.3',
			'info'       => array(
				'title'       => 'Multi-Bank Debt & Payment Tracker — WordPress AI Agent API',
				'version'     => MBDT_VERSION,
				'description' => 'Private per-user WordPress SQL API for reading/updating debt accounts, payment logs, and version snapshots even while logged out.',
			),
			'servers'    => array(
				array( 'url' => $base_url ),
			),
			'components' => array(
				'securitySchemes' => array(
					'bearerAuth' => array(
						'type'   => 'http',
						'scheme' => 'bearer',
					),
				),
			),
			'security'   => array(
				array( 'bearerAuth' => array() ),
			),
			'paths'      => array(
				'/state'    => array(
					'get'  => array(
						'operationId' => 'getDebtTrackerState',
						'summary'     => 'Get accounts, paymentHistory, primeRate, and displayCurrency',
						'responses'   => array( '200' => array( 'description' => 'Tracker state JSON' ) ),
					),
					'post' => array(
						'operationId' => 'updateDebtTrackerState',
						'summary'     => 'Save updated accounts, paymentHistory, primeRate, and create a version snapshot',
						'requestBody' => array(
							'required' => true,
							'content'  => array(
								'application/json' => array(
									'schema' => array( 'type' => 'object' ),
								),
							),
						),
						'responses'   => array( '200' => array( 'description' => 'Saved' ) ),
					),
				),
				'/versions' => array(
					'get'  => array(
						'operationId' => 'listDebtTrackerVersions',
						'summary'     => 'List up to 50 saved SQL version snapshots',
						'responses'   => array( '200' => array( 'description' => 'Version list' ) ),
					),
					'post' => array(
						'operationId' => 'restoreDebtTrackerVersion',
						'summary'     => 'Restore a previous snapshot by versionId',
						'requestBody' => array(
							'required' => true,
							'content'  => array(
								'application/json' => array(
									'schema' => array(
										'type'       => 'object',
										'required'   => array( 'versionId' ),
										'properties' => array(
											'versionId' => array( 'type' => 'integer' ),
										),
									),
								),
							),
						),
						'responses'   => array( '200' => array( 'description' => 'Restored' ) ),
					),
				),
			),
		),
		200
	);
}

/**
 * Add WordPress Admin menu & AI Agent Connect settings submenu.
 */
function mbdt_register_admin_menu() {
	add_menu_page(
		__( 'Debt Tracker', 'multi-bank-debt-payment-tracker' ),
		__( 'Debt Tracker', 'multi-bank-debt-payment-tracker' ),
		'read',
		'multi-bank-debt-payment-tracker',
		'mbdt_render_admin_page',
		'dashicons-chart-line',
		30
	);

	add_submenu_page(
		'multi-bank-debt-payment-tracker',
		__( 'AI Agent Connect', 'multi-bank-debt-payment-tracker' ),
		__( 'AI Agent Connect', 'multi-bank-debt-payment-tracker' ),
		'read',
		'multi-bank-debt-tracker-ai',
		'mbdt_render_ai_settings_page'
	);
}
add_action( 'admin_menu', 'mbdt_register_admin_menu' );

/**
 * Render WordPress Admin Settings Page: AI Agent Connect.
 */
function mbdt_render_ai_settings_page() {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}

	global $wpdb;
	mbdt_maybe_create_tables();

	$user_id       = get_current_user_id();
	$tokens_table  = $wpdb->prefix . 'mbdt_agent_tokens';
	$created_token = '';
	$notice        = '';

	if ( isset( $_POST['mbdt_create_token'] ) && check_admin_referer( 'mbdt_ai_token_action', 'mbdt_ai_nonce' ) ) {
		$label = isset( $_POST['token_label'] ) ? sanitize_text_field( wp_unslash( $_POST['token_label'] ) ) : 'AI Agent';
		if ( '' === $label ) {
			$label = 'AI Agent';
		}
		$scope      = ( isset( $_POST['token_scope'] ) && 'read' === $_POST['token_scope'] ) ? 'read' : 'write';
		$ttl_days   = isset( $_POST['token_ttl'] ) ? absint( $_POST['token_ttl'] ) : 0;
		$expires_at = $ttl_days > 0 ? gmdate( 'Y-m-d H:i:s', time() + ( $ttl_days * DAY_IN_SECONDS ) ) : null;

		$raw_token    = 'mbdt_' . bin2hex( random_bytes( 24 ) );
		$token_hash   = hash( 'sha256', $raw_token );
		$token_prefix = substr( $raw_token, 0, 12 ) . '...';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$tokens_table,
			array(
				'user_id'      => $user_id,
				'label'        => substr( $label, 0, 100 ),
				'token_hash'   => $token_hash,
				'token_prefix' => $token_prefix,
				'scope'        => $scope,
				'expires_at'   => $expires_at,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		$created_token = $raw_token;
		$notice        = __( 'AI Agent token created. Copy it now — it will not be shown again.', 'multi-bank-debt-payment-tracker' );
	}

	if ( isset( $_POST['mbdt_revoke_token_id'] ) && check_admin_referer( 'mbdt_ai_token_action', 'mbdt_ai_nonce' ) ) {
		$revoke_id = absint( $_POST['mbdt_revoke_token_id'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$tokens_table,
			array(
				'id'      => $revoke_id,
				'user_id' => $user_id,
			),
			array( '%d', '%d' )
		);
		$notice = __( 'AI Agent token revoked.', 'multi-bank-debt-payment-tracker' );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$tokens = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, label, token_prefix, scope, expires_at, last_used_at, created_at FROM {$tokens_table} WHERE user_id = %d ORDER BY id DESC",
			$user_id
		),
		ARRAY_A
	);

	$agent_base   = untrailingslashit( rest_url( 'mbdt/v1/agent' ) );
	$openapi_url  = rest_url( 'mbdt/v1/agent/openapi.json' );
	$sample_token = $created_token ? $created_token : 'YOUR_MBDT_AGENT_TOKEN';
	$agent_prompt = "Connect to my private WordPress Multi-Bank Debt Tracker workspace using these credentials (works even when I am logged out):\n"
		. "- Base URL: {$agent_base}\n"
		. "- OpenAPI Spec: {$openapi_url}\n"
		. "- Header: Authorization: Bearer {$sample_token}\n"
		. "- Endpoints:\n"
		. "  * GET {$agent_base}/state (read accounts, paymentHistory, primeRate, displayCurrency)\n"
		. "  * POST {$agent_base}/state (save updates + create a version snapshot)\n"
		. "  * GET {$agent_base}/versions (list saved snapshots)\n"
		. "  * POST {$agent_base}/versions with {\"versionId\": 1} (restore a snapshot)";
	?>
	<div class="wrap" style="max-width:960px;">
		<h1><?php esc_html_e( 'AI Agent Connect — Private WordPress SQL Channel', 'multi-bank-debt-payment-tracker' ); ?></h1>
		<p><?php esc_html_e( 'Generate a scoped, revocable Bearer token so any AI Agent (Antigravity, Claude, ChatGPT, Cursor, Codex, Gemini, or custom scripts) can securely access your private workspace directly on your WordPress server — even when you are logged out.', 'multi-bank-debt-payment-tracker' ); ?></p>

		<?php if ( $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><strong><?php echo esc_html( $notice ); ?></strong></p></div>
		<?php endif; ?>

		<?php if ( $created_token ) : ?>
			<div class="card" style="max-width:100%;padding:16px;border-left:4px solid #10b981;margin-bottom:20px;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Your New AI Agent Token (Save Now)', 'multi-bank-debt-payment-tracker' ); ?></h2>
				<input type="text" readonly value="<?php echo esc_attr( $created_token ); ?>" onclick="this.select();" style="width:100%;font-family:monospace;padding:8px;font-size:13px;" />
			</div>
		<?php endif; ?>

		<div class="card" style="max-width:100%;padding:16px;margin-bottom:20px;">
			<h2 style="margin-top:0;"><?php esc_html_e( 'Create AI Agent Token', 'multi-bank-debt-payment-tracker' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'mbdt_ai_token_action', 'mbdt_ai_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="token_label"><?php esc_html_e( 'Agent Name / Label', 'multi-bank-debt-payment-tracker' ); ?></label></th>
						<td><input name="token_label" id="token_label" type="text" class="regular-text" placeholder="e.g. Antigravity, Claude, Cursor" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="token_scope"><?php esc_html_e( 'Permission Scope', 'multi-bank-debt-payment-tracker' ); ?></label></th>
						<td>
							<select name="token_scope" id="token_scope">
								<option value="write"><?php esc_html_e( 'Read & Write (View & update accounts/payments)', 'multi-bank-debt-payment-tracker' ); ?></option>
								<option value="read"><?php esc_html_e( 'Read Only (Analyze debt & payoff only)', 'multi-bank-debt-payment-tracker' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="token_ttl"><?php esc_html_e( 'Expiration', 'multi-bank-debt-payment-tracker' ); ?></label></th>
						<td>
							<select name="token_ttl" id="token_ttl">
								<option value="90"><?php esc_html_e( '90 Days', 'multi-bank-debt-payment-tracker' ); ?></option>
								<option value="30"><?php esc_html_e( '30 Days', 'multi-bank-debt-payment-tracker' ); ?></option>
								<option value="365"><?php esc_html_e( '1 Year', 'multi-bank-debt-payment-tracker' ); ?></option>
								<option value="0"><?php esc_html_e( 'Never Expire (Revoke manually)', 'multi-bank-debt-payment-tracker' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" name="mbdt_create_token" value="1" class="button button-primary"><?php esc_html_e( 'Generate Secure Token', 'multi-bank-debt-payment-tracker' ); ?></button>
				</p>
			</form>
		</div>

		<div class="card" style="max-width:100%;padding:16px;margin-bottom:20px;">
			<h2 style="margin-top:0;"><?php esc_html_e( 'Connect Any AI Agent (Copy & Paste Prompt)', 'multi-bank-debt-payment-tracker' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Paste this into any AI Agent, or point OpenAPI-compatible agents at the OpenAPI Spec URL below:', 'multi-bank-debt-payment-tracker' ); ?></p>
			<p><code><?php echo esc_html( $openapi_url ); ?></code></p>
			<textarea readonly rows="8" onclick="this.select();" style="width:100%;font-family:monospace;font-size:12px;padding:10px;"><?php echo esc_textarea( $agent_prompt ); ?></textarea>
		</div>

		<div class="card" style="max-width:100%;padding:16px;">
			<h2 style="margin-top:0;"><?php esc_html_e( 'Active AI Agent Tokens', 'multi-bank-debt-payment-tracker' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Label', 'multi-bank-debt-payment-tracker' ); ?></th>
						<th><?php esc_html_e( 'Token Prefix', 'multi-bank-debt-payment-tracker' ); ?></th>
						<th><?php esc_html_e( 'Scope', 'multi-bank-debt-payment-tracker' ); ?></th>
						<th><?php esc_html_e( 'Last Used (UTC)', 'multi-bank-debt-payment-tracker' ); ?></th>
						<th><?php esc_html_e( 'Expires (UTC)', 'multi-bank-debt-payment-tracker' ); ?></th>
						<th><?php esc_html_e( 'Action', 'multi-bank-debt-payment-tracker' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $tokens ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No AI Agent tokens created yet.', 'multi-bank-debt-payment-tracker' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $tokens as $tok ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $tok['label'] ); ?></strong></td>
								<td><code><?php echo esc_html( $tok['token_prefix'] ); ?></code></td>
								<td><?php echo esc_html( 'write' === $tok['scope'] ? 'Read & Write' : 'Read Only' ); ?></td>
								<td><?php echo esc_html( $tok['last_used_at'] ? $tok['last_used_at'] : 'Never' ); ?></td>
								<td><?php echo esc_html( $tok['expires_at'] ? $tok['expires_at'] : 'Never' ); ?></td>
								<td>
									<form method="post" style="display:inline;">
										<?php wp_nonce_field( 'mbdt_ai_token_action', 'mbdt_ai_nonce' ); ?>
										<input type="hidden" name="mbdt_revoke_token_id" value="<?php echo esc_attr( $tok['id'] ); ?>" />
										<button type="submit" class="button button-small" style="color:#b91c1c;"><?php esc_html_e( 'Revoke', 'multi-bank-debt-payment-tracker' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php
}

/**
 * Build isolated app iframe HTML (escaped safely).
 *
 * @param string $height CSS height value.
 * @return string Escaped iframe HTML.
 */
function mbdt_get_iframe_html( $height = 'calc(100vh - 95px)' ) {
	$app_url = wp_nonce_url(
		admin_url( 'admin-ajax.php?action=mbdt_render_app' ),
		'mbdt_render_app'
	);
	$html    = sprintf(
		'<iframe src="%s" style="width:100%%;height:%s;min-height:760px;border:0;border-radius:12px;background:#f8fafc;" title="%s"></iframe>',
		esc_url( $app_url ),
		esc_attr( $height ),
		esc_attr__( 'Multi-Bank Debt & Payment Tracker', 'multi-bank-debt-payment-tracker' )
	);
	return wp_kses(
		$html,
		array(
			'iframe' => array(
				'src'   => true,
				'style' => true,
				'title' => true,
			),
		)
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
	echo mbdt_get_iframe_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized via wp_kses() inside mbdt_get_iframe_html().
	echo '</div>';
}

/**
 * Shortcode [debt_tracker] for private logged-in WordPress pages.
 */
function mbdt_shortcode_handler() {
	if ( ! is_user_logged_in() ) {
		return '<p>' . esc_html__( 'Please log in to WordPress to access your private Debt Tracker.', 'multi-bank-debt-payment-tracker' ) . '</p>';
	}
	return mbdt_get_iframe_html( '860px' );
}
add_shortcode( 'debt_tracker', 'mbdt_shortcode_handler' );

/**
 * Serve standalone app HTML with local CSS bundle and WordPress user/workspace config.
 */
function mbdt_ajax_render_app() {
	if ( ! is_user_logged_in() || ! check_ajax_referer( 'mbdt_render_app', '_wpnonce', false ) ) {
		wp_die( esc_html__( 'Unauthorized.', 'multi-bank-debt-payment-tracker' ), 403 );
	}

	$app_file = MBDT_PLUGIN_DIR . 'assets/app.html';
	if ( ! file_exists( $app_file ) ) {
		wp_die( esc_html__( 'App template not found.', 'multi-bank-debt-payment-tracker' ), 500 );
	}

	$current_user = wp_get_current_user();
	$html         = file_get_contents( $app_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	wp_enqueue_style( 'mbdt-app', plugins_url( 'assets/app.css', __FILE__ ), array(), MBDT_VERSION );
	ob_start();
	wp_print_styles( 'mbdt-app' );
	$styles_html = ob_get_clean();

	$config = array(
		'wpMode'      => true,
		'baseUrl'     => untrailingslashit( rest_url( 'mbdt/v1' ) ),
		'nonce'       => wp_create_nonce( 'wp_rest' ),
		'syncLabel'   => 'WordPress SQL Synced',
		'currentUser' => array(
			'id'          => (int) $current_user->ID,
			'login'       => $current_user->user_login,
			'displayName' => $current_user->display_name ? $current_user->display_name : $current_user->user_login,
		),
	);

	$inject = $styles_html . "\n" . '<script>window.MBDT_API_CONFIG = ' . wp_json_encode( $config ) . ';</script>' . "\n</head>";
	$html   = str_replace( '</head>', $inject, $html );

	header( 'Content-Type: text/html; charset=utf-8' );
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static local HTML template with wp_json_encode() and esc_url() injected headers.
	exit;
}
add_action( 'wp_ajax_mbdt_render_app', 'mbdt_ajax_render_app' );
