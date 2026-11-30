QUnit.module( 'ext.securepoll.strikePopup', QUnit.newMwEnvironment() );

QUnit.test( 'disabled strike and unstrike buttons do not open a popup', ( assert ) => {
	const buttons = [];
	// Recreate the vote list's enabled and disabled buttons for both actions.
	[ 'strike', 'unstrike' ].forEach( ( action ) => {
		[ false, true ].forEach( ( disabled ) => {
			const button = new OO.ui.ButtonWidget( { label: action, disabled: disabled } );
			button.$element.attr( { 'data-action': action, 'data-voteid': buttons.length + 1 } );
			const $cell = $( '<div>' ).addClass( 'TablePager_col_strike' ).append( button.$element );
			$( '#qunit-fixture' ).append( $cell );
			buttons.push( { button: button, disabled: disabled, action: action } );
		} );
	} );

	// Load the list page script after the buttons exist so it attaches its click handler.
	require( 'ext.securepoll.htmlform/page.list.js' );

	buttons.forEach( ( item ) => {
		// Trigger the handler directly, even for disabled buttons.
		item.button.$element.children( 'a' ).trigger( 'click' );
		const popup = item.button.$element.data( 'popup' );
		if ( item.disabled ) {
			assert.strictEqual( popup, undefined, item.action + ' disabled: no popup created' );
		} else {
			assert.true( popup.isVisible(), item.action + ' enabled: popup opens' );
			// Disabling a button with an existing popup must also prevent toggling it.
			item.button.setDisabled( true );
			item.button.$element.children( 'a' ).trigger( 'click' );
			assert.true( popup.isVisible(), item.action + ' disabled: existing popup is not toggled' );
		}
	} );
} );
