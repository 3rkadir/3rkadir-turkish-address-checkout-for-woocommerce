<?php
/**
 * Invoice details at checkout: individual (T.C. Kimlik No) or corporate (company, tax office, VKN).
 *
 * Classic checkout uses real WooCommerce billing fields; the Checkout Block sends the same data with the
 * order request (extensions.wctas.invoice). Numbers are checksum-validated on the server.
 * Order meta: _billing_wctas_invoice_type, _billing_wctas_tckn, _billing_wctas_tax_office, _billing_wctas_vkn.
 */
defined( 'ABSPATH' ) || exit;

final class WCTAS_Invoice {
	private const TYPES = array( 'individual', 'corporate' );

	public static function init(): void {
		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'checkout_fields' ), 40 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 30, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic' ), 40, 2 );
		add_action( 'woocommerce_checkout_update_customer', array( __CLASS__, 'forget_on_customer' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin_box' ) );
	}

	public static function enabled(): bool {
		return 'yes' === WCTAS_Checkout::settings()['invoice'] && class_exists( 'WooCommerce' );
	}

	private static function tckn_required(): bool {
		return 'yes' === WCTAS_Checkout::settings()['tckn_required'];
	}

	/** Sanitised invoice data (empty strings for anything missing or malformed). */
	public static function clean( $data ): array {
		$data = is_array( $data ) ? $data : array();
		$type = isset( $data['type'] ) && is_scalar( $data['type'] ) ? (string) $data['type'] : '';
		$text = static function ( $v, int $max ): string {
			$v = is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
			return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max, 'UTF-8' ) : substr( $v, 0, $max );
		};
		return array(
			'type'       => in_array( $type, self::TYPES, true ) ? $type : 'individual',
			'tckn'       => substr( WCTAS_Validator::digits( is_scalar( $data['tckn'] ?? '' ) ? (string) ( $data['tckn'] ?? '' ) : '' ), 0, 11 ),
			'company'    => $text( $data['company'] ?? '', 120 ),
			'tax_office' => $text( $data['tax_office'] ?? '', 60 ),
			'vkn'        => substr( WCTAS_Validator::digits( is_scalar( $data['vkn'] ?? '' ) ? (string) ( $data['vkn'] ?? '' ) : '' ), 0, 10 ),
		);
	}

	/** First problem as array( code, message ), or null when the data is acceptable. */
	public static function problem( array $d ): ?array {
		if ( 'corporate' === $d['type'] ) {
			if ( strlen( $d['company'] ) < 2 ) {
				return array( 'wctas_company_required', __( 'Lütfen firma ünvanını giriniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( ! WCTAS_Validator::tax_office( $d['tax_office'] ) ) {
				return array( 'wctas_tax_office_invalid', __( 'Lütfen vergi dairesini giriniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			if ( ! WCTAS_Validator::vkn( $d['vkn'] ) ) {
				return array( 'wctas_vkn_invalid', __( 'Geçerli bir Vergi Kimlik No (10 hane) giriniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
			return null;
		}
		if ( '' === $d['tckn'] ? self::tckn_required() : true ) {
			if ( ! WCTAS_Validator::tckn( $d['tckn'] ) ) {
				return array( 'wctas_tckn_invalid', __( 'Geçerli bir T.C. Kimlik No (11 hane) giriniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ) );
			}
		}
		return null;
	}

	/** Settings handed to the checkout script. */
	public static function js_config(): array {
		return array(
			'enabled'      => self::enabled(),
			'tcknRequired' => self::tckn_required(),
			'taxData'      => is_readable( WCTAS_PATH . 'data/vergi-daireleri.json' ),
			'labels'       => array(
				'title'      => __( 'Fatura Bilgileri', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'individual' => __( 'Bireysel', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'corporate'  => __( 'Kurumsal', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'tckn'       => self::tckn_required() ? __( 'T.C. Kimlik No', '3rkadir-turkish-address-checkout-for-woocommerce' ) : __( 'T.C. Kimlik No (isteğe bağlı)', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'company'    => __( 'Firma Ünvanı', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'taxOffice'  => __( 'Vergi Dairesi', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'vkn'        => __( 'Vergi Kimlik No (VKN)', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'tcknErr'    => __( 'Geçerli bir T.C. Kimlik No (11 hane) giriniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'vknErr'     => __( 'Geçerli bir Vergi Kimlik No (10 hane) giriniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'requiredErr' => __( 'Bu alan zorunludur.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			),
		);
	}

	/* ---------------------------- classic ----------------------------- */

	public static function checkout_fields( array $fields ): array {
		if ( ! isset( $fields['billing'] ) || ! is_array( $fields['billing'] ) ) {
			return $fields;
		}
		$l = self::js_config()['labels'];
		unset( $fields['billing']['billing_company'] ); // replaced by the corporate "Firma Ünvanı" below.
		$base = array( 'required' => false, 'class' => array( 'form-row-wide', 'wctas-inv' ) );
		$fields['billing']['billing_wctas_invoice_type'] = array_merge( $base, array(
			'type'     => 'select',
			'label'    => $l['title'],
			'options'  => array( 'individual' => $l['individual'], 'corporate' => $l['corporate'] ),
			'default'  => 'individual',
			'priority' => 120,
		) );
		$fields['billing']['billing_wctas_tckn'] = array_merge( $base, array(
			'label'             => $l['tckn'],
			'priority'          => 121,
			'class'             => array( 'form-row-wide', 'wctas-inv', 'wctas-inv-individual' ),
			'custom_attributes' => array( 'inputmode' => 'numeric', 'maxlength' => 11, 'autocomplete' => 'off' ),
		) );
		$fields['billing']['billing_wctas_company'] = array_merge( $base, array(
			'label'             => $l['company'],
			'priority'          => 122,
			'class'             => array( 'form-row-wide', 'wctas-inv', 'wctas-inv-corporate' ),
			'autocomplete'      => 'organization',
			'custom_attributes' => array( 'maxlength' => 120 ),
		) );
		$fields['billing']['billing_wctas_tax_office'] = array_merge( $base, array(
			'label'             => $l['taxOffice'],
			'priority'          => 123,
			'class'             => array( 'form-row-first', 'wctas-inv', 'wctas-inv-corporate' ),
			'custom_attributes' => array( 'maxlength' => 60 ),
		) );
		$fields['billing']['billing_wctas_vkn'] = array_merge( $base, array(
			'label'             => $l['vkn'],
			'priority'          => 124,
			'class'             => array( 'form-row-last', 'wctas-inv', 'wctas-inv-corporate' ),
			'custom_attributes' => array( 'inputmode' => 'numeric', 'maxlength' => 10, 'autocomplete' => 'off' ),
		) );
		return $fields;
	}

	private static function posted_invoice( array $data ): array {
		return self::clean( array(
			'type'       => $data['billing_wctas_invoice_type'] ?? '',
			'tckn'       => $data['billing_wctas_tckn'] ?? '',
			'company'    => $data['billing_wctas_company'] ?? '',
			'tax_office' => $data['billing_wctas_tax_office'] ?? '',
			'vkn'        => $data['billing_wctas_vkn'] ?? '',
		) );
	}

	public static function validate_classic( $data, $errors ): void {
		if ( ! is_array( $data ) || ! ( $errors instanceof WP_Error ) || 'TR' !== (string) ( $data['billing_country'] ?? 'TR' ) ) {
			return;
		}
		$problem = self::problem( self::posted_invoice( $data ) );
		if ( $problem ) {
			$errors->add( $problem[0], $problem[1] );
		}
	}

	/** Store only what belongs to the chosen invoice type (an individual's order never keeps a VKN, and vice versa). */
	public static function save_classic( $order, $data ): void {
		if ( $order instanceof WC_Order && is_array( $data ) ) {
			self::store( $order, self::posted_invoice( $data ) );
		}
	}

	/** WooCommerce copies every posted billing_* field to the customer profile; do not keep national ID numbers there. */
	public static function forget_on_customer( $customer ): void {
		if ( $customer instanceof WC_Customer ) {
			$customer->delete_meta_data( 'billing_wctas_tckn' );
		}
	}

	/* ---------------------------- blocks ------------------------------ */

	public static function validate_block( $order, $data ): void {
		if ( ! self::enabled() || ! ( $order instanceof WC_Order ) || 'TR' !== (string) $order->get_billing_country() ) {
			return;
		}
		$problem = self::problem( self::clean( $data ) );
		if ( $problem ) {
			WCTAS_Checkout::block_error( $problem[0], $problem[1] );
		}
	}

	public static function save_block( $order, $data ): void {
		if ( self::enabled() && $order instanceof WC_Order && 'TR' === (string) $order->get_billing_country() ) {
			self::store( $order, self::clean( $data ) );
		}
	}

	private static function store( WC_Order $order, array $d ): void {
		$corporate = 'corporate' === $d['type'];
		$order->update_meta_data( '_billing_wctas_invoice_type', $d['type'] );
		$order->update_meta_data( '_billing_wctas_tckn', $corporate ? '' : $d['tckn'] );
		$order->update_meta_data( '_billing_wctas_tax_office', $corporate ? $d['tax_office'] : '' );
		$order->update_meta_data( '_billing_wctas_vkn', $corporate ? $d['vkn'] : '' );
		$order->update_meta_data( '_billing_wctas_company', $corporate ? $d['company'] : '' );
		if ( $corporate ) {
			$order->set_billing_company( $d['company'] );
		}
	}

	/** Order screen: invoice details under the billing address (admins only; never printed in customer emails). */
	public static function admin_box( $order ): void {
		if ( ! ( $order instanceof WC_Order ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$type = (string) $order->get_meta( '_billing_wctas_invoice_type' );
		if ( '' === $type ) {
			return;
		}
		$rows = 'corporate' === $type
			? array(
				__( 'Fatura tipi', '3rkadir-turkish-address-checkout-for-woocommerce' )       => __( 'Kurumsal', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				__( 'Firma ünvanı', '3rkadir-turkish-address-checkout-for-woocommerce' )      => (string) $order->get_meta( '_billing_wctas_company' ),
				__( 'Vergi dairesi', '3rkadir-turkish-address-checkout-for-woocommerce' )     => (string) $order->get_meta( '_billing_wctas_tax_office' ),
				__( 'Vergi kimlik no', '3rkadir-turkish-address-checkout-for-woocommerce' )   => (string) $order->get_meta( '_billing_wctas_vkn' ),
			)
			: array(
				__( 'Fatura tipi', '3rkadir-turkish-address-checkout-for-woocommerce' )       => __( 'Bireysel', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				__( 'T.C. kimlik no', '3rkadir-turkish-address-checkout-for-woocommerce' )    => (string) $order->get_meta( '_billing_wctas_tckn' ),
			);
		echo '<p class="wctas-order-address">';
		foreach ( $rows as $label => $value ) {
			if ( '' !== $value ) {
				printf( '<strong>%s:</strong> %s<br>', esc_html( $label ), esc_html( $value ) );
			}
		}
		echo '</p>';
	}
}
