<?php
/** Classic checkout and Checkout Block address integration. */
defined( 'ABSPATH' ) || exit;

class WCTAS_Checkout {
	/** Session key used as a fallback carrier for the Checkout Block selections. */
	const SESSION_KEY = 'wctas_block_address';

	/** Transient holding the province list (id, name). */
	const CITIES_TRANSIENT = 'wctas_cities_v2';

	/** Selections sent by the Checkout Block together with the order request (extensions.wctas). */
	private static ?array $request_entries = null;

	/** Invoice details (TCKN / VKN) sent with the order request. */
	private static array $invoice_request = array();

	/** Memoised settings for the current request. */
	private static ?array $settings_memo = null;

	/** Register checkout hooks. */
	public static function init(): void {
		add_action( 'update_option_wctas_settings', array( __CLASS__, 'reset_settings_memo' ) );
		add_action( 'add_option_wctas_settings', array( __CLASS__, 'reset_settings_memo' ) );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'checkout_fields' ), 30 );
		add_filter( 'woocommerce_default_address_fields', array( __CLASS__, 'default_address_fields' ), 30 );
		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'country_locale' ), 30 );
		add_filter( 'woocommerce_checkout_get_value', array( __CLASS__, 'checkout_get_value' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		// Classic checkout.
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_checkout' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic_order' ), 30, 2 );
		// Checkout Block (Store API).
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_block_order' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'save_block_order' ), 30, 1 );
		self::register_store_api();
	}

	/** Read settings. */
	public static function settings(): array {
		if ( null === self::$settings_memo ) {
			$stored             = get_option( 'wctas_settings', array() );
			self::$settings_memo = wp_parse_args( is_array( $stored ) ? $stored : array(), array(
				'enabled'              => 'yes',
				'require_city'         => 'yes',
				'require_district'     => 'yes',
				'require_neighborhood' => 'yes',
				'horizontal'           => 'yes',
				'show_postcode'        => 'yes',
				'show_address_2'       => 'no',
				'integration_address'  => 'no',
				'auto_postcode'        => 'yes',
				'invoice'              => 'no',
				'tckn_required'        => 'no',
			) );
		}
		return self::$settings_memo;
	}

	/** Forget the memoised settings after they were saved. */
	public static function reset_settings_memo(): void {
		self::$settings_memo = null;
	}

	/** Drop cached province data (called after the address tables change). */
	public static function flush_cache(): void {
		delete_transient( self::CITIES_TRANSIENT );
	}

	/** Is the integration enabled? */
	private static function enabled(): bool {
		$settings = self::settings();
		return 'yes' === $settings['enabled'] && class_exists( 'WooCommerce' );
	}

	/**
	 * Register the Checkout Block integration.
	 *
	 * 1. Checkout endpoint data (extensions.wctas): the selections travel INSIDE the order request,
	 *    so they cannot be lost to concurrent session writes. This is the primary carrier.
	 * 2. Cart update callback: stores the selections in the WooCommerce session (fallback only).
	 */
	public static function register_store_api(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			$endpoint = class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema' )
				? \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER
				: 'checkout';
			try {
				woocommerce_store_api_register_endpoint_data( array(
					'endpoint'        => $endpoint,
					'namespace'       => 'wctas',
					'schema_callback' => array( __CLASS__, 'store_api_schema' ),
					'data_callback'   => array( __CLASS__, 'store_api_data' ),
					'schema_type'     => ARRAY_A,
				) );
			} catch ( \Throwable $e ) {
				// Already registered or unavailable; the session fallback still works.
				unset( $e );
			}
		}
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			try {
				woocommerce_store_api_register_update_callback( array(
					'namespace' => 'wctas',
					'callback'  => array( __CLASS__, 'store_api_update' ),
				) );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) || function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			$done = true;
		}
	}

	/** Schema of the checkout extension data: one object per address type. */
	public static function store_api_schema(): array {
		$address = array(
			'description' => __( 'Seçilen il, ilçe ve mahalle.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'type'        => array( 'object', 'null' ),
			'context'     => array( 'view', 'edit' ),
		);
		return array(
			'billing'  => $address,
			'shipping' => $address,
			'invoice'  => array(
				'description' => __( 'Fatura bilgileri.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
			),
		);
	}

	/** The extension data is write-only; nothing is returned to the browser. */
	public static function store_api_data(): array {
		return array(
			'billing'  => null,
			'shipping' => null,
			'invoice'  => null,
		);
	}

	/** Sanitise one province/district/neighborhood triple. Returns an empty array when nothing was selected. */
	private static function clean_entry( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}
		$entry = array();
		$any   = false;
		foreach ( array( 'province', 'district', 'neighborhood' ) as $key ) {
			$value         = isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? sanitize_text_field( (string) $data[ $key ] ) : '';
			$entry[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 160, 'UTF-8' ) : substr( $value, 0, 160 );
			$any           = $any || '' !== $entry[ $key ];
		}
		return $any ? $entry : array();
	}

	/** Store API cart-update callback (fallback carrier): remember the selections in the session. */
	public static function store_api_update( $data ): void {
		if ( ! is_array( $data ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$type = isset( $data['type'] ) ? (string) $data['type'] : '';
		if ( ! in_array( $type, array( 'billing', 'shipping' ), true ) ) {
			return;
		}
		$entries          = self::session_entries();
		$entries[ $type ] = self::clean_entry( $data );
		WC()->session->set( self::SESSION_KEY, $entries );
	}

	/** Selections stored in the WooCommerce session by the Checkout Block adapter. */
	private static function session_entries(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}
		$entries = WC()->session->get( self::SESSION_KEY, array() );
		return is_array( $entries ) ? $entries : array();
	}

	/** Read extensions.wctas from the checkout request. */
	private static function capture_request_entries( $request ): void {
		self::$request_entries = array();
		self::$invoice_request = array();
		$extensions            = null;
		if ( $request instanceof \WP_REST_Request ) {
			$extensions = $request->get_param( 'extensions' );
		} elseif ( $request instanceof \ArrayAccess && isset( $request['extensions'] ) ) {
			$extensions = $request['extensions'];
		}
		if ( ! is_array( $extensions ) || ! isset( $extensions['wctas'] ) || ! is_array( $extensions['wctas'] ) ) {
			return;
		}
		if ( isset( $extensions['wctas']['invoice'] ) && is_array( $extensions['wctas']['invoice'] ) ) {
			self::$invoice_request = WCTAS_Invoice::clean( $extensions['wctas']['invoice'] );
		}
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( isset( $extensions['wctas'][ $type ] ) ) {
				$entry = self::clean_entry( $extensions['wctas'][ $type ] );
				if ( $entry ) {
					self::$request_entries[ $type ] = $entry;
				}
			}
		}
	}

	/** All known selections: the order request wins over the (race-prone) session fallback. */
	private static function all_entries(): array {
		$entries = self::session_entries();
		foreach ( (array) self::$request_entries as $type => $entry ) {
			$entries[ $type ] = $entry;
		}
		return $entries;
	}

	/**
	 * Classic checkout field layout.
	 * Order: country (40) > province (41) > district (42) > neighborhood (43) > address_1 (50)
	 * > address_2 (60, optional) > postcode (WooCommerce default, optional) > phone (WooCommerce default).
	 */
	public static function checkout_fields( array $fields ): array {
		if ( ! self::enabled() ) {
			return $fields;
		}
		$settings   = self::settings();
		$cities     = self::city_options();
		$horizontal = 'yes' === $settings['horizontal'];
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( ! isset( $fields[ $type ] ) || ! is_array( $fields[ $type ] ) ) {
				continue;
			}
			$country  = $type . '_country';
			$state    = $type . '_state';
			$city     = $type . '_city';
			$address  = $type . '_address_1';
			$address2 = $type . '_address_2';
			$postcode = $type . '_postcode';

			if ( isset( $fields[ $type ][ $country ] ) ) {
				$fields[ $type ][ $country ]['default']  = 'TR';
				$fields[ $type ][ $country ]['priority'] = 40;
			}

			// WooCommerce's wc-country-select script rebuilds state options on country changes,
			// so the customer-facing province selector is plugin-owned. The selected province is
			// copied into the order's canonical state property while the order is created.
			unset( $fields[ $type ][ $state ] );

			$province_key                      = $type . '_tr_province';
			$fields[ $type ][ $province_key ] = array(
				'type'         => 'select',
				'label'        => __( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'required'     => 'yes' === $settings['require_city'],
				'class'        => $horizontal ? array( 'form-row-first', 'wctas-city-field', 'wctas-horizontal' ) : array( 'form-row-wide', 'wctas-city-field' ),
				'input_class'  => array( 'wctas-city' ),
				'options'      => array( '' => __( 'İl seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ) ) + $cities,
				'autocomplete' => 'address-level1',
				'priority'     => 41,
			);

			if ( isset( $fields[ $type ][ $city ] ) ) {
				$fields[ $type ][ $city ]['type']        = 'select';
				$fields[ $type ][ $city ]['options']     = array( '' => __( 'Önce il seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
				$fields[ $type ][ $city ]['label']       = __( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' );
				$fields[ $type ][ $city ]['class']       = $horizontal ? array( 'form-row-last', 'wctas-district-field', 'wctas-horizontal' ) : array( 'form-row-wide', 'wctas-district-field' );
				$fields[ $type ][ $city ]['input_class'] = array( 'wctas-district' );
				$fields[ $type ][ $city ]['priority']    = 42;
				$fields[ $type ][ $city ]['required']    = 'yes' === $settings['require_district'];
			}

			$neighborhood_key                      = $type . '_neighborhood';
			$fields[ $type ][ $neighborhood_key ] = array(
				'type'        => 'select',
				'label'       => __( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'required'    => 'yes' === $settings['require_neighborhood'],
				'class'       => array( 'form-row-wide', 'wctas-neighborhood-field' ),
				'input_class' => array( 'wctas-neighborhood' ),
				'options'     => array( '' => __( 'Önce ilçe seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ) ),
				'priority'    => 43,
			);

			// Single main address box. Neighborhood is stored separately; address_1 holds only the open address.
			if ( isset( $fields[ $type ][ $address ] ) ) {
				$fields[ $type ][ $address ]['priority']    = 50;
				$fields[ $type ][ $address ]['label']       = __( 'Açık Adres', '3rkadir-turkish-address-checkout-for-woocommerce' );
				$fields[ $type ][ $address ]['placeholder'] = __( 'Sokak, cadde, bina no, apartman, daire no', '3rkadir-turkish-address-checkout-for-woocommerce' );
				$fields[ $type ][ $address ]['class']       = array( 'form-row-wide', 'wctas-address-field' );
				// Open address is longer than a street line: wider, 3-row text area.
				$fields[ $type ][ $address ]['type']              = 'textarea';
				$fields[ $type ][ $address ]['custom_attributes'] = array( 'rows' => 3, 'maxlength' => 300 );
				$fields[ $type ][ $address ]['input_class']       = array( 'wctas-address-textarea' );
			}

			// Second address line: removed from the form unless enabled in the plugin settings.
			if ( 'yes' !== $settings['show_address_2'] ) {
				unset( $fields[ $type ][ $address2 ] );
			} elseif ( isset( $fields[ $type ][ $address2 ] ) ) {
				$fields[ $type ][ $address2 ]['priority']    = 60;
				$fields[ $type ][ $address2 ]['label']       = __( 'Adres satırı 2 (isteğe bağlı)', '3rkadir-turkish-address-checkout-for-woocommerce' );
				$fields[ $type ][ $address2 ]['label_class'] = array();
				$fields[ $type ][ $address2 ]['required']    = false;
				$fields[ $type ][ $address2 ]['class']       = array( 'form-row-wide', 'wctas-address-field' );
			}

			if ( 'yes' !== $settings['show_postcode'] ) {
				unset( $fields[ $type ][ $postcode ] );
			}
		}
		return $fields;
	}

	/** Ensure the default address schema remains intact. */
	public static function default_address_fields( array $fields ): array {
		return $fields;
	}

	/**
	 * Apply the postcode / second address line settings to the Checkout Block, which reads
	 * WooCommerce's country locale ("hidden" flag). Only active on the checkout page so
	 * My Account address forms keep WooCommerce's native behavior.
	 */
	public static function country_locale( $locale ) {
		if ( ! is_array( $locale ) || ! self::enabled() || ! self::is_checkout_context() ) {
			return $locale;
		}
		$settings = self::settings();
		$tr       = isset( $locale['TR'] ) && is_array( $locale['TR'] ) ? $locale['TR'] : array();
		$merge    = static function ( $base, array $extra ): array {
			return array_merge( is_array( $base ) ? $base : array(), $extra );
		};
		// WooCommerce's address-i18n.js re-labels and re-orders checkout fields with these locale values
		// whenever the country is Turkey (it would rename the open address to "Sokak adresi" and move
		// the district field after the address). Keep them identical to the plugin's own field layout.
		$tr['city']      = $merge( isset( $tr['city'] ) ? $tr['city'] : null, array(
			'label'    => __( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'priority' => 42,
			'required' => 'yes' === $settings['require_district'],
			// WooCommerce's address script re-applies locale classes; keep the side-by-side layout setting.
			'class'    => 'yes' === $settings['horizontal'] ? array( 'form-row-last', 'wctas-district-field', 'wctas-horizontal' ) : array( 'form-row-wide', 'wctas-district-field' ),
		) );
		$tr['address_1'] = $merge( isset( $tr['address_1'] ) ? $tr['address_1'] : null, array(
			'label'       => __( 'Açık Adres', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'placeholder' => __( 'Sokak, cadde, bina no, apartman, daire no', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'priority'    => 50,
			'class'       => array( 'form-row-wide', 'wctas-address-field' ),
		) );
		if ( 'yes' !== $settings['show_postcode'] ) {
			$tr['postcode'] = $merge( isset( $tr['postcode'] ) ? $tr['postcode'] : null, array( 'required' => false, 'hidden' => true ) );
		}
		if ( 'yes' !== $settings['show_address_2'] ) {
			$tr['address_2'] = $merge( isset( $tr['address_2'] ) ? $tr['address_2'] : null, array( 'required' => false, 'hidden' => true ) );
		} else {
			$tr['address_2'] = $merge( isset( $tr['address_2'] ) ? $tr['address_2'] : null, array(
				'label'       => __( 'Adres satırı 2 (isteğe bağlı)', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'placeholder' => '',
				'priority'    => 60,
				'required'    => false,
			) );
		}
		// The province is chosen with the plugin's own selector; WooCommerce's state field must not be required.
		$tr['state']  = $merge( isset( $tr['state'] ) ? $tr['state'] : null, array( 'required' => false, 'hidden' => true ) );
		$locale['TR'] = $tr;
		return $locale;
	}

	/**
	 * Checkout page (classic or block) or a Store API request made by the Checkout Block.
	 * The Store API validates addresses with the same country locale the block form was built with;
	 * without this the server would still demand WooCommerce's own "state" field for Turkey.
	 */
	private static function is_checkout_context(): bool {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return false !== strpos( $uri, '/wc/store' );
	}

	/** Returning customers: restore the saved province in the classic checkout; strip a legacy neighborhood prefix. */
	public static function checkout_get_value( $value, $input ) {
		if ( null !== $value || ! self::enabled() || ! is_string( $input ) ) {
			return $value;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return $value;
		}
		if ( preg_match( '/^(billing|shipping)_tr_province$/', $input, $province_match ) ) {
			$saved = self::state_name( (string) WC()->customer->{'get_' . $province_match[1] . '_state'}() );
			return '' !== $saved && in_array( $saved, array_column( self::cities(), 'name' ), true ) ? $saved : $value;
		}
		if ( ! preg_match( '/^(billing|shipping)_address_1$/', $input, $matches ) ) {
			return $value;
		}
		$type         = $matches[1];
		$address      = (string) WC()->customer->{'get_' . $type . '_address_1'}();
		$neighborhood = (string) WC()->customer->get_meta( $type . '_neighborhood' );
		$prefix       = $neighborhood . ' Mahallesi, ';
		if ( '' !== $neighborhood && 0 === strpos( $address, $prefix ) ) {
			return substr( $address, strlen( $prefix ) );
		}
		return $value;
	}

	/** The 81 provinces (id, name), one query per day instead of two per checkout view. */
	private static function cities(): array {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$cached = get_transient( self::CITIES_TRANSIENT );
		if ( is_array( $cached ) && $cached ) {
			$memo = $cached;
			return $memo;
		}
		global $wpdb;
		$table = WCTAS_Install::table( 'cities' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i ORDER BY name ASC', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$memo  = array();
		foreach ( (array) $rows as $row ) {
			$memo[] = array( 'id' => (int) $row['id'], 'name' => (string) $row['name'] );
		}
		if ( $memo ) {
			set_transient( self::CITIES_TRANSIENT, $memo, DAY_IN_SECONDS );
		}
		return $memo;
	}

	/** Load only 81 provinces; dependent lists are requested over AJAX. */
	private static function city_options(): array {
		$options = array();
		foreach ( self::cities() as $row ) {
			$options[ $row['name'] ] = $row['name'];
		}
		return $options;
	}

	/** Return province name => database ID map for dependent selectors. */
	private static function city_id_map(): array {
		$map = array();
		foreach ( self::cities() as $row ) {
			$map[ $row['name'] ] = $row['id'];
		}
		return $map;
	}

	/** Saved province/district/neighborhood of the logged-in or returning customer. */
	private static function customer_selection(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return array();
		}
		$out = array();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$province = self::state_name( (string) WC()->customer->{'get_' . $type . '_state'}() );
			$district = (string) WC()->customer->{'get_' . $type . '_city'}();
			if ( '' === $province || '' === $district ) {
				continue;
			}
			$out[ $type ] = array(
				'province'     => $province,
				'district'     => $district,
				'neighborhood' => (string) WC()->customer->get_meta( $type . '_neighborhood' ),
			);
		}
		return $out;
	}

	/** Is this checkout page built with the Checkout Block (otherwise: classic shortcode checkout)? */
	private static function is_blocks_checkout(): bool {
		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			return true;
		}
		$utils = '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils';
		return class_exists( $utils ) && method_exists( $utils, 'is_checkout_block_default' ) && (bool) $utils::is_checkout_block_default();
	}

	/** Enqueue frontend assets. */
	public static function enqueue_assets(): void {
		if ( ! self::enabled() || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		$settings = self::settings();
		$blocks   = self::is_blocks_checkout();
		wp_enqueue_style( 'wctas-checkout', WCTAS_URL . 'assets/css/checkout.css', array(), WCTAS_VERSION );
		if ( $blocks ) {
			// Fallback for themes/Block versions that ignore the locale "hidden" flag.
			$css = '';
			if ( 'yes' !== $settings['show_address_2'] ) {
				$css .= '.wc-block-components-address-form__address_2,.wc-block-components-address-form__address_2-toggle{display:none!important}';
			}
			if ( 'yes' !== $settings['show_postcode'] ) {
				$css .= '.wc-block-components-address-form__postcode{display:none!important}';
			}
			if ( '' !== $css ) {
				wp_add_inline_style( 'wctas-checkout', $css );
			}
		}
		$deps = array( 'jquery' );
		if ( $blocks ) {
			$deps[] = 'wp-data'; // the checkout store carries the selections with the order request.
		}
		wp_enqueue_script( 'wctas-checkout', WCTAS_URL . 'assets/js/checkout.js', $deps, WCTAS_VERSION, true );
		wp_localize_script( 'wctas-checkout', 'wctasData', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'dataUrl' => WCTAS_URL . 'data/',
			'horizontal' => 'yes' === self::settings()['horizontal'],
			'invoice' => WCTAS_Invoice::js_config(),
			'cities'  => (object) self::city_id_map(),
			'nonce'   => wp_create_nonce( 'wctas_checkout_nonce' ),
			'mode'    => $blocks ? 'blocks' : 'classic',
			'autoPostcode' => 'yes' === $settings['auto_postcode'] && 'yes' === $settings['show_postcode'] ? 1 : 0,
			'blocks'  => $blocks,
			'saved'   => $blocks ? (object) self::session_entries() : (object) array(),
			'customer' => (object) self::customer_selection(),
			'labels'  => array(
				'city'         => __( 'İl seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'district'     => __( 'İlçe seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'neighborhood' => __( 'Mahalle seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'loading'      => __( 'Yükleniyor…', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'empty'        => __( 'Kayıt bulunamadı', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'taxPlaceholder' => __( 'Vergi dairesi seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'provinceLbl'  => __( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'districtLbl'  => __( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'neighborhoodLbl' => __( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'districtErr'  => __( 'Lütfen ilçe seçiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'search'       => __( 'Ara…', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'noResult'     => __( 'Sonuç yok', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'close'        => __( 'Kapat', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			),
		) );
	}

	/** Convert a WooCommerce TR state code (TR34) to its name; names are returned unchanged. */
	public static function state_name( string $state ): string {
		if ( preg_match( '/^TR\d{2}$/', $state ) && function_exists( 'WC' ) && WC()->countries ) {
			$states = WC()->countries->get_states( 'TR' );
			if ( is_array( $states ) && isset( $states[ $state ] ) ) {
				return (string) $states[ $state ];
			}
		}
		return $state;
	}

	/** Read a string from classic checkout posted data. */
	private static function posted( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
	}

	/** Validate district/neighborhood relations in classic checkout ("required" is handled by WooCommerce itself). */
	public static function validate_classic_checkout( $data, $errors ): void {
		if ( ! self::enabled() || ! is_array( $data ) || ! ( $errors instanceof WP_Error ) ) {
			return;
		}
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( 'shipping' === $type && ( ! WC()->cart || ! WC()->cart->needs_shipping_address() ) ) {
				continue;
			}
			$country = self::posted( $data, $type . '_country' );
			if ( '' !== $country && 'TR' !== $country ) {
				continue;
			}
			$province     = self::posted( $data, $type . '_tr_province' );
			$district     = self::posted( $data, $type . '_city' );
			$neighborhood = self::posted( $data, $type . '_neighborhood' );
			if ( $province && $district && ! self::district_belongs_to_city( $district, $province ) ) {
				$errors->add( 'wctas_district_' . $type, __( 'Seçilen ilçe, seçilen ile ait değil.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( $district && $neighborhood && ! self::neighborhood_belongs_to_district( $neighborhood, $district ) ) {
				$errors->add( 'wctas_neighborhood_' . $type, __( 'Seçilen mahalle, seçilen ilçeye ait değil.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
		}
	}

	/**
	 * Save address parts for classic checkout.
	 * address_1 keeps ONLY the open address; address_2 is never touched.
	 */
	public static function save_classic_order( $order, $data ): void {
		if ( ! self::enabled() || ! ( $order instanceof WC_Order ) || ! is_array( $data ) ) {
			return;
		}
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( 'shipping' === $type && ( ! WC()->cart || ! WC()->cart->needs_shipping_address() ) ) {
				continue;
			}
			$province     = self::posted( $data, $type . '_tr_province' );
			$district     = self::posted( $data, $type . '_city' );
			$neighborhood = self::posted( $data, $type . '_neighborhood' );
			if ( $province ) {
				$order->{'set_' . $type . '_state'}( $province );
				$order->update_meta_data( '_tr_' . $type . '_city', $province );
			}
			if ( $district ) {
				$order->{'set_' . $type . '_city'}( $district );
				$order->update_meta_data( '_tr_' . $type . '_district', $district );
			}
			if ( $neighborhood ) {
				$order->update_meta_data( '_' . $type . '_neighborhood', $neighborhood );
				$order->update_meta_data( '_tr_' . $type . '_neighborhood', $neighborhood );
			}
		}
		$order->update_meta_data( '_tr_city', $order->get_billing_state() );
		$order->update_meta_data( '_tr_district', $order->get_billing_city() );
		$order->update_meta_data( '_tr_neighborhood', (string) $order->get_meta( '_tr_billing_neighborhood' ) );
	}

	/**
	 * Resolve the Checkout Block selections for one address type.
	 * Returns province/district/neighborhood strings (possibly empty).
	 *
	 * Candidates, best first: this type's own selection, then (when the block mounted only one address
	 * form, i.e. "use same address") the other type's selection if both addresses are identical.
	 * A candidate whose district no longer matches the order's city is stale and ignored.
	 */
	private static function block_entry( WC_Order $order, string $type, array $entries ): array {
		$empty      = array( 'province' => '', 'district' => '', 'neighborhood' => '' );
		$other      = 'billing' === $type ? 'shipping' : 'billing';
		$city       = (string) $order->{'get_' . $type . '_city'}();
		$candidates = array();
		if ( isset( $entries[ $type ] ) && is_array( $entries[ $type ] ) ) {
			$candidates[] = $entries[ $type ];
		}
		if ( isset( $entries[ $other ] ) && is_array( $entries[ $other ] ) ) {
			$same_city    = (string) $order->{'get_' . $type . '_city'}() === (string) $order->{'get_' . $other . '_city'}();
			$same_address = (string) $order->{'get_' . $type . '_address_1'}() === (string) $order->{'get_' . $other . '_address_1'}();
			if ( $same_city && $same_address ) {
				$candidates[] = $entries[ $other ];
			}
		}
		$entry = $empty;
		foreach ( $candidates as $candidate ) {
			$candidate = array_map( 'strval', array_merge( $empty, array_intersect_key( $candidate, $empty ) ) );
			if ( '' !== $city && '' !== $candidate['district'] && $candidate['district'] !== $city ) {
				continue; // Stale data from another selection.
			}
			$entry = $candidate;
			if ( '' !== $candidate['district'] && '' !== $candidate['neighborhood'] ) {
				break; // Complete selection.
			}
		}
		if ( '' === $entry['neighborhood'] ) {
			// Saved address card (no form mounted): reuse the neighborhood stored with the customer.
			$district    = '' !== $entry['district'] ? $entry['district'] : $city;
			$customer_id = (int) $order->get_customer_id();
			$saved       = $customer_id ? (string) get_user_meta( $customer_id, $type . '_neighborhood', true ) : '';
			if ( '' !== $saved && '' !== $district && self::neighborhood_belongs_to_district( $saved, $district ) ) {
				$entry['neighborhood'] = $saved;
			}
		}
		return $entry;
	}

	/**
	 * Server-side validation for the Checkout Block.
	 *
	 * The hook also fires for the draft-order PUT requests the block sends while the customer is still
	 * filling in the form; validating there made "Lütfen il/mahalle seçiniz" appear too early. Only the
	 * real order submission (POST) is validated.
	 */
	public static function validate_block_order( $order, $request = null ): void {
		if ( $request instanceof \WP_REST_Request && 'POST' !== strtoupper( (string) $request->get_method() ) ) {
			return;
		}
		self::capture_request_entries( $request );
		$previous = WCTAS_Order::$suspend;
		WCTAS_Order::$suspend = true; // read the raw open address, never the integration-composed one.
		try {
			self::validate_block_order_run( $order );
		} finally {
			WCTAS_Order::$suspend = $previous;
		}
	}

	private static function validate_block_order_run( $order ): void {
		if ( ! self::enabled() || ! ( $order instanceof WC_Order ) ) {
			return;
		}
		WCTAS_Invoice::validate_block( $order, self::$invoice_request );
		$settings = self::settings();
		$entries  = self::all_entries();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( 'shipping' === $type && ! $order->needs_shipping_address() ) {
				continue;
			}
			if ( 'TR' !== (string) $order->{'get_' . $type . '_country'}() ) {
				continue;
			}
			$entry        = self::block_entry( $order, $type, $entries );
			$province     = '' !== $entry['province'] ? $entry['province'] : self::state_name( (string) $order->{'get_' . $type . '_state'}() );
			$district     = '' !== $entry['district'] ? $entry['district'] : (string) $order->{'get_' . $type . '_city'}();
			$neighborhood = $entry['neighborhood'];
			if ( '' === $neighborhood ) {
				// Older cached scripts may still send "Mahalle Mahallesi, adres".
				$neighborhood = self::legacy_prefix_neighborhood( (string) $order->{'get_' . $type . '_address_1'}(), $district );
			}
			if ( 'yes' === $settings['require_city'] && '' === $province ) {
				self::block_error( 'wctas_province_required', __( 'Lütfen il seçiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( 'yes' === $settings['require_district'] && '' === $district ) {
				self::block_error( 'wctas_district_required', __( 'Lütfen ilçe seçiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( 'yes' === $settings['require_neighborhood'] && '' === $neighborhood ) {
				self::block_error( 'wctas_neighborhood_required', __( 'Lütfen mahalle seçiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( $province && $district && ! self::district_belongs_to_city( $district, $province ) ) {
				self::block_error( 'wctas_district_invalid', __( 'Seçilen ilçe, seçilen ile ait değil.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( $district && $neighborhood && ! self::neighborhood_belongs_to_district( $neighborhood, $district ) ) {
				self::block_error( 'wctas_neighborhood_invalid', __( 'Seçilen mahalle, seçilen ilçeye ait değil.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
		}
	}

	/** Abort a Checkout Block request with a visible error. */
	public static function block_error( string $code, string $message ): void {
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( $code, $message, 400 ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/** If the address starts with "<known neighborhood> Mahallesi, " return that neighborhood. */
	private static function legacy_prefix_neighborhood( string $address, string $district ): string {
		if ( '' !== $district && preg_match( '/^(.+?) Mahallesi,\s*/u', $address, $matches ) ) {
			$candidate = trim( $matches[1] );
			if ( self::neighborhood_belongs_to_district( $candidate, $district ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/** Persist Checkout Block selections: address_1 = open address only, parts stored separately. */
	public static function save_block_order( $order ): void {
		$previous = WCTAS_Order::$suspend;
		WCTAS_Order::$suspend = true;
		try {
			self::save_block_order_run( $order );
		} finally {
			WCTAS_Order::$suspend = $previous;
		}
	}

	private static function save_block_order_run( $order ): void {
		if ( ! self::enabled() || ! ( $order instanceof WC_Order ) ) {
			return;
		}
		WCTAS_Invoice::save_block( $order, self::$invoice_request );
		$entries = self::all_entries();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( 'shipping' === $type && ! $order->needs_shipping_address() ) {
				continue;
			}
			if ( 'TR' !== (string) $order->{'get_' . $type . '_country'}() ) {
				continue;
			}
			$entry        = self::block_entry( $order, $type, $entries );
			$province     = '' !== $entry['province'] ? $entry['province'] : self::state_name( (string) $order->{'get_' . $type . '_state'}() );
			$district     = '' !== $entry['district'] ? $entry['district'] : (string) $order->{'get_' . $type . '_city'}();
			$neighborhood = $entry['neighborhood'];
			$address      = (string) $order->{'get_' . $type . '_address_1'}();

			// Strip a "Mahalle Mahallesi, " prefix (older cached scripts) so address_1 holds only the open address.
			if ( preg_match( '/^(.+?) Mahallesi,\s*(.*)$/u', $address, $matches ) ) {
				$candidate = trim( $matches[1] );
				$matches_selection = '' !== $neighborhood ? ( $candidate === $neighborhood ) : ( '' !== $district && self::neighborhood_belongs_to_district( $candidate, $district ) );
				if ( $matches_selection ) {
					$neighborhood = $candidate;
					$order->{'set_' . $type . '_address_1'}( sanitize_text_field( $matches[2] ) );
				}
			}

			if ( $province ) {
				$order->{'set_' . $type . '_state'}( $province );
				$order->update_meta_data( '_tr_' . $type . '_city', $province );
			}
			if ( $district ) {
				$order->{'set_' . $type . '_city'}( $district );
				$order->update_meta_data( '_tr_' . $type . '_district', $district );
			}
			if ( $neighborhood ) {
				$order->update_meta_data( '_' . $type . '_neighborhood', $neighborhood );
				$order->update_meta_data( '_tr_' . $type . '_neighborhood', $neighborhood );
				$customer_id = (int) $order->get_customer_id();
				if ( $customer_id ) {
					update_user_meta( $customer_id, $type . '_neighborhood', $neighborhood );
				}
			}
		}
		$order->update_meta_data( '_tr_city', $order->get_billing_state() );
		$order->update_meta_data( '_tr_district', $order->get_billing_city() );
		$order->update_meta_data( '_tr_neighborhood', (string) $order->get_meta( '_tr_billing_neighborhood' ) );
		$order->save();
	}

	/** Check district/city relation by their stored names. */
	private static function district_belongs_to_city( string $district, string $city ): bool {
		global $wpdb;
		$cities    = WCTAS_Install::table( 'cities' );
		$districts = WCTAS_Install::table( 'districts' );
		$count     = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i d INNER JOIN %i c ON c.id=d.city_id WHERE d.name=%s AND c.name=%s', $districts, $cities, $district, $city ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $count > 0;
	}

	/** Check neighborhood/district relation by their stored names. */
	private static function neighborhood_belongs_to_district( string $neighborhood, string $district ): bool {
		global $wpdb;
		$districts     = WCTAS_Install::table( 'districts' );
		$neighborhoods = WCTAS_Install::table( 'neighborhoods' );
		$count         = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i n INNER JOIN %i d ON d.id=n.district_id WHERE n.name=%s AND d.name=%s', $neighborhoods, $districts, $neighborhood, $district ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $count > 0;
	}
}
