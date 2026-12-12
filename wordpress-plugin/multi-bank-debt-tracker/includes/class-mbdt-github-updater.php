<?php
/**
 * Automatic GitHub Release updater for Rozia Multi-Bank Debt & Payment Tracker.
 *
 * Checks https://api.github.com/repos/maulinrozia/loan_calculator/releases/latest
 * and integrates with WordPress's native Plugins update UI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MBDT_GitHub_Updater {

	const GITHUB_REPO    = 'maulinrozia/loan_calculator';
	const ASSET_FILENAME = 'multi-bank-debt-tracker-wp.zip';
	const TRANSIENT_KEY  = 'mbdt_github_latest_release';

	/**
	 * Main plugin file path.
	 *
	 * @var string
	 */
	private $plugin_file;

	/**
	 * Plugin basename (e.g. multi-bank-debt-tracker/multi-bank-debt-tracker.php).
	 *
	 * @var string
	 */
	private $plugin_basename;

	/**
	 * Plugin slug (directory name).
	 *
	 * @var string
	 */
	private $plugin_slug;

	/**
	 * Current installed plugin version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * Constructor.
	 *
	 * @param string $plugin_file Full path to main plugin file.
	 * @param string $version     Current plugin version.
	 */
	public function __construct( $plugin_file, $version ) {
		$this->plugin_file     = $plugin_file;
		$this->plugin_basename = plugin_basename( $plugin_file );
		$this->plugin_slug     = dirname( $this->plugin_basename );
		$this->version         = $version;

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_source_dir' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache' ), 10, 2 );
	}

	/**
	 * Fetch latest GitHub release metadata (cached for 12 hours).
	 *
	 * @return array|null
	 */
	private function get_latest_release() {
		$cached = get_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$url      = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			return null;
		}

		$download_url = ! empty( $body['zipball_url'] ) ? $body['zipball_url'] : '';
		if ( ! empty( $body['assets'] ) && is_array( $body['assets'] ) ) {
			foreach ( $body['assets'] as $asset ) {
				if ( ! empty( $asset['name'] ) && self::ASSET_FILENAME === $asset['name'] && ! empty( $asset['browser_download_url'] ) ) {
					$download_url = $asset['browser_download_url'];
					break;
				}
			}
		}

		if ( empty( $download_url ) ) {
			return null;
		}

		$release = array(
			'version'      => ltrim( sanitize_text_field( $body['tag_name'] ), 'vV' ),
			'download_url' => esc_url_raw( $download_url ),
			'html_url'     => ! empty( $body['html_url'] ) ? esc_url_raw( $body['html_url'] ) : 'https://github.com/' . self::GITHUB_REPO . '/releases',
			'notes'        => ! empty( $body['body'] ) ? wp_kses_post( wpautop( $body['body'] ) ) : '',
			'published_at' => ! empty( $body['published_at'] ) ? sanitize_text_field( $body['published_at'] ) : '',
		);

		set_transient( self::TRANSIENT_KEY, $release, 12 * HOUR_IN_SECONDS );
		return $release;
	}

	/**
	 * Inject update info into WordPress plugin update transient.
	 *
	 * @param object $transient WordPress update transient.
	 * @return object
	 */
	public function check_for_update( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		$release = $this->get_latest_release();
		if ( ! $release || empty( $release['version'] ) ) {
			return $transient;
		}

		if ( version_compare( $release['version'], $this->version, '>' ) ) {
			$transient->response[ $this->plugin_basename ] = (object) array(
				'slug'        => $this->plugin_slug,
				'plugin'      => $this->plugin_basename,
				'new_version' => $release['version'],
				'url'         => $release['html_url'],
				'package'     => $release['download_url'],
				'tested'      => '6.7',
			);
		}

		return $transient;
	}

	/**
	 * Provide plugin details modal in WordPress Admin -> Plugins -> View details.
	 *
	 * @param false|object|array $result Existing result.
	 * @param string             $action API action.
	 * @param object             $args   Request args.
	 * @return false|object|array
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->plugin_slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Rozia Multi-Bank Debt & Payment Tracker',
			'slug'          => $this->plugin_slug,
			'version'       => $release['version'],
			'author'        => '<a href="https://github.com/maulinrozia">Maulin Rozia</a>',
			'homepage'      => 'https://github.com/' . self::GITHUB_REPO,
			'download_link' => $release['download_url'],
			'last_updated'  => $release['published_at'],
			'requires'      => '6.0',
			'tested'        => '6.7',
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => '<p>Self-hosted multi-bank debt payoff tracker backed by your own WordPress SQL database.</p>',
				'changelog'   => $release['notes'] ? $release['notes'] : '<p>Latest release from GitHub.</p>',
			),
		);
	}

	/**
	 * Normalize extracted folder name to match plugin slug.
	 *
	 * @param string      $source        Extracted source path.
	 * @param string      $remote_source Remote temp path.
	 * @param WP_Upgrader $upgrader      Upgrader instance.
	 * @param array       $hook_extra    Extra args.
	 * @return string
	 */
	public function fix_source_dir( $source, $remote_source, $upgrader, $hook_extra ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->plugin_basename ) {
			return $source;
		}

		$desired = trailingslashit( $remote_source ) . $this->plugin_slug . '/';
		if ( trailingslashit( $source ) !== $desired && $wp_filesystem && $wp_filesystem->move( $source, $desired ) ) {
			return $desired;
		}

		return $source;
	}

	/**
	 * Clear cached release transient after update completes.
	 *
	 * @param WP_Upgrader $upgrader Upgrader instance.
	 * @param array       $options  Upgrade options.
	 */
	public function clear_cache( $upgrader, $options ) {
		if ( ! empty( $options['action'] ) && 'update' === $options['action'] && ! empty( $options['type'] ) && 'plugin' === $options['type'] ) {
			delete_transient( self::TRANSIENT_KEY );
		}
	}
}
