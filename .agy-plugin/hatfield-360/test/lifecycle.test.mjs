import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { countActiveSubagents, inspectTranscriptUserInput, parseInteractivePrompt, parseResumedConversationId, readLocalConversationTitle, readTranscriptTail } from '../src/agy-api.mjs';
import { mkdirSync } from 'node:fs';
import { createServer as createHttpServer } from 'node:http';
import { mapTerminationReason, observe, snapshot } from '../src/lifecycle.mjs';
import { formatInboundMail } from '../src/mcp-server.mjs';
import { capabilities } from '../src/protocol.mjs';
import { workerEvents } from '../src/worker-events.mjs';

const CONV_A = '11111111-2222-4333-8444-555555555555';
const CONV_B = '22222222-2222-4333-8444-555555555555';
const CHILD = '33333333-2222-4333-8444-555555555555';

test('full AGY lifecycle emits snapshot and worker events including ask_question', () => {
    const startHook = {
        hookEventName: 'SessionStart',
        conversationId: CONV_A,
        rootConversationId: CONV_A,
        modelName: 'gemini-4-neon-high',
        transcriptPath: `/brain/${CONV_A}/.system_generated/logs/transcript_full.jsonl`,
    };
    const r1 = observe(null, startHook);
    assert.ok(r1);
    assert.equal(r1.state.session, CONV_A);
    assert.equal(r1.state.epoch, 1);
    assert.equal(r1.state.sequence, 1);
    const snap1 = snapshot(r1.state);
    assert.equal(snap1.provider, 'agy');
    assert.equal(snap1.turn, null);
    assert.equal(snap1.attention, null);
    assert.equal('reasoning' in snap1, false);

    const w1 = workerEvents(null, r1.state, startHook, snap1);
    assert.deepEqual(w1.map(e => e.kind), ['worker.capabilities', 'session.transcript']);
    assert.deepEqual(w1[0].fields.events, capabilities);
    assert.ok(!capabilities.includes('session.ended'));
    r1.state.capabilitiesReported = true;
    r1.state.contextSupported = true;
    r1.state.reasoningSupported = true;
    r1.state.transcriptReported = startHook.transcriptPath;

    // PreInvocation (invocationNum: 0) starts a turn and emits prompt.submitted.
    const preInv0 = {
        hookEventName: 'PreInvocation',
        conversationId: CONV_A,
        rootConversationId: CONV_A,
        invocationNum: 0,
        lastUserInput: 'Fix the failing test',
        modelName: 'gemini-4-neon-high',
        transcriptPath: startHook.transcriptPath,
    };
    const r2 = observe(r1.state, preInv0);
    assert.ok(r2);
    assert.equal(r2.startedTurn, true);
    assert.equal(r2.state.turn.status, 'working');
    const snap2 = snapshot(r2.state);
    assert.equal(snap2.model, 'gemini-4-neon-high');
    assert.equal('reasoning' in snap2, true);
    assert.equal(snap2.reasoning, null, 'AGY must report null rather than parsing effort from modelName');
    const w2 = workerEvents(r1.state, r2.state, preInv0, snap2, { userPromptSubmitted: r2.userPromptSubmitted });
    assert.deepEqual(w2.map(e => e.kind), ['prompt.submitted']);
    assert.equal(w2[0].fields.origin, 'unknown');
    assert.equal(w2[0].fields.text.text, 'Fix the failing test');

    // PreToolUse for ask_question sets question attention and emits input.requested.
    const preTool = {
        hookEventName: 'PreToolUse',
        conversationId: CONV_A,
        rootConversationId: CONV_A,
        toolCall: { id: 'call_1', name: 'ask_question', args: { questions: [{ question: 'Proceed?' }] } },
    };
    const r3 = observe(r2.state, preTool);
    assert.ok(r3);
    const snap3 = snapshot(r3.state);
    assert.equal(snap3.tool, 'ask_question');
    assert.deepEqual(snap3.attention, { id: String(r3.state.sequence), reason: 'question' });
    const w3 = workerEvents(r2.state, r3.state, preTool, snap3);
    assert.deepEqual(w3.map(e => e.kind), ['input.requested']);
    assert.equal(w3[0].fields.inputType, 'question');
    assert.equal(w3[0].fields.tool, 'ask_question');

    // PostToolUse clears the wait and emits input.resolved.
    const postTool = {
        hookEventName: 'PostToolUse',
        conversationId: CONV_A,
        rootConversationId: CONV_A,
        toolCall: { id: 'call_1', name: 'ask_question' },
    };
    const r4 = observe(r3.state, postTool);
    assert.ok(r4);
    const snap4 = snapshot(r4.state);
    assert.equal(snap4.attention, null);
    assert.equal(snap4.tool, null);
    const w4 = workerEvents(r3.state, r4.state, postTool, snap4);
    assert.deepEqual(w4.map(e => e.kind), ['input.resolved']);
    assert.equal(w4[0].fields.requestId, w3[0].fields.requestId);

    // Stop completes the turn with assistant response and context usage.
    const stopHook = {
        hookEventName: 'Stop',
        conversationId: CONV_A,
        rootConversationId: CONV_A,
        terminationReason: 'NO_TOOL_CALL',
        fullyIdle: true,
        error: '',
    };
    const r5 = observe(r4.state, stopHook, {
        assistantText: 'All tests are green.',
        context: { usedTokens: 9800, windowTokens: null },
    });
    assert.ok(r5);
    r5.state.activeSubagents = 0;
    const snap5 = snapshot(r5.state);
    assert.equal(snap5.turn.status, 'completed');
    assert.equal(snap5.turn.response, 'All tests are green.');
    assert.deepEqual(snap5.context, { usedTokens: 9800, windowTokens: null });
    assert.equal(snap5.activeSubagents, 0);
    const w5 = workerEvents(r4.state, r5.state, stopHook, snap5, { assistantText: 'All tests are green.' });
    assert.deepEqual(w5.map(e => e.kind), ['turn.ended']);
    assert.equal(w5[0].fields.reason, 'completed');
    assert.equal(w5[0].fields.pendingWork, false);
    assert.equal(w5[0].fields.response.text, 'All tests are green.');
    assert.equal(w5[0].fields.error, null);
});

test('resume without SessionStart lazily initializes session and subagent hooks are ignored', () => {
    const subagent = observe(null, {
        hookEventName: 'PreInvocation',
        conversationId: CHILD,
        rootConversationId: CONV_A,
        invocationNum: 0,
        lastUserInput: 'Subagent task',
    });
    assert.equal(subagent, null);

    const resumed = observe(null, {
        hookEventName: 'PreInvocation',
        conversationId: CONV_B,
        rootConversationId: CONV_B,
        invocationNum: 0,
        lastUserInput: 'Continue work',
        modelName: 'gemini-4-neon-high',
    });
    assert.ok(resumed);
    assert.equal(resumed.state.session, CONV_B);
    assert.equal(resumed.state.turn.status, 'working');
    assert.equal(resumed.startedTurn, true);
});

test('PreInvocation > 0 resolves ask_question if PostToolUse did not fire', () => {
    const r1 = observe(null, { hookEventName: 'PreInvocation', conversationId: CONV_A, invocationNum: 0, lastUserInput: 'hi' });
    r1.state.capabilitiesReported = true;
    const r2 = observe(r1.state, { hookEventName: 'PreToolUse', conversationId: CONV_A, toolCall: { id: 'q1', name: 'ask_question' } });
    const r3 = observe(r2.state, { hookEventName: 'PreInvocation', conversationId: CONV_A, invocationNum: 1 });
    assert.ok(r3);
    const w3 = workerEvents(r2.state, r3.state, { hookEventName: 'PreInvocation' }, snapshot(r3.state));
    assert.deepEqual(w3.map(e => e.kind), ['input.resolved']);
});

test('Stop and new turns emit input.resolved for interrupted ask_question waits before turn.ended', () => {
    const r1 = observe(null, { hookEventName: 'PreInvocation', conversationId: CONV_A, invocationNum: 0, lastUserInput: 'hi' });
    r1.state.capabilitiesReported = true;
    const r2 = observe(r1.state, { hookEventName: 'PreToolUse', conversationId: CONV_A, toolCall: { id: 'q1', name: 'ask_question', args: { questions: [{ question: 'Continue?' }] } } });
    const reqEvents = workerEvents(r1.state, r2.state, { hookEventName: 'PreToolUse', toolCall: { id: 'q1', name: 'ask_question', args: {} } }, snapshot(r2.state));
    assert.deepEqual(reqEvents.map(e => e.kind), ['input.requested']);
    const requestId = reqEvents[0].fields.requestId;

    // Cancelled Stop clears state.tools and emits input.resolved BEFORE turn.ended.
    const stopHook = { hookEventName: 'Stop', conversationId: CONV_A, terminationReason: 'USER_CANCELED', fullyIdle: true };
    const r3 = observe(r2.state, stopHook);
    const stopEvents = workerEvents(r2.state, r3.state, stopHook, snapshot(r3.state));
    assert.deepEqual(stopEvents.map(e => e.kind), ['input.resolved', 'turn.ended']);
    assert.equal(stopEvents[0].fields.requestId, requestId);
    assert.equal(stopEvents[1].fields.reason, 'cancelled');

    // A new turn starting without an intervening Stop also resolves the dangling wait.
    const nextPre = { hookEventName: 'PreInvocation', conversationId: CONV_A, invocationNum: 0, lastUserInput: 'new turn' };
    const r4 = observe(r2.state, nextPre);
    const nextEvents = workerEvents(r2.state, r4.state, nextPre, snapshot(r4.state), { userPromptSubmitted: r4.userPromptSubmitted });
    assert.deepEqual(nextEvents.map(e => e.kind), ['prompt.submitted', 'input.resolved']);
    assert.equal(nextEvents[1].fields.requestId, requestId);
});

test('parseResumedConversationId extracts AGY resume flags and stops at --', () => {
    assert.equal(parseResumedConversationId(['agy', `--conversation=${CONV_A}`]), CONV_A);
    assert.equal(parseResumedConversationId(['agy', '--conversation', CONV_A, '--effort=low']), CONV_A);
    assert.equal(parseResumedConversationId(['agy', `--resume=${CONV_B}`]), CONV_B);
    assert.equal(parseResumedConversationId(['agy', '-r', CONV_B]), CONV_B);
    assert.equal(parseResumedConversationId(['agy', `--conversation=${CONV_A}`, `--conversation=${CONV_B}`]), CONV_B);
    assert.equal(parseResumedConversationId(['agy', '--', `--conversation=${CONV_A}`]), null);
    assert.equal(parseResumedConversationId(['agy', '--conversation=not-a-uuid']), null);
    assert.equal(parseResumedConversationId(['agy', '--effort=low']), null);
});

test('parseInteractivePrompt detects interactive prompt flags and stops at --', () => {
    assert.equal(parseInteractivePrompt(['agy', `--conversation=${CONV_A}`]), false);
    assert.equal(parseInteractivePrompt(['agy', `--conversation=${CONV_A}`, '-i', 'Work']), true);
    assert.equal(parseInteractivePrompt(['agy', `--conversation=${CONV_A}`, '-i=Work']), true);
    assert.equal(parseInteractivePrompt(['agy', `--conversation=${CONV_A}`, '--prompt-interactive', 'Work']), true);
    assert.equal(parseInteractivePrompt(['agy', `--conversation=${CONV_A}`, '--prompt-interactive=Work']), true);
    assert.equal(parseInteractivePrompt(['agy', `--conversation=${CONV_A}`, '--', '-i', 'Work']), false);
});

test('terminationReason maps completed, cancelled, and failed accurately without response on non-completed turns', () => {
    assert.equal(mapTerminationReason('NO_TOOL_CALL', ''), 'completed');
    assert.equal(mapTerminationReason('INJECTED_RESPONSE', ''), 'completed');
    assert.equal(mapTerminationReason('USER_CANCELED', ''), 'cancelled');
    assert.equal(mapTerminationReason('ERROR', 'rate limit'), 'failed');
    assert.equal(mapTerminationReason('MAX_INVOCATIONS', ''), 'failed');
    assert.equal(mapTerminationReason('NO_TOOL_CALL', 'provider crash'), 'failed');

    const start = observe(null, { hookEventName: 'PreInvocation', conversationId: CONV_A, invocationNum: 0, lastUserInput: 'go' });
    start.state.capabilitiesReported = true;

    const cancelled = observe(start.state, { hookEventName: 'Stop', conversationId: CONV_A, terminationReason: 'USER_CANCELED', fullyIdle: true }, { assistantText: 'partial' });
    const cancelSnap = snapshot(cancelled.state);
    assert.equal(cancelSnap.turn.status, 'cancelled');
    assert.equal('response' in cancelSnap.turn, false);
    const cancelEvents = workerEvents(start.state, cancelled.state, { hookEventName: 'Stop', terminationReason: 'USER_CANCELED', fullyIdle: true }, cancelSnap);
    assert.equal(cancelEvents[0].fields.reason, 'cancelled');
    assert.equal(cancelEvents[0].fields.response, null);

    const failed = observe(start.state, { hookEventName: 'Stop', conversationId: CONV_A, terminationReason: 'ERROR', error: 'quota exceeded', fullyIdle: false });
    const failSnap = snapshot(failed.state);
    assert.equal(failSnap.turn.status, 'failed');
    assert.equal('response' in failSnap.turn, false);
    const failEvents = workerEvents(start.state, failed.state, { hookEventName: 'Stop', terminationReason: 'ERROR', error: 'quota exceeded', fullyIdle: false }, failSnap);
    assert.equal(failEvents[0].fields.reason, 'failed');
    assert.equal(failEvents[0].fields.error.text, 'quota exceeded');
    assert.equal(failEvents[0].fields.pendingWork, true);
});

test('readTranscriptTail prefers transcript_full.jsonl and extracts response and token usage', () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-tail-'));
    try {
        const compact = join(dir, 'transcript.jsonl');
        const full = join(dir, 'transcript_full.jsonl');
        writeFileSync(compact, JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'truncated...' }) + '\n');
        writeFileSync(full, [
            JSON.stringify({ type: 'USER_INPUT', content: 'hi' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'Full untruncated reply.', input_tokens: 1200, cache_read_tokens: 4800 }),
        ].join('\n') + '\n');

        const result = readTranscriptTail(compact);
        assert.equal(result.text, 'Full untruncated reply.');
        assert.deepEqual(result.context, { usedTokens: 6000, windowTokens: null });
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('formatInboundMail distinguishes peer messages, app notices, and worker copies', () => {
    const peer = formatInboundMail({ id: 'm1', from: 'heron-482', text: 'Status?', replyTo: 'm0' }, 'otter-11');
    assert.equal(peer.title, 'Agent mail from heron-482');
    assert.match(peer.body, /Message from heron-482.*message_id m1, about message_id m0/);

    const notice = formatInboundMail({ id: 'm2', from: 'hatfield-360', text: 'Worker done.', replyTo: null }, 'otter-11');
    assert.equal(notice.title, 'Hatfield 360 notice');
    assert.match(notice.body, /Hatfield 360 delivery notice \(message_id m2\)/);

    const copy = formatInboundMail({ id: 'm3', from: 'w1', to: 'w2', cc: 'otter-11', text: 'FYI', replyTo: null }, 'otter-11');
    assert.equal(copy.title, 'Agent mail copy from w1 to w2');
    assert.match(copy.body, /Copied message from w1 to w2/);
});

test('agentapi wake-up does not emit prompt.submitted while real user prompts (even identical text) do', () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-prompt-'));
    try {
        const tx = join(dir, 'transcript.jsonl');
        // In AGY, USER_INPUT is already written to transcript.jsonl before SessionStart fires.
        writeFileSync(tx, JSON.stringify({ type: 'USER_INPUT', content: 'yes' }) + '\n');

        const startHook = { hookEventName: 'SessionStart', conversationId: CONV_A, rootConversationId: CONV_A, transcriptPath: tx };
        const s1 = observe(null, startHook);
        s1.state.capabilitiesReported = true;
        s1.state.transcriptReported = tx;

        // Turn 1: real user prompt already in transcript.jsonl (no PLANNER_RESPONSE yet).
        const pre1 = { hookEventName: 'PreInvocation', conversationId: CONV_A, rootConversationId: CONV_A, invocationNum: 0, lastUserInput: 'yes', transcriptPath: tx };
        const t1 = observe(s1.state, pre1, { transcriptUserInput: inspectTranscriptUserInput(tx) });
        assert.equal(t1.startedTurn, true);
        assert.equal(t1.userPromptSubmitted, true);
        assert.deepEqual(
            workerEvents(s1.state, t1.state, pre1, snapshot(t1.state), { userPromptSubmitted: t1.userPromptSubmitted }).map(e => e.kind),
            ['prompt.submitted'],
        );

        // Turn 1 completes with PLANNER_RESPONSE.
        writeFileSync(tx, [
            JSON.stringify({ type: 'USER_INPUT', content: 'yes' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'done' }),
        ].join('\n') + '\n');
        const stop1 = observe(t1.state, { hookEventName: 'Stop', conversationId: CONV_A, rootConversationId: CONV_A, terminationReason: 'NO_TOOL_CALL', fullyIdle: true });

        // Turn 2: agentapi send-message wake-up fires PreInvocation (invocationNum: 0) with stale lastUserInput
        // and NO new USER_INPUT step in transcript.jsonl.
        const pre2 = { hookEventName: 'PreInvocation', conversationId: CONV_A, rootConversationId: CONV_A, invocationNum: 0, lastUserInput: 'yes', transcriptPath: tx };
        const t2 = observe(stop1.state, pre2, { transcriptUserInput: inspectTranscriptUserInput(tx) });
        assert.equal(t2.startedTurn, true);
        assert.equal(t2.state.turn.status, 'working');
        assert.equal(t2.userPromptSubmitted, false);
        assert.deepEqual(
            workerEvents(stop1.state, t2.state, pre2, snapshot(t2.state), { userPromptSubmitted: t2.userPromptSubmitted }).map(e => e.kind),
            [],
        );

        // Turn 2 finishes with SYSTEM_MESSAGE + PLANNER_RESPONSE, then Turn 3 has a real user prompt with identical text ("yes").
        writeFileSync(tx, [
            JSON.stringify({ type: 'USER_INPUT', content: 'yes' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'done' }),
            JSON.stringify({ type: 'SYSTEM_MESSAGE', content: 'Agent mail' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'ack' }),
            JSON.stringify({ type: 'USER_INPUT', content: 'yes' }),
        ].join('\n') + '\n');
        const stop2 = observe(t2.state, { hookEventName: 'Stop', conversationId: CONV_A, rootConversationId: CONV_A, terminationReason: 'NO_TOOL_CALL', fullyIdle: true });
        const pre3 = { hookEventName: 'PreInvocation', conversationId: CONV_A, rootConversationId: CONV_A, invocationNum: 0, lastUserInput: 'yes', transcriptPath: tx };
        const t3 = observe(stop2.state, pre3, { transcriptUserInput: inspectTranscriptUserInput(tx) });
        assert.equal(t3.userPromptSubmitted, true);
        assert.deepEqual(
            workerEvents(stop2.state, t3.state, pre3, snapshot(t3.state), { userPromptSubmitted: t3.userPromptSubmitted }).map(e => e.kind),
            ['prompt.submitted'],
        );

        // Lazy resume (no SessionStart state): agentapi wake-up has PLANNER_RESPONSE last -> no prompt.submitted.
        writeFileSync(tx, [
            JSON.stringify({ type: 'USER_INPUT', content: 'yes' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'done' }),
        ].join('\n') + '\n');
        const lazyWake = observe(null, pre2, { transcriptUserInput: inspectTranscriptUserInput(tx) });
        assert.equal(lazyWake.userPromptSubmitted, false);

        // Lazy resume on real user turn has USER_INPUT after PLANNER_RESPONSE -> emits prompt.submitted.
        writeFileSync(tx, [
            JSON.stringify({ type: 'USER_INPUT', content: 'yes' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'done' }),
            JSON.stringify({ type: 'USER_INPUT', content: 'next' }),
        ].join('\n') + '\n');
        const lazyUser = observe(null, { ...pre3, lastUserInput: 'next' }, { transcriptUserInput: inspectTranscriptUserInput(tx) });
        assert.equal(lazyUser.userPromptSubmitted, true);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('a message sent into a running turn is reported once', () => {
    // Transcript and hook order recorded from AGY 1.6.2 with "send immediately" (alt+m) during a command.
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-mid-turn-'));
    try {
        const tx = join(dir, 'transcript.jsonl');
        const entries = [];
        const add = (...types) => { entries.push(...types); writeFileSync(tx, entries.map(type => JSON.stringify({ type })).join('\n') + '\n'); };
        let state = null;
        const send = (hookEventName, lastUserInput, fields = {}) => {
            const hook = { hookEventName, conversationId: CONV_A, rootConversationId: CONV_A, lastUserInput, transcriptPath: tx, ...fields };
            const before = state;
            const result = observe(state, hook, { transcriptUserInput: inspectTranscriptUserInput(tx), assistantText: 'reply' });
            if (!result) return null;
            state = result.state;
            state.capabilitiesReported = true;
            state.transcriptReported = tx;
            return workerEvents(before, state, hook, snapshot(state), { userPromptSubmitted: result.userPromptSubmitted, assistantText: 'reply' })
                .filter(event => ['prompt.submitted', 'turn.ended'].includes(event.kind))
                .map(event => event.kind === 'turn.ended' ? event.kind : event.fields.text.text);
        };
        const stop = { terminationReason: 'NO_TOOL_CALL', fullyIdle: true };
        add('USER_INPUT');
        send('SessionStart', 'first');
        assert.deepEqual(send('PreInvocation', 'first', { invocationNum: 0 }), ['first']);
        const { turn } = state;
        add('PLANNER_RESPONSE', 'GENERIC');
        assert.equal(send('PreInvocation', 'first', { invocationNum: 1 }), null);
        add('USER_INPUT', 'PLANNER_RESPONSE');
        // Seen first at Stop when the turn makes no further model call.
        assert.deepEqual(send('Stop', 'sent now', stop), ['sent now', 'turn.ended']);
        assert.equal(state.turn.id, turn.id);
        // An internal wake-up must not report it again.
        add('SYSTEM_MESSAGE');
        assert.deepEqual(send('PreInvocation', 'sent now', { invocationNum: 0 }), []);
        // Seen first at a later model call of the same turn.
        add('PLANNER_RESPONSE', 'GENERIC', 'USER_INPUT');
        assert.deepEqual(send('PreInvocation', 'sent again', { invocationNum: 1 }), ['sent again']);
        assert.equal(send('PreInvocation', 'sent again', { invocationNum: 2 }), null);
        // Agent mail that hooks or the wake daemon deliver is a SYSTEM_MESSAGE entry, never USER_INPUT.
        add('SYSTEM_MESSAGE', 'PLANNER_RESPONSE', 'GENERIC');
        assert.equal(send('PreInvocation', 'sent again', { invocationNum: 3 }), null);
        add('SYSTEM_MESSAGE', 'PLANNER_RESPONSE');
        assert.deepEqual(send('Stop', 'sent again', stop), ['turn.ended']);
        add('USER_INPUT');
        assert.deepEqual(send('PreInvocation', 'next', { invocationNum: 0 }), ['next']);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('Stop sets activeSubagents=0 when fullyIdle=true and null when fullyIdle=false', () => {
    const start = observe(null, { hookEventName: 'PreInvocation', conversationId: CONV_A, invocationNum: 0, lastUserInput: 'go' });
    const idleStop = observe(start.state, { hookEventName: 'Stop', conversationId: CONV_A, terminationReason: 'NO_TOOL_CALL', fullyIdle: true });
    assert.equal(idleStop.state.activeSubagents, 0);
    assert.equal(idleStop.sampleSubagents, false);
    assert.equal(snapshot(idleStop.state).activeSubagents, 0);

    const busyStop = observe(start.state, { hookEventName: 'Stop', conversationId: CONV_A, terminationReason: 'NO_TOOL_CALL', fullyIdle: false });
    assert.equal(busyStop.state.activeSubagents, null);
    assert.equal(busyStop.sampleSubagents, true);
    assert.equal(snapshot(busyStop.state).activeSubagents, null);
});

test('readLocalConversationTitle reads summary DB and falls back to conversation_metadata.json', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-title-'));
    try {
        const logsDir = join(dir, 'brain', CONV_A, '.system_generated', 'logs');
        mkdirSync(logsDir, { recursive: true });
        mkdirSync(join(dir, 'cache'), { recursive: true });
        const transcriptPath = join(logsDir, 'transcript.jsonl');
        writeFileSync(transcriptPath, '');
        writeFileSync(join(dir, 'cache', 'conversation_metadata.json'), JSON.stringify({
            conversations: {
                [CONV_A]: { summary: { ID: CONV_A, Title: 'Cached Title', Preview: 'Fallback Preview' } },
                [CONV_B]: { summary: { ID: CONV_B, Title: '', Preview: 'Preview Only' } },
            },
        }));

        assert.equal(await readLocalConversationTitle(CONV_A, transcriptPath), 'Cached Title');
        assert.equal(await readLocalConversationTitle(CONV_B, join(dir, 'brain', CONV_B, '.system_generated', 'logs', 'transcript.jsonl')), 'Preview Only');

        // When conversation_summaries.db is present, it takes precedence (live updated before cache flush).
        const { DatabaseSync } = await import('node:sqlite');
        const db = new DatabaseSync(join(dir, 'conversation_summaries.db'));
        db.exec('CREATE TABLE conversation_summaries (conversation_id TEXT PRIMARY KEY, title TEXT NOT NULL DEFAULT "", preview TEXT NOT NULL DEFAULT "")');
        db.prepare('INSERT INTO conversation_summaries (conversation_id, title, preview) VALUES (?, ?, ?)').run(CONV_A, 'Live DB Title', 'Old preview');
        db.close();

        assert.equal(await readLocalConversationTitle(CONV_A, transcriptPath), 'Live DB Title');
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('countActiveSubagents treats proto3 empty {} response from ListConversations as 0', async () => {
    const server = createHttpServer((req, res) => {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end('{}');
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address();
    const prevAddr = process.env.ANTIGRAVITY_LS_ADDRESS;
    const prevCsrf = process.env.ANTIGRAVITY_CSRF_TOKEN;
    process.env.ANTIGRAVITY_LS_ADDRESS = `127.0.0.1:${port}`;
    process.env.ANTIGRAVITY_CSRF_TOKEN = 'test-csrf';
    try {
        const count = await countActiveSubagents(CONV_A, performance.now() + 2000);
        assert.equal(count, 0);
    } finally {
        if (prevAddr === undefined) delete process.env.ANTIGRAVITY_LS_ADDRESS;
        else process.env.ANTIGRAVITY_LS_ADDRESS = prevAddr;
        if (prevCsrf === undefined) delete process.env.ANTIGRAVITY_CSRF_TOKEN;
        else process.env.ANTIGRAVITY_CSRF_TOKEN = prevCsrf;
        server.close();
    }
});
