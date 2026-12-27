// WordPress 7.2 still exposes these editor layout and segmented-control APIs
// under experimental aliases. Keep that compatibility surface isolated for one
// future migration.
export {
	__experimentalGrid as Grid,
	__experimentalHStack as HStack,
	__experimentalItem as Item,
	__experimentalItemGroup as ItemGroup,
	__experimentalText as Text,
	__experimentalToggleGroupControl as ToggleGroupControl,
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	__experimentalTruncate as Truncate,
	__experimentalVStack as VStack,
} from '@wordpress/components';
