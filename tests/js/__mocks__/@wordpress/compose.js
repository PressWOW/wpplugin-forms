const useViewportMatch = jest.fn( () => false );
const useInstanceId = jest.fn( ( _component, prefix = 'id' ) => `${ prefix }-1` );
const usePrevious = ( value ) => value;
const useMergeRefs =
	( refs ) =>
	( node ) => {
		for ( const ref of refs ) {
			if ( typeof ref === 'function' ) {
				ref( node );
			} else if ( ref && typeof ref === 'object' ) {
				ref.current = node;
			}
		}
	};
const useFocusReturn = () => () => {};
const useConstrainedTabbing = () => () => {};
const createHigherOrderComponent = ( fn ) => fn;

module.exports = {
	useViewportMatch,
	useInstanceId,
	usePrevious,
	useMergeRefs,
	useFocusReturn,
	useConstrainedTabbing,
	createHigherOrderComponent,
};
