/**
 * PressWOW Forms editor composition root.
 *
 * @package
 */

import './editor.css';
import './extensions/form-columns';
import './conditions/block-visibility';
import './field-keys/persist-field-keys';
import './settings/action-reference-persistence';
import './validation/validation-persistence';
import './validation/register-user-reconciliation';
import './fields/text-fields';
import './fields/choice-fields';
import './fields/choice-option-persistence';
import './structure/form-structure-persistence';
import './blocks/form-embed';
import './blocks/page-buttons';

// Registers the Preferences-style form settings modal + slim document panel.
import './settings/FormSettingsModal';

// Public test seams retained at the editor entry boundary.
export { moveOption } from './fields/shared';
export { pwformsNavigation } from './blocks/form-embed';
export {
	FORM_BUTTONS_DEFAULT_TEMPLATE,
	PAGE_DEFAULT_TEMPLATE,
} from './blocks/page-buttons';
