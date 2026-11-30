/**
 * "Open at lines 27-98": on a code editor screen opened from Strata with strata_line and strata_end, waits
 * for the editor, scrolls the lines into view, selects and marks them, and focuses the editor. Loaded only
 * there (src/Admin/EditorJump.php). Works with CodeMirror 5 (wp.codeEditor, the Customizer's Additional CSS,
 * Code Snippets, WPCode, Simple Custom CSS and JS, Elementor custom code) and falls back to a plain textarea.
 */
( function () {
	'use strict';

	const want = window.strataJump;
	if ( ! want || ! ( want.start > 0 ) ) return;
	const start = Number( want.start );
	const end = Math.max( start, Number( want.end ) || start );

	// How long to wait for a CodeMirror before a visible textarea is used instead, and before giving up.
	const PATIENCE = 3000;
	const GIVE_UP = 15000;
	const STEP = 150;

	function speak( text, polite ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) window.wp.a11y.speak( text, polite ? 'polite' : 'assertive' );
	}

	// The lines may be gone (the code changed since the scan): say so where the person is looking.
	function notFound() {
		speak( want.missing );
		const wrap = document.querySelector( '.wrap' );
		if ( ! wrap ) return;
		const box = document.createElement( 'div' );
		box.className = 'notice notice-warning strata-jump-notice';
		const p = document.createElement( 'p' );
		p.textContent = want.missing;
		box.appendChild( p );
		const head = wrap.querySelector( 'h1, h2' );
		if ( head && head.parentNode === wrap ) head.insertAdjacentElement( 'afterend', box );
		else wrap.insertBefore( box, wrap.firstChild );
	}

	function style() {
		if ( document.getElementById( 'strata-jump-style' ) ) return;
		const s = document.createElement( 'style' );
		s.id = 'strata-jump-style';
		// The Strata accent at low strength, so the code under it stays readable.
		s.textContent = '.strata-jump-mark{background:rgba(11,107,93,.16);}.CodeMirror .strata-jump-line{box-shadow:inset 3px 0 0 #0b6b5d;}';
		document.head.appendChild( s );
	}

	function visible( node ) {
		return !! node && !! ( node.offsetWidth || node.offsetHeight || node.getClientRects().length );
	}

	// The editor's CodeMirror: the Customizer control's, the Theme File Editor's, or the largest visible one.
	function codeMirror() {
		const wp = window.wp || {};
		if ( wp.customize && typeof wp.customize.control === 'function' ) {
			const control = wp.customize.control( 'custom_css' );
			if ( control && control.editor && control.editor.codemirror ) return control.editor.codemirror;
		}
		if ( wp.themePluginEditor && wp.themePluginEditor.instance && wp.themePluginEditor.instance.codemirror ) {
			return wp.themePluginEditor.instance.codemirror;
		}
		let best = null;
		let size = 0;
		document.querySelectorAll( '.CodeMirror' ).forEach( ( node ) => {
			const area = node.offsetWidth * node.offsetHeight;
			if ( node.CodeMirror && visible( node ) && area > size ) {
				best = node.CodeMirror;
				size = area;
			}
		} );
		return best;
	}

	function textarea() {
		const known = document.querySelector( '#newcontent, #snippet_code, #wpcode_snippet_code, #custom_css, #content' );
		if ( known && visible( known ) ) return known;
		let best = null;
		let size = 0;
		document.querySelectorAll( 'textarea' ).forEach( ( node ) => {
			const area = node.offsetWidth * node.offsetHeight;
			if ( visible( node ) && area > size ) {
				best = node;
				size = area;
			}
		} );
		return best;
	}

	function inCodeMirror( cm ) {
		if ( start > cm.lineCount() ) return false;
		const last = Math.min( end, cm.lineCount() ) - 1;
		const from = { line: start - 1, ch: 0 };
		const to = { line: last, ch: cm.getLine( last ).length };
		style();
		cm.operation( () => {
			cm.markText( from, to, { className: 'strata-jump-mark' } );
			for ( let l = from.line; l <= last; l++ ) cm.addLineClass( l, 'wrap', 'strata-jump-line' );
			cm.setSelection( from, to, { scroll: false } );
		} );
		const wrapper = cm.getWrapperElement();
		if ( wrapper && wrapper.scrollIntoView ) wrapper.scrollIntoView( { block: 'nearest' } );
		cm.scrollIntoView( { from, to }, 80 );
		cm.focus();
		return true;
	}

	// A plain textarea: select the characters of those lines and scroll them to the top.
	function inTextarea( ta ) {
		const lines = ta.value.split( '\n' );
		if ( start > lines.length ) return false;
		const last = Math.min( end, lines.length );
		let from = 0;
		for ( let i = 0; i < start - 1; i++ ) from += lines[ i ].length + 1;
		let to = from;
		for ( let i = start - 1; i < last; i++ ) to += lines[ i ].length + ( i < last - 1 ? 1 : 0 );
		ta.focus();
		ta.setSelectionRange( from, to );
		const height = parseFloat( window.getComputedStyle( ta ).lineHeight ) || 18;
		ta.scrollTop = Math.max( 0, ( start - 2 ) * height );
		return true;
	}

	const began = Date.now();
	function attempt() {
		const waited = Date.now() - began;
		const cm = codeMirror();
		if ( cm ) {
			if ( inCodeMirror( cm ) ) speak( want.selected, true );
			else notFound();
			return;
		}
		const ta = waited >= PATIENCE ? textarea() : null;
		if ( ta ) {
			if ( inTextarea( ta ) ) speak( want.selected, true );
			else notFound();
			return;
		}
		if ( waited < GIVE_UP ) window.setTimeout( attempt, STEP );
	}

	if ( document.readyState === 'loading' ) document.addEventListener( 'DOMContentLoaded', attempt );
	else attempt();
} )();
