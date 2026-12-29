const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );
const dsTokenFallbacks =
	// eslint-disable-next-line import/no-extraneous-dependencies -- Bundled by @wordpress/scripts.
	require( '@wordpress/theme-build-tools/postcss-plugins/postcss-ds-token-fallbacks' ).default;

// Preserve `/* rtl:... */` directives through cssnano so RtlCssPlugin sees
// them when emitting `*-rtl.css`. All other comments are still stripped.
const discardNonRtlComments = () => ( {
	postcssPlugin: 'pwforms-discard-non-rtl-comments',
	Comment( comment ) {
		if ( ! /^!?rtl:/i.test( comment.text.trim() ) ) {
			comment.remove();
		}
	},
} );
discardNonRtlComments.postcss = true;

const patchCssnano = ( plugin ) => {
	if ( ! Array.isArray( plugin?.plugins ) ) {
		return plugin;
	}
	return {
		...plugin,
		plugins: plugin.plugins.map( ( subPlugin ) =>
			subPlugin?.postcssPlugin === 'postcss-discard-comments'
				? discardNonRtlComments()
				: subPlugin
		),
	};
};

const withFormsPostCss = ( rules ) =>
	( rules || [] ).map( ( rule ) => {
		if ( ! Array.isArray( rule?.use ) ) {
			return rule;
		}
		return {
			...rule,
			use: rule.use.map( ( loader ) => {
				const plugins = loader?.options?.postcssOptions?.plugins;
				if ( ! Array.isArray( plugins ) ) {
					return loader;
				}
				return {
					...loader,
					options: {
						...loader.options,
						postcssOptions: {
							...loader.options.postcssOptions,
							plugins: [
								dsTokenFallbacks,
								...plugins.map( patchCssnano ),
							],
						},
					},
				};
			} ),
		};
	} );

const sharedModule = {
	...defaultConfig.module,
	rules: withFormsPostCss( defaultConfig.module?.rules ),
};

// Classic WordPress script for the block editor (depends on wp-* globals).
const editorConfig = {
	...defaultConfig,
	name: 'editor-script',
	entry: {
		'editor/index': path.resolve( __dirname, 'src/js/editor/index.js' ),
	},
	module: sharedModule,
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		clean: false,
	},
};

const cloneFrontendPlugins = ( plugins = [] ) =>
	plugins.flatMap( ( plugin ) => {
		const name = plugin?.constructor?.name;
		if ( name === 'DefinePlugin' ) {
			return [ new plugin.constructor( plugin.definitions ) ];
		}
		if (
			name === 'MiniCssExtractPlugin' ||
			name === 'DependencyExtractionWebpackPlugin'
		) {
			return [ new plugin.constructor( plugin.options ) ];
		}
		if ( name === 'RtlCssPlugin' ) {
			return [ new plugin.constructor() ];
		}
		return [];
	} );

// Native ESM Script Module for the frontend (zero @wordpress/* runtime deps).
// Clones MiniCssExtractPlugin + RtlCssPlugin + DependencyExtractionWebpackPlugin
// so editor-script and frontend-module never share mutable plugin instances,
// while build/frontend/style-index.css and style-index-rtl.css still emit.
const frontendConfig = {
	...defaultConfig,
	name: 'frontend-module',
	entry: {
		'frontend/index': path.resolve( __dirname, 'src/js/frontend/index.js' ),
	},
	module: sharedModule,
	experiments: {
		...defaultConfig.experiments,
		outputModule: true,
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		clean: false,
		module: true,
		chunkFormat: 'module',
		environment: {
			...defaultConfig.output?.environment,
			module: true,
		},
		library: {
			...defaultConfig.output?.library,
			type: 'module',
		},
	},
	plugins: cloneFrontendPlugins( defaultConfig.plugins ),
};

module.exports = [ editorConfig, frontendConfig ];
