import { Controller } from '@hotwired/stimulus';

// Keep the session-bound delete form outside streamed draft rows.
export default class extends Controller {
    static targets = ['confirmation'];

    confirm(event) {
        this.confirmationTarget.form.action = event.params.url;
        this.confirmationTarget.click();
    }
}
