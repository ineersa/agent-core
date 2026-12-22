import { attentionFields, digest, object, observeAttention } from './attention.mjs';
import { id, uuid } from './protocol.mjs';
import { observeScheduleTool, prune, scheduleFields, scheduledRun, settleWakeup } from './schedule.mjs';

const switches = ['clear', 'resume'];
const boundaries = ['startup', ...switches];
const childEvents = ['SubagentStart', 'SubagentStop'];
export const text = (value, max) => typeof value === 'string' && [...value].length <= max;
const maxResponse = 1000;

// Keeps the end of the final message, where the answer usually is.
function response(value) {
    if (typeof value !== 'string' || !value.trim() || /\p{Surrogate}/u.test(value)) return null;
    const scalars = [...value];
    return scalars.length <= maxResponse ? value : '…' + scalars.slice(1 - maxResponse).join('');
}

function registry(tasks) {
    if (!Array.isArray(tasks) || tasks.length > 1024) return null;
    const shells = new Set();
    let subagents = false;
    for (const task of tasks) {
        if (!id(task?.id) || typeof task.type !== 'string' || !task.type || typeof task.status !== 'string' || !task.status) return null;
        if (task.type === 'shell' && task.status === 'running') shells.add(task.id);
        // The registry contains in-flight tasks; its IDs are not agent IDs.
        subagents ||= task.type === 'subagent' || task.type === 'teammate';
    }
    return { scripts: shells.size, subagents };
}

function observeChild(state, hook) {
    if (!id(hook.agent_id) || state.agents === null) return false;
    const key = digest(hook.agent_id);
    if (hook.hook_event_name === 'SubagentStart') {
        if (state.agents[key] === true) return false;
        // A child whose stop another hook blocked starts again.
        if (state.agents[key] === 'delivering') state.agents[key] = true;
        else if (Object.keys(state.agents).length >= 1024) state.agents = null;
        else state.agents[key] = true;
    } else {
        if (state.agents[key] !== true) return false;
        if (state.childInputs) delete state.childInputs[key];
        if (state.turn && state.turn.status !== 'working') {
            // After the main response stopped, Claude wakes with a new prompt to handle
            // this child's result: the work continues until that response settles.
            state.agents[key] = 'delivering';
        } else {
            delete state.agents[key];
            // Child samples may add uncertainty, but never clear it; processing
            // order does not establish the order in which registries were sampled.
            state.agentsUncertain ||= registry(hook.background_tasks)?.subagents === true;
        }
    }
    state.scripts = null;
    return true;
}

function normalizeReasoning(value) {
    if (typeof value !== 'string' || /\p{Surrogate}/u.test(value)) return null;
    const trimmed = value.trim();
    return trimmed !== '' && [...trimmed].length <= 64 ? trimmed : null;
}

function extractEffort(hook) {
    return object(hook?.effort) ? normalizeReasoning(hook.effort.level) : null;
}

function select(previous, hook, sequence) {
    const { source, session_id: session, prompt_id: prompt } = hook;
    if (!boundaries.includes(source)) return null;
    if (previous && (!switches.includes(source) || source !== previous.switch ||
        !((source === 'clear' && prompt == null) || (uuid(prompt) && prompt.toLowerCase() === previous.boundaries.at(-1))))) return null;
    return { session, epoch: sequence, boundaries: previous?.boundaries ?? [], ended: false, switch: null,
        model: text(hook.model, 200) && hook.model.trim() !== '' && !/\p{Surrogate}/u.test(hook.model) ? hook.model : null,
        reasoning: extractEffort(hook),
        title: null, turn: null, waits: {}, tools: {}, scripts: null, agents: {}, agentsUncertain: source === 'resume',
        // Jobs from before a clear or resume reappear after the next CronList.
        schedules: {}, wakeup: null, scheduleInventoryKnown: source === 'startup' };
}

function startTurn(state, id, trigger = {}) {
    state.turn = { id, status: 'working', ...trigger };
    state.scripts = null;
    state.waits = {};
    state.tools = {};
    // The new response receives the results the stopped children delivered.
    if (state.agents) for (const [key, value] of Object.entries(state.agents)) if (value === 'delivering') delete state.agents[key];
}

export function observe(previous, hook, secret) {
    const { session_id: session, hook_event_name: event, prompt_id: prompt } = hook;
    const sequence = (previous?.sequence ?? 0) + 1;
    const now = Date.now();
    if (!id(session) || !Number.isSafeInteger(sequence)) return null;
    let state = previous;
    let kind = 'session.snapshot';
    let refreshTitle = false;
    // Claude listed every in-flight task with this Stop, so it covers children whose starts went unrecorded.
    let registrySampled = false;
    // Claude runs UserPromptSubmit once per message. One queued until the turn ended then
    // starts its own turn, whose first hook here is a tool call or the end of the turn.
    if (state?.session === session && !state.ended && state.midTurnPrompt === true && state.turn.status !== 'working' &&
        hook.agent_id == null && uuid(prompt) && prompt !== state.turn.id && ['PreToolUse', 'Stop', 'StopFailure'].includes(event)) {
        startTurn(state, prompt);
        state.midTurnPrompt = false;
    }
    if (event === 'SessionStart' && hook.agent_id == null) {
        state = select(previous, hook, sequence);
        if (!state) return null;
        refreshTitle = true;
    } else if (state?.session !== session || state.ended) return null;
    else if (childEvents.includes(event)) {
        if (!observeChild(state, hook)) return null;
    } else if (hook.agent_id != null) {
        const key = id(hook.agent_id) ? digest(hook.agent_id) : null;
        if (key === null || state.agents?.[key] !== true) return null;
        state.childInputs ??= {};
        if (!state.childInputs[key] && Object.keys(state.childInputs).length >= 16) return null;
        const child = state.childInputs[key] ?? { waits: {}, tools: {} };
        if (!observeAttention(child, hook, sequence, secret)) return null;
        state.childInputs[key] = child;
        state.sequence = sequence;
        return { state, kind, refreshTitle, registrySampled };
    }
    else if (event === 'SessionEnd') {
        if (switches.includes(hook.reason)) {
            if (!uuid(prompt) || state.boundaries.includes(prompt.toLowerCase()) || state.boundaries.length >= 128) return null;
            state.switch = hook.reason;
            state.boundaries.push(prompt.toLowerCase());
        } else if (!['logout', 'prompt_input_exit', 'other'].includes(hook.reason)) return null;
        state.ended = true;
        kind = 'session.ended';
    } else if (!uuid(prompt)) return null;
    else if (event === 'UserPromptSubmit') {
        if (prompt === state.turn?.id) {
            // A message that arrives during a turn, or while its Stop hooks run, carries that
            // turn's prompt ID. It is only reported: the turn, even a completed one, its
            // waits, tools and schedules stay as they are.
            state.midTurnPrompt = true;
            state.sequence = sequence;
            return { state, kind, refreshTitle, registrySampled };
        }
        // Keeps midTurnPrompt: a new ID here can also be a message sent during a queued
        // message's turn that no hook has reported yet, and it can start one more turn.
        startTurn(state, prompt, scheduledRun(state, hook, secret, now) ? { trigger: 'schedule' } : {});
        refreshTitle = true;
    } else if (state.turn?.id !== prompt || state.turn.status !== 'working') return null;
    else if (event === 'Stop' && hook.stop_hook_active === false) {
        // Stop can be blocked by a different hook; it is not an interrupt signal.
        const sample = registry(hook.background_tasks);
        registrySampled = sample !== null;
        state.scripts = sample?.scripts ?? null;
        state.agentsUncertain = sample?.subagents ?? true;
        state.turn.status = 'completed';
        // Older Claude Code versions do not report the final message.
        const final = response(hook.last_assistant_message);
        if (final) state.turn.response = final;
        settleWakeup(state);
        refreshTitle = true;
    } else if (event === 'StopFailure' && typeof hook.error === 'string') {
        state.turn.status = 'failed';
        settleWakeup(state);
    } else {
        const schedule = observeScheduleTool(state, hook, secret, now);
        const attention = observeAttention(state, hook, sequence, secret);
        if (!schedule && !attention) return null;
    }
    if (event !== 'SessionStart' && event !== 'SessionEnd' && !childEvents.includes(event) && hook.agent_id == null) {
        const effort = extractEffort(hook);
        if (effort !== null) state.reasoning = effort;
    }
    if (state.ended || state.turn?.status === 'failed' || refreshTitle && event === 'Stop') {
        state.waits = {};
        state.tools = {};
    }
    prune(state, now);
    state.sequence = sequence;
    return { state, kind, refreshTitle, registrySampled };
}

export function snapshot(state) {
    const count = state.agents === null ? null : Object.keys(state.agents).length;
    return { provider: 'claude', title: state.title, turn: state.turn, ...attentionFields(state),
        ...(state.contextSupported === true && state.model != null ? { model: state.model } : {}),
        ...(state.reasoningSupported === true ? { reasoning: state.reasoning ?? null } : {}),
        activeSubagents: count === 0 && state.agentsUncertain ? null : count, backgroundScripts: state.scripts, ...scheduleFields(state) };
}
