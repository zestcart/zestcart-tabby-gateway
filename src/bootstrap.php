<?php
/**
 * Registers the gateway. ZestCart draws its settings (Settings → Payments), routes its
 * webhook (/wp-json/zestcart/v1/webhooks/tabby) and calls it at checkout.
 *
 * @package ZestCart\Tabby
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tabby-gateway.php';
require_once __DIR__ . '/class-tabby-promo.php';

ZestCart_Tabby_Promo::register();

add_filter(
	'zestcart_payment_gateways',
	static function ( array $gateways ): array {
		$gateways[] = new ZestCart_Tabby_Gateway();
		return $gateways;
	}
);

// Translations: PHP strings, and the admin screen's JavaScript (languages/).
load_textdomain( 'tabby-gateway', dirname( __DIR__ ) . '/languages/tabby-gateway-' . determine_locale() . '.mo' );
