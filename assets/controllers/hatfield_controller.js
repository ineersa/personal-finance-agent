import { Controller } from '@hotwired/stimulus';

// A page opened during a reply can miss a part of it, so it loads the conversation once more when the reply ends.
export default class extends Controller {
    static targets = ['partial', 'finished'];

    finishedTargetConnected() {
        if (this.hasPartialTarget) this.dispatch('reload');
    }
}
