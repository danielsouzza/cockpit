import '@xterm/xterm/css/xterm.css';
import { ClipboardAddon } from '@xterm/addon-clipboard';
import { FitAddon } from '@xterm/addon-fit';
import { Terminal as XTerm } from '@xterm/xterm';
import { useEffect, useRef } from 'react';

/**
 * Thin wrapper around xterm.js, wired to a WebSocket that talks straight
 * to agent-runner (never through Laravel/Reverb) — see
 * agent-runner/README.md for the wire protocol.
 */
export default function Terminal({ wsUrl, agentRunnerHttpUrl, hookToken, projectPath, onNotRunning, onExit }) {
    const containerRef = useRef(null);

    useEffect(() => {
        const term = new XTerm({
            cursorBlink: true,
            fontSize: 13,
            theme: {
                background: '#12151b',
                foreground: '#e9e9ed',
                cursor: '#a9cdfb',
                selectionBackground: 'rgba(91, 157, 245, 0.3)',
            },
        });
        const fitAddon = new FitAddon();
        term.loadAddon(fitAddon);
        // `claude` turns on mouse tracking and does its own selection —
        // xterm never sees a selection there. It copies by emitting
        // OSC 52 (that's its "copied to clipboard" toast), which xterm
        // drops unless this addon is loaded. Custom provider so the
        // write goes through copyText (execCommand fallback on plain
        // http), and reads are refused: nothing in the pty gets to
        // query the user's clipboard.
        term.loadAddon(new ClipboardAddon(undefined, {
            readText: () => '',
            writeText: (_selection, text) => copyText(text),
        }));
        term.open(containerRef.current);
        fitAddon.fit();

        const ws = new WebSocket(wsUrl);

        const sendResize = () => {
            // Escondido (display: none) — não encolhe o pty pra zero.
            if (!containerRef.current?.clientWidth || !containerRef.current?.clientHeight) return;
            fitAddon.fit();
            if (ws.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ type: 'resize', cols: term.cols, rows: term.rows }));
            }
        };

        ws.onopen = sendResize;

        ws.onmessage = (event) => {
            const msg = JSON.parse(event.data);
            if (msg.type === 'data') term.write(msg.data);
            if (msg.type === 'exit') onExit?.(msg.exitCode);
            if (msg.type === 'not_running') onNotRunning?.();
        };

        const inputDisposable = term.onData((data) => {
            if (ws.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ type: 'input', data }));
            }
        });

        // `claude` runs inside agent-runner — a headless container with
        // no clipboard of its own, so its normal image-paste path
        // (shelling out to xclip/wl-paste against the OS clipboard)
        // never finds anything there ("imagem não encontrada" — it's
        // claude ITSELF trying and failing, not xterm). The browser is
        // the only thing in this chain that actually sees the user's
        // clipboard, so on an image paste we grab the bytes here,
        // upload them to agent-runner's own filesystem (inside the
        // project folder, so Read() can reach it), and type the
        // resulting path into the terminal — not identical to native
        // paste's "[Image #1]" treatment, but claude can Read() it once
        // asked to look at that file.
        const uploadAndType = async (blob, mime) => {
            const reader = new FileReader();
            reader.onload = async () => {
                const base64 = reader.result.split(',')[1];

                try {
                    const res = await fetch(`${agentRunnerHttpUrl}/paste-image`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Authorization: `Bearer ${hookToken}`,
                        },
                        body: JSON.stringify({ project_path: projectPath, data: base64, mime }),
                    });

                    if (!res.ok) throw new Error(`upload failed: ${res.status}`);

                    const { path } = await res.json();
                    if (path && ws.readyState === WebSocket.OPEN) {
                        ws.send(JSON.stringify({ type: 'input', data: path }));
                    }
                } catch (err) {
                    console.error('cockpit: pasted-image upload failed', err);
                }
            };
            reader.readAsDataURL(blob);
        };

        // Path 1: a real browser paste action (right-click "Colar", Edit
        // menu) — fires a genuine DOM 'paste' event, caught here in the
        // capture phase before xterm's own listener on its hidden
        // textarea sees it.
        const onPaste = (e) => {
            const items = e.clipboardData?.items;
            if (!items) return;

            const imageItem = Array.from(items).find((item) => item.type.startsWith('image/'));
            if (!imageItem) return;

            e.preventDefault();
            e.stopPropagation();
            uploadAndType(imageItem.getAsFile(), imageItem.type);
        };
        containerRef.current.addEventListener('paste', onPaste, true);

        // Copy. xterm has no copy binding of its own: Ctrl+C always goes
        // to the pty as ^C, and `claude` redraws constantly (spinner,
        // status line), so a selection rarely survives long enough to
        // reach the right-click menu. So: copy on mouseup after a drag,
        // plus Ctrl+C / Ctrl+Shift+C / Cmd+C copy when there's a
        // selection (no selection → plain ^C, interrupt still works).
        //
        // Clipboard writes only reliably succeed inside a user-gesture
        // handler (Firefox requires it; Chrome wants focus) — writing
        // from onSelectionChange (fires on mousemove / redraws) worked
        // once, then got rejected. So onSelectionChange only *remembers*
        // the text (a redraw can clear the selection mid-drag), and the
        // actual write happens in mouseup/keydown. execCommand('copy')
        // is the synchronous fallback: plain http on a LAN IP has no
        // navigator.clipboard, and writeText can still reject.
        const execCopy = (text) => {
            const textarea = document.createElement('textarea');
            textarea.value = text;
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();
            try {
                document.execCommand('copy');
            } catch (err) {
                console.error('cockpit: execCommand copy failed', err);
            }
            document.body.removeChild(textarea);
            term.focus();
        };

        const copyText = (text) => {
            if (!text) return;

            if (!navigator.clipboard?.writeText) {
                execCopy(text);
                return;
            }

            navigator.clipboard.writeText(text).catch((err) => {
                console.warn('cockpit: clipboard.writeText failed, falling back to execCommand', err);
                execCopy(text);
            });
        };

        let lastSelection = '';
        const selectionDisposable = term.onSelectionChange(() => {
            if (term.hasSelection()) lastSelection = term.getSelection();
        });

        let dragging = false;
        const onMouseDown = (e) => {
            if (e.button !== 0) return;
            dragging = true;
            lastSelection = '';
        };
        // On window, not the container: the drag may end outside it.
        const onMouseUp = () => {
            if (!dragging) return;
            dragging = false;
            copyText(term.hasSelection() ? term.getSelection() : lastSelection);
        };
        containerRef.current.addEventListener('mousedown', onMouseDown, true);
        window.addEventListener('mouseup', onMouseUp, true);

        // Path 2: Ctrl+V / Cmd+V — xterm forwards this as a raw
        // keystroke straight to the pty instead of firing a DOM paste
        // event. That keystroke is `claude`'s OWN image-paste shortcut
        // (bound at the app level, not xterm's) — exactly the thing
        // that's broken in here, hence "imagem não encontrada". Since
        // we can't tell image-vs-text before reading the clipboard, and
        // that read is async while xterm needs a synchronous yes/no on
        // whether to forward the keystroke, this always blocks the
        // forward (returns false) and handles the paste itself —
        // image or text — instead of letting any of it reach claude's
        // native handler.
        term.attachCustomKeyEventHandler((event) => {
            const key = event.key.toLowerCase();

            if (event.type === 'keydown' && key === 'c' && (event.ctrlKey || event.metaKey) && term.hasSelection()) {
                copyText(term.getSelection());
                term.clearSelection();
                event.preventDefault();
                return false;
            }

            // Ctrl+Shift+C is the browser's "inspect element" — never
            // useful in here, and with claude owning the mouse there's
            // usually no xterm selection for the branch above to catch.
            if (event.type === 'keydown' && key === 'c' && event.ctrlKey && event.shiftKey) {
                event.preventDefault();
                return false;
            }

            if (event.type !== 'keydown' || key !== 'v' || !(event.ctrlKey || event.metaKey)) {
                return true;
            }

            if (!navigator.clipboard?.read) return true;

            navigator.clipboard
                .read()
                .then(async (clipboardItems) => {
                    for (const item of clipboardItems) {
                        const imageType = item.types.find((type) => type.startsWith('image/'));
                        if (imageType) {
                            uploadAndType(await item.getType(imageType), imageType);
                            return;
                        }
                    }

                    for (const item of clipboardItems) {
                        if (item.types.includes('text/plain')) {
                            const text = await (await item.getType('text/plain')).text();
                            if (text && ws.readyState === WebSocket.OPEN) {
                                ws.send(JSON.stringify({ type: 'input', data: text }));
                            }
                            return;
                        }
                    }
                })
                .catch((err) => console.error('cockpit: clipboard read failed', err));

            event.preventDefault();
            return false;
        });

        const resizeObserver = new ResizeObserver(sendResize);
        resizeObserver.observe(containerRef.current);

        // O pty tem um tamanho só, e o mesmo terminal pode estar aberto
        // em mais de uma tela (página do espaço + Workspace). Quem ganha
        // foco ou volta a ficar visível reafirma o próprio tamanho.
        const onVisible = () => {
            if (document.visibilityState === 'visible') sendResize();
        };
        term.textarea?.addEventListener('focus', sendResize);
        document.addEventListener('visibilitychange', onVisible);

        return () => {
            containerRef.current?.removeEventListener('paste', onPaste, true);
            resizeObserver.disconnect();
            term.textarea?.removeEventListener('focus', sendResize);
            document.removeEventListener('visibilitychange', onVisible);
            selectionDisposable.dispose();
            containerRef.current?.removeEventListener('mousedown', onMouseDown, true);
            window.removeEventListener('mouseup', onMouseUp, true);
            inputDisposable.dispose();
            ws.close();
            term.dispose();
        };
    }, [wsUrl]);

    return (
        <div style={{ position: 'relative', height: '100%', width: '100%' }}>
            <div ref={containerRef} className="h-full w-full" />
        </div>
    );
}
