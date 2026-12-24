import { Controller } from '@hotwired/stimulus';

// Statement files for the next message. They wait in the form's own file input and are uploaded with the message.
// Dropped images are left to other controllers. The server checks everything again.
export default class extends Controller {
    static targets = ['input', 'list', 'text', 'notice'];
    static values = { types: Array, maxBytes: Number, maxFiles: Number };
    files = [];
    sending = [];

    connect() {
        // A browser can restore the input after a reload.
        if (this.hasInputTarget) this.show();
    }

    browse() {
        this.inputTarget.click();
    }

    choose() {
        this.add(Array.from(this.inputTarget.files));
    }

    dragOver(event) {
        if (!this.hasInputTarget || !event.dataTransfer.types.includes('Files')) return;
        event.preventDefault();
        this.element.classList.add('is-dropping');
    }

    dragLeave(event) {
        if (!this.element.contains(event.relatedTarget)) this.element.classList.remove('is-dropping');
    }

    drop(event) {
        if (!this.hasInputTarget || !event.dataTransfer.types.includes('Files')) return;
        event.preventDefault();
        this.element.classList.remove('is-dropping');
        const files = Array.from(event.dataTransfer.files).filter(file => !file.type.startsWith('image/'));
        if (files.length) this.add(files);
    }

    add(files) {
        const refused = [];
        for (const file of files) {
            if (this.files.some(known => known.name === file.name && known.size === file.size && known.lastModified === file.lastModified)) continue;
            const problem = this.problem(file);
            if (problem) refused.push(`${file.name}: ${problem}`);
            else this.files.push(file);
        }
        this.noticeTarget.textContent = refused.join(' ');
        this.show();
        this.textTarget.focus();
    }

    problem(file) {
        if (!this.typesValue.includes(file.name.split('.').pop().toLowerCase())) return `only ${this.typesValue.join(', ').toUpperCase()} files can be attached.`;
        if (file.size > this.maxBytesValue) return `larger than ${this.maxBytesValue / 1024 / 1024} MiB.`;
        if (!file.size) return 'the file is empty.';
        if (this.files.length >= this.maxFilesValue) return `at most ${this.maxFilesValue} files fit in a message.`;
        return '';
    }

    remove(event) {
        this.files.splice(Number(event.params.index), 1);
        this.show();
        this.textTarget.focus();
    }

    submissionStarted() {
        this.sending = [...this.files];
    }

    submissionFinished(event) {
        // A refused message keeps its files, and one attached meanwhile waits for the next message.
        if (!event.detail.success) return;
        this.files = this.files.filter(file => !this.sending.includes(file));
        this.show();
    }

    show() {
        const selection = new DataTransfer();
        this.files.forEach(file => selection.items.add(file));
        this.inputTarget.files = selection.files;
        this.textTarget.required = !this.files.length;
        this.listTarget.hidden = !this.files.length;
        this.listTarget.replaceChildren(...this.files.map((file, index) => {
            const item = document.createElement('li');
            const name = document.createElement('span');
            const remove = document.createElement('button');
            item.className = 'chat-file';
            name.textContent = file.name;
            remove.type = 'button';
            remove.textContent = '×';
            remove.setAttribute('aria-label', `Remove ${file.name}`);
            remove.dataset.action = `${this.identifier}#remove`;
            remove.setAttribute(`data-${this.identifier}-index-param`, index);
            item.append(name, remove);
            return item;
        }));
    }
}
