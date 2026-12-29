<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** WooCommerce → List & Sync. The page is drawn by assets/sync.js from the state below. */
final class Lavacards_LS_View {
	const PAGE = 'lavacards-list-sync';
	const PRO  = 'https://lava.cards/whatnot-tools/whatnot-inventory-sync/?utm_source=list-sync&utm_medium=plugin#pro';

	public static function menu() {
		$hook = add_submenu_page( 'woocommerce', 'List & Sync', 'List & Sync', 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
		add_action( 'load-' . $hook, array( __CLASS__, 'assets' ) );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Settings</a>' );
		return $links;
	}

	public static function assets() {
		$base = plugins_url( 'assets/', LAVACARDS_LS_FILE );
		wp_enqueue_style( 'lavacards-ls', $base . 'sync.css', array(), LAVACARDS_LS_VERSION );
		wp_enqueue_style( 'lavacards-ls-admin', $base . 'admin.css', array( 'lavacards-ls' ), LAVACARDS_LS_VERSION );
		wp_enqueue_script( 'lavacards-ls', $base . 'sync.js', array(), LAVACARDS_LS_VERSION, true );
		$boot = array(
			'api'       => esc_url_raw( rest_url( Lavacards_LS_Rest::NS . '/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'host'      => 'site',
			'tokenHelp' => 'https://app.lava.cards/whatnot-token/',
			'proUrl'    => apply_filters( 'lavacards_ls_show_pro', true ) ? self::PRO : '',
			'state'     => Lavacards_LS_Rest::state_for( 0 ),
		);
		wp_add_inline_script( 'lavacards-ls', 'window.LAVACARDS_LS=' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		do_action( 'lavacards_ls_assets' );   // add-ons enqueue their scripts after 'lavacards-ls'
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tools = 'https://lava.cards/whatnot-tools/?utm_source=list-sync&utm_medium=plugin';
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">List &amp; Sync</h1>
			<hr class="wp-header-end">
			<div class="lsy lsy--wp" id="lsy">
				<div class="lsy-wp-top">
					<div class="la-card lsy-wp-intro">
						<div class="la-kick">lava.cards List &amp; Sync</div>
						<h2>One stock count for WooCommerce and Whatnot</h2>
						<p class="la-sub">Link the same product in this shop and on Whatnot, and pick the shop that holds your real count (the master). A sale on the master is pushed to the other shop; a sale anywhere else comes off the master first, then everywhere. <?php echo esc_html( Lavacards_LS::interval() > MINUTE_IN_SECONDS ? 'Sales in this shop are picked up straight away; both shops are checked every ' . (int) round( Lavacards_LS::interval() / MINUTE_IN_SECONDS ) . ' min, and Check now runs a check any time.' : 'Sales in this shop are picked up straight away; Whatnot is checked every minute.' ); ?></p>
					</div>
					<div class="la-card lsy-wp-more">
						<div class="la-kick">More from lava.cards</div>
						<p class="la-small">Whatnot overlays for OBS, packing slips, spot alerts and more for breakers.</p>
						<a class="la-btn la-btn-ghost lsy-sm" href="<?php echo esc_url( $tools ); ?>" target="_blank" rel="noopener">See the tools</a>
					</div>
				</div>
				<div id="lsy-shops"></div>
				<div id="lsy-prices"></div>
				<div id="lsy-pricing"></div>
				<div id="lsy-products"></div>
				<div id="lsy-linker"></div>
				<div id="lsy-log"></div>
				<div id="lsy-admin"></div>
				<?php do_action( 'lavacards_ls_page_after' ); ?>
			</div>
		</div>
		<?php
	}
}
