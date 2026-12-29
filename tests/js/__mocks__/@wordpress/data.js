let stores = {};
let dispatchers = {};

const storeKey = ( storeName ) =>
	typeof storeName === 'string' ? storeName : storeName?.name || 'default';

const select = jest.fn(
	( storeName ) => stores[ storeKey( storeName ) ] || stores.default || {}
);

const useSelect = jest.fn( ( mapSelect ) =>
	typeof mapSelect === 'function' ? mapSelect( select ) : select( mapSelect )
);

const dispatch = jest.fn(
	( storeName ) =>
		dispatchers[ storeKey( storeName ) ] || dispatchers.default || {}
);

const useDispatch = jest.fn( ( storeName ) => dispatch( storeName ) );

const subscribe = jest.fn( () => jest.fn() );
const withSelect = () => ( Component ) => Component;
const withDispatch = () => ( Component ) => Component;

const __setStores = ( nextStores = {} ) => {
	stores = { ...nextStores };
};

const __setDispatchers = ( nextDispatchers = {} ) => {
	dispatchers = { ...nextDispatchers };
};

const __reset = () => {
	stores = {};
	dispatchers = {};
	select.mockImplementation(
		( storeName ) => stores[ storeKey( storeName ) ] || stores.default || {}
	);
	useSelect.mockImplementation( ( mapSelect ) =>
		typeof mapSelect === 'function'
			? mapSelect( select )
			: select( mapSelect )
	);
	dispatch.mockImplementation(
		( storeName ) =>
			dispatchers[ storeKey( storeName ) ] || dispatchers.default || {}
	);
	useDispatch.mockImplementation( ( storeName ) => dispatch( storeName ) );
	subscribe.mockImplementation( () => jest.fn() );
};

module.exports = {
	select,
	useSelect,
	dispatch,
	useDispatch,
	subscribe,
	withSelect,
	withDispatch,
	__setStores,
	__setDispatchers,
	__reset,
};
