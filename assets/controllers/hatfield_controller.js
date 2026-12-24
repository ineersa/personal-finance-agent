import { Controller } from '@hotwired/stimulus';

// A page opened during a reply shows only the rest of it, so it loads the conversation once when the reply ends.
export default class extends Controller {
    static targets = ['partial', 'finished'];

    finishedTargetConnected() {
        if (this.hasPartialTarget) this.dispatch('reload');
    }
}
