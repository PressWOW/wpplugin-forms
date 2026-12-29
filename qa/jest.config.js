const shared = require( '../jest.config.js' );

module.exports = {
	...shared,
	rootDir: '..',
	moduleNameMapper: {
		'^@wordpress/(.+)$': [
			'<rootDir>/tests/js/__mocks__/@wordpress/$1.js',
			'@wordpress/$1',
		],
	},
	setupFilesAfterEnv: [
		...shared.setupFilesAfterEnv,
		'<rootDir>/tests/js/jest.setup.js',
	],
};
