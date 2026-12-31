import { startStimulusApp } from '@symfony/stimulus-bundle';

const app = startStimulusApp();

// Register local controllers manually
import CelebrateController from './controllers/celebrate_controller.js';
import ChatbotController from './controllers/chatbot_controller.js';
import ConfirmController from './controllers/confirm_controller.js';
import CountdownController from './controllers/countdown_controller.js';
import OnboardingController from './controllers/onboarding_controller.js';
import CsrfProtectionController from './controllers/csrf_protection_controller.js';
import DropdownController from './controllers/dropdown_controller.js';
import FlashController from './controllers/flash_controller.js';
import ResetFieldsController from './controllers/reset_fields_controller.js';

app.register('celebrate', CelebrateController);
app.register('chatbot', ChatbotController);
app.register('confirm', ConfirmController);
app.register('countdown', CountdownController);
app.register('onboarding', OnboardingController);
app.register('csrf-protection', CsrfProtectionController);
app.register('dropdown', DropdownController);
app.register('flash', FlashController);
app.register('reset-fields', ResetFieldsController);
