<?php
/** Database installation and schema management. */
defined( 'ABSPATH' ) || exit;

class WCTAS_Install {
	/** Create or upgrade the three address tables (adds the postcode column on older installs). */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset       = $wpdb->get_charset_collate();
		$cities        = self::table( 'cities' );
		$districts     = self::table( 'districts' );
		$neighborhoods = self::table( 'neighborhoods' );

		dbDelta( "CREATE TABLE {$cities} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(100) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY name (name)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$districts} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			city_id bigint(20) unsigned NOT NULL,
			name varchar(120) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY city_name (city_id,name),
			KEY city_id (city_id)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$neighborhoods} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			district_id bigint(20) unsigned NOT NULL,
			name varchar(160) NOT NULL,
			postcode varchar(10) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY district_name (district_id,name),
			KEY district_id (district_id)
		) {$charset};" );
	}

	/** Create tables and seed the 81 provinces. */
	public static function activate(): void {
		global $wpdb;
		$cities = self::table( 'cities' );
		self::create_tables();

		$provinces = array(
			'Adana','Adıyaman','Afyonkarahisar','Ağrı','Amasya','Ankara','Antalya','Artvin','Aydın','Balıkesir',
			'Bilecik','Bingöl','Bitlis','Bolu','Burdur','Bursa','Çanakkale','Çankırı','Çorum','Denizli',
			'Diyarbakır','Edirne','Elazığ','Erzincan','Erzurum','Eskişehir','Gaziantep','Giresun','Gümüşhane','Hakkâri',
			'Hatay','Isparta','Mersin','İstanbul','İzmir','Kars','Kastamonu','Kayseri','Kırklareli','Kırşehir',
			'Kocaeli','Konya','Kütahya','Malatya','Manisa','Kahramanmaraş','Mardin','Muğla','Muş','Nevşehir',
			'Niğde','Ordu','Rize','Sakarya','Samsun','Siirt','Sinop','Sivas','Tekirdağ','Tokat',
			'Trabzon','Tunceli','Şanlıurfa','Uşak','Van','Yozgat','Zonguldak','Aksaray','Bayburt','Karaman',
			'Kırıkkale','Batman','Şırnak','Bartın','Ardahan','Iğdır','Yalova','Karabük','Kilis','Osmaniye','Düzce'
		);
		foreach ( $provinces as $province ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (name) VALUES (%s)', $cities, $province ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		self::import_bundled_csv();
		update_option( 'wctas_bundled_data_version', WCTAS_DATA_VERSION );

		add_option( 'wctas_settings', array(
			'enabled'             => 'yes',
			'require_city'        => 'yes',
			'require_district'    => 'yes',
			'require_neighborhood'=> 'yes',
			'horizontal'          => 'yes',
			'show_postcode'       => 'yes',
			'show_address_2'      => 'no',
			'integration_address' => 'no',
			'auto_postcode'       => 'yes',
		) );
		update_option( 'wctas_db_version', WCTAS_VERSION );
		update_option( 'wctas_bundled_data_version', WCTAS_DATA_VERSION );
	}


	/** Import the CSV shipped with the plugin once, without asking the site owner to upload it. */
	public static function maybe_import_bundled_data(): void {
		// Schema upgrade (postcode column) for sites that already had an older version.
		if ( get_option( 'wctas_db_version' ) !== WCTAS_VERSION ) {
			global $wpdb;
			$probe = self::table( 'cities' );
			if ( $probe === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $probe ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				self::create_tables();
				update_option( 'wctas_db_version', WCTAS_VERSION );
			}
		}
		if ( get_option( 'wctas_bundled_data_version' ) === WCTAS_DATA_VERSION ) {
			return;
		}
		// The re-import touches ~32,000 rows: never run it on a customer-facing request.
		// is_admin() is also true for admin-ajax.php, which the checkout itself calls for the district and
		// neighborhood lists: those requests must never start the import.
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( ! $is_cli && ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) ) {
			return;
		}
		if ( get_transient( 'wctas_importing' ) ) {
			return;
		}
		set_transient( 'wctas_importing', 1, 15 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		global $wpdb;
		$cities = self::table( 'cities' );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cities ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $exists !== $cities ) {
			delete_transient( 'wctas_importing' );
			return;
		}
		try {
			self::import_bundled_csv();
			update_option( 'wctas_bundled_data_version', WCTAS_DATA_VERSION );
		} finally {
			delete_transient( 'wctas_importing' );
		}
	}

	/** Import bundled city/district/neighborhood rows, matching city names case-insensitively. */
	private static function import_bundled_csv(): void {
		$file = WCTAS_PATH . 'data/turkiye-il-ilce-mahalle.csv';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$handle = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return;
		}
		// CSV is UTF-8 with a header row. The escape argument is passed explicitly (PHP 8.4 deprecates the implicit default).
		fgetcsv( $handle, 0, ',', '"', '' );
		global $wpdb;
		$cities        = self::table( 'cities' );
		$districts     = self::table( 'districts' );
		$neighborhoods = self::table( 'neighborhoods' );
		$city_map      = array();
		$city_rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i', $cities ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $city_rows as $city_row ) {
			$city_map[ self::normalize_name( $city_row['name'] ) ] = (int) $city_row['id'];
		}
		$district_map = array();

		// Neighborhoods are written in batches of 500 rows instead of one query per row (~32,000 queries before).
		$buffer = array();
		$flush  = static function () use ( $wpdb, $neighborhoods, &$buffer ): void {
			if ( ! $buffer ) {
				return;
			}
			$values = array( $neighborhoods );
			foreach ( $buffer as $item ) {
				array_push( $values, $item[0], $item[1], $item[2] );
			}
			// Existing rows only receive a postcode when they have none; stored (e.g. manually edited) codes are kept.
			// Placeholders only: every value goes through $wpdb->prepare() below.
			$sql = 'INSERT INTO %i (district_id,name,postcode) VALUES ' . implode( ',', array_fill( 0, count( $buffer ), '(%d,%s,%s)' ) ) . " ON DUPLICATE KEY UPDATE postcode=IF(postcode='',VALUES(postcode),postcode)";
			$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$buffer = array();
		};

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
			if ( count( $row ) < 3 ) { continue; }
			$city_name         = sanitize_text_field( trim( (string) $row[0] ) );
			$district_name     = sanitize_text_field( trim( (string) $row[1] ) );
			$neighborhood_name = sanitize_text_field( trim( (string) $row[2] ) );
			if ( '' === $city_name || '' === $district_name || '' === $neighborhood_name ) { continue; }
			$city_key = self::normalize_name( $city_name );
			if ( ! isset( $city_map[ $city_key ] ) ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (name) VALUES (%s)', $cities, $city_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$city_map[ $city_key ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name=%s', $cities, $city_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
			$city_id      = $city_map[ $city_key ];
			$district_key = $city_id . ':' . self::normalize_name( $district_name );
			if ( ! isset( $district_map[ $district_key ] ) ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (city_id,name) VALUES (%d,%s)', $districts, $city_id, $district_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$district_map[ $district_key ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE city_id=%d AND name=%s', $districts, $city_id, $district_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
			$postcode = isset( $row[3] ) ? trim( (string) $row[3] ) : '';
			if ( ! preg_match( '/^\d{5}$/', $postcode ) ) { $postcode = ''; }
			$buffer[] = array( $district_map[ $district_key ], $neighborhood_name, $postcode );
			if ( count( $buffer ) >= 500 ) {
				$flush();
			}
		}
		$flush();
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		WCTAS_Checkout::flush_cache();
	}

	/** Normalize Turkish names for matching CSV city labels to the built-in province list. */
	private static function normalize_name( string $name ): string {
		if ( function_exists( 'mb_strtoupper' ) ) {
			return mb_strtoupper( trim( $name ), 'UTF-8' );
		}
		return strtoupper( strtr( trim( $name ), array( 'i' => 'İ', 'ı' => 'I', 'ş' => 'Ş', 'ğ' => 'Ğ', 'ü' => 'Ü', 'ö' => 'Ö', 'ç' => 'Ç' ) ) );
	}

	/** Get a prefixed table name. */
	public static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'tr_' . $suffix;
	}
}
