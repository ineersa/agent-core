import { dirname } from 'node:path';
import { existsSync } from 'node:fs';
import { performance } from 'node:perf_hooks';
import { digest, object } from './attention.mjs';
import { launch } from './launch.mjs';
import { observe, snapshot, text } from './lifecycle.mjs';
import { send, WorkerEventsUnsupportedError } from './protocol.mjs';
import { diagnostic, privateDirectory, withState } from './state.mjs';
import { startTitleLookup, titleFor } from './title.mjs';
import { pendingWork, workerEvents } from './worker-events.mjs';

// Bound the whole invocation, even if optional SDK work remains in flight.
const hookBudgetMs = 7000;
const deadline = performance.now() + hookBudgetMs;
const timeout = setTimeout(() => { diagnostic('hook_deadline'); process.exit(process.exitCode ?? 0); }, hookBudgetMs);
const notify = process.argv[2] === '--notify';
process.exitCode = notify ? 1 : 0;
process.umask(0o077);

async function input() {
    const chunks = [];
    let size = 0;
    for await (const chunk of process.stdin) {
        size += chunk.length;
        if (size > (notify ? 16_384 : 1_048_576)) return null;
        chunks.push(chunk);
    }
    return JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(Buffer.concat(chunks)));
}

async function report() {
    const endpoint = process.env.H360_STATUS_ENDPOINT;
    if (!endpoint?.startsWith('/') || endpoint.includes('\0') || Buffer.byteLength(endpoint) > 103 || !privateDirectory(dirname(endpoint))) return false;
    const context = launch(endpoint);
    if (!context) return false;
    let hook;
    const inputTimeout = setTimeout(() => process.stdin.destroy(), 250);
    try { hook = await input(); }
    catch (error) {
        if (notify) process.exitCode = 2;
        // JSON parse diagnostics may quote the private prompt. Deliberately
        // log only this input-boundary degradation, never the malformed input.
        diagnostic('hook_reporting_unavailable', error);
        return false;
    } finally { clearTimeout(inputTimeout); }
    if (!object(hook) || notify && (Object.keys(hook).length !== 2 || !hook.title || !hook.body || !text(hook.title, 200) || !text(hook.body, 2000))) {
        if (notify) process.exitCode = 2;
        return false;
    }
    const titleStarted = performance.now();
    const endpointAvailable = existsSync(endpoint);
    const title = notify || !endpointAvailable ? null : startTitleLookup(hook);
    return withState(dirname(endpoint), context, hook.hook_event_name === 'SubagentStart', deadline, async (previous, save, pendingStart) => {
        let state, kind, fields, registrySampled = false;
        const negotiationKey = digest(JSON.stringify([endpoint, context.name, context.secret]));
        if (previous && previous.negotiationKey !== negotiationKey) {
            previous.contextSupported = false;
            previous.reasoningSupported = false;
            previous.capabilitiesReported = false;
            previous.workerEventsUnsupported = false;
        }
        const before = previous ? structuredClone(previous) : null;
        if (notify) {
            if (!previous || previous.ended || !Number.isSafeInteger(previous.sequence + 1)) return false;
            state = previous;
            ++state.sequence;
            kind = 'notification';
            fields = { title: hook.title, body: hook.body };
        } else {
            const result = observe(previous, hook, context.secret);
            if (!result) return false;
            ({ state, kind, registrySampled } = result);
            if (endpointAvailable && result.refreshTitle) state.title = await titleFor(title, titleStarted, deadline - (context.managed ? 500 : 250)) ?? state.title;
            fields = kind === 'session.snapshot' ? snapshot(state) : { reason: hook.reason ?? null, error: state.lastError ?? null };
        }
        const reports = notify ? [] : workerEvents(before, state, hook, fields);
        state.negotiationKey = negotiationKey;
        // Reserve sequence and commit provider observations before I/O. A lost
        // acknowledgement is not permission to replay or reuse the sequence.
        if (!await save(state)) return false;
        if (!endpointAvailable) { diagnostic('status_endpoint_absent'); return false; }
        const credential = await context.authorize(deadline);
        if (!credential) { diagnostic('hook_reporting_unavailable'); return false; }
        // Authorization can yield while a child announces its pending start.
        const sampledBefore = registrySampled ? performance.timeOrigin : undefined;
        const pendingStartHeld = fields.turn?.status === 'completed' && fields.activeSubagents === 0 && await pendingStart(sampledBefore);
        if (pendingStartHeld) fields.activeSubagents = null;
        for (const report of reports) if (report.kind === 'turn.ended') report.fields.pendingWork = pendingWork(state, hook, fields);
        // A closing epoch cannot accept metadata after session.ended.
        const terminal = kind === 'session.ended' || state.snapshotReported === true && ['completed', 'failed', 'cancelled'].includes(fields.turn?.status);
        const frames = terminal ? [...reports, { kind, fields }] : [{ kind, fields }, ...reports];
        let sent = true;
        for (const [index, report] of frames.entries()) {
            // The legacy frame remains available even when the fixed probe is
            // refused. Other worker kinds require an acknowledged capability.
            if (report.kind !== kind && (state.workerEventsUnsupported === true || report.kind !== 'worker.capabilities' && state.capabilitiesReported !== true)) continue;
            if (index > 0) ++state.sequence;
            if (!await save(state)) return false;
            const frameFields = report.kind === 'session.snapshot'
                ? { ...snapshot(state), ...(pendingStartHeld ? { activeSubagents: null } : {}) }
                : report.fields;
            let accepted;
            try { accepted = await send(endpoint, credential, state, report.kind, frameFields, deadline); }
            catch (error) {
                if (!(error instanceof WorkerEventsUnsupportedError)) throw error;
                state.workerEventsUnsupported = true;
                diagnostic('worker_events_unsupported', error);
                if (!await save(state)) return false;
                continue;
            }
            if (accepted && report.kind === 'session.snapshot') state.snapshotReported = true;
            if (accepted && report.kind === 'worker.capabilities') state.capabilitiesReported = true;
            if (accepted && report.kind === 'session.transcript') state.transcriptReported = report.fields.path;
            if (accepted && !await save(state)) return false;
            sent = accepted && sent;
        }
        if (!sent) diagnostic('hook_reporting_unavailable');
        return sent;
    }, endpointAvailable);
}

try {
    if (await report() && notify) process.exitCode = 0;
} catch (error) {
    // Malformed private state can contain reply text in JSON parser diagnostics.
    diagnostic('hook_reporting_unavailable', error);
} finally {
    // No abandoned metadata call can keep the hook alive beyond the deadline.
    timeout.unref();
}
