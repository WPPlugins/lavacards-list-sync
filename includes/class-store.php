<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This class is the only place that reads and writes the plugin's own tables (links, refs, log, sales).
// WordPress has no API for custom tables, so it uses $wpdb directly; every query is prepared or uses
// only table names built from $wpdb->prefix. Nothing is cached on purpose: stock counts must always be
// read fresh, or a sale could be pushed from an old number (an oversell).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/**
 * Links, listings and the activity log, in three small tables.
 *
 * A link is one product sold in several shops. Each shop's listing of it is a ref:
 *   woo     "p123" (simple product) or "v123:456" (variation 456 of product 123)
 *   whatnot "681050450:7c79eae4-…" (product id : variant id)
 * We never hold stock: master_qty is only the last count we read from the master shop.
 */
final class Lavacards_LS_Store {
	const DB_VER   = '2';   // 2: sales table
	const O_DB     = 'lavacards_ls_db';
	const LOG_KEEP = 1000;

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'lavacards_ls_' . $name;
	}

	public static function maybe_install() {
		if ( self::DB_VER !== get_option( self::O_DB ) ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::t( 'links' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  title varchar(255) NOT NULL DEFAULT '',
  sku varchar(100) NOT NULL DEFAULT '',
  master_qty int(11) DEFAULT NULL,
  master_price decimal(12,2) DEFAULT NULL,
  pending int(11) NOT NULL DEFAULT 0,
  inflight int(11) NOT NULL DEFAULT 0,
  inflight_key varchar(64) NOT NULL DEFAULT '',
  dirty tinyint(1) NOT NULL DEFAULT 1,
  price_dirty tinyint(1) NOT NULL DEFAULT 1,
  overrides text,
  created datetime NOT NULL,
  updated datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id)
) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'refs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  link_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  shop varchar(20) NOT NULL,
  ref varchar(120) NOT NULL,
  qty int(11) DEFAULT NULL,
  price decimal(12,2) DEFAULT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  synced datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY shopref (user_id,shop,ref),
  KEY link_id (link_id)
) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'log' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  link_id bigint(20) unsigned NOT NULL DEFAULT 0,
  at datetime NOT NULL,
  level varchar(10) NOT NULL DEFAULT 'info',
  shop varchar(20) NOT NULL DEFAULT '',
  msg text NOT NULL,
  PRIMARY KEY  (id),
  KEY user_at (user_id,at)
) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'sales' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  link_id bigint(20) unsigned NOT NULL,
  shop varchar(20) NOT NULL,
  qty int(11) NOT NULL DEFAULT 1,
  at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY link_at (link_id,at)
) $c;"
		);
		update_option( self::O_DB, self::DB_VER, false );
	}

	private static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/* ---------------------------------------------------------------- links */

	/** All of a member's links, each with 'refs' => array( shop => ref row ). Keyed by link id. */
	public static function links( $uid ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'links' ) . ' WHERE user_id = %d ORDER BY title ASC', $uid ), ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = self::shape_link( $r );
		}
		if ( $out ) {
			$refs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'refs' ) . ' WHERE user_id = %d', $uid ), ARRAY_A ); // phpcs:ignore
			foreach ( (array) $refs as $f ) {
				$lid = (int) $f['link_id'];
				if ( isset( $out[ $lid ] ) ) {
					$out[ $lid ]['refs'][ $f['shop'] ] = self::shape_ref( $f );
				}
			}
		}
		return $out;
	}

	public static function link( $uid, $id ) {
		$all = self::links( $uid );
		return $all[ (int) $id ] ?? null;
	}

	private static function shape_link( $r ) {
		$r['id']           = (int) $r['id'];
		$r['user_id']      = (int) $r['user_id'];
		$r['master_qty']   = null === $r['master_qty'] ? null : (int) $r['master_qty'];
		$r['master_price'] = null === $r['master_price'] ? null : (float) $r['master_price'];
		$r['pending']      = (int) $r['pending'];
		$r['inflight']     = (int) $r['inflight'];
		$r['dirty']        = (int) $r['dirty'];
		$r['price_dirty']  = (int) $r['price_dirty'];
		$o                 = json_decode( (string) $r['overrides'], true );
		$r['overrides']    = is_array( $o ) ? $o : array();
		$r['refs']         = array();
		return $r;
	}

	private static function shape_ref( $f ) {
		$f['id']      = (int) $f['id'];
		$f['link_id'] = (int) $f['link_id'];
		$f['qty']     = null === $f['qty'] ? null : (int) $f['qty'];
		$f['price']   = null === $f['price'] ? null : (float) $f['price'];
		return $f;
	}

	/** Link id for a shop listing, or 0. */
	public static function link_by_ref( $uid, $shop, $ref ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT link_id FROM ' . self::t( 'refs' ) . ' WHERE user_id = %d AND shop = %s AND ref = %s', $uid, $shop, $ref ) ); // phpcs:ignore
	}

	/**
	 * New link. $refs = array( shop => ref ). Fails if any listing is already linked.
	 * Returns the link id or WP_Error.
	 */
	public static function create_link( $uid, $title, $sku, $refs ) {
		global $wpdb;
		foreach ( $refs as $shop => $ref ) {
			if ( self::link_by_ref( $uid, $shop, $ref ) ) {
				return new WP_Error( 'linked', sprintf( '"%s" is already linked on %s.', $title, Lavacards_LS::shop_label( $shop ) ) );
			}
		}
		$now = self::now();
		$wpdb->insert(
			self::t( 'links' ),
			array(
				'user_id'     => $uid,
				'title'       => mb_substr( (string) $title, 0, 255 ),
				'sku'         => mb_substr( (string) $sku, 0, 100 ),
				'dirty'       => 1,
				'price_dirty' => 1,
				'overrides'   => '{}',
				'created'     => $now,
				'updated'     => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new WP_Error( 'db', 'Could not save the link.' );
		}
		foreach ( $refs as $shop => $ref ) {
			$wpdb->insert(
				self::t( 'refs' ),
				array(
					'link_id' => $id,
					'user_id' => $uid,
					'shop'    => $shop,
					'ref'     => $ref,
				)
			);
		}
		Lavacards_LS::put( $uid, Lavacards_LS::K_ON, 1 );
		return $id;
	}

	public static function delete_link( $uid, $id ) {
		global $wpdb;
		$wpdb->delete(
			self::t( 'sales' ),
			array(
				'user_id' => $uid,
				'link_id' => (int) $id,
			)
		);
		$wpdb->delete(
			self::t( 'refs' ),
			array(
				'user_id' => $uid,
				'link_id' => (int) $id,
			)
		);
		$n    = $wpdb->delete(
			self::t( 'links' ),
			array(
				'user_id' => $uid,
				'id'      => (int) $id,
			)
		);
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'links' ) . ' WHERE user_id = %d', $uid ) ); // phpcs:ignore
		if ( ! $left ) {
			Lavacards_LS::del( $uid, Lavacards_LS::K_ON );
		}
		return (bool) $n;
	}

	public static function update_link( $id, $fields ) {
		global $wpdb;
		if ( isset( $fields['overrides'] ) && is_array( $fields['overrides'] ) ) {
			$fields['overrides'] = wp_json_encode( $fields['overrides'] );
		}
		$fields['updated'] = self::now();
		$wpdb->update( self::t( 'links' ), $fields, array( 'id' => (int) $id ) );
	}

	/** Add sold units to a link's "take off the master" count, atomically. */
	public static function add_pending( $id, $qty ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'links' ) . ' SET pending = pending + %d, dirty = 1, updated = %s WHERE id = %d', (int) $qty, self::now(), (int) $id ) ); // phpcs:ignore
	}

	public static function update_ref( $id, $fields ) {
		global $wpdb;
		$wpdb->update( self::t( 'refs' ), $fields, array( 'id' => (int) $id ) );
	}

	public static function mark_synced( $ref_id, $qty, $price = null ) {
		$f = array(
			'qty'    => $qty,
			'note'   => '',
			'synced' => self::now(),
		);
		if ( null !== $price ) {
			$f['price'] = $price;
		}
		self::update_ref( $ref_id, $f );
	}

	/* ---------------------------------------------------------------- sales (for product stats) */

	public static function add_sale( $uid, $link_id, $shop, $qty ) {
		global $wpdb;
		$wpdb->insert(
			self::t( 'sales' ),
			array(
				'user_id' => $uid,
				'link_id' => (int) $link_id,
				'shop'    => (string) $shop,
				'qty'     => max( 1, (int) $qty ),
				'at'      => self::now(),
			)
		);
	}

	/** Units sold per shop for one link: array( shop => array( d30, all, last ) ). */
	public static function sales_stats( $uid, $link_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT shop, SUM(qty) AS total, SUM(CASE WHEN at >= %s THEN qty ELSE 0 END) AS d30, MAX(at) AS last FROM ' . self::t( 'sales' ) . ' WHERE user_id = %d AND link_id = %d GROUP BY shop', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), $uid, $link_id ), ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['shop'] ] = array(
				'd30'  => (int) $r['d30'],
				'all'  => (int) $r['total'],
				'last' => $r['last'] ? (int) strtotime( $r['last'] . ' UTC' ) : 0,
			);
		}
		return $out;
	}

	/** Recent activity for one link. */
	public static function logs_for_link( $uid, $link_id, $limit = 8 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, link_id, at, level, shop, msg FROM ' . self::t( 'log' ) . ' WHERE user_id = %d AND link_id = %d ORDER BY id DESC LIMIT %d', $uid, $link_id, $limit ), ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$r['at'] = (int) strtotime( $r['at'] . ' UTC' );
			$out[]   = $r;
		}
		return $out;
	}

	/* ---------------------------------------------------------------- activity log */

	public static function log( $uid, $link_id, $level, $shop, $msg ) {
		global $wpdb;
		$wpdb->insert(
			self::t( 'log' ),
			array(
				'user_id' => $uid,
				'link_id' => (int) $link_id,
				'at'      => self::now(),
				'level'   => $level,
				'shop'    => $shop,
				'msg'     => mb_substr( (string) $msg, 0, 1000 ),
			)
		);
	}

	public static function logs( $uid, $limit = 60 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, link_id, at, level, shop, msg FROM ' . self::t( 'log' ) . ' WHERE user_id = %d ORDER BY id DESC LIMIT %d', $uid, $limit ), ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$r['at']      = (int) strtotime( $r['at'] . ' UTC' );
			$r['link_id'] = (int) $r['link_id'];
			$out[]        = $r;
		}
		return $out;
	}

	public static function trim_log( $uid ) {
		global $wpdb;
		$cut = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'log' ) . ' WHERE user_id = %d ORDER BY id DESC LIMIT 1 OFFSET %d', $uid, self::LOG_KEEP ) ); // phpcs:ignore
		if ( $cut ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'log' ) . ' WHERE user_id = %d AND id <= %d', $uid, $cut ) ); // phpcs:ignore
		}
	}
}
