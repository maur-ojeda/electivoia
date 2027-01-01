import { Controller } from '@hotwired/stimulus';

// Live countdown to the real enrollment deadline. The server renders the first
// values, so the page still reads correctly without JavaScript.
export default class extends Controller {
    static targets = ['days', 'hours', 'minutes', 'seconds'];
    static values = { end: Number };

    connect() {
        this.tick();
        // Already at zero on load: this clock runs ahead of the server's, and
        // reloading would loop until the server closes the period.
        if (this.endValue * 1000 > Date.now()) {
            this.timer = setInterval(() => this.tick(), 1000);
        }
    }

    disconnect() {
        clearInterval(this.timer);
    }

    tick() {
        const left = Math.max(0, this.endValue - Math.floor(Date.now() / 1000));
        this.show(this.daysTarget, Math.floor(left / 86400));
        this.show(this.hoursTarget, Math.floor(left / 3600) % 24);
        this.show(this.minutesTarget, Math.floor(left / 60) % 60);
        this.show(this.secondsTarget, left % 60);
        if (left === 0 && this.timer) {
            clearInterval(this.timer);
            window.location.reload();
        }
    }

    show(target, value) {
        const text = String(value).padStart(2, '0');
        if (target.textContent === text) {
            return;
        }
        target.textContent = text;
        if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            target.animate([{ transform: 'translateY(-45%)', opacity: 0 }, { transform: 'none', opacity: 1 }], { duration: 300, easing: 'ease-out' });
        }
    }
}
