<?php
/**
 * Tabby's on-site messages ("promo snippets"): Tabby's own "4 interest-free
 * payments" lines, drawn by Tabby's scripts from the price.
 *
 * - Product page: TabbyPromo under the price, above Add to cart.
 * - Cart: TabbyPromo in the cart summary.
 * - Checkout: TabbyCard under the Tabby option, shown while Tabby is chosen.
 *
 * The markup is a placeholder with an Interactivity API watcher
 * (assets/promo.js). The watcher reads the price the storefront already
 * keeps (the product's selected variant, the cart total), so a variant
 * switch, a quantity change or a coupon redraws Tabby's line with the new
 * amount. Only browser-safe values reach the page: the public key and the
 * merchant code, never the secret key.
 *
 * @package ZestCart\Tabby
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the placeholders and loads the watcher.
 */
final class ZestCart_Tabby_Promo {

	/**
	 * Hooks into the storefront.
	 */
	public static function register(): void {
		add_action( 'zestcart_product_form_fields', array( self::class, 'product' ), 30 );
		add_filter( 'zestcart_cart_summary_fields', array( self::class, 'summary' ), 30, 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_module' ) );
	}

	/**
	 * Registers the watcher module (enqueued only where a placeholder is printed).
	 */
	public static function register_module(): void {
		if ( ! function_exists( 'wp_register_script_module' ) ) {
			return;
		}
		$file = dirname( __DIR__ ) . '/assets/promo.js';
		wp_register_script_module(
			'@zestcart/tabby-promo',
			plugins_url( 'assets/promo.js', __DIR__ . '/../tabby-gateway.php' ),
			array( '@wordpress/interactivity' ),
			(string) ( file_exists( $file ) ? filemtime( $file ) : '1' )
		);
	}

	/**
	 * The settings the messages need, when they are on and the shopper's
	 * currency is one Tabby takes.
	 *
	 * @return array<string, string>|null
	 */
	private static function config(): ?array {
		if ( ! function_exists( 'zestcart' ) ) {
			return null;
		}
		$gateway = zestcart()->gateways->get( 'tabby' );
		if ( ! $gateway instanceof ZestCart_Tabby_Gateway ) {
			return null;
		}
		$config = $gateway->promo_config();
		if ( null === $config ) {
			return null;
		}
		$currency = class_exists( '\\ZestCart\\Support\\Currencies' ) ? \ZestCart\Support\Currencies::current() : '';
		if ( ! in_array( $currency, $gateway->currencies(), true ) ) {
			return null;
		}
		$config['currency'] = $currency;
		return $config;
	}

	/**
	 * Product page: under the price, above Add to cart.
	 *
	 * @param array<string, mixed> $product Product.
	 */
	public static function product( array $product ): void {
		$config = self::config();
		if ( null === $config || 'external' === ( $product['type'] ?? '' ) || ! empty( $product['subscription']['enabled'] ) ) {
			return;
		}
		echo self::placeholder( $config, 'product' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr().
	}

	/**
	 * Cart and checkout summaries.
	 *
	 * @param string $html    HTML from other add-ons.
	 * @param string $context cart or checkout.
	 */
	public static function summary( $html, $context ): string {
		$config = self::config();
		if ( null === $config ) {
			return (string) $html;
		}
		return (string) $html . self::placeholder( $config, 'checkout' === $context ? 'checkout' : 'cart' );
	}

	/**
	 * One placeholder. The watcher draws Tabby's line inside it.
	 *
	 * @param array<string, string> $config Settings.
	 * @param string                $where  product, cart or checkout.
	 */
	private static function placeholder( array $config, string $where ): string {
		if ( function_exists( 'wp_enqueue_script_module' ) ) {
			wp_enqueue_script_module( '@zestcart/tabby-promo' );
		}
		$config['where'] = $where;
		return sprintf(
			'<div class="zc-tabby-promo zc-tabby-promo--%1$s" data-wp-interactive="zestcart-tabby" data-tabby="%2$s" data-wp-watch="callbacks.draw"></div>',
			esc_attr( $where ),
			esc_attr( (string) wp_json_encode( $config ) )
		);
	}
}
