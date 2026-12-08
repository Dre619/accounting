package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
)

// Job is one VSDC call CloudOne wants relayed.
type Job struct {
	ID       int64           `json:"id"`
	Endpoint string          `json:"endpoint"`
	Payload  json.RawMessage `json:"payload"`
	Attempt  int             `json:"attempt"`
}

type pollRequest struct {
	AgentVersion  string `json:"agent_version"`
	Hostname      string `json:"hostname"`
	Mode          string `json:"mode"`
	VSDCReachable *bool  `json:"vsdc_reachable"`
	MaxJobs       int    `json:"max_jobs"`
}

type pollResponse struct {
	Jobs             []Job `json:"jobs"`
	PollAfterSeconds *int  `json:"poll_after_seconds"`
}

// Hello is CloudOne's answer to a token check.
type Hello struct {
	Company     string `json:"company"`
	TPIN        string `json:"tpin"`
	BranchID    string `json:"branch_id"`
	Initialized bool   `json:"initialized"`
	ServerTime  string `json:"server_time"`
}

// StatusError is a non-2xx answer from CloudOne.
type StatusError struct {
	Code int
	Body string
}

func (e *StatusError) Error() string {
	switch e.Code {
	case http.StatusUnauthorized:
		return "CloudOne rejected the bridge token (HTTP 401). Issue a new token in Admin → Companies → VSDC and reinstall."
	case http.StatusForbidden:
		return "CloudOne says this company is not set to bridge mode (HTTP 403). Change the connection mode in Admin → Companies → VSDC."
	}
	return fmt.Sprintf("CloudOne answered HTTP %d: %.300s", e.Code, e.Body)
}

// IsAuthError reports whether err means the token or mode is wrong, which retrying will not fix.
func IsAuthError(err error) bool {
	var se *StatusError
	return errors.As(err, &se) && (se.Code == http.StatusUnauthorized || se.Code == http.StatusForbidden)
}

// Platform is the client for the CloudOne Accounting bridge API.
type Platform struct {
	base    string
	token   string
	version string
	client  *http.Client
}

func NewPlatform(cfg Config, version string) *Platform {
	return &Platform{
		base:    cfg.ServerURL,
		token:   cfg.Token,
		version: version,
		client:  &http.Client{Timeout: cfg.ServerTimeout()},
	}
}

func (p *Platform) Hello(ctx context.Context) (Hello, error) {
	var h Hello
	err := p.call(ctx, http.MethodGet, "/api/vsdc-bridge/hello", nil, &h)
	return h, err
}

// PairResult is what CloudOne returns for a valid setup code.
type PairResult struct {
	Token    string `json:"token"`
	Company  string `json:"company"`
	TPIN     string `json:"tpin"`
	BranchID string `json:"branch_id"`
}

// Pair exchanges a one-time setup code for the company's bridge token.
// It needs no token, so it works with a Platform made from just the server address.
func (p *Platform) Pair(ctx context.Context, code, hostname string) (PairResult, error) {
	var out PairResult
	err := p.call(ctx, http.MethodPost, "/api/vsdc-bridge/pair", map[string]string{"code": code, "hostname": hostname}, &out)
	var se *StatusError
	if errors.As(err, &se) && (se.Code == http.StatusUnprocessableEntity || se.Code == http.StatusForbidden || se.Code == http.StatusTooManyRequests) {
		var body struct {
			Message string `json:"message"`
		}
		if json.Unmarshal([]byte(se.Body), &body) == nil && body.Message != "" {
			return out, errors.New(body.Message)
		}
		if se.Code == http.StatusTooManyRequests {
			return out, errors.New("too many attempts; wait a minute and try again")
		}
	}
	return out, err
}

func (p *Platform) Poll(ctx context.Context, hostname, mode string, reachable *bool, maxJobs int) (pollResponse, error) {
	var out pollResponse
	err := p.call(ctx, http.MethodPost, "/api/vsdc-bridge/poll", pollRequest{
		AgentVersion:  p.version,
		Hostname:      hostname,
		Mode:          mode,
		VSDCReachable: reachable,
		MaxJobs:       maxJobs,
	}, &out)
	return out, err
}

// Report delivers a job's result. A 404 means the job no longer exists on the
// server (e.g. the company was removed), so there is nobody left to tell: that
// counts as delivered.
func (p *Platform) Report(ctx context.Context, r Report) error {
	err := p.call(ctx, http.MethodPost, fmt.Sprintf("/api/vsdc-bridge/jobs/%d/result", r.JobID), r, nil)
	var se *StatusError
	if errors.As(err, &se) && se.Code == http.StatusNotFound {
		return nil
	}
	return err
}

func (p *Platform) call(ctx context.Context, method, path string, in, out any) error {
	var body io.Reader
	if in != nil {
		data, err := json.Marshal(in)
		if err != nil {
			return err
		}
		body = bytes.NewReader(data)
	}

	req, err := http.NewRequestWithContext(ctx, method, p.base+path, body)
	if err != nil {
		return err
	}
	if p.token != "" {
		req.Header.Set("Authorization", "Bearer "+p.token)
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "cloudone-vsdc-bridge/"+p.version)
	if in != nil {
		req.Header.Set("Content-Type", "application/json")
	}

	resp, err := p.client.Do(req)
	if err != nil {
		return fmt.Errorf("CloudOne not reachable: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		snippet, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
		return &StatusError{Code: resp.StatusCode, Body: string(snippet)}
	}
	if out == nil {
		_, _ = io.Copy(io.Discard, resp.Body)
		return nil
	}
	if err := json.NewDecoder(resp.Body).Decode(out); err != nil {
		return fmt.Errorf("reading CloudOne's answer: %w", err)
	}
	return nil
}
