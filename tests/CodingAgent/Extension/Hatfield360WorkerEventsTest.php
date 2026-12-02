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
            import { workerEvents, boundedText } from './.claude-plugin/hatfield-360/src/worker-events.mjs';
            const state = { turn: { id: 'turn', status: 'completed' }, waits: {}, tools: {} };
            assert.deepEqual(boundedText('😀'.repeat(4001)), {text: '😀'.repeat(4000), totalLength: 4001, truncated: true});
            assert.equal(boundedText('\ud800'), null);
            let reports = workerEvents(null, state, {hook_event_name: 'SessionStart', transcript_path: '/tmp/transcript.jsonl'}, {});
            assert.equal(reports[0].kind, 'worker.capabilities');
            assert.deepEqual(reports[1], {kind: 'session.transcript', fields: {path: '/tmp/transcript.jsonl'}});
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
            JS;
        $process = new Process(['node', '--input-type=module', '-e', $script], ProjectDir::get(), ['HATFIELD_SESSION_ID' => false], timeout: 10);
        $this->assertSame(0, $process->run(), $process->getErrorOutput());
    }
}
