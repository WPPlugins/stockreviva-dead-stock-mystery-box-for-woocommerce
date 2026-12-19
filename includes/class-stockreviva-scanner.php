<?php
/**
 * Cash-Locked Dead-Stock & Expiry Scanner Engine for WooCommerce.
 *
 * @package StockReviva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StockReviva_Scanner {

	const META_STRATEGY    = '_stockreviva_strategy';      // NONE | MYSTERY_BOX | AUTO_DISCOUNT
	const META_EXPIRY_DATE = '_stockreviva_expiry_date';   // YYYY-MM-DD
	const META_LAST_SOLD   = '_stockreviva_last_sold_ts';  // Unix timestamp
	const META_DAYS_UNSOLD = '_stockreviva_days_unsold';   // Integer
	const META_STATUS      = '_stockreviva_status';        // HEALTHY | DEAD_STOCK | EXPIRING_SOON | IN_CLEARANCE
	const OPTION_LAST_SCAN = 'stockreviva_last_scan';
	const CACHE_GROUP      = 'stockreviva';

	/**
	 * Calculate days remaining until an expiry date string (YYYY-MM-DD).
	 *
	 * @param string $date_str Date string.
	 * @return int|null
	 */
	public static function days_left( $date_str ) {
		if ( empty( $date_str ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_str ) ) {
			return null;
		}
		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date_str . ' 23:59:59', new DateTimeZone( 'UTC' ) );
		if ( ! $dt ) {
			return null;
		}
		return (int) ceil( ( $dt->getTimestamp() - time() ) / DAY_IN_SECONDS );
	}

	/**
	 * Compute classification status for a product/variation.
	 *
	 * @param int    $qty         Stock quantity.
	 * @param int    $days_unsold Days since last sale.
	 * @param string $expiry_date YYYY-MM-DD or empty.
	 * @param string $strategy    Current clearance strategy.
	 * @param array  $settings    Plugin settings.
	 * @return string
	 */
	public static function compute_status( $qty, $days_unsold, $expiry_date, $strategy, $settings ) {
		if ( ! empty( $strategy ) && 'NONE' !== $strategy ) {
			return 'IN_CLEARANCE';
		}

		$left = self::days_left( $expiry_date );
		if ( null !== $left && $qty > 0 && $left <= (int) $settings['expiring_soon_days'] ) {
			return 'EXPIRING_SOON';
		}

		if ( $qty >= (int) $settings['min_stock_threshold'] && $qty > 0 && $days_unsold >= (int) $settings['dead_stock_days'] ) {
			return 'DEAD_STOCK';
		}

		return 'HEALTHY';
	}

	/**
	 * Suggest optimal strategy based on expiry ladder.
	 *
	 * @param string $expiry_date YYYY-MM-DD or empty.
	 * @param array  $settings    Plugin settings.
	 * @return string MYSTERY_BOX | AUTO_DISCOUNT
	 */
	public static function suggest_strategy( $expiry_date, $settings ) {
		$left = self::days_left( $expiry_date );
		if ( null !== $left && $left <= (int) $settings['mystery_box_days'] ) {
			return 'MYSTERY_BOX';
		}
		return 'AUTO_DISCOUNT';
	}

	/**
	 * Determine discount percentage for a product based on expiry ladder.
	 *
	 * @param string $expiry_date YYYY-MM-DD or empty.
	 * @param array  $settings    Plugin settings.
	 * @return int
	 */
	public static function discount_percent_for( $expiry_date, $settings ) {
		$left = self::days_left( $expiry_date );
		if ( null !== $left && $left <= 30 ) {
			return (int) $settings['discount_30_days'];
		}
		return (int) $settings['discount_60_days'];
	}

	/**
	 * Invalidate cached query results for tracked, clearance, and expiry IDs.
	 */
	public static function flush_cache() {
		wp_cache_delete( 'tracked_ids', self::CACHE_GROUP );
		wp_cache_delete( 'expiry_ids', self::CACHE_GROUP );
		wp_cache_delete( 'clearance_ids_all', self::CACHE_GROUP );
		wp_cache_delete( 'clearance_ids_MYSTERY_BOX', self::CACHE_GROUP );
		wp_cache_delete( 'clearance_ids_AUTO_DISCOUNT', self::CACHE_GROUP );
	}

	/**
	 * Scan WooCommerce orders and catalog products/variations to detect dead & expiring stock.
	 *
	 * @return array Summary stats.
	 */
	public static function scan_store() {
		$settings    = StockReviva_Settings::get_all();
		$window_days = max( 90, (int) $settings['dead_stock_days'] );
		$since_ts    = time() - ( $window_days * DAY_IN_SECONDS );
		$box_id      = (int) $settings['mystery_box_product_id'];

		// 1. Collect last sold timestamp per product/variation from recent orders (HPOS-safe).
		$last_sold  = array();
		$order_page = 1;
		$batch_size = 200;

		do {
			$order_ids = wc_get_orders(
				array(
					'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
					'date_created' => '>=' . gmdate( 'Y-m-d', $since_ts ),
					'limit'        => $batch_size,
					'page'         => $order_page,
					'return'       => 'ids',
				)
			);

			if ( empty( $order_ids ) || ! is_array( $order_ids ) ) {
				break;
			}

			foreach ( $order_ids as $oid ) {
				$order = wc_get_order( $oid );
				if ( ! $order ) {
					continue;
				}
				$created_obj = $order->get_date_created();
				$created_ts  = $created_obj ? $created_obj->getTimestamp() : time();

				foreach ( $order->get_items() as $item ) {
					if ( ! $item instanceof WC_Order_Item_Product ) {
						continue;
					}
					$vid = (int) $item->get_variation_id();
					$pid = $vid > 0 ? $vid : (int) $item->get_product_id();
					if ( $pid <= 0 ) {
						continue;
					}
					if ( ! isset( $last_sold[ $pid ] ) || $created_ts > $last_sold[ $pid ] ) {
						$last_sold[ $pid ] = $created_ts;
					}
				}
			}

			++$order_page;
		} while ( count( $order_ids ) === $batch_size && $order_page <= 50 );

		// 2. Scan published simple products and variations in batches.
		$scanned      = 0;
		$now          = time();
		$product_page = 1;

		do {
			$product_ids = wc_get_products(
				array(
					'status' => 'publish',
					'type'   => array( 'simple', 'variable' ),
					'limit'  => $batch_size,
					'page'   => $product_page,
					'return' => 'ids',
				)
			);

			if ( empty( $product_ids ) || ! is_array( $product_ids ) ) {
				break;
			}

			foreach ( $product_ids as $pid ) {
				if ( (int) $pid === $box_id ) {
					continue; // Never flag the Mystery Box product itself.
				}
				$product = wc_get_product( $pid );
				if ( ! $product ) {
					continue;
				}

				$targets = array();
				if ( $product->is_type( 'variable' ) ) {
					foreach ( $product->get_children() as $child_id ) {
						$variation = wc_get_product( $child_id );
						if ( $variation ) {
							$targets[] = $variation;
						}
					}
				} else {
					$targets[] = $product;
				}

				foreach ( $targets as $item ) {
					$id          = (int) $item->get_id();
					$qty         = $item->managing_stock() ? max( 0, (int) $item->get_stock_quantity() ) : 0;
					$prev_sold   = (int) get_post_meta( $id, self::META_LAST_SOLD, true );
					$sold_ts     = isset( $last_sold[ $id ] ) ? $last_sold[ $id ] : $prev_sold;
					$days_unsold = $sold_ts > 0
						? max( 0, (int) floor( ( $now - $sold_ts ) / DAY_IN_SECONDS ) )
						: $window_days;

					$expiry   = (string) get_post_meta( $id, self::META_EXPIRY_DATE, true );
					$strategy = (string) get_post_meta( $id, self::META_STRATEGY, true );
					if ( '' === $strategy ) {
						$strategy = 'NONE';
					}

					$status = self::compute_status( $qty, $days_unsold, $expiry, $strategy, $settings );

					update_post_meta( $id, self::META_LAST_SOLD, $sold_ts );
					update_post_meta( $id, self::META_DAYS_UNSOLD, $days_unsold );
					update_post_meta( $id, self::META_STATUS, $status );
					++$scanned;
				}
			}

			++$product_page;
		} while ( count( $product_ids ) === $batch_size && $product_page <= 50 );

		self::flush_cache();

		update_option(
			self::OPTION_LAST_SCAN,
			array(
				'timestamp'   => $now,
				'scanned'     => $scanned,
				'window_days' => $window_days,
			),
			false
		);

		return array(
			'scanned'     => $scanned,
			'window_days' => $window_days,
		);
	}

	/**
	 * Re-evaluate status meta for all tracked products after rule changes.
	 */
	public static function recompute_statuses() {
		$settings = StockReviva_Settings::get_all();
		$ids      = self::get_tracked_product_ids();

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$qty         = $product->managing_stock() ? max( 0, (int) $product->get_stock_quantity() ) : 0;
			$days_unsold = (int) get_post_meta( $id, self::META_DAYS_UNSOLD, true );
			$expiry      = (string) get_post_meta( $id, self::META_EXPIRY_DATE, true );
			$strategy    = (string) get_post_meta( $id, self::META_STRATEGY, true );
			$status      = self::compute_status( $qty, $days_unsold, $expiry, $strategy ? $strategy : 'NONE', $settings );
			update_post_meta( $id, self::META_STATUS, $status );
		}

		self::flush_cache();
	}

	/**
	 * Fetch all product/variation IDs scanned by StockReviva.
	 *
	 * @return int[]
	 */
	public static function get_tracked_product_ids() {
		$cached = wp_cache_get( 'tracked_ids', self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status != %s",
				self::META_STATUS,
				'trash'
			)
		);
		$result = array_map( 'intval', (array) $ids );
		wp_cache_set( 'tracked_ids', $result, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Move product/variation IDs to a clearance strategy.
	 *
	 * @param int[]  $ids      Product/variation IDs.
	 * @param string $strategy NONE | MYSTERY_BOX | AUTO_DISCOUNT.
	 * @return true|WP_Error
	 */
	public static function move_to_clearance( $ids, $strategy ) {
		$allowed = array( 'NONE', 'MYSTERY_BOX', 'AUTO_DISCOUNT' );
		if ( ! in_array( $strategy, $allowed, true ) ) {
			return new WP_Error( 'invalid_strategy', __( 'Invalid clearance strategy.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) );
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return new WP_Error( 'empty_selection', __( 'Please select at least one product.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) );
		}

		$settings = StockReviva_Settings::get_all();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			update_post_meta( $id, self::META_STRATEGY, $strategy );
			$qty         = $product->managing_stock() ? max( 0, (int) $product->get_stock_quantity() ) : 0;
			$days_unsold = (int) get_post_meta( $id, self::META_DAYS_UNSOLD, true );
			$expiry      = (string) get_post_meta( $id, self::META_EXPIRY_DATE, true );
			$status      = self::compute_status( $qty, $days_unsold, $expiry, $strategy, $settings );
			update_post_meta( $id, self::META_STATUS, $status );
		}

		self::flush_cache();
		return true;
	}

	/**
	 * Set or clear an expiry date for a product/variation.
	 *
	 * @param int    $id       Product/variation ID.
	 * @param string $date_str YYYY-MM-DD or empty string to clear.
	 * @return true|WP_Error
	 */
	public static function set_expiry_date( $id, $date_str ) {
		$id       = absint( $id );
		$date_str = trim( sanitize_text_field( $date_str ) );
		if ( $id <= 0 ) {
			return new WP_Error( 'invalid_product', __( 'Invalid product ID.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) );
		}

		if ( '' !== $date_str ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_str ) ) {
				return new WP_Error( 'invalid_date', __( 'Invalid date format. Use YYYY-MM-DD.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) );
			}
			$parts = explode( '-', $date_str );
			if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
				return new WP_Error( 'invalid_calendar_date', __( 'Invalid calendar date.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) );
			}

			update_post_meta( $id, self::META_EXPIRY_DATE, $date_str );
		} else {
			delete_post_meta( $id, self::META_EXPIRY_DATE );
		}

		$product = wc_get_product( $id );
		if ( $product ) {
			$settings    = StockReviva_Settings::get_all();
			$qty         = $product->managing_stock() ? max( 0, (int) $product->get_stock_quantity() ) : 0;
			$days_unsold = (int) get_post_meta( $id, self::META_DAYS_UNSOLD, true );
			$strategy    = (string) get_post_meta( $id, self::META_STRATEGY, true );
			$status      = self::compute_status( $qty, $days_unsold, $date_str, $strategy ? $strategy : 'NONE', $settings );
			update_post_meta( $id, self::META_STATUS, $status );
		}

		self::flush_cache();
		return true;
	}

	/**
	 * Bulk import expiry dates from CSV text ("sku,YYYY-MM-DD").
	 *
	 * @param string $csv_text Raw CSV text.
	 * @return array{updated:int,unmatched:string[],invalid:int}
	 */
	public static function import_expiry_csv( $csv_text ) {
		$lines = preg_split( '/\r\n|\r|\n/', trim( (string) $csv_text ) );
		if ( ! is_array( $lines ) ) {
			$lines = array();
		}
		if ( count( $lines ) > 2000 ) {
			$lines = array_slice( $lines, 0, 2000 );
		}

		$updated   = 0;
		$unmatched = array();
		$invalid   = 0;

		foreach ( $lines as $idx => $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$cols = str_getcsv( $line );
			if ( count( $cols ) < 2 ) {
				++$invalid;
				continue;
			}
			$sku  = sanitize_text_field( trim( $cols[0] ) );
			$date = sanitize_text_field( trim( $cols[1] ) );

			// Skip header row.
			if ( 0 === $idx && 'sku' === strtolower( $sku ) ) {
				continue;
			}

			$product_id = wc_get_product_id_by_sku( $sku );
			if ( ! $product_id ) {
				$unmatched[] = $sku;
				continue;
			}

			$res = self::set_expiry_date( $product_id, $date );
			if ( is_wp_error( $res ) ) {
				++$invalid;
			} else {
				++$updated;
			}
		}

		return array(
			'updated'   => $updated,
			'unmatched' => array_slice( array_unique( $unmatched ), 0, 20 ),
			'invalid'   => $invalid,
		);
	}

	/**
	 * Get IDs currently in any clearance strategy (MYSTERY_BOX or AUTO_DISCOUNT).
	 *
	 * @param string|null $strategy Optional specific strategy filter.
	 * @return int[]
	 */
	public static function get_clearance_product_ids( $strategy = null ) {
		$cache_key = null !== $strategy ? 'clearance_ids_' . $strategy : 'clearance_ids_all';
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		if ( null !== $strategy ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_status != %s",
					self::META_STRATEGY,
					$strategy,
					'trash'
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value IN (%s, %s) AND p.post_status != %s",
					self::META_STRATEGY,
					'MYSTERY_BOX',
					'AUTO_DISCOUNT',
					'trash'
				)
			);
		}

		$result = array_map( 'intval', (array) $ids );
		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Get IDs with a saved expiry date.
	 *
	 * @return int[]
	 */
	public static function get_expiry_tracked_ids() {
		$cached = wp_cache_get( 'expiry_ids', self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value != %s AND p.post_status != %s",
				self::META_EXPIRY_DATE,
				'',
				'trash'
			)
		);
		$result = array_map( 'intval', (array) $ids );
		wp_cache_set( 'expiry_ids', $result, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Build dashboard summary & tracked rows sorted by highest cash locked.
	 *
	 * @return array
	 */
	public static function get_dashboard_data() {
		$settings = StockReviva_Settings::get_all();
		$ids      = self::get_tracked_product_ids();

		$flagged_rows       = array();
		$all_rows           = array();
		$total_cash_locked  = 0.0;
		$dead_stock_count   = 0;
		$expiring_count     = 0;
		$in_clearance_count = 0;

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || 'trash' === $product->get_status() ) {
				continue;
			}
			$status   = (string) get_post_meta( $id, self::META_STATUS, true );
			$strategy = (string) get_post_meta( $id, self::META_STRATEGY, true );
			$expiry   = (string) get_post_meta( $id, self::META_EXPIRY_DATE, true );
			$days     = (int) get_post_meta( $id, self::META_DAYS_UNSOLD, true );
			$qty      = $product->managing_stock() ? max( 0, (int) $product->get_stock_quantity() ) : 0;
			$price    = (float) $product->get_regular_price();
			if ( $price <= 0 ) {
				$price = (float) $product->get_price();
			}
			$cash_locked = $price * $qty;

			if ( 'DEAD_STOCK' === $status ) {
				++$dead_stock_count;
				$total_cash_locked += $cash_locked;
			} elseif ( 'EXPIRING_SOON' === $status ) {
				++$expiring_count;
				$total_cash_locked += $cash_locked;
			} elseif ( 'IN_CLEARANCE' === $status ) {
				++$in_clearance_count;
			}

			$row = array(
				'id'             => $id,
				'title'          => $product->get_name(),
				'sku'            => $product->get_sku(),
				'managing_stock' => $product->managing_stock(),
				'price'          => $price,
				'qty'            => $qty,
				'cash_locked'    => $cash_locked,
				'days_unsold'    => $days,
				'expiry'         => $expiry,
				'days_left'      => self::days_left( $expiry ),
				'status'         => $status ? $status : 'HEALTHY',
				'strategy'       => $strategy ? $strategy : 'NONE',
				'suggested'      => self::suggest_strategy( $expiry, $settings ),
				'edit_url'       => get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $id, 'raw' ),
			);

			$all_rows[] = $row;
			if ( 'HEALTHY' !== $row['status'] ) {
				$flagged_rows[] = $row;
			}
		}

		$sort_by_cash = function ( $a, $b ) {
			return $b['cash_locked'] <=> $a['cash_locked'];
		};
		usort( $flagged_rows, $sort_by_cash );
		usort( $all_rows, $sort_by_cash );

		return array(
			'tracked_count'      => count( $all_rows ),
			'total_cash_locked'  => $total_cash_locked,
			'dead_stock_count'   => $dead_stock_count,
			'expiring_count'     => $expiring_count,
			'in_clearance_count' => $in_clearance_count,
			'rows'               => $flagged_rows,
			'all_rows'           => $all_rows,
			'last_scan'          => get_option( self::OPTION_LAST_SCAN, null ),
		);
	}
}
