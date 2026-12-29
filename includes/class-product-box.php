<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The List & Sync box on each WooCommerce product's edit page: linked or not, stock and price in
 * each shop, last synced, problems, sales per shop, this product's own hold-back, Check now,
 * "−1 used in a break", Unlink and recent activity. Drawn by assets/product-box.js from the
 * item REST route. Add-ons (List & Sync Pro) add their own parts through lavacards_ls_box_assets.
 */
final class Lavacards_LS_Product_Box {

	public static function hooks() {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function add() {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			add_meta_box( 'lavacards-ls-box', 'List & Sync', array( __CLASS__, 'render' ), 'product', 'side', 'default' );
		}
	}

	/** Woo refs for a product: the product itself, or each of its variations. */
	public static function refs( $product_id ) {
		$p = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $p ) {
			return array();
		}
		if ( $p->is_type( 'variable' ) ) {
			$refs = array();
			foreach ( array_slice( $p->get_children(), 0, 50 ) as $vid ) {
				$v = wc_get_product( $vid );
				if ( $v ) {
					$opts   = array_filter( array_map( 'strval', array_values( $v->get_attributes() ) ) );
					$refs[] = array(
						'ref'   => 'v' . $p->get_id() . ':' . $vid,
						'title' => $opts ? implode( ' / ', array_map( array( 'Lavacards_LS_Woo', 'nice_option' ), $opts ) ) : '#' . $vid,
					);
				}
			}
			return $refs;
		}
		return array(
			array(
				'ref'   => 'p' . $p->get_id(),
				'title' => '',
			),
		);
	}

	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || 'product' !== get_post_type() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$base = plugins_url( 'assets/', LAVACARDS_LS_FILE );
		wp_enqueue_style( 'lavacards-ls-box', $base . 'product-box.css', array(), LAVACARDS_LS_VERSION );
		wp_enqueue_script( 'lavacards-ls-box', $base . 'product-box.js', array(), LAVACARDS_LS_VERSION, true );
		$id   = (int) get_the_ID();
		$boot = array(
			'api'    => esc_url_raw( rest_url( Lavacards_LS_Rest::NS . '/' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'page'   => esc_url_raw( Lavacards_LS_View::url() ),
			'saved'  => 'auto-draft' !== get_post_status( $id ),
			'refs'   => self::refs( $id ),
			'proUrl' => apply_filters( 'lavacards_ls_show_pro', true ) ? Lavacards_LS_View::PRO : '',
		);
		wp_add_inline_script( 'lavacards-ls-box', 'window.LAVACARDS_LS_BOXDATA=' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		do_action( 'lavacards_ls_box_assets' );   // add-ons enqueue after 'lavacards-ls-box'
	}

	public static function render() {
		echo '<div id="lsy-box" class="lsy-box"><p class="lsy-box-muted">Loading…</p></div>';
	}
}
