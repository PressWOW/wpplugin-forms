<?php
/**
 * GENERATED FILE - DO NOT EDIT.
 * Source: block.json manifests under blocks
 * Regenerate with: scripts/generate-metadata-registries
 */

declare( strict_types=1 );

return array(
	'button'              => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/button',
		'title'       => 'Form Button',
		'description' => 'A form action button.',
		'category'    => 'pwforms',
		'parent'      => array(
			'pwforms/buttons',
		),
		'keywords'    => array(
			'form',
			'button',
			'submit',
			'reset',
			'next',
			'previous',
		),
		'textdomain'  => 'presswow-forms',
		'attributes'  => array(
			'text'   => array(
				'type'    => 'string',
				'default' => 'Submit',
				'role'    => 'content',
			),
			'action' => array(
				'type'    => 'string',
				'default' => 'submit',
			),
		),
		'supports'    => array(
			'html'                 => false,
			'className'            => true,
			'reusable'             => false,
			'color'                => array(
				'__experimentalSkipSerialization' => true,
				'gradients'                       => true,
				'__experimentalDefaultControls'   => array(
					'background' => true,
					'text'       => true,
				),
			),
			'spacing'              => array(
				'__experimentalSkipSerialization' => true,
				'padding'                         => array(
					'horizontal',
					'vertical',
				),
				'__experimentalDefaultControls'   => array(
					'padding' => true,
				),
			),
			'__experimentalBorder' => array(
				'color'                           => true,
				'radius'                          => true,
				'width'                           => true,
				'__experimentalSkipSerialization' => true,
				'__experimentalDefaultControls'   => array(
					'color'  => true,
					'radius' => true,
					'width'  => true,
				),
			),
		),
		'selectors'   => array(
			'root' => '.wp-block-button .wp-block-button__link',
		),
		'styles'      => array(
			array(
				'name'      => 'fill',
				'label'     => 'Fill',
				'isDefault' => true,
			),
			array(
				'name'  => 'outline',
				'label' => 'Outline',
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'text'   => 'Submit',
				'action' => 'submit',
			),
		),
		'editorStyle' => 'pwforms-editor',
		'style'       => array(
			'wp-block-button',
		),
	),
	'buttons'             => array(
		'$schema'       => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'    => 3,
		'name'          => 'pwforms/buttons',
		'title'         => 'Form Buttons',
		'description'   => 'Group form action buttons.',
		'category'      => 'pwforms',
		'keywords'      => array(
			'form',
			'buttons',
			'submit',
			'reset',
		),
		'textdomain'    => 'presswow-forms',
		'ancestor'      => array(
			'pwforms/page',
		),
		'allowedBlocks' => array(
			'pwforms/button',
		),
		'supports'      => array(
			'anchor'  => true,
			'html'    => false,
			'spacing' => array(
				'blockGap'                      => array(
					'horizontal',
					'vertical',
				),
				'margin'                        => array(
					'top',
					'bottom',
				),
				'__experimentalDefaultControls' => array(
					'blockGap' => true,
				),
			),
			'layout'  => array(
				'allowSwitching'  => false,
				'allowInheriting' => false,
				'default'         => array(
					'type' => 'flex',
				),
			),
		),
		'example'       => array(
			'viewportWidth' => 360,
			'innerBlocks'   => array(
				array(
					'name'       => 'pwforms/button',
					'attributes' => array(
						'text'   => 'Submit',
						'action' => 'submit',
					),
				),
			),
		),
		'editorStyle'   => 'pwforms-editor',
		'style'         => array(
			'wp-block-buttons',
			'wp-block-button',
		),
	),
	'dropdown'            => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/dropdown',
		'title'       => 'Dropdown',
		'description' => 'Single-choice form select menu.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'select',
			'dropdown',
		),
		'textdomain'  => 'presswow-forms',
		'ancestor'    => array(
			'pwforms/page',
		),
		'attributes'  => array(
			'fieldKey'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'label'               => array(
				'type'    => 'string',
				'default' => 'Choose one',
				'role'    => 'content',
			),
			'placeholder'         => array(
				'type'    => 'string',
				'default' => '',
				'role'    => 'content',
			),
			'showPlaceholder'     => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'defaultValue'        => array(
				'type'    => 'string',
				'default' => '',
			),
			'defaultMode'         => array(
				'type'    => 'string',
				'default' => 'option',
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'validationRules'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'options'             => array(
				'type'    => 'array',
				'default' => array(
					array(
						'value' => 'option-1',
						'label' => 'Option 1',
					),
					array(
						'value' => 'option-2',
						'label' => 'Option 2',
					),
				),
			),
		),
		'supports'    => array(
			'html'       => false,
			'reusable'   => false,
			'spacing'    => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
			'typography' => array(
				'fontSize'                      => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => false,
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label'   => 'Country',
				'options' => array(
					array(
						'value' => 'ch',
						'label' => 'Switzerland',
					),
					array(
						'value' => 'de',
						'label' => 'Germany',
					),
				),
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
	'form'                => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/form',
		'title'       => 'Form',
		'description' => 'Embed a PressWOW form.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'presswow',
			'email',
		),
		'textdomain'  => 'presswow-forms',
		'attributes'  => array(
			'formId'                => array(
				'type'    => 'integer',
				'default' => 0,
			),
			'embedId'               => array(
				'type'    => 'string',
				'default' => '',
			),
			'previewFirstPageOnly'  => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'contextPostId'         => array(
				'type'    => 'integer',
				'default' => 0,
			),
			'overrideLabelPosition' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'labelPosition'         => array(
				'type'    => 'string',
				'default' => 'left',
			),
			'overrideRedirect'      => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'redirectUrl'           => array(
				'type'    => 'string',
				'default' => '',
			),
			'overrideActions'       => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'actions'               => array(
				'type'    => 'array',
				'default' => array(),
			),
		),
		'supports'    => array(
			'anchor'  => true,
			'align'   => array(
				'wide',
				'full',
			),
			'html'    => false,
			'spacing' => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'formId' => 0,
			),
		),
		'editorStyle' => array(
			'pwforms-editor',
			'pwforms-frontend',
		),
		'style'       => 'pwforms-frontend',
	),
	'multiple-checkboxes' => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/multiple-checkboxes',
		'title'       => 'Multiple Checkboxes',
		'description' => 'Multiple form checkbox options.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'checkboxes',
			'options',
		),
		'textdomain'  => 'presswow-forms',
		'ancestor'    => array(
			'pwforms/page',
		),
		'attributes'  => array(
			'fieldKey'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'label'               => array(
				'type'    => 'string',
				'default' => 'Options',
				'role'    => 'content',
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'validationRules'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'options'             => array(
				'type'    => 'array',
				'default' => array(
					array(
						'value'          => 'option-1',
						'label'          => 'Option 1',
						'defaultChecked' => false,
					),
				),
			),
		),
		'supports'    => array(
			'html'       => false,
			'reusable'   => false,
			'spacing'    => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
			'typography' => array(
				'fontSize'                      => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => false,
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label'   => 'Topics',
				'options' => array(
					array(
						'value'          => 'strategy',
						'label'          => 'Strategy',
						'defaultChecked' => false,
					),
					array(
						'value'          => 'design',
						'label'          => 'Design',
						'defaultChecked' => false,
					),
				),
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
	'page'                => array(
		'$schema'         => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'      => 3,
		'name'            => 'pwforms/page',
		'title'           => 'Form Page',
		'description'     => 'A container for one step of a multi-page form.',
		'category'        => 'pwforms',
		'keywords'        => array(
			'form',
			'page',
			'step',
			'multi-step',
		),
		'textdomain'      => 'presswow-forms',
		'render'          => 'file:./page.php',
		'allowedBlocks'   => array(
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
			'pwforms/buttons',
			'core/paragraph',
			'core/heading',
			'core/image',
			'core/list',
			'core/list-item',
			'core/quote',
			'core/separator',
			'core/spacer',
			'core/columns',
			'core/column',
			'core/group',
		),
		'attributes'      => array(
			'pageIndex'           => array(
				'type'    => 'number',
				'default' => 0,
			),
			'pageKey'             => array(
				'type'    => 'string',
				'default' => '',
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'branchingRules'      => array(
				'type'    => 'array',
				'default' => array(),
			),
		),
		'providesContext' => array(
			'pwforms/pageIndex' => 'pageIndex',
		),
		'supports'        => array(
			'anchor'      => false,
			'align'       => false,
			'html'        => false,
			'reusable'    => false,
			'lock'        => false,
			'inserter'    => true,
			'innerBlocks' => true,
		),
		'example'         => array(
			'viewportWidth' => 480,
			'innerBlocks'   => array(
				array(
					'name'       => 'pwforms/textfield',
					'attributes' => array(
						'label' => 'Name',
					),
				),
			),
		),
		'editorStyle'     => 'pwforms-editor',
		'style'           => 'file:./page.css',
	),
	'radio-buttons'       => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/radio-buttons',
		'title'       => 'Radio Buttons',
		'description' => 'Single-choice form radio options.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'radio',
			'options',
		),
		'textdomain'  => 'presswow-forms',
		'ancestor'    => array(
			'pwforms/page',
		),
		'attributes'  => array(
			'fieldKey'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'label'               => array(
				'type'    => 'string',
				'default' => 'Choose one',
				'role'    => 'content',
			),
			'defaultValue'        => array(
				'type'    => 'string',
				'default' => '',
			),
			'defaultMode'         => array(
				'type'    => 'string',
				'default' => 'option',
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'validationRules'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'options'             => array(
				'type'    => 'array',
				'default' => array(
					array(
						'value' => 'option-1',
						'label' => 'Option 1',
					),
					array(
						'value' => 'option-2',
						'label' => 'Option 2',
					),
				),
			),
		),
		'supports'    => array(
			'html'       => false,
			'reusable'   => false,
			'spacing'    => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
			'typography' => array(
				'fontSize'                      => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => false,
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label'   => 'Plan',
				'options' => array(
					array(
						'value' => 'basic',
						'label' => 'Basic',
					),
					array(
						'value' => 'pro',
						'label' => 'Pro',
					),
				),
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
	'single-checkbox'     => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/single-checkbox',
		'title'       => 'Single Checkbox',
		'description' => 'Single form checkbox.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'checkbox',
			'terms',
		),
		'textdomain'  => 'presswow-forms',
		'ancestor'    => array(
			'pwforms/page',
		),
		'attributes'  => array(
			'fieldKey'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'value'               => array(
				'type'    => 'string',
				'default' => 'yes',
			),
			'label'               => array(
				'type'    => 'string',
				'default' => 'I agree',
				'role'    => 'content',
			),
			'defaultChecked'      => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'validationRules'     => array(
				'type'    => 'array',
				'default' => array(),
			),
		),
		'supports'    => array(
			'html'       => false,
			'reusable'   => false,
			'spacing'    => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
			'typography' => array(
				'fontSize'                      => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => false,
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label' => 'I agree to the terms',
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
	'submit-button'       => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/submit-button',
		'title'       => 'Submit Button',
		'description' => 'Form submit button.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'submit',
			'button',
		),
		'textdomain'  => 'presswow-forms',
		'attributes'  => array(
			'label' => array(
				'type'    => 'string',
				'default' => 'Submit',
				'role'    => 'content',
			),
		),
		'supports'    => array(
			'html'     => false,
			'inserter' => false,
			'reusable' => false,
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label' => 'Submit',
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
	'textarea'            => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/textarea',
		'title'       => 'Textarea',
		'description' => 'Multi-line form text input.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'textarea',
			'message',
		),
		'textdomain'  => 'presswow-forms',
		'ancestor'    => array(
			'pwforms/page',
		),
		'attributes'  => array(
			'fieldKey'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'label'               => array(
				'type'    => 'string',
				'default' => 'Message',
				'role'    => 'content',
			),
			'placeholder'         => array(
				'type'    => 'string',
				'default' => '',
				'role'    => 'content',
			),
			'defaultValue'        => array(
				'type'    => 'string',
				'default' => '',
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'validationRules'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'semanticPurpose'     => array(
				'type'    => 'string',
				'enum'    => array(
					'',
					'inherit',
					'none',
					'message',
				),
				'default' => '',
			),
		),
		'supports'    => array(
			'html'       => false,
			'reusable'   => false,
			'spacing'    => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
			'typography' => array(
				'fontSize'                      => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => false,
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label'       => 'Message',
				'placeholder' => 'How can we help?',
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
	'textfield'           => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'pwforms/textfield',
		'title'       => 'Textfield',
		'description' => 'Single-line form text input.',
		'category'    => 'pwforms',
		'keywords'    => array(
			'form',
			'input',
			'text',
		),
		'textdomain'  => 'presswow-forms',
		'ancestor'    => array(
			'pwforms/page',
		),
		'attributes'  => array(
			'fieldKey'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'label'               => array(
				'type'    => 'string',
				'default' => 'Text',
				'role'    => 'content',
			),
			'placeholder'         => array(
				'type'    => 'string',
				'default' => '',
				'role'    => 'content',
			),
			'defaultValue'        => array(
				'type'    => 'string',
				'default' => '',
			),
			'visibilityCondition' => array(
				'type'    => 'string',
				'default' => '',
			),
			'validationRules'     => array(
				'type'    => 'array',
				'default' => array(),
			),
			'inputType'           => array(
				'type'    => 'string',
				'default' => 'text',
			),
			'semanticPurpose'     => array(
				'type'    => 'string',
				'enum'    => array(
					'',
					'inherit',
					'none',
					'name',
					'email',
					'organization',
					'tel',
					'url',
					'message',
				),
				'default' => '',
			),
			'autocomplete'        => array(
				'type'    => 'string',
				'enum'    => array(
					'current-password',
					'new-password',
					'off',
				),
				'default' => 'off',
			),
			'formatPattern'       => array(
				'type'    => 'string',
				'default' => '',
			),
			'decimalPlaces'       => array(
				'type'    => 'number',
				'default' => 2,
				'minimum' => 0,
				'maximum' => 15,
			),
			'decimalSeparator'    => array(
				'type'    => 'string',
				'default' => '.',
			),
			'groupingSeparator'   => array(
				'type'    => 'string',
				'default' => '',
			),
			'currencySymbol'      => array(
				'type'    => 'string',
				'default' => '',
			),
			'currencyPosition'    => array(
				'type'    => 'string',
				'default' => 'left',
			),
		),
		'supports'    => array(
			'html'       => false,
			'reusable'   => false,
			'spacing'    => array(
				'margin' => array(
					'top',
					'bottom',
				),
			),
			'typography' => array(
				'fontSize'                      => true,
				'__experimentalDefaultControls' => array(
					'fontSize' => false,
				),
			),
		),
		'example'     => array(
			'viewportWidth' => 360,
			'attributes'    => array(
				'label'       => 'Email',
				'placeholder' => 'you@example.com',
				'inputType'   => 'email',
			),
		),
		'editorStyle' => 'pwforms-editor',
	),
);
