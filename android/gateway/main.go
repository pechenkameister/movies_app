// The native client is the only downstream consumer. This is intentionally not
// a general-purpose reverse proxy or a second web UI.
package main

import (
	"bytes"
	"crypto/tls"
	"encoding/json"
	"io"
	"log"
	"mime"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"strings"
	"time"
)

const (
	addr        = "192.168.1.1:9443"
	path        = "/giga-family.php"
	upstream    = "http://192.168.1.1:81" + path
	certDir     = "/opt/etc/giga-android/"
	native      = "X-Giga-Native"
	version     = "3"
	maxResponse = 4 << 20
	maxForm     = 128 << 10
)

var (
	home          = netip.MustParsePrefix("192.168.1.0/24")
	cookieLengths = map[string]int{
		"giganative": 48, "giganative_login": 48,
		"giganative_device": 64, "giganative_pair": 64,
	}
)

func main() {
	pair, err := tls.LoadX509KeyPair(certDir+"server.crt", certDir+"server.key")
	if err != nil || restrictPrivileges() != nil {
		os.Exit(1)
	}
	s := newServer(upstream)
	s.TLSConfig.Certificates = []tls.Certificate{pair}
	l, err := net.Listen("tcp4", addr)
	if err != nil {
		os.Exit(1)
	}
	if err := s.ServeTLS(localListener{l}, "", ""); err != nil {
		os.Exit(1)
	}
}

func newServer(target string) *http.Server {
	// Don't log network errors (they may include request URLs or headers).
	return &http.Server{
		Handler:           gateway{client: backendClient(), target: target, slots: make(chan struct{}, 4)},
		TLSConfig:         &tls.Config{MinVersion: tls.VersionTLS12},
		ErrorLog:          log.New(io.Discard, "", 0),
		ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second,
		WriteTimeout: 48 * time.Second, IdleTimeout: 20 * time.Second,
		MaxHeaderBytes: 8 << 10,
	}
}

// Reject non-LAN sources before any TLS work. Never use client-supplied
// forwarding headers to decide who the caller is.
type localListener struct{ net.Listener }

func (l localListener) Accept() (net.Conn, error) {
	for {
		conn, err := l.Listener.Accept()
		if err != nil {
			return nil, err
		}
		if peer, ok := conn.RemoteAddr().(*net.TCPAddr); ok && home.Contains(peer.AddrPort().Addr().Unmap()) {
			return conn, nil
		}
		conn.Close()
	}
}

func backendClient() *http.Client {
	// lighttpd only listens on the router's own LAN address. Bind the source
	// to loopback so PHP can distinguish this connection from LAN clients.
	// There is deliberately no fallback to another source address.
	dialer := &net.Dialer{
		Timeout:   2 * time.Second,
		LocalAddr: &net.TCPAddr{IP: net.IPv4(127, 0, 0, 1)},
	}
	return &http.Client{
		Timeout:       35 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport: &http.Transport{
			Proxy: nil, DisableCompression: true,
			DialContext:     dialer.DialContext,
			MaxConnsPerHost: 4, MaxIdleConnsPerHost: 2, IdleConnTimeout: 15 * time.Second,
			MaxResponseHeaderBytes: 16 << 10,
		},
	}
}

type gateway struct {
	client *http.Client
	target string
	slots  chan struct{}
}

func validCookie(c *http.Cookie) bool {
	n, ok := cookieLengths[c.Name]
	if !ok || len(c.Value) != n {
		return false
	}
	for _, ch := range c.Value {
		if !(ch >= '0' && ch <= '9' || ch >= 'a' && ch <= 'f') {
			return false
		}
	}
	return true
}

func mediaType(value, expected string) bool {
	typ, _, err := mime.ParseMediaType(value)
	return err == nil && typ == expected
}

func readQuery(raw string) (string, bool) {
	if len(raw) > 4096 {
		return "", false
	}
	params, err := url.ParseQuery(raw)
	if err != nil {
		return "", false
	}
	for k, v := range params {
		if len(v) != 1 {
			return "", false
		}
		switch k {
		case "action", "q", "media_type", "media_id", "sort", "dir":
		default:
			return "", false
		}
	}
	return params.Encode(), true
}

func (g gateway) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	h := w.Header()
	h.Set("Cache-Control", "no-store")
	h.Set("X-Content-Type-Options", "nosniff")
	if r.TLS == nil || r.Host != addr || r.URL.IsAbs() || r.URL.EscapedPath() != path ||
		len(r.Header.Values(native)) != 1 || r.Header.Get(native) != version ||
		r.Header.Get("Content-Encoding") != "" {
		w.WriteHeader(http.StatusForbidden)
		return
	}

	// Bound simultaneous response buffers on the router, including slow readers.
	select {
	case g.slots <- struct{}{}:
		defer func() { <-g.slots }()
	default:
		w.WriteHeader(http.StatusServiceUnavailable)
		return
	}

	target := g.target
	var data []byte
	switch r.Method {
	case http.MethodGet:
		query, ok := readQuery(r.URL.RawQuery)
		if !ok || r.ContentLength != 0 {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		if query != "" {
			target += "?" + query
		}
	case http.MethodPost:
		if r.URL.RawQuery != "" || !mediaType(r.Header.Get("Content-Type"), "application/x-www-form-urlencoded") {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		var err error
		data, err = io.ReadAll(http.MaxBytesReader(w, r.Body, maxForm))
		if err != nil {
			w.WriteHeader(http.StatusRequestEntityTooLarge)
			return
		}
	default:
		h.Set("Allow", "GET, POST")
		w.WriteHeader(http.StatusMethodNotAllowed)
		return
	}

	// Construct a fresh request, including only the headers the PHP API needs.
	req, err := http.NewRequestWithContext(r.Context(), r.Method, target, bytes.NewReader(data))
	if err != nil {
		w.WriteHeader(http.StatusBadGateway)
		return
	}
	req.Host = "192.168.1.1:81"
	req.Header.Set(native, version)
	req.Header.Set("Accept", "application/json")
	if r.Method == http.MethodPost {
		req.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	}
	for _, c := range r.Cookies() {
		if validCookie(c) {
			req.AddCookie(c)
		}
	}
	resp, err := g.client.Do(req)
	if err != nil {
		w.WriteHeader(http.StatusBadGateway)
		return
	}
	defer resp.Body.Close()
	if (resp.StatusCode != 200 && resp.StatusCode != 400 && resp.StatusCode != 401) ||
		len(resp.Header.Values(native)) != 1 || resp.Header.Get(native) != version ||
		!mediaType(resp.Header.Get("Content-Type"), "application/json") {
		w.WriteHeader(http.StatusBadGateway)
		return
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, maxResponse+1))
	if err != nil || len(body) > maxResponse || !json.Valid(body) || !bytes.HasPrefix(bytes.TrimSpace(body), []byte("{")) {
		w.WriteHeader(http.StatusBadGateway)
		return
	}
	h.Set("Content-Type", "application/json; charset=utf-8")
	h.Set(native, version)
	for _, c := range resp.Cookies() {
		if _, ok := cookieLengths[c.Name]; !ok || c.Domain != "" || c.Path != path || !c.Secure || !c.HttpOnly ||
			c.SameSite != http.SameSiteStrictMode {
			continue
		}
		if validCookie(c) || c.MaxAge < 0 && (c.Value == "" || strings.EqualFold(c.Value, "deleted")) {
			http.SetCookie(w, c)
		}
	}
	w.WriteHeader(resp.StatusCode)
	_, _ = w.Write(body)
}
