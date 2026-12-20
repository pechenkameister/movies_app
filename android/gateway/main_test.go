package main

import (
	"crypto/tls"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"testing"
	"time"
)

// Use temporary, loopback-only listeners and httptest's own certificate.
// The real router, its secrets and the local trust store are never needed.
func fixture(t *testing.T, backend http.HandlerFunc) *httptest.Server {
	t.Helper()
	app := httptest.NewServer(backend)
	t.Cleanup(app.Close)
	s := httptest.NewUnstartedServer(nil)
	s.Config = newServer(app.URL + path)
	s.TLS = s.Config.TLSConfig
	s.StartTLS()
	t.Cleanup(s.Close)
	return s
}

func request(t *testing.T, s *httptest.Server, method, uri, data string) *http.Request {
	t.Helper()
	r, err := http.NewRequest(method, s.URL+uri, strings.NewReader(data))
	if err != nil {
		t.Fatal(err)
	}
	r.Host = addr
	r.Header.Set(native, version)
	if method == "POST" {
		r.Header.Set("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8")
	}
	return r
}

func check(t *testing.T, s *httptest.Server, req *http.Request, status int, body string) *http.Response {
	t.Helper()
	res, err := s.Client().Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer res.Body.Close()
	b, err := io.ReadAll(res.Body)
	if err != nil || string(b) != body || res.StatusCode != status ||
		res.Header.Get("Cache-Control") != "no-store" || res.TLS == nil || res.TLS.Version < tls.VersionTLS12 {
		t.Fatalf("unexpected gateway response: status %d, bytes %d", res.StatusCode, len(b))
	}
	return res
}

func TestNativeRoundTrip(t *testing.T) {
	if upstream != "http://192.168.1.1:81/giga-family.php" || backendClient().Transport.(*http.Transport).Proxy != nil {
		t.Fatal("gateway must target local lighttpd directly")
	}
	const payload = "action=download-files&csrf=test&files%5B%5D=2&files%5B%5D=3"
	const result = `{"status":"ready"}`
	const attrs = "; Path=/giga-family.php; Secure; HttpOnly; SameSite=Strict"
	device := strings.Repeat("a", 64)
	s := fixture(t, func(w http.ResponseWriter, r *http.Request) {
		if host, _, err := net.SplitHostPort(r.RemoteAddr); err != nil || host != "127.0.0.1" {
			t.Error("API connection must originate on loopback")
		}
		if r.Host != "192.168.1.1:81" || r.URL.Path != path || r.Header.Get(native) != "3" ||
			r.Header.Get("Accept") != "application/json" || r.Header.Get("Cookie") != "giganative_device="+device {
			t.Error("unexpected API destination or credentials")
		}
		for _, k := range []string{"Authorization", "X-Forwarded-For", "Forwarded", "Origin", "Referer", "X-Real-IP"} {
			if r.Header.Get(k) != "" {
				t.Errorf("forwarded %s", k)
			}
		}
		b, err := io.ReadAll(r.Body)
		if r.Method == "POST" {
			if err != nil || string(b) != payload || r.URL.RawQuery != "" || r.Header.Get("Content-Type") != "application/x-www-form-urlencoded" {
				t.Error("form changed")
			}
		} else if r.URL.Query().Get("q") != "Лес" || r.URL.Query().Get("action") != "search" || len(b) != 0 {
			t.Error("search changed")
		}
		w.Header().Set("Location", "/unrelated")
		w.Header().Set("X-Internal-Token", "do-not-forward")
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		w.Header().Set(native, "3")
		for name, n := range cookieLengths {
			w.Header().Add("Set-Cookie", name+"="+strings.Repeat("b", n)+attrs)
		}
		w.Header().Add("Set-Cookie", "giganative_device=deleted; Max-Age=0"+attrs)
		for _, value := range []string{
			"gigafamily_device=" + device + attrs,
			"giganative_pair=bad" + attrs,
			"giganative_device=" + device + attrs + "; Domain=192.168.1.1",
			"giganative_device=" + device + strings.Replace(attrs, "Secure; ", "", 1),
			"giganative_device=" + device + strings.Replace(attrs, path, "/", 1),
		} {
			w.Header().Add("Set-Cookie", value)
		}
		io.WriteString(w, result)
	})
	for _, r := range []*http.Request{
		request(t, s, "GET", path+"?action=search&q=%D0%9B%D0%B5%D1%81", ""),
		request(t, s, "POST", path, payload),
	} {
		for _, k := range []string{"Authorization", "Forwarded", "Origin", "Referer", "X-Real-IP", "X-Forwarded-For"} {
			r.Header.Set(k, "external")
		}
		r.Header.Set("Cookie", "giganative_device="+device+"; giganative=bad; gigafamily_device="+device)
		resp := check(t, s, r, 200, result)
		if resp.Header.Get(native) != "3" || resp.Header.Get("Location") != "" || resp.Header.Get("X-Internal-Token") != "" {
			t.Error("unexpected response headers")
		}
		if len(resp.Cookies()) != 5 {
			t.Fatal("wrong number of native cookies")
		}
		for _, c := range resp.Cookies() {
			if !c.HttpOnly || !c.Secure || c.Path != path || c.Domain != "" || c.SameSite != http.SameSiteStrictMode ||
				!(validCookie(c) || (c.MaxAge < 0 && c.Value == "deleted")) {
				t.Error("invalid cookie returned")
			}
		}
	}
}

func TestInvalidRequestsNeverReachBackend(t *testing.T) {
	s := fixture(t, func(http.ResponseWriter, *http.Request) { t.Error("unexpected backend call") })
	for _, tc := range []struct {
		method, uri, body string
		code              int
	}{
		{"GET", "/giga-transmission.php", "", 403},
		{"GET", "/%67iga-family.php", "", 403},
		{"GET", path + "?csrf=forbidden", "", 400},
		{"GET", path + "?q=a&q=b", "", 400},
		{"POST", path + "?action=x", "", 400},
		{"POST", path, strings.Repeat("x", maxForm+1), 413},
		{"DELETE", path, "", 405},
	} {
		check(t, s, request(t, s, tc.method, tc.uri, tc.body), tc.code, "")
	}
	r := request(t, s, "POST", path, "")
	r.Header.Set("Content-Type", "application/json")
	check(t, s, r, 400, "")
	for _, change := range []func(*http.Request){
		func(r *http.Request) { r.Host = "other.invalid" },
		func(r *http.Request) { r.Header.Del(native) },
		func(r *http.Request) { r.Header.Set(native, "2") },
		func(r *http.Request) { r.Header.Add(native, "3") },
		func(r *http.Request) { r.Header.Set("Content-Encoding", "gzip") },
	} {
		r := request(t, s, "GET", path, "")
		change(r)
		check(t, s, r, 403, "")
	}
}

func TestBackendBoundary(t *testing.T) {
	for _, tc := range []struct {
		name, typ, proto, body string
		status, want           int
	}{
		{"redirect", "application/json", "3", "{}", 302, 502},
		{"html", "text/html", "3", "{}", 200, 502},
		{"wrong-version", "application/json", "2", "{}", 200, 502},
		{"broken", "application/json", "3", "bad", 200, 502},
		{"array", "application/json", "3", "[]", 200, 502},
		{"oversize", "application/json", "3", "{}" + strings.Repeat(" ", maxResponse), 200, 502},
		{"pair", "application/json", "3", `{"status":"pair-required"}`, 401, 401},
		{"error", "application/json", "3", `{"status":"error"}`, 400, 400},
	} {
		t.Run(tc.name, func(t *testing.T) {
			s := fixture(t, func(w http.ResponseWriter, r *http.Request) {
				if r.URL.Path != path {
					t.Error("followed redirect")
				}
				w.Header().Set("Content-Type", tc.typ)
				w.Header().Set(native, tc.proto)
				w.Header().Set("Location", "/redirected")
				w.WriteHeader(tc.status)
				io.WriteString(w, tc.body)
			})
			body := tc.body
			if tc.want == 502 {
				body = ""
			}
			check(t, s, request(t, s, "GET", path+"?action=session", ""), tc.want, body)
		})
	}
}

func TestTLSAndSubnet(t *testing.T) {
	s := fixture(t, func(http.ResponseWriter, *http.Request) { t.Error("unexpected backend call") })
	for _, tc := range []struct {
		min, max    uint16
		trusted, ok bool
	}{
		{tls.VersionTLS10, tls.VersionTLS11, true, false},
		{tls.VersionTLS12, tls.VersionTLS12, true, true},
		{tls.VersionTLS13, tls.VersionTLS13, true, true},
		{tls.VersionTLS12, tls.VersionTLS13, false, false},
	} {
		cfg := &tls.Config{MinVersion: tc.min, MaxVersion: tc.max}
		if tc.trusted {
			cfg.RootCAs = s.Client().Transport.(*http.Transport).TLSClientConfig.RootCAs
		}
		conn, err := tls.Dial("tcp", s.Listener.Addr().String(), cfg)
		if conn != nil {
			conn.Close()
		}
		if (err == nil) != tc.ok {
			t.Error("unexpected TLS handshake result")
		}
	}
	for ip, want := range map[string]bool{"192.168.1.1": true, "192.168.1.254": true, "192.168.2.1": false, "127.0.0.1": false, "::1": false, "203.0.113.1": false} {
		if home.Contains(netip.MustParseAddr(ip)) != want {
			t.Errorf("wrong scope for %s", ip)
		}
	}
	ln, err := net.ListenTCP("tcp4", &net.TCPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	ln.SetDeadline(time.Now().Add(2 * time.Second))
	c, err := net.Dial("tcp4", ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer c.Close()
	done := make(chan bool, 1)
	go func() {
		accepted, _ := (localListener{ln}).Accept()
		if accepted != nil {
			accepted.Close()
		}
		done <- accepted != nil
	}()
	c.SetReadDeadline(time.Now().Add(time.Second))
	if _, err := c.Read(make([]byte, 1)); err != io.EOF {
		t.Error("off-subnet connection not closed before handshake")
	}
	ln.Close()
	if <-done {
		t.Error("accepted off-subnet connection")
	}
}
