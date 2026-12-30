import { startStimulusApp } from '@symfony/stimulus-bundle';

const app = startStimulusApp();

// Register local controllers manually
import ChatbotController from './controllers/chatbot_controller.js';
import ConfirmController from './controllers/confirm_controller.js';
import CsrfProtectionController from './controllers/csrf_protection_controller.js';
import DropdownController from './controllers/dropdown_controller.js';
import FlashController from './controllers/flash_controller.js';
import ResetFieldsController from './controllers/reset_fields_controller.js';

app.register('chatbot', ChatbotController);
app.register('confirm', ConfirmController);
app.register('csrf-protection', CsrfProtectionController);
app.register('dropdown', DropdownController);
app.register('flash', FlashController);
app.register('reset-fields', ResetFieldsController);
