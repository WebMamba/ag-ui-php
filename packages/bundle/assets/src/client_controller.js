import { Controller } from '@hotwired/stimulus';

/**
 * The `ag-ui` controller for the application's client: attaches it to its element
 * (ADR 0010), and turns forms and buttons into calls to it. The application registers it:
 *
 *     app.register('ag-ui', agUiController(agent));
 *
 * @param {import('./client.js').AgUiClient} client
 */
export function agUiController(client) {
    return class extends Controller {
        static targets = ['input'];

        connect() {
            this.client = client;
            this.detach = client.attach(this.element);
        }

        disconnect() {
            this.detach();
        }

        /**
         * Sends a user message: the `message` param, or the `message` of the event's detail —
         * an application event saying what the user did on the page — or else the input,
         * which is then emptied.
         */
        async send(event) {
            event?.preventDefault();
            const given = event?.params?.message ?? event?.detail?.message;
            const content = (given ?? this.inputTarget.value).trim();
            if (content === '') return;

            if (given === undefined && this.hasInputTarget) this.inputTarget.value = '';
            await client.send(content);
        }

        /**
         * Answers an interrupt: the one named by the `interruptId` param, or the one of the
         * closest `[data-ag-ui-interrupt-id]`. A `status` param may cancel it; the other
         * params are the payload.
         */
        async resume(event) {
            const { interruptId = event.target.closest('[data-ag-ui-interrupt-id]')?.dataset.agUiInterruptId, status, ...payload } = event.params ?? {};
            if (!interruptId) throw new Error('ag-ui#resume needs an interrupt: put it in a [data-ag-ui-interrupt-id] or give it an interruptId param.');

            await client.resume(interruptId, {
                ...(status && { status }),
                ...(Object.keys(payload).length > 0 && { payload }),
            });
        }

        /** The application changed the shared state: the event's detail is the new state. */
        setState(event) {
            client.setState(event.detail);
        }

        stop() {
            client.stop();
        }
    };
}
