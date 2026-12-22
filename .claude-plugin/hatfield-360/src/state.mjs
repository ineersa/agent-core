import { randomUUID } from 'node:crypto';
import { constants, existsSync, futimesSync, lstatSync, openSync, closeSync, readSync, fstatSync, writeFileSync, renameSync, unlinkSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { performance } from 'node:perf_hooks';
import { object } from './attention.mjs';
import { id, uuid } from './protocol.mjs';
import { text } from './lifecycle.mjs';
import { validSchedules } from './schedule.mjs';

const maxState = 180_000;
export const diagnostic = (event_type, error) => process.stderr.write(JSON.stringify({ component: 'hatfield-360', event_type, ...(error ? { error_class: error.name, ...(error instanceof SyntaxError ? {} : { error: error.message }) } : {}) }) + '\n');

// Fifty 100 ms intervals give the state lock a five-second contention window.
// Pending-start locks are probes, not a second wait budget.
const stateRetries = { retries: 50, factor: 1, minTimeout: 100, maxTimeout: 100 };
async function lock(acquire, path, retries = 0) {
    try { return await acquire(path, { realpath: false, retries }); }
    catch (error) {
        if (error.code !== 'ELOCKED') throw error;
        return null;
    }
}

const sequence = n => Number.isSafeInteger(n) && n > 0;
const count = n => n === null || Number.isInteger(n) && n >= 0 && n <= 1024;
const hash = n => typeof n === 'string' && /^[\da-f]{64}$/.test(n);
const entries = (map, max, validate) => object(map) && Object.keys(map).length <= max && Object.entries(map).every(([key, value]) => hash(key) && validate(value));
const validWaits = waits => entries(waits, 16, n => sequence(Math.abs(n)) && typeof n === 'number');
const validTools = tools => entries(tools, 32, t => object(t) && id(t.name) && (t.wait === null || sequence(t.wait)) && (t.fingerprint === null || hash(t.fingerprint)));

function read(path) {
    const fd = openSync(path, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
    try {
        const stat = fstatSync(fd);
        if (!stat.isFile() || stat.size > maxState) throw new Error('invalid state');
        const bytes = Buffer.alloc(maxState + 1);
        const length = readSync(fd, bytes, 0, bytes.length);
        const s = JSON.parse(bytes.toString('utf8', 0, length));
        // State written before schedule tracking existed.
        if (object(s) && !Object.hasOwn(s, 'schedules')) Object.assign(s, { schedules: {}, wakeup: null });
        if (!object(s) || !id(s.session) || !sequence(s.sequence) || !sequence(s.epoch) || s.epoch > s.sequence ||
            (s.capabilitiesReported !== undefined && typeof s.capabilitiesReported !== 'boolean') ||
            (s.contextSupported !== undefined && typeof s.contextSupported !== 'boolean') ||
            (s.reasoningSupported !== undefined && typeof s.reasoningSupported !== 'boolean') ||
            (s.negotiationKey !== undefined && !hash(s.negotiationKey)) ||
            (s.model != null && (!text(s.model, 200) || s.model.trim() === '' || /\p{Surrogate}/u.test(s.model))) ||
            (s.reasoning != null && (!text(s.reasoning, 64) || s.reasoning.trim() === '' || /\p{Surrogate}/u.test(s.reasoning))) ||
            (s.workerEventsUnsupported !== undefined && typeof s.workerEventsUnsupported !== 'boolean') ||
            (s.snapshotReported !== undefined && typeof s.snapshotReported !== 'boolean') ||
            (s.midTurnPrompt !== undefined && typeof s.midTurnPrompt !== 'boolean') ||
            (s.scheduleInventoryKnown !== undefined && typeof s.scheduleInventoryKnown !== 'boolean') ||
            (s.transcriptReported !== undefined && (!text(s.transcriptReported, 4096) || !s.transcriptReported.startsWith('/') || s.transcriptReported.includes('\0'))) ||
            (s.transcriptPath !== undefined && (!text(s.transcriptPath, 4096) || !s.transcriptPath.startsWith('/') || s.transcriptPath.includes('\0'))) ||
            (s.lastError !== undefined && !(object(s.lastError) && text(s.lastError.text, 4000) && Number.isSafeInteger(s.lastError.totalLength) && s.lastError.totalLength >= [...s.lastError.text].length && s.lastError.truncated === (s.lastError.totalLength > [...s.lastError.text].length))) ||
            typeof s.ended !== 'boolean' || typeof s.agentsUncertain !== 'boolean' || !count(s.scripts) ||
            !Array.isArray(s.boundaries) || s.boundaries.length > 128 || !s.boundaries.every(uuid) ||
            !(s.switch === null || s.ended && s.boundaries.length && ['resume', 'clear'].includes(s.switch)) ||
            !(s.turn === null || object(s.turn) && uuid(s.turn.id) && ['working', 'completed', 'failed'].includes(s.turn.status) && [undefined, 'schedule'].includes(s.turn.trigger) &&
                (s.turn.response === undefined || text(s.turn.response, 1000))) ||
            !validSchedules(s) ||
            !(s.title === null || text(s.title, 1024)) ||
            !validWaits(s.waits) || !validTools(s.tools) ||
            (s.childInputs !== undefined && !entries(s.childInputs, 16, child => object(child) && validWaits(child.waits) && validTools(child.tools))) ||
            !(s.agents === null || entries(s.agents, 1024, n => n === true || n === 'delivering'))) throw new Error('invalid state');
        return s;
    } finally { closeSync(fd); }
}

function save(path, state) {
    const json = JSON.stringify(state);
    if (Buffer.byteLength(json) > maxState) throw new Error('state too large');
    const temporary = `${path}.${randomUUID()}.tmp`;
    writeFileSync(temporary, json, { mode: 0o600, flag: 'wx' });
    try { renameSync(temporary, path); }
    catch (error) { unlinkSync(temporary); throw error; }
}

export function privateDirectory(directory) {
    const stat = lstatSync(directory);
    return stat.isDirectory() && stat.uid === process.geteuid() && (stat.mode & 0o7777) === 0o700;
}

/** Removes the uncertainty marker if it was left before `time` (ms since the epoch). */
function clearMarkerBefore(marker, time) {
    let stat;
    try { stat = lstatSync(marker); }
    catch (error) { if (error.code === 'ENOENT') return; throw error; }
    if (stat.isFile() && stat.mtimeMs < time) unlinkSync(marker);
}

export async function withState(directory, launch, start, deadline, callback, wait = true) {
    const { default: { lock: acquire } } = await import('proper-lockfile');
    const waitDeadline = Math.min(deadline, performance.now() + 5000);
    const path = join(directory, `node-${launch.name}.json`);
    const pending = `${path}.pending`;
    const marker = `${path}.uncertain`;
    // Each mark renews its time, so a newer unrecorded start is never cleared as an old one.
    const mark = () => {
        const fd = openSync(marker, constants.O_CREAT | constants.O_WRONLY | constants.O_NOFOLLOW, 0o600);
        try { const now = new Date(); futimesSync(fd, now, now); }
        finally { closeSync(fd); }
    };
    // A waiting child start must inhibit a concurrent completed/zero snapshot.
    // If acquiring its pending lock fails, leave sticky positive uncertainty.
    const trackStart = start && existsSync(path);
    const releasePending = trackStart ? await lock(acquire, pending) : null;
    try {
        if (trackStart && !releasePending) mark();
        const release = performance.now() < deadline ? await lock(acquire, join(directory, `node-${launch.name}-state`), wait ? stateRetries : { retries: 0 }) : null;
        if (!release) {
            if (trackStart) mark();
            diagnostic('hook_lock_unavailable');
            return false;
        }
        try {
            if (performance.now() >= deadline) {
                if (trackStart) mark();
                diagnostic('hook_deadline');
                return false;
            }
            const previous = existsSync(path) ? read(path) : null;
            let admitted = previous !== null;
            const persist = async state => {
                if (!admitted && launch.managed) {
                    // Publish the first state under the admission lock, so the
                    // cap includes every admitted instance before any socket I/O.
                    const remaining = Math.max(0, Math.min(waitDeadline, deadline) - performance.now());
                    const admission = await lock(acquire, join(directory, 'node-claude-managed-admission'), {
                        ...stateRetries, retries: wait ? Math.floor(remaining / stateRetries.minTimeout) : 0,
                    });
                    if (!admission) {
                        diagnostic('hook_lock_unavailable');
                        return false;
                    }
                    try {
                        if (performance.now() >= deadline) {
                            diagnostic('hook_deadline');
                            return false;
                        }
                        if (readdirSync(directory).filter(name => /^node-claude-managed-.*\.json$/.test(name)).length >= 64) return false;
                        save(path, state);
                        admitted = true;
                    } finally { await admission(); }
                } else save(path, state);
                return true;
            };
            // `sampledBefore`: Claude's registry, taken before this hook ran, covers starts marked earlier.
            const pendingStart = async (sampledBefore) => {
                const exclusive = await lock(acquire, pending);
                await exclusive?.();
                if (!exclusive) return true;
                if (sampledBefore !== undefined) clearMarkerBefore(marker, sampledBefore);
                return existsSync(marker);
            };
            return await callback(previous, persist, pendingStart);
        } finally { await release(); }
    } finally { await releasePending?.(); }
}
