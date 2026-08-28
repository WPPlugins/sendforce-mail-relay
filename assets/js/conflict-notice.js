/**
 * Conflict-detection admin notice behaviour.
 * Loaded only when the notice is rendered (see SendForce_Admin::show_conflict_notice).
 */
( function () {
	'use strict';

	function sendforceHideConflictNotice() {
		var notice = document.getElementById( 'sendforce-conflict-notice' );
		if ( ! notice ) {
			return;
		}
		notice.style.transition = 'opacity 0.25s ease, max-height 0.3s ease, margin 0.3s ease';
		notice.style.overflow   = 'hidden';
		notice.style.maxHeight  = notice.offsetHeight + 'px';
		notice.getBoundingClientRect();
		notice.style.opacity   = '0';
		notice.style.maxHeight = '0';
		notice.style.marginTop = '0';
		setTimeout( function () { notice.remove(); }, 320 );
	}

	function sendforceDismissConflict( slug, nonce ) {
		var data = window.sendForceConflict || {};
		var url  = data.ajaxUrl || ( window.ajaxurl ? window.ajaxurl : '' );
		if ( ! url ) {
			return;
		}
		var xhr = new XMLHttpRequest();
		xhr.open( 'POST', url, true );
		xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
		xhr.send(
			'action=sendforce_dismiss_conflict' +
			'&nonce=' + encodeURIComponent( nonce ) +
			'&slug='  + encodeURIComponent( slug )
		);
	}

	function sendforceInitConflictNotice() {
		var closeBtn = document.getElementById( 'sendforce-conflict-close' );
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', sendforceHideConflictNotice );
		}

		var buttons = document.querySelectorAll( '.sendforce-conflict-dismiss-one' );
		Array.prototype.forEach.call( buttons, function ( btn ) {
			btn.addEventListener( 'click', function () {
				var slug  = this.getAttribute( 'data-slug' );
				var nonce = this.getAttribute( 'data-nonce' );
				sendforceDismissConflict( slug, nonce );

				var li = this.closest( 'li' );
				if ( li ) {
					li.style.transition = 'opacity 0.2s ease';
					li.style.opacity    = '0';
					setTimeout( function () {
						li.remove();
						var remaining = document.querySelectorAll( '.sendforce-conflict-list li' );
						if ( remaining.length === 0 ) {
							sendforceHideConflictNotice();
						}
					}, 220 );
				}
			} );
		} );
	}

	// Run immediately if the DOM is already parsed (e.g. if this script is ever
	// loaded with a defer/async strategy, DOMContentLoaded may have already
	// fired — a plain listener would then never run and the buttons would be dead).
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', sendforceInitConflictNotice );
	} else {
		sendforceInitConflictNotice();
	}
}() );
