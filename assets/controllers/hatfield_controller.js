import { Controller } from '@hotwired/stimulus';

// A page opened during a reply can miss a part of it, so it loads the conversation once more when the reply ends.
// A page that goes away tells the app, which then closes the conversation's session.
export default class extends Controller {
    static targets = ['partial', 'finished', 'stop'];
    static values = { leaveUrl: String };

    connect() {
        this.form = this.hasStopTarget ? this.stopTarget : null;
        this.leave = () => {
            if (this.form) fetch(this.leaveUrlValue, { method: 'POST', body: new FormData(this.form), keepalive: true }).catch(() => {});
        };
        this.returned = event => {
            if (event.persisted) this.dispatch('reload');
        };
        window.addEventListener('pagehide', this.leave);
        window.addEventListener('pageshow', this.returned);
    }

    disconnect() {
        window.removeEventListener('pagehide', this.leave);
        window.removeEventListener('pageshow', this.returned);
        this.leave();
    }

    finishedTargetConnected() {
        if (this.hasPartialTarget) this.dispatch('reload');
    }
}
