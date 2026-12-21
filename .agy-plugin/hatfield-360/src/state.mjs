import { randomUUID } from 'node:crypto';
import {
    closeSync,
    constants,
    existsSync,
    fstatSync,
    lstatSync,
    mkdirSync,
    openSync,
    readdirSync,
    readSync,
    renameSync,
    rmdirSync,
    statSync,
    unlinkSync,
    writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import { performance } from 'node:perf_hooks';
import { diagnostic, id, object, text, uuid } from './protocol.mjs';

const maxState = 180_000;
const staleLockMs = 30_000;
const retryIntervalMs = 50;

const sequence = n => Number.isSafeInteger(n) && n > 0;
const count = n => n === null || (Number.isInteger(n) && n >= 0 && n <= 1024);
const hash = n => typeof n === 'string' && /^[\da-f]{64}$/.test(n);

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

async function acquireLock(lockDir, deadline) {
    while (true) {
        try {
            mkdirSync(lockDir, { mode: 0o700 });
            return () => {
                try { rmdirSync(lockDir); }
                catch (error) {
                    if (error?.code !== 'ENOENT') diagnostic('lock_release_failed', error);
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

function validTools(tools) {
    return object(tools) && Object.keys(tools).length <= 32 && Object.entries(tools).every(([key, value]) =>
        id(key) && object(value) && text(value.name, 128) && (value.wait === null || sequence(value.wait)),
    );
}

function validContext(ctx) {
    if (ctx === null || ctx === undefined) return true;
    return object(ctx) &&
        Number.isSafeInteger(ctx.usedTokens) && ctx.usedTokens >= 0 &&
        (ctx.windowTokens === null || sequence(ctx.windowTokens));
}

export function statePath(directory, launchName) {
    return join(directory, `node-${launchName}.json`);
}

export function readState(path) {
    const fd = openSync(path, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
    try {
        const stat = fstatSync(fd);
        if (!stat.isFile() || stat.size > maxState) throw new Error('invalid state');
        const bytes = Buffer.alloc(maxState + 1);
        const length = readSync(fd, bytes, 0, bytes.length);
        const s = JSON.parse(bytes.toString('utf8', 0, length));
        if (!object(s) || !id(s.session) || !sequence(s.sequence) || !sequence(s.epoch) || s.epoch > s.sequence ||
            (s.capabilitiesReported !== undefined && typeof s.capabilitiesReported !== 'boolean') ||
            (s.contextSupported !== undefined && typeof s.contextSupported !== 'boolean') ||
            (s.reasoningSupported !== undefined && typeof s.reasoningSupported !== 'boolean') ||
            (s.negotiationKey !== undefined && !hash(s.negotiationKey)) ||
            (s.model != null && (!text(s.model, 200) || s.model.trim() === '')) ||
            (s.workerEventsUnsupported !== undefined && typeof s.workerEventsUnsupported !== 'boolean') ||
            (s.snapshotReported !== undefined && typeof s.snapshotReported !== 'boolean') ||
            (s.transcriptReported !== undefined && (!text(s.transcriptReported, 4096) || !s.transcriptReported.startsWith('/') || s.transcriptReported.includes('\0'))) ||
            (s.transcriptPath !== undefined && (!text(s.transcriptPath, 4096) || !s.transcriptPath.startsWith('/') || s.transcriptPath.includes('\0'))) ||
            (s.lastUserInputOffset !== undefined && s.lastUserInputOffset !== null && (!Number.isSafeInteger(s.lastUserInputOffset) || s.lastUserInputOffset < 0)) ||
            !validContext(s.context) ||
            !count(s.activeSubagents) ||
            !(s.turn === null || (object(s.turn) && uuid(s.turn.id) &&
                ['working', 'completed', 'failed', 'cancelled'].includes(s.turn.status) &&
                (s.turn.response === undefined || (s.turn.status === 'completed' && text(s.turn.response, 2000))))) ||
            !(s.title === null || text(s.title, 1024)) ||
            !validTools(s.tools)) {
            throw new Error('invalid state');
        }
        return s;
    } finally {
        closeSync(fd);
    }
}

export function tryReadSessionId(directory, launchId) {
    if (!directory || !uuid(launchId)) return null;
    const path = statePath(directory, `agy-status-${launchId.toLowerCase()}`);
    if (!existsSync(path)) return null;
    try {
        const s = readState(path);
        return uuid(s.session) ? s.session : null;
    } catch (error) {
        diagnostic('state_read_failed', error);
        return null;
    }
}

function saveState(path, state) {
    const json = JSON.stringify(state);
    if (Buffer.byteLength(json) > maxState) throw new Error('state too large');
    const temporary = `${path}.${randomUUID()}.tmp`;
    writeFileSync(temporary, json, { mode: 0o600, flag: 'wx' });
    try { renameSync(temporary, path); }
    catch (error) {
        try { unlinkSync(temporary); } catch { /* best-effort cleanup */ }
        throw error;
    }
}

export function privateDirectory(directory) {
    try {
        const stat = lstatSync(directory);
        return stat.isDirectory() && stat.uid === process.geteuid() && (stat.mode & 0o7777) === 0o700;
    } catch {
        return false;
    }
}

export async function withState(directory, launch, deadline, callback, wait = true) {
    const waitDeadline = wait ? Math.min(deadline, performance.now() + 5000) : performance.now();
    const path = statePath(directory, launch.name);
    const lockDir = join(directory, `node-${launch.name}-state.lock`);
    const release = await acquireLock(lockDir, waitDeadline);
    if (!release) {
        diagnostic('hook_lock_unavailable');
        return false;
    }
    try {
        if (performance.now() >= deadline) {
            diagnostic('hook_deadline');
            return false;
        }
        const previous = existsSync(path) ? readState(path) : null;
        let admitted = previous !== null;
        const persist = async state => {
            if (!admitted && launch.managed) {
                const admissionDir = join(directory, 'node-agy-managed-admission.lock');
                const releaseAdmission = await acquireLock(admissionDir, Math.min(waitDeadline, deadline));
                if (!releaseAdmission) {
                    diagnostic('hook_lock_unavailable');
                    return false;
                }
                try {
                    if (performance.now() >= deadline) {
                        diagnostic('hook_deadline');
                        return false;
                    }
                    if (readdirSync(directory).filter(name => /^node-agy-managed-.*\.json$/.test(name)).length >= 64) {
                        return false;
                    }
                    saveState(path, state);
                    admitted = true;
                } finally {
                    releaseAdmission();
                }
            } else {
                saveState(path, state);
            }
            return true;
        };
        return await callback(previous, persist);
    } finally {
        release();
    }
}
