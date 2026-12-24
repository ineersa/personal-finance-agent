import { Controller } from '@hotwired/stimulus';

const NEAR_BOTTOM = 96;
const MAX_INPUT_HEIGHT = 160;

export default class extends Controller {
    static targets = ['scroll', 'jump', 'input', 'error'];
    inputRevision = 0;
    following = true;
    summaries = new Set();

    connect() {
        this.resize = () => {
            this.element.style.setProperty('--chat-height', `${Math.max(240, window.innerHeight - this.element.getBoundingClientRect().top - 28)}px`);
            this.resizeInput();
        };
        window.addEventListener('resize', this.resize);
        this.resize();
        if (!this.hasScrollTarget) return;
        this.observer = new MutationObserver(() => {
            this.scrollTarget.querySelectorAll('.chat-tool[id]').forEach(details => {
                details.open = this.summaries.has(details.id);
            });
            if (this.following) this.jumpToLatest();
            else if (this.hasJumpTarget) this.jumpTarget.hidden = false;
        });
        this.observer.observe(this.scrollTarget, { childList: true, subtree: true });
        this.jumpToLatest();
    }

    disconnect() {
        window.removeEventListener('resize', this.resize);
        this.observer?.disconnect();
    }

    resizeInput(event) {
        if (event?.type === 'input') ++this.inputRevision;
        if (!this.hasInputTarget) return;
        this.inputTarget.style.height = 'auto';
        this.inputTarget.style.height = `${Math.min(this.inputTarget.scrollHeight, MAX_INPUT_HEIGHT)}px`;
    }

    submissionStarted() {
        this.submittedRevision = this.inputRevision;
        this.errorTarget.textContent = '';
    }

    submissionFinished(event) {
        // A delayed HTTP acknowledgement cannot erase a later edited draft.
        if (event.detail.success && this.submittedRevision === this.inputRevision) {
            this.inputTarget.value = '';
            this.resizeInput();
        }
    }

    handleKey(event) {
        if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return;
        event.preventDefault();
        const send = this.inputTarget.form.querySelector('[data-chat-send]');
        if ((this.inputTarget.value.trim() || !this.inputTarget.required) && send && !send.disabled && send.type === 'submit') this.inputTarget.form.requestSubmit(send);
    }

    trackScroll() {
        const scroll = this.scrollTarget;
        this.following = scroll.scrollHeight - scroll.scrollTop - scroll.clientHeight < NEAR_BOTTOM;
        if (this.hasJumpTarget) this.jumpTarget.hidden = this.following;
    }

    jumpToLatest() {
        this.scrollTarget.scrollTop = this.scrollTarget.scrollHeight;
        this.following = true;
        if (this.hasJumpTarget) this.jumpTarget.hidden = true;
    }

    rememberSummary(event) {
        if (!(event.target instanceof HTMLDetailsElement) || !event.target.classList.contains('chat-tool') || !this.element.contains(event.target)) return;
        if (event.target.open) this.summaries.add(event.target.id);
        else this.summaries.delete(event.target.id);
    }
}
