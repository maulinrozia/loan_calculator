=== Rozia Multi-Bank Debt & Payment Tracker ===
Contributors: maulinrozia
Tags: debt tracker, loan calculator, avalanche, personal finance, sql
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted multi-bank debt payoff tracker with Avalanche allocator, hidden bank trap detector, and versioned snapshots stored locally in your WordPress SQL database.

== Description ==

Rozia Multi-Bank Debt & Payment Tracker lets you track credit cards and lines of credit directly inside WordPress using your own site's SQL database. **No Cloudflare account, external API, external CDN script, or third-party cloud storage is required — nothing leaves your WordPress server.**

* **100% Local WordPress SQL Storage:** Uses `$wpdb` (`wp_mbdt_state` and `wp_mbdt_versions`) scoped per logged-in WordPress user.
* **Zero External Requests:** All CSS and JavaScript are bundled locally inside the plugin.
* **Versioned Snapshots:** Automatically saves up to 50 restorable history snapshots on imports, manual saves, resets, and security updates.
* **Smart Avalanche Allocator:** Prioritizes highest-APR debt to minimize interest paid.
* **Hidden Bank Trap Detector:** Highlights residual trailing interest, promotional rate cliffs, and minimum-payment traps.
* **Multi-Currency:** Supports CAD, USD, INR, GBP, and EUR.
* **Admin Dashboard & Shortcode:** Access from **Debt Tracker** in WordPress Admin or embed on any private page using `[debt_tracker]`.

== Installation ==

1. Download `multi-bank-debt-tracker-wp.zip` from the GitHub Releases page (or zip the `multi-bank-debt-tracker` folder).
2. In WordPress Admin, go to **Plugins > Add New > Upload Plugin** and activate **Rozia Multi-Bank Debt & Payment Tracker**.
3. Open **Debt Tracker** in the left WordPress Admin menu (or add `[debt_tracker]` to a private page).
4. Sign in with default credentials (`admin` / `changeme`) and update them immediately in **Security**.

== Changelog ==

= 1.0.0 =
* Initial open-source release with WordPress REST API (`mbdt/v1`), per-user `$wpdb` SQL persistence, local bundled CSS, version snapshots, and `[debt_tracker]` shortcode.
