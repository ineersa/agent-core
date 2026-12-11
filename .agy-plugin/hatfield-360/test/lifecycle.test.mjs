import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { readTranscriptTail } from '../src/agy-api.mjs';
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

    const w1 = workerEvents(null, r1.state, startHook, snap1);
    assert.deepEqual(w1.map(e => e.kind), ['worker.capabilities', 'session.transcript']);
    assert.deepEqual(w1[0].fields.events, capabilities);
    assert.ok(!capabilities.includes('session.ended'));
    r1.state.capabilitiesReported = true;
    r1.state.contextSupported = true;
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
    const w2 = workerEvents(r1.state, r2.state, preInv0, snap2, { startedTurn: r2.startedTurn });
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
    assert.equal(r3.resolvedWaitsOnResume, true);
    const w3 = workerEvents(r2.state, r3.state, { hookEventName: 'PreInvocation' }, snapshot(r3.state), { resolvedWaitsOnResume: true });
    assert.deepEqual(w3.map(e => e.kind), ['input.resolved']);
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
