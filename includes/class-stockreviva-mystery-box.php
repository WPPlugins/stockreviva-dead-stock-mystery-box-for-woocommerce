<?php
/**
 * Mystery Box Product Sync, Automated Packing Notes & Cancel Auto-Restock.
 *
 * @package StockReviva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StockReviva_Mystery_Box {

	const ORDER_META_ASSIGNED = '_stockreviva_mystery_items';
	const ORDER_META_STATUS   = '_stockreviva_mystery_status'; // ASSIGNED | RESTOCKED
	const MAX_BOXES_PER_ORDER = 50;

	/**
	 * Register WooCommerce order lifecycle hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'handle_order_paid' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'handle_order_paid' ), 10, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'handle_order_cancelled' ), 10, 1 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'handle_order_cancelled' ), 10, 1 );
	}

	/**
	 * Return current Mystery Box pool summary.
	 *
	 * @return array{variants:int,units:int,boxes:int}
	 */
	public static function get_pool_summary() {
		$settings      = StockReviva_Settings::get_all();
		$items_per_box = max( 1, (int) $settings['items_per_box'] );
		$pool_ids      = StockReviva_Scanner::get_clearance_product_ids( 'MYSTERY_BOX' );

		$variants = 0;
		$units    = 0;
		foreach ( $pool_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product || ! $product->managing_stock() ) {
				continue;
			}
			$qty = max( 0, (int) $product->get_stock_quantity() );
			if ( $qty > 0 ) {
				++$variants;
				$units += $qty;
			}
		}

		return array(
			'variants' => $variants,
			'units'    => $units,
			'boxes'    => (int) floor( $units / $items_per_box ),
		);
	}

	/**
	 * Create or update the live WooCommerce Mystery Box product and sync stock.
	 *
	 * @param string $title         Box title.
	 * @param float  $price         Selling price.
	 * @param int    $items_per_box Distinct SKUs per box.
	 * @return array|WP_Error
	 */
	public static function sync_product( $title, $price, $items_per_box ) {
		$updated = StockReviva_Settings::update(
			array(
				'mystery_box_title' => $title,
				'mystery_box_price' => $price,
				'items_per_box'     => $items_per_box,
			)
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$summary = self::get_pool_summary();
		$box_id  = (int) $updated['mystery_box_product_id'];
		$product = $box_id > 0 ? wc_get_product( $box_id ) : false;

		if ( ! $product || 'trash' === $product->get_status() || ! $product->is_type( 'simple' ) ) {
			$product = new WC_Product_Simple();
			$product->set_description(
				__( 'Curated Mystery Box containing surprise full-size items selected from our store catalog.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' )
			);
			$product->set_short_description(
				sprintf(
					/* translators: %d: number of items per box */
					__( 'Includes %d hand-picked surprise items at a curated bundle price.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
					(int) $updated['items_per_box']
				)
			);
		}

		$product->set_name( $updated['mystery_box_title'] );
		$product->set_regular_price( wc_format_decimal( $updated['mystery_box_price'] ) );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $summary['boxes'] );
		$product->set_stock_status( $summary['boxes'] > 0 ? 'instock' : 'outofstock' );
		$product->save();

		$saved_id = (int) $product->get_id();
		StockReviva_Settings::update( array( 'mystery_box_product_id' => $saved_id ) );

		return array(
			'product_id'  => $saved_id,
			'boxes'       => $summary['boxes'],
			'total_units' => $summary['units'],
			'permalink'   => get_permalink( $saved_id ),
		);
	}

	/**
	 * When an order containing the Mystery Box is paid/processing, pick random in-stock pool SKUs,
	 * decrement their live WooCommerce inventory, and write a clear warehouse packing note.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function handle_order_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Idempotency guard: never assign twice.
		$existing_status = (string) $order->get_meta( self::ORDER_META_STATUS );
		if ( in_array( $existing_status, array( 'ASSIGNED', 'RESTOCKED' ), true ) ) {
			return;
		}

		$settings = StockReviva_Settings::get_all();
		$box_id   = (int) $settings['mystery_box_product_id'];
		if ( $box_id <= 0 ) {
			return;
		}

		$box_qty = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			if ( (int) $item->get_product_id() === $box_id ) {
				$box_qty += (int) $item->get_quantity();
			}
		}

		if ( $box_qty <= 0 || $box_qty > self::MAX_BOXES_PER_ORDER ) {
			return;
		}

		$per_box = max( 1, (int) $settings['items_per_box'] );
		$wanted  = $per_box * $box_qty;
		$picked  = self::pick_and_decrement_items( $per_box, $box_qty );

		$picked_units = 0;
		$lines        = array();
		foreach ( $picked as $p ) {
			$picked_units += $p['qty'];
			$sku_label     = '' !== $p['sku'] ? ' (SKU: ' . $p['sku'] . ')' : '';
			$lines[]       = sprintf( '- %dx %s%s', $p['qty'], $p['title'], $sku_label );
		}

		if ( empty( $picked ) ) {
			$note = __( '[StockReviva Mystery Box] Clearance pool has no available stock — please pick items manually.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
		} else {
			$header = __( '[StockReviva Mystery Box — Items to Pack]', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
			$note   = $header . "\n" . implode( "\n", $lines );
			if ( $picked_units < $wanted ) {
				$note .= "\n" . sprintf(
					/* translators: 1: picked units, 2: wanted units */
					__( 'Note: Only %1$d of %2$d requested items were available in pool. Top up manually.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
					$picked_units,
					$wanted
				);
			}
		}

		$order->update_meta_data( self::ORDER_META_ASSIGNED, wp_json_encode( $picked ) );
		$order->update_meta_data( self::ORDER_META_STATUS, 'ASSIGNED' );
		$order->save();
		$order->add_order_note( $note, false );

		// Refresh live Mystery Box stock count.
		self::refresh_box_stock();
	}

	/**
	 * When a Mystery Box order is cancelled or refunded, restore every picked SKU's stock once.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function handle_order_cancelled( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( 'ASSIGNED' !== (string) $order->get_meta( self::ORDER_META_STATUS ) ) {
			return;
		}

		$raw   = (string) $order->get_meta( self::ORDER_META_ASSIGNED );
		$items = json_decode( $raw, true );
		if ( is_array( $items ) ) {
			foreach ( $items as $p ) {
				$pid = isset( $p['product_id'] ) ? absint( $p['product_id'] ) : 0;
				$qty = isset( $p['qty'] ) ? absint( $p['qty'] ) : 0;
				if ( $pid > 0 && $qty > 0 ) {
					$prod = wc_get_product( $pid );
					if ( $prod && $prod->managing_stock() ) {
						wc_update_product_stock( $prod, $qty, 'increase' );
					}
				}
			}
		}

		$order->update_meta_data( self::ORDER_META_STATUS, 'RESTOCKED' );
		$order->save();
		$order->add_order_note(
			__( '[StockReviva Mystery Box] Order cancelled/refunded — all assigned pool SKUs have been automatically restocked.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			false
		);

		self::refresh_box_stock();
	}

	/**
	 * Randomly pick distinct in-stock items per box and decrement WooCommerce stock safely.
	 *
	 * @param int $per_box Items per box.
	 * @param int $boxes   Number of boxes ordered.
	 * @return array
	 */
	private static function pick_and_decrement_items( $per_box, $boxes ) {
		$pool_ids = StockReviva_Scanner::get_clearance_product_ids( 'MYSTERY_BOX' );
		$live     = array();

		foreach ( $pool_ids as $pid ) {
			$prod = wc_get_product( $pid );
			if ( ! $prod || ! $prod->managing_stock() ) {
				continue;
			}
			$avail = max( 0, (int) $prod->get_stock_quantity() );
			if ( $avail > 0 ) {
				$live[ $pid ] = array(
					'product' => $prod,
					'avail'   => $avail,
					'title'   => $prod->get_name(),
					'sku'     => $prod->get_sku(),
				);
			}
		}

		$picked = array();
		$keys   = array_keys( $live );

		for ( $b = 0; $b < $boxes; $b++ ) {
			shuffle( $keys );
			$chosen = 0;
			foreach ( $keys as $pid ) {
				if ( $chosen >= $per_box ) {
					break;
				}
				if ( $live[ $pid ]['avail'] < 1 ) {
					continue;
				}
				--$live[ $pid ]['avail'];
				++$chosen;

				if ( ! isset( $picked[ $pid ] ) ) {
					$picked[ $pid ] = array(
						'product_id' => $pid,
						'title'      => $live[ $pid ]['title'],
						'sku'        => $live[ $pid ]['sku'],
						'qty'        => 0,
					);
				}
				++$picked[ $pid ]['qty'];
			}
		}

		// Commit stock decrements in WooCommerce.
		foreach ( $picked as $pid => $info ) {
			wc_update_product_stock( $live[ $pid ]['product'], $info['qty'], 'decrease' );
		}

		return array_values( $picked );
	}

	/**
	 * Update the published Mystery Box product stock based on current pool units.
	 */
	public static function refresh_box_stock() {
		$settings = StockReviva_Settings::get_all();
		$box_id   = (int) $settings['mystery_box_product_id'];
		if ( $box_id <= 0 ) {
			return;
		}
		$product = wc_get_product( $box_id );
		if ( ! $product || 'trash' === $product->get_status() ) {
			return;
		}
		$summary = self::get_pool_summary();
		$product->set_stock_quantity( $summary['boxes'] );
		$product->set_stock_status( $summary['boxes'] > 0 ? 'instock' : 'outofstock' );
		$product->save();
	}
}
