// Package samesitenone: o preview do Cockpit abre cada projeto num iframe
// dentro de cockpit.localhost — pro navegador, {slug}.localhost é OUTRO
// site, e cookie sem `SameSite=None; Secure` não vai junto: login cai.
// Nos Laravel isso era SESSION_SAME_SITE=none no .env; aqui vale pra
// qualquer stack, sem mexer no projeto. Chrome/Firefox aceitam Secure em
// http://*.localhost (contexto seguro).
//
// Também: HTML carregado DENTRO do iframe (Sec-Fetch-Dest: iframe) ganha
// um <script> pequeno (FrameScript) que mantém links/window.open do
// próprio app no preview em vez de abrir aba fora do Cockpit e avisa o
// Cockpit da URL atual (barra de endereço, voltar/avançar). Aberto numa
// aba normal do navegador, nada muda.
package samesitenone

import (
	"bufio"
	"bytes"
	"context"
	"fmt"
	"net"
	"net/http"
	"strings"
)

// Config: hosts que ficam como estão (o próprio Cockpit é a página de
// cima, não está em iframe — mantém o SameSite dele).
type Config struct {
	ExcludeHosts []string `json:"excludeHosts,omitempty"`
}

// CreateConfig devolve a config padrão.
func CreateConfig() *Config { return &Config{} }

// Middleware reescreve os Set-Cookie da resposta.
type Middleware struct {
	next    http.Handler
	exclude map[string]bool
}

// New cria o middleware.
func New(_ context.Context, next http.Handler, config *Config, _ string) (http.Handler, error) {
	exclude := map[string]bool{}
	for _, h := range config.ExcludeHosts {
		exclude[strings.ToLower(h)] = true
	}

	return &Middleware{next: next, exclude: exclude}, nil
}

func (m *Middleware) ServeHTTP(rw http.ResponseWriter, req *http.Request) {
	host := strings.ToLower(req.Host)
	if i := strings.LastIndex(host, ":"); i != -1 && !strings.Contains(host[i:], "]") {
		host = host[:i]
	}

	if m.exclude[host] {
		m.next.ServeHTTP(rw, req)

		return
	}

	if req.Method == http.MethodGet && framed(req) {
		// Sem compressão pra conseguir mexer no HTML; resto passa direto.
		// Sem cache condicional: um 304 reusaria HTML guardado sem o script.
		req.Header.Del("Accept-Encoding")
		req.Header.Del("If-None-Match")
		req.Header.Del("If-Modified-Since")
		w := &writer{rw: rw, inject: true}
		m.next.ServeHTTP(w, req)
		w.finish()

		return
	}

	m.next.ServeHTTP(&writer{rw: rw}, req)
}

// framed: navegação que pode estar no iframe. Com service worker (PWA) no
// app, a página chega pelo fetch() do SW: Dest vira "empty" (Mode segue
// "navigate") — sem isso o script não ia e voltar/avançar/URL paravam.
// Pode ser aba normal também; o FrameScript sai sozinho fora de iframe.
func framed(req *http.Request) bool {
	dest := req.Header.Get("Sec-Fetch-Dest")

	return dest == "iframe" || (dest == "empty" && req.Header.Get("Sec-Fetch-Mode") == "navigate")
}

// AgentScript: public/preview-agent.js do Cockpit.
const AgentScript = "http://cockpit.localhost/preview-agent.js"

// FrameScript roda só quando a página está num iframe (o preview).
// Link com target (_blank/_top/…) ou window.open pra *.localhost abre no
// próprio frame; externos seguem normais. Posta {cockpit:'nav'} pro pai
// a cada navegação, obedece {cockpit:'back'|'forward'} e carrega o
// agente do preview (AgentScript).
const FrameScript = `<script>(function(){if(window.top===window||window.__cockpitFrame)return;window.__cockpitFrame=1;var P=window.parent,AGENT='` + AgentScript + `';` +
	`function post(){try{P.postMessage({cockpit:'nav',url:location.href,title:document.title},'*')}catch(e){}}` +
	`function local(u){try{var x=new URL(u,location.href);return(x.protocol==='http:'||x.protocol==='https:')&&(x.host===location.host||x.hostname==='localhost'||/\.localhost$/.test(x.hostname))?x.href:null}catch(e){return null}}` +
	`window.addEventListener('click',function(e){if(e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey)return;var a=e.target&&e.target.closest&&e.target.closest('a[target]');if(!a)return;var t=(a.getAttribute('target')||'').toLowerCase();if(!t||t==='_self')return;var u=local(a.href);if(!u)return;e.preventDefault();e.stopImmediatePropagation();location.href=u},true);` +
	`var o=window.open;window.open=function(u,t){var x=u&&local(u);if(x&&t!=='_self'){location.href=x;return null}return o.apply(window,arguments)};` +
	`['pushState','replaceState'].forEach(function(k){var f=history[k];history[k]=function(){var r=f.apply(this,arguments);post();return r}});` +
	`window.addEventListener('popstate',post);window.addEventListener('hashchange',post);window.addEventListener('load',post);post();` +
	`window.addEventListener('message',function(e){if(e.source!==P||!e.data)return;if(e.data.cockpit==='back')history.back();if(e.data.cockpit==='forward')history.forward()});` +
	// Agente do preview (cursor, leitura e ações do Claude): servido pelo
	// Cockpit, então muda sem reiniciar o Traefik. Cache de 1 min.
	`var s=document.createElement('script');s.src=AGENT+'?v='+Math.floor(Date.now()/6e4);(document.head||document.documentElement).appendChild(s)})();</script>`

// Inject põe o FrameScript logo depois de <head> (antes dos scripts do
// app, pra window.open já estar trocado); sem <head>, no começo.
func Inject(html []byte) []byte {
	lower := bytes.ToLower(html)
	at := 0
	if i := bytes.Index(lower, []byte("<head")); i != -1 {
		if j := bytes.IndexByte(html[i:], '>'); j != -1 {
			at = i + j + 1
		}
	}

	out := make([]byte, 0, len(html)+len(FrameScript))
	out = append(out, html[:at]...)
	out = append(out, FrameScript...)

	return append(out, html[at:]...)
}

// Fix: tira SameSite existente, garante Secure e põe SameSite=None.
func Fix(cookie string) string {
	parts := strings.Split(cookie, ";")
	out := []string{strings.TrimSpace(parts[0])}
	secure := false

	for _, p := range parts[1:] {
		t := strings.TrimSpace(p)
		l := strings.ToLower(t)

		if t == "" || strings.HasPrefix(l, "samesite") {
			continue
		}
		if l == "secure" {
			secure = true
		}
		out = append(out, t)
	}

	if !secure {
		out = append(out, "Secure")
	}

	return strings.Join(append(out, "SameSite=None"), "; ")
}

type writer struct {
	rw     http.ResponseWriter
	done   bool
	inject bool // pode injetar (request de iframe)
	buffer bool // decidiu injetar: segura o corpo até finish()
	code   int
	body   bytes.Buffer
}

func looksHTML(body []byte) bool {
	head := body
	if len(head) > 512 {
		head = head[:512]
	}
	return bytes.Contains(bytes.ToLower(head), []byte("<html"))
}

// decide no WriteHeader: só HTML 200 sem compressão é segurado.
func (w *writer) decide(code int) {
	h := w.rw.Header()
	ct := strings.ToLower(h.Get("Content-Type"))
	w.buffer = w.inject && code == http.StatusOK && h.Get("Content-Encoding") == "" &&
		(strings.HasPrefix(ct, "text/html") || ct == "")
	w.inject = false
	w.code = code
}

func (w *writer) finish() {
	if !w.buffer {
		return
	}
	w.buffer = false

	body := w.body.Bytes()
	ct := strings.ToLower(w.rw.Header().Get("Content-Type"))
	if strings.HasPrefix(ct, "text/html") || (ct == "" && looksHTML(body)) {
		body = Inject(body)
	}

	w.rw.Header().Set("Content-Length", fmt.Sprint(len(body)))
	w.rw.WriteHeader(w.code)
	_, _ = w.rw.Write(body)
}

func (w *writer) rewrite() {
	if w.done {
		return
	}
	w.done = true

	h := w.rw.Header()
	cookies := h.Values("Set-Cookie")
	if len(cookies) == 0 {
		return
	}

	h.Del("Set-Cookie")
	for _, c := range cookies {
		h.Add("Set-Cookie", Fix(c))
	}
}

func (w *writer) Header() http.Header { return w.rw.Header() }

func (w *writer) WriteHeader(code int) {
	w.rewrite()
	if w.inject {
		w.decide(code)
	}
	if w.buffer {
		return
	}
	w.rw.WriteHeader(code)
}

func (w *writer) Write(b []byte) (int, error) {
	if !w.done {
		w.WriteHeader(http.StatusOK)
	}
	if w.buffer {
		return w.body.Write(b)
	}
	return w.rw.Write(b)
}

// Flush: SSE/streaming continuam funcionando (HTML segurado só sai no fim).
func (w *writer) Flush() {
	w.rewrite()
	if w.buffer {
		return
	}
	if f, ok := w.rw.(http.Flusher); ok {
		f.Flush()
	}
}

// Hijack: websocket (socket.io, Reverb, Vite HMR) precisa do conn cru.
func (w *writer) Hijack() (net.Conn, *bufio.ReadWriter, error) {
	h, ok := w.rw.(http.Hijacker)
	if !ok {
		return nil, nil, fmt.Errorf("%T não suporta Hijack", w.rw)
	}
	return h.Hijack()
}

// Unwrap: http.ResponseController acha os métodos do writer original.
func (w *writer) Unwrap() http.ResponseWriter { return w.rw }
