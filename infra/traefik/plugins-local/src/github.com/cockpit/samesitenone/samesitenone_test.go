package samesitenone

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func serve(t *testing.T, dest string, h http.HandlerFunc) *httptest.ResponseRecorder {
	t.Helper()
	m, err := New(context.Background(), h, &Config{ExcludeHosts: []string{"cockpit.localhost"}}, "x")
	if err != nil {
		t.Fatal(err)
	}
	req := httptest.NewRequest(http.MethodGet, "http://app.localhost/", nil)
	req.Header.Set("Accept-Encoding", "gzip")
	if dest != "" {
		req.Header.Set("Sec-Fetch-Dest", dest)
	}
	rec := httptest.NewRecorder()
	m.ServeHTTP(rec, req)
	return rec
}

func TestInjectsIntoIframeHTML(t *testing.T) {
	rec := serve(t, "iframe", func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Accept-Encoding") != "" {
			t.Error("Accept-Encoding not removed")
		}
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Set-Cookie", "a=1; SameSite=Lax")
		w.Write([]byte("<html><head><title>x</title></head>"))
		w.Write([]byte("<body>hi</body></html>"))
	})
	body := rec.Body.String()
	if !strings.HasPrefix(body, "<html><head><script>") || !strings.HasSuffix(body, "<body>hi</body></html>") {
		t.Fatalf("body: %s", body[:80])
	}
	if rec.Header().Get("Content-Length") == "" || rec.Header().Get("Set-Cookie") != "a=1; Secure; SameSite=None" {
		t.Fatalf("headers: %v", rec.Header())
	}
}

func TestNoInjectOutsideIframe(t *testing.T) {
	rec := serve(t, "document", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/html")
		w.Write([]byte("<html><head></head></html>"))
	})
	if strings.Contains(rec.Body.String(), "script") {
		t.Fatal("injected outside iframe")
	}
}

func TestNoInjectNonHTML(t *testing.T) {
	rec := serve(t, "iframe", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(200)
		w.Write([]byte(`{"a":1}`))
	})
	if rec.Body.String() != `{"a":1}` {
		t.Fatal(rec.Body.String())
	}
}

func TestRedirectPassthrough(t *testing.T) {
	rec := serve(t, "iframe", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/html")
		w.Header().Set("Location", "/login")
		w.WriteHeader(302)
	})
	if rec.Code != 302 || strings.Contains(rec.Body.String(), "script") {
		t.Fatal(rec.Code, rec.Body.String())
	}
}
