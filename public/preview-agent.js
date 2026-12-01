/*
 * Agente do preview do Cockpit — roda DENTRO da página do projeto, no
 * iframe do preview. Carregado pelo script que o Traefik injeta
 * (infra/traefik/plugins-local/.../samesitenone.go), só em iframe.
 *
 * O Claude do projeto manda comandos (MCP cockpit → agent-runner → aba
 * do Cockpit → postMessage) e este script:
 *   - lê a página: árvore de elementos com referências (`ref`), texto;
 *   - age: clique, hover, digitar, preencher, selecionar, teclas, rolar,
 *     arrastar, esperar, JS;
 *   - guarda console e rede pra consulta;
 *   - mostra o que está fazendo: cursor próprio animado (não mexe no
 *     mouse de verdade) e borda de "agente trabalhando".
 *
 * Eventos são sintéticos (isTrusted = false): a maioria dos apps aceita;
 * diálogos nativos e upload por seletor de arquivo não.
 */
(function () {
    'use strict';

    if (window.top === window || window.__cockpitAgent) return;
    window.__cockpitAgent = true;

    var PARENT = window.parent;
    var COCKPIT_ORIGIN = (function () {
        try {
            return new URL(document.currentScript && document.currentScript.src).origin;
        } catch (e) {
            return 'http://cockpit.localhost';
        }
    })();

    /* ------------------------------------------------------------------ */
    /* Console e rede: buffers circulares pra o Claude consultar.          */
    /* ------------------------------------------------------------------ */

    var LOG_MAX = 300;
    var logs = [];
    var requests = [];

    function push(list, item) {
        list.push(item);
        if (list.length > LOG_MAX) list.shift();
    }

    function stringify(value) {
        if (typeof value === 'string') return value;
        if (value instanceof Error) return value.name + ': ' + value.message + (value.stack ? '\n' + value.stack.split('\n').slice(1, 4).join('\n') : '');
        try {
            var seen = new WeakSet();
            return JSON.stringify(value, function (k, v) {
                if (typeof v === 'object' && v !== null) {
                    if (seen.has(v)) return '[circular]';
                    seen.add(v);
                }
                if (v instanceof Element) return '<' + v.tagName.toLowerCase() + '>';
                return v;
            });
        } catch (e) {
            return String(value);
        }
    }

    ['log', 'info', 'warn', 'error', 'debug'].forEach(function (level) {
        var original = console[level];
        console[level] = function () {
            try {
                push(logs, { level: level, text: Array.prototype.map.call(arguments, stringify).join(' ').slice(0, 2000), at: Date.now() });
            } catch (e) {}
            return original.apply(this, arguments);
        };
    });

    window.addEventListener('error', function (e) {
        push(logs, { level: 'error', text: 'Uncaught ' + (e.error ? stringify(e.error) : e.message) + (e.filename ? ' (' + e.filename + ':' + e.lineno + ')' : ''), at: Date.now() });
    });
    window.addEventListener('unhandledrejection', function (e) {
        push(logs, { level: 'error', text: 'Unhandled rejection: ' + stringify(e.reason), at: Date.now() });
    });

    if (window.fetch) {
        var originalFetch = window.fetch;
        window.fetch = function (input, init) {
            var started = Date.now();
            var method = ((init && init.method) || (input && input.method) || 'GET').toUpperCase();
            var url = typeof input === 'string' ? input : (input && input.url) || String(input);
            return originalFetch.apply(this, arguments).then(
                function (res) {
                    push(requests, { method: method, url: url, status: res.status, ms: Date.now() - started, type: 'fetch' });
                    return res;
                },
                function (err) {
                    push(requests, { method: method, url: url, status: 0, error: String(err), ms: Date.now() - started, type: 'fetch' });
                    throw err;
                },
            );
        };
    }

    var xhrOpen = XMLHttpRequest.prototype.open;
    var xhrSend = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.open = function (method, url) {
        this.__cockpit = { method: String(method).toUpperCase(), url: String(url) };
        return xhrOpen.apply(this, arguments);
    };
    XMLHttpRequest.prototype.send = function () {
        var xhr = this;
        var info = xhr.__cockpit;
        if (info) {
            info.started = Date.now();
            xhr.addEventListener('loadend', function () {
                push(requests, { method: info.method, url: info.url, status: xhr.status, ms: Date.now() - info.started, type: 'xhr' });
            });
        }
        return xhrSend.apply(this, arguments);
    };

    /* ------------------------------------------------------------------ */
    /* Referências estáveis pros elementos (`ref`).                        */
    /* ------------------------------------------------------------------ */

    var refOf = new WeakMap();
    var byRef = new Map();
    var nextRef = 1;

    function ref(el) {
        var id = refOf.get(el);
        if (!id) {
            id = nextRef++;
            refOf.set(el, id);
        }
        byRef.set(id, new WeakRef(el));
        return id;
    }

    function element(target) {
        if (target == null) return null;
        if (typeof target === 'number' || /^\d+$/.test(String(target))) {
            var weak = byRef.get(Number(target));
            var el = weak && weak.deref();
            if (!el || !el.isConnected) throw new Error('ref ' + target + ' não existe mais na página — leia a página de novo (preview_snapshot).');
            return el;
        }
        var found = document.querySelector(String(target));
        if (!found) throw new Error('Nada encontrado para o seletor ' + target + '.');
        return found;
    }

    /* ------------------------------------------------------------------ */
    /* Leitura da página: papel, nome e estado de cada elemento.           */
    /* ------------------------------------------------------------------ */

    var LANDMARKS = { NAV: 'navigation', MAIN: 'main', HEADER: 'banner', FOOTER: 'contentinfo', ASIDE: 'complementary', FORM: 'form', DIALOG: 'dialog', TABLE: 'table', UL: 'list', OL: 'list' };
    var SKIP = { SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEMPLATE: 1, META: 1, LINK: 1, HEAD: 1, SVG: 0 };
    var INTERACTIVE_ROLES = { button: 1, link: 1, textbox: 1, searchbox: 1, checkbox: 1, radio: 1, combobox: 1, listbox: 1, option: 1, slider: 1, spinbutton: 1, switch: 1, tab: 1, menuitem: 1, menuitemcheckbox: 1, menuitemradio: 1, treeitem: 1, clickable: 1 };

    function roleOf(el) {
        var explicit = el.getAttribute('role');
        if (explicit) return explicit.split(' ')[0];
        var tag = el.tagName;
        if (tag === 'A') return el.hasAttribute('href') ? 'link' : null;
        if (tag === 'BUTTON' || tag === 'SUMMARY') return 'button';
        if (tag === 'SELECT') return el.multiple ? 'listbox' : 'combobox';
        if (tag === 'TEXTAREA') return 'textbox';
        if (tag === 'OPTION') return 'option';
        if (tag === 'IMG') return el.getAttribute('alt') ? 'img' : null;
        if (/^H[1-6]$/.test(tag)) return 'heading';
        if (tag === 'INPUT') {
            var type = (el.getAttribute('type') || 'text').toLowerCase();
            if (type === 'hidden') return null;
            if (type === 'checkbox') return 'checkbox';
            if (type === 'radio') return 'radio';
            if (type === 'range') return 'slider';
            if (type === 'number') return 'spinbutton';
            if (type === 'search') return 'searchbox';
            if (type === 'submit' || type === 'button' || type === 'reset' || type === 'image') return 'button';
            if (type === 'file') return 'file';
            return 'textbox';
        }
        if (el.isContentEditable && (!el.parentElement || !el.parentElement.isContentEditable)) return 'textbox';
        if (LANDMARKS[tag]) return LANDMARKS[tag];
        if (tag === 'LI') return 'listitem';
        if (tag === 'LABEL') return 'label';
        return null;
    }

    function looksClickable(el) {
        if (el.hasAttribute('onclick') || (el.hasAttribute('tabindex') && el.tabIndex >= 0)) return true;
        if (el.tagName === 'DIV' || el.tagName === 'SPAN' || el.tagName === 'LI' || el.tagName === 'I' || el.tagName === 'SVG') {
            var style = getComputedStyle(el);
            if (style.cursor === 'pointer') {
                var parent = el.parentElement;
                return !parent || getComputedStyle(parent).cursor !== 'pointer';
            }
        }
        return false;
    }

    function squish(text, max) {
        text = String(text || '').replace(/\s+/g, ' ').trim();
        return max && text.length > max ? text.slice(0, max - 1) + '…' : text;
    }

    function labelText(el) {
        if (el.id) {
            var label = document.querySelector('label[for="' + CSS.escape(el.id) + '"]');
            if (label) return label.innerText;
        }
        var wrapping = el.closest('label');
        return wrapping ? wrapping.innerText : '';
    }

    function nameOf(el, role) {
        var by = el.getAttribute('aria-labelledby');
        if (by) {
            var text = by.split(/\s+/).map(function (id) {
                var target = document.getElementById(id);
                return target ? target.innerText : '';
            }).join(' ');
            if (squish(text)) return squish(text, 100);
        }
        var aria = el.getAttribute('aria-label');
        if (aria) return squish(aria, 100);
        if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
            var type = (el.getAttribute('type') || '').toLowerCase();
            if (type === 'submit' || type === 'button' || type === 'reset') return squish(el.value || type, 100);
            return squish(labelText(el) || el.getAttribute('placeholder') || el.getAttribute('title') || el.getAttribute('name'), 100);
        }
        if (el.tagName === 'IMG') return squish(el.getAttribute('alt'), 100);
        if (role === 'navigation' || role === 'main' || role === 'banner' || role === 'contentinfo' || role === 'complementary' || role === 'list' || role === 'table' || role === 'form') {
            return squish(el.getAttribute('title'), 80);
        }
        var inner = el.innerText;
        if (!squish(inner)) {
            var img = el.querySelector('img[alt],svg[aria-label],[title]');
            inner = img ? img.getAttribute('alt') || img.getAttribute('aria-label') || img.getAttribute('title') : el.getAttribute('title');
        }
        return squish(inner, 100);
    }

    function stateOf(el, role) {
        var parts = [];
        if (role === 'heading') parts.push('nível ' + (el.getAttribute('aria-level') || el.tagName.slice(1)));
        if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') {
            var type = (el.getAttribute('type') || '').toLowerCase();
            if (type === 'checkbox' || type === 'radio') parts.push(el.checked ? 'marcado' : 'desmarcado');
            else if (type === 'password') parts.push(el.value ? 'valor="••••"' : 'vazio');
            else if (role === 'textbox' || role === 'searchbox' || role === 'spinbutton' || role === 'slider') parts.push(el.value ? 'valor="' + squish(el.value, 80) + '"' : 'vazio');
            if (type && type !== 'text' && role === 'textbox') parts.push('tipo=' + type);
        }
        if (el.tagName === 'SELECT') {
            var selected = Array.prototype.filter.call(el.options, function (o) { return o.selected; }).map(function (o) { return squish(o.text, 40); });
            parts.push('selecionado="' + selected.join(', ') + '"');
            parts.push('opções: ' + Array.prototype.slice.call(el.options, 0, 15).map(function (o) { return squish(o.text, 30); }).join(' | ') + (el.options.length > 15 ? ' …' : ''));
        }
        if (el.isContentEditable && role === 'textbox') parts.push(squish(el.innerText) ? 'valor="' + squish(el.innerText, 80) + '"' : 'vazio');
        if (el.getAttribute('aria-checked')) parts.push(el.getAttribute('aria-checked') === 'true' ? 'marcado' : 'desmarcado');
        if (el.getAttribute('aria-expanded')) parts.push(el.getAttribute('aria-expanded') === 'true' ? 'aberto' : 'fechado');
        if (el.getAttribute('aria-selected') === 'true') parts.push('selecionado');
        if (el.getAttribute('aria-current') && el.getAttribute('aria-current') !== 'false') parts.push('atual');
        if (el.disabled || el.getAttribute('aria-disabled') === 'true') parts.push('desabilitado');
        if (el.required) parts.push('obrigatório');
        if (el === document.activeElement) parts.push('em foco');
        if (role === 'link') {
            var href = el.getAttribute('href') || '';
            if (href && href !== '#' && !/^javascript:/i.test(href)) parts.push('→ ' + squish(href, 80));
        }
        return parts;
    }

    function visible(el, style) {
        if (el.getAttribute('aria-hidden') === 'true' || el.hidden) return false;
        if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse' || style.opacity === '0') return false;
        return true;
    }

    function inViewport(rect) {
        return rect.bottom > 0 && rect.right > 0 && rect.top < innerHeight && rect.left < innerWidth;
    }

    /**
     * Texto indentado: uma linha por elemento relevante, `[ref=N]` nos que
     * dá pra usar em ações. filter "interactive" (padrão): interativos +
     * títulos + regiões pra contexto; "all": também textos soltos.
     */
    function snapshot(args) {
        args = args || {};
        var all = args.filter === 'all';
        var viewportOnly = !!args.viewport_only;
        var maxChars = Math.min(Number(args.max_chars) || 30000, 120000);
        var root = args.ref != null ? element(args.ref) : document.body;
        var lines = [];
        var size = 0;
        var truncated = false;
        var visited = 0;

        function emit(depth, text) {
            if (truncated) return;
            var line = new Array(depth + 1).join('  ') + '- ' + text;
            size += line.length + 1;
            if (size > maxChars) {
                truncated = true;
                return;
            }
            lines.push(line);
        }

        function walk(node, depth) {
            if (truncated || ++visited > 20000) return;

            if (node.nodeType === Node.TEXT_NODE) {
                if (!all) return;
                var text = squish(node.textContent, 200);
                if (text && node.parentElement && !roleOf(node.parentElement)) emit(depth, 'texto "' + text + '"');
                return;
            }
            if (node.nodeType !== Node.ELEMENT_NODE) return;

            var el = node;
            if (SKIP[el.tagName] === 1 || el === overlayHost) return;

            var style = getComputedStyle(el);
            if (!visible(el, style)) return;

            var role = roleOf(el);
            if (!role && looksClickable(el)) role = 'clickable';

            var rect = el.getBoundingClientRect();
            var sized = rect.width > 0 && rect.height > 0;
            var childDepth = depth;

            if (role && (sized || role === 'option') && (!viewportOnly || inViewport(rect))) {
                var interactive = INTERACTIVE_ROLES[role] === 1 || role === 'file';
                var structural = role === 'heading' || role === 'img' || LANDMARKS[el.tagName] === role || role === 'dialog' || role === 'navigation' || role === 'main' || role === 'form';
                if (interactive || structural || all) {
                    var name = nameOf(el, role);
                    var state = stateOf(el, role);
                    var label = role + (name ? ' "' + name.replace(/"/g, "'") + '"' : '');
                    if (interactive) label += ' [ref=' + ref(el) + ']';
                    if (state.length) label += ' (' + state.join(', ') + ')';
                    if (interactive && !inViewport(rect)) label += ' {fora da tela}';
                    emit(depth, label);
                    childDepth = depth + 1;
                    // Nome já leva o texto de botão/link: não repetir os filhos.
                    if (interactive && role !== 'listbox' && role !== 'combobox' && el.tagName !== 'SELECT') {
                        if (el.querySelector('input,select,textarea,button,a[href]') === null) return;
                    }
                    if (el.tagName === 'SELECT') return;
                }
            }

            if (el.tagName === 'IFRAME') {
                emit(childDepth, 'iframe ' + squish(el.getAttribute('src') || '', 80) + ' (conteúdo não acessível)');
                return;
            }

            var children = el.shadowRoot ? el.shadowRoot.childNodes : el.childNodes;
            for (var i = 0; i < children.length; i++) walk(children[i], childDepth);
        }

        walk(root, 0);

        var scrollMax = Math.max(0, document.documentElement.scrollHeight - innerHeight);
        var head = 'página: ' + (document.title || '(sem título)') + ' — ' + location.pathname + location.search + location.hash
            + ' | viewport ' + innerWidth + 'x' + innerHeight + ', rolagem ' + Math.round(scrollY) + '/' + scrollMax;
        var dialog = document.querySelector('dialog[open],[role=dialog]:not([aria-hidden=true]),[aria-modal=true]');
        if (dialog && visible(dialog, getComputedStyle(dialog))) head += '\nhá um diálogo aberto';

        return head + '\n' + (lines.length ? lines.join('\n') : '(nada interativo visível)')
            + (truncated ? '\n… (cortado em ' + maxChars + ' caracteres — use ref pra ler um pedaço, ou viewport_only)' : '');
    }

    function pageText(args) {
        var max = Math.min(Number((args || {}).max_chars) || 30000, 120000);
        var text = (document.body ? document.body.innerText : '').replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
        return 'página: ' + (document.title || '') + ' — ' + location.pathname + '\n' + (text.length > max ? text.slice(0, max) + '\n… (cortado)' : text);
    }

    /* ------------------------------------------------------------------ */
    /* Overlay: cursor animado, borda de "trabalhando", destaque do alvo.  */
    /* ------------------------------------------------------------------ */

    var overlayHost = null;
    var ui = null;
    var cursorPos = null;
    var idleTimer = null;

    function overlay() {
        if (ui && overlayHost && overlayHost.isConnected) return ui;

        overlayHost = document.createElement('cockpit-agent-overlay');
        overlayHost.style.cssText = 'position:fixed;inset:0;pointer-events:none;z-index:2147483647;display:block;';
        var shadow = overlayHost.attachShadow({ mode: 'closed' });
        shadow.innerHTML =
            '<style>' +
            ':host{all:initial}' +
            '.frame{position:fixed;inset:0;border-radius:2px;box-shadow:inset 0 0 0 2px rgba(91,157,245,.9),inset 0 0 24px rgba(91,157,245,.35);opacity:0;transition:opacity .35s ease}' +
            '.frame.on{opacity:1;animation:breathe 2.4s ease-in-out infinite}' +
            '@keyframes breathe{50%{box-shadow:inset 0 0 0 2px rgba(91,157,245,.6),inset 0 0 36px rgba(91,157,245,.2)}}' +
            '.cursor{position:fixed;left:0;top:0;width:22px;height:22px;opacity:0;transition:opacity .3s ease;will-change:transform}' +
            '.cursor.on{opacity:1}' +
            '.cursor svg{display:block;filter:drop-shadow(0 1px 2px rgba(0,0,0,.45));transform-origin:3px 2px}' +
            '.tag{position:absolute;left:18px;top:18px;padding:2px 7px;border-radius:9px;background:#5b9df5;color:#fff;font:600 11px/16px Inter,system-ui,sans-serif;white-space:nowrap}' +
            '.ripple{position:fixed;width:28px;height:28px;margin:-14px 0 0 -14px;border-radius:50%;border:2px solid #5b9df5;animation:ripple .45s ease-out forwards}' +
            '@keyframes ripple{from{transform:scale(.3);opacity:1}to{transform:scale(1.5);opacity:0}}' +
            '.mark{position:fixed;border:2px solid #5b9df5;border-radius:4px;background:rgba(91,157,245,.12);transition:opacity .4s ease}' +
            '@media (prefers-reduced-motion:reduce){.frame.on{animation:none}}' +
            '</style>' +
            '<div class="frame"></div>' +
            '<div class="cursor"><svg width="22" height="22" viewBox="0 0 22 22"><path d="M3 2 L3 18 L7.5 13.8 L10.6 20.5 L13.4 19.2 L10.4 12.6 L16.5 12.6 Z" fill="#5b9df5" stroke="#fff" stroke-width="1.4" stroke-linejoin="round"/></svg><span class="tag">Claude</span></div>';
        document.documentElement.appendChild(overlayHost);

        ui = {
            shadow: shadow,
            frame: shadow.querySelector('.frame'),
            cursor: shadow.querySelector('.cursor'),
            svg: shadow.querySelector('svg'),
        };
        return ui;
    }

    function working() {
        var o = overlay();
        o.frame.classList.add('on');
        o.cursor.classList.add('on');
        clearTimeout(idleTimer);
        idleTimer = setTimeout(function () {
            o.frame.classList.remove('on');
            o.cursor.classList.remove('on');
        }, 4000);
    }

    var reducedMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;

    function clamp(v, lo, hi) {
        return Math.max(lo, Math.min(hi, v));
    }

    // Suave nas pontas (polinômio de 5º grau).
    function ease(t) {
        t = clamp(t, 0, 1);
        return t * t * t * (t * (6 * t - 15) + 10);
    }

    /**
     * Trajeto "humano": duração cresce com o log da distância (lei de
     * Fitts), curva leve pro lado, passa um tiquinho do alvo e volta.
     */
    function trajectory(from, to) {
        var dx = to.x - from.x;
        var dy = to.y - from.y;
        var dist = Math.hypot(dx, dy);
        var duration = dist < 1 ? 0 : clamp(90 + 65 * Math.log2(dist / 24 + 1), 150, 400);
        var bend = (dx >= 0 ? 1 : -1) * Math.min(dist * 0.12, 32);
        var over = Math.min(dist * 0.03, 4);
        var steps = 18;
        var points = [];
        for (var i = 0; i <= steps; i++) {
            var t = i / steps;
            var main = ease(t / 0.82);
            var settle = ease((t - 0.7) / 0.3);
            var along = dist ? (main * (dist + over) - settle * over) / dist : 1;
            var side = Math.sin(Math.PI * clamp(along, 0, 1)) * bend / (dist || 1);
            points.push({ x: from.x + dx * along - dy * side, y: from.y + dy * along + dx * side });
        }
        return { duration: duration, points: points };
    }

    function place(o, p) {
        o.cursor.style.transform = 'translate(' + p.x.toFixed(1) + 'px,' + p.y.toFixed(1) + 'px)';
    }

    function moveCursor(to) {
        var o = overlay();
        working();
        var from = cursorPos || { x: innerWidth / 2, y: innerHeight / 2 };
        cursorPos = to;
        var plan = trajectory(from, to);
        if (reducedMotion || plan.duration === 0 || !o.cursor.animate) {
            place(o, to);
            return Promise.resolve();
        }
        place(o, to);
        o.cursor.animate(plan.points.map(function (p) {
            return { transform: 'translate(' + p.x.toFixed(1) + 'px,' + p.y.toFixed(1) + 'px)' };
        }), { duration: plan.duration, easing: 'linear' });
        // Inclina conforme a velocidade horizontal, como uma mão.
        var lean = Math.tanh((to.x - from.x) / (plan.duration || 1) / 1.6) * 10;
        o.svg.animate([{ transform: 'rotate(0deg)' }, { transform: 'rotate(' + lean.toFixed(1) + 'deg)' }, { transform: 'rotate(0deg)' }], { duration: plan.duration, easing: 'ease-in-out' });
        return new Promise(function (resolve) {
            setTimeout(resolve, plan.duration + 40);
        });
    }

    function ripple(p) {
        var o = overlay();
        var r = document.createElement('div');
        r.className = 'ripple';
        r.style.left = p.x + 'px';
        r.style.top = p.y + 'px';
        o.shadow.appendChild(r);
        setTimeout(function () { r.remove(); }, 500);
    }

    function mark(el) {
        var o = overlay();
        var rect = el.getBoundingClientRect();
        var m = document.createElement('div');
        m.className = 'mark';
        m.style.left = rect.left - 3 + 'px';
        m.style.top = rect.top - 3 + 'px';
        m.style.width = rect.width + 2 + 'px';
        m.style.height = rect.height + 2 + 'px';
        o.shadow.appendChild(m);
        setTimeout(function () { m.style.opacity = '0'; }, 500);
        setTimeout(function () { m.remove(); }, 950);
    }

    /* ------------------------------------------------------------------ */
    /* Ações.                                                              */
    /* ------------------------------------------------------------------ */

    function sleep(ms) {
        return new Promise(function (r) { setTimeout(r, ms); });
    }

    function describe(el) {
        var role = roleOf(el) || el.tagName.toLowerCase();
        var name = nameOf(el, role);
        return role + (name ? ' "' + name + '"' : '');
    }

    /** Rola até o elemento e devolve o ponto do clique (centro visível). */
    function aim(el) {
        el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
        var rect = el.getBoundingClientRect();
        if (rect.width === 0 && rect.height === 0) throw new Error(describe(el) + ' não está visível (tamanho zero).');
        var x = clamp(rect.left + rect.width / 2, 1, innerWidth - 2);
        var y = clamp(rect.top + rect.height / 2, 1, innerHeight - 2);
        var top = document.elementFromPoint(x, y);
        var covered = top && top !== el && !el.contains(top) && !top.contains(el) ? top : null;
        return { x: x, y: y, covered: covered };
    }

    function target(args) {
        if (args.ref != null || args.selector) return element(args.ref != null ? args.ref : args.selector);
        if (args.x != null && args.y != null) {
            var el = document.elementFromPoint(Number(args.x), Number(args.y));
            if (!el) throw new Error('Nada no ponto ' + args.x + ',' + args.y + '.');
            return el;
        }
        throw new Error('Diga o alvo: ref (de preview_snapshot), selector ou x/y.');
    }

    function mouse(el, type, p, extra) {
        var init = Object.assign({ bubbles: true, cancelable: true, composed: true, view: window, clientX: p.x, clientY: p.y, screenX: p.x, screenY: p.y, button: 0, buttons: 0 }, extra || {});
        var Ctor = /^pointer/.test(type) ? (window.PointerEvent || MouseEvent) : MouseEvent;
        if (Ctor !== MouseEvent) init = Object.assign({ pointerId: 1, pointerType: 'mouse', isPrimary: true }, init);
        return el.dispatchEvent(new Ctor(type, init));
    }

    function focusable(el) {
        return el.closest('input,textarea,select,button,a[href],[tabindex],[contenteditable=""],[contenteditable=true]') || el;
    }

    async function click(args) {
        var el = target(args);
        var p = aim(el);
        var hit = p.covered || el;
        mark(el);
        await moveCursor(p);
        var button = args.button === 'right' ? 2 : args.button === 'middle' ? 1 : 0;
        var count = clamp(Number(args.count) || 1, 1, 3);

        mouse(hit, 'pointerover', p);
        mouse(hit, 'mouseover', p);
        mouse(hit, 'pointermove', p);
        mouse(hit, 'mousemove', p);
        for (var i = 1; i <= count; i++) {
            mouse(hit, 'pointerdown', p, { button: button, buttons: 1 << button, detail: i });
            mouse(hit, 'mousedown', p, { button: button, buttons: 1 << button, detail: i });
            if (i === 1) {
                var f = focusable(hit);
                if (f.focus) f.focus({ preventScroll: true });
            }
            mouse(hit, 'pointerup', p, { button: button, detail: i });
            mouse(hit, 'mouseup', p, { button: button, detail: i });
            ripple(p);
            if (button === 2) mouse(hit, 'contextmenu', p, { button: 2, detail: i });
            else if (button === 0) {
                // .click() dispara a ação padrão (link, submit, checkbox) como um clique real.
                if (typeof hit.click === 'function') hit.click();
                else mouse(hit, 'click', p, { detail: i });
            }
            if (i === 2) mouse(hit, 'dblclick', p, { detail: 2 });
        }
        if (count === 3 && (hit.tagName === 'INPUT' || hit.tagName === 'TEXTAREA') && hit.select) hit.select();

        await sleep(120);
        return 'clicou em ' + describe(el) + (p.covered ? ' — atenção: estava coberto por ' + describe(p.covered) + ', o clique foi nele' : '');
    }

    async function hover(args) {
        var el = target(args);
        var p = aim(el);
        await moveCursor(p);
        var hit = p.covered || el;
        mouse(hit, 'pointerover', p);
        mouse(hit, 'pointerenter', p);
        mouse(hit, 'mouseover', p);
        mouse(hit, 'mouseenter', p);
        mouse(hit, 'pointermove', p);
        mouse(hit, 'mousemove', p);
        await sleep(150);
        return 'mouse sobre ' + describe(el);
    }

    function editable(el) {
        return el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.isContentEditable);
    }

    // Setter nativo: React/Vue percebem a mudança (o setter da instância é interceptado).
    function setNativeValue(el, value) {
        var proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : el.tagName === 'SELECT' ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
        var setter = Object.getOwnPropertyDescriptor(proto, 'value').set;
        setter.call(el, value);
    }

    function key(el, type, k) {
        var info = KEYS[k] || { key: k, code: k.length === 1 ? 'Key' + k.toUpperCase() : k };
        return el.dispatchEvent(new KeyboardEvent(type, { key: info.key, code: info.code, keyCode: info.keyCode || (k.length === 1 ? k.toUpperCase().charCodeAt(0) : 0), which: info.keyCode || 0, bubbles: true, cancelable: true, composed: true }));
    }

    var KEYS = {
        Enter: { key: 'Enter', code: 'Enter', keyCode: 13 },
        Tab: { key: 'Tab', code: 'Tab', keyCode: 9 },
        Escape: { key: 'Escape', code: 'Escape', keyCode: 27 },
        Backspace: { key: 'Backspace', code: 'Backspace', keyCode: 8 },
        Delete: { key: 'Delete', code: 'Delete', keyCode: 46 },
        ArrowUp: { key: 'ArrowUp', code: 'ArrowUp', keyCode: 38 },
        ArrowDown: { key: 'ArrowDown', code: 'ArrowDown', keyCode: 40 },
        ArrowLeft: { key: 'ArrowLeft', code: 'ArrowLeft', keyCode: 37 },
        ArrowRight: { key: 'ArrowRight', code: 'ArrowRight', keyCode: 39 },
        Home: { key: 'Home', code: 'Home', keyCode: 36 },
        End: { key: 'End', code: 'End', keyCode: 35 },
        PageUp: { key: 'PageUp', code: 'PageUp', keyCode: 33 },
        PageDown: { key: 'PageDown', code: 'PageDown', keyCode: 34 },
        ' ': { key: ' ', code: 'Space', keyCode: 32 },
    };

    function insertText(el, text) {
        // execCommand gera beforeinput/input "de verdade" (editores ricos, React).
        if (document.activeElement === el && document.execCommand && document.execCommand('insertText', false, text)) return;
        if (el.isContentEditable) {
            el.textContent += text;
        } else {
            var start = el.selectionStart != null ? el.selectionStart : el.value.length;
            var end = el.selectionEnd != null ? el.selectionEnd : el.value.length;
            setNativeValue(el, el.value.slice(0, start) + text + el.value.slice(end));
            try { el.setSelectionRange(start + text.length, start + text.length); } catch (e) {}
        }
        el.dispatchEvent(new InputEvent('input', { bubbles: true, composed: true, inputType: 'insertText', data: text }));
    }

    async function type(args) {
        var el = args.ref != null || args.selector ? target(args) : document.activeElement;
        if (args.ref != null || args.selector) {
            var p = aim(el);
            mark(el);
            await moveCursor(p);
            ripple(p);
            el.focus({ preventScroll: true });
        } else {
            working();
        }
        if (!editable(el)) throw new Error('O foco não está num campo de texto (' + (el ? describe(el) : 'nada') + '). Passe a ref do campo.');
        var text = String(args.text == null ? '' : args.text);
        var slow = text.length <= 200;
        for (var i = 0; i < text.length; i++) {
            var ch = text[i];
            if (ch === '\n' && el.tagName === 'INPUT') {
                await pressCombo(el, 'Enter');
                continue;
            }
            key(el, 'keydown', ch);
            key(el, 'keypress', ch);
            insertText(el, ch);
            key(el, 'keyup', ch);
            if (slow) await sleep(12);
        }
        if (!el.isContentEditable) el.dispatchEvent(new Event('change', { bubbles: true }));
        return 'digitou ' + text.length + ' caractere(s) em ' + describe(el);
    }

    async function fill(args) {
        var el = target(args);
        var p = aim(el);
        mark(el);
        await moveCursor(p);
        ripple(p);
        el.focus({ preventScroll: true });
        var value = String(args.value == null ? '' : args.value);

        if (el.tagName === 'SELECT') return selectOption(el, value);
        var inputType = (el.getAttribute('type') || '').toLowerCase();
        if (inputType === 'checkbox' || inputType === 'radio') {
            var want = /^(1|true|sim|on|yes|marcado)$/i.test(value);
            if (el.checked !== want) el.click();
            return describe(el) + (el.checked ? ' marcado' : ' desmarcado');
        }
        if (!editable(el)) throw new Error(describe(el) + ' não é um campo editável.');

        if (el.isContentEditable) {
            el.textContent = value;
            el.dispatchEvent(new InputEvent('input', { bubbles: true, composed: true, inputType: 'insertReplacementText', data: value }));
        } else {
            setNativeValue(el, value);
            el.dispatchEvent(new InputEvent('input', { bubbles: true, composed: true, inputType: 'insertReplacementText', data: value }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
        }
        el.dispatchEvent(new FocusEvent('blur', { bubbles: false }));
        el.dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
        return describe(el) + ' preenchido';
    }

    function selectOption(el, value) {
        var options = Array.prototype.slice.call(el.options);
        var wanted = String(value).split('|').map(function (v) { return v.trim(); });
        var matched = options.filter(function (o) {
            return wanted.indexOf(o.value) !== -1 || wanted.indexOf(squish(o.text)) !== -1;
        });
        if (!matched.length) {
            matched = options.filter(function (o) {
                return wanted.some(function (w) { return squish(o.text).toLowerCase().indexOf(w.toLowerCase()) !== -1; });
            });
        }
        if (!matched.length) throw new Error('Nenhuma opção "' + value + '". Opções: ' + options.map(function (o) { return squish(o.text, 30); }).join(' | '));
        if (!el.multiple) matched = matched.slice(0, 1);
        options.forEach(function (o) { o.selected = matched.indexOf(o) !== -1; });
        if (!el.multiple) setNativeValue(el, matched[0].value);
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        return describe(el) + ': selecionado ' + matched.map(function (o) { return '"' + squish(o.text, 40) + '"'; }).join(', ');
    }

    function tabbables() {
        return Array.prototype.filter.call(
            document.querySelectorAll('a[href],button,input,select,textarea,[tabindex],[contenteditable=""],[contenteditable=true]'),
            function (el) {
                if (el.disabled || el.tabIndex < 0 || (el.type === 'hidden')) return false;
                var r = el.getBoundingClientRect();
                return r.width > 0 && r.height > 0 && visible(el, getComputedStyle(el));
            },
        );
    }

    /** "Enter", "Control+a", "Shift+Tab"… com os efeitos padrão que eventos sintéticos não têm. */
    async function pressCombo(el, combo) {
        var parts = String(combo).split('+');
        var k = parts.pop();
        if (k === '' && combo.slice(-1) === '+') k = '+';
        var mods = parts.map(function (m) { return m.toLowerCase(); });
        var ctrl = mods.indexOf('control') !== -1 || mods.indexOf('ctrl') !== -1 || mods.indexOf('meta') !== -1 || mods.indexOf('cmd') !== -1;
        var shift = mods.indexOf('shift') !== -1;
        var normalized = KEYS[k] ? k : k.length === 1 ? k : k.charAt(0).toUpperCase() + k.slice(1);
        if (normalized === 'Esc') normalized = 'Escape';
        if (normalized === 'Space') normalized = ' ';

        var info = KEYS[normalized] || { key: normalized, code: normalized.length === 1 ? 'Key' + normalized.toUpperCase() : normalized };
        var init = { key: info.key, code: info.code, keyCode: info.keyCode || 0, which: info.keyCode || 0, ctrlKey: ctrl && mods.indexOf('meta') === -1, metaKey: mods.indexOf('meta') !== -1 || mods.indexOf('cmd') !== -1, shiftKey: shift, altKey: mods.indexOf('alt') !== -1, bubbles: true, cancelable: true, composed: true };
        var proceed = el.dispatchEvent(new KeyboardEvent('keydown', init));

        if (proceed) {
            var isField = el.tagName === 'INPUT' || el.tagName === 'TEXTAREA';
            if (normalized === 'Enter') {
                if (el.tagName === 'INPUT' && el.form) {
                    if (el.form.requestSubmit) el.form.requestSubmit();
                    else el.form.submit();
                } else if (el.tagName === 'TEXTAREA' || el.isContentEditable) {
                    insertText(el, '\n');
                } else if (el.tagName === 'BUTTON' || el.tagName === 'A' || el.getAttribute('role') === 'button') {
                    el.click();
                }
            } else if (normalized === ' ' && (el.tagName === 'BUTTON' || (el.tagName === 'INPUT' && /checkbox|radio/.test(el.type)))) {
                el.click();
            } else if (normalized === 'Tab') {
                var list = tabbables();
                var i = list.indexOf(el);
                var next = list[(i + (shift ? -1 : 1) + list.length) % list.length];
                if (next) next.focus();
            } else if (ctrl && normalized.toLowerCase() === 'a' && isField) {
                el.select();
            } else if ((normalized === 'Backspace' || normalized === 'Delete') && (isField || el.isContentEditable)) {
                if (!(document.execCommand && document.execCommand(normalized === 'Backspace' ? 'delete' : 'forwardDelete'))) {
                    if (isField) {
                        var s = el.selectionStart, e = el.selectionEnd;
                        if (s === e) normalized === 'Backspace' ? s-- : e++;
                        setNativeValue(el, el.value.slice(0, Math.max(0, s)) + el.value.slice(e));
                        el.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'deleteContentBackward' }));
                    }
                }
            } else if (/^(PageDown|PageUp|Home|End)$/.test(normalized) && !isField) {
                var dy = normalized === 'PageDown' ? innerHeight * 0.85 : normalized === 'PageUp' ? -innerHeight * 0.85 : normalized === 'Home' ? -1e9 : 1e9;
                scrollBy({ top: dy, behavior: 'smooth' });
            }
        }
        el.dispatchEvent(new KeyboardEvent('keyup', init));
        await sleep(60);
    }

    async function press(args) {
        var el = args.ref != null || args.selector ? target(args) : document.activeElement || document.body;
        if (args.ref != null || args.selector) el.focus({ preventScroll: true });
        working();
        var keys = String(args.keys || args.key || '').split(/\s+/).filter(Boolean);
        if (!keys.length) throw new Error('Diga a tecla: ex. Enter, Tab, Escape, Control+a.');
        var repeat = clamp(Number(args.repeat) || 1, 1, 50);
        for (var r = 0; r < repeat; r++) {
            for (var i = 0; i < keys.length; i++) await pressCombo(document.activeElement || el, keys[i]);
        }
        return 'teclas ' + keys.join(' ') + (repeat > 1 ? ' ×' + repeat : '') + ' em ' + describe(document.activeElement || el);
    }

    function scrollableParent(el) {
        for (var p = el; p && p !== document.body; p = p.parentElement) {
            var s = getComputedStyle(p);
            if (/(auto|scroll)/.test(s.overflowY + s.overflowX) && (p.scrollHeight > p.clientHeight || p.scrollWidth > p.clientWidth)) return p;
        }
        return null;
    }

    async function scroll(args) {
        working();
        if ((args.ref != null || args.selector) && !args.direction) {
            var el = target(args);
            var p = aim(el);
            mark(el);
            await moveCursor(p);
            return describe(el) + ' na tela';
        }
        var amount = Number(args.amount) || 0.8;
        var dir = args.direction || 'down';
        var dx = dir === 'left' ? -1 : dir === 'right' ? 1 : 0;
        var dy = dir === 'up' ? -1 : dir === 'down' ? 1 : 0;
        var box = args.ref != null || args.selector ? scrollableParent(target(args)) : null;
        var w = box ? box.clientWidth : innerWidth;
        var h = box ? box.clientHeight : innerHeight;
        (box || window).scrollBy({ left: dx * w * amount, top: dy * h * amount, behavior: 'smooth' });
        await sleep(350);
        return box ? 'rolou o container ' + dir : 'rolou a página ' + dir + ' — agora em ' + Math.round(scrollY) + '/' + Math.max(0, document.documentElement.scrollHeight - innerHeight);
    }

    async function drag(args) {
        var from = element(args.from);
        var to = element(args.to);
        var a = aim(from);
        await moveCursor(a);
        var data = typeof DataTransfer === 'function' ? new DataTransfer() : null;
        mouse(from, 'pointerdown', a, { buttons: 1 });
        mouse(from, 'mousedown', a, { buttons: 1 });
        if (data) from.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer: data, clientX: a.x, clientY: a.y }));
        var b = aim(to);
        await moveCursor(b);
        mouse(to, 'pointermove', b, { buttons: 1 });
        mouse(to, 'mousemove', b, { buttons: 1 });
        if (data) {
            to.dispatchEvent(new DragEvent('dragenter', { bubbles: true, cancelable: true, dataTransfer: data, clientX: b.x, clientY: b.y }));
            to.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: data, clientX: b.x, clientY: b.y }));
            to.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: data, clientX: b.x, clientY: b.y }));
            from.dispatchEvent(new DragEvent('dragend', { bubbles: true, cancelable: true, dataTransfer: data, clientX: b.x, clientY: b.y }));
        }
        mouse(to, 'pointerup', b);
        mouse(to, 'mouseup', b);
        ripple(b);
        return 'arrastou ' + describe(from) + ' até ' + describe(to);
    }

    async function wait(args) {
        working();
        var timeout = clamp(Number(args.timeout) || 10000, 100, 60000);
        if (!args.text && !args.selector && !args.text_gone) {
            await sleep(clamp(Number(args.ms) || 1000, 50, 30000));
            return 'esperou ' + (Number(args.ms) || 1000) + 'ms';
        }
        var started = Date.now();
        while (Date.now() - started < timeout) {
            var body = document.body ? document.body.innerText : '';
            if (args.text && body.indexOf(args.text) !== -1) return 'apareceu "' + args.text + '" (' + (Date.now() - started) + 'ms)';
            if (args.text_gone && body.indexOf(args.text_gone) === -1) return 'sumiu "' + args.text_gone + '" (' + (Date.now() - started) + 'ms)';
            if (args.selector && document.querySelector(args.selector)) return 'apareceu ' + args.selector + ' (' + (Date.now() - started) + 'ms)';
            await sleep(150);
        }
        throw new Error('Tempo esgotado (' + timeout + 'ms) esperando ' + (args.text ? '"' + args.text + '"' : args.text_gone ? 'sumir "' + args.text_gone + '"' : args.selector) + '.');
    }

    function consoleLog(args) {
        var level = args.level;
        var list = logs.filter(function (l) { return !level || level === 'all' || l.level === level || (level === 'errors' && (l.level === 'error' || l.level === 'warn')); });
        var out = list.slice(-(Number(args.limit) || 100)).map(function (l) {
            return '[' + l.level + '] ' + l.text;
        }).join('\n');
        if (args.clear) logs.length = 0;
        return out || '(nada no console' + (level ? ' com nível ' + level : '') + ')';
    }

    function network(args) {
        var list = requests.filter(function (r) {
            if (args.failed && r.status > 0 && r.status < 400) return false;
            if (args.url && r.url.indexOf(args.url) === -1) return false;
            return true;
        });
        var out = list.slice(-(Number(args.limit) || 100)).map(function (r) {
            return r.method + ' ' + r.url + ' → ' + (r.status || 'falhou' + (r.error ? ' (' + r.error + ')' : '')) + ' ' + r.ms + 'ms';
        }).join('\n');
        if (args.clear) requests.length = 0;
        return out || '(nenhuma requisição registrada desde que a página abriu)';
    }

    async function evaluate(args) {
        working();
        var fn = new Function('return (async () => {\n' + String(args.code || '') + '\n})()');
        var value = await fn();
        var text = value === undefined ? 'undefined' : stringify(value);
        return text.length > 30000 ? text.slice(0, 30000) + '… (cortado)' : text;
    }

    var ACTIONS = {
        snapshot: function (a) { return snapshot(a); },
        text: function (a) { return pageText(a); },
        click: click,
        hover: hover,
        type: type,
        fill: fill,
        select: function (a) { return selectOption(target(a), a.value); },
        press: press,
        scroll: scroll,
        drag: drag,
        wait: wait,
        console: consoleLog,
        network: network,
        eval: evaluate,
    };

    window.addEventListener('message', function (e) {
        var msg = e.data;
        if (e.source !== PARENT || e.origin !== COCKPIT_ORIGIN || !msg || msg.cockpitAgent !== 'command') return;
        var action = ACTIONS[msg.action];
        Promise.resolve()
            .then(function () {
                if (!action) throw new Error('Ação desconhecida: ' + msg.action);
                return action(msg.args || {});
            })
            .then(
                function (result) {
                    PARENT.postMessage({ cockpitAgent: 'result', id: msg.id, ok: true, result: String(result), url: location.href, title: document.title }, COCKPIT_ORIGIN);
                },
                function (err) {
                    PARENT.postMessage({ cockpitAgent: 'result', id: msg.id, ok: false, error: err && err.message ? err.message : String(err), url: location.href }, COCKPIT_ORIGIN);
                },
            );
    });

    PARENT.postMessage({ cockpitAgent: 'ready', url: location.href }, COCKPIT_ORIGIN);
})();
