<?php
/**
 * Plugin Name:       ZestCart Tabby
 * Description:       Let shoppers split their purchase into instalments with Tabby, or pay in full. Tabby’s own page handles approval.
 * Version:           1.0.1
 * Requires PHP:      8.1
 * Requires Plugins:  zestcart
 * Author:            ZestCart
 * Author URI:        https://zestcart.io
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tabby-gateway
 * Domain Path:       /languages
 *
 * Code is in src/: ZestCart loads it (see zestcart.json) only when the store can run it.
 *
 * @package ZestCart\Tabby
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/zestcart-table.php';
