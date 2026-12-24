<?php
/**
 * ZestCart table names. ZestCart 0.1.16 renamed its tables from {prefix}zc_… to
 * {prefix}zestcart_… and added Schema::table(); this works with either version.
 *
 * @package ZestCart
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'zestcart_table' ) ) {
	/**
	 * A ZestCart core table's full name, such as wp_zestcart_orders.
	 *
	 * @param string $name Table name without the prefixes, such as "orders".
	 */
	function zestcart_table( string $name ): string {
		global $wpdb;
		if ( class_exists( '\\ZestCart\\Database\\Schema' ) && method_exists( '\\ZestCart\\Database\\Schema', 'table' ) ) {
			return \ZestCart\Database\Schema::table( $name );
		}
		return $wpdb->prefix . 'zc_' . $name;
	}
}
