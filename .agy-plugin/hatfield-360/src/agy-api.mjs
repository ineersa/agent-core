import { execFileSync, spawn } from 'node:child_process';
import { closeSync, existsSync, fstatSync, openSync, readFileSync, readSync } from 'node:fs';
import { request as httpRequest } from 'node:http';
import { homedir } from 'node:os';
import { basename, dirname, join } from 'node:path';
import { performance } from 'node:perf_hooks';
import { diagnostic, text, uuid } from './protocol.mjs';

const maxTailBytes = 262_144;
const maxTitle = 1024;

function callConversationService(method, payload, deadline) {
    const address = process.env.ANTIGRAVITY_LS_ADDRESS;
    const csrf = process.env.ANTIGRAVITY_CSRF_TOKEN;
    if (!address || !csrf) return Promise.resolve(null);
    const remaining = Math.min(250, Math.floor(deadline - performance.now()));
    if (remaining <= 10) return Promise.resolve(null);
    const colon = address.lastIndexOf(':');
    if (colon <= 0) return Promise.resolve(null);
    const hostname = address.slice(0, colon);
    const port = Number(address.slice(colon + 1));
    if (!Number.isInteger(port) || port <= 0) return Promise.resolve(null);

    const body = JSON.stringify(payload);
    return new Promise(resolve => {
        let settled = false;
        const finish = value => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            resolve(value);
        };
        const req = httpRequest({
            hostname,
            port,
            path: `/product.v1.ConversationService/${method}`,
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Connect-Protocol-Version': '1',
                'x-antigravity-csrf-token': csrf,
                'Content-Length': Buffer.byteLength(body),
            },
        }, res => {
            const chunks = [];
            let size = 0;
            res.on('data', chunk => {
                size += chunk.length;
                if (size > 524_288) { req.destroy(); finish(null); return; }
                chunks.push(chunk);
            });
            res.on('end', () => {
                if (res.statusCode !== 200) { finish(null); return; }
                try { finish(JSON.parse(Buffer.concat(chunks).toString('utf8'))); }
                catch (error) { diagnostic('conversation_service_parse_failed', error); finish(null); }
            });
        });
        const timer = setTimeout(() => { req.destroy(); finish(null); }, remaining);
        req.on('error', error => { diagnostic('conversation_service_failed', error); finish(null); });
        req.write(body);
        req.end();
    });
}

function normalizeTitle(value) {
    if (typeof value !== 'string') return null;
    const trimmed = value.trim();
    if (!trimmed || /\p{Surrogate}/u.test(trimmed)) return null;
    const chars = [...trimmed];
    return chars.length <= maxTitle ? trimmed : chars.slice(0, maxTitle).join('');
}

export function resolveAppDataDir(transcriptPath) {
    if (typeof transcriptPath === 'string' && transcriptPath.startsWith('/') && !transcriptPath.includes('\0')) {
        const match = transcriptPath.match(/^(.+)\/brain\/[^/]+\//);
        if (match) return match[1];
    }
    const envDir = process.env.ANTIGRAVITY_APP_DATA_DIR;
    if (typeof envDir === 'string' && envDir.startsWith('/') && !envDir.includes('\0')) return envDir;
    const home = process.env.HOME || homedir();
    return typeof home === 'string' && home.startsWith('/') && !home.includes('\0')
        ? join(home, '.gemini', 'antigravity-cli')
        : null;
}

export function findLocalTranscriptPath(conversationId) {
    if (!uuid(conversationId)) return null;
    const appDataDir = resolveAppDataDir(null);
    if (!appDataDir) return null;
    const logsDir = join(appDataDir, 'brain', conversationId, '.system_generated', 'logs');
    for (const file of ['transcript.jsonl', 'transcript_full.jsonl']) {
        const candidate = join(logsDir, file);
        if (existsSync(candidate)) return candidate;
    }
    return null;
}

async function readTitleFromSummaryDb(appDataDir, conversationId) {
    const dbPath = join(appDataDir, 'conversation_summaries.db');
    if (!existsSync(dbPath)) return null;
    let sqlite;
    try {
        sqlite = await import('node:sqlite');
    } catch {
        return null;
    }
    let db;
    try {
        db = new sqlite.DatabaseSync(dbPath, { readOnly: true, timeout: 100 });
        const row = db.prepare('SELECT title, preview FROM conversation_summaries WHERE conversation_id = ?').get(conversationId);
        if (!row) return null;
        return normalizeTitle(row.title) ?? normalizeTitle(row.preview);
    } catch (error) {
        diagnostic('summary_db_title_failed', error);
        return null;
    } finally {
        if (db) {
            try { db.close(); } catch { /* ignore close failure */ }
        }
    }
}

function readTitleFromMetadataCache(appDataDir, conversationId) {
    const cachePath = join(appDataDir, 'cache', 'conversation_metadata.json');
    if (!existsSync(cachePath)) return null;
    try {
        const parsed = JSON.parse(readFileSync(cachePath, 'utf8'));
        const summary = parsed?.conversations?.[conversationId]?.summary;
        if (!summary || typeof summary !== 'object') return null;
        return normalizeTitle(summary.Title) ?? normalizeTitle(summary.Preview);
    } catch (error) {
        diagnostic('metadata_cache_title_failed', error);
        return null;
    }
}

/**
 * Reads a conversation's title locally from AGY's app data directory when
 * `ANTIGRAVITY_LS_ADDRESS` is not injected into hook processes.
 */
export async function readLocalConversationTitle(conversationId, transcriptPath) {
    if (!uuid(conversationId)) return null;
    const appDataDir = resolveAppDataDir(transcriptPath);
    if (!appDataDir) return null;
    return (await readTitleFromSummaryDb(appDataDir, conversationId)) ?? readTitleFromMetadataCache(appDataDir, conversationId);
}

export async function fetchConversationTitle(conversationId, deadline, transcriptPath = null) {
    const data = await callConversationService('GetConversation', { conversationId }, deadline);
    if (data && typeof data === 'object') {
        const fromLs = normalizeTitle(data.annotations?.title) ?? normalizeTitle(data.state?.summary);
        if (fromLs) return fromLs;
    }
    return readLocalConversationTitle(conversationId, transcriptPath);
}

export async function countActiveSubagents(conversationId, deadline) {
    const data = await callConversationService('ListConversations', {
        parentConversationId: conversationId,
        pageSize: 100,
        includeArchived: false,
    }, deadline);
    if (!data || typeof data !== 'object') return null;
    // Proto3 JSON omits empty repeated fields, so HTTP 200 `{}` means 0 child conversations.
    if (data.conversations === undefined) return 0;
    if (!Array.isArray(data.conversations)) return null;
    let running = 0;
    for (const conv of data.conversations) {
        if (conv?.state?.runState === 'RUN_STATE_RUNNING') ++running;
    }
    return running <= 1024 ? running : 1024;
}

/**
 * Reads the tail of an AGY JSONL transcript to extract the latest
 * PLANNER_RESPONSE text and token usage (if present).
 *
 * @return {{ text: string | null, context: { usedTokens: number, windowTokens: null } | null }}
 */
export function readTranscriptTail(transcriptPath) {
    if (typeof transcriptPath !== 'string' || !transcriptPath.startsWith('/') || transcriptPath.includes('\0')) {
        return { text: null, context: null };
    }
    // Prefer transcript_full.jsonl for untruncated assistant replies when present.
    let target = transcriptPath;
    if (basename(transcriptPath) === 'transcript.jsonl') {
        const full = join(dirname(transcriptPath), 'transcript_full.jsonl');
        if (existsSync(full)) target = full;
    }
    if (!existsSync(target)) return { text: null, context: null };
    let fd;
    try {
        fd = openSync(target, 'r');
        const { size } = fstatSync(fd);
        if (size <= 0) return { text: null, context: null };
        const length = Math.min(size, maxTailBytes);
        const start = size - length;
        const buffer = Buffer.alloc(length);
        const read = readSync(fd, buffer, 0, length, start);
        let raw = buffer.toString('utf8', 0, read);
        if (start > 0) {
            const nl = raw.indexOf('\n');
            if (nl >= 0) raw = raw.slice(nl + 1);
        }
        const lines = raw.split('\n');
        let lastText = null;
        let lastContext = null;
        for (let i = lines.length - 1; i >= 0; --i) {
            const line = lines[i].trim();
            if (!line) continue;
            let entry;
            try { entry = JSON.parse(line); }
            catch { continue; }
            if (entry?.type !== 'PLANNER_RESPONSE') continue;
            if (lastContext === null && typeof entry.input_tokens === 'number' && Number.isSafeInteger(entry.input_tokens) && entry.input_tokens >= 0) {
                const cached = typeof entry.cache_read_tokens === 'number' && Number.isSafeInteger(entry.cache_read_tokens) && entry.cache_read_tokens >= 0
                    ? entry.cache_read_tokens
                    : 0;
                lastContext = { usedTokens: entry.input_tokens + cached, windowTokens: null };
            }
            if (lastText === null && typeof entry.content === 'string' && entry.content.trim() !== '' && text(entry.content, 1_000_000)) {
                lastText = entry.content;
            }
            if (lastText !== null && lastContext !== null) break;
        }
        return { text: lastText, context: lastContext };
    } catch (error) {
        diagnostic('transcript_read_failed', error);
        return { text: null, context: null };
    } finally {
        if (fd !== undefined) {
            try { closeSync(fd); } catch { /* ignore close failure */ }
        }
    }
}

/**
 * Inspects the tail of AGY's compact transcript JSONL to distinguish a real
 * newly submitted USER_INPUT turn from an internal wake-up (such as
 * `agy agentapi send-message`, background task completion, or subagent reply),
 * which re-fires `PreInvocation` (`invocationNum: 0`) with a stale `lastUserInput`.
 *
 * @return {{ lastUserInputOffset: number | null, hasUserInputAfterLastResponse: boolean } | null}
 */
export function inspectTranscriptUserInput(transcriptPath) {
    if (typeof transcriptPath !== 'string' || !transcriptPath.startsWith('/') || transcriptPath.includes('\0')) {
        return null;
    }
    if (!existsSync(transcriptPath)) return null;
    let fd;
    try {
        fd = openSync(transcriptPath, 'r');
        const { size } = fstatSync(fd);
        if (size <= 0) {
            return { lastUserInputOffset: null, hasUserInputAfterLastResponse: false };
        }
        const length = Math.min(size, maxTailBytes);
        const start = size - length;
        const buffer = Buffer.alloc(length);
        const read = readSync(fd, buffer, 0, length, start);
        let pos = 0;
        if (start > 0) {
            const nl = buffer.indexOf(0x0a, 0);
            if (nl < 0 || nl + 1 >= read) {
                return { lastUserInputOffset: null, hasUserInputAfterLastResponse: false };
            }
            pos = nl + 1;
        }
        let lastUserInputOffset = null;
        let lastPlannerResponseOffset = null;
        while (pos < read) {
            const nl = buffer.indexOf(0x0a, pos);
            const end = nl >= 0 && nl < read ? nl : read;
            const line = buffer.toString('utf8', pos, end).trim();
            if (line) {
                try {
                    const entry = JSON.parse(line);
                    if (entry?.type === 'USER_INPUT') lastUserInputOffset = start + pos;
                    else if (entry?.type === 'PLANNER_RESPONSE') lastPlannerResponseOffset = start + pos;
                } catch { /* skip malformed line */ }
            }
            pos = end + 1;
        }
        return {
            lastUserInputOffset,
            hasUserInputAfterLastResponse: lastUserInputOffset !== null &&
                (lastPlannerResponseOffset === null || lastUserInputOffset > lastPlannerResponseOffset),
        };
    } catch (error) {
        diagnostic('transcript_inspect_failed', error);
        return null;
    } finally {
        if (fd !== undefined) {
            try { closeSync(fd); } catch { /* ignore close failure */ }
        }
    }
}

export function parseResumedConversationId(argv) {
    if (!Array.isArray(argv)) return null;
    let found = null;
    for (let i = 1; i < argv.length; ++i) {
        const arg = argv[i];
        if (typeof arg !== 'string') continue;
        if (arg === '--') break;
        const eq = arg.match(/^(?:--conversation|--resume|-r)=(.+)$/);
        if (eq) {
            found = uuid(eq[1]) ? eq[1] : null;
            continue;
        }
        if (arg === '--conversation' || arg === '--resume' || arg === '-r') {
            const next = argv[++i];
            found = uuid(next) ? next : null;
        }
    }
    return found;
}

export function parseInteractivePrompt(argv) {
    if (!Array.isArray(argv)) return false;
    for (let i = 1; i < argv.length; ++i) {
        const arg = argv[i];
        if (typeof arg !== 'string') continue;
        if (arg === '--') break;
        if (arg === '-i' || arg === '--prompt-interactive' ||
            arg.startsWith('-i=') || arg.startsWith('--prompt-interactive=')) {
            return true;
        }
    }
    return false;
}

const SHELL_NAMES = new Set(['sh', 'bash', 'zsh', 'dash', 'ksh', 'fish', 'ash']);

function readProcessInfo(pid) {
    if (!Number.isInteger(pid) || pid <= 1) return null;
    if (process.platform === 'linux') {
        try {
            const stat = readFileSync(`/proc/${pid}/stat`, 'utf8');
            const close = stat.lastIndexOf(')');
            if (close < 0) return null;
            const ppid = Number(stat.slice(close + 2).split(' ')[1]);
            const raw = readFileSync(`/proc/${pid}/cmdline`, 'utf8');
            const argv = raw.split('\0').filter(Boolean);
            return { ppid: Number.isInteger(ppid) ? ppid : 0, argv };
        } catch {
            return null;
        }
    }
    if (process.platform === 'darwin') {
        try {
            const line = execFileSync('ps', ['-o', 'ppid=,args=', '-p', String(pid)], {
                encoding: 'utf8',
                timeout: 1000,
                stdio: ['ignore', 'pipe', 'ignore'],
            }).trim();
            const match = line.match(/^(\d+)\s+(.+)$/);
            if (!match) return null;
            return { ppid: Number(match[1]), argv: match[2].trim().split(/\s+/) };
        } catch {
            return null;
        }
    }
    return null;
}

/**
 * Resolves the `--conversation=<id>` (or `--resume` / `-r`) argument from the
 * host `agy` process so an idle resumed worker can receive its first inbound
 * mail before any `PreInvocation` hook writes a launch state file.
 *
 * Walks past shell wrappers only and stops at the first non-shell ancestor so
 * a non-resumed `agy` inside another agent's shell never inherits a grandparent
 * conversation ID.
 */
export function detectResumedLaunch() {
    let pid = process.ppid;
    for (let depth = 0; depth < 4 && pid > 1; ++depth) {
        const info = readProcessInfo(pid);
        if (!info || info.argv.length === 0) break;
        const conversationId = parseResumedConversationId(info.argv);
        if (conversationId) {
            return { conversationId, hasPrompt: parseInteractivePrompt(info.argv) };
        }
        const name = basename(info.argv[0]).replace(/^-/, '');
        if (!SHELL_NAMES.has(name)) break;
        pid = info.ppid;
    }
    return null;
}

export function detectResumedConversationId() {
    return detectResumedLaunch()?.conversationId ?? null;
}

export function deliverViaAgentApi(conversationId, title, content, timeoutMs = 15_000) {
    const exe = process.env.ANTIGRAVITY_AGENTAPI_EXE || 'agy';
    const args = ['agentapi', 'send-message', `--title=${title}`, conversationId, content];
    return new Promise(resolve => {
        let settled = false;
        const finish = ok => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            resolve(ok);
        };
        const child = spawn(exe, args, {
            stdio: ['ignore', 'ignore', 'pipe'],
            env: { ...process.env, ANTIGRAVITY_CONVERSATION_ID: conversationId },
        });
        let stderr = '';
        child.stderr.on('data', chunk => {
            if (stderr.length < 2048) stderr += chunk.toString('utf8');
        });
        child.once('error', error => {
            diagnostic('agentapi_delivery_failed', error);
            finish(false);
        });
        child.once('close', code => {
            if (code !== 0) {
                diagnostic('agentapi_delivery_failed', new Error(`agentapi exited ${code}: ${stderr.trim()}`));
                finish(false);
                return;
            }
            finish(true);
        });
        const timer = setTimeout(() => {
            try { child.kill('SIGTERM'); } catch { /* ignore */ }
            diagnostic('agentapi_delivery_timeout', new Error('agentapi send-message timed out'));
            finish(false);
        }, timeoutMs);
    });
}
