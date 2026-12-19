=== StockReviva — Dead Stock & Mystery Box for WooCommerce ===
Contributors: sunnythakur
Tags: inventory, dead stock, mystery box, discounts, expiry date
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Detect slow-moving and expiring WooCommerce stock, bundle items into automated Mystery Boxes, and apply automatic cart discounts.

== Description ==

**Turn unsold and expiring WooCommerce inventory back into cash flow without changing your storefront catalog prices.**

Many e-commerce stores hold working capital in slow-moving SKUs that have not sold in 60+ days or in perishable lots approaching expiration. **StockReviva** is a self-contained inventory recovery tool for WooCommerce that combines a catalog velocity scanner, expiry date tracking, an automated Mystery Box bundler, and tiered cart checkout discounts in one lightweight plugin.

All processing runs locally inside your WordPress database with zero external API calls and zero tracking.

*Trademark Notice: StockReviva is an independent third-party plugin built for WooCommerce and is not affiliated with, endorsed by, or sponsored by WooCommerce or Automattic.*

### Key Features

* **Cash-Locked Inventory Scanner:** Scan published simple and variable WooCommerce products against your recent order history to calculate the retail value tied up in stagnant or expiring stock, sorted by highest value first.
* **Automated Mystery Box Engine:** Pool selected slow-moving or near-expiry SKUs into a published WooCommerce Mystery Box product. Available box stock automatically recalculates as `floor(pooled units / items per box)`.
* **Warehouse Packing Notes:** When a customer purchases a Mystery Box (Processing or Completed order), StockReviva selects distinct in-stock SKUs from your clearance pool, deducts their individual WooCommerce stock counts, and writes a clear bulleted packing list into a private WooCommerce Order Note.
* **Cancel & Refund Auto-Restock:** If a Mystery Box order is cancelled or refunded, StockReviva automatically restores each assigned SKU's stock quantity once and refreshes box availability.
* **Automatic Cart & Checkout Discounts:** Apply tiered percentage discounts (for example, 20% off dead stock or <= 60-day expiry, and 40% off <= 30-day expiry) automatically as a negative cart fee at Cart & Checkout while leaving your product Regular Prices untouched on shop pages.
* **Expiry Date Tracker & Bulk CSV Importer:** Set product or variation expiry dates inline from the scanner table or bulk-import `sku,YYYY-MM-DD` rows via CSV.
* **HPOS Compatible:** Uses WooCommerce CRUD order and product APIs and declares compatibility with High-Performance Order Storage (Custom Order Tables).

== Installation ==

1. Ensure **WooCommerce** (7.0 or newer) is installed and activated, and that products you want to track have **Manage stock?** enabled with unit quantities set.
2. Upload the `stockreviva-dead-stock-mystery-box-for-woocommerce` folder to `/wp-content/plugins/` or install the ZIP via **Plugins → Add New → Upload Plugin**.
3. Activate the plugin through the **Plugins** screen in WordPress.
4. Go to **WooCommerce → StockReviva Dead Stock** (or click **Open Dashboard** on the Plugins screen).

### Configuration & Usage

1. **Configure Rules (Optional):** Open the **Dead-Stock & Expiry Rules** tab to adjust your unsold day window (default: 60 days), minimum stock threshold (default: 5 units), expiring-soon window (default: 60 days), and Tier-1 / Tier-2 discount percentages (default: 20% / 40%). You can also bulk-import SKU expiry dates here using `sku,YYYY-MM-DD` CSV lines.
2. **Scan Store Inventory:** Click **Scan Store Inventory** in the top header to analyze your WooCommerce catalog and recent orders. Switch between **All Flagged**, **Dead Stock**, **Expiring Soon**, **In Clearance**, and **All Scanned** to view products or edit expiry dates inline.
3. **Choose a Clearance Action:** On any product row, click **+ Mystery Box** to add the item to the Mystery Box pool or **% Discount** to enable automatic cart markdowns.
4. **Publish Mystery Box & Discounts:** Open the **Mystery Box & Discounts** tab to set your Mystery Box title, selling price, and items per box, then click **Create / Publish Mystery Box Product**. You can also toggle Automatic Checkout Discounts on or off from this tab.

== Frequently Asked Questions ==

= Does StockReviva modify my product Regular Prices on shop or product pages? =
No. StockReviva applies automatic clearance discounts as a negative cart fee during Cart & Checkout calculations, keeping your Regular Prices intact on catalog and product pages.

= Why are some products not appearing under Dead Stock after scanning? =
By default, StockReviva flags products that have **Manage stock?** enabled in WooCommerce, meet your **Minimum stock** threshold (default 5 units), and have had no qualifying orders within your **No sales in last (days)** window (default 60 days). Use the **All Scanned** filter pill on the dashboard to view all tracked products and assign expiry dates inline.

= How does my fulfillment team know which items to pack in a Mystery Box? =
When a Mystery Box order reaches Processing or Completed status, StockReviva picks distinct in-stock items from your Mystery Box pool, deducts their stock counts, and appends a private Order Note listing each exact product title and SKU to pack.

= What happens if a Mystery Box order is cancelled or refunded? =
StockReviva listens to `woocommerce_order_status_cancelled` and `woocommerce_order_status_refunded` and automatically restores each assigned item back into WooCommerce inventory once, then refreshes the Mystery Box stock count.

= Is StockReviva compatible with WooCommerce HPOS (High-Performance Order Storage)? =
Yes. StockReviva uses WooCommerce's CRUD order APIs and declares compatibility with `custom_order_tables`.

== Changelog ==

= 1.0.0 =
* Initial release: Cash-Locked Dead-Stock Scanner, Mystery Box Engine with automated order packing notes and cancel/refund auto-restock, tiered Cart & Checkout Auto-Discounts, Expiry Ladder and Bulk CSV Importer, and HPOS compatibility.
