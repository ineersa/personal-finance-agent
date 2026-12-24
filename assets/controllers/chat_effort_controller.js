import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['effort', 'fallback', 'slider', 'enhanced', 'current', 'steps', 'menu', 'selected'];

    connect() {
        const options = Array.from(this.effortTarget.options);
        this.sliderTarget.max = options.length - 1;
        this.sliderTarget.value = this.effortTarget.selectedIndex;
        this.stepsTarget.replaceChildren(...options.map((option, index) => {
            const step = document.createElement('span');
            step.textContent = this.label(option);
            step.style.left = `${index / (options.length - 1) * 100}%`;
            step.style.color = option.dataset.color;
            return step;
        }));
        this.element.style.setProperty('--chat-reasoning-gradient', `linear-gradient(to right, ${options.map(option => option.dataset.color).join(', ')})`);
        this.slide();
        this.fallbackTarget.hidden = true;
        this.enhancedTarget.hidden = false;
    }

    disconnect() {
        this.fallbackTarget.hidden = false;
        this.enhancedTarget.hidden = true;
        this.menuTarget.open = false;
    }

    close(event) {
        if (!this.menuTarget.open) return;
        this.menuTarget.open = false;
        this.menuTarget.querySelector('summary').focus();
        event.stopPropagation();
    }

    dismiss(event) {
        if (!this.menuTarget.contains(event.target)) this.menuTarget.open = false;
    }

    slide() {
        const index = Number(this.sliderTarget.value);
        const option = this.effortTarget.options[index];
        this.effortTarget.value = option.value;
        const label = this.label(option);
        this.currentTarget.textContent = label;
        this.element.style.setProperty('--chat-reasoning-color', option.dataset.color);
        this.selectedTarget.setAttribute('aria-label', `${this.selectedTarget.textContent}, reasoning: ${label}`);
        this.selectedTarget.title = `Reasoning: ${label}`;
        this.sliderTarget.setAttribute('aria-valuetext', label);
        Array.from(this.stepsTarget.children).forEach((step, position) => step.classList.toggle('is-current', position === index));
    }

    label(option) {
        return option.textContent.replace(/([a-z])([A-Z])/g, '$1 $2');
    }
}
