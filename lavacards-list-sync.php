<?php
/**
 * Plugin Name:       lava.cards List & Sync for Whatnot
 * Plugin URI:        https://lava.cards/whatnot-tools/whatnot-inventory-sync/
 * Description:       Keep your WooCommerce stock and your Whatnot Buy It Now listings in step. Link each product once, pick the shop that holds your real count, and every sale on either side comes off the other: sales in your store straight away, Whatnot sales within a minute.
 * Version:           0.6.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            lava.cards
 * Author URI:        https://lava.cards/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lavacards-list-sync
 * WC requires at least: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LAVACARDS_LS_VERSION', '0.6.2' );
define( 'LAVACARDS_LS_FILE', __FILE__ );

// Shared engine (the same files run in the lava.cards app).
require_once __DIR__ . '/includes/class-sync.php';
require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-shop-whatnot.php';
require_once __DIR__ . '/includes/class-engine.php';
require_once __DIR__ . '/includes/class-rest.php';
// This plugin only.
require_once __DIR__ . '/includes/class-host.php';
require_once __DIR__ . '/includes/class-shop-woo.php';
require_once __DIR__ . '/includes/class-view.php';
require_once __DIR__ . '/includes/class-product-box.php';

final class Lavacards_LS_Site {
	const RUN_NOW = 'lavacards_ls_run_now';
	const GROUP   = 'lavacards-list-sync';
	const O_EVERY = 'lavacards_ls_every';   // the interval the check is currently scheduled at

	public static function init() {
		Lavacards_LS::set_host( new Lavacards_LS_Host_Site() );
		add_action( 'plugins_loaded', array( 'Lavacards_LS_Store', 'maybe_install' ) );
		add_action( 'rest_api_init', array( 'Lavacards_LS_Rest', 'routes' ) );
		add_action( Lavacards_LS::CRON, array( 'Lavacards_LS_Engine', 'run_all' ) );
		add_action( self::RUN_NOW, array( __CLASS__, 'run_now' ) );
		add_action( 'lavacards_ls_sale_queued', array( __CLASS__, 'run_soon' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron' ), 20 );
		add_action( 'init', array( 'Lavacards_LS', 'maybe_tick' ), 20 );   // after WooCommerce registers orders and products (init 5 and 9)
		add_action( 'admin_menu', array( 'Lavacards_LS_View', 'menu' ), 70 );
		add_filter( 'plugin_action_links_' . plugin_basename( LAVACARDS_LS_FILE ), array( 'Lavacards_LS_View', 'action_links' ) );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_hpos' ) );
		Lavacards_LS_Woo::hooks();
		Lavacards_LS_Product_Box::hooks();
		register_activation_hook( LAVACARDS_LS_FILE, array( 'Lavacards_LS_Store', 'install' ) );
		register_deactivation_hook( LAVACARDS_LS_FILE, array( __CLASS__, 'deactivate' ) );
	}

	/** Works with WooCommerce's order tables (HPOS). */
	public static function declare_hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LAVACARDS_LS_FILE, true );
		}
	}

	/**
	 * The scheduled check runs on WooCommerce's Action Scheduler (every minute, unless the site
	 * changes it with the lavacards_ls_interval filter). It only runs while the site gets visits. If the interval changes, it is rescheduled.
	 */
	public static function ensure_cron() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$every = Lavacards_LS::interval();
		if ( (int) get_option( self::O_EVERY ) !== $every ) {
			as_unschedule_all_actions( Lavacards_LS::CRON, array(), self::GROUP );
			update_option( self::O_EVERY, $every, false );
		}
		if ( ! as_has_scheduled_action( Lavacards_LS::CRON, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + min( $every, 300 ), $every, Lavacards_LS::CRON, array(), self::GROUP );
		}
	}

	/** Check in the background now (after linking, and straight after a sale in this shop). */
	public static function run_soon() {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::RUN_NOW, array(), self::GROUP ) ) {
			as_enqueue_async_action( self::RUN_NOW, array(), self::GROUP );
		}
	}

	public static function run_now() {
		if ( Lavacards_LS::allowed( 0 ) && get_option( Lavacards_LS::K_ON ) ) {
			Lavacards_LS_Engine::run_user( 0 );
		}
	}

	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Lavacards_LS::CRON, array(), self::GROUP );
			as_unschedule_all_actions( self::RUN_NOW, array(), self::GROUP );
		}
		delete_option( self::O_EVERY );
	}
}

Lavacards_LS_Site::init();
