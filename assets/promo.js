/**
 * Draws Tabby's on-site messages and keeps their amount current.
 *
 * Each placeholder (class-tabby-promo.php) watches the price the storefront
 * already keeps in the `zestcart` store: the selected variant's price on a
 * product page, the cart total in the cart and at checkout. When it changes,
 * Tabby's widget is drawn again with the new amount; Tabby's docs say to
 * re-initialise rather than update.
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

const SCRIPTS = {
	TabbyPromo: 'https://checkout.tabby.ai/tabby-promo.js',
	TabbyCard: 'https://checkout.tabby.ai/tabby-card.js',
};
const loading = {};
let seq = 0;

/** Loads one of Tabby's scripts once. */
function load( name ) {
	if ( window[ name ] ) {
		return Promise.resolve();
	}
	if ( ! loading[ name ] ) {
		loading[ name ] = new Promise( ( resolve, reject ) => {
			const s = document.createElement( 'script' );
			s.src = SCRIPTS[ name ];
			s.async = true;
			s.onload = resolve;
			s.onerror = reject;
			document.head.appendChild( s );
		} );
	}
	return loading[ name ];
}

/** Minor units to Tabby's two-decimal string (SAR and AED have 2 decimals). */
const decimal = ( minor ) => ( Math.max( 0, Number( minor ) || 0 ) / 100 ).toFixed( 2 );

/** The price shown on a product page: the selected variant's, or the product's. */
function productPrice( c ) {
	if ( ! c ) {
		return null;
	}
	if ( c.type === 'variable' ) {
		const picked = c.selected || {};
		const keys = Object.keys( picked );
		const v = ( c.variants || [] ).find(
			( x ) => keys.length === Object.keys( x.attributes || {} ).length && keys.every( ( k ) => String( x.attributes[ k ] ) === String( picked[ k ] ) )
		);
		return v && v.price !== null ? v.price : null;
	}
	return c.price;
}

/** Draws one widget into a fresh inner element (never id "TabbyPromo"/"TabbyCard": that shadows Tabby's constructor). */
function draw( host, name, options ) {
	const key = name + '|' + options.price;
	if ( host.dataset.drawn === key ) {
		return;
	}
	host.dataset.drawn = key;
	load( name )
		.then( () => {
			if ( host.dataset.drawn !== key || ! window[ name ] ) {
				return;
			}
			const id = 'zc-tabby-' + ++seq;
			const box = document.createElement( 'div' );
			box.id = id;
			host.replaceChildren( box );
			// eslint-disable-next-line no-new
			new window[ name ]( { ...options, selector: '#' + id } );
		} )
		.catch( () => {
			host.dataset.drawn = '';
		} );
}

const zc = store( 'zestcart' );

store( 'zestcart-tabby', {
	callbacks: {
		draw() {
			const { ref } = getElement();
			let cfg;
			try {
				cfg = JSON.parse( ref.dataset.tabby || '{}' );
			} catch ( e ) {
				return;
			}
			const base = { currency: cfg.currency, lang: cfg.lang, publicKey: cfg.publicKey, merchantCode: cfg.merchantCode };

			if ( cfg.where === 'product' ) {
				const price = productPrice( getContext( 'zestcart' ) );
				ref.hidden = price === null || price <= 0;
				if ( ! ref.hidden ) {
					draw( ref, 'TabbyPromo', { ...base, price: decimal( price ), source: 'product' } );
				}
				return;
			}

			const cart = zc.state.cart;
			const total = cart?.totals?.total;
			const sameCurrency = ! cart?.currency || cart.currency === cfg.currency;

			if ( cfg.where === 'checkout' ) {
				// Under the Tabby option, only while Tabby is the chosen method.
				const chosen = getContext( 'zestcart' )?.method === 'tabby';
				const option = document.querySelector( '.zc-method input[name="payment_method"][value="tabby"]' )?.closest( '.zc-method' );
				ref.hidden = true;
				if ( ! option ) {
					return;
				}
				// A plain element of our own after the option, so the store's own markup is never moved.
				let card = option.nextElementSibling;
				if ( ! card || ! card.classList.contains( 'zc-tabby-card' ) ) {
					card = document.createElement( 'div' );
					card.className = 'zc-tabby-card';
					option.after( card );
				}
				card.hidden = ! chosen || ! sameCurrency || ! ( total > 0 );
				if ( ! card.hidden ) {
					draw( card, 'TabbyCard', { ...base, price: decimal( total ) } );
				}
				return;
			}

			ref.hidden = ! sameCurrency || ! ( total > 0 );
			if ( ! ref.hidden ) {
				draw( ref, 'TabbyPromo', { ...base, price: decimal( total ), source: 'cart' } );
			}
		},
	},
} );
