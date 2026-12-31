import { Controller } from '@hotwired/stimulus';

// Runs once on the card the student has just enrolled in.
export default class extends Controller {
    connect() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        this.element.scrollIntoView({ block: 'center' });
        const { x, y, width, height } = this.element.getBoundingClientRect();
        const colors = ['#5a41d8', '#7ed3a9', '#d3c8f6', '#ff9d80'];
        for (let i = 0; i < 36; i++) {
            const piece = document.createElement('i');
            piece.className = 'al-confeti';
            piece.style.cssText = `left:${x + width / 2}px;top:${y + height - 40}px;background:${colors[i % colors.length]}`;
            document.body.append(piece);
            const dx = (Math.random() - 0.5) * 360;
            const dy = -90 - Math.random() * 170;
            piece.animate([
                { transform: 'none', opacity: 1 },
                { transform: `translate(${dx * 0.7}px, ${dy}px) rotate(220deg)`, opacity: 1, offset: 0.45 },
                { transform: `translate(${dx}px, ${dy + 260}px) rotate(460deg)`, opacity: 0 },
            ], { duration: 1300, easing: 'cubic-bezier(.2,.6,.4,1)' }).onfinish = () => piece.remove();
        }
    }
}
