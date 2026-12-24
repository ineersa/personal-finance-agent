import { Controller } from '@hotwired/stimulus';

const PLACEHOLDER = /\[Image #(\d+)\]/g;
const TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
const WRONG_TYPE = 'only JPEG, PNG, GIF and WebP images can be added.';
// The first bytes of a file as Latin-1 text. The server checks the content again.
const SIGNATURES = [/^\xff\xd8\xff/, /^\x89PNG\r\n\x1a\n/, /^GIF8[79]a/, /^RIFF[^]{4}WEBP/];

// Images pasted or dropped into the message, as in Hatfield's terminal: the text holds a placeholder for each one, and
// only the images whose placeholder is still there are sent.
export default class extends Controller {
    static targets = ['input', 'previews', 'preview', 'notice'];
    static values = { next: Number, maxFiles: Number, maxBytes: Number, maxWidth: Number, maxHeight: Number };

    connect() {
        this.images = new Map();
        if (this.hasPreviewsTarget) this.previewsTarget.replaceChildren();
    }

    disconnect() {
        this.images.forEach(image => URL.revokeObjectURL(image.url));
    }

    paste(event) {
        // A copied table brings a picture of itself along, but its text is wanted. A copied file has its path as plain text only.
        if (['text/plain', 'text/html'].every(type => event.clipboardData.types.includes(type))) return;
        const files = [...event.clipboardData.files].filter(file => file.type.startsWith('image/'));
        if (!files.length) return;
        event.preventDefault();
        this.noticeTarget.textContent = '';
        this.add(files);
    }

    // The chat-files controller accepts the drop and takes the other files.
    drop(event) {
        const files = [...event.dataTransfer.files].filter(file => file.type.startsWith('image/'));
        if (!files.length || !this.hasInputTarget) return;
        // Otherwise the notice can be about the other files.
        if (files.length === event.dataTransfer.files.length) this.noticeTarget.textContent = '';
        this.add(files);
    }

    add(files) {
        for (const file of files) {
            const problem = this.problem(file);
            if (problem) {
                this.refuse(file, problem);
                continue;
            }
            // The placeholder comes before the slower check, so that Enter right after pasting still sends the image.
            const number = this.nextValue++;
            this.images.set(number, { file, url: URL.createObjectURL(file) });
            this.inputTarget.setRangeText(`[Image #${number}]`, this.inputTarget.selectionStart, this.inputTarget.selectionEnd, 'end');
            this.changed();
            this.contentProblem(file).then(problem => {
                if (!problem) return;
                this.refuse(file, problem);
                this.discard(number);
            });
        }
    }

    refuse(file, problem) {
        this.noticeTarget.append(` ${file.name}: ${problem}`);
    }

    remove({ params: { number } }) {
        this.discard(number);
    }

    discard(number) {
        this.inputTarget.value = this.inputTarget.value.replaceAll(`[Image #${number}]`, '');
        this.changed();
    }

    changed() {
        this.inputTarget.focus();
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // A browser can restore the text after a reload, but not its images.
    restored() {
        if (this.hasInputTarget) this.inputTarget.value = this.inputTarget.value.replace(PLACEHOLDER, (text, number) => number < this.nextValue ? text : '');
    }

    // Undoing a deletion brings the placeholder back, so an image without one is only hidden until the message is sent.
    show() {
        const used = this.used();
        this.previewsTarget.replaceChildren(...[...this.images].filter(([number]) => used.has(number)).map(([number, { url }]) => {
            const preview = this.previewTarget.content.firstElementChild.cloneNode(true);
            const label = `Image #${number}`;
            preview.querySelector('img').src = url;
            preview.querySelector('img').alt = label;
            preview.querySelector('span').textContent = label;
            const button = preview.querySelector('button');
            button.setAttribute('aria-label', `Remove ${label}`);
            button.dataset.chatImagesNumberParam = number;
            return preview;
        }));
        this.previewsTarget.hidden = !this.previewsTarget.childElementCount;
    }

    attach({ formData }) {
        this.sent = this.used();
        this.images.forEach(({ file }, number) => {
            if (this.sent.has(number)) formData.append(`images[${number}]`, file);
        });
    }

    submitted({ detail: { success } }) {
        if (!success) return;
        this.sent.forEach(number => {
            if (this.images.has(number)) URL.revokeObjectURL(this.images.get(number).url);
            this.images.delete(number);
        });
        this.show();
    }

    used() {
        return new Set([...this.inputTarget.value.matchAll(PLACEHOLDER)].map(match => Number(match[1])));
    }

    problem(file) {
        if (!TYPES.includes(file.type)) return WRONG_TYPE;
        if (file.size > this.maxBytesValue) return `larger than ${this.maxBytesValue / 1048576} MiB.`;
        const statements = this.inputTarget.form.querySelector('input[type="file"]').files.length;
        if (this.previewsTarget.childElementCount + statements >= this.maxFilesValue) return `at most ${this.maxFilesValue} files fit in a message.`;
        return '';
    }

    async contentProblem(file) {
        const start = String.fromCharCode(...new Uint8Array(await file.slice(0, 12).arrayBuffer()));
        if (!SIGNATURES.some(signature => signature.test(start))) return WRONG_TYPE;
        try {
            const bitmap = await createImageBitmap(file);
            const { width, height } = bitmap;
            bitmap.close();
            if (width > this.maxWidthValue || height > this.maxHeightValue) return `${width} × ${height} pixels, but at most ${this.maxWidthValue} × ${this.maxHeightValue} are possible.`;
        } catch {
            return 'the image is damaged and cannot be read.';
        }
        return '';
    }
}
