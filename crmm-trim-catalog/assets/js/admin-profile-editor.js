( function ( wp, document ) {
	'use strict';

	const choose = document.getElementById( 'crmm-choose-featured' );
	if ( ! choose || ! wp || ! wp.media ) {
		return;
	}

	const remove = document.getElementById( 'crmm-remove-featured' );
	const input = document.getElementById( 'crmm-featured-image' );
	const preview = document.getElementById( 'crmm-featured-preview' );
	let frame;

	choose.addEventListener( 'click', function () {
		if ( ! frame ) {
			frame = wp.media( {
				title: choose.dataset.title,
				button: { text: choose.dataset.select },
				library: { type: 'image' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				const attachment = frame.state().get( 'selection' ).first().toJSON();
				const image = document.createElement( 'img' );
				image.src = attachment.sizes?.medium?.url || attachment.url;
				image.alt = attachment.alt || '';
				preview.replaceChildren( image );
				input.value = attachment.id;
				remove.hidden = false;
			} );
		}
		frame.open();
	} );

	remove.addEventListener( 'click', function () {
		input.value = '';
		preview.replaceChildren();
		remove.hidden = true;
		choose.focus();
	} );
} )( window.wp, document );
