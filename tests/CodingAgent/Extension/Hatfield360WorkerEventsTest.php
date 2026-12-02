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
}
