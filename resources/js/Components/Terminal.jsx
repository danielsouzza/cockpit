import '@xterm/xterm/css/xterm.css';
import { ClipboardAddon } from '@xterm/addon-clipboard';
import { FitAddon } from '@xterm/addon-fit';
import { Terminal as XTerm } from '@xterm/xterm';
import { useEffect, useRef, useState } from 'react';

/**
 * Thin wrapper around xterm.js, wired to a WebSocket that talks straight
 * to agent-runner (never through Laravel/Reverb) — see
 * agent-runner/README.md for the wire protocol.
 */
export default function Terminal({ wsUrl, agentRunnerHttpUrl, hookToken, projectPath, onNotRunning, onExit }) {
    const containerRef = useRef(null);
    const voiceToggleRef = useRef(null);
    // null = parado; string = ouvindo (texto parcial até agora).
    const [voice, setVoice] = useState(null);
    const [voiceError, setVoiceError] = useState(null);
    const voiceSupported = typeof window !== 'undefined' && !!(window.SpeechRecognition || window.webkitSpeechRecognition);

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

        // Voice fallback (mic button). Hold-space is `claude`'s OWN
        // native dictation now — agent-runner records from the host's
        // PulseAudio (see docker-compose.yaml), so that path only works
        // with the browser on the same machine as Docker. This button
        // is for when it isn't: the browser transcribes (Web Speech API
        // — Chrome/Edge; audio goes to the browser vendor's speech
        // service) and types the text into the pty, no Enter.
        const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        let recognition = null;
        let finalText = '';

        const startVoice = () => {
            if (!SpeechRecognition || recognition) return;

            finalText = '';
            setVoiceError(null);
            recognition = new SpeechRecognition();
            recognition.lang = navigator.language || 'pt-BR';
            recognition.continuous = true;
            recognition.interimResults = true;

            recognition.onresult = (e) => {
                let interim = '';
                for (let i = e.resultIndex; i < e.results.length; i++) {
                    if (e.results[i].isFinal) finalText += e.results[i][0].transcript;
                    else interim += e.results[i][0].transcript;
                }
                setVoice(finalText + interim);
            };
            recognition.onerror = (e) => {
                if (e.error !== 'no-speech' && e.error !== 'aborted') {
                    setVoiceError(e.error === 'not-allowed' ? 'Microfone bloqueado pelo navegador.' : `Voz: ${e.error}`);
                }
            };
            recognition.onend = () => {
                const text = finalText.trim();
                if (text && ws.readyState === WebSocket.OPEN) {
                    ws.send(JSON.stringify({ type: 'input', data: text }));
                }
                recognition = null;
                setVoice(null);
                term.focus();
            };

            setVoice('');
            recognition.start();
        };

        const stopVoice = () => recognition?.stop();
        voiceToggleRef.current = () => (recognition ? stopVoice() : startVoice());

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

        return () => {
            recognition?.abort();
            voiceToggleRef.current = null;
            containerRef.current?.removeEventListener('paste', onPaste, true);
            resizeObserver.disconnect();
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
            {voiceSupported && (
                <button
                    type="button"
                    onClick={() => voiceToggleRef.current?.()}
                    title="Ditado pelo navegador (no PC do Docker, prefira segurar espaço — voz nativa do claude)"
                    style={{
                        position: 'absolute', top: '8px', right: '14px', zIndex: 5,
                        display: 'flex', alignItems: 'center', gap: '6px', maxWidth: '60%',
                        padding: '5px 10px', borderRadius: '999px', fontSize: '12px', cursor: 'pointer',
                        border: '1px solid rgba(169, 205, 251, 0.35)',
                        background: voice !== null ? 'rgba(145, 132, 217, 0.9)' : 'rgba(35, 37, 50, 0.85)',
                        color: '#e9e9ed',
                    }}
                >
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect x="9" y="2" width="6" height="12" rx="3"></rect><path d="M5 10a7 7 0 0 0 14 0"></path><line x1="12" y1="17" x2="12" y2="22"></line></svg>
                    {voice !== null && <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{voice || 'ouvindo…'}</span>}
                </button>
            )}
            {voiceError && (
                <div style={{ position: 'absolute', top: '40px', right: '14px', zIndex: 5, fontSize: '12px', color: '#e08a8a' }}>{voiceError}</div>
            )}
        </div>
    );
}
