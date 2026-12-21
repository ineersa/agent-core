import { randomUUID } from 'node:crypto';
import { createConnection } from 'node:net';
import { performance } from 'node:perf_hooks';

export class WorkerEventsUnsupportedError extends Error {}

export const capabilities = [
    'turn.ended',
    'input.requested',
    'input.resolved',
    'prompt.submitted',
    'session.transcript',
];

export const object = value => typeof value === 'object' && value !== null && !Array.isArray(value);
export const id = value => typeof value === 'string' && /^[a-zA-Z0-9_.:-]{1,128}$/.test(value);
export const uuid = value => typeof value === 'string' && /^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i.test(value);
export const token = value => typeof value === 'string' && /^[\da-f]{64}$/.test(value);
export const text = (value, max) => typeof value === 'string' && !/\p{Surrogate}/u.test(value) && [...value].length <= max;

export function boundedText(value) {
    if (typeof value !== 'string' || /\p{Surrogate}/u.test(value)) return null;
    const chars = [...value];
    return { text: chars.slice(0, 4000).join(''), totalLength: chars.length, truncated: chars.length > 4000 };
}

export function diagnostic(event_type, error) {
    process.stderr.write(JSON.stringify({
        component: 'hatfield-360-agy',
        event_type,
        ...(error ? {
            error_class: error.name ?? 'Error',
            ...(error instanceof SyntaxError ? {} : { error: error.message }),
        } : {}),
    }) + '\n');
}

const maxFrame = 65_536;

export function request(endpoint, message, deadline) {
    const frame = JSON.stringify({ version: 1, ...message }) + '\n';
    const remaining = Math.min(250, deadline - performance.now());
    if (Buffer.byteLength(frame) > maxFrame || remaining <= 0) return Promise.resolve(null);
    return new Promise(resolve => {
        const socket = createConnection(endpoint);
        const finish = reply => {
            clearTimeout(timer);
            socket.destroy();
            resolve(reply);
        };
        const timer = setTimeout(() => finish(null), remaining);
        let buffer = Buffer.alloc(0);
        socket.once('connect', () => socket.write(frame));
        socket.once('error', error => { diagnostic('report_failed', error); finish(null); });
        socket.once('end', () => finish(null));
        socket.on('data', chunk => {
            const end = chunk.indexOf(10);
            const part = end < 0 ? chunk : chunk.subarray(0, end);
            if (buffer.length + part.length >= maxFrame) return finish(null);
            buffer = Buffer.concat([buffer, part]);
            if (end < 0) return;
            try { finish(JSON.parse(buffer.toString('utf8'))); }
            catch (error) { diagnostic('report_failed', error); finish(null); }
        });
    });
}

export async function send(endpoint, credential, state, kind, fields, deadline) {
    if (kind === 'worker.capabilities') {
        state.contextSupported = false;
        state.reasoningSupported = false;
        if (Object.keys(fields).length !== 1 || !Array.isArray(fields.events) ||
            fields.events.length !== capabilities.length ||
            !capabilities.every((event, index) => fields.events[index] === event)) {
            diagnostic('report_failed', new Error('Invalid local worker capabilities'));
            return false;
        }
    }
    const reply = await request(endpoint, {
        kind,
        ...credential,
        eventId: randomUUID(),
        sessionId: state.session,
        sequence: state.sequence,
        sessionEpoch: state.epoch,
        ...fields,
    }, deadline);
    if (kind === 'worker.capabilities' && reply?.ok === false && reply.error === 'invalid') {
        throw new WorkerEventsUnsupportedError(reply.error);
    }
    if (typeof reply?.error === 'string') diagnostic('report_failed', new Error(reply.error));
    const accepted = reply?.ok === true && ['accepted', 'duplicate'].includes(reply.status);
    if (kind === 'worker.capabilities') {
        const validCapabilities = accepted && Array.isArray(reply.capabilities) && reply.capabilities.every(capability => typeof capability === 'string');
        state.contextSupported = validCapabilities && reply.capabilities.includes('snapshot.context');
        state.reasoningSupported = validCapabilities && reply.capabilities.includes('snapshot.reasoning');
    }
    return accepted;
}
