<?php
/**
 * The Tabby gateway.
 *
 * @package ZestCart\Tabby
 */

declare( strict_types = 1 );

use ZestCart\Payments\Gateway;
use ZestCart\Support\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Tabby — buy now, pay later in Saudi Arabia and the United Arab Emirates.
 *
 * The shopper is sent to Tabby's own hosted page, is approved or refused there,
 * and comes back to a return URL. No card data ever reaches the store.
 *
 * Four things about Tabby shape this code, and each of them fails quietly
 * rather than loudly if it is got wrong:
 *
 * 1. **The region picks the host; the key picks the environment.** There is no
 *    separate sandbox host. `https://api.tabby.ai` serves the UAE and
 *    `https://api.tabby.sa` serves Saudi Arabia, and the same account key is
 *    test or live on either one. Calling the wrong host for the key answers 403
 *    or 404, so the region is a setting rather than something derived.
 * 2. **Amounts are decimal strings in major units** — 1.00 SAR is `"1.00"`,
 *    not `100`. That is the exact opposite of the Moyasar gateway next to this
 *    one, which sends the minor units ZestCart already stores. See amount().
 * 3. **There is no webhook signature.** Tabby has no HMAC for this, so the body
 *    of a webhook proves nothing on its own. Tabby is therefore asked, when the
 *    webhook is registered, to echo a static header of this store's choosing,
 *    and handle_webhook() re-fetches the payment and checks it is the one filed
 *    against the order before anything is marked paid. The worst a forged
 *    webhook can do is cause a read.
 * 4. **A checkout session lives for 20 minutes.** After that the payment turns
 *    EXPIRED about ten minutes later and cannot be revived; the shopper has to
 *    start again. That is why an expired payment becomes a note, not a failure
 *    the shopper reads as "something went wrong with your money".
 *
 * Capture: an authorised payment is a reservation, not money. Tabby captures
 * whatever is left by itself **21 days** after authorisation, so the default
 * here is to capture the full amount as soon as the payment is authorised.
 * Waiting means the money arrives on Tabby's timetable instead of the store's,
 * and a partial capture leaves Tabby to collect the rest later.
 *
 * Subscriptions: Tabby is one-off BNPL and documents no tokenisation API, so
 * can_save_payment_method() and charge_renewal() are deliberately left at the
 * base class defaults — no saved payment method, and a renewal that fails with
 * ZestCart's payment-link fallback.
 */
final class ZestCart_Tabby_Gateway extends Gateway {

	/**
	 * Regional API hosts.
	 *
	 * Not environment hosts: a test key and a live key both call the host for
	 * the merchant's region.
	 */
	private const HOSTS = array(
		'uae' => 'https://api.tabby.ai',
		'ksa' => 'https://api.tabby.sa',
	);

	/**
	 * Creates a checkout session and a payment in one call.
	 */
	private const CHECKOUT_PATH = '/api/v2/checkout';

	/**
	 * Root for everything that acts on an existing payment.
	 */
	private const PAYMENTS_PATH = '/api/v2/payments/';

	/**
	 * Captures an authorised payment.
	 */
	private const CAPTURES_PATH = '/captures';

	/**
	 * Refunds a captured payment.
	 */
	private const REFUNDS_PATH = '/refunds';

	/**
	 * Order meta holding the Tabby payment id.
	 *
	 * Kept on the order rather than derived, because the payment id is what the
	 * return, the webhook and every refund needs, while the order's own
	 * `payment_reference` is written by payment_complete() and may lag behind.
	 */
	private const PAYMENT_META = '_tabby_payment_id';

	/**
	 * Order meta holding the checkout session id.
	 *
	 * Only for support: Tabby's dashboard and their support team work in
	 * sessions, and the shopper's session is not the payment.
	 */
	private const SESSION_META = '_tabby_session_id';

	/**
	 * Order meta set once an order has been settled by Tabby.
	 *
	 * The return page and the webhook both call settle(); this keeps the work
	 * (and a capture) to one pass.
	 */
	private const SETTLED_META = '_tabby_settled';

	/**
	 * Stored on every order paid this way. Keep it stable forever.
	 */
	public function id(): string {
		return 'tabby';
	}

	/**
	 * Name shown at checkout until the store owner renames it.
	 */
	protected function default_title(): string {
		// Tabby's approved name for the option (Arabic: ادفع لاحقًا مع تابي).
		return __( 'Pay later with Tabby', 'tabby-gateway' );
	}

	/**
	 * Line under the option at checkout.
	 */
	public function description(): string {
		return __( 'Split your purchase into instalments with Tabby, or pay in full — on Tabby’s secure page.', 'tabby-gateway' );
	}

	/**
	 * Settings ZestCart renders in Settings → Payments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'secret_key'     => array(
				'type'     => 'password',
				'label'    => __( 'Secret key', 'tabby-gateway' ),
				'required' => true,
				'help'     => __( 'From your Tabby merchant dashboard. Test keys start with sk_test_ and live keys start with sk_. Public keys start with pk_ and are not accepted here. This key authenticates every server call — never share it or put it in theme code.', 'tabby-gateway' ),
			),
			'merchant_code'  => array(
				'type'     => 'text',
				'label'    => __( 'Merchant code', 'tabby-gateway' ),
				'required' => true,
				'help'     => __( 'Shown beside the keys in your Tabby dashboard. Tabby rejects a checkout without it, and it is also the X-Merchant-Code value used when the webhook is registered.', 'tabby-gateway' ),
			),
			'region'         => array(
				'type'    => 'select',
				'label'   => __( 'Region', 'tabby-gateway' ),
				'default' => 'ksa',
				'options' => array(
					'uae' => __( 'United Arab Emirates (api.tabby.ai)', 'tabby-gateway' ),
					'ksa' => __( 'Saudi Arabia (api.tabby.sa)', 'tabby-gateway' ),
				),
				'help'    => __( 'Where your Tabby merchant account lives, not where the store is hosted. A key from one region is refused by the other region’s host.', 'tabby-gateway' ),
			),
			'public_key'     => array(
				'type'  => 'text',
				'label' => __( 'Public key', 'tabby-gateway' ),
				'help'  => __( 'Starts with pk_test_ or pk_, next to the secret key in your Tabby dashboard. Needed for the Tabby messages on product, cart and checkout pages; it is safe to show in the browser.', 'tabby-gateway' ),
			),
			'promo'          => array(
				'type'    => 'select',
				'label'   => __( 'Tabby messages on the store', 'tabby-gateway' ),
				'default' => 'on',
				'options' => array(
					'on'  => __( 'Show them on product, cart and checkout pages', 'tabby-gateway' ),
					'off' => __( 'Don’t show them', 'tabby-gateway' ),
				),
				'help'    => __( 'Tabby’s own "4 interest-free payments" messages, drawn by Tabby’s script: under the price on a product page, under the cart total, and under Tabby at checkout. Tabby recommends them, and they need the public key.', 'tabby-gateway' ),
			),
			'webhook_secret' => array(
				'type'  => 'password',
				'label' => __( 'Webhook secret', 'tabby-gateway' ),
				'help'  => __( 'Recommended. Tabby does not sign its webhooks, so this add-on asks Tabby to echo a secret of your choosing in the X-Auth-Key header. Use a long random string, give Tabby the same value when you register the webhook, and paste it here. Without it, this endpoint accepts any caller that names a real payment.', 'tabby-gateway' ),
			),
			'capture_mode'   => array(
				'type'    => 'select',
				'label'   => __( 'When to take the money', 'tabby-gateway' ),
				'default' => 'capture',
				'options' => array(
					'capture'   => __( 'Capture as soon as Tabby approves', 'tabby-gateway' ),
					'authorize' => __( 'Only authorise — capture later from the Tabby dashboard', 'tabby-gateway' ),
				),
				'help'    => __( 'An authorised payment is a reservation, not money. Tabby captures whatever is left by itself 21 days after authorisation, so waiting means the store is paid on Tabby’s schedule.', 'tabby-gateway' ),
			),
			'lang'           => array(
				'type'    => 'select',
				'label'   => __( 'Tabby page language', 'tabby-gateway' ),
				'default' => '',
				'options' => array(
					''   => __( 'Let the store language decide', 'tabby-gateway' ),
					'ar' => __( 'Arabic', 'tabby-gateway' ),
					'en' => __( 'English', 'tabby-gateway' ),
				),
			),
		);
	}

	/**
	 * What this gateway can do beyond taking payment.
	 *
	 * No 'subscriptions': Tabby is one-off BNPL with no documented way to charge
	 * a saved method again.
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return array( 'refunds', 'webhooks' );
	}

	/**
	 * Tabby settles in the Gulf currencies only.
	 *
	 * A store selling in anything else is not offered Tabby at checkout, which
	 * is the honest outcome: Tabby cannot charge in USD or EUR and a payment
	 * that succeeds but never settles is worse than a hidden option.
	 *
	 * @return array<int, string>
	 */
	public function currencies(): array {
		return array( 'SAR', 'AED' );
	}

	/**
	 * Whether the saved key is a test key, shown as a badge in the admin.
	 *
	 * Tabby marks test keys with `sk_test_`; a live key is `sk_` plus the rest,
	 * with no `live_` in the middle.
	 */
	public function test_mode(): bool {
		return str_starts_with( (string) $this->option( 'secret_key' ), 'sk_test_' );
	}

	/**
	 * Checks the saved settings look usable before they are stored.
	 *
	 * Catching a pasted public key here is worth the trouble: `pk_` keys are
	 * meant for the browser, so every server call would fail with a 401 at
	 * checkout and the store owner would have nothing to go on.
	 *
	 * @param array<string, mixed> $values Settings about to be saved.
	 * @return array<string, string> Errors keyed by field.
	 */
	public function validate_settings( array $values ): array {
		$errors = array();
		$key    = trim( (string) ( $values['secret_key'] ?? '' ) );

		if ( '' !== $key && ! str_starts_with( $key, 'sk_' ) ) {
			$errors['secret_key'] = str_starts_with( $key, 'pk_' )
				? __( 'That is a public key. Server calls need the secret key, which starts with sk_test_ in test mode and sk_ in live mode.', 'tabby-gateway' )
				: __( 'A Tabby secret key starts with sk_test_ in test mode, or sk_ in live mode.', 'tabby-gateway' );
		}

		$merchant = trim( (string) ( $values['merchant_code'] ?? '' ) );

		if ( '' === $merchant ) {
			$errors['merchant_code'] = __( 'Enter the merchant code from your Tabby dashboard — Tabby rejects a checkout without it.', 'tabby-gateway' );
		} elseif ( 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $merchant ) ) {
			$errors['merchant_code'] = __( 'A merchant code is letters, digits, dots, dashes and underscores only — check for a stray space or quote.', 'tabby-gateway' );
		}

		// Only the fields that were actually submitted are judged: ZestCart may
		// save a partial form, and either region is valid.
		if ( array_key_exists( 'region', $values ) && ! array_key_exists( (string) $values['region'], self::HOSTS ) ) {
			$errors['region'] = __( 'Choose the region your Tabby merchant account is in.', 'tabby-gateway' );
		}

		$public = trim( (string) ( $values['public_key'] ?? '' ) );

		if ( '' !== $public && ! str_starts_with( $public, 'pk_' ) ) {
			$errors['public_key'] = str_starts_with( $public, 'sk_' )
				? __( 'That is the secret key. Never put it here: this key is shown in the browser. Use the public key, which starts with pk_test_ or pk_.', 'tabby-gateway' )
				: __( 'A Tabby public key starts with pk_test_ in test mode, or pk_ in live mode.', 'tabby-gateway' );
		}

		if ( array_key_exists( 'promo', $values ) && ! in_array( (string) $values['promo'], array( 'on', 'off' ), true ) ) {
			$errors['promo'] = __( 'Choose whether to show the Tabby messages.', 'tabby-gateway' );
		}

		$secret = (string) ( $values['webhook_secret'] ?? '' );

		if ( '' !== $secret && strlen( $secret ) < 16 ) {
			$errors['webhook_secret'] = __( 'Use a longer value — this shared secret is the only proof that a webhook came from Tabby. Thirty-two random characters is a good length.', 'tabby-gateway' );
		}

		if ( array_key_exists( 'capture_mode', $values ) && ! in_array( (string) $values['capture_mode'], array( 'capture', 'authorize' ), true ) ) {
			$errors['capture_mode'] = __( 'Choose whether Tabby should capture the payment or only authorise it.', 'tabby-gateway' );
		}

		if ( array_key_exists( 'lang', $values ) && ! in_array( (string) $values['lang'], array( '', 'ar', 'en' ), true ) ) {
			$errors['lang'] = __( 'Choose a language for the Tabby pages.', 'tabby-gateway' );
		}

		return $errors;
	}

	/**
	 * Takes payment: creates a Tabby checkout session and sends the shopper to
	 * Tabby's hosted page.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		$order_id = (int) $order['id'];
		$total    = (int) $order['total'];
		$currency = strtoupper( (string) $order['currency'] );

		// The checkout already hides this gateway for other currencies; this is
		// the backstop for a payment started another way (an admin re-sending a
		// payment link, for example).
		if ( ! in_array( $currency, (array) $this->currencies(), true ) ) {
			return $this->failure(
				/* translators: %s: ISO currency code the order is in. */
				sprintf( __( 'orders in %s cannot be paid with Tabby.', 'tabby-gateway' ), $currency )
			);
		}

		if ( $total < 1 ) {
			return $this->failure( __( 'the order total is zero.', 'tabby-gateway' ) );
		}

		/*
		 * Tabby needs a reachable buyer: the approval is a credit decision and
		 * the plan is confirmed by SMS. Failing here turns a raw 422 from Tabby
		 * into a sentence the shopper can act on.
		 */
		$buyer = $this->buyer( $order );

		if ( '' === $buyer['name'] || '' === $buyer['email'] || '' === $buyer['phone'] ) {
			return array(
				'status'  => 'failed',
				'note'    => __( 'Tabby needs a name, email address and phone number for the shopper; one of them is missing from the order’s billing details.', 'tabby-gateway' ),
				'message' => __( 'Tabby needs your name, email address and phone number. Please add them to your billing details and try again.', 'tabby-gateway' ),
			);
		}

		$reference = $this->reference_for( $order );

		$body = array(
			'lang'          => $this->lang(),
			'merchant_code' => trim( (string) $this->option( 'merchant_code' ) ),
			'merchant_urls' => array(
				'success' => $this->return_url( $order ),
				'cancel'  => $this->cancel_url( $order ),
				// Tabby has three landing URLs; ZestCart has one return page that
				// asks Tabby what actually happened, so "failure" lands there too
				// and the shopper gets the same, truthful answer.
				'failure' => $this->return_url( $order ),
			),
			'payment'       => array(
				'amount'           => $this->amount( $total, $currency ),
				'currency'         => $currency,
				'buyer'            => $buyer,
				// Mandatory even for a shopper the store has never seen.
				'buyer_history'    => $this->buyer_history( $order ),
				// Past orders help Tabby approve a returning shopper; it is
				// optional, so a first-time shopper simply sends none.
				'order_history'    => $this->order_history( $order, $buyer ),
				'order'            => array(
					'reference_id'    => $reference,
					'items'           => $this->items( $order, $currency ),

					/*
					 * Deliberately zero, and this is the whole reason the fields
					 * exist rather than being omitted.
					 *
					 * Tabby documents the total as
					 *     amount = Σ(items) + tax + shipping − discount
					 * and `items()` already reconciles shipping, tax and any
					 * order-level coupon into its rows so that Σ(items) equals the
					 * amount charged. Sending the real tax and shipping here as
					 * well would count them twice and Tabby would reject a total
					 * that does not match the one it computes — a checkout that
					 * fails at the last step, for an arithmetic reason.
					 *
					 * Zeroes keep the formula true: Σ(items) + 0 + 0 − 0 = amount.
					 * The shopper still sees the breakdown, because it is itemised
					 * in the rows above rather than hidden here.
					 */
					'tax_amount'      => '0.00',
					'shipping_amount' => '0.00',
					'discount_amount' => '0.00',
					'updated_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
				),
				'shipping_address' => $this->shipping_address( $order ),
			),
		);

		$response = $this->api( 'POST', self::CHECKOUT_PATH, $body );

		if ( is_wp_error( $response ) ) {
			return $this->failure( $response->get_error_message() );
		}

		if ( ! Http::ok( $response ) ) {
			return $this->failure( $this->error_text( $response ) );
		}

		$data = $this->data( $response );

		/*
		 * Tabby answers a `rejected` session in the same 200 as a good one —
		 * the shopper failed their eligibility check. There is no page to send
		 * them to, and this is a normal outcome rather than a broken store, so
		 * it gets its own message.
		 */
		if ( 'REJECTED' === strtoupper( (string) ( $data['status'] ?? '' ) ) ) {
			$reason = $this->rejection_reason( $data );

			zestcart()->orders->add_note(
				$order_id,
				sprintf(
					/* translators: %s: Tabby's machine-readable rejection reason. */
					__( 'Tabby rejected the checkout session (%s).', 'tabby-gateway' ),
					'' !== $reason ? $reason : 'not_approved'
				),
				false
			);

			return array(
				'status'  => 'failed',
				'note'    => sprintf(
					/* translators: %s: Tabby's rejection reason. */
					__( 'Tabby rejected the checkout session (%s).', 'tabby-gateway' ),
					'' !== $reason ? $reason : 'not_approved'
				),
				'message' => $this->rejection_message( $reason ),
			);
		}

		$url = $this->web_url( $data );

		/*
		 * A session can be `created` and still offer nothing to click: the
		 * eligibility check failed even though the request succeeded. Tabby
		 * explains why in `configuration.products.installments.rejection_reason`
		 * — and the three reasons are things the shopper can actually act on, so
		 * a generic "not available" wastes the one moment they are listening.
		 */
		if ( '' === $url && 'CREATED' === strtoupper( (string) ( $data['status'] ?? '' ) ) ) {
			$reason = $this->rejection_reason( $data );

			zestcart()->orders->add_note(
				$order_id,
				sprintf(
					/* translators: %s: Tabby's rejection reason. */
					__( 'Tabby offered no payment page (%s).', 'tabby-gateway' ),
					'' !== $reason ? $reason : 'no_products'
				),
				false
			);

			return array(
				'status'  => 'failed',
				'message' => $this->rejection_message( $reason ),
			);
		}
		$payment_id = (string) ( $data['payment']['id'] ?? '' );
		$session_id = (string) ( $data['id'] ?? '' );

		if ( '' === $url || '' === $payment_id ) {
			return $this->failure( __( 'Tabby returned no payment page.', 'tabby-gateway' ) );
		}

		// The payment id is what the return, the webhook and a refund all look
		// up; the session id is kept only so Tabby's support can find the case.
		zestcart()->orders->update_meta( $order_id, self::PAYMENT_META, $payment_id );

		if ( '' !== $session_id ) {
			zestcart()->orders->update_meta( $order_id, self::SESSION_META, $session_id );
		}

		return array(
			'status'    => 'pending',
			'redirect'  => $url,
			'reference' => $payment_id,
			/* translators: 1: Tabby payment id, 2: order number. */
			'note'      => sprintf( __( 'Tabby payment %1$s created for order %2$s.', 'tabby-gateway' ), $payment_id, (string) $order['number'] ),
		);
	}

	/**
	 * The shopper has come back from Tabby's page.
	 *
	 * The query string is not evidence — it only says which order to look at,
	 * and it arrives from the browser. Tabby is asked what the payment's real
	 * status is, and that answer decides.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query Sanitised query arguments.
	 */
	public function handle_return( array $order, array $query ): void {
		unset( $query );

		$this->settle_from_order( $order );

		// A shopper Tabby turned down is sent back to pay another way, not left
		// on a "confirming your payment" page for an order that will never be paid.
		$current = zestcart()->orders->find( (int) $order['id'] );

		if ( $current && 'failed' === $current['status'] && class_exists( '\\ZestCart\\Frontend\\PaymentReturn' ) ) {
			$url = \ZestCart\Frontend\PaymentReturn::pay_url( $current );

			if ( class_exists( '\\ZestCart\\Support\\QueryArg' ) ) {
				$url = add_query_arg( \ZestCart\Support\QueryArg::name( 'failed' ), '1', $url );
			}

			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * POST /wp-json/zestcart/v1/webhooks/tabby
	 *
	 * Tabby has no signature, so the shared header is checked first and the
	 * body is then treated as a hint: the payment is re-fetched from Tabby and
	 * checked against the order before anything is marked paid. A request that
	 * fails the header check, or that names a payment this order never had,
	 * cannot change an order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$secret = (string) $this->option( 'webhook_secret' );

		if ( '' !== $secret ) {
			// Providers cannot send a nonce; this shared header is the
			// authentication, and hash_equals() keeps the comparison constant-time.
			$sent = (string) $request->get_header( 'x_auth_key' );

			if ( ! hash_equals( $secret, $sent ) ) {
				return new WP_Error( 'tabby_bad_secret', 'Invalid webhook authentication.', array( 'status' => 401 ) );
			}
		}

		$event = json_decode( (string) $request->get_body(), true );

		if ( ! is_array( $event ) ) {
			return new WP_Error( 'tabby_bad_body', 'Expected a JSON payment.', array( 'status' => 400 ) );
		}

		// Tabby sends the payment at the top level; a wrapped payload is read
		// too so a change in shape is not a silent no-op.
		$payment_id = (string) ( $event['id'] ?? $event['payment']['id'] ?? '' );

		if ( '' === $payment_id ) {
			// Acknowledge what cannot be placed, so Tabby stops retrying it.
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		$order_id = $this->order_id_by_payment( $payment_id );

		if ( 0 === $order_id ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		$order = zestcart()->orders->find( $order_id );

		if ( ! $order || $this->id() !== $order['payment_method'] ) {
			return new WP_Error( 'tabby_unknown_order', 'Unknown order.', array( 'status' => 404 ) );
		}

		/*
		 * Belt and braces: the payment in the body must be the one this store
		 * filed against this order. Without this a valid-looking payload naming
		 * somebody else's payment could settle an order it has nothing to do
		 * with.
		 */
		if ( $this->payment_id( $order ) !== $payment_id ) {
			return new WP_Error( 'tabby_payment_mismatch', 'Payment does not belong to this order.', array( 'status' => 409 ) );
		}

		$this->settle( $order, $this->fetch_payment( $payment_id ) );

		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Sends money back through Tabby.
	 *
	 * Refunds are made against the payment, and Tabby takes the amount as a
	 * decimal string like every other amount here. Partial refunds are
	 * supported, and several of them can follow one payment.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units to refund.
	 * @param string               $reason Owner's reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		// Tabby's refund API takes no reason field; ZestCart records the owner's
		// reason on the order itself.
		unset( $reason );

		$order_id = (int) $order['id'];
		$payment  = $this->payment_id( $order );

		if ( '' === $payment ) {
			return new WP_Error(
				'tabby_no_payment',
				__( 'This order has no Tabby payment to refund. If the shopper paid after the order was cancelled, refund it from the Tabby dashboard.', 'tabby-gateway' ),
				array( 'status' => 409 )
			);
		}

		if ( $amount < 1 ) {
			return new WP_Error( 'tabby_bad_amount', __( 'Refund amount must be at least 1.', 'tabby-gateway' ), array( 'status' => 422 ) );
		}

		$currency = strtoupper( (string) $order['currency'] );

		$response = $this->api(
			'POST',
			self::PAYMENTS_PATH . rawurlencode( $payment ) . self::REFUNDS_PATH,
			array(
				'amount'       => $this->amount( $amount, $currency ),
				// Tabby has no idempotency header; this body field is the
				// idempotency key. It is built from the order, the amount already
				// refunded and this amount — never the clock — so a retry after a
				// timeout returns the refund that already exists, while a second
				// refund of the same amount gets its own key.
				'reference_id' => 'zc-' . $order_id . '-refund-' . (int) ( $order['refunded_total'] ?? 0 ) . '-' . $amount,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! Http::ok( $response ) ) {
			return new WP_Error(
				'tabby_refund_failed',
				/* translators: %s: error from Tabby. */
				sprintf( __( 'Tabby refused the refund: %s', 'tabby-gateway' ), $this->error_text( $response ) ),
				array( 'status' => 502 )
			);
		}

		zestcart()->orders->add_note(
			$order_id,
			/* translators: 1: refund amount, 2: Tabby payment id. */
			sprintf( __( 'Refunded %1$s through Tabby (payment %2$s).', 'tabby-gateway' ), $this->decimal_amount( $amount, $currency ), $payment ),
			false
		);

		return true;
	}

	/**
	 * Converts ZestCart's minor units into the decimal string Tabby wants.
	 *
	 * `10000` becomes `"100.00"`. This is deliberately **not** shared with the
	 * Moyasar gateway in this same batch, even though both convert an integer
	 * and both end up with two decimal places. Moyasar takes the minor units
	 * unchanged, so a shared helper would have to mean one thing in one gateway
	 * and the opposite in the other; a call site reading `amount( $total )`
	 * would then be right or 100× wrong depending on which file it was in. The
	 * duplicate here is the cheaper mistake to make.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency ISO code.
	 */
	private function amount( int $minor, string $currency ): string {
		$decimals = $this->decimals( $currency );

		return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' );
	}

	/**
	 * The reverse of amount(), for comparing what Tabby reports with an order.
	 *
	 * @param string $decimal Decimal string from Tabby, e.g. "100.00".
	 * @param string $currency ISO code.
	 */
	private function minor_amount( string $decimal, string $currency ): int {
		$decimals = $this->decimals( $currency );

		return (int) round( (float) $decimal * ( 10 ** $decimals ) );
	}

	/**
	 * How many decimal places a currency has in ZestCart.
	 *
	 * Tabby only settles AED and SAR and both have two, but the exponent is
	 * read from ZestCart rather than assumed so a future currency cannot be
	 * silently mispriced.
	 *
	 * @param string $currency ISO code.
	 */
	private function decimals( string $currency ): int {
		return (int) ( \ZestCart\Settings::currencies()[ strtoupper( $currency ) ][2] ?? 2 );
	}

	/**
	 * What the Tabby messages on the storefront need, or null when they are
	 * off: the gateway is disabled, the public key is missing, or the store
	 * owner turned them off. Only browser-safe values (public key, merchant
	 * code), never the secret key.
	 *
	 * @return array{publicKey: string, merchantCode: string, lang: string}|null
	 */
	public function promo_config(): ?array {
		$public = trim( (string) $this->option( 'public_key' ) );

		if ( ! $this->enabled() || 'off' === (string) $this->option( 'promo' ) || ! str_starts_with( $public, 'pk_' ) ) {
			return null;
		}

		return array(
			'publicKey'    => $public,
			'merchantCode' => trim( (string) $this->option( 'merchant_code' ) ),
			'lang'         => $this->lang(),
		);
	}

	/**
	 * Whether a payment should be captured here rather than left authorised.
	 */
	private function captures_immediately(): bool {
		return 'authorize' !== (string) $this->option( 'capture_mode' );
	}

	/**
	 * The language Tabby draws its pages in.
	 *
	 * `lang` is a top-level field, not a header, so this is the only place it
	 * is decided.
	 */
	private function lang(): string {
		$lang = (string) $this->option( 'lang' );

		if ( 'ar' === $lang || 'en' === $lang ) {
			return $lang;
		}

		// Match the storefront, so a shopper reading Arabic approves in Arabic.
		return str_starts_with( (string) get_locale(), 'ar' ) ? 'ar' : 'en';
	}

	/**
	 * The API host for the configured region.
	 *
	 * Defaults to the Saudi host rather than failing, so a store whose settings
	 * were never saved gets a clear 401 from Tabby instead of a PHP error.
	 */
	private function base_url(): string {
		return self::HOSTS[ (string) $this->option( 'region' ) ] ?? self::HOSTS['ksa'];
	}

	/**
	 * The shopper's details, from the billing address.
	 *
	 * Tabby refuses a checkout without a name, an email and a phone — the plan
	 * is confirmed by SMS — so these are assembled once here and checked in
	 * process() before the API is troubled.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array{name: string, email: string, phone: string}
	 */
	private function buyer( array $order ): array {
		$billing = (array) ( $order['billing'] ?? array() );
		$name    = trim( (string) ( $billing['first_name'] ?? '' ) . ' ' . (string) ( $billing['last_name'] ?? '' ) );
		$email   = trim( (string) ( $order['email'] ?? '' ) );

		if ( '' === $email ) {
			$email = trim( (string) ( $billing['email'] ?? '' ) );
		}

		return array(
			'name'  => $name,
			'email' => $email,
			'phone' => trim( (string) ( $billing['phone'] ?? '' ) ),
		);
	}

	/**
	 * Tabby's `buyer_history`.
	 *
	 * The object is required even for somebody the store has never seen. Tabby
	 * uses it for the credit decision, so the values have to be true: this sends
	 * only what ZestCart can answer honestly, and nothing about returns or
	 * cancellations, which ZestCart does not track per shopper.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array{registered_since: string, loyalty_level: int}
	 */
	private function buyer_history( array $order ): array {
		return array(
			'registered_since' => $this->registered_since( $order ),
			// ZestCart has no loyalty programme, so every shopper is at the
			// base tier. Tabby reads 0 as "no tier", which is the truth.
			'loyalty_level'    => 0,
		);
	}

	/**
	 * Up to ten of the shopper's earlier orders, newest first, in Tabby's
	 * order_history shape.
	 *
	 * @param array<string, mixed> $order Current order.
	 * @param array<string, mixed> $buyer Buyer block sent with this order.
	 * @return array<int, array<string, mixed>>
	 */
	private function order_history( array $order, array $buyer ): array {
		$customer_id = (int) ( $order['customer_id'] ?? 0 );
		$email       = strtolower( trim( (string) ( $order['email'] ?? '' ) ) );

		if ( $customer_id < 1 && '' === $email ) {
			return array();
		}

		$found = zestcart()->orders->list(
			$customer_id > 0
				? array(
					'customer_id' => $customer_id,
					'per_page'    => 11,
				)
				: array(
					'search'   => $email,
					'per_page' => 11,
				)
		);

		$statuses = array(
			'pending'    => 'new',
			'on-hold'    => 'new',
			'processing' => 'processing',
			'completed'  => 'complete',
			'refunded'   => 'refunded',
			'cancelled'  => 'canceled',
			'failed'     => 'canceled',
		);

		$history = array();

		foreach ( $found['items'] as $past ) {
			if ( (int) $past['id'] === (int) $order['id'] ) {
				continue;
			}

			// A search matches part of an address; only the same email counts.
			if ( $customer_id < 1 && strtolower( (string) ( $past['email'] ?? '' ) ) !== $email ) {
				continue;
			}

			$history[] = array(
				'purchased_at'   => str_replace( ' ', 'T', (string) $past['created_at'] ) . 'Z',
				'amount'         => $this->amount( (int) $past['total'], strtoupper( (string) $past['currency'] ) ),
				'payment_method' => 'cod' === (string) $past['payment_method'] ? 'cod' : 'card',
				'status'         => $statuses[ (string) $past['status'] ] ?? 'unknown',
				'buyer'          => $buyer,
			);

			if ( count( $history ) >= 10 ) {
				break;
			}
		}

		return $history;
	}

	/**
	 * When the shopper's record with this store starts, as an ISO-8601 instant.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function registered_since( array $order ): string {
		$since = $this->customer_since( (int) ( $order['customer_id'] ?? 0 ) );

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since ) ) {
			// A guest with no customer row is only known as of this order, and
			// a date Tabby can read beats an omitted field.
			$since = (string) current_time( 'mysql', true );
		}

		// ZestCart stores UTC as "Y-m-d H:i:s" and Tabby wants ISO-8601, so this
		// is punctuation rather than arithmetic — no timezone conversion, and
		// nothing for a site timezone to shift by a day.
		return str_replace( ' ', 'T', $since ) . 'Z';
	}

	/**
	 * The created_at of a customer row, or an empty string.
	 *
	 * @param int $customer_id Customer id.
	 */
	private function customer_since( int $customer_id ): string {
		if ( $customer_id < 1 ) {
			return '';
		}

		global $wpdb;
		$table = zestcart_table( 'customers' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, never input; the value is bound.
		$sql = "SELECT created_at FROM {$table} WHERE id = %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from a $wpdb->prefix table name; the value is bound.
		return (string) $wpdb->get_var( $wpdb->prepare( $sql, $customer_id ) );
	}

	/**
	 * The lines Tabby shows the shopper on its own order summary.
	 *
	 * These come from the order's real line items whenever the order has them,
	 * so the shopper recognises what they bought. The one rule that matters: the
	 * rows must add up to the amount being charged, because that is the number
	 * the shopper approves. Everything outside the line items — shipping, tax,
	 * an order-level discount — is therefore reconciled into a final row, and an
	 * order whose lines cannot be made to add up falls back to a single row for
	 * the whole amount rather than sending prices that contradict it.
	 *
	 * @param array<string, mixed> $order    Order.
	 * @param string               $currency ISO code.
	 * @return array<int, array<string, mixed>>
	 */
	private function items( array $order, string $currency ): array {
		$total = (int) $order['total'];
		$items = array();
		$sum   = 0;

		foreach ( (array) ( $order['items'] ?? array() ) as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}

			$quantity   = max( 1, (int) ( $line['quantity'] ?? 1 ) );
			$line_total = (int) ( $line['total'] ?? 0 );
			$unit       = (int) round( $line_total / $quantity );
			$title      = trim( (string) ( $line['name'] ?? '' ) );

			$items[] = array(
				'title'        => '' !== $title ? $title : __( 'Item', 'tabby-gateway' ),
				'quantity'     => $quantity,
				'unit_price'   => $this->amount( $unit, $currency ),
				'reference_id' => $this->item_reference( $line ),

				/*
				 * Required by Tabby's schema — an item without it is a 400, so
				 * this is not optional and never was. Taking it from the line
				 * means the shopper sees the real category on Tabby's app; the
				 * fallback keeps a checkout alive when a theme does not pass one.
				 */
				'category'     => $this->category( $line ),
			);

			$sum += $unit * $quantity;
		}

		if ( array() === $items ) {
			return array( $this->total_line( $order, $total, $currency ) );
		}

		$remainder = $total - $sum;

		if ( $remainder < 0 ) {
			/*
			 * A store-level coupon that was not spread across the lines makes
			 * the rows add up to more than the charge. Tabby is unlikely to
			 * welcome a negative price, so the detail is sacrificed rather than
			 * sending a summary that disagrees with the amount.
			 */
			return array( $this->total_line( $order, $total, $currency ) );
		}

		if ( 0 < $remainder ) {
			$items[] = array(
				'title'        => $this->remainder_title( $order ),
				'quantity'     => 1,
				'unit_price'   => $this->amount( $remainder, $currency ),
				'reference_id' => $this->reference_for( $order ) . '-other',
				'category'     => __( 'Shipping and tax', 'tabby-gateway' ),
			);
		}

		return $items;
	}

	/**
	 * A decimal amount string from Tabby as minor units.
	 *
	 * Tabby sends "494.00"; ZestCart stores 49400. Rounding rather than
	 * truncating matters here — 494.005 should not become 49400 by accident.
	 *
	 * @param string $amount   Decimal amount, as Tabby sends it.
	 * @param string $currency ISO code, for the number of decimals.
	 */
	private function to_minor( string $amount, string $currency ): int {
		return (int) round( (float) $amount * ( 10 ** $this->decimals( $currency ) ) );
	}

	/**
	 * Tabby's machine-readable reason for refusing a checkout.
	 *
	 * Tabby puts this in two places depending on how far the request got: the
	 * `products` tree is populated from the start, while `available_products` is
	 * only filled once there is something to offer. Both are checked so a reason
	 * is not missed because it arrived in the other key.
	 *
	 * @param array<string, mixed> $data Checkout response body.
	 * @return string One of Tabby's reasons, or an empty string.
	 */
	private function rejection_reason( array $data ): string {
		$configuration = (array) ( $data['configuration'] ?? array() );
		$known         = array( 'order_amount_too_high', 'order_amount_too_low', 'not_available' );

		foreach ( array( 'products', 'available_products' ) as $group ) {
			foreach ( array( 'installments', 'pay_later', 'pay_in_full' ) as $product ) {
				$node   = (array) ( $configuration[ $group ][ $product ] ?? array() );
				$reason = (string) ( $node['rejection_reason'] ?? '' );

				if ( in_array( $reason, $known, true ) ) {
					return $reason;
				}
			}
		}

		return '';
	}

	/**
	 * What to tell the shopper about a rejection.
	 *
	 * The wording is Tabby's own, because each reason describes a different
	 * problem and only one of them is the shopper's fault. "Could not approve"
	 * for all three would leave someone with an empty cart being told to pay
	 * another way, when the real answer is that Tabby has a minimum.
	 *
	 * @param string $reason Tabby's reason.
	 */
	private function rejection_message( string $reason ): string {
		switch ( $reason ) {
			case 'order_amount_too_high':
				return __( 'This order is above your current Tabby spending limit. Try a smaller cart, or choose another way to pay.', 'tabby-gateway' );

			case 'order_amount_too_low':
				return __( 'This order is below the minimum Tabby accepts. Add another item, or choose another way to pay.', 'tabby-gateway' );

			case 'not_available':
				return __( 'Tabby is not able to approve this purchase. You have not been charged — please choose another way to pay.', 'tabby-gateway' );

			default:
				return __( 'Tabby is not available for this order right now. You have not been charged — please choose another way to pay.', 'tabby-gateway' );
		}
	}

	/**
	 * The high-level category Tabby requires on every item.
	 *
	 * Tabby's schema marks this field required, and its description asks for "a
	 * name of high-level category (Clothes, Electronics…); or a tree of
	 * category-subcategory1-subcategory2; or id of the category". A cart line
	 * rarely carries that, so this takes whatever the line offers and falls back
	 * to a word rather than an empty string — an omitted field is a rejected
	 * checkout, which is a poor trade for a tidier payload.
	 *
	 * @param array<string, mixed> $line Cart line.
	 */
	private function category( array $line ): string {
		foreach ( array( 'category', 'category_name', 'product_category', 'type' ) as $key ) {
			$value = $line[ $key ] ?? null;

			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return mb_substr( trim( $value ), 0, 100 );
			}
		}

		return __( 'General', 'tabby-gateway' );
	}

	/**
	 * One row for the whole order, used when the lines are missing or cannot be
	 * reconciled to the amount charged.
	 *
	 * @param array<string, mixed> $order    Order.
	 * @param int                  $total    Order total in minor units.
	 * @param string               $currency ISO code.
	 * @return array<string, mixed>
	 */
	private function total_line( array $order, int $total, string $currency ): array {
		return array(
			/* translators: %s: order number. */
			'title'        => sprintf( __( 'Order %s', 'tabby-gateway' ), (string) $order['number'] ),
			'quantity'     => 1,
			'unit_price'   => $this->amount( $total, $currency ),
			'reference_id' => $this->reference_for( $order ),
			'category'     => __( 'General', 'tabby-gateway' ),
		);
	}

	/**
	 * What the gap between the line items and the amount actually is.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function remainder_title( array $order ): string {
		// In a normal order that gap is exactly shipping plus tax, and naming it
		// means the shopper recognises the row instead of wondering what it is.
		return 0 < (int) ( $order['shipping_total'] ?? 0 )
			? __( 'Shipping and tax', 'tabby-gateway' )
			: __( 'Order adjustment', 'tabby-gateway' );
	}

	/**
	 * A stable id for one line of the order.
	 *
	 * @param array<string, mixed> $line Order item.
	 */
	private function item_reference( array $line ): string {
		$sku = trim( (string) ( $line['sku'] ?? '' ) );

		if ( '' !== $sku ) {
			return $sku;
		}

		foreach ( array( 'variant_id', 'product_id', 'id' ) as $key ) {
			$id = (int) ( $line[ $key ] ?? 0 );

			if ( 0 < $id ) {
				return 'zc-' . $id;
			}
		}

		return 'zc-line';
	}

	/**
	 * Where Tabby delivers the goods.
	 *
	 * Tabby requires city, address and zip. The shipping address is used when
	 * there is one and the billing address otherwise, which is what a shopper
	 * who did not give a separate delivery address means.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	private function shipping_address( array $order ): array {
		$address = (array) ( $order['shipping'] ?? array() );

		if ( array() === $address ) {
			$address = (array) ( $order['billing'] ?? array() );
		}

		return array(
			'city'    => (string) ( $address['city'] ?? '' ),
			'address' => trim( (string) ( $address['line1'] ?? '' ) . ' ' . (string) ( $address['line2'] ?? '' ) ),
			'zip'     => (string) ( $address['postcode'] ?? '' ),
		);
	}

	/**
	 * The hosted page Tabby approved for this checkout.
	 *
	 * Tabby returns one list per product it offered — instalments when the
	 * credit check passed, and pay-in-full when the shopper is being offered
	 * that instead — each with its own hosted page. The instalments page is the
	 * BNPL one and is preferred, but a store that only has pay-in-full enabled
	 * still gets a page rather than an error.
	 *
	 * @param array<string, mixed> $data Checkout response body.
	 */
	private function web_url( array $data ): string {
		$products = (array) ( $data['configuration']['available_products'] ?? array() );

		foreach ( array( 'installments', 'pay_later', 'pay_in_full' ) as $group ) {
			foreach ( (array) ( $products[ $group ] ?? array() ) as $product ) {
				if ( is_array( $product ) && '' !== (string) ( $product['web_url'] ?? '' ) ) {
					return (string) $product['web_url'];
				}
			}
		}

		return '';
	}

	/**
	 * A stable reference for this checkout.
	 *
	 * Tabby echoes it back on the payment, which is how an order is found again
	 * by hand, and it is derived from the order rather than the clock so a
	 * re-tried checkout keeps the same reference.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function reference_for( array $order ): string {
		return 'zc-' . (int) $order['id'] . '-' . substr( md5( (string) $order['order_key'] ), 0, 12 );
	}

	/**
	 * The stored Tabby payment id for an order, or an empty string.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function payment_id( array $order ): string {
		$stored = (string) zestcart()->orders->meta( (int) $order['id'], self::PAYMENT_META );

		if ( '' !== $stored ) {
			return $stored;
		}

		// An order settled by an older version of this add-on may only have the
		// reference payment_complete() wrote.
		return (string) ( $order['payment_reference'] ?? '' );
	}

	/**
	 * Confirms an order's payment from its stored payment id.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function settle_from_order( array $order ): void {
		$payment_id = $this->payment_id( $order );

		if ( '' === $payment_id ) {
			return;
		}

		$this->settle( $order, $this->fetch_payment( $payment_id ) );
	}

	/**
	 * Reads a payment back from Tabby.
	 *
	 * The body of a webhook and the query string of a return are both just
	 * claims; this is the call that turns either of them into a fact.
	 *
	 * @param string $payment_id Tabby payment id.
	 * @return array<string, mixed>|WP_Error|null Null when Tabby has no such payment.
	 */
	private function fetch_payment( string $payment_id ) {
		$response = $this->api( 'GET', self::PAYMENTS_PATH . rawurlencode( $payment_id ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! Http::ok( $response ) ) {
			return null;
		}

		$data = $this->data( $response );

		return array() === $data ? null : $data;
	}

	/**
	 * Whether a payment is genuinely this order's, for this amount.
	 *
	 * Everything reaching `settle()` — a return URL, a webhook body — is a
	 * claim, and a claim that names a real Tabby payment is not the same as a
	 * claim about *this* order. Three things have to line up before anything is
	 * marked paid:
	 *
	 *   - the payment's `order.reference_id` is the reference this gateway put
	 *     on the checkout, so it cannot be somebody else's payment;
	 *   - the currency is the one the order is in;
	 *   - the amount equals what the order owes, to the cent. Without this a
	 *     payment for a 1.00 token order could settle a 5,000.00 one.
	 *
	 * On any mismatch nothing happens at all and the reason goes to the admin
	 * timeline. "Do nothing" is the right failure here: an order left unpaid is
	 * recoverable, an order marked paid for money that never arrived is not.
	 *
	 * @param array<string, mixed> $order   Order.
	 * @param array<string, mixed> $payment Payment as Tabby describes it.
	 */
	private function payment_matches( array $order, array $payment ): bool {
		$order_id  = (int) $order['id'];
		$expected  = $this->reference_for( $order );
		$reference = (string) ( $payment['order']['reference_id'] ?? '' );
		$currency  = strtoupper( (string) ( $payment['currency'] ?? '' ) );

		/*
		 * Compared as integers in minor units, not as floats.
		 *
		 * Tabby sends the amount as a decimal string, and doing the comparison
		 * in floating point has a real edge: 494.00 − 493.99 evaluates to
		 * 0.009999999999990905, which is *below* a 0.01 tolerance, so a payment
		 * one halala short would be accepted as exact. Working in the same
		 * integer units ZestCart stores removes the rounding question entirely.
		 */
		$due  = (int) $order['total'];
		$paid = $this->to_minor( (string) ( $payment['amount'] ?? '0' ), (string) $order['currency'] );

		if ( $reference !== $expected ) {
			zestcart()->orders->add_note(
				$order_id,
				sprintf(
					/* translators: 1: reference on the payment, 2: this order's reference. */
					__( 'Tabby payment ignored: it references %1$s, not this order (%2$s).', 'tabby-gateway' ),
					'' !== $reference ? $reference : '(none)',
					$expected
				),
				false
			);

			return false;
		}

		$order_currency = strtoupper( (string) $order['currency'] );

		if ( $currency !== $order_currency ) {
			zestcart()->orders->add_note(
				$order_id,
				/* translators: 1: currency on the payment, 2: the order's currency. */
				sprintf( __( 'Tabby payment ignored: it is in %1$s but the order is in %2$s.', 'tabby-gateway' ), $currency, (string) $order['currency'] ),
				false
			);

			return false;
		}

		if ( $paid !== $due ) {
			zestcart()->orders->add_note(
				$order_id,
				sprintf(
					/* translators: 1: amount Tabby reports, 2: amount the order is for. */
					__( 'Tabby payment ignored: it is for %1$s but the order is for %2$s.', 'tabby-gateway' ),
					$this->decimal_amount( $paid, $currency ),
					$this->decimal_amount( $due, $currency )
				),
				false
			);

			return false;
		}

		return true;
	}

	/**
	 * Acts on a payment's real status.
	 *
	 * Tabby returns uppercase statuses and its webhooks use lowercase ones, so
	 * the comparison is always case-insensitive. Only two of the five states
	 * mean money: AUTHORIZED (reserved) and CLOSED (captured and finished).
	 * CREATED is simply "the shopper has not finished yet", and REJECTED and
	 * EXPIRED are terminal refusals.
	 *
	 * @param array<string, mixed>               $order   Order.
	 * @param array<string, mixed>|WP_Error|null $payment Payment as Tabby describes it.
	 */
	private function settle( array $order, $payment ): void {
		if ( ! is_array( $payment ) ) {
			return;
		}

		$status     = strtoupper( (string) ( $payment['status'] ?? '' ) );
		$payment_id = (string) ( $payment['id'] ?? '' );

		if ( '' === $payment_id ) {
			return;
		}

		if ( ! $this->payment_matches( $order, $payment ) ) {
			return;
		}

		if ( 'AUTHORIZED' === $status || 'CLOSED' === $status ) {
			$this->complete( $order, $payment, $status );

			return;
		}

		if ( 'REJECTED' === $status || 'EXPIRED' === $status ) {
			$this->refuse( $order, $status, $payment_id );
		}
	}

	/**
	 * Marks an order paid, capturing the money first when that is configured.
	 *
	 * @param array<string, mixed> $order   Order.
	 * @param array<string, mixed> $payment Payment as Tabby describes it.
	 * @param string               $status  Uppercase Tabby status.
	 */
	private function complete( array $order, array $payment, string $status ): void {
		$order_id = (int) $order['id'];

		if ( '' !== (string) zestcart()->orders->meta( $order_id, self::SETTLED_META ) ) {
			return; // The return page and the webhook can both get this far.
		}

		$payment_id     = (string) $payment['id'];
		$currency       = strtoupper( (string) ( $payment['currency'] ?? '' ) );
		$order_currency = strtoupper( (string) $order['currency'] );

		if ( '' !== $currency && $currency !== $order_currency ) {
			zestcart()->orders->add_note( $order_id, __( 'Tabby confirms a payment in another currency; the order was not marked paid.', 'tabby-gateway' ) );

			return;
		}

		$reported = (string) ( $payment['amount'] ?? '' );

		/*
		 * The amount is compared in minor units before anything is settled. A
		 * payment created by this gateway should always match the order, so a
		 * mismatch means something went wrong upstream and the order must not be
		 * marked paid on the strength of it.
		 */
		if ( '' !== $reported && $this->minor_amount( $reported, $currency ) < (int) $order['total'] ) {
			zestcart()->orders->add_note(
				$order_id,
				sprintf(
					/* translators: 1: amount Tabby reports, 2: order total. */
					__( 'Tabby confirms a payment of %1$s but the order is %2$s; the order was not marked paid.', 'tabby-gateway' ),
					$reported,
					$this->decimal_amount( (int) $order['total'], $order_currency )
				)
			);

			return;
		}

		/*
		 * Capture before completing, and stop if it fails. The funds are
		 * reserved either way, but an order that says "paid" while the capture
		 * is still outstanding would hide a problem from the owner. The
		 * reference_id makes a retry — by the webhook, say — the same capture
		 * rather than a second one.
		 */
		if ( 'AUTHORIZED' === $status && $this->captures_immediately() ) {
			$captured = $this->capture( $order, $payment_id );

			if ( is_wp_error( $captured ) ) {
				zestcart()->orders->add_note(
					$order_id,
					/* translators: %s: error from Tabby. */
					sprintf( __( 'Tabby authorised the payment but the capture failed: %s The order was left unpaid — capture it from the Tabby dashboard, or let the return page retry.', 'tabby-gateway' ), $captured->get_error_message() ),
					false
				);

				return;
			}
		}

		zestcart()->orders->update_meta( $order_id, self::SETTLED_META, '1' );
		zestcart()->orders->payment_complete( $order_id, $payment_id );

		if ( 'AUTHORIZED' === $status && ! $this->captures_immediately() ) {
			// The owner has chosen to capture by hand; say what that means in
			// plain terms so nobody assumes the money is already in the bank.
			zestcart()->orders->add_note(
				$order_id,
				__( 'Tabby authorised this payment but it has not been captured. Capture it from the Tabby dashboard — Tabby captures whatever is left by itself 21 days after authorisation.', 'tabby-gateway' ),
				false
			);
		}
	}

	/**
	 * Records a refusal without telling the shopper their payment broke.
	 *
	 * A rejection or an expiry is a normal answer from a BNPL provider — the
	 * shopper simply was not approved, or took longer than the 20-minute
	 * session. The order is marked failed and the timeline says why.
	 *
	 * @param array<string, mixed> $order      Order.
	 * @param string               $status     Uppercase Tabby status.
	 * @param string               $payment_id Tabby payment id.
	 */
	private function refuse( array $order, string $status, string $payment_id ): void {
		$order_id = (int) $order['id'];
		$order    = zestcart()->orders->find( $order_id );

		// Never downgrade an order that is already settled: the return page and
		// a late webhook can arrive in either order.
		if ( ! $order || null !== $order['paid_at'] ) {
			return;
		}

		$note = sprintf(
			/* translators: 1: Tabby status, 2: Tabby payment id. */
			__( 'Tabby payment %2$s is %1$s — the shopper was not approved (or the 20-minute session expired). The order is still unpaid.', 'tabby-gateway' ),
			$status,
			$payment_id
		);

		// Tabby's answer is final for this payment, so the order is failed (stock
		// goes back) and the shopper can pay it another way from the pay page.
		if ( 'pending' === $order['status'] ) {
			$failed = zestcart()->orders->set_status( $order_id, 'failed', $note );

			if ( ! is_wp_error( $failed ) ) {
				return;
			}
		}

		zestcart()->orders->add_note( $order_id, $note, false );
	}

	/**
	 * Captures a payment.
	 *
	 * The full order total is captured. Tabby takes the remainder by itself 21
	 * days after authorisation, so collecting the whole amount now is both what
	 * the store expects and what keeps the money off Tabby's timetable.
	 *
	 * @param array<string, mixed> $order      Order.
	 * @param string               $payment_id Tabby payment id.
	 * @return true|WP_Error
	 */
	private function capture( array $order, string $payment_id ) {
		$order_id = (int) $order['id'];
		$amount   = $this->amount( (int) $order['total'], strtoupper( (string) $order['currency'] ) );

		$response = $this->api(
			'POST',
			self::PAYMENTS_PATH . rawurlencode( $payment_id ) . self::CAPTURES_PATH,
			array(
				'amount'       => $amount,

				// No idempotency header exists, so this body field is the
				// idempotency key. It is derived from the order and the amount
				// rather than the time, which is what makes the retry the
				// webhook may issue harmless.
				'reference_id' => 'zc-' . $order_id . '-capture-' . $amount,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! Http::ok( $response ) ) {
			return new WP_Error(
				'tabby_capture_failed',
				/* translators: %s: error from Tabby. */
				sprintf( __( 'Tabby refused the capture: %s', 'tabby-gateway' ), $this->error_text( $response ) )
			);
		}

		return true;
	}

	/**
	 * Finds the store order a payment id was filed against.
	 *
	 * Meta is read directly because OrderRepository exposes no lookup by value,
	 * and the payment id is the only handle a Tabby webhook carries.
	 *
	 * @param string $payment_id Tabby payment id.
	 */
	private function order_id_by_payment( string $payment_id ): int {
		global $wpdb;
		$table = zestcart_table( 'order_meta' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, never input; both values are bound.
		$sql = "SELECT object_id FROM {$table} WHERE meta_key = %s AND meta_value = %s LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from a $wpdb->prefix table name; both values are bound.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, self::PAYMENT_META, $payment_id ) );
	}

	/**
	 * Calls the Tabby API.
	 *
	 * Authentication is `Authorization: Bearer <secret key>`. Tabby's own prose
	 * calls it HTTP basic auth, which is a documentation bug — their OpenAPI
	 * security scheme, and every example, sends a bearer token.
	 *
	 * The timeout is ZestCart's own: Http::request() applies a 25-second one and
	 * offers no per-call override, which is generous for a checkout call that
	 * normally answers in well under a second. It is deliberately not bypassed
	 * with a raw wp_remote_request(), because that would also drop the
	 * response decoding and the credential-safe error handling.
	 *
	 * Errors the owner can act on are turned into WP_Error here; every other
	 * failure is handed back so the caller can quote Tabby's own message.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path below the regional host.
	 * @param array<string, mixed> $body   JSON body, when there is one.
	 * @return array{status: int, body: array<mixed>}|WP_Error
	 */
	private function api( string $method, string $path, array $body = array() ) {
		$args = array( 'bearer' => (string) $this->option( 'secret_key' ) );

		if ( array() !== $body ) {
			$args['json'] = $body;
		}

		$response = Http::request( $method, $this->base_url() . $path, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) ( $response['status'] ?? 0 );

		if ( 401 === $status || 403 === $status ) {
			return new WP_Error(
				'tabby_auth',
				sprintf(
					/* translators: 1: HTTP status code, 2: message from Tabby, 3: region label. */
					__( 'Tabby refused the credentials (HTTP %1$d): %2$s Check that the secret key belongs to this merchant account and to the “%3$s” region.', 'tabby-gateway' ),
					$status,
					$this->error_text( $response ),
					$this->region_label()
				)
			);
		}

		if ( 404 === $status ) {
			return new WP_Error(
				'tabby_not_found',
				sprintf(
					/* translators: 1: message from Tabby, 2: region label. */
					__( 'Tabby did not recognise that request (HTTP 404): %1$s The usual cause is a region mismatch — this store is set to “%2$s”, and a key from the other region is refused there.', 'tabby-gateway' ),
					$this->error_text( $response ),
					$this->region_label()
				)
			);
		}

		if ( 429 === $status ) {
			return new WP_Error(
				'tabby_rate_limited',
				__( 'Tabby is rate limiting this store (HTTP 429). The call is safe to retry.', 'tabby-gateway' )
			);
		}

		return $response;
	}

	/**
	 * The configured region, for error messages.
	 */
	private function region_label(): string {
		return array_key_exists( (string) $this->option( 'region' ), self::HOSTS )
			? strtoupper( (string) $this->option( 'region' ) )
			: 'KSA';
	}

	/**
	 * The decoded body of a response, or an empty array.
	 *
	 * @param array<string, mixed> $response Response from Http::request().
	 * @return array<string, mixed>
	 */
	private function data( array $response ): array {
		$body = $response['body'] ?? array();

		return is_array( $body ) ? $body : array();
	}

	/**
	 * The most useful error message Tabby gave us.
	 *
	 * Never includes the secret key: only what Tabby sent back is quoted.
	 *
	 * @param array<string, mixed> $response Response from Http::request().
	 */
	private function error_text( array $response ): string {
		$data = $this->data( $response );

		foreach ( array( 'error', 'message' ) as $key ) {
			$message = $data[ $key ] ?? '';

			if ( is_string( $message ) && '' !== $message ) {
				return $message;
			}
		}

		// Tabby returns field errors as `{ "errors": { "payment.amount": ["…"] } }`.
		$errors = $data['errors'] ?? null;

		if ( is_array( $errors ) && array() !== $errors ) {
			$first = reset( $errors );
			$first = is_array( $first ) ? reset( $first ) : $first;

			if ( is_string( $first ) && '' !== $first ) {
				return $first;
			}
		}

		/* translators: %d: HTTP status code. */
		return sprintf( __( 'HTTP %d', 'tabby-gateway' ), (int) ( $response['status'] ?? 0 ) );
	}

	/**
	 * A failed process() result, with a shopper-facing message.
	 *
	 * @param string $note Technical reason for the admin timeline.
	 * @return array<string, string>
	 */
	private function failure( string $note ): array {
		return array(
			'status'  => 'failed',
			/* translators: %s: technical reason. */
			'note'    => sprintf( __( 'Tabby couldn’t start the payment: %s', 'tabby-gateway' ), $note ),
			'message' => __( 'We couldn’t open the Tabby payment page. You have not been charged — please try again or use another payment method.', 'tabby-gateway' ),
		);
	}
}
