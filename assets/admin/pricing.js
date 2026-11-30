/*
 * Strata > Upgrade: one feature list below the plan cards.
 *
 * The page is Freemius's pricing app. Strata sells one plan in four sizes, so the app prints the plan's
 * feature list and support line under every card. This script copies the first card's list into one
 * section after the cards and the stylesheet hides the copies in the cards (.strata-pricing-gathered on
 * the app root). The section holds clones, never the app's own nodes, so the app's re-renders (a billing
 * cycle change, a licence change) keep working; a MutationObserver rebuilds the section after each one.
 */
( function () {
	'use strict';
	var SECTION = 'strata-pricing-features';
	var config = window.strataPricing || {};

	function build( app ) {
		var packages = app.querySelector( '.fs-packages' );
		var first = packages ? packages.querySelector( '.fs-package .fs-plan-features' ) : null;
		if ( ! packages || ! first || ! first.children.length ) {
			return;
		}
		var section = app.querySelector( '.' + SECTION );
		var list = first.cloneNode( true );
		list.className = SECTION + '__list';
		list.removeAttribute( 'id' );
		var support = packages.querySelector( '.fs-package .fs-plan-support' );
		if ( ! section ) {
			section = document.createElement( 'section' );
			section.className = SECTION;
			section.setAttribute( 'aria-labelledby', SECTION + '-heading' );
			var heading = document.createElement( 'h2' );
			heading.id = SECTION + '-heading';
			heading.className = SECTION + '__heading';
			heading.textContent = config.heading || 'Everything in Pro';
			section.appendChild( heading );
			var host = packages.closest( '.fs-section--packages' ) || packages;
			host.parentNode.insertBefore( section, host.nextSibling );
		}
		var old = section.querySelectorAll( '.' + SECTION + '__list, .' + SECTION + '__support' );
		for ( var i = 0; i < old.length; i++ ) {
			old[ i ].parentNode.removeChild( old[ i ] );
		}
		if ( support ) {
			var line = document.createElement( 'p' );
			line.className = SECTION + '__support';
			line.textContent = support.textContent;
			section.appendChild( line );
		}
		section.appendChild( list );
		app.classList.add( 'strata-pricing-gathered' );
		fit( app );
	}

	/* The panel is as wide as the row of cards, which the app centres and sizes itself. */
	function fit( app ) {
		var section = app.querySelector( '.' + SECTION );
		var packages = app.querySelector( '.fs-packages' );
		if ( ! section || ! packages ) {
			return;
		}
		var width = Math.round( packages.getBoundingClientRect().width );
		section.style.maxWidth = width > 0 ? width + 'px' : '';
	}

	function start() {
		var wrapper = document.getElementById( 'fs_pricing_wrapper' );
		if ( ! wrapper || ! window.MutationObserver ) {
			return;
		}
		var pending = null;
		var schedule = function () {
			if ( pending ) {
				return;
			}
			pending = window.requestAnimationFrame( function () {
				pending = null;
				build( wrapper );
			} );
		};
		var observer = new MutationObserver( function ( records ) {
			for ( var i = 0; i < records.length; i++ ) {
				var target = records[ i ].target;
				// Changes inside the section are ours: rebuilding on them would loop.
				if ( target.nodeType === 1 && target.closest && target.closest( '.' + SECTION ) ) {
					continue;
				}
				schedule();
				return;
			}
		} );
		observer.observe( wrapper, { childList: true, subtree: true } );
		var resized = null;
		window.addEventListener( 'resize', function () {
			if ( resized ) {
				return;
			}
			resized = window.requestAnimationFrame( function () {
				resized = null;
				fit( wrapper );
			} );
		} );
		schedule();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
