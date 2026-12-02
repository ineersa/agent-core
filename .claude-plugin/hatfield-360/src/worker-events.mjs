import { object } from './attention.mjs';

export const capabilities = ['turn.ended', 'input.requested', 'input.resolved', 'prompt.submitted', 'session.ended', 'session.transcript'];

export function boundedText(value) {
    if (typeof value !== 'string' || /\p{Surrogate}/u.test(value)) return null;
    const chars = [...value];
    return { text: chars.slice(0, 4000).join(''), totalLength: chars.length, truncated: chars.length > 4000 };
}

function waits(state) {
    const result = new Map();
    for (const start of Object.values(state?.waits ?? {})) if (start > 0) result.set(String(start), { inputType: 'external-input', tool: null });
    for (const tool of Object.values(state?.tools ?? {})) if (tool.wait !== null) result.set(String(tool.wait), { inputType: tool.name === 'AskUserQuestion' ? 'question' : 'permission', tool: tool.name });
    return result;
}

/** Maps accepted provider observations only; no notices or inferred cancellation. */
export function workerEvents(previous, state, hook, fields) {
    const events = [];
    const add = (kind, data) => events.push({ kind, fields: data });
    if (hook.hook_event_name === 'SessionStart') add('worker.capabilities', { events: capabilities });
    if (typeof hook.transcript_path === 'string' && hook.transcript_path.startsWith('/') && !hook.transcript_path.includes('\0') && [...hook.transcript_path].length <= 4096 && hook.transcript_path !== previous?.transcriptPath) {
        state.transcriptPath = hook.transcript_path;
        add('session.transcript', { path: hook.transcript_path });
    }
    if (hook.hook_event_name === 'UserPromptSubmit' && typeof hook.prompt === 'string') {
        // This hook also receives schedules, background returns and cross-session
        // messages. The app excludes its own deliveries; no text heuristic can
        // prove that a remaining prompt was typed by a person.
        add('prompt.submitted', { origin: 'unknown', text: boundedText(hook.prompt) });
    }
    const before = waits(previous);
    const after = waits(state);
    for (const [requestId, details] of after) if (!before.has(requestId)) {
        const prompt = details.inputType === 'external-input' ? hook.message : object(hook.tool_input) ? JSON.stringify(hook.tool_input) : null;
        add('input.requested', { requestId, ...details, prompt: boundedText(prompt) });
    }
    // Only matching terminal hooks resolve an input wait. Stop/session-end is
    // not proof that a user answered or dismissed it.
    if (['PostToolUse', 'PostToolUseFailure', 'ElicitationResult'].includes(hook.hook_event_name)) {
        for (const requestId of before.keys()) if (!after.has(requestId)) add('input.resolved', { requestId });
    }
    if (['Stop', 'StopFailure'].includes(hook.hook_event_name)) {
        const failed = hook.hook_event_name === 'StopFailure';
        // On StopFailure this field is the rendered API error, not a reply.
        const error = failed ? boundedText(hook.last_assistant_message ?? hook.error_details ?? hook.error) : null;
        if (error !== null) state.lastError = error;
        const pending = fields.activeSubagents > 0 || fields.backgroundScripts > 0 || (fields.schedules?.length ?? 0) > 0;
        const known = fields.activeSubagents != null && fields.backgroundScripts != null && state.schedules !== null;
        add('turn.ended', {
            turnId: state.turn.id, reason: state.turn.status, pendingWork: pending ? true : known ? false : null,
            response: boundedText(failed ? '' : hook.last_assistant_message ?? ''), cancelledBy: null,
            error,
        });
    }
    return events;
}
