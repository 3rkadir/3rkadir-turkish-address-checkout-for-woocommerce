<?php
/** Public checkout AJAX endpoints. */
defined( 'ABSPATH' ) || exit;

class WCTAS_Ajax {
	/** Register authenticated and guest endpoints. */
	public static function init(): void {
		foreach ( array( 'districts', 'neighborhoods' ) as $action ) {
			add_action( 'wp_ajax_wctas_get_' . $action, array( __CLASS__, 'get_' . $action ) );
			add_action( 'wp_ajax_nopriv_wctas_get_' . $action, array( __CLASS__, 'get_' . $action ) );
		}
	}

	/**
	 * Lists only change when an admin edits the address tables, so let the browser keep them for a few
	 * minutes (admin-ajax sends no-cache headers by default). "private": never stored by shared caches.
	 */
	private static function allow_private_cache(): void {
		if ( headers_sent() ) {
			return;
		}
		header_remove( 'Cache-Control' );
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		header( 'Cache-Control: private, max-age=600' );
	}

	/** Return districts belonging to a province. */
	public static function get_districts(): void {
		check_ajax_referer( 'wctas_checkout_nonce', 'nonce' );
		$city_id = isset( $_GET['city_id'] ) ? absint( wp_unslash( $_GET['city_id'] ) ) : 0;
		if ( ! $city_id ) {
			wp_send_json_error( array( 'message' => __( 'Geçersiz il seçimi.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ), 400 );
		}
		global $wpdb;
		$table = WCTAS_Install::table( 'districts' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i WHERE city_id = %d ORDER BY name ASC', $table, $city_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::allow_private_cache();
		wp_send_json_success( $rows );
	}

	/** Return neighborhoods belonging to a district. */
	public static function get_neighborhoods(): void {
		check_ajax_referer( 'wctas_checkout_nonce', 'nonce' );
		$district_id = isset( $_GET['district_id'] ) ? absint( wp_unslash( $_GET['district_id'] ) ) : 0;
		if ( ! $district_id ) {
			wp_send_json_error( array( 'message' => __( 'Geçersiz ilçe seçimi.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ), 400 );
		}
		global $wpdb;
		$table = WCTAS_Install::table( 'neighborhoods' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, postcode FROM %i WHERE district_id = %d ORDER BY name ASC', $table, $district_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::allow_private_cache();
		wp_send_json_success( $rows );
	}
}
