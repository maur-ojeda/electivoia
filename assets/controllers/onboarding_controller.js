import { Controller } from '@hotwired/stimulus';

// First-visit welcome and, later, the interests editor. The welcome stops opening
// by itself once dismissed on this device.
export default class extends Controller {
    static targets = ['dialog', 'step', 'save'];
    static values = { key: String, welcome: Boolean, editing: Boolean };

    connect() {
        if (this.editingValue) {
            this.edit();
        } else if (this.welcomeValue && !localStorage.getItem(this.keyValue)) {
            this.open();
        }
    }

    open() {
        this.go(0);
        this.dialogTarget.showModal();
    }

    edit() {
        this.go(1);
        this.dialogTarget.showModal();
    }

    next() {
        this.go(1);
    }

    later() {
        this.dialogTarget.close();
    }

    // Also covers the Escape key.
    remember() {
        localStorage.setItem(this.keyValue, '1');
    }

    choose() {
        this.saveTarget.disabled = !this.dialogTarget.querySelector('input[type="checkbox"]:checked');
    }

    go(index) {
        this.stepTargets.forEach((step, i) => { step.hidden = i !== index; });
    }
}
