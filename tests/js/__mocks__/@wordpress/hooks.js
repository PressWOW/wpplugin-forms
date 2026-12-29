const addFilter = jest.fn();
const applyFilters = jest.fn( ( _hook, value ) => value );
const removeFilter = jest.fn();
const addAction = jest.fn();
const doAction = jest.fn();

module.exports = {
	addFilter,
	applyFilters,
	removeFilter,
	addAction,
	doAction,
};
