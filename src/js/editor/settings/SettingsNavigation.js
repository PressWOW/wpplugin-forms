/**
 * Responsive navigation for the form settings modal.
 *
 * @package
 */

import {
	Button,
	Card,
	CardBody,
	CardHeader,
	FlexItem,
	Icon,
	Navigator,
} from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, isRTL } from '@wordpress/i18n';

import {
	HStack,
	Item,
	ItemGroup,
	Text,
	Truncate,
} from '../compat/experimental-components';
import { iconChevronLeft, iconChevronRight } from '../icons';

const sectionId = ( s ) => `pwforms-settings-${ s.name }`;
const chevron = ( back = false ) =>
	isRTL() !== back ? iconChevronLeft : iconChevronRight;

const SectionDetail = ( { section } ) => (
	<fieldset className="preferences-modal__section">
		<legend className="preferences-modal__section-legend">
			<h2 className="preferences-modal__section-title">
				{ section.title }
			</h2>
			{ section.description && (
				<p className="preferences-modal__section-description">
					{ section.description }
				</p>
			) }
		</legend>
		<div className="preferences-modal__section-content">
			{ section.content }
		</div>
	</fieldset>
);

const DesktopSettingsNavigation = ( { sections } ) => {
	const [ activeIndex, setActiveIndex ] = useState( 0 );
	const tabRefs = useRef( [] );
	const active = sections[ activeIndex ] || sections[ 0 ];

	useEffect( () => {
		if ( activeIndex >= sections.length ) {
			setActiveIndex( 0 );
		}
	}, [ activeIndex, sections.length ] );

	if ( ! active ) {
		return null;
	}

	const onKeyDown = ( e, index ) => {
		const target = {
			ArrowDown: index + 1,
			ArrowUp: index - 1,
			Home: 0,
			End: sections.length - 1,
		}[ e.key ];
		if ( target !== undefined ) {
			e.preventDefault();
			const next = ( target + sections.length ) % sections.length;
			setActiveIndex( next );
			tabRefs.current[ next ]?.focus();
		} else if ( e.key === 'Enter' || e.key === ' ' ) {
			e.preventDefault();
			setActiveIndex( index );
		}
	};

	const activeId = sectionId( active );

	return (
		<div className="preferences__tabs pwforms-settings-modal__layout">
			<div
				className="preferences__tabs-tablist"
				role="tablist"
				aria-orientation="vertical"
			>
				{ sections.map( ( s, i ) => {
					const selected = i === activeIndex;
					const id = sectionId( s );
					return (
						<Button
							key={ s.name }
							ref={ ( n ) => {
								tabRefs.current[ i ] = n;
							} }
							id={ `${ id }-tab` }
							data-pwforms-settings-section={ s.name }
							className="preferences__tabs-tab"
							role="tab"
							aria-controls={ `${ id }-panel` }
							aria-selected={ selected }
							tabIndex={ selected ? 0 : -1 }
							onClick={ () => setActiveIndex( i ) }
							onKeyDown={ ( e ) => onKeyDown( e, i ) }
						>
							<span>{ s.tabLabel }</span>
							{ selected && (
								<span
									className="pwforms-settings-modal__selected-icon"
									aria-hidden="true"
								>
									{ chevron() }
								</span>
							) }
						</Button>
					);
				} ) }
			</div>
			<div
				id={ `${ activeId }-panel` }
				className="preferences__tabs-tabpanel pwforms-settings-modal__detail"
				role="tabpanel"
				aria-labelledby={ `${ activeId }-tab` }
			>
				<SectionDetail section={ active } />
			</div>
		</div>
	);
};

const MobileDetailScreen = ( { section, originRef } ) => {
	const backRef = useRef();
	useEffect( () => {
		backRef.current?.focus();
	}, [] );

	return (
		<Card isBorderless size="large">
			<CardHeader
				isBorderless={ false }
				justify="left"
				size="small"
				gap="6"
				as="div"
			>
				<Navigator.BackButton
					ref={ backRef }
					as={ Button }
					className="pwforms-settings-modal__back"
					icon={ chevron( true ) }
					label={ __( 'Back', 'presswow-forms' ) }
					onClick={ () =>
						window.setTimeout( () => originRef.current?.focus(), 0 )
					}
				/>
				<Text size="16">{ section.tabLabel }</Text>
			</CardHeader>
			<CardBody className="pwforms-settings-modal__mobile-body">
				<SectionDetail section={ section } />
			</CardBody>
		</Card>
	);
};

const MobileSettingsNavigation = ( { sections } ) => {
	const originRef = useRef();
	return (
		<Navigator
			initialPath="/"
			className="preferences__provider pwforms-settings-modal__navigator"
		>
			<Navigator.Screen path="/">
				<Card isBorderless size="small">
					<CardBody>
						<ItemGroup className="pwforms-settings-modal__categories">
							{ sections.map( ( s ) => (
								<Navigator.Button
									key={ s.name }
									path={ `/${ s.name }` }
									data-pwforms-settings-section={ s.name }
									as={ Item }
									isAction
									className="pwforms-settings-modal__category"
									onClick={ ( e ) => {
										originRef.current = e.currentTarget;
									} }
								>
									<HStack justify="space-between">
										<FlexItem>
											<Truncate>{ s.tabLabel }</Truncate>
										</FlexItem>
										<FlexItem>
											<Icon icon={ chevron() } />
										</FlexItem>
									</HStack>
								</Navigator.Button>
							) ) }
						</ItemGroup>
					</CardBody>
				</Card>
			</Navigator.Screen>
			{ sections.map( ( s ) => (
				<Navigator.Screen key={ s.name } path={ `/${ s.name }` }>
					<MobileDetailScreen section={ s } originRef={ originRef } />
				</Navigator.Screen>
			) ) }
		</Navigator>
	);
};

const SettingsNavigation = ( { sections } ) =>
	useViewportMatch( 'medium' ) ? (
		<DesktopSettingsNavigation sections={ sections } />
	) : (
		<MobileSettingsNavigation sections={ sections } />
	);

export {
	DesktopSettingsNavigation,
	MobileSettingsNavigation,
	SectionDetail,
	SettingsNavigation,
};
