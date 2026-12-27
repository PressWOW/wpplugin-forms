/**
 * Responsive navigation for the form settings modal.
 *
 * Desktop uses a public-components implementation of automatic vertical tabs.
 * Narrow screens follow Core Preferences' Navigator and Card composition.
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

import { iconChevronLeft, iconChevronRight } from '../icons';
import {
	HStack,
	Item,
	ItemGroup,
	Text,
	Truncate,
} from '../compat/experimental-components';

const sectionId = ( section ) => `pwforms-settings-${ section.name }`;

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
	const activeSection = sections[ activeIndex ] || sections[ 0 ];

	useEffect( () => {
		if ( activeIndex >= sections.length ) {
			setActiveIndex( 0 );
		}
	}, [ activeIndex, sections.length ] );

	if ( ! activeSection ) {
		return null;
	}

	const selectAndFocus = ( index ) => {
		const nextIndex = ( index + sections.length ) % sections.length;
		setActiveIndex( nextIndex );
		tabRefs.current[ nextIndex ]?.focus();
	};

	const onTabKeyDown = ( event, index ) => {
		switch ( event.key ) {
			case 'ArrowDown':
				event.preventDefault();
				selectAndFocus( index + 1 );
				break;
			case 'ArrowUp':
				event.preventDefault();
				selectAndFocus( index - 1 );
				break;
			case 'Home':
				event.preventDefault();
				selectAndFocus( 0 );
				break;
			case 'End':
				event.preventDefault();
				selectAndFocus( sections.length - 1 );
				break;
			case 'Enter':
			case ' ':
				event.preventDefault();
				setActiveIndex( index );
				break;
			default:
				break;
		}
	};

	return (
		<div className="preferences__tabs pwforms-settings-modal__layout">
			<div
				className="preferences__tabs-tablist"
				role="tablist"
				aria-orientation="vertical"
			>
				{ sections.map( ( section, index ) => {
					const isActive = index === activeIndex;
					return (
						<Button
							key={ section.name }
							ref={ ( node ) => {
								tabRefs.current[ index ] = node;
							} }
							id={ `${ sectionId( section ) }-tab` }
							className="preferences__tabs-tab"
							role="tab"
							aria-controls={ `${ sectionId( section ) }-panel` }
							aria-selected={ isActive }
							tabIndex={ isActive ? 0 : -1 }
							onClick={ () => setActiveIndex( index ) }
							onKeyDown={ ( event ) =>
								onTabKeyDown( event, index )
							}
						>
							<span>{ section.tabLabel }</span>
							{ isActive && (
								<span
									className="pwforms-settings-modal__selected-icon"
									aria-hidden="true"
								>
									{ isRTL()
										? iconChevronLeft
										: iconChevronRight }
								</span>
							) }
						</Button>
					);
				} ) }
			</div>
			<div
				id={ `${ sectionId( activeSection ) }-panel` }
				className="preferences__tabs-tabpanel pwforms-settings-modal__detail"
				role="tabpanel"
				aria-labelledby={ `${ sectionId( activeSection ) }-tab` }
			>
				<SectionDetail section={ activeSection } />
			</div>
		</div>
	);
};

const MobileDetailScreen = ( { section, originatingButton } ) => {
	const backRef = useRef();

	useEffect( () => {
		backRef.current?.focus();
	}, [] );

	const restoreOriginFocus = () => {
		window.setTimeout( () => originatingButton.current?.focus(), 0 );
	};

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
					icon={ isRTL() ? iconChevronRight : iconChevronLeft }
					label={ __( 'Back', 'presswow-forms' ) }
					onClick={ restoreOriginFocus }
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
	const originatingButton = useRef();

	return (
		<Navigator
			initialPath="/"
			className="preferences__provider pwforms-settings-modal__navigator"
		>
			<Navigator.Screen path="/">
				<Card isBorderless size="small">
					<CardBody>
						<ItemGroup className="pwforms-settings-modal__categories">
							{ sections.map( ( section ) => (
								<Navigator.Button
									key={ section.name }
									path={ `/${ section.name }` }
									as={ Item }
									isAction
									className="pwforms-settings-modal__category"
									onClick={ ( event ) => {
										originatingButton.current =
											event.currentTarget;
									} }
								>
									<HStack justify="space-between">
										<FlexItem>
											<Truncate>
												{ section.tabLabel }
											</Truncate>
										</FlexItem>
										<FlexItem>
											<Icon
												icon={
													isRTL()
														? iconChevronLeft
														: iconChevronRight
												}
											/>
										</FlexItem>
									</HStack>
								</Navigator.Button>
							) ) }
						</ItemGroup>
					</CardBody>
				</Card>
			</Navigator.Screen>
			{ sections.map( ( section ) => (
				<Navigator.Screen
					key={ section.name }
					path={ `/${ section.name }` }
				>
					<MobileDetailScreen
						section={ section }
						originatingButton={ originatingButton }
					/>
				</Navigator.Screen>
			) ) }
		</Navigator>
	);
};

const SettingsNavigation = ( { sections } ) => {
	const isLargeViewport = useViewportMatch( 'medium' );

	return isLargeViewport ? (
		<DesktopSettingsNavigation sections={ sections } />
	) : (
		<MobileSettingsNavigation sections={ sections } />
	);
};

export {
	DesktopSettingsNavigation,
	MobileSettingsNavigation,
	SectionDetail,
	SettingsNavigation,
};
