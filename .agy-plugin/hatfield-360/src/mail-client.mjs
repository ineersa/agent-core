import { connect } from 'node:net';
import { createInterface } from 'node:readline';
import { diagnostic, object } from './protocol.mjs';

const maxFrameBytes = 65_536;

export class MailClient {
    constructor(endpoint, launchId, token, onMail) {
        this.endpoint = endpoint;
        this.launchId = launchId;
        this.token = token;
        this.onMail = onMail;
        this.socket = null;
        this.ready = null;
        this.hello = null;
        this.nextId = 1;
        this.waiting = new Map();
    }

    connect() {
        if (this.ready) return this.ready;
        this.ready = new Promise(resolve => {
            let settled = false;
            const finish = value => {
                if (settled) return;
                settled = true;
                resolve(value);
            };
            const socket = connect(this.endpoint);
            socket.on('error', error => {
                diagnostic('mail_socket_error', error);
                finish(null);
            });
            socket.on('close', () => {
                this.socket = null;
                this.ready = null;
                this.hello = null;
                for (const settle of this.waiting.values()) settle(null);
                this.waiting.clear();
                finish(null);
            });
            socket.on('connect', () => {
                socket.write(`${JSON.stringify({ type: 'hello', launchId: this.launchId, token: this.token })}\n`);
            });
            createInterface({ input: socket }).on('line', line => {
                if (Buffer.byteLength(line) > maxFrameBytes) {
                    diagnostic('mail_frame_too_large');
                    socket.destroy();
                    return;
                }
                let frame;
                try { frame = JSON.parse(line); }
                catch (error) { diagnostic('mail_frame_parse_failed', error); return; }
                if (!object(frame) || typeof frame.type !== 'string') return;
                if (frame.type === 'hello') {
                    if (frame.ok === true && typeof frame.name === 'string' && typeof frame.worker === 'boolean') {
                        this.hello = { name: frame.name, worker: frame.worker };
                        this.socket = socket;
                        finish(this.hello);
                    } else {
                        diagnostic('mail_hello_refused', new Error(String(frame.error ?? 'refused')));
                        socket.destroy();
                        finish(null);
                    }
                } else if (frame.type === 'mail' && object(frame.message)) {
                    try { this.onMail(frame.message, this.hello?.name ?? ''); }
                    catch (error) { diagnostic('mail_handler_failed', error); }
                } else if (frame.type === 'result' && typeof frame.id === 'number') {
                    const settle = this.waiting.get(frame.id);
                    if (settle) {
                        this.waiting.delete(frame.id);
                        settle(frame);
                    }
                }
            });
        });
        return this.ready;
    }

    async request(body, timeoutMs = 35_000) {
        const hello = await this.connect();
        if (!hello || !this.socket) return null;
        const id = this.nextId++;
        const payload = `${JSON.stringify({ ...body, id })}\n`;
        if (Buffer.byteLength(payload) > maxFrameBytes + 1) {
            return { type: 'result', id, ok: false, error: 'invalid' };
        }
        return new Promise(resolve => {
            const timer = setTimeout(() => {
                this.waiting.delete(id);
                resolve(null);
            }, timeoutMs);
            this.waiting.set(id, reply => {
                clearTimeout(timer);
                resolve(reply);
            });
            this.socket.write(payload);
        });
    }

    close() {
        if (this.socket) {
            this.socket.destroy();
            this.socket = null;
        }
        this.ready = null;
    }
}
