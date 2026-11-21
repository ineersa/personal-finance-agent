import { Controller } from '@hotwired/stimulus';

const STATUS = Object.freeze({ pending: 'pending', running: 'running', completed: 'completed', failed: 'failed', cancelled: 'cancelled' });
const REFRESH_MILLISECONDS = 2000;
const TERMINAL_EVENT = 'terminal';
const STEERING_EVENT = 'steering';

export default class extends Controller {
    static targets = ['button', 'steer', 'hint'];
    static values = { conversation: String, statusUrl: String, stopUrl: String, token: String, steerUrl: String, steerToken: String };

    connect() {
        this.connected = true;
        this.refresh();
    }

    disconnect() {
        this.connected = false;
        clearTimeout(this.timer);
        this.request?.abort();
        this.steeringRequest?.abort();
    }

    buttonTargetConnected(button) {
        this.render(JSON.parse(button.dataset.chatControlState || 'null'));
    }

    submit(event) {
        if (this.busy) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        const input = event.target.querySelector('[data-chat-view-target="input"]');
        if (!input?.value.trim()) return;
        this.revision = (this.revision || 0) + 1;
        this.render({ turn: '', status: STATUS.pending, stopping: false });
    }

    acknowledged(event) {
        if (!event.detail.success) this.render(null);
        this.refresh();
    }

    async stop(event) {
        if (!this.busy) return;
        event.preventDefault();
        if (!this.state?.turn || this.stopping) return;
        this.stopping = this.state.turn;
        this.render({ ...this.state, stopping: true });
        try {
            const response = await fetch(this.stopUrlValue, {
                method: 'POST',
                body: new URLSearchParams({ conversation: this.conversationValue, turn: this.state.turn, _token: this.tokenValue }),
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error('Stop was not acknowledged.');
            if (this.connected) this.render(await response.json());
        } catch {
            if (!this.connected) return;
            this.stopping = null;
            this.render({ ...this.state, stopping: false });
            this.notice('Could not request Stop. Try again.');
        }
    }

    async steer() {
        const input = this.element.querySelector('[data-chat-view-target="input"]');
        const text = input?.value;
        if (!this.busy || !this.state?.turn || this.sendingSteering || this.pendingSteering || !text?.trim()) return;
        this.sendingSteering = true;
        this.steeringRequest = new AbortController();
        this.render(this.state);
        try {
            const response = await fetch(this.steerUrlValue, {
                method: 'POST',
                body: new URLSearchParams({ conversation: this.conversationValue, turn: this.state.turn, text, _token: this.steerTokenValue }),
                headers: { Accept: 'application/json' },
                signal: this.steeringRequest.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Steering was not acknowledged. Your draft is retained.');
            if (!this.connected) return;
            if (input.value === text) {
                input.value = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
            this.render({ ...this.state, steering: result });
        } catch (error) {
            if (this.connected && error.name !== 'AbortError') this.notice(error.message);
        } finally {
            this.sendingSteering = false;
            if (this.connected) {
                this.render(this.state);
                this.refresh();
            }
        }
    }

    async refresh() {
        if (!this.connected || !this.conversationValue || this.refreshing) return;
        clearTimeout(this.timer);
        this.refreshing = true;
        const revision = this.revision;
        this.request = new AbortController();
        try {
            const response = await fetch(this.statusUrlValue, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: this.request.signal });
            if (!response.ok) throw new Error('Status unavailable.');
            const state = await response.json();
            if (this.connected && revision === this.revision) this.render(state);
        } catch (error) {
            if (this.connected && error.name !== 'AbortError') this.notice('Unable to verify response status. Reconnect or reload to check it.');
        } finally {
            this.refreshing = false;
            if (this.connected && this.busy) this.timer = setTimeout(() => this.refresh(), REFRESH_MILLISECONDS);
        }
    }

    render(state) {
        const wasBusy = Boolean(this.busy);
        const previousTurn = this.busy ? this.state?.turn : null;
        this.state = state;
        this.busy = state && [STATUS.pending, STATUS.running].includes(state.status);
        if (!this.hasButtonTarget) return;
        const stopping = this.busy && (state.stopping || this.stopping === state.turn);
        this.buttonTarget.type = this.busy ? 'button' : 'submit';
        this.buttonTarget.disabled = Boolean(this.busy && (!state.turn || stopping));
        const label = this.busy ? (stopping ? 'Stopping…' : 'Stop') : 'Send message';
        this.buttonTarget.replaceChildren(document.createTextNode(`${label} `));
        const icon = document.createElement('span');
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = this.busy ? '■' : '↑';
        this.buttonTarget.append(icon);
        const instruction = state?.steering;
        this.pendingSteering = Boolean(instruction && !instruction.applied && !document.getElementById(`chat-steering-${instruction.id}`));
        this.renderSteering(instruction || this.unappliedSteering);
        if (this.hasSteerTarget) {
            this.steerTarget.hidden = !this.busy;
            this.steerTarget.disabled = Boolean(!state?.turn || stopping || this.sendingSteering || this.pendingSteering);
            this.steerTarget.textContent = 'Steer';
        }
        if (this.hasHintTarget) this.hintTarget.textContent = this.busy ? 'Steer after the next tool round · Shift+Enter for a new line' : 'Enter to send · Shift+Enter for a new line';
        if (!this.busy) {
            this.stopping = null;
            const waiting = this.element.querySelector('[data-chat-view-target="submission"]');
            if (waiting) waiting.hidden = true;
            const turn = state?.turn || previousTurn;
            if (turn) {
                const reply = document.getElementById(`chat-reply-${this.conversationValue}-${turn}`);
                reply?.querySelectorAll('[data-chat-response-active]').forEach(element => element.removeAttribute('data-chat-response-active'));
                if (!state || [STATUS.cancelled, STATUS.failed].includes(state.status)) {
                    const progress = document.getElementById(`chat-status-${this.conversationValue}-${turn}`);
                    if (progress) {
                        progress.removeAttribute('data-controller');
                        progress.textContent = !state ? 'Response status expired. Check saved replies.' : (state.status === STATUS.cancelled ? 'Stopped' : 'Failed');
                    }
                }
            }
        }
        if (this.connected && this.busy && !this.refreshing) {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.refresh(), REFRESH_MILLISECONDS);
        }
        if (wasBusy && !this.busy) this.dispatch(TERMINAL_EVENT);
    }

    renderSteering(instruction) {
        const queued = this.element.querySelector('[data-steering-queued]');
        if (!instruction || instruction.applied || document.getElementById(`chat-steering-${instruction.id}`)) {
            queued?.remove();
            this.unappliedSteering = null;
            if (instruction?.applied && !document.getElementById(`chat-steering-${instruction.id}`) && this.syncedSteering !== instruction.id) {
                this.syncedSteering = instruction.id;
                this.dispatch(STEERING_EVENT);
            }
            return;
        }
        this.unappliedSteering = { ...instruction, turn: instruction.turn || this.state?.turn };
        const active = this.busy && this.unappliedSteering.turn === this.state?.turn;
        const input = this.element.querySelector('[data-chat-view-target="input"]');
        if (!active && this.restoredSteering === instruction.id) {
            queued?.remove();
            return;
        }
        if (!active && input && !input.value.trim()) {
            this.restoreSteering();
            queued?.remove();
            return;
        }
        const reply = document.getElementById(`chat-reply-${this.conversationValue}-${this.unappliedSteering.turn}`);
        const container = reply || this.element.querySelector('[data-controller~="chat-model"]');
        if (!container) return;
        const quote = queued || document.createElement('blockquote');
        quote.dataset.steeringQueued = instruction.id;
        quote.className = 'chat-steering-queued';
        const label = document.createElement('small');
        label.textContent = active ? 'Queued for the next tool round' : 'Not sent';
        const text = document.createElement('p');
        text.textContent = instruction.text;
        quote.replaceChildren(label, text);
        if (!active) {
            const restore = document.createElement('button');
            restore.type = 'button';
            restore.textContent = 'Add to draft';
            restore.dataset.action = 'chat-control#restoreSteering';
            quote.append(restore);
        }
        container.append(quote);
    }

    restoreSteering() {
        const input = this.element.querySelector('[data-chat-view-target="input"]');
        const instruction = this.unappliedSteering;
        if (!input || !instruction) return;
        input.value = input.value ? `${input.value}\n\n${instruction.text}` : instruction.text;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        this.restoredSteering = instruction.id;
        this.element.querySelector('[data-steering-queued]')?.remove();
    }

    notice(message) {
        const error = this.element.querySelector('[data-chat-view-target="error"]');
        if (error) error.textContent = message;
    }
}
