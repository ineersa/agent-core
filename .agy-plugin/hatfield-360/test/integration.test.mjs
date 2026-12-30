import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { chmodSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { createInterface } from 'node:readline';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const pluginRoot = dirname(dirname(fileURLToPath(import.meta.url)));
const LAUNCH_ID = '11111111-2222-4333-8444-555555555555';
const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
const CONV_ID = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

function runHook(env, stdin, args = []) {
    return new Promise((resolve, reject) => {
        const child = spawn(process.execPath, [join(pluginRoot, 'src', 'hook.mjs'), ...args], {
            env: { PATH: process.env.PATH, ...env },
            stdio: ['pipe', 'pipe', 'pipe'],
        });
        let stdout = '';
        let stderr = '';
        child.stdout.on('data', c => { stdout += c.toString('utf8'); });
        child.stderr.on('data', c => { stderr += c.toString('utf8'); });
        child.once('error', reject);
        child.once('close', code => resolve({ code, stdout, stderr }));
        child.stdin.end(stdin);
    });
}

test('hook.mjs sends ordered v1 status and worker events over Unix socket and emits empty stdout', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-hook-'));
    chmodSync(dir, 0o700);
    const sock = join(dir, 'status.sock');
    const transcript = join(dir, 'transcript.jsonl');
    const transcriptFull = join(dir, 'transcript_full.jsonl');
    writeFileSync(transcript, '');
    writeFileSync(transcriptFull, JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'Done!', input_tokens: 500, cache_read_tokens: 1500 }) + '\n');

    const received = [];
    const server = createServer(socket => {
        createInterface({ input: socket }).on('line', line => {
            const msg = JSON.parse(line);
            received.push(msg);
            const reply = msg.kind === 'worker.capabilities'
                ? { ok: true, status: 'accepted', capabilities: ['snapshot.context', 'snapshot.reasoning'] }
                : { ok: true, status: 'accepted' };
            socket.write(JSON.stringify(reply) + '\n');
        });
    });

    await new Promise(resolve => server.listen(sock, resolve));
    try {
        const env = {
            H360_STATUS_ENDPOINT: sock,
            H360_STATUS_LAUNCH_ID: LAUNCH_ID,
            H360_STATUS_TOKEN: TOKEN,
        };

        const r1 = await runHook(env, JSON.stringify({
            hookEventName: 'SessionStart',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            modelName: 'gemini-4-neon-high',
            transcriptPath: transcript,
        }));
        assert.equal(r1.code, 0, r1.stderr);
        assert.equal(r1.stdout, '');

        writeFileSync(transcript, JSON.stringify({ type: 'USER_INPUT', content: 'Build it' }) + '\n');
        const r2 = await runHook(env, JSON.stringify({
            hookEventName: 'PreInvocation',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            invocationNum: 0,
            lastUserInput: 'Build it',
            modelName: 'gemini-4-neon-high',
            transcriptPath: transcript,
        }));
        assert.equal(r2.code, 0, r2.stderr);
        assert.equal(r2.stdout, '');

        const r3 = await runHook(env, JSON.stringify({
            hookEventName: 'PreToolUse',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            toolCall: { id: 'c1', name: 'ask_question', args: { questions: [{ question: 'Ready?' }] } },
        }));
        assert.equal(r3.code, 0, r3.stderr);
        assert.equal(r3.stdout, '');

        const r4 = await runHook(env, JSON.stringify({
            hookEventName: 'PostToolUse',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            toolCall: { id: 'c1', name: 'ask_question' },
        }));
        assert.equal(r4.code, 0, r4.stderr);
        assert.equal(r4.stdout, '');

        // A message sent into the running turn is first visible at its Stop.
        const sentDuringTurn = [
            JSON.stringify({ type: 'USER_INPUT', content: 'Build it' }),
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: '' }),
            JSON.stringify({ type: 'USER_INPUT', content: 'Also lint' }),
        ];
        writeFileSync(transcript, sentDuringTurn.join('\n') + '\n');
        const r5 = await runHook(env, JSON.stringify({
            hookEventName: 'Stop',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            lastUserInput: 'Also lint',
            terminationReason: 'NO_TOOL_CALL',
            fullyIdle: true,
            error: '',
            transcriptPath: transcript,
        }));
        assert.equal(r5.code, 0, r5.stderr);
        assert.equal(r5.stdout, '');

        const r6 = await runHook(env, JSON.stringify({ title: 'Build done', body: 'All green' }), ['--notify']);
        assert.equal(r6.code, 0, r6.stderr);
        assert.equal(r6.stdout, '');

        // Simulated agentapi wake-up: PLANNER_RESPONSE was appended, no new USER_INPUT.
        writeFileSync(transcript, [
            ...sentDuringTurn,
            JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'Done!' }),
        ].join('\n') + '\n');
        const r7 = await runHook(env, JSON.stringify({
            hookEventName: 'PreInvocation',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            invocationNum: 0,
            lastUserInput: 'Also lint',
            modelName: 'gemini-4-neon-high',
            transcriptPath: transcript,
        }));
        assert.equal(r7.code, 0, r7.stderr);
        assert.equal(r7.stdout, '');

        const kinds = received.map(m => m.kind);
        assert.deepEqual(kinds, [
            'session.snapshot',
            'worker.capabilities',
            'session.transcript',
            'session.snapshot',
            'prompt.submitted',
            'session.snapshot',
            'input.requested',
            'session.snapshot',
            'input.resolved',
            'prompt.submitted',
            'turn.ended',
            'session.snapshot',
            'notification',
            'session.snapshot',
        ]);
        // Sequences must be strictly increasing across all frames.
        for (let i = 1; i < received.length; ++i) {
            assert.ok(received[i].sequence > received[i - 1].sequence);
            assert.equal(received[i].launchId, LAUNCH_ID);
            assert.equal(received[i].sessionId, CONV_ID);
        }
        const firstSnap = received[0];
        assert.equal('reasoning' in firstSnap, false, 'First snapshot before negotiation must omit reasoning');
        const finalSnap = received[11];
        assert.equal(finalSnap.provider, 'agy');
        assert.equal(finalSnap.turn.status, 'completed');
        assert.equal(finalSnap.turn.response, 'Done!');
        assert.equal(finalSnap.activeSubagents, 0);
        assert.equal(finalSnap.model, 'gemini-4-neon-high');
        assert.equal('reasoning' in finalSnap, true);
        assert.equal(finalSnap.reasoning, null);
        assert.deepEqual(finalSnap.context, { usedTokens: 2000, windowTokens: null });

        assert.equal(received[9].text.text, 'Also lint');
        const turnEnded = received[10];
        assert.equal(turnEnded.reason, 'completed');
        assert.equal(turnEnded.response.text, 'Done!');
        assert.equal(turnEnded.pendingWork, false);

        const notif = received[12];
        assert.equal(notif.title, 'Build done');
        assert.equal(notif.body, 'All green');
    } finally {
        server.close();
        rmSync(dir, { recursive: true, force: true });
    }
});

test('mcp-server.mjs exposes lead tools, forwards mail requests, and delivers inbound mail via agentapi', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-mcp-'));
    chmodSync(dir, 0o700);
    const mailSock = join(dir, 'mail.sock');
    const statusSock = join(dir, 'status.sock');
    const deliveredLog = join(dir, 'delivered.jsonl');

    // Fake ANTIGRAVITY_AGENTAPI_EXE recording send-message arguments.
    const fakeExe = join(dir, 'fake-agy');
    writeFileSync(fakeExe, `#!/usr/bin/env node
import { appendFileSync } from 'node:fs';
appendFileSync(${JSON.stringify(deliveredLog)}, JSON.stringify({ argv: process.argv.slice(2), conv: process.env.ANTIGRAVITY_CONVERSATION_ID }) + '\\n');
`);
    chmodSync(fakeExe, 0o755);

    // Pre-write launch state so mcp-server knows the active conversationId.
    const stateFile = join(dir, `node-agy-status-${LAUNCH_ID}.json`);
    writeFileSync(stateFile, JSON.stringify({
        session: CONV_ID,
        epoch: 1,
        sequence: 1,
        model: null,
        title: null,
        turn: null,
        tools: {},
        activeSubagents: null,
        context: null,
    }), { mode: 0o600 });

    let mailSocket = null;
    const mailRequests = [];
    const mailServer = createServer(socket => {
        mailSocket = socket;
        createInterface({ input: socket }).on('line', line => {
            const req = JSON.parse(line);
            mailRequests.push(req);
            if (req.type === 'hello') {
                socket.write(JSON.stringify({ type: 'hello', ok: true, name: 'lead-1', worker: false }) + '\n');
            } else if (req.type === 'agents') {
                socket.write(JSON.stringify({
                    type: 'result',
                    id: req.id,
                    ok: true,
                    agents: [{ name: 'lead-1', you: true, yours: false, worker: false, lead: null, provider: 'agy', project: 'demo', cwd: '/demo', title: 'Main', state: 'working', receiving: true }],
                    folders: ['demo'],
                }) + '\n');
            } else if (req.type === 'start') {
                socket.write(JSON.stringify({ type: 'result', id: req.id, ok: true, worker: 'hawk-9' }) + '\n');
            } else if (req.type === 'resume') {
                const reply = req.prompt === 'with-meta'
                    ? { provider: 'claude', requested: { model: 'opus', reasoning: null } }
                    : req.prompt === 'unknown-req'
                        ? { provider: 'hatfield', requested: null }
                        : req.prompt === 'malformed'
                            ? { provider: 42, requested: 'bad' }
                            : {};
                socket.write(JSON.stringify({ type: 'result', id: req.id, ok: true, worker: 'hawk-9', ...reply }) + '\n');
            }
        });
    });

    await new Promise(resolve => mailServer.listen(mailSock, resolve));
    const child = spawn(process.execPath, [join(pluginRoot, 'src', 'mcp-server.mjs')], {
        env: {
            PATH: process.env.PATH,
            H360_MAIL_ENDPOINT: mailSock,
            H360_STATUS_ENDPOINT: statusSock,
            H360_STATUS_LAUNCH_ID: LAUNCH_ID,
            H360_STATUS_TOKEN: TOKEN,
            ANTIGRAVITY_LS_ADDRESS: '127.0.0.1:1',
            ANTIGRAVITY_CSRF_TOKEN: 'test-token',
            ANTIGRAVITY_AGENTAPI_EXE: fakeExe,
        },
        stdio: ['pipe', 'pipe', 'pipe'],
    });

    const responses = new Map();
    const notifications = [];
    const rl = createInterface({ input: child.stdout });
    rl.on('line', line => {
        const msg = JSON.parse(line);
        if (msg.id !== undefined) responses.get(msg.id)?.(msg);
        else notifications.push(msg);
    });

    const sendRpc = msg => new Promise(resolve => {
        responses.set(msg.id, resolve);
        child.stdin.write(JSON.stringify(msg) + '\n');
    });

    try {
        const init = await sendRpc({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } } });
        assert.equal(init.result.serverInfo.name, 'h360');
        child.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');

        const listed = await sendRpc({ jsonrpc: '2.0', id: 2, method: 'tools/list' });
        const toolNames = listed.result.tools.map(t => t.name);
        assert.deepEqual(toolNames, ['list_peers', 'message_peer', 'start_worker', 'resume_worker', 'stop_worker', 'read_worker', 'close_worker', 'h360_notify']);

        const started = await sendRpc({
            jsonrpc: '2.0',
            id: 3,
            method: 'tools/call',
            params: { name: 'start_worker', arguments: { provider: 'agy', folder: 'demo', prompt: 'Check tests', model: 'flash', reasoning: 'low' } },
        });
        assert.equal(started.result.isError, undefined);
        assert.match(started.result.content[0].text, /Started worker hawk-9 \(provider: agy; requested model: flash; requested effort: low\)\./);

        const resumedLegacy = await sendRpc({
            jsonrpc: '2.0',
            id: 4,
            method: 'tools/call',
            params: { name: 'resume_worker', arguments: { name: 'hawk-9' } },
        });
        assert.equal(resumedLegacy.result.content[0].text, 'Resumed worker hawk-9.');

        const resumedMeta = await sendRpc({
            jsonrpc: '2.0',
            id: 5,
            method: 'tools/call',
            params: { name: 'resume_worker', arguments: { name: 'hawk-9', prompt: 'with-meta' } },
        });
        assert.equal(resumedMeta.result.content[0].text, 'Resumed worker hawk-9 (provider: claude; requested model: opus; requested effort: none requested).');

        const resumedUnknown = await sendRpc({
            jsonrpc: '2.0',
            id: 6,
            method: 'tools/call',
            params: { name: 'resume_worker', arguments: { name: 'hawk-9', prompt: 'unknown-req' } },
        });
        assert.equal(resumedUnknown.result.content[0].text, 'Resumed worker hawk-9 (provider: hatfield; requested model/effort: unknown).');

        const resumedMalformed = await sendRpc({
            jsonrpc: '2.0',
            id: 7,
            method: 'tools/call',
            params: { name: 'resume_worker', arguments: { name: 'hawk-9', prompt: 'malformed' } },
        });
        assert.equal(resumedMalformed.result.content[0].text, 'Resumed worker hawk-9.');

        // Push an inbound mail frame from Hatfield 360 and verify agentapi send-message runs.
        assert.ok(mailSocket);
        mailSocket.write(JSON.stringify({
            type: 'mail',
            message: { id: 'msg-42', from: 'hatfield-360', text: 'Worker hawk-9 finished.', replyTo: null },
        }) + '\n');

        let delivered = null;
        const deadline = Date.now() + 5000;
        while (Date.now() < deadline) {
            try {
                const raw = readFileSync(deliveredLog, 'utf8').trim();
                if (raw) { delivered = JSON.parse(raw); break; }
            } catch { /* wait for child process */ }
            await new Promise(r => setTimeout(r, 50));
        }
        assert.ok(delivered, 'expected inbound mail to be delivered via agentapi');
        assert.equal(delivered.conv, CONV_ID);
        assert.equal(delivered.argv[0], 'agentapi');
        assert.equal(delivered.argv[1], 'send-message');
        assert.equal(delivered.argv[2], '--title=Hatfield 360 notice');
        assert.equal(delivered.argv[3], CONV_ID);
        assert.match(delivered.argv[4], /Worker hawk-9 finished\./);
        assert.ok(notifications.some(n => n.method === 'notifications/tools/list_changed'));
    } finally {
        child.stdin.end();
        await new Promise(resolve => child.once('close', resolve));
        mailServer.close();
        rmSync(dir, { recursive: true, force: true });
    }
});

test('inbound mail without ANTIGRAVITY_LS_ADDRESS queues to inbox and is drained by hooks and wake-daemon.mjs', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-inbox-'));
    chmodSync(dir, 0o700);
    const mailSock = join(dir, 'mail.sock');
    const statusSock = join(dir, 'status.sock');
    const transcript = join(dir, 'transcript.jsonl');
    const deliveredLog = join(dir, 'wake-delivered.jsonl');
    writeFileSync(transcript, JSON.stringify({ type: 'USER_INPUT', content: 'start' }) + '\n');

    const fakeExe = join(dir, 'fake-agy');
    writeFileSync(fakeExe, `#!/usr/bin/env node
import { appendFileSync } from 'node:fs';
appendFileSync(${JSON.stringify(deliveredLog)}, JSON.stringify({ argv: process.argv.slice(2) }) + '\\n');
`);
    chmodSync(fakeExe, 0o755);

    const statusFrames = [];
    const statusServer = createServer(socket => {
        createInterface({ input: socket }).on('line', line => {
            statusFrames.push(JSON.parse(line));
            socket.write(JSON.stringify({ ok: true, status: 'accepted' }) + '\n');
        });
    });

    let mailSocket = null;
    const mailServer = createServer(socket => {
        mailSocket = socket;
        createInterface({ input: socket }).on('line', line => {
            const req = JSON.parse(line);
            if (req.type === 'hello') {
                socket.write(JSON.stringify({ type: 'hello', ok: true, name: 'lead-1', worker: false }) + '\n');
            } else if (req.type === 'start') {
                socket.write(JSON.stringify({ type: 'result', id: req.id, ok: true, worker: 'hawk-9' }) + '\n');
            }
        });
    });

    await new Promise(r => statusServer.listen(statusSock, r));
    await new Promise(r => mailServer.listen(mailSock, r));

    // Launch mcp-server.mjs WITHOUT ANTIGRAVITY_LS_ADDRESS / ANTIGRAVITY_CSRF_TOKEN (real AGY CLI env).
    const mcp = spawn(process.execPath, [join(pluginRoot, 'src', 'mcp-server.mjs')], {
        env: {
            PATH: process.env.PATH,
            H360_MAIL_ENDPOINT: mailSock,
            H360_STATUS_ENDPOINT: statusSock,
            H360_STATUS_LAUNCH_ID: LAUNCH_ID,
            H360_STATUS_TOKEN: TOKEN,
        },
        stdio: ['pipe', 'pipe', 'pipe'],
    });
    const responses = new Map();
    createInterface({ input: mcp.stdout }).on('line', line => {
        const msg = JSON.parse(line);
        if (msg.id !== undefined) responses.get(msg.id)?.(msg);
    });
    const sendRpc = msg => new Promise(resolve => {
        responses.set(msg.id, resolve);
        mcp.stdin.write(JSON.stringify(msg) + '\n');
    });

    let daemon = null;
    try {
        await sendRpc({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } } });
        mcp.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');

        const connectDeadline = Date.now() + 5000;
        while (!mailSocket && Date.now() < connectDeadline) await new Promise(r => setTimeout(r, 25));
        assert.ok(mailSocket);

        // start_worker includes wake-daemon hint when daemon is not yet running.
        const started = await sendRpc({
            jsonrpc: '2.0',
            id: 2,
            method: 'tools/call',
            params: { name: 'start_worker', arguments: { provider: 'agy', folder: 'demo', prompt: 'Go' } },
        });
        assert.match(started.result.content[0].text, /wake-daemon\.mjs/);

        // 1. Push mail #1 -> mcp-server queues to inbox -> PreInvocation hook drains via injectSteps.
        mailSocket.write(JSON.stringify({
            type: 'mail',
            message: { id: 'inbox-1', from: 'hawk-9', text: 'Need decision', replyTo: null },
        }) + '\n');
        await new Promise(r => setTimeout(r, 150));

        const hookEnv = { H360_STATUS_ENDPOINT: statusSock, H360_STATUS_LAUNCH_ID: LAUNCH_ID, H360_STATUS_TOKEN: TOKEN };
        const pre = await runHook(hookEnv, JSON.stringify({
            hookEventName: 'PreInvocation',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            invocationNum: 0,
            lastUserInput: 'start',
            transcriptPath: transcript,
        }));
        assert.equal(pre.code, 0, pre.stderr);
        const preJson = JSON.parse(pre.stdout);
        assert.match(preJson.injectSteps[0].systemMessage.systemMessage, /Need decision/);

        // 2. Push mail #2 -> Stop hook drains via decision:"continue" and suppresses premature turn.ended.
        mailSocket.write(JSON.stringify({
            type: 'mail',
            message: { id: 'inbox-2', from: 'hatfield-360', text: 'Worker hawk-9 finished.', replyTo: null },
        }) + '\n');
        await new Promise(r => setTimeout(r, 150));

        const stopCountBefore = statusFrames.filter(f => f.kind === 'turn.ended').length;
        const stopWithMail = await runHook(hookEnv, JSON.stringify({
            hookEventName: 'Stop',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            terminationReason: 'NO_TOOL_CALL',
            fullyIdle: true,
            transcriptPath: transcript,
        }));
        assert.equal(stopWithMail.code, 0, stopWithMail.stderr);
        const stopJson = JSON.parse(stopWithMail.stdout);
        assert.equal(stopJson.decision, 'continue');
        assert.match(stopJson.reason, /Worker hawk-9 finished\./);
        assert.equal(statusFrames.filter(f => f.kind === 'turn.ended').length, stopCountBefore);

        // 3. Start wake-daemon.mjs (with ANTIGRAVITY_LS_ADDRESS, as under run_command IsDaemon:true).
        daemon = spawn(process.execPath, [join(pluginRoot, 'src', 'wake-daemon.mjs')], {
            env: {
                PATH: process.env.PATH,
                H360_STATUS_ENDPOINT: statusSock,
                H360_STATUS_LAUNCH_ID: LAUNCH_ID,
                ANTIGRAVITY_CONVERSATION_ID: CONV_ID,
                ANTIGRAVITY_LS_ADDRESS: '127.0.0.1:9999',
                ANTIGRAVITY_CSRF_TOKEN: 'csrf',
                ANTIGRAVITY_AGENTAPI_EXE: fakeExe,
            },
            stdio: ['ignore', 'pipe', 'pipe'],
        });
        await new Promise(resolve => daemon.stdout.once('data', resolve));

        // Second start_worker call omits the wake-daemon hint now that the daemon is alive.
        const startedAgain = await sendRpc({
            jsonrpc: '2.0',
            id: 3,
            method: 'tools/call',
            params: { name: 'start_worker', arguments: { provider: 'agy', folder: 'demo', prompt: 'Go 2' } },
        });
        assert.doesNotMatch(startedAgain.result.content[0].text, /wake-daemon\.mjs/);

        // Push mail #3 while idle -> wake-daemon delivers via fake-agy immediately.
        mailSocket.write(JSON.stringify({
            type: 'mail',
            message: { id: 'inbox-3', from: 'hawk-9', text: 'Idle wake works!', replyTo: null },
        }) + '\n');
        let delivered = null;
        const deadline = Date.now() + 5000;
        while (Date.now() < deadline) {
            try {
                const raw = readFileSync(deliveredLog, 'utf8').trim();
                if (raw) { delivered = JSON.parse(raw); break; }
            } catch { /* wait */ }
            await new Promise(r => setTimeout(r, 50));
        }
        assert.ok(delivered, 'expected wake-daemon to deliver idle mail');
        assert.equal(delivered.argv[3], CONV_ID);
        assert.match(delivered.argv[4], /Idle wake works!/);
    } finally {
        if (daemon) {
            daemon.kill('SIGTERM');
            await new Promise(resolve => daemon.once('close', resolve));
        }
        mcp.stdin.end();
        await new Promise(resolve => mcp.once('close', resolve));
        statusServer.close();
        mailServer.close();
        rmSync(dir, { recursive: true, force: true });
    }
});

test('hook.mjs resolves interrupted ask_question before turn.ended when Stop cancels the turn', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-cancel-wait-'));
    chmodSync(dir, 0o700);
    const sock = join(dir, 'status.sock');
    const transcript = join(dir, 'transcript.jsonl');
    writeFileSync(transcript, JSON.stringify({ type: 'USER_INPUT', content: 'Ask me' }) + '\n');

    const received = [];
    const server = createServer(socket => {
        createInterface({ input: socket }).on('line', line => {
            const msg = JSON.parse(line);
            received.push(msg);
            socket.write(JSON.stringify({ ok: true, status: 'accepted' }) + '\n');
        });
    });

    await new Promise(resolve => server.listen(sock, resolve));
    try {
        const env = { H360_STATUS_ENDPOINT: sock, H360_STATUS_LAUNCH_ID: LAUNCH_ID, H360_STATUS_TOKEN: TOKEN };
        await runHook(env, JSON.stringify({ hookEventName: 'SessionStart', conversationId: CONV_ID, rootConversationId: CONV_ID, transcriptPath: transcript }));
        await runHook(env, JSON.stringify({ hookEventName: 'PreInvocation', conversationId: CONV_ID, rootConversationId: CONV_ID, invocationNum: 0, lastUserInput: 'Ask me', transcriptPath: transcript }));
        await runHook(env, JSON.stringify({ hookEventName: 'PreToolUse', conversationId: CONV_ID, rootConversationId: CONV_ID, toolCall: { id: 'q1', name: 'ask_question', args: { questions: [{ question: 'Ready?' }] } } }));
        // Cancel directly via Stop without PostToolUse.
        await runHook(env, JSON.stringify({ hookEventName: 'Stop', conversationId: CONV_ID, rootConversationId: CONV_ID, terminationReason: 'USER_CANCELED', fullyIdle: true, transcriptPath: transcript }));

        const requested = received.find(m => m.kind === 'input.requested');
        const resolvedIdx = received.findIndex(m => m.kind === 'input.resolved');
        const endedIdx = received.findIndex(m => m.kind === 'turn.ended');
        assert.ok(requested, 'expected input.requested');
        assert.ok(resolvedIdx >= 0, 'expected input.resolved on Stop cancellation');
        assert.ok(endedIdx > resolvedIdx, 'expected input.resolved before turn.ended');
        assert.equal(received[resolvedIdx].requestId, requested.requestId);
        assert.equal(received[endedIdx].reason, 'cancelled');
    } finally {
        server.close();
        rmSync(dir, { recursive: true, force: true });
    }
});

test('mcp-server.mjs delivers first inbound mail to an idle resumed worker before any hook writes state', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-resumed-mcp-'));
    chmodSync(dir, 0o700);
    const mailSock = join(dir, 'mail.sock');
    const statusSock = join(dir, 'status.sock');
    const deliveredLog = join(dir, 'delivered.jsonl');
    const SWITCHED_CONV = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';

    const fakeExe = join(dir, 'fake-agy');
    writeFileSync(fakeExe, `#!/usr/bin/env node
import { appendFileSync } from 'node:fs';
appendFileSync(${JSON.stringify(deliveredLog)}, JSON.stringify({ argv: process.argv.slice(2) }) + '\\n');
`);
    chmodSync(fakeExe, 0o755);

    // Parent wrapper launched with --conversation=<CONV_ID> (just like `agy --conversation=<id>` on idle resume)
    // spawning mcp-server.mjs with NO state file present yet.
    const wrapper = join(dir, 'fake-agy-parent.mjs');
    writeFileSync(wrapper, `
import { spawn } from 'node:child_process';
const child = spawn(process.execPath, [${JSON.stringify(join(pluginRoot, 'src', 'mcp-server.mjs'))}], {
    env: process.env,
    stdio: 'inherit',
});
child.once('close', code => process.exit(code ?? 0));
`);

    let mailSocket = null;
    const mailServer = createServer(socket => {
        mailSocket = socket;
        createInterface({ input: socket }).on('line', line => {
            const req = JSON.parse(line);
            if (req.type === 'hello') {
                socket.write(JSON.stringify({ type: 'hello', ok: true, name: 'hawk-9', worker: true }) + '\n');
            }
        });
    });

    await new Promise(resolve => mailServer.listen(mailSock, resolve));
    const child = spawn(process.execPath, [wrapper, `--conversation=${CONV_ID}`], {
        env: {
            PATH: process.env.PATH,
            H360_MAIL_ENDPOINT: mailSock,
            H360_STATUS_ENDPOINT: statusSock,
            H360_STATUS_LAUNCH_ID: LAUNCH_ID,
            H360_STATUS_TOKEN: TOKEN,
            ANTIGRAVITY_LS_ADDRESS: '127.0.0.1:1',
            ANTIGRAVITY_CSRF_TOKEN: 'test-token',
            ANTIGRAVITY_AGENTAPI_EXE: fakeExe,
        },
        stdio: ['pipe', 'pipe', 'pipe'],
    });

    const waitForDeliveries = async expectedCount => {
        const deadline = Date.now() + 5000;
        while (Date.now() < deadline) {
            try {
                const lines = readFileSync(deliveredLog, 'utf8').trim().split('\n').filter(Boolean).map(l => JSON.parse(l));
                if (lines.length >= expectedCount) return lines;
            } catch { /* wait */ }
            await new Promise(r => setTimeout(r, 50));
        }
        throw new Error(`Timed out waiting for ${expectedCount} deliveries`);
    };

    try {
        child.stdin.write(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } } }) + '\n');
        child.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');

        // Wait for mail hello so mailSocket is ready.
        const connectDeadline = Date.now() + 5000;
        while (!mailSocket && Date.now() < connectDeadline) {
            await new Promise(r => setTimeout(r, 25));
        }
        assert.ok(mailSocket, 'expected mcp-server to connect to mail socket');

        // 1. No state file exists yet; mail must still be delivered to CONV_ID from parent --conversation flag.
        mailSocket.write(JSON.stringify({
            type: 'mail',
            message: { id: 'm-first', from: 'lead-1', text: 'Wake up and check tests', replyTo: null },
        }) + '\n');
        const first = await waitForDeliveries(1);
        assert.equal(first[0].argv[3], CONV_ID);

        // 2. Once a hook writes a state file for a switched conversation, state file takes precedence over startup flag.
        writeFileSync(join(dir, `node-agy-status-${LAUNCH_ID}.json`), JSON.stringify({
            session: SWITCHED_CONV,
            epoch: 1,
            sequence: 1,
            model: null,
            title: null,
            turn: null,
            tools: {},
            activeSubagents: null,
            context: null,
        }), { mode: 0o600 });
        mailSocket.write(JSON.stringify({
            type: 'mail',
            message: { id: 'm-second', from: 'lead-1', text: 'Second message', replyTo: null },
        }) + '\n');
        const both = await waitForDeliveries(2);
        assert.equal(both[1].argv[3], SWITCHED_CONV);
    } finally {
        child.stdin.end();
        await new Promise(resolve => child.once('close', resolve));
        mailServer.close();
        rmSync(dir, { recursive: true, force: true });
    }
});

test('mcp-server.mjs reports baseline idle status on idle --conversation restore and stays silent when --prompt-interactive is passed', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'h360-agy-restore-status-'));
    chmodSync(dir, 0o700);
    const statusSock = join(dir, 'status.sock');
    const appDataDir = join(dir, 'agy-data');
    const logsDir = join(appDataDir, 'brain', CONV_ID, '.system_generated', 'logs');
    mkdirSync(logsDir, { recursive: true });
    mkdirSync(join(appDataDir, 'cache'), { recursive: true });
    const transcript = join(logsDir, 'transcript.jsonl');
    writeFileSync(transcript, [
        JSON.stringify({ type: 'USER_INPUT', content: 'Previous task' }),
        JSON.stringify({ type: 'PLANNER_RESPONSE', content: 'Previous reply' }),
    ].join('\n') + '\n');
    writeFileSync(join(appDataDir, 'cache', 'conversation_metadata.json'), JSON.stringify({
        conversations: {
            [CONV_ID]: { summary: { Title: 'Restored AGY Task' } },
        },
    }));

    const wrapper = join(dir, 'fake-agy-parent.mjs');
    writeFileSync(wrapper, `
import { spawn } from 'node:child_process';
const child = spawn(process.execPath, [${JSON.stringify(join(pluginRoot, 'src', 'mcp-server.mjs'))}], {
    env: process.env,
    stdio: 'inherit',
});
child.once('close', code => process.exit(code ?? 0));
`);

    const received = [];
    const statusServer = createServer(socket => {
        createInterface({ input: socket }).on('line', line => {
            const msg = JSON.parse(line);
            received.push(msg);
            const reply = msg.kind === 'worker.capabilities'
                ? { ok: true, status: 'accepted', capabilities: ['snapshot.context', 'snapshot.reasoning'] }
                : { ok: true, status: 'accepted' };
            socket.write(JSON.stringify(reply) + '\n');
        });
    });

    await new Promise(resolve => statusServer.listen(statusSock, resolve));
    const spawnMcp = (args, launchId) => spawn(process.execPath, [wrapper, ...args], {
        env: {
            PATH: process.env.PATH,
            H360_STATUS_ENDPOINT: statusSock,
            H360_STATUS_LAUNCH_ID: launchId,
            H360_STATUS_TOKEN: TOKEN,
            ANTIGRAVITY_APP_DATA_DIR: appDataDir,
        },
        stdio: ['pipe', 'pipe', 'pipe'],
    });

    const idleChild = spawnMcp([`--conversation=${CONV_ID}`], LAUNCH_ID);
    const promptedLaunchId = '22222222-3333-4444-8555-666666666666';
    const promptedChild = spawnMcp([`--conversation=${CONV_ID}`, '--prompt-interactive=Continue'], promptedLaunchId);
    try {
        for (const child of [idleChild, promptedChild]) {
            child.stdin.write(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } } }) + '\n');
            child.stdin.write(JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) + '\n');
        }

        const deadline = Date.now() + 5000;
        while (received.length < 3 && Date.now() < deadline) {
            await new Promise(r => setTimeout(r, 25));
        }

        assert.deepEqual(received.map(m => m.kind), [
            'session.snapshot',
            'worker.capabilities',
            'session.transcript',
        ]);
        assert.ok(received.every(m => m.launchId === LAUNCH_ID), 'prompted resume must not emit idle baseline');
        assert.equal(received[0].provider, 'agy');
        assert.equal(received[0].sessionId, CONV_ID);
        assert.equal(received[0].title, 'Restored AGY Task');
        assert.equal(received[0].turn, null);
        assert.equal(received[2].path, transcript);

        // Subsequent PreInvocation hook continues in the same epoch with strictly increasing sequence
        // and does not re-emit worker.capabilities, session.transcript, or stale prompt.submitted.
        const hookRes = await runHook({
            H360_STATUS_ENDPOINT: statusSock,
            H360_STATUS_LAUNCH_ID: LAUNCH_ID,
            H360_STATUS_TOKEN: TOKEN,
            ANTIGRAVITY_APP_DATA_DIR: appDataDir,
        }, JSON.stringify({
            hookEventName: 'PreInvocation',
            conversationId: CONV_ID,
            rootConversationId: CONV_ID,
            invocationNum: 0,
            lastUserInput: 'Previous task',
            modelName: 'gemini-4-neon-high',
            transcriptPath: transcript,
        }));
        assert.equal(hookRes.code, 0, hookRes.stderr);
        assert.deepEqual(received.map(m => m.kind), [
            'session.snapshot',
            'worker.capabilities',
            'session.transcript',
            'session.snapshot',
        ]);
        assert.equal(received[3].sessionEpoch, 1);
        assert.equal(received[3].sequence, 4);
        assert.equal(received[3].turn.status, 'working');
        assert.equal(received[3].title, 'Restored AGY Task');
    } finally {
        idleChild.stdin.end();
        promptedChild.stdin.end();
        await Promise.all([
            new Promise(resolve => idleChild.once('close', resolve)),
            new Promise(resolve => promptedChild.once('close', resolve)),
        ]);
        statusServer.close();
        rmSync(dir, { recursive: true, force: true });
    }
});
