import { Controller } from '@hotwired/stimulus';

const PLACEHOLDER = /\[Image #(\d+)\]/g;
// The first bytes of a file as Latin-1 text. The server checks the content again.
const SIGNATURES = [/^\xff\xd8\xff/, /^\x89PNG\r\n\x1a\n/, /^GIF8[79]a/, /^RIFF[^]{4}WEBP/];

// Images pasted or dropped into the message, as in Hatfield's terminal: the text holds a placeholder for each one, and
// only the images whose placeholder is still there are sent.
export default class extends Controller {
    static targets = ['input', 'previews', 'preview', 'notice'];
    static values = { next: Number, maxBytes: Number, maxWidth: Number, maxHeight: Number };

    connect() {
        this.images = new Map();
        if (this.hasPreviewsTarget) this.previewsTarget.replaceChildren();
    }

    disconnect() {
        this.images.forEach(image => URL.revokeObjectURL(image.url));
    }

    paste(event) {
        // A copied table can bring a picture of itself along: its text is what the user wants.
        if (event.clipboardData.types.includes('text/plain')) return;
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

    async add(files) {
        for (const file of files) {
            const problem = await this.problem(file);
            if (problem) {
                this.noticeTarget.append(` ${file.name}: ${problem}`);
                continue;
            }
            const number = this.nextValue++;
            this.images.set(number, { file, url: URL.createObjectURL(file) });
            const input = this.inputTarget;
            input.setRangeText(`[Image #${number}]`, input.selectionStart, input.selectionEnd, 'end');
            input.focus();
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    remove({ params: { number } }) {
        this.inputTarget.value = this.inputTarget.value.replaceAll(`[Image #${number}]`, '');
        this.inputTarget.focus();
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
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

    async problem(file) {
        const start = String.fromCharCode(...new Uint8Array(await file.slice(0, 12).arrayBuffer()));
        if (!SIGNATURES.some(signature => signature.test(start))) return 'Only JPEG, PNG, GIF and WebP images can be added.';
        if (file.size > this.maxBytesValue) return `The image is larger than ${this.maxBytesValue / 1048576} MiB.`;
        try {
            const bitmap = await createImageBitmap(file);
            const { width, height } = bitmap;
            bitmap.close();
            if (width > this.maxWidthValue || height > this.maxHeightValue) return `The image has ${width} × ${height} pixels. At most ${this.maxWidthValue} × ${this.maxHeightValue} are possible.`;
        } catch {
            return 'The image is damaged and cannot be read.';
        }
        return '';
    }
}
