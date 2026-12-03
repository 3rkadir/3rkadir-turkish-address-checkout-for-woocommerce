<?php
/** Order / customer address display. Neighborhood and open address are stored separately and combined only for display. */
defined( 'ABSPATH' ) || exit;

class WCTAS_Order {
	/** True while the plugin itself reads order addresses (must see the raw open address). */
	public static bool $suspend = false;

	/** Register order display hooks. */
	public static function init(): void {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'display_admin_address' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'display_admin_shipping' ) );
		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'admin_fields' ) );
		add_filter( 'woocommerce_admin_shipping_fields', array( __CLASS__, 'admin_fields' ) );
		add_filter( 'woocommerce_order_formatted_billing_address', array( __CLASS__, 'format_billing' ), 20, 2 );
		add_filter( 'woocommerce_order_formatted_shipping_address', array( __CLASS__, 'format_shipping' ), 20, 2 );
		add_filter( 'woocommerce_order_get_billing_address_1', array( __CLASS__, 'integration_billing' ), 20, 2 );
		add_filter( 'woocommerce_order_get_shipping_address_1', array( __CLASS__, 'integration_shipping' ), 20, 2 );
		add_filter( 'woocommerce_my_account_my_address_formatted_address', array( __CLASS__, 'format_account_address' ), 20, 3 );
	}

	/** Neighborhood saved on an order ("_billing_neighborhood" is editable in admin, "_tr_*" is the plugin's own copy). */
	public static function neighborhood_of( WC_Order $order, string $type ): string {
		foreach ( array( '_' . $type . '_neighborhood', '_tr_' . $type . '_neighborhood' ) as $key ) {
			$value = (string) $order->get_meta( $key );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Combine neighborhood and open address for DISPLAY ONLY ("Mahalle Mahallesi, açık adres").
	 * Orders created by 1.1.6 already contain the prefix in address_1; it is not duplicated.
	 */
	public static function compose_address( string $neighborhood, string $address ): string {
		$neighborhood = trim( $neighborhood );
		$address      = trim( $address );
		if ( '' === $neighborhood ) {
			return $address;
		}
		$prefix = $neighborhood . ' Mahallesi';
		if ( '' !== $address && 0 === strpos( $address, $prefix ) ) {
			return $address;
		}
		return '' === $address ? $prefix : $prefix . ', ' . $address;
	}

	/** Open address without a legacy "Mahalle Mahallesi, " prefix. */
	private static function open_address( string $neighborhood, string $address ): string {
		$prefix = trim( $neighborhood ) . ' Mahallesi, ';
		if ( '' !== trim( $neighborhood ) && 0 === strpos( $address, $prefix ) ) {
			return substr( $address, strlen( $prefix ) );
		}
		return $address;
	}

	/** Add an editable "Mahalle" field to the admin order address editor. */
	public static function admin_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		$result = array();
		foreach ( $fields as $key => $field ) {
			$result[ $key ] = $field;
			if ( 'city' === $key ) {
				$result['neighborhood'] = array(
					'label'         => __( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ),
					'show'          => false,
					'wrapper_class' => 'form-field-wide',
				);
			}
		}
		if ( ! isset( $result['neighborhood'] ) ) {
			$result['neighborhood'] = array(
				'label'         => __( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'show'          => false,
				'wrapper_class' => 'form-field-wide',
			);
		}
		return $result;
	}

	/**
	 * Optional: let integrations (cargo plugins such as Geliver, whose API has no neighborhood field)
	 * receive "Mahalle Mahallesi, açık adres" from get_*_address_1(). The stored value stays clean and
	 * admin edit screens (edit context) are not affected.
	 */
	public static function integration_billing( $value, $order ) {
		return self::integration_address( $value, $order, 'billing' );
	}

	public static function integration_shipping( $value, $order ) {
		return self::integration_address( $value, $order, 'shipping' );
	}

	private static function integration_address( $value, $order, string $type ) {
		if ( self::$suspend || ! is_string( $value ) || ! ( $order instanceof WC_Order ) ) {
			return $value;
		}
		$settings = WCTAS_Checkout::settings();
		if ( 'yes' !== $settings['integration_address'] ) {
			return $value;
		}
		$neighborhood = self::neighborhood_of( $order, $type );
		return '' === $neighborhood ? $value : self::compose_address( $neighborhood, $value );
	}

	/** Formatted billing address (admin, emails, thank-you page, invoices that use WooCommerce formatting). */
	public static function format_billing( $address, $order ) {
		return self::format_order_address( $address, $order, 'billing' );
	}

	/** Formatted shipping address. */
	public static function format_shipping( $address, $order ) {
		return self::format_order_address( $address, $order, 'shipping' );
	}

	private static function format_order_address( $address, $order, string $type ) {
		if ( ! is_array( $address ) || ! ( $order instanceof WC_Order ) ) {
			return $address;
		}
		$neighborhood = self::neighborhood_of( $order, $type );
		if ( '' !== $neighborhood ) {
			$address['address_1'] = self::compose_address( $neighborhood, isset( $address['address_1'] ) ? (string) $address['address_1'] : '' );
		}
		return $address;
	}

	/** Customer "My Account > Addresses" display. */
	public static function format_account_address( $address, $customer_id, $type ) {
		if ( ! is_array( $address ) || ! in_array( $type, array( 'billing', 'shipping' ), true ) || ! $customer_id ) {
			return $address;
		}
		$neighborhood = (string) get_user_meta( (int) $customer_id, $type . '_neighborhood', true );
		if ( '' !== $neighborhood ) {
			$address['address_1'] = self::compose_address( $neighborhood, isset( $address['address_1'] ) ? (string) $address['address_1'] : '' );
		}
		return $address;
	}

	/** Display billing metadata in the order edit screen. */
	public static function display_admin_address( $order ): void {
		if ( $order instanceof WC_Order ) {
			self::display_values( $order, 'billing' );
		}
	}

	/** Display shipping metadata in the order edit screen. */
	public static function display_admin_shipping( $order ): void {
		if ( $order instanceof WC_Order ) {
			self::display_values( $order, 'shipping' );
		}
	}

	/** Render escaped values. */
	private static function display_values( WC_Order $order, string $type ): void {
		$city         = WCTAS_Checkout::state_name( (string) $order->{'get_' . $type . '_state'}() );
		$district     = (string) $order->{'get_' . $type . '_city'}();
		$neighborhood = self::neighborhood_of( $order, $type );
		if ( '' === $city ) {
			$city = (string) $order->get_meta( '_tr_' . $type . '_city' );
		}
		if ( '' === $district ) {
			$district = (string) $order->get_meta( '_tr_' . $type . '_district' );
		}
		if ( ! $city && ! $district && ! $neighborhood ) {
			return;
		}
		$address1 = self::open_address( $neighborhood, (string) $order->{'get_' . $type . '_address_1'}() );
		$address2 = (string) $order->{'get_' . $type . '_address_2'}();
		echo '<p class="wctas-order-address"><strong>' . esc_html__( 'Türkiye Adres Bilgileri', '3rkadir-turkish-address-checkout-for-woocommerce' ) . '</strong><br>';
		printf( '<strong>%s:</strong> %s<br>', esc_html__( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ), esc_html( $city ) );
		printf( '<strong>%s:</strong> %s<br>', esc_html__( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ), esc_html( $district ) );
		printf( '<strong>%s:</strong> %s<br>', esc_html__( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ), esc_html( $neighborhood ) );
		printf( '<strong>%s:</strong> %s', esc_html__( 'Açık Adres', '3rkadir-turkish-address-checkout-for-woocommerce' ), esc_html( $address1 ) );
		if ( '' !== $address2 ) {
			printf( '<br><strong>%s:</strong> %s', esc_html__( 'Adres Satırı 2', '3rkadir-turkish-address-checkout-for-woocommerce' ), esc_html( $address2 ) );
		}
		echo '</p>';
	}
}
