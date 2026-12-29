const formatSprintf = ( format, ...values ) => {
	let positionalIndex = 0;
	return String( format ).replace(
		/%(?:(\d+)\$)?([sd%])/g,
		( match, position, specifier ) => {
			if ( specifier === '%' ) {
				return '%';
			}
			const value = position
				? values[ Number( position ) - 1 ]
				: values[ positionalIndex++ ];
			if ( specifier === 'd' ) {
				return String( Number( value ) );
			}
			return value === undefined || value === null ? '' : String( value );
		}
	);
};

const __ = ( text ) => text;
const _x = ( text ) => text;
const _n = ( single, plural, number ) => ( number === 1 ? single : plural );
const _nx = ( single, plural, number ) => ( number === 1 ? single : plural );
const sprintf = formatSprintf;
const isRTL = jest.fn( () => false );

module.exports = {
	__,
	_x,
	_n,
	_nx,
	sprintf,
	isRTL,
};
