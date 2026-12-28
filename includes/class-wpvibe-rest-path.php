<?php
/**
 * Which REST path form a site wants WPVibe's plugin calls in (#2286). By default WPVibe sends
 * /?rest_route=/wpvibe/v1/..., whose request path is the site root, so a WAF exclusion scoped by path would have to
 * cover the whole site. A site that adds define( 'WPVIBE_REST_PATH_WP_JSON', true ); to wp-config.php gets them as
 * /wp-json/wpvibe/v1/... instead, once the Worker reads this report: on every authenticated REST answer and in site-info.
 *
 * @package WPVibe
 */

defined( 'ABSPATH' ) || exit;

class WPVibe_Rest_Path {

	const HEADER = 'X-WPVibe-Rest-Path';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'emit_header' ), 999, 1 );
	}

	/**
	 * 'wp-json' when the site asks for it and REST answers at /wp-json/ here, else 'rest_route'. Plain permalinks serve
	 * /wp-json/ a 404 page, PATHINFO permalinks put REST at /index.php/wp-json/, and a renamed REST prefix moves it.
	 */
	public static function form() {
		$asked     = defined( 'WPVIBE_REST_PATH_WP_JSON' ) && true === WPVIBE_REST_PATH_WP_JSON;
		$structure = (string) get_option( 'permalink_structure', '' );
		$reaches   = '' !== $structure && 0 !== strpos( ltrim( $structure, '/' ), 'index.php' ) && 'wp-json' === rest_get_url_prefix();
		return $asked && $reaches ? 'wp-json' : 'rest_route';
	}

	public static function emit_header( $response ) {
		if ( is_object( $response ) && method_exists( $response, 'header' ) && is_user_logged_in() ) {
			$response->header( self::HEADER, self::form() );
		}
		return $response;
	}
}
