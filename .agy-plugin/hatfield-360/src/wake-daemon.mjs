import { existsSync, watch } from 'node:fs';
import { basename, dirname } from 'node:path';
import { performance } from 'node:perf_hooks';
import { deliverViaAgentApi } from './agy-api.mjs';
import {
    claimWakeDaemonPid,
    drainInbox,
    enqueueInbox,
    inboxPath,
    isWakeDaemonAlive,
    releaseWakeDaemonPid,
} from './inbox.mjs';
import { diagnostic, uuid } from './protocol.mjs';
import { privateDirectory, tryReadSessionId } from './state.mjs';

process.umask(0o077);

const statusEndpoint = process.env.H360_STATUS_ENDPOINT;
const launchId = process.env.H360_STATUS_LAUNCH_ID;
const envConversationId = process.env.ANTIGRAVITY_CONVERSATION_ID;
const lsAddress = process.env.ANTIGRAVITY_LS_ADDRESS;
const csrfToken = process.env.ANTIGRAVITY_CSRF_TOKEN;

if (!statusEndpoint || !uuid(launchId)) {
    process.stderr.write('Hatfield 360 wake daemon requires H360_STATUS_ENDPOINT and H360_STATUS_LAUNCH_ID.\n');
    process.exit(1);
}
if (!lsAddress || !csrfToken) {
    process.stderr.write('Hatfield 360 wake daemon must be launched via run_command (with ANTIGRAVITY_LS_ADDRESS and ANTIGRAVITY_CSRF_TOKEN).\n');
    process.exit(1);
}

const directory = dirname(statusEndpoint);
if (!privateDirectory(directory)) {
    process.stderr.write('Hatfield 360 socket directory is not a private 0700 directory owned by the current user.\n');
    process.exit(1);
}

if (isWakeDaemonAlive(directory, launchId)) {
    process.stdout.write('Hatfield 360 wake daemon is already running for this launch.\n');
    process.exit(0);
}

if (!claimWakeDaemonPid(directory, launchId)) {
    process.exit(1);
}

const targetInboxName = basename(inboxPath(directory, launchId));
let draining = false;
let rerun = false;
let closed = false;
let watcher = null;
let fallbackTimer = null;

function resolveConversationId() {
    const fromState = tryReadSessionId(directory, launchId);
    if (fromState) return fromState;
    return uuid(envConversationId) ? envConversationId : null;
}

async function flush() {
    if (closed) return;
    if (!existsSync(statusEndpoint)) {
        shutdown(0);
        return;
    }
    if (draining) {
        rerun = true;
        return;
    }
    draining = true;
    try {
        do {
            rerun = false;
            const items = await drainInbox(directory, launchId, performance.now() + 2000);
            if (items.length === 0) continue;
            const target = resolveConversationId();
            if (!target) {
                for (const item of items) {
                    await enqueueInbox(directory, launchId, item, performance.now() + 2000);
                }
                continue;
            }
            for (const item of items) {
                const ok = await deliverViaAgentApi(target, item.title, item.body);
                if (!ok) {
                    await enqueueInbox(directory, launchId, item, performance.now() + 2000);
                }
            }
        } while (rerun && !closed);
    } catch (error) {
        diagnostic('wake_daemon_flush_failed', error);
    } finally {
        draining = false;
    }
}

function shutdown(code = 0) {
    if (closed) return;
    closed = true;
    if (fallbackTimer) clearInterval(fallbackTimer);
    try { watcher?.close(); } catch { /* ignore */ }
    releaseWakeDaemonPid(directory, launchId);
    process.exit(code);
}

process.once('SIGINT', () => shutdown(0));
process.once('SIGTERM', () => shutdown(0));
process.once('SIGHUP', () => shutdown(0));
process.once('exit', () => releaseWakeDaemonPid(directory, launchId));

try {
    watcher = watch(directory, (_eventType, filename) => {
        if (!filename || filename === targetInboxName) void flush();
    });
    watcher.on('error', error => {
        diagnostic('wake_daemon_watch_failed', error);
        if (!existsSync(statusEndpoint)) shutdown(0);
    });
} catch (error) {
    diagnostic('wake_daemon_watch_failed', error);
}

// Low-frequency fallback in case of missed rename events and to detect H360 exit.
fallbackTimer = setInterval(() => {
    void flush();
}, 2000);

process.stdout.write(`Hatfield 360 wake daemon listening for launch ${launchId}.\n`);
void flush();
