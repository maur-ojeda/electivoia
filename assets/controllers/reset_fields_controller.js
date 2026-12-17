import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = { fields: { type: String, default: '' } };

    clear(event) {
        event.preventDefault();
        const form = this.element.closest('form');
        if (!form) {
            return;
        }

        this.fieldsValue
            .split(/\s+/)
            .filter(Boolean)
            .forEach((name) => {
                form.querySelectorAll(`[name="${name}"]`).forEach((field) => {
                    field.value = '';
                });
            });
    }
}
