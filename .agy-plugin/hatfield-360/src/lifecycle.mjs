import { randomUUID } from 'node:crypto';
import { id, object, text, uuid } from './protocol.mjs';

const maxResponse = 1000;

function trimResponse(value) {
    if (typeof value !== 'string' || !value.trim() || /\p{Surrogate}/u.test(value)) return null;
    const scalars = [...value];
    return scalars.length <= maxResponse ? value : '…' + scalars.slice(1 - maxResponse).join('');
}

function normalizeModel(value) {
    return text(value, 200) && value.trim() !== '' ? value.trim() : null;
}

export function mapTerminationReason(reason, errorText) {
    if (typeof errorText === 'string' && errorText.trim() !== '') return 'failed';
    if (reason === 'USER_CANCELED') return 'cancelled';
    if (reason === 'NO_TOOL_CALL' || reason === 'INJECTED_RESPONSE' || reason === '' || reason === undefined) {
        return 'completed';
    }
    return 'failed';
}

function selectSession(previous, hook, sequence) {
    return {
        session: hook.conversationId,
        epoch: sequence,
        sequence,
        model: normalizeModel(hook.modelName),
        title: previous?.session === hook.conversationId ? previous.title : null,
        turn: null,
        tools: {},
        activeSubagents: null,
        context: null,
        capabilitiesReported: previous?.capabilitiesReported ?? false,
        contextSupported: previous?.contextSupported ?? false,
        reasoningSupported: previous?.reasoningSupported ?? false,
        workerEventsUnsupported: previous?.workerEventsUnsupported ?? false,
        snapshotReported: false,
        negotiationKey: previous?.negotiationKey,
        transcriptPath: undefined,
        transcriptReported: undefined,
        lastUserInputOffset: null,
    };
}

/**
 * Pure AGY hook state machine.
 *
 * Returns `{ state, kind, refreshTitle, sampleSubagents, startedTurn, userPromptSubmitted }`
 * or `null` when the hook should be ignored (e.g. subagent conversation or no-op step).
 */
export function observe(previous, hook, extras = {}) {
    if (!object(hook)) return null;
    const event = hook.hookEventName;
    const session = hook.conversationId;
    if (!uuid(session)) return null;
    // Subagent conversations carry a distinct rootConversationId; never overwrite the pane's main session.
    if (typeof hook.rootConversationId === 'string' && hook.rootConversationId !== '' && hook.rootConversationId !== session) {
        return null;
    }

    const sequence = (previous?.sequence ?? 0) + 1;
    if (!Number.isSafeInteger(sequence)) return null;

    let state = previous ? structuredClone(previous) : null;
    let refreshTitle = false;
    let sampleSubagents = false;
    let startedTurn = false;
    let userPromptSubmitted = false;

    const model = normalizeModel(hook.modelName);
    // A message sent into a running turn starts no turn of its own. It shows up as a new
    // USER_INPUT entry at a later PreInvocation of that turn or at its Stop.
    const sentDuringTurn = ['PreInvocation', 'Stop'].includes(event) && state?.session === session &&
        state.turn?.status === 'working' && !(event === 'PreInvocation' && hook.invocationNum === 0) &&
        Number.isSafeInteger(state.lastUserInputOffset) && Number.isSafeInteger(extras.transcriptUserInput?.lastUserInputOffset) &&
        extras.transcriptUserInput.lastUserInputOffset !== state.lastUserInputOffset;

    if (event === 'SessionStart') {
        if (state && state.session === session) {
            if (model) state.model = model;
            refreshTitle = true;
        } else {
            state = selectSession(state, hook, sequence);
            refreshTitle = true;
        }
    } else if (event === 'PreInvocation') {
        const resumedWithoutState = !state || state.session !== session;
        if (resumedWithoutState) {
            // `--conversation` resume skips SessionStart; lazily initialize the session epoch here.
            state = selectSession(state, hook, sequence);
            refreshTitle = true;
        }
        if (model) state.model = model;
        const isFirstCall = hook.invocationNum === 0 || !state.turn || state.turn.status !== 'working';
        if (isFirstCall) {
            state.turn = { id: randomUUID(), status: 'working' };
            state.tools = {};
            state.activeSubagents = null;
            refreshTitle = true;
            startedTurn = true;
            const tx = extras.transcriptUserInput;
            if (tx) {
                if (!resumedWithoutState && state.lastUserInputOffset !== null && state.lastUserInputOffset !== undefined) {
                    userPromptSubmitted = tx.lastUserInputOffset !== null && tx.lastUserInputOffset !== state.lastUserInputOffset;
                } else {
                    userPromptSubmitted = tx.lastUserInputOffset !== null && tx.hasUserInputAfterLastResponse;
                }
                if (tx.lastUserInputOffset !== null) {
                    state.lastUserInputOffset = tx.lastUserInputOffset;
                }
            } else {
                userPromptSubmitted = typeof hook.lastUserInput === 'string' && hook.lastUserInput !== '';
            }
        } else {
            const hadTools = Object.keys(state.tools).length > 0;
            const modelChanged = model !== null && model !== previous?.model;
            if (!hadTools && !modelChanged && !sentDuringTurn) return null;
            if (hadTools) {
                state.tools = {};
            }
        }
    } else if (event === 'PreToolUse') {
        if (!state || state.session !== session) return null;
        if (!state.turn || state.turn.status !== 'working') return null;
        const toolCall = hook.toolCall;
        if (!object(toolCall) || !id(toolCall.id) || !text(toolCall.name, 128) || toolCall.name === '') return null;
        if (model) state.model = model;
        if (Object.keys(state.tools).length >= 32) {
            const oldest = Object.keys(state.tools)[0];
            delete state.tools[oldest];
        }
        state.tools[toolCall.id] = {
            name: toolCall.name,
            wait: toolCall.name === 'ask_question' ? sequence : null,
        };
        if (state.title === null) refreshTitle = true;
    } else if (event === 'PostToolUse') {
        if (!state || state.session !== session) return null;
        const toolId = hook.toolCall?.id;
        if (!id(toolId) || !Object.hasOwn(state.tools, toolId)) return null;
        delete state.tools[toolId];
        if (state.title === null) refreshTitle = true;
    } else if (event === 'Stop') {
        if (!state || state.session !== session) {
            state = selectSession(state, hook, sequence);
        }
        if (model) state.model = model;
        if (!state.turn || state.turn.status !== 'working') {
            state.turn = { id: state.turn?.id ?? randomUUID(), status: 'working' };
        }
        const status = mapTerminationReason(hook.terminationReason, hook.error);
        state.turn = { id: state.turn.id, status };
        if (status === 'completed') {
            const finalText = trimResponse(extras.assistantText);
            if (finalText) state.turn.response = finalText;
        }
        if (extras.context !== undefined && extras.context !== null) {
            state.context = extras.context;
        }
        state.tools = {};
        refreshTitle = true;
        // AGY's Stop payload sets fullyIdle=true only when all subagents and background
        // tasks are done. Reporting activeSubagents=0 directly lets Hatfield 360 fire
        // turn-completion notifications even when hooks lack ANTIGRAVITY_LS_ADDRESS.
        if (hook.fullyIdle === true) {
            state.activeSubagents = 0;
            sampleSubagents = false;
        } else {
            state.activeSubagents = null;
            sampleSubagents = true;
        }
    } else {
        return null;
    }
    if (sentDuringTurn) {
        userPromptSubmitted = true;
        state.lastUserInputOffset = extras.transcriptUserInput.lastUserInputOffset;
    }

    state.sequence = sequence;
    return {
        state,
        kind: 'session.snapshot',
        refreshTitle,
        sampleSubagents,
        startedTurn,
        userPromptSubmitted,
    };
}

export function snapshot(state) {
    let attention = null;
    let activeTool = null;
    for (const tool of Object.values(state.tools ?? {})) {
        activeTool = tool.name;
        if (tool.wait !== null && (attention === null || tool.wait < Number(attention.id))) {
            attention = { id: String(tool.wait), reason: 'question' };
        }
    }
    return {
        provider: 'agy',
        title: state.title,
        turn: state.turn,
        attention,
        tool: activeTool,
        activeSubagents: state.activeSubagents,
        backgroundScripts: null,
        schedules: null,
        ...(state.contextSupported === true && state.model != null ? { model: state.model } : {}),
        ...(state.contextSupported === true && state.context != null ? { context: state.context } : {}),
        ...(state.reasoningSupported === true ? { reasoning: null } : {}),
    };
}
