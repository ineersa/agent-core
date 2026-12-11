import { createHash } from 'node:crypto';
import { existsSync } from 'node:fs';
import { dirname } from 'node:path';
import { performance } from 'node:perf_hooks';
import { countActiveSubagents, fetchConversationTitle, inspectTranscriptUserInput, readTranscriptTail } from './agy-api.mjs';
import { launch } from './launch.mjs';
import { observe, snapshot } from './lifecycle.mjs';
import { diagnostic, object, send, text, WorkerEventsUnsupportedError } from './protocol.mjs';
import { privateDirectory, withState } from './state.mjs';
import { pendingWork, workerEvents } from './worker-events.mjs';

const hookBudgetMs = 7000;
const deadline = performance.now() + hookBudgetMs;
const notify = process.argv[2] === '--notify';
const timeout = setTimeout(() => {
    diagnostic('hook_deadline');
    // Emit empty stdout on all lifecycle hooks so AGY treats the hook as a neutral
    // observer; printing `{}` causes AGY PreToolUse to deny the tool call.
    process.exit(notify ? 1 : 0);
}, hookBudgetMs);

process.exitCode = notify ? 1 : 0;
process.umask(0o077);

const digest = value => createHash('sha256').update(value).digest('hex');

async function readStdin() {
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
    if (!endpoint?.startsWith('/') || endpoint.includes('\0') || Buffer.byteLength(endpoint) > 103 || !privateDirectory(dirname(endpoint))) {
        return false;
    }
    const context = launch(endpoint);
    if (!context) return false;

    let hook;
    const inputTimeout = setTimeout(() => process.stdin.destroy(), 250);
    try { hook = await readStdin(); }
    catch (error) {
        if (notify) process.exitCode = 2;
        diagnostic('hook_reporting_unavailable', error);
        return false;
    } finally { clearTimeout(inputTimeout); }

    if (!object(hook) || (notify && (Object.keys(hook).length !== 2 || !hook.title || !hook.body || !text(hook.title, 200) || !text(hook.body, 2000)))) {
        if (notify) process.exitCode = 2;
        return false;
    }

    const endpointAvailable = existsSync(endpoint);
    const tail = !notify && hook.hookEventName === 'Stop' ? readTranscriptTail(hook.transcriptPath) : { text: null, context: null };
    const transcriptUserInput = !notify && hook.hookEventName === 'PreInvocation'
        ? inspectTranscriptUserInput(hook.transcriptPath)
        : null;
    const titlePromise = !notify && endpointAvailable && typeof hook.conversationId === 'string' &&
        ['SessionStart', 'PreInvocation', 'Stop'].includes(hook.hookEventName)
        ? fetchConversationTitle(hook.conversationId, deadline - 500)
        : null;
    const subagentsPromise = !notify && endpointAvailable && hook.hookEventName === 'Stop' && typeof hook.conversationId === 'string'
        ? countActiveSubagents(hook.conversationId, deadline - 500)
        : null;

    return withState(dirname(endpoint), context, deadline, async (previous, save) => {
        const negotiationKey = digest(JSON.stringify([endpoint, context.name, context.secret]));
        if (previous && previous.negotiationKey !== negotiationKey) {
            previous.contextSupported = false;
            previous.capabilitiesReported = false;
            previous.workerEventsUnsupported = false;
        }
        const before = previous ? structuredClone(previous) : null;

        let state, kind, fields, reports = [];
        if (notify) {
            if (!previous || !Number.isSafeInteger(previous.sequence + 1)) return false;
            state = previous;
            ++state.sequence;
            kind = 'notification';
            fields = { title: hook.title, body: hook.body };
        } else {
            const result = observe(previous, hook, { assistantText: tail.text, context: tail.context, transcriptUserInput });
            if (!result) return false;
            state = result.state;
            kind = result.kind;
            if (result.refreshTitle && titlePromise) {
                state.title = (await titlePromise) ?? state.title;
            }
            if (result.sampleSubagents && subagentsPromise) {
                state.activeSubagents = await subagentsPromise;
            }
            fields = snapshot(state);
            reports = workerEvents(before, state, hook, fields, {
                assistantText: tail.text,
                userPromptSubmitted: result.userPromptSubmitted,
                resolvedWaitsOnResume: result.resolvedWaitsOnResume,
            });
            for (const r of reports) {
                if (r.kind === 'turn.ended') r.fields.pendingWork = pendingWork(hook, fields);
            }
        }

        state.negotiationKey = negotiationKey;
        if (!await save(state)) return false;
        if (!endpointAvailable) {
            diagnostic('status_endpoint_absent');
            return false;
        }
        const credential = await context.authorize(deadline);
        if (!credential) {
            diagnostic('hook_reporting_unavailable');
            return false;
        }

        const terminal = state.snapshotReported === true && ['completed', 'failed', 'cancelled'].includes(fields.turn?.status);
        const frames = terminal ? [...reports, { kind, fields }] : [{ kind, fields }, ...reports];
        let sent = true;
        for (const [index, reportFrame] of frames.entries()) {
            if (reportFrame.kind !== kind && (state.workerEventsUnsupported === true ||
                (reportFrame.kind !== 'worker.capabilities' && state.capabilitiesReported !== true))) {
                continue;
            }
            if (index > 0) ++state.sequence;
            if (!await save(state)) return false;
            const frameFields = reportFrame.kind === 'session.snapshot' ? snapshot(state) : reportFrame.fields;
            let accepted;
            try {
                accepted = await send(endpoint, credential, state, reportFrame.kind, frameFields, deadline);
            } catch (error) {
                if (!(error instanceof WorkerEventsUnsupportedError)) throw error;
                state.workerEventsUnsupported = true;
                diagnostic('worker_events_unsupported', error);
                if (!await save(state)) return false;
                continue;
            }
            if (accepted && reportFrame.kind === 'session.snapshot') state.snapshotReported = true;
            if (accepted && reportFrame.kind === 'worker.capabilities') state.capabilitiesReported = true;
            if (accepted && reportFrame.kind === 'session.transcript') state.transcriptReported = reportFrame.fields.path;
            if (accepted && !await save(state)) return false;
            sent = accepted && sent;
        }
        if (!sent) diagnostic('hook_reporting_unavailable');
        return sent;
    }, endpointAvailable);
}

try {
    const ok = await report();
    if (notify) process.exitCode = ok ? 0 : (process.exitCode || 1);
} catch (error) {
    diagnostic('hook_reporting_unavailable', error);
} finally {
    // Emit empty stdout so every AGY lifecycle hook remains a passive observer
    // (printing `{}` on PreToolUse causes AGY to deny tool execution).
    timeout.unref();
}
