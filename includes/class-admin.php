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
			'settings_saved' => __( 'Ayarlar kaydedildi.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'invalid_item'   => __( 'Kayıt türü veya adı geçersiz.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'need_city'      => __( 'İlçe eklemek için geçerli bir il seçmelisiniz.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'need_district'  => __( 'Mahalle eklemek için geçerli bir ilçe seçmelisiniz.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'add_failed'     => __( 'Kayıt eklenemedi. Aynı ad ve üst kayıt daha önce eklenmiş olabilir.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'added'          => __( 'Yeni kayıt başarıyla eklendi.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'postcode_saved'   => __( 'Posta kodu kaydedildi.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'postcode_invalid' => __( 'Geçerli bir mahalle seçip 5 haneli posta kodu girmelisiniz.', 'turkiye-adres-sistemi-for-woocommerce' ),
			'postcode_failed'  => __( 'Posta kodu kaydedilemedi.', 'turkiye-adres-sistemi-for-woocommerce' ),
		);
	}

	/** Load the small admin script only on the plugin's settings page. */
	public static function enqueue( string $hook ): void {
		if ( 'woocommerce_page_wctas-settings' !== $hook ) {
			return;
		}
		wp_enqueue_script( 'wctas-admin', WCTAS_URL . 'assets/js/admin.js', array(), WCTAS_VERSION, true );
		wp_localize_script( 'wctas-admin', 'wctasAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wctas_admin_nonce' ),
			'labels'  => array(
				'district'     => __( 'İlçe seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ),
				'neighborhood' => __( 'Mahalle seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ),
				'noPostcode'   => __( 'posta kodu yok', 'turkiye-adres-sistemi-for-woocommerce' ),
				'empty'        => __( 'Kayıt bulunamadı', 'turkiye-adres-sistemi-for-woocommerce' ),
				'error'        => __( 'Liste yüklenemedi', 'turkiye-adres-sistemi-for-woocommerce' ),
			),
		) );
	}

	/** "Ayarlar" shortcut on the Plugins screen. */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=wctas-settings' ) ) . '">' . esc_html__( 'Ayarlar', 'turkiye-adres-sistemi-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/** Warn when WooCommerce is not active. */
	public static function dependency_notice(): void {
		if ( class_exists( 'WooCommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Türkiye İl İlçe Mahalle Eklentisi çalışmak için WooCommerce eklentisinin etkin olmasını gerektirir.', 'turkiye-adres-sistemi-for-woocommerce' ) . '</p></div>';
	}

	public static function menu(): void {
		add_submenu_page( 'woocommerce', __( 'Türkiye İl İlçe Mahalle Eklentisi', 'turkiye-adres-sistemi-for-woocommerce' ), __( 'Türkiye İl İlçe Mahalle Eklentisi', 'turkiye-adres-sistemi-for-woocommerce' ), 'manage_woocommerce', 'wctas-settings', array( __CLASS__, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		$settings = WCTAS_Checkout::settings();
		$notice_code = isset( $_GET['wctas_notice'] ) ? sanitize_key( wp_unslash( $_GET['wctas_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notices     = self::notices();
		$notice      = isset( $notices[ $notice_code ] ) ? $notices[ $notice_code ] : '';
		global $wpdb;
		$cities_table = WCTAS_Install::table( 'cities' );
		$districts_table = WCTAS_Install::table( 'districts' );
		$neighborhoods_table = WCTAS_Install::table( 'neighborhoods' );
		$cities = $wpdb->get_results( $wpdb->prepare( 'SELECT id,name FROM %i ORDER BY name', $cities_table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$districts = $wpdb->get_results( $wpdb->prepare( 'SELECT d.id,d.name,c.name AS city_name FROM %i d INNER JOIN %i c ON c.id=d.city_id ORDER BY c.name,d.name', $districts_table, $cities_table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$counts = array(
			'cities' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $cities_table ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'districts' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $districts_table ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'neighborhoods' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neighborhoods_table ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Türkiye İl İlçe Mahalle Eklentisi', 'turkiye-adres-sistemi-for-woocommerce' ); ?></h1>
			<?php if ( $notice ) : ?><div class="notice notice-info is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
			<p><strong><?php echo esc_html( sprintf( /* translators: 1: province count, 2: district count, 3: neighborhood count */ __( 'Kayıtlı il: %1$d · ilçe: %2$d · mahalle: %3$d', 'turkiye-adres-sistemi-for-woocommerce' ), $counts['cities'], $counts['districts'], $counts['neighborhoods'] ) ); ?></strong></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wctas_save_settings">
				<?php wp_nonce_field( 'wctas_save_settings' ); ?>
				<table class="form-table"><tbody>
					<?php self::checkbox_row( 'enabled', __( 'Eklentiyi Aktif Et', 'turkiye-adres-sistemi-for-woocommerce' ), $settings ); ?>
					<?php self::checkbox_row( 'require_city', __( 'İl zorunlu', 'turkiye-adres-sistemi-for-woocommerce' ), $settings ); ?>
					<?php self::checkbox_row( 'require_district', __( 'İlçe zorunlu', 'turkiye-adres-sistemi-for-woocommerce' ), $settings ); ?>
					<?php self::checkbox_row( 'require_neighborhood', __( 'Mahalle zorunlu', 'turkiye-adres-sistemi-for-woocommerce' ), $settings ); ?>
					<?php self::checkbox_row( 'horizontal', __( 'İl ve İlçeyi Yan Yana Göster', 'turkiye-adres-sistemi-for-woocommerce' ), $settings ); ?>
					<?php self::checkbox_row( 'show_postcode', __( 'Posta kodu alanını göster', 'turkiye-adres-sistemi-for-woocommerce' ), $settings, __( 'Kapatılırsa ödeme sayfasında posta kodu alanı gösterilmez. Kargo bölgelerinizi posta koduna göre ayırıyorsanız açık bırakın.', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
					<?php self::checkbox_row( 'auto_postcode', __( 'Posta kodunu otomatik doldur', 'turkiye-adres-sistemi-for-woocommerce' ), $settings, __( 'Mahalle seçildiğinde, kayıtlı posta kodu varsa posta kodu alanı otomatik doldurulur. Müşteri değeri yine de değiştirebilir. "Posta kodu alanını göster" açık olmalıdır.', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
					<?php self::checkbox_row( 'show_address_2', __( 'İkinci adres satırını göster', 'turkiye-adres-sistemi-for-woocommerce' ), $settings, __( 'Kapalıyken ödeme sayfasında yalnızca tek bir "Açık Adres" alanı görünür.', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
					<?php self::checkbox_row( 'invoice', __( 'Fatura bilgilerini göster', 'turkiye-adres-sistemi-for-woocommerce' ), $settings, __( 'Ödeme sayfasına Bireysel (T.C. Kimlik No) ve Kurumsal (firma, vergi dairesi, Vergi Kimlik No) seçimi ekler. Numaralar sağlama basamağına göre doğrulanır; vergi dairesi adrese göre otomatik seçilir.', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
					<?php self::checkbox_row( 'tckn_required', __( 'Bireysel için T.C. Kimlik No zorunlu', 'turkiye-adres-sistemi-for-woocommerce' ), $settings, __( 'Kapalıyken T.C. Kimlik No boş bırakılabilir; girilirse doğrulanır. KVKK gereği gizlilik metninizde belirtmeniz önerilir.', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
					<?php self::checkbox_row( 'integration_address', __( 'Kargo entegrasyonlarına mahalleyi adresle birlikte ver', 'turkiye-adres-sistemi-for-woocommerce' ), $settings, __( 'Geliver gibi kargo eklentileri adres satırını (address_1) okur ve mahalle alanı yoktur. Açıkken bu eklentiler "Mahalle Mahallesi, açık adres" görür; veritabanındaki adres temiz kalır. Kargo eklentinizde mahalle eksik geliyorsa açın.', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
				</tbody></table>
				<?php submit_button( __( 'Ayarları Kaydet', 'turkiye-adres-sistemi-for-woocommerce' ) ); ?>
			</form>
			<hr>
			<h2><?php esc_html_e( 'İl / İlçe / Mahalle Ekle', 'turkiye-adres-sistemi-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Türkiye adres listesi eklentiyle birlikte kurulur. CSV yüklemeniz gerekmez. Yeni kayıtları aşağıdan elle ekleyebilirsiniz.', 'turkiye-adres-sistemi-for-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wctas-add-item-form">
				<input type="hidden" name="action" value="wctas_add_item">
				<?php wp_nonce_field( 'wctas_add_item' ); ?>
				<table class="form-table"><tbody>
					<tr><th scope="row"><label for="wctas_item_type"><?php esc_html_e( 'Kayıt türü', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td>
						<select name="item_type" id="wctas_item_type">
							<option value="city"><?php esc_html_e( 'İl', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option><option value="district"><?php esc_html_e( 'İlçe', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option><option value="neighborhood"><?php esc_html_e( 'Mahalle', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option>
						</select>
					</td></tr>
					<tr class="wctas-parent-city"><th scope="row"><label for="wctas_city_parent"><?php esc_html_e( 'Bağlı olduğu il', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td>
						<select name="city_id" id="wctas_city_parent"><option value=""><?php esc_html_e( 'İl seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option>
							<?php foreach ( $cities as $city ) : ?><option value="<?php echo esc_attr( $city['id'] ); ?>"><?php echo esc_html( $city['name'] ); ?></option><?php endforeach; ?>
						</select>
					</td></tr>
					<tr class="wctas-parent-district" style="display:none"><th scope="row"><label for="wctas_district_parent"><?php esc_html_e( 'Bağlı olduğu ilçe', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td>
						<select name="district_id" id="wctas_district_parent"><option value=""><?php esc_html_e( 'İlçe seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option>
							<?php foreach ( $districts as $district ) : ?><option value="<?php echo esc_attr( $district['id'] ); ?>"><?php echo esc_html( $district['name'] . ' (' . $district['city_name'] . ')' ); ?></option><?php endforeach; ?>
						</select>
					</td></tr>
					<tr class="wctas-postcode-row" style="display:none"><th scope="row"><label for="wctas_item_postcode"><?php esc_html_e( 'Posta kodu (isteğe bağlı)', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td><input type="text" class="small-text" name="item_postcode" id="wctas_item_postcode" maxlength="5" pattern="[0-9]{5}" inputmode="numeric"></td></tr>
					<tr><th scope="row"><label for="wctas_item_name"><?php esc_html_e( 'Adı', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td><input type="text" class="regular-text" name="item_name" id="wctas_item_name" maxlength="160" required></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Kaydı Ekle', 'turkiye-adres-sistemi-for-woocommerce' ), 'primary', 'submit', false ); ?>
			</form>
			<p class="description"><?php esc_html_e( 'Yeni bir il ekledikten sonra bu il, ilçe ekleme ekranındaki üst kayıt listesinde seçilebilir. Bir ilçeye de sonradan mahalle ekleyebilirsiniz.', 'turkiye-adres-sistemi-for-woocommerce' ); ?></p>
			<hr>
			<h2><?php esc_html_e( 'Posta Kodu Ekle / Düzenle', 'turkiye-adres-sistemi-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Posta kodu olmayan mahalleler için posta kodu girin. Mevcut bir kodu da buradan değiştirebilirsiniz.', 'turkiye-adres-sistemi-for-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wctas-postcode-form">
				<input type="hidden" name="action" value="wctas_set_postcode">
				<?php wp_nonce_field( 'wctas_set_postcode' ); ?>
				<table class="form-table"><tbody>
					<tr><th scope="row"><label for="wctas_pc_city"><?php esc_html_e( 'İl', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td>
						<select id="wctas_pc_city"><option value=""><?php esc_html_e( 'İl seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option>
							<?php foreach ( $cities as $city ) : ?><option value="<?php echo esc_attr( $city['id'] ); ?>"><?php echo esc_html( $city['name'] ); ?></option><?php endforeach; ?>
						</select>
					</td></tr>
					<tr><th scope="row"><label for="wctas_pc_district"><?php esc_html_e( 'İlçe', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td><select id="wctas_pc_district" disabled><option value=""><?php esc_html_e( 'İlçe seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option></select></td></tr>
					<tr><th scope="row"><label for="wctas_pc_neighborhood"><?php esc_html_e( 'Mahalle', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td>
						<select name="neighborhood_id" id="wctas_pc_neighborhood" disabled><option value=""><?php esc_html_e( 'Mahalle seçiniz', 'turkiye-adres-sistemi-for-woocommerce' ); ?></option></select>
						<p><label><input type="checkbox" id="wctas_pc_missing" checked> <?php esc_html_e( 'Yalnızca posta kodu olmayan mahalleleri göster', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></p>
					</td></tr>
					<tr><th scope="row"><label for="wctas_pc_code"><?php esc_html_e( 'Posta kodu', 'turkiye-adres-sistemi-for-woocommerce' ); ?></label></th><td><input type="text" class="small-text" name="postcode" id="wctas_pc_code" maxlength="5" pattern="[0-9]{5}" inputmode="numeric" required></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Posta Kodunu Kaydet', 'turkiye-adres-sistemi-for-woocommerce' ), 'primary', 'submit', false ); ?>
			</form>
			<hr>
			<h2><?php esc_html_e( 'Destek', 'turkiye-adres-sistemi-for-woocommerce' ); ?></h2>
			<p>
				<?php esc_html_e( 'Geliştirici: 3rkadir', 'turkiye-adres-sistemi-for-woocommerce' ); ?><br>
				<?php esc_html_e( 'Destek e-posta:', 'turkiye-adres-sistemi-for-woocommerce' ); ?> <a href="mailto:3rkadir@gmail.com">3rkadir@gmail.com</a><br>
				<?php echo esc_html( sprintf( /* translators: %s: plugin version */ __( 'Eklenti sürümü: %s', 'turkiye-adres-sistemi-for-woocommerce' ), WCTAS_VERSION ) ); ?>
			</p>
		</div>
		<?php
	}

	private static function checkbox_row( string $key, string $label, array $settings, string $description = '' ): void {
		?>
		<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><label><input type="checkbox" name="settings[<?php echo esc_attr( $key ); ?>]" value="yes" <?php checked( 'yes', isset( $settings[ $key ] ) ? $settings[ $key ] : 'no' ); ?>> <?php echo esc_html( $label ); ?></label><?php if ( '' !== $description ) : ?><p class="description"><?php echo esc_html( $description ); ?></p><?php endif; ?></td></tr>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', 'turkiye-adres-sistemi-for-woocommerce' ) ); }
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
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_send_json_error( null, 403 ); }
		$city_id = isset( $_GET['city_id'] ) ? absint( wp_unslash( $_GET['city_id'] ) ) : 0;
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i WHERE city_id = %d ORDER BY name ASC', WCTAS_Install::table( 'districts' ), $city_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_send_json_success( $rows );
	}

	/** Admin-only AJAX: neighborhoods of a district with their postcode. */
	public static function ajax_neighborhoods(): void {
		check_ajax_referer( 'wctas_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_send_json_error( null, 403 ); }
		$district_id = isset( $_GET['district_id'] ) ? absint( wp_unslash( $_GET['district_id'] ) ) : 0;
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, postcode FROM %i WHERE district_id = %d ORDER BY name ASC', WCTAS_Install::table( 'neighborhoods' ), $district_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_send_json_success( $rows );
	}

	/** Save or change the postcode of an existing neighborhood. */
	public static function set_postcode(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', 'turkiye-adres-sistemi-for-woocommerce' ) ); }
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
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', 'turkiye-adres-sistemi-for-woocommerce' ) ); }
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
		wp_safe_redirect( add_query_arg( 'wctas_notice', rawurlencode( $code ), admin_url( 'admin.php?page=wctas-settings' ) ) );
		exit;
	}
}
