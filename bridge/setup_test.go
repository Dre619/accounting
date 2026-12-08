package main

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestLogModeWritesRequestAndReportsLoggedWithoutCallingVSDC(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_test", jobs: []Job{{ID: 5, Endpoint: "/trnsSales/saveSales", Payload: json.RawMessage(`{"cisInvcNo":"INV-9"}`)}}}
	vsdc := &fakeVSDC{}
	vsdcSrv := httptest.NewServer(vsdc.handler())
	defer vsdcSrv.Close()
	cloudSrv := httptest.NewServer(cloud.handler(t))
	defer cloudSrv.Close()

	logDir := t.TempDir()
	cfg := Config{ServerURL: cloudSrv.URL, Token: "cvb_test", Mode: ModeLog, LiveVSDCURL: vsdcSrv.URL}.withDefaults()
	if err := cfg.Validate(); err != nil {
		t.Fatal(err)
	}
	outbox, _ := NewOutbox(t.TempDir())
	agent := NewAgent(cfg, outbox, NewRequestLog(logDir), log.New(io.Discard, "", 0), "pc")

	if _, err := agent.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}

	if len(vsdc.calls) != 0 {
		t.Fatalf("log mode must not call the VSDC: %q", vsdc.calls)
	}
	if len(cloud.reports) != 1 || !cloud.reports[0].Logged || cloud.reports[0].HTTPStatus != nil {
		t.Fatalf("reports = %+v", cloud.reports)
	}
	// Heartbeat says log mode, and still reports whether the VSDC is up.
	if p := cloud.polls[0]; p.Mode != ModeLog || p.VSDCReachable == nil || !*p.VSDCReachable {
		t.Fatalf("poll = %+v", p)
	}

	files, _ := filepath.Glob(filepath.Join(logDir, "vsdc-requests-*.log"))
	if len(files) != 1 {
		t.Fatalf("request log files = %v", files)
	}
	data, _ := os.ReadFile(files[0])
	if !strings.Contains(string(data), `"cisInvcNo": "INV-9"`) || !strings.Contains(string(data), "/trnsSales/saveSales") {
		t.Fatalf("request log = %s", data)
	}
}

func TestConfigModesNeedTheirVSDCAddress(t *testing.T) {
	base := Config{ServerURL: "https://books.example.com", Token: "t"}
	cases := []struct {
		cfg Config
		ok  bool
	}{
		{Config{}, true}, // log is the default and needs no address
		{Config{Mode: "sandbox"}, false},
		{Config{Mode: "sandbox", SandboxVSDCURL: "http://localhost:8080/sandboxvsdc"}, true},
		{Config{Mode: "live"}, false},
		{Config{Mode: "live", LiveVSDCURL: "http://localhost:8080"}, true},
		{Config{Mode: "live", LiveVSDCURL: "localhost:8080"}, false},
		{Config{Mode: "shadow"}, false},
	}
	for _, c := range cases {
		cfg := c.cfg
		cfg.ServerURL, cfg.Token = base.ServerURL, base.Token
		cfg = cfg.withDefaults()
		if err := cfg.Validate(); (err == nil) != c.ok {
			t.Errorf("%+v: err = %v, want ok=%v", c.cfg, err, c.ok)
		}
	}

	cfg := Config{Mode: "log", LiveVSDCURL: "http://l", SandboxVSDCURL: "http://s"}
	if cfg.ActiveVSDCURL() != "" || cfg.ProbeVSDCURL() != "http://l" {
		t.Fatalf("log mode: active %q probe %q", cfg.ActiveVSDCURL(), cfg.ProbeVSDCURL())
	}
	cfg.Mode = "sandbox"
	if cfg.ActiveVSDCURL() != "http://s" {
		t.Fatalf("sandbox active = %q", cfg.ActiveVSDCURL())
	}
}

// appendSetup builds the trailer the same way app/Services/Vsdc/VsdcBridgeInstaller.php does.
func appendSetup(program []byte, sd SetupData) []byte {
	js, _ := json.Marshal(sd)
	out := append([]byte{}, program...)
	out = append(out, js...)
	out = binary.LittleEndian.AppendUint32(out, uint32(len(js)))
	return append(out, setupMagic...)
}

func TestSetupDataIsReadFromTheEndOfTheProgram(t *testing.T) {
	dir := t.TempDir()
	plain := filepath.Join(dir, "plain.exe")
	withSetup := filepath.Join(dir, "setup.exe")
	program := bytes.Repeat([]byte("MZ program bytes "), 1000)

	os.WriteFile(plain, program, 0o644)
	os.WriteFile(withSetup, appendSetup(program, SetupData{ServerURL: "https://books.example.com", Code: "K7QF-29XM", Company: "Shop Ltd"}), 0o644)

	if _, ok := ReadSetupData(plain); ok {
		t.Fatal("plain program should have no setup data")
	}
	sd, ok := ReadSetupData(withSetup)
	if !ok || sd.ServerURL != "https://books.example.com" || sd.Code != "K7QF-29XM" || sd.Company != "Shop Ltd" {
		t.Fatalf("setup = %+v ok=%v", sd, ok)
	}
}

func TestPairReturnsTheServersMessageForABadCode(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "" {
			t.Error("pairing must not send a token")
		}
		var in map[string]string
		json.NewDecoder(r.Body).Decode(&in)
		if in["code"] == "GOOD-CODE" {
			json.NewEncoder(w).Encode(PairResult{Token: "cvb_new", Company: "Shop Ltd"})
			return
		}
		w.WriteHeader(http.StatusUnprocessableEntity)
		w.Write([]byte(`{"message":"This setup code is wrong or has expired."}`))
	}))
	defer srv.Close()

	p := NewPlatform(Config{ServerURL: srv.URL}.withDefaults(), "test")
	if _, err := p.Pair(context.Background(), "BAD", "pc"); err == nil || err.Error() != "This setup code is wrong or has expired." {
		t.Fatalf("err = %v", err)
	}
	res, err := p.Pair(context.Background(), "GOOD-CODE", "pc")
	if err != nil || res.Token != "cvb_new" {
		t.Fatalf("res = %+v err = %v", res, err)
	}
}

// ── Setup wizard ────────────────────────────────────────────────────────────

type fakeServices struct {
	installed bool
	installs  int
	restarts  int
}

func (f *fakeServices) control() serviceControl {
	return serviceControl{
		installed: func() bool { return f.installed },
		state:     func() (string, error) { return "running", nil },
		install:   func(string) error { f.installed = true; f.installs++; return nil },
		restart:   func() error { f.restarts++; return nil },
		uninstall: func() error { f.installed = false; return nil },
	}
}

func wizardCall(t *testing.T, h http.Handler, key, path string, body any) (int, map[string]any) {
	t.Helper()
	method := http.MethodPost
	var rd io.Reader
	if path == "/api/state" {
		method = http.MethodGet
	} else {
		js, _ := json.Marshal(body)
		rd = bytes.NewReader(js)
	}
	req := httptest.NewRequest(method, path, rd)
	req.Header.Set("X-Setup-Key", key)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	var out map[string]any
	json.Unmarshal(rec.Body.Bytes(), &out)
	return rec.Code, out
}

func TestWizardPairsSavesAndInstalls(t *testing.T) {
	cloud := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		json.NewEncoder(w).Encode(PairResult{Token: "cvb_paired", Company: "Shop Ltd"})
	}))
	defer cloud.Close()

	dataDir := t.TempDir()
	svc := &fakeServices{}
	wz := NewWizard(dataDir, SetupData{ServerURL: cloud.URL, Code: "K7QF-29XM", Company: "Shop Ltd"}, true, svc.control())
	wz.secure = func(string) error { return nil }
	h := wz.Handler()

	// Without the key nothing works, so other web pages can't drive it.
	if code, _ := wizardCall(t, h, "wrong", "/api/state", nil); code != http.StatusForbidden {
		t.Fatalf("no key: status %d", code)
	}

	_, st := wizardCall(t, h, wz.key, "/api/state", nil)
	if st["connected"] != false || st["installer"].(map[string]any)["code"] != "K7QF-29XM" {
		t.Fatalf("state = %v", st)
	}

	if code, st := wizardCall(t, h, wz.key, "/api/pair", map[string]string{"server_url": cloud.URL, "code": "K7QF-29XM"}); code != 200 || st["connected"] != true || st["company"] != "Shop Ltd" {
		t.Fatalf("pair: %d %v", code, st)
	}

	// Live without an address is refused; log mode installs.
	if code, out := wizardCall(t, h, wz.key, "/api/save", map[string]string{"mode": "live"}); code != http.StatusBadRequest || !strings.Contains(out["error"].(string), "live VSDC address") {
		t.Fatalf("save live: %d %v", code, out)
	}
	if code, out := wizardCall(t, h, wz.key, "/api/save", map[string]string{"mode": "log"}); code != 200 || svc.installs != 1 {
		t.Fatalf("save log: %d %v installs=%d", code, out, svc.installs)
	}

	cfg, err := LoadConfig(configPath(dataDir))
	if err != nil || cfg.Token != "cvb_paired" || cfg.Mode != ModeLog || cfg.Company != "Shop Ltd" {
		t.Fatalf("config = %+v err = %v", cfg, err)
	}

	// Switching to sandbox later restarts the service instead of reinstalling.
	if code, out := wizardCall(t, h, wz.key, "/api/save", map[string]string{"mode": "sandbox", "sandbox_vsdc_url": "http://localhost:8080/sandboxvsdc"}); code != 200 {
		t.Fatalf("save sandbox: %d %v", code, out)
	}
	if svc.installs != 1 || svc.restarts != 1 {
		t.Fatalf("installs=%d restarts=%d", svc.installs, svc.restarts)
	}
	cfg, _ = LoadConfig(configPath(dataDir))
	if cfg.Mode != ModeSandbox || cfg.SandboxVSDCURL != "http://localhost:8080/sandboxvsdc" {
		t.Fatalf("config = %+v", cfg)
	}
}
