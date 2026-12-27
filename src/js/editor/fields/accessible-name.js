export const getAccessibleLabel = ( value, fallback = '' ) =>
	String( value || fallback )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

const humanizeFieldKey = ( fieldKey ) =>
	String( fieldKey || '' )
		.replace( /[-_]+/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

export const getAccessibleFieldName = ( label, fieldKey, fallback = '' ) =>
	getAccessibleLabel( label ) ||
	humanizeFieldKey( fieldKey ) ||
	getAccessibleLabel( fallback );
