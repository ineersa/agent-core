<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class Hatfield360WorkerEventsTest extends TestCase
{
    public function testAcceptedClaudeObservationsMapWithoutInventingOriginOrCancellation(): void
    {
        $script = <<<'JS'
            import assert from 'node:assert/strict';
            import { workerEvents, boundedText, pendingWork } from './.claude-plugin/hatfield-360/src/worker-events.mjs';
            import { observe } from './.claude-plugin/hatfield-360/src/lifecycle.mjs';
            const state = { turn: { id: 'turn', status: 'completed' }, waits: {}, tools: {} };
            assert.deepEqual(boundedText('😀'.repeat(4001)), {text: '😀'.repeat(4000), totalLength: 4001, truncated: true});
            assert.equal(boundedText('\ud800'), null);
            let reports = workerEvents(null, state, {hook_event_name: 'SessionStart', transcript_path: '/tmp/transcript.jsonl'}, {});
            assert.equal(reports[0].kind, 'worker.capabilities');
            assert.deepEqual(reports[1], {kind: 'session.transcript', fields: {path: '/tmp/transcript.jsonl'}});
            state.capabilitiesReported = true;
            state.transcriptReported = state.transcriptPath;
            reports = workerEvents(state, structuredClone(state), {hook_event_name: 'UserPromptSubmit', prompt: 'user or automatic'}, {});
            assert.deepEqual(reports[0], {kind: 'prompt.submitted', fields: {origin: 'unknown', text: boundedText('user or automatic')}});
            const waiting = {...state, tools: {tool: {name: 'AskUserQuestion', wait: 12}}};
            reports = workerEvents(state, waiting, {hook_event_name: 'PreToolUse', tool_input: {questions: ['Which?']}}, {});
            assert.deepEqual(reports[0], {kind: 'input.requested', fields: {requestId: '12', inputType: 'question', tool: 'AskUserQuestion', prompt: boundedText('{"questions":["Which?"]}')}});
            assert.deepEqual(workerEvents(waiting, state, {hook_event_name: 'PostToolUse'}, {}), [{kind: 'input.resolved', fields: {requestId: '12'}}]);
            reports = workerEvents(state, {...state, turn: {id: 'turn', status: 'failed'}}, {hook_event_name: 'StopFailure', error: 'real provider error'}, {});
            assert.equal(reports[0].fields.reason, 'failed');
            assert.deepEqual(reports[0].fields.error, boundedText('real provider error'));
            assert.equal(reports[0].fields.pendingWork, null);
            assert.equal(reports[0].fields.cancelledBy, null);
            reports = workerEvents(state, state, {hook_event_name: 'Stop', last_assistant_message: 'full reply'}, {backgroundScripts: 1});
            assert.equal(reports[0].fields.pendingWork, true);
            assert.deepEqual(reports[0].fields.response, boundedText('full reply'));
            const empty = {activeSubagents: 0, backgroundScripts: 0};
            assert.equal(pendingWork({scheduleInventoryKnown: true}, {background_tasks: []}, empty), false);
            assert.equal(pendingWork({}, {background_tasks: []}, empty), null);
            assert.equal(pendingWork({}, {background_tasks: [], session_crons: [{id: 'cron'}]}, empty), true);
            for (const type of ['subagent', 'teammate', 'monitor', 'workflow', 'mcp']) {
                assert.equal(pendingWork({}, {background_tasks: [{id: 'job', type, status: 'running'}]}, empty), true);
            }
            assert.equal(workerEvents(state, state, {hook_event_name: 'Stop'}, {})[0].fields.response, null);
            assert.deepEqual(workerEvents(state, structuredClone(state), {hook_event_name: 'UserPromptSubmit', prompt: '\ud800'}, {}), []);
            const prompt_id = '44444444-4444-4444-8444-555555555555';
            const base = {session_id: 's', prompt_id};
            let active = observe(null, {session_id: 's', hook_event_name: 'SessionStart', source: 'startup'}, 'secret').state;
            active.capabilitiesReported = true;
            active = observe(active, {...base, hook_event_name: 'UserPromptSubmit'}, 'secret').state;
            for (const [tool_name, tool_input, tool_response] of [['CronList', {}, {jobs: []}], ['Write', {content: 'x'.repeat(20000)}, {}]]) {
                const tool = {...base, tool_name, tool_input, tool_use_id: tool_name};
                active = observe(active, {...tool, hook_event_name: 'PreToolUse'}, 'secret').state;
                active = observe(active, {...tool, hook_event_name: 'PermissionRequest'}, 'secret').state;
                assert.equal(Object.values(active.tools)[0].wait > 0, true);
                const before = structuredClone(active);
                const hook = {...tool, hook_event_name: 'PostToolUse', tool_response};
                active = observe(active, hook, 'secret').state;
                assert.deepEqual(active.tools, {});
                assert.equal(workerEvents(before, active, hook, {}).some(event => event.kind === 'input.resolved'), true);
            }
            for (const agent_id of ['child-a', 'child-b']) {
                active = observe(active, {...base, agent_id, hook_event_name: 'SubagentStart'}, 'secret').state;
                const tool = {session_id: 's', agent_id, tool_name: 'AskUserQuestion', tool_use_id: 'same-tool', tool_input: {questions: ['Which?']}};
                const before = structuredClone(active);
                const hook = {...tool, hook_event_name: 'PreToolUse'};
                active = observe(active, hook, 'secret').state;
                reports = workerEvents(before, active, hook, {});
                assert.equal(reports[0].kind, 'input.requested');
                assert.equal(reports[0].fields.tool, 'AskUserQuestion');
                assert.equal(active.turn.id, prompt_id);
            }
            const beforeChildEnd = structuredClone(active);
            const end = {...base, agent_id: 'child-a', hook_event_name: 'SubagentStop'};
            active = observe(active, end, 'secret').state;
            assert.equal(workerEvents(beforeChildEnd, active, end, {})[0].kind, 'input.resolved');
            assert.equal(Object.keys(active.childInputs).length, 1);
            assert.equal(observe(active, {...base, agent_id: 'child-a', hook_event_name: 'PreToolUse', tool_name: 'AskUserQuestion', tool_use_id: 'late'}, 'secret'), null);
            JS;
        $process = new Process(['node', '--input-type=module', '-e', $script], ProjectDir::get(), ['HATFIELD_SESSION_ID' => false], timeout: 10);
        $this->assertSame(0, $process->run(), $process->getErrorOutput());
    }

    public function testClaudeMessagesSentDuringATurnAreReportedOnceAndKeepTheTurn(): void
    {
        // Hook order and fields recorded from Claude Code 2.1.355: a message sent during a turn
        // carries that turn's prompt ID, and one queued until the turn ends then starts a turn
        // with a new prompt ID and no UserPromptSubmit of its own.
        $script = <<<'JS'
            import assert from 'node:assert/strict';
            import { workerEvents, boundedText } from './.claude-plugin/hatfield-360/src/worker-events.mjs';
            import { observe, snapshot } from './.claude-plugin/hatfield-360/src/lifecycle.mjs';
            const id = n => `55555555-5555-4555-8555-55555555555${n}`;
            let state = null;
            const start = () => { state = null; send('SessionStart', undefined, {source: 'startup'}); };
            // Returns the reported events, or null when the plugin ignores the hook.
            const send = (event, turn, fields = {}) => {
                const hook = {session_id: 's', hook_event_name: event, prompt_id: turn, ...fields};
                const before = state && structuredClone(state);
                const result = observe(state && structuredClone(state), hook, 'secret');
                if (!result) return null;
                state = result.state;
                state.capabilitiesReported = true;
                return workerEvents(before, state, hook, snapshot(state));
            };
            const prompt = (turn, text) => send('UserPromptSubmit', turn, {prompt: text});
            const submitted = text => [{kind: 'prompt.submitted', fields: {origin: 'unknown', text: boundedText(text)}}];
            const stop = (turn, reply) => send('Stop', turn, {stop_hook_active: false, last_assistant_message: reply, background_tasks: []});
            const tool = {tool_name: 'Bash', tool_input: {command: 'sleep 12'}, tool_use_id: 'toolu_1'};
            const ended = (turn, text) => [['turn.ended', turn, text]];
            const ends = events => events.map(event => [event.kind, event.fields.turnId, event.fields.response.text]);

            // Without a message during a turn, an unknown prompt ID never starts one.
            start();
            prompt(id(1), 'Run the command');
            stop(id(1), 'one');
            prompt(id(2), 'next');
            stop(id(2), 'two');
            assert.equal(stop(id(3), 'unknown'), null);
            assert.equal(send('PreToolUse', id(3), tool), null);

            // During a tool call that waits for permission: only the message is reported.
            start();
            assert.deepEqual(prompt(id(1), 'Run the command'), submitted('Run the command'));
            send('PreToolUse', id(1), tool);
            send('PermissionRequest', id(1), tool);
            state.scripts = 1;
            const running = structuredClone(state);
            for (const text of [
                'TYPED-MID',
                '<channel source="h360" from="lead" message_id="m">\nnote\n</channel>',
                '<task-notification>\n<task-id>b1</task-id>\n</task-notification>',
            ]) assert.deepEqual(prompt(id(1), text), submitted(text));
            assert.deepEqual({...state, sequence: 0, midTurnPrompt: false}, {...running, sequence: 0, midTurnPrompt: false});
            assert.deepEqual(send('PostToolUse', id(1), tool).map(event => event.kind), ['input.resolved']);
            assert.deepEqual(stop(id(1), 'one').map(event => event.fields.turnId), [id(1)]);
            assert.deepEqual(prompt(id(2), 'next'), submitted('next'));
            assert.equal(state.turn.id, id(2));

            // Queued until the turn ended: its own turn ends without a second prompt report.
            start();
            prompt(id(4), 'story');
            prompt(id(4), 'queued');
            assert.equal(stop(id(5), 'too early'), null, 'The turn still runs.');
            stop(id(4), 'story text');
            assert.equal(send('PostToolUse', id(5), tool), null, 'Not the first hook of a turn.');
            assert.deepEqual(ends(stop(id(5), 'queued reply')), ended(id(5), 'queued reply'));
            assert.equal(stop(id(6), 'unknown'), null, 'Only one turn starts this way.');

            // Sent while another Stop hook still runs: the ended turn stays as it was.
            start();
            prompt(id(1), 'one');
            assert.deepEqual(ends(stop(id(1), 'one done')), ended(id(1), 'one done'));
            const done = structuredClone(state);
            assert.deepEqual(prompt(id(1), 'late'), submitted('late'));
            assert.deepEqual({...state, sequence: 0, midTurnPrompt: false}, {...done, sequence: 0, midTurnPrompt: false});
            assert.deepEqual(ends(stop(id(2), 'late done')), ended(id(2), 'late done'));

            // Sent during a queued message's turn before any other hook of that turn.
            start();
            prompt(id(1), 'story');
            assert.deepEqual(prompt(id(1), 'Q1'), submitted('Q1'));
            assert.deepEqual(ends(stop(id(1), 'story text')), ended(id(1), 'story text'));
            assert.deepEqual(prompt(id(2), 'Q2'), submitted('Q2'));
            assert.deepEqual(ends(stop(id(2), 'Q1 done')), ended(id(2), 'Q1 done'));
            assert.deepEqual(ends(stop(id(3), 'Q2 done')), ended(id(3), 'Q2 done'));

            // The same with a tool call first, and with a failure.
            prompt(id(7), 'story');
            prompt(id(7), 'queued');
            stop(id(7), 'story text');
            assert.deepEqual(send('PreToolUse', id(8), tool), []);
            assert.deepEqual(state.turn, {id: id(8), status: 'working'});
            prompt(id(8), 'queued again');
            stop(id(8), 'done');
            assert.equal(send('StopFailure', id(9), {error: 'rate_limit'})[0].fields.reason, 'failed');
            JS;
        $process = new Process(['node', '--input-type=module', '-e', $script], ProjectDir::get(), ['HATFIELD_SESSION_ID' => false], timeout: 10);
        $this->assertSame(0, $process->run(), $process->getErrorOutput());
    }
}
