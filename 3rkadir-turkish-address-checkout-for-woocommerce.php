<?php
/**
 * Plugin Name: 3r-Türkiye, İl, İlçe Seçme Eklentisi
 * Description: Türkçe: WooCommerce ödeme sayfasına il, ilçe, mahalle seçimi, T.C. Kimlik/Vergi Kimlik No doğrulama ve otomatik vergi dairesi ekler. English: Turkish province, district and neighborhood selection, tax number validation and automatic tax office for the WooCommerce checkout.
 * Version: 1.3.10
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * Author: 3rkadir
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: 3rkadir-turkish-address-checkout-for-woocommerce
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

// The plugin was renamed (new slug). If the old copy is still active, stay out of its way instead of redeclaring its classes.
if ( defined( 'WCTAS_VERSION' ) ) {
	add_action( 'admin_notices', static function (): void {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Eski sürüm hâlâ etkin. Lütfen eski "Türkiye İl İlçe Mahalle Eklentisi" eklentisini devre dışı bırakıp silin (ayarlar ve adres verisi korunur). / The old version is still active. Please deactivate and delete the old plugin (settings and address data are kept).', '3rkadir-turkish-address-checkout-for-woocommerce' ) . '</p></div>';
	} );
	return;
}

define( 'WCTAS_VERSION', '1.3.10' );
// Version of the bundled CSV data. Bump only when data/turkiye-il-ilce-mahalle.csv changes
// (a re-import of ~32.000 rows is triggered when this differs from the stored value).
define( 'WCTAS_DATA_VERSION', '1.3.0' );
define( 'WCTAS_FILE', __FILE__ );
define( 'WCTAS_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCTAS_URL', plugin_dir_url( __FILE__ ) );

require_once WCTAS_PATH . 'includes/class-install.php';
require_once WCTAS_PATH . 'includes/class-ajax.php';
require_once WCTAS_PATH . 'includes/class-validator.php';
require_once WCTAS_PATH . 'includes/class-invoice.php';
require_once WCTAS_PATH . 'includes/class-checkout.php';
require_once WCTAS_PATH . 'includes/class-order.php';
require_once WCTAS_PATH . 'includes/class-admin.php';

/** Main plugin bootstrap. */
final class WCTAS_Plugin {
	/** @var WCTAS_Plugin|null */
	private static ?WCTAS_Plugin $instance = null;

	/** Return the singleton instance. */
	public static function instance(): WCTAS_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Register plugin services. */
	private function __construct() {
		add_action( 'plugins_loaded', array( 'WCTAS_Install', 'maybe_import_bundled_data' ), 5 );
		// Must be registered before plugins_loaded finishes: WooCommerce Blocks fires this early.
		add_action( 'woocommerce_blocks_loaded', array( 'WCTAS_Checkout', 'register_store_api' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_action( 'init', array( 'WCTAS_Ajax', 'init' ) );
		add_action( 'init', array( 'WCTAS_Checkout', 'init' ) );
		add_action( 'init', array( 'WCTAS_Invoice', 'init' ) );
		add_action( 'init', array( 'WCTAS_Order', 'init' ) );
		add_action( 'plugins_loaded', array( 'WCTAS_Admin', 'init' ), 20 );
	}

	/** Declare HPOS compatibility. */
	public function declare_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCTAS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WCTAS_FILE, true );
		}
	}
}

register_activation_hook( __FILE__, array( 'WCTAS_Install', 'activate' ) );
WCTAS_Plugin::instance();
