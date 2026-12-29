const cleanText = ( value, pattern ) =>
	String( value || '' )
		.replace( pattern, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

export const getAccessibleLabel = ( value, fallback = '' ) =>
	cleanText( value || fallback, /<[^>]*>/g );

export const getAccessibleFieldName = ( label, fieldKey, fallback = '' ) =>
	getAccessibleLabel( label ) ||
	cleanText( fieldKey, /[-_]+/g ) ||
	getAccessibleLabel( fallback );
