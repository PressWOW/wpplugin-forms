const React = require( 'react' );
const { act } = React;
const { createRoot } = require( 'react-dom/client' );

let activeRoots = [];

const mount = ( element ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => {
		root.render( element );
	} );
	const entry = {
		container,
		root,
		rerender: ( nextElement ) => {
			act( () => {
				root.render( nextElement );
			} );
		},
		unmount: () => {
			act( () => {
				root.unmount();
			} );
			container.remove();
			activeRoots = activeRoots.filter( ( item ) => item !== entry );
		},
	};
	activeRoots.push( entry );
	return entry;
};

const unmountAll = () => {
	while ( activeRoots.length ) {
		activeRoots[ activeRoots.length - 1 ].unmount();
	}
};

const click = ( node ) => {
	act( () => {
		node.dispatchEvent(
			new MouseEvent( 'click', { bubbles: true, cancelable: true } )
		);
	} );
};

const setNativeValue = ( node, value ) => {
	const proto =
		node.tagName === 'TEXTAREA'
			? window.HTMLTextAreaElement.prototype
			: node.tagName === 'SELECT'
			? window.HTMLSelectElement.prototype
			: window.HTMLInputElement.prototype;
	const descriptor = Object.getOwnPropertyDescriptor( proto, 'value' );
	if ( descriptor && typeof descriptor.set === 'function' ) {
		descriptor.set.call( node, value );
	} else {
		node.value = value;
	}
};

const changeValue = ( node, value ) => {
	act( () => {
		setNativeValue( node, value );
		const eventType = node.tagName === 'SELECT' ? 'change' : 'input';
		node.dispatchEvent( new Event( eventType, { bubbles: true } ) );
		if ( eventType === 'input' ) {
			node.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );
};

const toggleChecked = ( node, checked ) => {
	act( () => {
		const next = checked === undefined ? ! node.checked : Boolean( checked );
		const descriptor = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'checked'
		);
		if ( descriptor && typeof descriptor.set === 'function' ) {
			descriptor.set.call( node, next );
		} else {
			node.checked = next;
		}
		node.dispatchEvent(
			new MouseEvent( 'click', { bubbles: true, cancelable: true } )
		);
	} );
};

const fireEvent = ( node, event ) => {
	act( () => {
		node.dispatchEvent( event );
	} );
};

const flushMicrotasks = async ( turns = 3 ) => {
	for ( let i = 0; i < turns; i += 1 ) {
		await act( async () => {
			await Promise.resolve();
		} );
	}
};

module.exports = {
	act,
	mount,
	unmountAll,
	click,
	changeValue,
	toggleChecked,
	fireEvent,
	flushMicrotasks,
};
