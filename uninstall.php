<?php
/** Cleanup plugin options. Address tables are intentionally preserved so no order/address data is lost. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
delete_option( 'wctas_settings' );
delete_option( 'wctas_db_version' );
delete_option( 'wctas_bundled_data_version' );
delete_transient( 'wctas_cities_v2' );
delete_transient( 'wctas_importing' );
