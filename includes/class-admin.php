<?php
/** Admin settings and manual address data management. */
defined( 'ABSPATH' ) || exit;

class WCTAS_Admin {
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wctas_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_wctas_add_item', array( __CLASS__, 'add_item' ) );
		add_action( 'admin_post_wctas_set_postcode', array( __CLASS__, 'set_postcode' ) );
		add_action( 'wp_ajax_wctas_admin_districts', array( __CLASS__, 'ajax_districts' ) );
		add_action( 'wp_ajax_wctas_admin_neighborhoods', array( __CLASS__, 'ajax_neighborhoods' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'dependency_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WCTAS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/** Fixed, translatable admin messages (the URL only carries a short code). */
	private static function notices(): array {
		return array(
			'settings_saved' => __( 'Ayarlar kaydedildi.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'invalid_item'   => __( 'Kayıt türü veya adı geçersiz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'need_city'      => __( 'İlçe eklemek için geçerli bir il seçmelisiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'need_district'  => __( 'Mahalle eklemek için geçerli bir ilçe seçmelisiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'add_failed'     => __( 'Kayıt eklenemedi. Aynı ad ve üst kayıt daha önce eklenmiş olabilir.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'added'          => __( 'Yeni kayıt başarıyla eklendi.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'postcode_saved'   => __( 'Posta kodu kaydedildi.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'postcode_invalid' => __( 'Geçerli bir mahalle seçip 5 haneli posta kodu girmelisiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			'postcode_failed'  => __( 'Posta kodu kaydedilemedi.', '3rkadir-turkish-address-checkout-for-woocommerce' ),
		);
	}

	/** Load the small admin script only on the plugin's settings page. */
	public static function enqueue( string $hook ): void {
		if ( 'woocommerce_page_wctas-settings' !== $hook && 'settings_page_wctas-settings' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wctas-admin', WCTAS_URL . 'assets/css/admin.css', array(), WCTAS_VERSION );
		wp_enqueue_script( 'wctas-admin', WCTAS_URL . 'assets/js/admin.js', array(), WCTAS_VERSION, true );
		wp_localize_script( 'wctas-admin', 'wctasAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wctas_admin_nonce' ),
			'labels'  => array(
				'district'     => __( 'İlçe seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'neighborhood' => __( 'Mahalle seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'noPostcode'   => __( 'posta kodu yok', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'empty'        => __( 'Kayıt bulunamadı', '3rkadir-turkish-address-checkout-for-woocommerce' ),
				'error'        => __( 'Liste yüklenemedi', '3rkadir-turkish-address-checkout-for-woocommerce' ),
			),
		) );
	}

	/** "Ayarlar" shortcut on the Plugins screen. */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Ayarlar', '3rkadir-turkish-address-checkout-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/** Warn when WooCommerce is not active. */
	public static function dependency_notice(): void {
		if ( class_exists( 'WooCommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( '3r-Türkiye, İl, İlçe Seçme Eklentisi çalışmak için WooCommerce eklentisinin etkin olmasını gerektirir.', '3rkadir-turkish-address-checkout-for-woocommerce' ) . '</p></div>';
	}

	/**
	 * Capability that opens the settings: shop managers (manage_woocommerce) and, as a fallback for sites where that
	 * capability was removed or renamed by a role plugin, administrators (manage_options).
	 */
	public static function cap(): string {
		$cap = current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'manage_options' ) ? 'manage_woocommerce' : 'manage_options';
		return (string) apply_filters( 'wctas_capability', $cap );
	}

	/** Parent menu: WooCommerce when it is active, otherwise Settings so the page never becomes unreachable. */
	private static function parent_slug(): string {
		return class_exists( 'WooCommerce' ) ? 'woocommerce' : 'options-general.php';
	}

	public static function page_url(): string {
		return admin_url( ( 'woocommerce' === self::parent_slug() ? 'admin.php' : 'options-general.php' ) . '?page=wctas-settings' );
	}

	public static function menu(): void {
		add_submenu_page( self::parent_slug(), __( '3r-Türkiye, İl, İlçe Seçme Eklentisi', '3rkadir-turkish-address-checkout-for-woocommerce' ), __( '3r-Türkiye, İl, İlçe Seçme Eklentisi', '3rkadir-turkish-address-checkout-for-woocommerce' ), self::cap(), 'wctas-settings', array( __CLASS__, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( self::cap() ) ) { return; }
		$settings    = WCTAS_Checkout::settings();
		$notice_code = isset( $_GET['wctas_notice'] ) ? sanitize_key( wp_unslash( $_GET['wctas_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notices     = self::notices();
		$notice      = isset( $notices[ $notice_code ] ) ? $notices[ $notice_code ] : '';
		global $wpdb;
		$cities_table        = WCTAS_Install::table( 'cities' );
		$districts_table     = WCTAS_Install::table( 'districts' );
		$neighborhoods_table = WCTAS_Install::table( 'neighborhoods' );
		$cities    = $wpdb->get_results( $wpdb->prepare( 'SELECT id,name FROM %i ORDER BY name', $cities_table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$districts = $wpdb->get_results( $wpdb->prepare( 'SELECT d.id,d.name,c.name AS city_name FROM %i d INNER JOIN %i c ON c.id=d.city_id ORDER BY c.name,d.name', $districts_table, $cities_table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$counts = array(
			'cities'        => count( $cities ),
			'districts'     => count( $districts ),
			'neighborhoods' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neighborhoods_table ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		$tax_offices = is_readable( WCTAS_PATH . 'data/vergi-daireleri.json' ) ? 860 : 0;
		?>
		<div class="wrap wctas-admin" id="wctas-admin">
			<h1 class="screen-reader-text"><?php echo esc_html__( '3r-Türkiye, İl, İlçe Seçme Eklentisi', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h1>
			<header class="wctas-hero">
				<div class="wctas-brand">
					<span class="wctas-logo" aria-hidden="true">3R</span>
					<div>
						<strong class="wctas-title"><?php echo esc_html__( 'Türkiye, İl, İlçe Seçme', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></strong>
						<span class="wctas-sub"><?php echo esc_html( sprintf( /* translators: %s: plugin version */ __( 'WooCommerce adres sistemi · v%s', '3rkadir-turkish-address-checkout-for-woocommerce' ), WCTAS_VERSION ) ); ?></span>
					</div>
				</div>
				<nav class="wctas-tabs" role="tablist" aria-label="<?php echo esc_attr__( 'Ayar sekmeleri', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?>">
					<button type="button" role="tab" data-tab="genel" class="is-active"><?php esc_html_e( 'Genel', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></button>
					<button type="button" role="tab" data-tab="gorunum"><?php esc_html_e( 'Görünüm', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></button>
					<button type="button" role="tab" data-tab="fatura"><?php esc_html_e( 'Fatura', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></button>
					<button type="button" role="tab" data-tab="veri"><?php esc_html_e( 'Adres Verisi', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></button>
					<button type="button" role="tab" data-tab="premium" class="wctas-tab-premium"><?php esc_html_e( '★ Premium', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></button>
				</nav>
			</header>

			<?php if ( $notice ) : ?><div class="wctas-notice" role="status"><?php echo esc_html( $notice ); ?></div><?php endif; ?>

			<form id="wctas-settings-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wctas_save_settings">
				<?php wp_nonce_field( 'wctas_save_settings' ); ?>
			</form>

			<section class="wctas-panel is-active" data-panel="genel">
				<div class="wctas-card">
					<h2><?php esc_html_e( 'Eklenti', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
					<?php self::toggle( 'enabled', __( 'Eklentiyi aktif et', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings, __( 'Kapalıyken ödeme sayfası WooCommerce varsayılan alanlarını kullanır.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); ?>
				</div>
				<div class="wctas-card">
					<h2><?php esc_html_e( 'Zorunlu alanlar', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
					<?php self::toggle( 'require_city', __( 'İl zorunlu', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings ); ?>
					<?php self::toggle( 'require_district', __( 'İlçe zorunlu', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings ); ?>
					<?php self::toggle( 'require_neighborhood', __( 'Mahalle zorunlu', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings ); ?>
				</div>
				<div class="wctas-card">
					<h2><?php esc_html_e( 'Entegrasyon', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
					<?php self::toggle( 'integration_address', __( 'Kargo entegrasyonlarına mahalleyi adresle birlikte ver', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings, __( 'Geliver gibi kargo eklentileri için adres "Mahalle Mahallesi, açık adres" biçiminde iletilir.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); ?>
				</div>
			</section>

			<section class="wctas-panel" data-panel="gorunum" hidden>
				<div class="wctas-grid">
					<div class="wctas-card">
						<h2><?php esc_html_e( 'Alan düzeni', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
						<?php self::toggle( 'horizontal', __( 'İl ve ilçeyi yan yana göster', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings ); ?>
						<?php self::toggle( 'show_postcode', __( 'Posta kodu alanını göster', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings ); ?>
						<?php self::toggle( 'auto_postcode', __( 'Posta kodunu otomatik doldur', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings, __( 'Mahalle seçilince kayıtlı posta kodu yazılır; müşteri değiştirebilir.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); ?>
						<?php self::toggle( 'show_address_2', __( 'İkinci adres satırını göster', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings, __( 'Kapalıyken yalnızca tek bir "Açık Adres" alanı görünür.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); ?>
					</div>
					<div class="wctas-card">
						<h2><?php esc_html_e( 'Canlı önizleme', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
						<div class="wctas-preview" id="wctas-preview" aria-hidden="true">
							<div class="wctas-pv wctas-pv-city"><span><?php esc_html_e( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
							<div class="wctas-pv wctas-pv-district"><span><?php esc_html_e( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
							<div class="wctas-pv wctas-pv-nb"><span><?php esc_html_e( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
							<div class="wctas-pv wctas-pv-addr"><span><?php esc_html_e( 'Açık Adres', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
							<div class="wctas-pv wctas-pv-addr2"><span><?php esc_html_e( 'Adres satırı 2', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
							<div class="wctas-pv wctas-pv-pc"><span><?php esc_html_e( 'Posta kodu', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
							<div class="wctas-pv wctas-pv-inv"><span><?php esc_html_e( 'Fatura: Bireysel / Kurumsal', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
						</div>
					</div>
				</div>
			</section>

			<section class="wctas-panel" data-panel="fatura" hidden>
				<div class="wctas-card">
					<h2><?php esc_html_e( 'Fatura bilgileri', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
					<?php self::toggle( 'invoice', __( 'Fatura bilgilerini göster', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings, __( 'Bireysel (T.C. Kimlik No) ve Kurumsal (firma, vergi dairesi, Vergi Kimlik No) seçimi eklenir. Numaralar sağlama basamağına göre doğrulanır; vergi dairesi adrese göre otomatik seçilir.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); ?>
					<?php self::toggle( 'tckn_required', __( 'Bireysel için T.C. Kimlik No zorunlu', '3rkadir-turkish-address-checkout-for-woocommerce' ), $settings, __( 'Kapalıyken boş bırakılabilir; girilirse doğrulanır.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); ?>
					<p class="wctas-hint"><?php esc_html_e( 'KVKK: T.C. Kimlik No yalnızca siparişe yazılır, müşteri profiline kaydedilmez ve e-postalarda gösterilmez. Gizlilik metninizde belirtmeniz önerilir.', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></p>
				</div>
			</section>

			<section class="wctas-panel" data-panel="veri" hidden>
				<div class="wctas-stats">
					<div><strong><?php echo esc_html( number_format_i18n( $counts['cities'] ) ); ?></strong><span><?php esc_html_e( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
					<div><strong><?php echo esc_html( number_format_i18n( $counts['districts'] ) ); ?></strong><span><?php esc_html_e( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
					<div><strong><?php echo esc_html( number_format_i18n( $counts['neighborhoods'] ) ); ?></strong><span><?php esc_html_e( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
					<div><strong><?php echo esc_html( number_format_i18n( $tax_offices ) ); ?></strong><span><?php esc_html_e( 'Vergi dairesi', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span></div>
				</div>
				<div class="wctas-grid">
					<div class="wctas-card">
						<h2><?php esc_html_e( 'İl / İlçe / Mahalle ekle', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
						<p class="wctas-hint"><?php esc_html_e( 'Adres listesi eklentiyle birlikte gelir. Eksik bir kaydı buradan elle ekleyebilirsiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wctas-add-item-form wctas-form">
							<input type="hidden" name="action" value="wctas_add_item">
							<?php wp_nonce_field( 'wctas_add_item' ); ?>
							<label class="wctas-field"><span><?php esc_html_e( 'Kayıt türü', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<select name="item_type" id="wctas_item_type">
									<option value="city"><?php esc_html_e( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option>
									<option value="district"><?php esc_html_e( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option>
									<option value="neighborhood"><?php esc_html_e( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option>
								</select></label>
							<label class="wctas-field wctas-parent-city"><span><?php esc_html_e( 'Bağlı olduğu il', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<select name="city_id" id="wctas_city_parent"><option value=""><?php esc_html_e( 'İl seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option>
									<?php foreach ( $cities as $city ) : ?><option value="<?php echo esc_attr( $city['id'] ); ?>"><?php echo esc_html( $city['name'] ); ?></option><?php endforeach; ?>
								</select></label>
							<label class="wctas-field wctas-parent-district"><span><?php esc_html_e( 'Bağlı olduğu ilçe', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<select name="district_id" id="wctas_district_parent"><option value=""><?php esc_html_e( 'İlçe seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option>
									<?php foreach ( $districts as $district ) : ?><option value="<?php echo esc_attr( $district['id'] ); ?>"><?php echo esc_html( $district['name'] . ' (' . $district['city_name'] . ')' ); ?></option><?php endforeach; ?>
								</select></label>
							<label class="wctas-field wctas-postcode-row"><span><?php esc_html_e( 'Posta kodu (isteğe bağlı)', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<input type="text" name="item_postcode" id="wctas_item_postcode" maxlength="5" inputmode="numeric" pattern="[0-9]{5}"></label>
							<label class="wctas-field"><span><?php esc_html_e( 'Adı', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<input type="text" name="item_name" id="wctas_item_name" maxlength="120" required></label>
							<?php submit_button( __( 'Kaydı ekle', '3rkadir-turkish-address-checkout-for-woocommerce' ), 'secondary', 'submit', false ); ?>
						</form>
					</div>
					<div class="wctas-card">
						<h2><?php esc_html_e( 'Posta kodu ekle / düzenle', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
						<p class="wctas-hint"><?php esc_html_e( 'Posta kodu olmayan mahalleler için kod girin; mevcut kodu da değiştirebilirsiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wctas-postcode-form wctas-form">
							<input type="hidden" name="action" value="wctas_set_postcode">
							<?php wp_nonce_field( 'wctas_set_postcode' ); ?>
							<label class="wctas-field"><span><?php esc_html_e( 'İl', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<select id="wctas_pc_city"><option value=""><?php esc_html_e( 'İl seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option>
									<?php foreach ( $cities as $city ) : ?><option value="<?php echo esc_attr( $city['id'] ); ?>"><?php echo esc_html( $city['name'] ); ?></option><?php endforeach; ?>
								</select></label>
							<label class="wctas-field"><span><?php esc_html_e( 'İlçe', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<select id="wctas_pc_district" disabled><option value=""><?php esc_html_e( 'İlçe seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option></select></label>
							<label class="wctas-field"><span><?php esc_html_e( 'Mahalle', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<select name="neighborhood_id" id="wctas_pc_neighborhood" disabled><option value=""><?php esc_html_e( 'Mahalle seçiniz', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></option></select></label>
							<label class="wctas-inline"><input type="checkbox" id="wctas_pc_missing" checked> <?php esc_html_e( 'Yalnızca posta kodu olmayan mahalleleri göster', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></label>
							<label class="wctas-field"><span><?php esc_html_e( 'Posta kodu', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
								<input type="text" name="postcode" id="wctas_pc_code" maxlength="5" inputmode="numeric" pattern="[0-9]{5}"></label>
							<?php submit_button( __( 'Posta kodunu kaydet', '3rkadir-turkish-address-checkout-for-woocommerce' ), 'secondary', 'submit', false ); ?>
						</form>
					</div>
				</div>
			</section>

			<section class="wctas-panel" data-panel="premium" hidden>
				<div class="wctas-premium-hero">
					<span class="wctas-badge"><?php esc_html_e( 'PREMIUM', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
					<h2><?php esc_html_e( 'Profesyonel eklentiler', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'Mağazanız için 3rkadir tarafından geliştirilen profesyonel eklentiler ve özel geliştirme hizmeti.', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></p>
					<p class="wctas-premium-link"><?php esc_html_e( 'Profesyonel eklentiler için', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?> <a href="<?php echo esc_url( 'https://www.iada.com.tr', array( 'https' ) ); ?>" target="_blank" rel="noopener noreferrer">www.iada.com.tr</a> <?php esc_html_e( 'adresini inceleyebilirsiniz.', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></p>
				</div>
				<div class="wctas-grid wctas-grid-3">
					<?php
					$products = array(
						array( __( 'Toptan Paket Fiyatlar Pro', '3rkadir-turkish-address-checkout-for-woocommerce' ), __( 'WooCommerce için kademeli, toptan ve paket fiyatlandırma.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ),
						array( __( '3r-ConsentMode', '3rkadir-turkish-address-checkout-for-woocommerce' ), __( 'Çerez onayı ve Google Consent Mode v2 yönetimi.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ),
						array( __( 'Özel geliştirme', '3rkadir-turkish-address-checkout-for-woocommerce' ), __( 'Mağazanıza özel WooCommerce eklentisi ve entegrasyon.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ),
					);
					$url = (string) apply_filters( 'wctas_premium_url', 'https://www.iada.com.tr' );
					foreach ( $products as $product ) :
						?>
						<div class="wctas-card wctas-product">
							<h3><?php echo esc_html( $product[0] ); ?></h3>
							<p><?php echo esc_html( $product[1] ); ?></p>
							<a class="button button-primary" href="<?php echo esc_url( $url, array( 'https' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Bilgi al', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></a>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<div class="wctas-savebar" id="wctas-savebar">
				<span><?php esc_html_e( 'Değişiklikleri kaydetmeyi unutmayın.', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></span>
				<button type="submit" form="wctas-settings-form" class="button button-primary button-hero"><?php esc_html_e( 'Ayarları kaydet', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?></button>
			</div>

			<footer class="wctas-footer">
				<?php esc_html_e( 'Geliştirici: 3rkadir', '3rkadir-turkish-address-checkout-for-woocommerce' ); ?> ·
				<a href="mailto:3rkadir@gmail.com">3rkadir@gmail.com</a> ·
				<?php echo esc_html( sprintf( /* translators: %s: plugin version */ __( 'Sürüm %s', '3rkadir-turkish-address-checkout-for-woocommerce' ), WCTAS_VERSION ) ); ?>
			</footer>
		</div>
		<?php
	}

	/** Switch toggle bound to the settings form through the form attribute (the tabs sit outside the form element). */
	private static function toggle( string $key, string $label, array $settings, string $description = '' ): void {
		$on = 'yes' === ( isset( $settings[ $key ] ) ? $settings[ $key ] : 'no' );
		?>
		<label class="wctas-row">
			<span class="wctas-row-text"><strong><?php echo esc_html( $label ); ?></strong><?php if ( '' !== $description ) : ?><small><?php echo esc_html( $description ); ?></small><?php endif; ?></span>
			<span class="wctas-switch">
				<input type="checkbox" form="wctas-settings-form" name="settings[<?php echo esc_attr( $key ); ?>]" value="yes" <?php checked( $on ); ?>>
				<i aria-hidden="true"></i>
			</span>
		</label>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( self::cap() ) ) { wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); }
		check_admin_referer( 'wctas_save_settings' );
		$posted = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$keys = array( 'enabled', 'require_city', 'require_district', 'require_neighborhood', 'horizontal', 'show_postcode', 'show_address_2', 'integration_address', 'auto_postcode', 'invoice', 'tckn_required' );
		$settings = array();
		foreach ( $keys as $key ) { $settings[ $key ] = isset( $posted[ $key ] ) && 'yes' === sanitize_text_field( $posted[ $key ] ) ? 'yes' : 'no'; }
		update_option( 'wctas_settings', $settings );
		self::redirect( 'settings_saved' );
	}

	/** Admin-only AJAX: districts of a province. */
	public static function ajax_districts(): void {
		check_ajax_referer( 'wctas_admin_nonce', 'nonce' );
		if ( ! current_user_can( self::cap() ) ) { wp_send_json_error( null, 403 ); }
		$city_id = isset( $_GET['city_id'] ) ? absint( wp_unslash( $_GET['city_id'] ) ) : 0;
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i WHERE city_id = %d ORDER BY name ASC', WCTAS_Install::table( 'districts' ), $city_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_send_json_success( $rows );
	}

	/** Admin-only AJAX: neighborhoods of a district with their postcode. */
	public static function ajax_neighborhoods(): void {
		check_ajax_referer( 'wctas_admin_nonce', 'nonce' );
		if ( ! current_user_can( self::cap() ) ) { wp_send_json_error( null, 403 ); }
		$district_id = isset( $_GET['district_id'] ) ? absint( wp_unslash( $_GET['district_id'] ) ) : 0;
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, postcode FROM %i WHERE district_id = %d ORDER BY name ASC', WCTAS_Install::table( 'neighborhoods' ), $district_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_send_json_success( $rows );
	}

	/** Save or change the postcode of an existing neighborhood. */
	public static function set_postcode(): void {
		if ( ! current_user_can( self::cap() ) ) { wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); }
		check_admin_referer( 'wctas_set_postcode' );
		$id       = isset( $_POST['neighborhood_id'] ) ? absint( wp_unslash( $_POST['neighborhood_id'] ) ) : 0;
		$postcode = isset( $_POST['postcode'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['postcode'] ) ) ) : '';
		if ( ! $id || 5 !== strlen( $postcode ) ) {
			self::redirect( 'postcode_invalid' );
		}
		global $wpdb;
		$table  = WCTAS_Install::table( 'neighborhoods' );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id=%d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $exists ) {
			self::redirect( 'postcode_invalid' );
		}
		$result = $wpdb->update( $table, array( 'postcode' => $postcode ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::redirect( false === $result ? 'postcode_failed' : 'postcode_saved' );
	}

	/** Add one city, district, or neighborhood with its required parent. */
	public static function add_item(): void {
		if ( ! current_user_can( self::cap() ) ) { wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', '3rkadir-turkish-address-checkout-for-woocommerce' ) ); }
		check_admin_referer( 'wctas_add_item' );
		$type = isset( $_POST['item_type'] ) ? sanitize_key( wp_unslash( $_POST['item_type'] ) ) : '';
		$name = isset( $_POST['item_name'] ) ? sanitize_text_field( wp_unslash( $_POST['item_name'] ) ) : '';
		if ( '' === $name || ! in_array( $type, array( 'city', 'district', 'neighborhood' ), true ) ) {
			self::redirect( 'invalid_item' );
		}
		// Column sizes: city 100, district 120, neighborhood 160 characters.
		$limits = array( 'city' => 100, 'district' => 120, 'neighborhood' => 160 );
		$name   = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, $limits[ $type ], 'UTF-8' ) : substr( $name, 0, $limits[ $type ] );
		global $wpdb;
		if ( 'city' === $type ) {
			$table = WCTAS_Install::table( 'cities' );
			$result = $wpdb->insert( $table, array( 'name' => $name ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} elseif ( 'district' === $type ) {
			$city_id = isset( $_POST['city_id'] ) ? absint( wp_unslash( $_POST['city_id'] ) ) : 0;
			$city_table = WCTAS_Install::table( 'cities' );
			$parent_exists = $city_id ? $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id=%d', $city_table, $city_id ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( ! $parent_exists ) { self::redirect( 'need_city' ); }
			$table = WCTAS_Install::table( 'districts' );
			$result = $wpdb->insert( $table, array( 'city_id' => $city_id, 'name' => $name ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$district_id = isset( $_POST['district_id'] ) ? absint( wp_unslash( $_POST['district_id'] ) ) : 0;
			$district_table = WCTAS_Install::table( 'districts' );
			$parent_exists = $district_id ? $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id=%d', $district_table, $district_id ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( ! $parent_exists ) { self::redirect( 'need_district' ); }
			$table = WCTAS_Install::table( 'neighborhoods' );
			$postcode = isset( $_POST['item_postcode'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['item_postcode'] ) ) ) : '';
			$postcode = 5 === strlen( $postcode ) ? $postcode : '';
			$result = $wpdb->insert( $table, array( 'district_id' => $district_id, 'name' => $name, 'postcode' => $postcode ), array( '%d', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		if ( false === $result ) {
			self::redirect( 'add_failed' );
		}
		WCTAS_Checkout::flush_cache();
		self::redirect( 'added' );
	}

	private static function redirect( string $code ): void {
		$tab = 'settings_saved' === $code ? 'genel' : 'veri';
		wp_safe_redirect( add_query_arg( 'wctas_notice', rawurlencode( $code ), self::page_url() ) . '#' . $tab );
		exit;
	}
}
