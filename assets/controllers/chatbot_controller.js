import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'messages', 'widget', 'consent', 'consentBox', 'submit'];
    static values = { url: String, clearUrl: String };

    toggle() {
        this.widgetTarget.classList.toggle('hidden');
        if (!this.widgetTarget.classList.contains('hidden')) {
            this.inputTarget.focus();
        }
    }

    // Opens the assistant from the catalog, optionally with a starting question.
    ask(event) {
        this.widgetTarget.classList.remove('hidden');
        if (event.params.question) {
            this.inputTarget.value = event.params.question;
        }
        (this.consentTarget.checked ? this.inputTarget : this.consentTarget).focus();
    }

    editInterests() {
        window.dispatchEvent(new CustomEvent('intereses:editar'));
    }

    acceptConsent() {
        const accepted = this.consentTarget.checked;
        this.inputTarget.disabled = !accepted;
        this.submitTarget.disabled = !accepted;
        if (accepted) {
            this.consentBoxTarget.classList.add('hidden');
            this.inputTarget.focus();
        }
    }

    async send(event) {
        event.preventDefault();
        const message = this.inputTarget.value.trim();
        if (!message || !this.consentTarget.checked) return;

        this.inputTarget.value = '';
        this.addMessage(message, 'user');
        this._pendingMessage = message;
        this.setLoading(true);

        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 35000);

        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ message, consent: this.consentTarget.checked }),
                signal: controller.signal,
            });
            clearTimeout(timeoutId);
            const data = await response.json();
            this.addMessage(data.message || 'Error al obtener respuesta.', 'bot');
            this._pendingMessage = null;
        } catch (err) {
            clearTimeout(timeoutId);
            const isTimeout = err.name === 'AbortError';
            this.addRetryMessage(isTimeout
                ? 'El asistente tardó demasiado en responder. ¿Reintentamos?'
                : 'Error de conexión. ¿Reintentamos?'
            );
        } finally {
            this.setLoading(false);
        }
    }

    retry(event) {
        const message = this._pendingMessage;
        if (!message) return;
        this._pendingMessage = null;
        event.target.closest('.chat')?.remove();
        this.inputTarget.value = message;
        this.send(new Event('submit'));
    }

    addRetryMessage(text) {
        const div = document.createElement('div');
        div.className = 'chat chat-start mb-2';
        div.innerHTML = `<div class="chat-bubble chat-bubble-ghost text-sm">
            ${text}
            <button data-action="click->chatbot#retry" class="btn btn-xs btn-outline ml-2 mt-1">Reintentar</button>
        </div>`;
        this.messagesTarget.appendChild(div);
        this.messagesTarget.scrollTop = this.messagesTarget.scrollHeight;
    }

    async clearHistory() {
        await fetch(this.clearUrlValue, { method: 'POST' });
        this.messagesTarget.innerHTML = '';
    }

    addMessage(text, role) {
        const div = document.createElement('div');
        div.className = `chat ${role === 'user' ? 'chat-end' : 'chat-start'} mb-2`;
        const bubble = document.createElement('div');
        bubble.className = `chat-bubble ${role === 'user' ? 'chat-bubble-primary' : 'chat-bubble-ghost'} text-sm whitespace-pre-line`;
        // textContent: neither the user nor the AI reply can inject HTML.
        bubble.textContent = text;
        div.appendChild(bubble);
        this.messagesTarget.appendChild(div);
        this.messagesTarget.scrollTop = this.messagesTarget.scrollHeight;
    }

    setLoading(loading) {
        this.inputTarget.disabled = loading;
        this.widgetTarget.classList.toggle('al-pensando', loading);
    }
}
