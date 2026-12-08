package main

import (
	"bytes"
	"context"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"time"
)

// maxResponseBytes caps how much of a VSDC answer is kept and reported. ZRA's full
// item classification list (itemClass/selectItemsClass) runs to a few megabytes.
const maxResponseBytes = 6 * 1024 * 1024

// endpointPattern is the shape of a VSDC API path, e.g. /trnsSales/saveSales.
// The agent only ever calls paths under the VSDC address it was configured with,
// so a compromised server cannot use it to reach other machines on the network.
var endpointPattern = regexp.MustCompile(`^/[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$`)

// VSDC relays requests to the ZRA Virtual Sales Data Controller on this network.
type VSDC struct {
	base   string
	client *http.Client
}

func NewVSDC(baseURL string, timeout time.Duration) *VSDC {
	return &VSDC{base: baseURL, client: &http.Client{Timeout: timeout}}
}

// Probe describes what answers at the VSDC address, for the setup wizard's "Test" button.
// It only sends a GET to the base address, which changes nothing on the VSDC.
func (v *VSDC) Probe(ctx context.Context) (reachable bool, detail string) {
	if !v.Reachable(ctx) {
		return false, "Nothing is answering at this address. Check the VSDC program is running and the port number is right."
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, v.base, nil)
	if err != nil {
		return true, "The port is open."
	}
	resp, err := v.client.Do(req)
	if err != nil {
		return true, "The port is open, but it did not answer like a web server."
	}
	resp.Body.Close()
	return true, fmt.Sprintf("Something is answering here (HTTP %d).", resp.StatusCode)
}

// Send posts a job's payload to the VSDC and captures its raw answer.
// It never interprets resultCd: that is CloudOne's job.
func (v *VSDC) Send(ctx context.Context, job Job) Report {
	started := time.Now()
	report := Report{JobID: job.ID}
	fail := func(format string, args ...any) Report {
		msg := fmt.Sprintf(format, args...)
		report.Error = &msg
		report.DurationMS = time.Since(started).Milliseconds()
		return report
	}

	if !endpointPattern.MatchString(job.Endpoint) || len(job.Endpoint) > 100 {
		return fail("agent refused endpoint %q: not a VSDC API path", job.Endpoint)
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, v.base+job.Endpoint, bytes.NewReader(job.Payload))
	if err != nil {
		return fail("building VSDC request: %v", err)
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")

	resp, err := v.client.Do(req)
	if err != nil {
		return fail("VSDC not reachable: %v", err)
	}
	defer resp.Body.Close()

	data, err := io.ReadAll(io.LimitReader(resp.Body, maxResponseBytes))
	if err != nil {
		return fail("reading VSDC answer (HTTP %d): %v", resp.StatusCode, err)
	}

	status := resp.StatusCode
	body := string(data)
	report.HTTPStatus = &status
	report.Body = &body
	report.DurationMS = time.Since(started).Milliseconds()
	return report
}

// Reachable checks whether something is listening at the VSDC's address.
// It only opens a TCP connection, so it does not touch the VSDC's data.
func (v *VSDC) Reachable(ctx context.Context) bool {
	u, err := url.Parse(v.base)
	if err != nil {
		return false
	}
	host := u.Host
	if u.Port() == "" {
		if strings.EqualFold(u.Scheme, "https") {
			host = net.JoinHostPort(u.Hostname(), "443")
		} else {
			host = net.JoinHostPort(u.Hostname(), "80")
		}
	}
	dialer := net.Dialer{Timeout: 3 * time.Second}
	conn, err := dialer.DialContext(ctx, "tcp", host)
	if err != nil {
		return false
	}
	conn.Close()
	return true
}
