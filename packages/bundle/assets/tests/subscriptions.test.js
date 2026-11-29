import { describe, expect, it } from 'vitest';
import { AgUiClient } from '../src/client.js';
import { fakeServer, hangingServer } from './sse.js';

const run = (...events) => [
    { type: 'RUN_STARTED', threadId: 't1', runId: 'r1' },
    ...events,
    { type: 'RUN_FINISHED', threadId: 't1', runId: 'r1' },
];

/** `TEXT_MESSAGE_CONTENT` → `onTextMessageContent` */
const method = (type) => `on${type.toLowerCase().replace(/(^|_)([a-z])/g, (_, __, letter) => letter.toUpperCase())}`;

describe('one method per event', () => {
    // Every event of the protocol but the chunks, which the client expands.
    const EVENTS = [
        { type: 'RUN_STARTED', threadId: 't1', runId: 'r1' },
        { type: 'STEP_STARTED', stepName: 'plan' },
        { type: 'TEXT_MESSAGE_START', messageId: 'm1', role: 'assistant' },
        { type: 'TEXT_MESSAGE_CONTENT', messageId: 'm1', delta: 'Ahoy' },
        { type: 'TEXT_MESSAGE_END', messageId: 'm1' },
        { type: 'REASONING_START', messageId: 'r1' },
        { type: 'REASONING_MESSAGE_START', messageId: 'r2', role: 'reasoning' },
        { type: 'REASONING_MESSAGE_CONTENT', messageId: 'r2', delta: 'Hmm' },
        { type: 'REASONING_MESSAGE_END', messageId: 'r2' },
        { type: 'REASONING_ENCRYPTED_VALUE', subtype: 'message', entityId: 'r2', encryptedValue: 'xyz' },
        { type: 'REASONING_END', messageId: 'r1' },
        { type: 'TOOL_CALL_START', toolCallId: 'c1', toolCallName: 'search_marinas', parentMessageId: 'm1' },
        { type: 'TOOL_CALL_ARGS', toolCallId: 'c1', delta: '{}' },
        { type: 'TOOL_CALL_END', toolCallId: 'c1' },
        { type: 'TOOL_CALL_RESULT', messageId: 'm3', toolCallId: 'c1', content: '[]' },
        { type: 'STATE_SNAPSHOT', snapshot: {} },
        { type: 'STATE_DELTA', delta: [] },
        { type: 'MESSAGES_SNAPSHOT', messages: [] },
        { type: 'ACTIVITY_SNAPSHOT', messageId: 'a1', activityType: 'web_search', content: {} },
        { type: 'ACTIVITY_DELTA', messageId: 'a1', activityType: 'web_search', patch: [] },
        { type: 'RAW', event: {} },
        { type: 'CUSTOM', name: 'theme_change', value: 'night' },
        { type: 'SUBAGENT_STARTED', subagentId: 's1' },
        { type: 'SUBAGENT_FINISHED', subagentId: 's1' },
        { type: 'SUBAGENT_ERROR', subagentId: 's1', message: 'Lost' },
        { type: 'STEP_FINISHED', stepName: 'plan' },
        { type: 'RUN_ERROR', message: 'Becalmed' },
        { type: 'RUN_FINISHED', threadId: 't1', runId: 'r1' },
    ];

    it('hands each event to the method named after it', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: fakeServer(EVENTS).fetch });
        const received = Object.fromEntries(EVENTS.map(({ type }) => [type, []]));
        for (const { type } of EVENTS) client[method(type)]((event) => received[type].push(event));

        await client.run();

        for (const event of EVENTS) expect(received[event.type], method(event.type)).toEqual([event]);
    });

    it('hands every event to onEvent', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: fakeServer(EVENTS).fetch });
        const types = [];
        client.onEvent(({ type }) => types.push(type));

        await client.run();

        expect(types).toEqual(EVENTS.map(({ type }) => type));
    });

    it('returns the function that unsubscribes', async () => {
        const server = fakeServer(run({ type: 'TEXT_MESSAGE_CHUNK', messageId: 'm1', delta: 'Ahoy' }), run({ type: 'TEXT_MESSAGE_CHUNK', messageId: 'm2', delta: 'Again' }));
        const client = new AgUiClient({ endpoint: '/agent', fetch: server.fetch });
        const deltas = [];
        const off = client.onTextMessageContent(({ delta }) => deltas.push(delta));

        await client.send('Hello');
        off();
        await client.send('Hello again');

        expect(deltas).toEqual(['Ahoy']);
    });
});

describe('custom events', () => {
    const customs = run(
        { type: 'CUSTOM', name: 'theme_change', value: { theme: 'night' } },
        { type: 'CUSTOM', name: 'turbo_agent.locale', value: { locale: 'fr' } },
        { type: 'CUSTOM', name: 'unknown', value: null },
    );

    it('hands every one of them to a single handler', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: fakeServer(customs).fetch });
        const names = [];
        client.onCustom(({ name }) => names.push(name));

        await client.run();

        expect(names).toEqual(['theme_change', 'turbo_agent.locale', 'unknown']);
    });

    it('hands each one to the handler of its name, and ignores the others', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: fakeServer(customs).fetch });
        const received = [];
        client.onCustom({
            theme_change: ({ value }) => received.push(['theme', value.theme]),
            'turbo_agent.locale': ({ value }) => received.push(['locale', value.locale]),
        });

        await client.run();

        expect(received).toEqual([['theme', 'night'], ['locale', 'fr']]);
    });

    it('unsubscribes all the handlers of the object at once', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: fakeServer(customs).fetch });
        const received = [];
        const off = client.onCustom({ theme_change: () => received.push('theme'), 'turbo_agent.locale': () => received.push('locale') });

        off();
        await client.run();

        expect(received).toEqual([]);
    });
});

describe('a turn of the conversation', () => {
    it('says the message was sent, that the agent works, then that it is done', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: fakeServer(run({ type: 'TEXT_MESSAGE_CHUNK', messageId: 'm1', delta: 'Ahoy' })).fetch });
        const received = [];
        client.onBusy(() => received.push(['busy', client.busy]));
        client.onUserMessage(({ message }) => received.push(['user-message', message.role, message.content]));
        client.onRunStarted(() => received.push(['run-started']));
        client.onIdle(() => received.push(['idle', client.busy]));

        await client.send('Hello');

        expect(received).toEqual([['busy', true], ['user-message', 'user', 'Hello'], ['run-started'], ['idle', false]]);
    });

    it('stays busy until the last of overlapping messages is answered', async () => {
        const server = fakeServer(run(), run());
        const client = new AgUiClient({ endpoint: '/agent', fetch: server.fetch });
        const received = [];
        client.onBusy(() => received.push('busy'));
        client.onIdle(() => received.push('idle'));

        await Promise.all([client.send('Hello'), client.send('I removed Fakarava from the plan.')]);

        expect(received).toEqual(['busy', 'idle']);
    });

    it('is done once stopped', async () => {
        const client = new AgUiClient({ endpoint: '/agent', fetch: hangingServer({ type: 'RUN_STARTED', threadId: 't1', runId: 'r1' }).fetch });
        const started = new Promise((resolve) => client.onRunStarted(resolve));
        const idle = new Promise((resolve) => client.onIdle(resolve));

        client.send('How long to Nuku Hiva?');
        await started;
        client.stop();

        await expect(idle).resolves.toEqual({});
        expect(client.busy).toBe(false);
    });
});
