<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * This site's own WooCommerce shop. No API key: products are read and changed with WooCommerce's
 * own functions, and a sale is noticed the moment WooCommerce takes stock off for an order.
 *
 * Ref format (same as the app): "p{product id}" for a simple product, "v{product id}:{variation id}".
 */
final class Lavacards_LS_Woo {
	const Q = 'lavacards_ls_q_';   // one option per order whose stock came off and isn't counted yet

	public static function hooks() {
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'order_stock_reduced' ) );
		// Trashed, unpublished, restored or deleted: update the other shops straight away.
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'deleting' ), 20 );
	}

	/** Refs a product post stands for: itself and its variations (or the variation itself). */
	private static function refs_of_post( $post ) {
		if ( 'product_variation' === $post->post_type ) {
			return array( 'v' . (int) $post->post_parent . ':' . (int) $post->ID );
		}
		$refs = array( 'p' . (int) $post->ID );
		foreach ( get_children(
			array(
				'post_parent' => $post->ID,
				'post_type'   => 'product_variation',
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		) as $vid ) {
			$refs[] = 'v' . (int) $post->ID . ':' . (int) $vid;
		}
		return $refs;
	}

	private static function touch( $post ) {
		$hit = false;
		foreach ( self::refs_of_post( $post ) as $ref ) {
			$lid = Lavacards_LS_Store::link_by_ref( 0, 'woo', $ref );
			if ( $lid ) {
				Lavacards_LS_Store::update_link( $lid, array( 'dirty' => 1 ) );
				$hit = true;
			}
		}
		if ( $hit && 'woo' === ( Lavacards_LS::settings( 0 )['master'] ?? 'woo' ) ) {
			Lavacards_LS::host()->soon();
		}
	}

	public static function status_changed( $to, $from, $post ) {
		if ( $to !== $from && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) && ( 'publish' === $to || 'publish' === $from ) ) {
			self::touch( $post );
		}
	}

	public static function deleting( $post_id ) {
		$post = get_post( $post_id );
		if ( $post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			self::touch( $post );
		}
	}

	public static function info( $uid ) {
		return array(
			'site'  => home_url( '/' ),
			'local' => true,
		);
	}

	public static function ready( $uid ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array( false, 'WooCommerce isn\'t active on this site.' );
		}
		return array( true, '' );
	}

	public static function parse( $ref ) {
		if ( preg_match( '/^p([1-9][0-9]{0,18})$/', (string) $ref, $m ) ) {
			return array( 'p', (int) $m[1], 0 );
		}
		if ( preg_match( '/^v([1-9][0-9]{0,18}):([1-9][0-9]{0,18})$/', (string) $ref, $m ) ) {
			return array( 'v', (int) $m[1], (int) $m[2] );
		}
		return null;
	}

	public static function valid_ref( $ref ) {
		return null !== self::parse( $ref );
	}

	/** The WC_Product for a ref, or null. */
	public static function product( $ref ) {
		$p = self::parse( $ref );
		if ( ! $p ) {
			return null;
		}
		$prod = wc_get_product( 'p' === $p[0] ? $p[1] : $p[2] );
		if ( ! $prod || ( 'v' === $p[0] && (int) $prod->get_parent_id() !== $p[1] ) ) {
			return null;
		}
		return $prod;
	}

	/** Stock count, or null when this product (or variation) doesn't track its own stock. */
	private static function qty_of( $prod ) {
		return true === $prod->get_manage_stock() && null !== $prod->get_stock_quantity() ? (int) $prod->get_stock_quantity() : null;
	}

	/** 'publish' when it can be bought; a variation follows its product, and a disabled one counts as 'private'. */
	private static function status_of( $prod ) {
		if ( $prod->is_type( 'variation' ) ) {
			$parent = wc_get_product( $prod->get_parent_id() );
			$st     = $parent ? $parent->get_status() : 'trash';
			return 'publish' === $st ? $prod->get_status() : $st;
		}
		return $prod->get_status();
	}

	private static function price_of( $prod ) {
		$v = (string) $prod->get_regular_price();
		if ( '' === $v ) {
			$v = (string) $prod->get_price();
		}
		return '' === $v ? null : (float) $v;
	}

	private static function item( $ref, $title, $prod ) {
		$qty = self::qty_of( $prod );
		return array(
			'ref'     => $ref,
			'title'   => wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ),
			'sku'     => (string) $prod->get_sku(),
			'qty'     => $qty,
			'price'   => self::price_of( $prod ),
			'tracked' => null !== $qty,
		);
	}

	/** One page (25 products, variations expanded) for the linker. */
	public static function catalog_page( $uid, $page ) {
		$page  = max( 1, (int) $page );
		$res   = wc_get_products(
			array(
				'type'     => array( 'simple', 'variable' ),
				'status'   => array( 'publish', 'private', 'draft', 'pending' ),
				'limit'    => 25,
				'page'     => $page,
				'orderby'  => 'title',
				'order'    => 'ASC',
				'paginate' => true,
			)
		);
		$items = array();
		foreach ( $res->products as $prod ) {
			if ( $prod->is_type( 'variable' ) ) {
				foreach ( $prod->get_children() as $vid ) {
					$v = wc_get_product( $vid );
					if ( ! $v ) {
						continue;
					}
					$opts    = array_filter( array_map( 'strval', array_values( $v->get_attributes() ) ) );
					$name    = $prod->get_name() . ( $opts ? ' – ' . implode( ' / ', array_map( array( __CLASS__, 'nice_option' ), $opts ) ) : '' );
					$items[] = self::item( 'v' . $prod->get_id() . ':' . $vid, $name, $v );
				}
			} else {
				$items[] = self::item( 'p' . $prod->get_id(), $prod->get_name(), $prod );
			}
		}
		return array(
			'items' => $items,
			'next'  => $res->max_num_pages > $page ? (string) ( $page + 1 ) : null,
		);
	}

	/** Attribute values are slugs for taxonomy attributes: show the term name. */
	public static function nice_option( $value ) {
		$value = (string) $value;
		foreach ( wc_get_attribute_taxonomy_names() as $tax ) {
			$t = get_term_by( 'slug', $value, $tax );
			if ( $t ) {
				return $t->name;
			}
		}
		return $value;
	}

	public static function read( $uid, $refs ) {
		$out = array();
		foreach ( $refs as $ref ) {
			$prod = self::product( $ref );
			if ( $prod ) {
				$out[ $ref ] = array(
					'qty'    => self::qty_of( $prod ),
					'price'  => self::price_of( $prod ),
					'status' => self::status_of( $prod ),
				);
			}
		}
		return $out;
	}

	public static function set_qty( $uid, $ref, $qty ) {
		$prod = self::product( $ref );
		if ( ! $prod ) {
			return new WP_Error( 'gone', 'This product is no longer in your WooCommerce shop.' );
		}
		if ( true !== $prod->get_manage_stock() ) {
			$prod->set_manage_stock( true );
			$prod->save();
		}
		wc_update_product_stock( $prod, max( 0, (int) $qty ), 'set' );
		return true;
	}

	/** Change stock by $delta in one database step (WooCommerce updates it in SQL, so no race). */
	public static function adjust( $uid, $ref, $delta, $key = '' ) {
		$prod = self::product( $ref );
		if ( ! $prod ) {
			return new WP_Error( 'gone', 'This product is no longer in your WooCommerce shop.' );
		}
		if ( null === self::qty_of( $prod ) ) {
			return new WP_Error( 'untracked', 'Stock isn\'t tracked on this WooCommerce product: tick "Manage stock" on it.' );
		}
		$delta = (int) $delta;
		$new   = wc_update_product_stock( $prod, abs( $delta ), $delta < 0 ? 'decrease' : 'increase' );
		$new   = (int) $new;
		if ( $new < 0 ) {
			wc_update_product_stock( $prod, 0, 'set' );
			return array(
				'qty'     => 0,
				'clamped' => true,
			);
		}
		return array(
			'qty'     => $new,
			'clamped' => false,
		);
	}


	/* ---------------------------------------------------------------- sales */

	/**
	 * WooCommerce just took stock off for a paid order. Mark the order for List & Sync; the next
	 * check counts it; lavacards_ls_sale_queued then runs that check straight away.
	 */
	public static function order_stock_reduced( $order ) {
		if ( ! get_option( Lavacards_LS::K_ON ) || ! $order instanceof WC_Order ) {
			return;
		}
		// One row per order: add_option() only succeeds once, so the same order can't be queued twice,
		// and it works the same whether WooCommerce keeps orders in its own tables (HPOS) or as posts.
		add_option( self::Q . (int) $order->get_id(), time(), '', false );
		do_action( 'lavacards_ls_sale_queued', (int) $order->get_id() );
	}

	/** Orders queued since the last check: list of array( ref, qty, order ). */
	public static function sales( $uid, &$st ) {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT 50", $wpdb->esc_like( self::Q ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sales = array();
		if ( $names && ! did_action( 'woocommerce_after_register_post_type' ) ) {
			return $sales;   // WooCommerce can't load orders yet: leave them queued for the next check
		}
		foreach ( $names as $name ) {
			$order = wc_get_order( (int) substr( $name, strlen( self::Q ) ) );
			delete_option( $name );   // counted (or gone): never again
			if ( ! $order ) {
				continue;
			}
			foreach ( $order->get_items() as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}
				$pid = (int) $item->get_product_id();
				$vid = (int) $item->get_variation_id();
				if ( ! $pid ) {
					continue;
				}
				$sales[] = array(
					'ref'   => $vid ? 'v' . $pid . ':' . $vid : 'p' . $pid,
					'qty'   => max( 1, (int) $item->get_quantity() ),
					'order' => (string) $order->get_order_number(),
				);
			}
		}
		return $sales;
	}
}
