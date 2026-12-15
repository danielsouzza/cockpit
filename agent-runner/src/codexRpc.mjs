import { spawn } from "node:child_process";
import { EventEmitter } from "node:events";
import { createInterface } from "node:readline";

export class CodexRpc extends EventEmitter {
    #calls = new Map();
    #sequence = 0;

    constructor(home) {
        super();
        const env = { ...process.env, CODEX_HOME: home };
        delete env.OPENAI_API_KEY;
        delete env.CODEX_API_KEY;
        this.child = spawn("codex", [
            "-c", 'cli_auth_credentials_store="file"', "app-server", "--listen", "stdio://",
        ], { env, cwd: home, stdio: ["pipe", "pipe", "ignore"] });
        const stop = () => {
            if (this.closed) return;
            this.closed = true;
            for (const { reject, timer } of this.#calls.values()) {
                clearTimeout(timer);
                reject(new Error("O App Server do Codex encerrou."));
            }
            this.#calls.clear();
            this.child.kill();
            this.emit("closed");
        };
        this.child.once("error", stop);
        this.child.once("close", stop);
        this.child.stdin.on("error", stop);
        createInterface({ input: this.child.stdout }).on("line", (line) => {
            let message;
            try { message = JSON.parse(line); } catch { return; }
            if (message.method) {
                this.emit("message", message);
                return;
            }
            const call = this.#calls.get(message.id);
            if (!call) return;
            this.#calls.delete(message.id);
            clearTimeout(call.timer);
            if (message.error) call.reject(new Error(message.error.message));
            else call.resolve(message.result);
        });
    }

    write(message) {
        if (this.closed) throw new Error("Sem conexão com o App Server do Codex.");
        this.child.stdin.write(JSON.stringify(message) + "\n");
    }

    call(method, params) {
        if (this.closed) return Promise.reject(new Error("Sem conexão com o App Server do Codex."));
        const id = ++this.#sequence;
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                this.#calls.delete(id);
                reject(new Error(`O Codex demorou para responder a ${method}.`));
            }, 30_000);
            this.#calls.set(id, { resolve, reject, timer });
            this.write({ id, method, params });
        });
    }

    async initialize() {
        await this.call("initialize", {
            clientInfo: { name: "cockpit", title: "Cockpit", version: "1.0.0" },
            capabilities: { experimentalApi: true },
        });
        this.write({ method: "initialized" });
        return this;
    }
}
