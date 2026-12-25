/* Plugins screen: asks before this plugin is deactivated while live coupons depend on it. */
( function () {
	'use strict';

	var data = window.moksafocouDeactivate;
	if ( ! data || ! window.fetch || ! window.HTMLDialogElement ) {
		return;
	}
	var asking = false;

	function add( parent, tag, text, className ) {
		var node = document.createElement( tag );
		node.textContent = text;
		if ( className ) {
			node.className = className;
		}
		parent.appendChild( node );
		return node;
	}

	function ask( result, proceed ) {
		var t = data.text;
		var dialog = document.createElement( 'dialog' );
		dialog.className = 'moksafocou-deactivate';
		dialog.style.cssText = 'max-width:560px;padding:20px 24px;border:1px solid #c3c4c7;border-radius:4px;font-size:14px;line-height:1.6';
		dialog.setAttribute( 'aria-labelledby', 'moksafocou-deactivate-title' );

		add( dialog, 'h2', t.title ).id = 'moksafocou-deactivate-title';
		if ( result ) {
			var line = ( result.complete ? t.count : t.atLeast ).replace( '%s', String( result.count ) );
			add( add( dialog, 'p', '' ), 'strong', line );
			if ( result.codes.length ) {
				add( dialog, 'p', result.codes.join( ', ' ) + ( result.count > result.codes.length || ! result.complete ? '…' : '' ) ).style.overflowWrap = 'anywhere';
			}
		} else {
			add( add( dialog, 'p', '' ), 'strong', t.failed );
		}
		add( dialog, 'p', t.effect );
		add( dialog, 'p', t.advice );
		add( dialog, 'p', t.remove );

		var row = add( dialog, 'p', '' );
		row.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;margin-bottom:0';
		add( row, 'a', t.list, 'button button-primary' ).href = data.coupons;
		var cancel = add( row, 'button', t.cancel, 'button' );
		var go = add( row, 'button', t.go, 'button button-link-delete' );
		cancel.type = 'button';
		go.type = 'button';
		cancel.addEventListener( 'click', function () {
			dialog.close();
		} );
		go.addEventListener( 'click', function () {
			dialog.close();
			proceed();
		} );
		dialog.addEventListener( 'close', function () {
			dialog.remove();
		} );
		document.body.appendChild( dialog );
		dialog.showModal();
		cancel.focus();
	}

	function check( proceed ) {
		if ( asking ) {
			return;
		}
		asking = true;
		document.body.style.cursor = 'progress';
		var stop = new AbortController();
		var timer = setTimeout( function () {
			stop.abort();
		}, 20000 );
		var body = new URLSearchParams( { action: data.action, _ajax_nonce: data.nonce } );
		fetch( data.url, { method: 'POST', credentials: 'same-origin', body: body, signal: stop.signal } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				return answer && answer.success ? answer.data : null;
			} )
			.catch( function () {
				return null;
			} )
			.then( function ( result ) {
				clearTimeout( timer );
				asking = false;
				document.body.style.cursor = '';
				if ( result && result.complete && 0 === result.count ) {
					proceed();
				} else {
					ask( result, proceed );
				}
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest ? event.target.closest( '.deactivate a' ) : null;
		var row = link ? link.closest( 'tr[data-plugin]' ) : null;
		if ( ! row || row.getAttribute( 'data-plugin' ) !== data.plugin ) {
			return;
		}
		event.preventDefault();
		check( function () {
			window.location.href = link.href;
		} );
	} );

	var form = document.getElementById( 'bulk-action-form' );
	var confirmed = false;
	if ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			var submitter = event.submitter;
			var bottom = submitter && 'doaction2' === submitter.id;
			var select = form.querySelector( bottom ? 'select[name="action2"]' : 'select[name="action"]' );
			var ours = Array.prototype.some.call( form.querySelectorAll( 'input[name="checked[]"]:checked' ), function ( box ) {
				return box.value === data.plugin;
			} );
			if ( confirmed || ! ours || ! select || 'deactivate-selected' !== select.value ) {
				return;
			}
			event.preventDefault();
			check( function () {
				confirmed = true;
				form.requestSubmit( submitter );
			} );
		} );
	}
}() );
