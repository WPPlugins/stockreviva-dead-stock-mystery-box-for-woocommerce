<?php
/**
 * WordPress / WooCommerce Admin UI & Action Handlers for StockReviva.
 *
 * @package StockReviva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StockReviva_Admin {

	const PAGE_SLUG = 'stockreviva-deadstock';
	const PAGE_SIZE = 20;

	/**
	 * Register admin menu, scripts, and secure POST handlers.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_stockreviva_action', array( __CLASS__, 'handle_post_action' ) );
	}

	/**
	 * Add StockReviva submenu under WooCommerce.
	 */
	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'StockReviva Dead Stock', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			__( 'StockReviva Dead Stock', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Load admin CSS only on the StockReviva page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'stockreviva-admin',
			STOCKREVIVA_URL . 'assets/admin.css',
			array(),
			STOCKREVIVA_VERSION
		);
	}

	/**
	 * Handle all admin form submissions with capability + nonce verification.
	 */
	public static function handle_post_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'stockreviva_admin_action' );

		$intent   = isset( $_POST['stockreviva_intent'] ) ? sanitize_key( wp_unslash( $_POST['stockreviva_intent'] ) ) : '';
		$tab      = isset( $_POST['stockreviva_tab'] ) ? sanitize_key( wp_unslash( $_POST['stockreviva_tab'] ) ) : 'dashboard';
		$msg_type = 'success';
		$message  = '';

		switch ( $intent ) {
			case 'scan_store':
				$res     = StockReviva_Scanner::scan_store();
				$message = sprintf(
					/* translators: 1: scanned count, 2: days window */
					__( 'Scanned %1$d products/variations against the last %2$d days of orders.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
					(int) $res['scanned'],
					(int) $res['window_days']
				);
				break;

			case 'move_clearance':
				$strategy = isset( $_POST['strategy'] ) ? sanitize_text_field( wp_unslash( $_POST['strategy'] ) ) : 'NONE';
				$raw_ids  = ( isset( $_POST['product_ids'] ) && is_array( $_POST['product_ids'] ) )
					? array_map( 'absint', wp_unslash( $_POST['product_ids'] ) )
					: array();
				$res      = StockReviva_Scanner::move_to_clearance( $raw_ids, $strategy );
				if ( is_wp_error( $res ) ) {
					$msg_type = 'error';
					$message  = $res->get_error_message();
				} else {
					StockReviva_Mystery_Box::refresh_box_stock();
					$message = 'NONE' === $strategy
						? __( 'Removed selected product(s) from clearance.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' )
						: __( 'Updated clearance strategy. Visit Mystery Box & Discounts to sync your campaign.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				}
				break;

			case 'set_expiry':
				$pid  = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
				$date = isset( $_POST['expiry_date'] ) ? sanitize_text_field( wp_unslash( $_POST['expiry_date'] ) ) : '';
				$res  = StockReviva_Scanner::set_expiry_date( $pid, $date );
				if ( is_wp_error( $res ) ) {
					$msg_type = 'error';
					$message  = $res->get_error_message();
				} else {
					$message = __( 'Expiry date updated.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				}
				break;

			case 'save_rules':
				$res = StockReviva_Settings::update(
					array(
						'dead_stock_days'     => isset( $_POST['dead_stock_days'] ) ? absint( wp_unslash( $_POST['dead_stock_days'] ) ) : 60,
						'min_stock_threshold' => isset( $_POST['min_stock_threshold'] ) ? absint( wp_unslash( $_POST['min_stock_threshold'] ) ) : 5,
						'expiring_soon_days'  => isset( $_POST['expiring_soon_days'] ) ? absint( wp_unslash( $_POST['expiring_soon_days'] ) ) : 60,
						'mystery_box_days'    => isset( $_POST['mystery_box_days'] ) ? absint( wp_unslash( $_POST['mystery_box_days'] ) ) : 15,
						'discount_60_days'    => isset( $_POST['discount_60_days'] ) ? absint( wp_unslash( $_POST['discount_60_days'] ) ) : 20,
						'discount_30_days'    => isset( $_POST['discount_30_days'] ) ? absint( wp_unslash( $_POST['discount_30_days'] ) ) : 40,
					)
				);
				if ( is_wp_error( $res ) ) {
					$msg_type = 'error';
					$message  = $res->get_error_message();
				} else {
					StockReviva_Scanner::recompute_statuses();
					$message = __( 'Rules saved and product statuses re-evaluated.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				}
				break;

			case 'import_csv':
				$csv = isset( $_POST['expiry_csv'] ) ? sanitize_textarea_field( wp_unslash( $_POST['expiry_csv'] ) ) : '';
				$res = StockReviva_Scanner::import_expiry_csv( $csv );
				if ( $res['updated'] > 0 ) {
					$message = sprintf(
						/* translators: %d: updated SKUs count */
						__( 'Imported expiry dates for %d SKU(s).', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
						(int) $res['updated']
					);
					if ( ! empty( $res['unmatched'] ) ) {
						$message .= ' ' . sprintf(
							/* translators: %s: comma-separated SKUs */
							__( 'Unknown SKUs: %s.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
							implode( ', ', $res['unmatched'] )
						);
					}
					if ( $res['invalid'] > 0 ) {
						$message .= ' ' . sprintf(
							/* translators: %d: invalid rows count */
							__( 'Skipped %d invalid row(s).', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
							(int) $res['invalid']
						);
					}
				} else {
					$msg_type = 'error';
					$message  = __( 'No valid matching SKUs found. Use format: sku,YYYY-MM-DD', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				}
				break;

			case 'sync_mystery_box':
				$title     = isset( $_POST['mystery_box_title'] ) ? sanitize_text_field( wp_unslash( $_POST['mystery_box_title'] ) ) : 'Curated Mystery Box';
				$raw_price = isset( $_POST['mystery_box_price'] ) ? sanitize_text_field( wp_unslash( $_POST['mystery_box_price'] ) ) : '25.00';
				$price     = (float) $raw_price;
				$items     = isset( $_POST['items_per_box'] ) ? absint( wp_unslash( $_POST['items_per_box'] ) ) : 3;
				$res       = StockReviva_Mystery_Box::sync_product( $title, $price, $items );
				if ( is_wp_error( $res ) ) {
					$msg_type = 'error';
					$message  = $res->get_error_message();
				} elseif ( 0 === (int) $res['boxes'] ) {
					$msg_type = 'warning';
					$message  = __( 'Mystery Box product saved as Out of Stock (0 boxes). Add Dead Stock SKUs to the Mystery Box Pool first.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				} else {
					$message = sprintf(
						/* translators: 1: boxes count, 2: pooled units */
						__( 'Mystery Box synced live — %1$d box(es) available from %2$d pooled units.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
						(int) $res['boxes'],
						(int) $res['total_units']
					);
				}
				break;

			case 'toggle_auto_discounts':
				$enabled_raw = isset( $_POST['auto_discount_enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['auto_discount_enabled'] ) ) : '0';
				$enabled     = ( '1' === $enabled_raw ) ? 1 : 0;
				StockReviva_Settings::update( array( 'auto_discount_enabled' => $enabled ) );
				$message = $enabled
					? __( 'Automatic Checkout Discounts are now ACTIVE.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' )
					: __( 'Automatic Checkout Discounts have been paused.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				break;

			default:
				$msg_type = 'error';
				$message  = __( 'Unknown action.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				break;
		}

		$redirect = add_query_arg(
			array(
				'page' => self::PAGE_SLUG,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
		set_transient(
			'stockreviva_notice_' . get_current_user_id(),
			array(
				'type'    => $msg_type,
				'message' => $message,
			),
			60
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render main StockReviva admin page with tabbed navigation.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		if ( ! in_array( $tab, array( 'dashboard', 'campaigns', 'rules' ), true ) ) {
			$tab = 'dashboard';
		}

		$settings = StockReviva_Settings::get_all();
		$data     = StockReviva_Scanner::get_dashboard_data();
		$base_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		echo '<div class="wrap stockreviva-wrap">';

		// Header.
		echo '<div class="stockreviva-header">';
		echo '<div class="stockreviva-title-group">';
		echo '<h1>' . esc_html__( 'StockReviva — Dead Stock & Mystery Box for WooCommerce', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</h1>';
		echo '<p class="stockreviva-subtitle">' . esc_html(
			sprintf(
				/* translators: 1: tracked count, 2: days, 3: min stock */
				__( 'Tracking %1$d SKUs · Dead-stock rule: %2$d+ days unsold & >= %3$d units in stock', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
				(int) $data['tracked_count'],
				(int) $settings['dead_stock_days'],
				(int) $settings['min_stock_threshold']
			)
		) . '</p>';
		echo '</div>';

		echo '<div class="stockreviva-header-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
		wp_nonce_field( 'stockreviva_admin_action' );
		echo '<input type="hidden" name="action" value="stockreviva_action" />';
		echo '<input type="hidden" name="stockreviva_intent" value="scan_store" />';
		echo '<input type="hidden" name="stockreviva_tab" value="' . esc_attr( $tab ) . '" />';
		echo '<button type="submit" class="button stockreviva-btn-primary">' . esc_html__( 'Scan Store Inventory', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';

		// Notice banner (stored per-user in transient, never reflected from URL query string).
		$notice_key  = 'stockreviva_notice_' . get_current_user_id();
		$notice_data = get_transient( $notice_key );
		if ( is_array( $notice_data ) && ! empty( $notice_data['message'] ) ) {
			delete_transient( $notice_key );
			$type = isset( $notice_data['type'] ) ? sanitize_key( $notice_data['type'] ) : 'success';
			$cls  = 'error' === $type ? 'notice-error' : ( 'warning' === $type ? 'notice-warning' : 'notice-success' );
			echo '<div class="notice ' . esc_attr( $cls ) . ' is-dismissible"><p>' . esc_html( $notice_data['message'] ) . '</p></div>';
		}

		// Navigation Tabs.
		$tabs = array(
			'dashboard' => __( 'Cash-Locked Scanner', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			'campaigns' => __( 'Mystery Box & Discounts', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			'rules'     => __( 'Dead-Stock & Expiry Rules', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
		);
		echo '<nav class="stockreviva-tabs">';
		foreach ( $tabs as $key => $label ) {
			$active = $key === $tab ? ' stockreviva-tab-active' : '';
			echo '<a class="stockreviva-tab' . esc_attr( $active ) . '" href="' . esc_url( add_query_arg( 'tab', $key, $base_url ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		if ( 'campaigns' === $tab ) {
			self::render_campaigns_tab( $settings );
		} elseif ( 'rules' === $tab ) {
			self::render_rules_tab( $settings );
		} else {
			self::render_dashboard_tab( $data, $settings, $base_url );
		}

		echo '</div>';
	}

	/**
	 * Render Tab 1: Executive KPIs + Filterable & Paginated Dead-Stock Table.
	 *
	 * @param array  $data     Dashboard data.
	 * @param array  $settings Plugin settings.
	 * @param string $base_url Base admin URL.
	 */
	private static function render_dashboard_tab( $data, $settings, $base_url ) {
		// KPI Cards.
		echo '<div class="stockreviva-kpi-grid">';

		echo '<div class="stockreviva-kpi-card">';
		echo '<div class="stockreviva-kpi-top"><span class="stockreviva-kpi-label">' . esc_html__( 'Total Cash Locked', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span><span class="stockreviva-badge stockreviva-badge-red">' . esc_html__( 'At risk', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span></div>';
		echo '<div class="stockreviva-kpi-value stockreviva-danger">' . wp_kses_post( wc_price( $data['total_cash_locked'], array( 'decimals' => 0 ) ) ) . '</div>';
		echo '<div class="stockreviva-kpi-sub">' . esc_html__( 'Retail value tied up on shelves', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</div>';
		echo '</div>';

		$days_badge = sprintf(
			/* translators: %d: dead stock days threshold */
			__( '%d+ days', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			(int) $settings['dead_stock_days']
		);
		$min_stock_note = sprintf(
			/* translators: %d: minimum stock quantity threshold */
			__( 'Zero recent sales with >= %d units', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
			(int) $settings['min_stock_threshold']
		);
		echo '<div class="stockreviva-kpi-card">';
		echo '<div class="stockreviva-kpi-top"><span class="stockreviva-kpi-label">' . esc_html__( 'Dead-Stock SKUs', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span><span class="stockreviva-badge stockreviva-badge-red">' . esc_html( $days_badge ) . '</span></div>';
		echo '<div class="stockreviva-kpi-value">' . esc_html( (string) $data['dead_stock_count'] ) . '</div>';
		echo '<div class="stockreviva-kpi-sub">' . esc_html( $min_stock_note ) . '</div>';
		echo '</div>';

		echo '<div class="stockreviva-kpi-card">';
		echo '<div class="stockreviva-kpi-top"><span class="stockreviva-kpi-label">' . esc_html__( 'Expiring Soon SKUs', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span><span class="stockreviva-badge stockreviva-badge-amber">' . esc_html__( 'Expiry ladder', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span></div>';
		echo '<div class="stockreviva-kpi-value stockreviva-warning">' . esc_html( (string) $data['expiring_count'] ) . '</div>';
		echo '<div class="stockreviva-kpi-sub">' . esc_html__( 'Set dates inline or import CSV', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</div>';
		echo '</div>';

		echo '<div class="stockreviva-kpi-card">';
		echo '<div class="stockreviva-kpi-top"><span class="stockreviva-kpi-label">' . esc_html__( 'Active in Clearance', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span><span class="stockreviva-badge stockreviva-badge-green">' . esc_html__( 'Active', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span></div>';
		echo '<div class="stockreviva-kpi-value stockreviva-success">' . esc_html( (string) $data['in_clearance_count'] ) . '</div>';
		echo '<div class="stockreviva-kpi-sub">' . esc_html__( 'Synced to Mystery Box or Auto-Discount', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</div>';
		echo '</div>';

		echo '</div>';

		// Filtering & Search.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter = isset( $_GET['stockreviva_filter'] ) ? sanitize_key( wp_unslash( $_GET['stockreviva_filter'] ) ) : 'flagged';
		if ( ! in_array( $filter, array( 'flagged', 'dead', 'expiring', 'clearance', 'all' ), true ) ) {
			$filter = 'flagged';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['stockreviva_search'] ) ? sanitize_text_field( wp_unslash( $_GET['stockreviva_search'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['stockreviva_page'] ) ? max( 1, absint( wp_unslash( $_GET['stockreviva_page'] ) ) ) : 1;

		$source_rows = 'all' === $filter ? $data['all_rows'] : $data['rows'];

		$rows = array_values(
			array_filter(
				$source_rows,
				function ( $r ) use ( $filter, $search ) {
					if ( 'dead' === $filter && 'DEAD_STOCK' !== $r['status'] ) {
						return false;
					}
					if ( 'expiring' === $filter && 'EXPIRING_SOON' !== $r['status'] ) {
						return false;
					}
					if ( 'clearance' === $filter && 'IN_CLEARANCE' !== $r['status'] ) {
						return false;
					}
					if ( '' !== $search ) {
						$needle = strtolower( $search );
						if ( false === strpos( strtolower( (string) $r['title'] ), $needle ) && false === strpos( strtolower( (string) $r['sku'] ), $needle ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);

		$total       = count( $rows );
		$total_pages = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
		$paged       = min( $paged, $total_pages );
		$offset      = ( $paged - 1 ) * self::PAGE_SIZE;
		$page_rows   = array_slice( $rows, $offset, self::PAGE_SIZE );

		echo '<div class="stockreviva-table-card">';

		// Toolbar.
		echo '<div class="stockreviva-toolbar">';
		echo '<div class="stockreviva-filter-pills">';
		$pills = array(
			/* translators: %d: total flagged products count */
			'flagged'   => sprintf( __( 'All Flagged (%d)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), count( $data['rows'] ) ),
			/* translators: %d: dead stock products count */
			'dead'      => sprintf( __( 'Dead Stock (%d)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), (int) $data['dead_stock_count'] ),
			/* translators: %d: expiring soon products count */
			'expiring'  => sprintf( __( 'Expiring Soon (%d)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), (int) $data['expiring_count'] ),
			/* translators: %d: products in clearance count */
			'clearance' => sprintf( __( 'In Clearance (%d)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), (int) $data['in_clearance_count'] ),
			/* translators: %d: all tracked products count */
			'all'       => sprintf( __( 'All Scanned (%d)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), (int) $data['tracked_count'] ),
		);
		foreach ( $pills as $pk => $pl ) {
			$pcls = $pk === $filter ? 'stockreviva-pill stockreviva-pill-active' : 'stockreviva-pill';
			$purl = add_query_arg(
				array(
					'tab'                => 'dashboard',
					'stockreviva_filter' => $pk,
					'stockreviva_search' => $search,
				),
				$base_url
			);
			echo '<a class="' . esc_attr( $pcls ) . '" href="' . esc_url( $purl ) . '">' . esc_html( $pl ) . '</a>';
		}
		echo '</div>';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="display:flex;gap:6px;margin:0;">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '" />';
		echo '<input type="hidden" name="tab" value="dashboard" />';
		echo '<input type="hidden" name="stockreviva_filter" value="' . esc_attr( $filter ) . '" />';
		echo '<input type="search" name="stockreviva_search" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search product or SKU...', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '" style="width:220px;" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</button>';
		echo '</form>';
		echo '</div>';

		if ( empty( $page_rows ) ) {
			echo '<div class="stockreviva-empty">';
			if ( 0 === (int) $data['tracked_count'] ) {
				echo '<p><strong>' . esc_html__( 'No inventory scanned yet.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</strong></p>';
				echo '<p>' . esc_html__( 'Click "Scan Store Inventory" above to analyze your WooCommerce catalog. Products must have WooCommerce "Manage stock?" enabled to track unit quantities.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</p>';
			} elseif ( 'flagged' === $filter && '' === $search ) {
				echo '<p><strong>' . esc_html__( 'No flagged dead-stock or expiring items matched your current thresholds.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</strong></p>';
				echo '<p>' . esc_html__( 'Switch to "All Scanned" to view all tracked products and assign expiry dates inline, or adjust your thresholds under Dead-Stock & Expiry Rules.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</p>';
			} else {
				echo '<p><strong>' . esc_html__( 'No matching products found for this filter.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</strong></p>';
			}
			echo '</div>';
			echo '</div>';
			return;
		}

		echo '<table class="stockreviva-table">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Product / Variant', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Stock', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Cash Locked', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Unsold', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Expiry Date', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Quick Action', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $page_rows as $r ) {
			echo '<tr>';

			// Product.
			echo '<td>';
			if ( ! empty( $r['edit_url'] ) ) {
				echo '<a class="stockreviva-prod-title" href="' . esc_url( $r['edit_url'] ) . '" title="' . esc_attr( $r['title'] ) . '">' . esc_html( $r['title'] ) . '</a>';
			} else {
				echo '<span class="stockreviva-prod-title" title="' . esc_attr( $r['title'] ) . '">' . esc_html( $r['title'] ) . '</span>';
			}
			$sku_text = '' !== (string) $r['sku']
				? sprintf(
					/* translators: %s: product SKU */
					__( 'SKU: %s', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
					(string) $r['sku']
				)
				: __( 'No SKU', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
			echo '<span class="stockreviva-prod-meta">' . esc_html( $sku_text ) . ' · ' . wp_kses_post( wc_price( $r['price'] ) ) . '</span>';
			echo '</td>';

			if ( $r['managing_stock'] ) {
				echo '<td><strong>' . esc_html( (string) $r['qty'] ) . '</strong></td>';
			} else {
				echo '<td><span class="stockreviva-prod-meta">' . esc_html__( 'Not tracked', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span></td>';
			}
			echo '<td><strong>' . wp_kses_post( wc_price( $r['cash_locked'], array( 'decimals' => 0 ) ) ) . '</strong></td>';
			/* translators: %d: number of days since last sale */
			echo '<td>' . esc_html( sprintf( __( '%dd', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), (int) $r['days_unsold'] ) ) . '</td>';

			// Inline Expiry Form.
			echo '<td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:4px;align-items:center;margin:0;">';
			wp_nonce_field( 'stockreviva_admin_action' );
			echo '<input type="hidden" name="action" value="stockreviva_action" />';
			echo '<input type="hidden" name="stockreviva_intent" value="set_expiry" />';
			echo '<input type="hidden" name="stockreviva_tab" value="dashboard" />';
			echo '<input type="hidden" name="product_id" value="' . esc_attr( (string) $r['id'] ) . '" />';
			echo '<input type="date" name="expiry_date" value="' . esc_attr( $r['expiry'] ) . '" style="width:130px;padding:3px 6px;" />';
			echo '<button type="submit" class="button button-small">' . esc_html__( 'Save', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</button>';
			echo '</form>';
			if ( null !== $r['days_left'] ) {
				$days_left_label = sprintf(
					/* translators: %d: days remaining until expiry */
					__( '%d days left', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
					(int) $r['days_left']
				);
				echo '<div class="stockreviva-prod-meta">' . esc_html( $days_left_label ) . '</div>';
			}
			echo '</td>';

			// Status Badge.
			echo '<td>';
			if ( 'IN_CLEARANCE' === $r['status'] ) {
				$lbl = 'MYSTERY_BOX' === $r['strategy'] ? __( 'Mystery Box', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) : __( 'Auto-Discount', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				echo '<span class="stockreviva-badge stockreviva-badge-blue">' . esc_html( $lbl ) . '</span>';
			} elseif ( 'EXPIRING_SOON' === $r['status'] ) {
				echo '<span class="stockreviva-badge stockreviva-badge-amber">' . esc_html__( 'Expiring soon', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span>';
			} elseif ( 'DEAD_STOCK' === $r['status'] ) {
				echo '<span class="stockreviva-badge stockreviva-badge-red">' . esc_html__( 'Dead stock', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span>';
			} else {
				echo '<span class="stockreviva-badge stockreviva-badge-green">' . esc_html__( 'Healthy', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span>';
			}
			echo '</td>';

			// Quick Actions.
			echo '<td><div class="stockreviva-actions-row">';
			self::render_strategy_btn( $r['id'], 'MYSTERY_BOX', 'MYSTERY_BOX' === $r['strategy'] ? __( 'In Box', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) : __( '+ Mystery Box', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), 'MYSTERY_BOX' === $r['strategy'] || 'MYSTERY_BOX' === $r['suggested'] );
			self::render_strategy_btn( $r['id'], 'AUTO_DISCOUNT', 'AUTO_DISCOUNT' === $r['strategy'] ? __( 'Discounted', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) : __( '% Discount', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), 'AUTO_DISCOUNT' === $r['strategy'] || 'AUTO_DISCOUNT' === $r['suggested'] );
			if ( 'NONE' !== $r['strategy'] ) {
				self::render_strategy_btn( $r['id'], 'NONE', __( 'Remove', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), false );
			}
			echo '</div></td>';

			echo '</tr>';
		}

		echo '</tbody></table>';

		// Pagination Footer.
		if ( $total > self::PAGE_SIZE ) {
			$from = $offset + 1;
			$to   = min( $offset + self::PAGE_SIZE, $total );
			echo '<div class="stockreviva-pagination">';
			/* translators: 1: first item number, 2: last item number, 3: total items */
			echo '<span>' . esc_html( sprintf( __( 'Showing %1$d-%2$d of %3$d variants', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ), $from, $to, $total ) ) . '</span>';
			echo '<div style="display:flex;gap:6px;">';
			if ( $paged > 1 ) {
				$prev_url = add_query_arg(
					array(
						'tab'                => 'dashboard',
						'stockreviva_filter' => $filter,
						'stockreviva_search' => $search,
						'stockreviva_page'   => $paged - 1,
					),
					$base_url
				);
				echo '<a class="button" href="' . esc_url( $prev_url ) . '">&larr; ' . esc_html__( 'Previous', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</a>';
			}
			if ( $paged < $total_pages ) {
				$next_url = add_query_arg(
					array(
						'tab'                => 'dashboard',
						'stockreviva_filter' => $filter,
						'stockreviva_search' => $search,
						'stockreviva_page'   => $paged + 1,
					),
					$base_url
				);
				echo '<a class="button" href="' . esc_url( $next_url ) . '">' . esc_html__( 'Next', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . ' &rarr;</a>';
			}
			echo '</div></div>';
		}

		echo '</div>';
	}

	/**
	 * Render inline POST button to switch a product's clearance strategy.
	 *
	 * @param int    $id         Product ID.
	 * @param string $strategy   Target strategy.
	 * @param string $label      Button text.
	 * @param bool   $is_primary Highlight primary style.
	 */
	private static function render_strategy_btn( $id, $strategy, $label, $is_primary ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
		wp_nonce_field( 'stockreviva_admin_action' );
		echo '<input type="hidden" name="action" value="stockreviva_action" />';
		echo '<input type="hidden" name="stockreviva_intent" value="move_clearance" />';
		echo '<input type="hidden" name="stockreviva_tab" value="dashboard" />';
		echo '<input type="hidden" name="product_ids[]" value="' . esc_attr( (string) $id ) . '" />';
		echo '<input type="hidden" name="strategy" value="' . esc_attr( $strategy ) . '" />';
		$cls = $is_primary ? 'button button-primary button-small' : 'button button-small';
		echo '<button type="submit" class="' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Render Tab 2: Mystery Box + Automatic Checkout Discount Campaigns.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function render_campaigns_tab( $settings ) {
		$pool       = StockReviva_Mystery_Box::get_pool_summary();
		$auto_count = count( StockReviva_Scanner::get_clearance_product_ids( 'AUTO_DISCOUNT' ) );
		$box_id     = (int) $settings['mystery_box_product_id'];

		echo '<div class="stockreviva-grid-2">';

		// Card A: Mystery Box.
		echo '<div class="stockreviva-card">';
		echo '<h2>' . esc_html__( 'Mode A — Mystery Box Engine', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</h2>';
		echo '<p class="stockreviva-subtitle" style="margin-bottom:14px;">' . esc_html(
			sprintf(
				/* translators: 1: variants, 2: units, 3: boxes */
				__( 'Pool: %1$d SKU(s), %2$d unit(s) -> %3$d sellable Mystery Box(es). When ordered, StockReviva picks distinct in-stock SKUs, decrements inventory, and writes the warehouse packing list into the Order Note.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
				(int) $pool['variants'],
				(int) $pool['units'],
				(int) $pool['boxes']
			)
		) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'stockreviva_admin_action' );
		echo '<input type="hidden" name="action" value="stockreviva_action" />';
		echo '<input type="hidden" name="stockreviva_intent" value="sync_mystery_box" />';
		echo '<input type="hidden" name="stockreviva_tab" value="campaigns" />';

		echo '<div class="stockreviva-field" style="margin-bottom:12px;">';
		echo '<label for="stockreviva_box_title">' . esc_html__( 'Mystery Box Product Title', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label>';
		echo '<input id="stockreviva_box_title" type="text" name="mystery_box_title" value="' . esc_attr( $settings['mystery_box_title'] ) . '" required />';
		echo '</div>';

		echo '<div class="stockreviva-form-grid">';
		echo '<div class="stockreviva-field"><label for="stockreviva_box_price">' . esc_html__( 'Box Selling Price', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label>';
		echo '<input id="stockreviva_box_price" type="number" step="0.01" min="1" name="mystery_box_price" value="' . esc_attr( (string) $settings['mystery_box_price'] ) . '" required /></div>';
		echo '<div class="stockreviva-field"><label for="stockreviva_box_items">' . esc_html__( 'Distinct Items Per Box', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label>';
		echo '<input id="stockreviva_box_items" type="number" min="1" max="25" name="items_per_box" value="' . esc_attr( (string) $settings['items_per_box'] ) . '" required /></div>';
		echo '</div>';

		echo '<button type="submit" class="button stockreviva-btn-primary">' . esc_html( $box_id > 0 ? __( 'Update / Sync Mystery Box Product', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) : __( 'Create / Publish Mystery Box Product', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) ) . '</button>';
		if ( $box_id > 0 && get_permalink( $box_id ) ) {
			echo ' <a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url( get_permalink( $box_id ) ) . '">' . esc_html__( 'View Live Product', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . ' &rarr;</a>';
		}
		echo '</form>';
		echo '</div>';

		// Card B: Automatic Checkout Discounts.
		echo '<div class="stockreviva-card">';
		echo '<h2>' . esc_html__( 'Mode B — Automatic Checkout Discounts', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</h2>';
		echo '<p class="stockreviva-subtitle" style="margin-bottom:14px;">' . esc_html(
			sprintf(
				/* translators: 1: auto-discount SKU count, 2: tier1 %, 3: tier2 % */
				__( '%1$d SKU(s) are currently flagged for Auto-Discount. StockReviva applies %2$d%% off (dead stock / <=60d expiry) and %3$d%% off (<=30d expiry) automatically in Cart & Checkout without altering storefront Regular Prices.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
				(int) $auto_count,
				(int) $settings['discount_60_days'],
				(int) $settings['discount_30_days']
			)
		) . '</p>';

		$enabled = ! empty( $settings['auto_discount_enabled'] );
		echo '<p><strong>' . esc_html__( 'Current Status:', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</strong> ';
		echo $enabled
			? '<span class="stockreviva-badge stockreviva-badge-green">' . esc_html__( 'Active at Cart & Checkout', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span>'
			: '<span class="stockreviva-badge stockreviva-badge-amber">' . esc_html__( 'Paused', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</span>';
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'stockreviva_admin_action' );
		echo '<input type="hidden" name="action" value="stockreviva_action" />';
		echo '<input type="hidden" name="stockreviva_intent" value="toggle_auto_discounts" />';
		echo '<input type="hidden" name="stockreviva_tab" value="campaigns" />';
		echo '<input type="hidden" name="auto_discount_enabled" value="' . esc_attr( $enabled ? '0' : '1' ) . '" />';
		echo '<button type="submit" class="button ' . esc_attr( $enabled ? '' : 'stockreviva-btn-primary' ) . '">' . esc_html( $enabled ? __( 'Pause Auto-Discounts', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) : __( 'Enable Auto-Discounts', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) ) . '</button>';
		echo '</form>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Render Tab 3: Dead-Stock Thresholds, Expiry Ladder & Bulk CSV Importer.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function render_rules_tab( $settings ) {
		echo '<div class="stockreviva-grid-2">';

		// Rules Form.
		echo '<div class="stockreviva-card">';
		echo '<h2>' . esc_html__( 'Dead-Stock & Expiry Ladder Rules', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'stockreviva_admin_action' );
		echo '<input type="hidden" name="action" value="stockreviva_action" />';
		echo '<input type="hidden" name="stockreviva_intent" value="save_rules" />';
		echo '<input type="hidden" name="stockreviva_tab" value="rules" />';

		echo '<div class="stockreviva-form-grid">';
		echo '<div class="stockreviva-field"><label for="stockreviva_dead_stock_days">' . esc_html__( 'No sales in last (days)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><input id="stockreviva_dead_stock_days" type="number" min="1" max="730" name="dead_stock_days" value="' . esc_attr( (string) $settings['dead_stock_days'] ) . '" /></div>';
		echo '<div class="stockreviva-field"><label for="stockreviva_min_stock_threshold">' . esc_html__( 'Minimum stock (units)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><input id="stockreviva_min_stock_threshold" type="number" min="0" max="100000" name="min_stock_threshold" value="' . esc_attr( (string) $settings['min_stock_threshold'] ) . '" /></div>';
		echo '<div class="stockreviva-field"><label for="stockreviva_expiring_soon_days">' . esc_html__( 'Flag Expiring Soon at (days left)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><input id="stockreviva_expiring_soon_days" type="number" min="1" max="365" name="expiring_soon_days" value="' . esc_attr( (string) $settings['expiring_soon_days'] ) . '" /></div>';
		echo '<div class="stockreviva-field"><label for="stockreviva_mystery_box_days">' . esc_html__( 'Suggest Mystery Box at (days left)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><input id="stockreviva_mystery_box_days" type="number" min="1" max="365" name="mystery_box_days" value="' . esc_attr( (string) $settings['mystery_box_days'] ) . '" /></div>';
		echo '<div class="stockreviva-field"><label for="stockreviva_discount_60_days">' . esc_html__( 'Tier-1 Discount (<= 60d / Dead Stock %)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><input id="stockreviva_discount_60_days" type="number" min="1" max="90" name="discount_60_days" value="' . esc_attr( (string) $settings['discount_60_days'] ) . '" /></div>';
		echo '<div class="stockreviva-field"><label for="stockreviva_discount_30_days">' . esc_html__( 'Tier-2 Discount (<= 30d left %)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><input id="stockreviva_discount_30_days" type="number" min="1" max="90" name="discount_30_days" value="' . esc_attr( (string) $settings['discount_30_days'] ) . '" /></div>';
		echo '</div>';

		echo '<button type="submit" class="button stockreviva-btn-primary">' . esc_html__( 'Save Rules & Re-Evaluate', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</button>';
		echo '</form>';
		echo '</div>';

		// Bulk CSV Importer.
		echo '<div class="stockreviva-card">';
		echo '<h2>' . esc_html__( 'Bulk Import Expiry Dates (CSV)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</h2>';
		echo '<p class="stockreviva-subtitle" style="margin-bottom:12px;">' . esc_html__( 'Paste one row per line in format: sku,YYYY-MM-DD.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'stockreviva_admin_action' );
		echo '<input type="hidden" name="action" value="stockreviva_action" />';
		echo '<input type="hidden" name="stockreviva_intent" value="import_csv" />';
		echo '<input type="hidden" name="stockreviva_tab" value="rules" />';
		echo '<div class="stockreviva-field" style="margin-bottom:12px;"><label class="screen-reader-text" for="stockreviva_expiry_csv">' . esc_html__( 'Expiry CSV data', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</label><textarea id="stockreviva_expiry_csv" name="expiry_csv" rows="7" placeholder="sku,expiry_date&#10;SKU-101,2027-12-31&#10;SKU-204,2028-01-15"></textarea></div>';
		echo '<button type="submit" class="button stockreviva-btn-primary">' . esc_html__( 'Import Expiry CSV', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</button>';
		echo '</form>';
		echo '</div>';

		echo '</div>';
	}
}
