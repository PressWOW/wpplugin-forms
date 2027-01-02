// WordPress 7.2 exposes block-support style hooks for skip-serialization
// controls under experimental aliases. Keep that compatibility surface isolated
// for one future migration.
export {
	__experimentalGetSpacingClassesAndStyles as getSpacingClassesAndStyles,
	__experimentalUseBorderProps as useBorderProps,
	__experimentalUseColorProps as useColorProps,
} from '@wordpress/block-editor';
