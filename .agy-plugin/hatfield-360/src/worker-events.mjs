import { boundedText, capabilities, diagnostic, object } from './protocol.mjs';

function activeWaits(state) {
    const result = new Map();
    for (const tool of Object.values(state?.tools ?? {})) {
        if (tool.wait !== null) {
            result.set(String(tool.wait), { inputType: 'question', tool: tool.name });
        }
    }
    return result;
}

export function pendingWork(hook, fields) {
    if (typeof fields.activeSubagents === 'number' && fields.activeSubagents > 0) return true;
    if (typeof hook.fullyIdle === 'boolean') return !hook.fullyIdle;
    return null;
}

/**
 * Produces worker observability frames for one accepted AGY hook observation.
 */
export function workerEvents(previous, state, hook, fields, extras = {}) {
    const events = [];
    const add = (kind, data) => events.push({ kind, fields: data });

    if (state.capabilitiesReported !== true) {
        add('worker.capabilities', { events: capabilities });
    }
    if (typeof hook.transcriptPath === 'string' && hook.transcriptPath.startsWith('/') &&
        !hook.transcriptPath.includes('\0') && [...hook.transcriptPath].length <= 4096) {
        state.transcriptPath = hook.transcriptPath;
    }
    if (state.transcriptPath && state.transcriptPath !== state.transcriptReported) {
        add('session.transcript', { path: state.transcriptPath });
    }
    if (extras.userPromptSubmitted && typeof hook.lastUserInput === 'string' && hook.lastUserInput !== '') {
        const prompt = boundedText(hook.lastUserInput);
        if (prompt !== null) add('prompt.submitted', { origin: 'unknown', text: prompt });
        else diagnostic('prompt_text_unrepresentable');
    }

    const before = activeWaits(previous);
    const after = activeWaits(state);
    for (const [requestId, details] of after) {
        if (!before.has(requestId)) {
            const promptRaw = object(hook.toolCall?.args) ? JSON.stringify(hook.toolCall.args) : null;
            add('input.requested', { requestId, ...details, prompt: boundedText(promptRaw) });
        }
    }
    // In AGY, ask_question is synchronous and there is no PostToolUseFailure hook.
    // Whenever any hook transition (PostToolUse, PreInvocation, Stop, or session
    // switch) clears an active wait, emit input.resolved before turn.ended so
    // Hatfield 360 never retains a stale needs-input request across later turns.
    for (const requestId of before.keys()) {
        if (!after.has(requestId)) add('input.resolved', { requestId });
    }
    if (hook.hookEventName === 'Stop' && state.turn) {
        const reason = state.turn.status;
        const failed = reason === 'failed';
        const errorText = failed ? (typeof hook.error === 'string' && hook.error.trim() !== '' ? hook.error : String(hook.terminationReason || 'failed')) : null;
        add('turn.ended', {
            turnId: state.turn.id,
            reason,
            pendingWork: pendingWork(hook, fields),
            response: reason === 'completed' ? boundedText(extras.assistantText ?? null) : null,
            cancelledBy: null,
            error: failed ? boundedText(errorText) : null,
        });
    }

    return events;
}
