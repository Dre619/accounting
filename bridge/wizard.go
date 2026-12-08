package main

import (
	"context"
	"crypto/rand"
	"crypto/subtle"
	_ "embed"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"
)

//go:embed wizard.html
var wizardHTML []byte

// serviceControl is how the wizard manages the background service; swapped out in tests.
type serviceControl struct {
	installed func() bool
	state     func() (string, error)
	install   func(dataDir string) error
	restart   func() error
	uninstall func() error
}

func platformServices() serviceControl {
	return serviceControl{
		installed: serviceInstalled,
		state:     serviceState,
		install:   installService,
		restart:   restartService,
		uninstall: uninstallService,
	}
}

// Wizard is the setup and settings page: a small web page served on this PC only,
// opened in the browser, so a non-technical person can install and switch modes by clicking.
type Wizard struct {
	dataDir  string
	key      string // secret in the page address; every API call must carry it
	setup    SetupData
	hasSetup bool
	svc      serviceControl
	secure   func(dir string) error // restricts the data folder; a no-op in tests
	hostname string
	ownPort  int

	mu      sync.Mutex
	closing chan struct{}
	once    sync.Once
}

func NewWizard(dataDir string, setup SetupData, hasSetup bool, svc serviceControl) *Wizard {
	buf := make([]byte, 16)
	_, _ = rand.Read(buf)
	hostname, _ := os.Hostname()
	return &Wizard{
		dataDir: dataDir, key: hex.EncodeToString(buf), setup: setup, hasSetup: hasSetup,
		svc: svc, secure: secureDir, hostname: hostname, closing: make(chan struct{}),
	}
}

// runSetupWizard serves the wizard on 127.0.0.1, opens it in the browser and waits
// until the person clicks Close (or two idle hours pass).
func runSetupWizard(dataDir string) error {
	relaunched, err := ensureElevated()
	if relaunched {
		return nil // the elevated copy carries on
	}
	if err != nil {
		return err
	}

	self, _ := os.Executable()
	setup, hasSetup := ReadSetupData(self)
	w := NewWizard(dataDir, setup, hasSetup, platformServices())

	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return err
	}
	w.ownPort = ln.Addr().(*net.TCPAddr).Port
	pageURL := fmt.Sprintf("http://127.0.0.1:%d/?key=%s", w.ownPort, w.key)

	srv := &http.Server{Handler: w.Handler(), ReadHeaderTimeout: 10 * time.Second}
	go func() { _ = srv.Serve(ln) }()

	fmt.Println("CloudOne VSDC Bridge setup")
	fmt.Println()
	fmt.Println("The setup page is opening in your web browser.")
	fmt.Println("If it does not open, copy this address into your browser:")
	fmt.Println()
	fmt.Println("  ", pageURL)
	fmt.Println()
	fmt.Println("Keep this window open until you have finished, then click Close on the page.")
	_ = openBrowser(pageURL)

	select {
	case <-w.closing:
	case <-time.After(2 * time.Hour):
	}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	return srv.Shutdown(ctx)
}

func (w *Wizard) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /{$}", func(rw http.ResponseWriter, r *http.Request) {
		rw.Header().Set("Content-Type", "text/html; charset=utf-8")
		rw.Header().Set("Cache-Control", "no-store")
		rw.Header().Set("Content-Security-Policy", "default-src 'self'; script-src 'unsafe-inline'; style-src 'unsafe-inline'")
		_, _ = rw.Write(wizardHTML)
	})
	mux.HandleFunc("GET /api/state", w.api(w.handleState))
	mux.HandleFunc("POST /api/pair", w.api(w.handlePair))
	mux.HandleFunc("POST /api/detect", w.api(w.handleDetect))
	mux.HandleFunc("POST /api/test-vsdc", w.api(w.handleTestVSDC))
	mux.HandleFunc("POST /api/check", w.api(w.handleCheck))
	mux.HandleFunc("POST /api/save", w.api(w.handleSave))
	mux.HandleFunc("POST /api/uninstall", w.api(w.handleUninstall))
	mux.HandleFunc("POST /api/close", w.api(func(r *http.Request) (any, error) {
		w.once.Do(func() { close(w.closing) })
		return map[string]bool{"ok": true}, nil
	}))
	return mux
}

// api wraps a handler with the key check and JSON in/out. The key stops other web pages
// open in the browser from driving the wizard through 127.0.0.1.
func (w *Wizard) api(h func(*http.Request) (any, error)) http.HandlerFunc {
	return func(rw http.ResponseWriter, r *http.Request) {
		rw.Header().Set("Content-Type", "application/json")
		rw.Header().Set("Cache-Control", "no-store")
		if subtle.ConstantTimeCompare([]byte(r.Header.Get("X-Setup-Key")), []byte(w.key)) != 1 {
			rw.WriteHeader(http.StatusForbidden)
			_ = json.NewEncoder(rw).Encode(map[string]string{"error": "This page has expired. Close it and open the setup again."})
			return
		}
		w.mu.Lock()
		out, err := h(r)
		w.mu.Unlock()
		if err != nil {
			rw.WriteHeader(http.StatusBadRequest)
			_ = json.NewEncoder(rw).Encode(map[string]string{"error": err.Error()})
			return
		}
		_ = json.NewEncoder(rw).Encode(out)
	}
}

func (w *Wizard) configPath() string { return configPath(w.dataDir) }

type wizardState struct {
	Version        string     `json:"version"`
	Installed      bool       `json:"installed"`
	ServiceState   string     `json:"service_state"`
	Connected      bool       `json:"connected"`
	Company        string     `json:"company"`
	ServerURL      string     `json:"server_url"`
	Mode           string     `json:"mode"`
	SandboxVSDCURL string     `json:"sandbox_vsdc_url"`
	LiveVSDCURL    string     `json:"live_vsdc_url"`
	Installer      *SetupData `json:"installer"`
	PendingResults int        `json:"pending_results"`
	LogDir         string     `json:"log_dir"`
}

func (w *Wizard) handleState(*http.Request) (any, error) {
	cfg, _ := ReadConfig(w.configPath())
	st := wizardState{
		Version: version, Installed: w.svc.installed(),
		Connected: cfg.Token != "", Company: cfg.Company, ServerURL: cfg.ServerURL,
		Mode: cfg.Mode, SandboxVSDCURL: cfg.SandboxVSDCURL, LiveVSDCURL: cfg.LiveVSDCURL,
		LogDir: filepath.Join(w.dataDir, "logs"),
	}
	if st.Installed {
		st.ServiceState, _ = w.svc.state()
	}
	if w.hasSetup {
		s := w.setup
		st.Installer = &s
	}
	st.PendingResults, _ = countPending(w.dataDir)
	return st, nil
}

func (w *Wizard) handlePair(r *http.Request) (any, error) {
	var in struct {
		ServerURL string `json:"server_url"`
		Code      string `json:"code"`
	}
	if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
		return nil, err
	}
	in.ServerURL = strings.TrimRight(strings.TrimSpace(in.ServerURL), "/")
	if err := validateServerURL(in.ServerURL); err != nil {
		return nil, err
	}
	if strings.TrimSpace(in.Code) == "" {
		return nil, errors.New("enter the setup code from CloudOne")
	}

	ctx, cancel := context.WithTimeout(r.Context(), 30*time.Second)
	defer cancel()
	res, err := NewPlatform(Config{ServerURL: in.ServerURL}.withDefaults(), version).Pair(ctx, in.Code, w.hostname)
	if err != nil {
		return nil, err
	}

	cfg, _ := ReadConfig(w.configPath())
	cfg.ServerURL, cfg.Token, cfg.Company = in.ServerURL, res.Token, res.Company
	if err := w.saveConfig(cfg); err != nil {
		return nil, err
	}
	// The new token replaced the old one, so a running service must pick it up.
	if w.svc.installed() {
		_ = w.svc.restart()
	}
	return w.handleState(r)
}

// commonVSDCPorts are ports a VSDC is often installed on.
var commonVSDCPorts = []int{8080, 8081, 8088, 8089, 8090, 8000, 8180, 8888, 9000, 9080}

func (w *Wizard) handleDetect(r *http.Request) (any, error) {
	ctx, cancel := context.WithTimeout(r.Context(), 5*time.Second)
	defer cancel()

	var mu sync.Mutex
	var found []string
	var wg sync.WaitGroup
	for _, port := range commonVSDCPorts {
		if port == w.ownPort {
			continue
		}
		wg.Add(1)
		go func(port int) {
			defer wg.Done()
			addr := fmt.Sprintf("http://localhost:%d", port)
			if NewVSDC(addr, 2*time.Second).Reachable(ctx) {
				mu.Lock()
				found = append(found, addr)
				mu.Unlock()
			}
		}(port)
	}
	wg.Wait()
	sort.Strings(found)
	return map[string]any{"found": found}, nil
}

func (w *Wizard) handleTestVSDC(r *http.Request) (any, error) {
	var in struct {
		URL string `json:"url"`
	}
	if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
		return nil, err
	}
	in.URL = strings.TrimRight(strings.TrimSpace(in.URL), "/")
	if err := validateVSDCURL(in.URL); err != nil {
		return nil, err
	}
	ctx, cancel := context.WithTimeout(r.Context(), 8*time.Second)
	defer cancel()
	ok, detail := NewVSDC(in.URL, 5*time.Second).Probe(ctx)
	return map[string]any{"ok": ok, "detail": detail}, nil
}

// handleCheck tests the saved settings end to end: token with CloudOne, VSDC, service.
func (w *Wizard) handleCheck(r *http.Request) (any, error) {
	cfg, _ := ReadConfig(w.configPath())
	out := map[string]any{}

	ctx, cancel := context.WithTimeout(r.Context(), 20*time.Second)
	defer cancel()

	if cfg.Token == "" {
		out["server_ok"], out["server_detail"] = false, "Not connected to CloudOne yet."
	} else if hello, err := NewPlatform(cfg, version).Hello(ctx); err != nil {
		out["server_ok"], out["server_detail"] = false, err.Error()
	} else {
		out["server_ok"], out["server_detail"] = true, fmt.Sprintf("Connected to %s (TPIN %s).", hello.Company, hello.TPIN)
	}

	if u := cfg.ProbeVSDCURL(); u == "" {
		out["vsdc_ok"], out["vsdc_detail"] = nil, "No VSDC address set (fine in log-only mode)."
	} else {
		ok, detail := NewVSDC(u, 5*time.Second).Probe(ctx)
		out["vsdc_ok"], out["vsdc_detail"] = ok, detail
	}

	if w.svc.installed() {
		state, _ := w.svc.state()
		out["service_ok"], out["service_detail"] = state == "running", "The bridge service is "+state+"."
	} else {
		out["service_ok"], out["service_detail"] = false, "The bridge is not installed yet."
	}
	return out, nil
}

func (w *Wizard) handleSave(r *http.Request) (any, error) {
	var in struct {
		Mode           string `json:"mode"`
		SandboxVSDCURL string `json:"sandbox_vsdc_url"`
		LiveVSDCURL    string `json:"live_vsdc_url"`
	}
	if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
		return nil, err
	}

	cfg, _ := ReadConfig(w.configPath())
	cfg.Mode, cfg.SandboxVSDCURL, cfg.LiveVSDCURL = in.Mode, in.SandboxVSDCURL, in.LiveVSDCURL
	cfg = cfg.withDefaults()
	if err := cfg.Validate(); err != nil {
		return nil, err
	}
	if err := w.saveConfig(cfg); err != nil {
		return nil, err
	}

	message := "Saved. The bridge is now in " + ModeLabel(cfg.Mode) + " mode."
	if w.svc.installed() {
		if err := w.svc.restart(); err != nil {
			return nil, fmt.Errorf("settings saved, but the service did not restart: %w", err)
		}
	} else {
		if err := w.svc.install(w.dataDir); err != nil {
			return nil, err
		}
		_ = createShortcuts(installedExePath())
		message = "Installed. The bridge is running in " + ModeLabel(cfg.Mode) + " mode and will start by itself with Windows."
	}

	state, err := w.handleState(r)
	return map[string]any{"message": message, "state": state}, err
}

func (w *Wizard) handleUninstall(r *http.Request) (any, error) {
	if n, _ := countPending(w.dataDir); n > 0 {
		return nil, fmt.Errorf("%d result(s) from the VSDC have not reached CloudOne yet. Fix the internet connection and wait for them to be delivered before removing the bridge", n)
	}
	if err := w.svc.uninstall(); err != nil {
		return nil, err
	}
	_ = removeShortcuts()
	return w.handleState(r)
}

func (w *Wizard) saveConfig(cfg Config) error {
	if err := os.MkdirAll(w.dataDir, 0o700); err != nil {
		return err
	}
	_ = w.secure(w.dataDir)
	return SaveConfig(w.configPath(), cfg)
}
