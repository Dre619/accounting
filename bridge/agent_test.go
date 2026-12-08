package main

import (
	"context"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeCloudOne imitates the CloudOne bridge API.
type fakeCloudOne struct {
	mu        sync.Mutex
	jobs      []Job
	reports   []Report
	polls     []pollRequest
	failPosts bool // answer reports with 503
	token     string
}

func (f *fakeCloudOne) handler(t *testing.T) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		defer f.mu.Unlock()

		if r.Header.Get("Authorization") != "Bearer "+f.token {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		switch {
		case r.URL.Path == "/api/vsdc-bridge/hello":
			json.NewEncoder(w).Encode(Hello{Company: "Test Co", TPIN: "1000000000", BranchID: "000"})
		case r.URL.Path == "/api/vsdc-bridge/poll":
			var p pollRequest
			json.NewDecoder(r.Body).Decode(&p)
			f.polls = append(f.polls, p)
			jobs := f.jobs
			f.jobs = nil
			json.NewEncoder(w).Encode(pollResponse{Jobs: jobs})
		case strings.HasPrefix(r.URL.Path, "/api/vsdc-bridge/jobs/"):
			if f.failPosts {
				w.WriteHeader(http.StatusServiceUnavailable)
				return
			}
			var rep Report
			json.NewDecoder(r.Body).Decode(&rep)
			f.reports = append(f.reports, rep)
			json.NewEncoder(w).Encode(map[string]string{"status": "succeeded"})
		default:
			t.Errorf("unexpected call %s", r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
		}
	})
}

// fakeVSDC counts calls and answers like a VSDC accepting a sale.
type fakeVSDC struct {
	mu    sync.Mutex
	calls []string
}

func (f *fakeVSDC) handler() http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		f.mu.Lock()
		f.calls = append(f.calls, r.URL.Path+" "+string(body))
		f.mu.Unlock()
		w.Write([]byte(`{"resultCd":"000","resultMsg":"It is succeeded","data":{"rcptNo":7}}`))
	})
}

func newTestAgent(t *testing.T, cloud *fakeCloudOne, vsdc *fakeVSDC) (*Agent, *Outbox) {
	t.Helper()
	cloudSrv := httptest.NewServer(cloud.handler(t))
	t.Cleanup(cloudSrv.Close)
	vsdcSrv := httptest.NewServer(vsdc.handler())
	t.Cleanup(vsdcSrv.Close)

	cfg := Config{ServerURL: cloudSrv.URL, Token: cloud.token, Mode: ModeSandbox, SandboxVSDCURL: vsdcSrv.URL + "/sandboxvsdc"}.withDefaults()
	if err := cfg.Validate(); err != nil {
		t.Fatal(err)
	}
	outbox, err := NewOutbox(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	return NewAgent(cfg, outbox, NewRequestLog(t.TempDir()), log.New(io.Discard, "", 0), "test-pc"), outbox
}

func TestCycleRelaysJobAndReportsRawAnswer(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_test", jobs: []Job{{ID: 41, Endpoint: "/trnsSales/saveSales", Payload: json.RawMessage(`{"cisInvcNo":"INV-1"}`), Attempt: 1}}}
	vsdc := &fakeVSDC{}
	agent, outbox := newTestAgent(t, cloud, vsdc)

	if _, err := agent.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}

	if len(vsdc.calls) != 1 || vsdc.calls[0] != `/sandboxvsdc/trnsSales/saveSales {"cisInvcNo":"INV-1"}` {
		t.Fatalf("VSDC calls = %q", vsdc.calls)
	}
	if len(cloud.reports) != 1 {
		t.Fatalf("reports = %d, want 1", len(cloud.reports))
	}
	rep := cloud.reports[0]
	if rep.JobID != 41 || rep.HTTPStatus == nil || *rep.HTTPStatus != 200 || !strings.Contains(*rep.Body, `"resultCd":"000"`) {
		t.Fatalf("report = %+v", rep)
	}
	if p := cloud.polls[0]; p.Hostname != "test-pc" || p.VSDCReachable == nil || !*p.VSDCReachable || p.MaxJobs != 5 {
		t.Fatalf("poll = %+v", p)
	}
	if pending, _ := outbox.Pending(); len(pending) != 0 {
		t.Fatalf("outbox should be empty after delivery, has %d", len(pending))
	}
}

func TestUndeliveredResultIsKeptAndNotSentToVSDCAgain(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_test", failPosts: true, jobs: []Job{{ID: 7, Endpoint: "/trnsSales/saveSales", Payload: json.RawMessage(`{}`)}}}
	vsdc := &fakeVSDC{}
	agent, outbox := newTestAgent(t, cloud, vsdc)

	// The VSDC answers but CloudOne is down: the answer must be kept.
	if _, err := agent.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}
	if pending, _ := outbox.Pending(); len(pending) != 1 {
		t.Fatalf("outbox has %d results, want 1", len(pending))
	}

	// While it cannot be delivered, no new work is taken.
	if _, err := agent.Cycle(context.Background()); err == nil {
		t.Fatal("expected an error while CloudOne rejects reports")
	}
	if len(cloud.polls) != 1 {
		t.Fatalf("polled %d times, want 1 (no polling while results are undelivered)", len(cloud.polls))
	}

	// CloudOne recovers: the saved answer is delivered before any new work.
	cloud.failPosts = false
	if _, err := agent.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}

	if len(vsdc.calls) != 1 {
		t.Fatalf("VSDC called %d times, want exactly 1 (no duplicate fiscalisation)", len(vsdc.calls))
	}
	if len(cloud.reports) != 1 || cloud.reports[0].JobID != 7 || cloud.reports[0].HTTPStatus == nil {
		t.Fatalf("reports = %+v", cloud.reports)
	}
	if pending, _ := outbox.Pending(); len(pending) != 0 {
		t.Fatalf("outbox should be empty, has %d", len(pending))
	}
}

func TestJobWithSavedAnswerIsReportedNotResent(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_test"}
	vsdc := &fakeVSDC{}
	agent, outbox := newTestAgent(t, cloud, vsdc)

	status, body := 200, `{"resultCd":"000"}`
	if err := outbox.Put(Report{JobID: 12, HTTPStatus: &status, Body: &body}); err != nil {
		t.Fatal(err)
	}

	agent.relay(context.Background(), Job{ID: 12, Endpoint: "/trnsSales/saveSales", Payload: json.RawMessage(`{}`)})

	if len(vsdc.calls) != 0 {
		t.Fatalf("VSDC called %d times, want 0", len(vsdc.calls))
	}
	if len(cloud.reports) != 1 || *cloud.reports[0].Body != body {
		t.Fatalf("reports = %+v", cloud.reports)
	}
}

func TestAgentRefusesEndpointsOutsideTheVSDCAPI(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_test", jobs: []Job{
		{ID: 1, Endpoint: "/../../admin", Payload: json.RawMessage(`{}`)},
		{ID: 2, Endpoint: "//evil.example.com/x", Payload: json.RawMessage(`{}`)},
		{ID: 3, Endpoint: "/x?redirect=http://evil", Payload: json.RawMessage(`{}`)},
	}}
	vsdc := &fakeVSDC{}
	agent, _ := newTestAgent(t, cloud, vsdc)

	if _, err := agent.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}
	if len(vsdc.calls) != 0 {
		t.Fatalf("VSDC was called: %q", vsdc.calls)
	}
	if len(cloud.reports) != 3 {
		t.Fatalf("reports = %d, want 3", len(cloud.reports))
	}
	for _, r := range cloud.reports {
		if r.Error == nil || !strings.Contains(*r.Error, "refused endpoint") || r.HTTPStatus != nil {
			t.Fatalf("report = %+v", r)
		}
	}
}

func TestUnreachableVSDCIsReportedAsTransportError(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_test", jobs: []Job{{ID: 9, Endpoint: "/trnsSales/saveSales", Payload: json.RawMessage(`{}`)}}}
	agent, _ := newTestAgent(t, cloud, &fakeVSDC{})
	agent.vsdc = NewVSDC("http://127.0.0.1:1", 2*time.Second)
	agent.probe = agent.vsdc

	if _, err := agent.Cycle(context.Background()); err != nil {
		t.Fatal(err)
	}
	if p := cloud.polls[0]; p.VSDCReachable == nil || *p.VSDCReachable {
		t.Fatalf("poll should say VSDC unreachable: %+v", p)
	}
	if r := cloud.reports[0]; r.HTTPStatus != nil || r.Error == nil || !strings.Contains(*r.Error, "VSDC not reachable") {
		t.Fatalf("report = %+v", r)
	}
}

func TestWrongTokenIsAnAuthError(t *testing.T) {
	cloud := &fakeCloudOne{token: "cvb_right"}
	agent, _ := newTestAgent(t, cloud, &fakeVSDC{})
	agent.platform.token = "cvb_wrong"

	_, err := agent.Cycle(context.Background())
	if !IsAuthError(err) {
		t.Fatalf("err = %v, want auth error", err)
	}
}

func TestConfigRequiresHTTPSExceptForLoopback(t *testing.T) {
	base := Config{Token: "t"}

	for url, ok := range map[string]bool{
		"https://books.example.com": true,
		"http://127.0.0.1:8000":     true,
		"http://localhost":          true,
		"http://books.example.com":  false,
		"ftp://books.example.com":   false,
		"":                          false,
	} {
		cfg := base
		cfg.ServerURL = url
		if err := cfg.withDefaults().Validate(); (err == nil) != ok {
			t.Errorf("server_url %q: err = %v, want ok=%v", url, err, ok)
		}
	}
}

func TestBackoffGrowsToAMinute(t *testing.T) {
	want := []string{"5s", "10s", "20s", "40s", "1m0s", "1m0s"}
	for i, w := range want {
		if got := backoff(i + 1).String(); got != w {
			t.Errorf("backoff(%d) = %s, want %s", i+1, got, w)
		}
	}
}
