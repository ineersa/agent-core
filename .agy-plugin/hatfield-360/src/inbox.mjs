import { randomUUID } from 'node:crypto';
import {
    closeSync,
    constants,
    existsSync,
    fstatSync,
    mkdirSync,
    openSync,
    readFileSync,
    readSync,
    renameSync,
    rmdirSync,
    statSync,
    unlinkSync,
    writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import { performance } from 'node:perf_hooks';
import { diagnostic, object, text, uuid } from './protocol.mjs';
import { privateDirectory } from './state.mjs';

const maxInboxBytes = 512_000;
const maxInboxItems = 100;
const staleLockMs = 10_000;
const retryIntervalMs = 25;

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

export function inboxPath(directory, launchId) {
    return join(directory, `node-agy-inbox-${launchId.toLowerCase()}.json`);
}

export function wakePidPath(directory, launchId) {
    return join(directory, `node-agy-wake-${launchId.toLowerCase()}.pid`);
}

async function acquireInboxLock(lockDir, deadline) {
    while (true) {
        try {
            mkdirSync(lockDir, { mode: 0o700 });
            return () => {
                try { rmdirSync(lockDir); }
                catch (error) {
                    if (error?.code !== 'ENOENT') diagnostic('inbox_lock_release_failed', error);
                }
            };
        } catch (error) {
            if (error?.code !== 'EEXIST') throw error;
            try {
                const stat = statSync(lockDir);
                if (Date.now() - stat.mtimeMs > staleLockMs) {
                    try { rmdirSync(lockDir); } catch { /* raced with another remover */ }
                    continue;
                }
            } catch { /* lock already released */ }
            const remaining = deadline - performance.now();
            if (remaining <= 0) return null;
            await sleep(Math.min(retryIntervalMs, remaining));
        }
    }
}

function readInboxItems(path) {
    if (!existsSync(path)) return [];
    const fd = openSync(path, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
    try {
        const stat = fstatSync(fd);
        if (!stat.isFile() || stat.size === 0 || stat.size > maxInboxBytes) return [];
        const bytes = Buffer.alloc(stat.size);
        const length = readSync(fd, bytes, 0, bytes.length);
        const parsed = JSON.parse(bytes.toString('utf8', 0, length));
        if (!object(parsed) || !Array.isArray(parsed.items)) return [];
        return parsed.items.filter(item =>
            object(item) &&
            text(item.id, 256) &&
            text(item.title, 256) &&
            text(item.body, 65_536) &&
            Number.isSafeInteger(item.receivedAt),
        );
    } catch (error) {
        diagnostic('inbox_read_failed', error);
        return [];
    } finally {
        closeSync(fd);
    }
}

function writeInboxItems(path, items) {
    if (items.length === 0) {
        try { unlinkSync(path); }
        catch (error) {
            if (error?.code !== 'ENOENT') diagnostic('inbox_unlink_failed', error);
        }
        return;
    }
    const json = JSON.stringify({ items });
    if (Buffer.byteLength(json) > maxInboxBytes) return;
    const temporary = `${path}.${randomUUID()}.tmp`;
    writeFileSync(temporary, json, { mode: 0o600, flag: 'wx' });
    try { renameSync(temporary, path); }
    catch (error) {
        try { unlinkSync(temporary); } catch { /* best-effort cleanup */ }
        throw error;
    }
}

export async function enqueueInbox(directory, launchId, item, deadline = performance.now() + 2000) {
    if (!directory || !uuid(launchId) || !privateDirectory(directory)) return false;
    if (!object(item) || !text(item.id, 256) || !text(item.title, 256) || !text(item.body, 65_536)) return false;
    const path = inboxPath(directory, launchId);
    const lockDir = join(directory, `node-agy-inbox-${launchId.toLowerCase()}.lock`);
    const release = await acquireInboxLock(lockDir, deadline);
    if (!release) {
        diagnostic('inbox_lock_unavailable');
        return false;
    }
    try {
        const items = readInboxItems(path);
        if (items.some(existing => existing.id === item.id)) return true;
        items.push({
            id: item.id,
            title: item.title,
            body: item.body,
            receivedAt: Number.isSafeInteger(item.receivedAt) ? item.receivedAt : Date.now(),
        });
        while (items.length > maxInboxItems) items.shift();
        writeInboxItems(path, items);
        return true;
    } catch (error) {
        diagnostic('inbox_enqueue_failed', error);
        return false;
    } finally {
        release();
    }
}

export async function drainInbox(directory, launchId, deadline = performance.now() + 1000) {
    if (!directory || !uuid(launchId) || !privateDirectory(directory)) return [];
    const path = inboxPath(directory, launchId);
    if (!existsSync(path)) return [];
    const lockDir = join(directory, `node-agy-inbox-${launchId.toLowerCase()}.lock`);
    const release = await acquireInboxLock(lockDir, deadline);
    if (!release) {
        diagnostic('inbox_lock_unavailable');
        return [];
    }
    try {
        const items = readInboxItems(path);
        if (items.length > 0) writeInboxItems(path, []);
        return items;
    } catch (error) {
        diagnostic('inbox_drain_failed', error);
        return [];
    } finally {
        release();
    }
}

export function formatInboxMessages(items) {
    return items.map(item => item.body).join('\n\n---\n\n');
}

export function isWakeDaemonAlive(directory, launchId) {
    if (!directory || !uuid(launchId) || !privateDirectory(directory)) return false;
    const path = wakePidPath(directory, launchId);
    if (!existsSync(path)) return false;
    try {
        const pid = Number(readFileSync(path, 'utf8').trim());
        if (!Number.isInteger(pid) || pid <= 1) return false;
        process.kill(pid, 0);
        return true;
    } catch (error) {
        if (error?.code === 'ESRCH') {
            try { unlinkSync(path); } catch { /* ignore stale cleanup failure */ }
        }
        return false;
    }
}

export function claimWakeDaemonPid(directory, launchId) {
    if (!directory || !uuid(launchId) || !privateDirectory(directory)) return false;
    const path = wakePidPath(directory, launchId);
    const temporary = `${path}.${randomUUID()}.tmp`;
    writeFileSync(temporary, `${process.pid}\n`, { mode: 0o600, flag: 'wx' });
    try {
        renameSync(temporary, path);
        return true;
    } catch (error) {
        try { unlinkSync(temporary); } catch { /* best-effort cleanup */ }
        diagnostic('wake_pid_claim_failed', error);
        return false;
    }
}

export function releaseWakeDaemonPid(directory, launchId) {
    if (!directory || !uuid(launchId)) return;
    const path = wakePidPath(directory, launchId);
    try {
        const current = Number(readFileSync(path, 'utf8').trim());
        if (current === process.pid) unlinkSync(path);
    } catch { /* already gone */ }
}
