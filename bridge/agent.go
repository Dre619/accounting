package main

import (
	"context"
	"fmt"
	"log"
	"time"
)

// Agent is the relay loop: deliver saved results, poll CloudOne for jobs,
// send each to the VSDC (or log it in log mode), save the answer, report it.
type Agent struct {
	cfg        Config
	platform   *Platform
	vsdc       *VSDC // where jobs go; nil in log mode
	probe      *VSDC // whose availability is reported; nil if no address is set
	outbox     *Outbox
	requestLog *RequestLog
	log        *log.Logger
	hostname   string
}

func NewAgent(cfg Config, outbox *Outbox, requestLog *RequestLog, logger *log.Logger, hostname string) *Agent {
	a := &Agent{
		cfg:        cfg,
		platform:   NewPlatform(cfg, version),
		outbox:     outbox,
		requestLog: requestLog,
		log:        logger,
		hostname:   hostname,
	}
	if u := cfg.ActiveVSDCURL(); u != "" {
		a.vsdc = NewVSDC(u, cfg.VSDCTimeout())
	}
	if u := cfg.ProbeVSDCURL(); u != "" {
		a.probe = NewVSDC(u, cfg.VSDCTimeout())
	}
	return a
}

// Run loops until ctx is cancelled, backing off while CloudOne is unreachable.
func (a *Agent) Run(ctx context.Context) {
	a.log.Printf("CloudOne VSDC bridge %s started for %s: mode %s, server %s, VSDC %s",
		version, a.cfg.Company, ModeLabel(a.cfg.Mode), a.cfg.ServerURL, orNone(a.cfg.ActiveVSDCURL()))

	failures := 0
	for {
		wait, err := a.Cycle(ctx)
		if ctx.Err() != nil {
			a.log.Print("bridge stopped")
			return
		}
		if err != nil {
			failures++
			wait = backoff(failures)
			if IsAuthError(err) {
				wait = 5 * time.Minute
			}
			a.log.Printf("%v (retrying in %s)", err, wait)
		} else {
			if failures > 0 {
				a.log.Print("connection to CloudOne restored")
			}
			failures = 0
		}

		select {
		case <-ctx.Done():
			a.log.Print("bridge stopped")
			return
		case <-time.After(wait):
		}
	}
}

// Cycle does one round of work and says how long to wait before the next.
func (a *Agent) Cycle(ctx context.Context) (time.Duration, error) {
	// 1. Results CloudOne has not acknowledged yet go first. While any remain,
	//    take no new work: CloudOne is probably unreachable anyway.
	if err := a.flushOutbox(ctx); err != nil {
		return 0, err
	}

	// 2. Heartbeat + lease jobs.
	var reachable *bool
	if a.probe != nil {
		r := a.probe.Reachable(ctx)
		reachable = &r
	}
	resp, err := a.platform.Poll(ctx, a.hostname, a.cfg.Mode, reachable, a.cfg.MaxJobs)
	if err != nil {
		return 0, err
	}
	if len(resp.Jobs) > 0 && a.vsdc != nil && reachable != nil && !*reachable {
		a.log.Printf("warning: VSDC at %s is not answering; trying anyway", a.cfg.ActiveVSDCURL())
	}

	// 3. Relay each job.
	for _, job := range resp.Jobs {
		if ctx.Err() != nil {
			// Not sent: its lease will expire and CloudOne will hand it out again.
			return 0, nil
		}
		a.relay(ctx, job)
	}

	wait := a.cfg.PollInterval()
	if resp.PollAfterSeconds != nil {
		if s := time.Duration(*resp.PollAfterSeconds) * time.Second; s < wait {
			wait = s
		}
	}
	return wait, nil
}

func (a *Agent) relay(ctx context.Context, job Job) {
	// If the VSDC already answered this job (CloudOne handed it out again because the
	// earlier report never arrived), report the saved answer instead of sending again.
	report, saved := a.outbox.Get(job.ID)
	if !saved {
		if a.vsdc == nil {
			report = a.logOnly(job)
		} else {
			report = a.vsdc.Send(ctx, job)
			if ctx.Err() != nil && report.HTTPStatus == nil {
				return // stopped mid-call; the lease will expire and the job be retried
			}
		}
		if err := a.outbox.Put(report); err != nil {
			a.log.Printf("job #%d: could not save result to outbox: %v", job.ID, err)
		}
	}

	if err := a.platform.Report(ctx, report); err != nil {
		a.log.Printf("job #%d %s: %s; result kept for later delivery (%v)", job.ID, job.Endpoint, describe(report), err)
		return
	}
	_ = a.outbox.Remove(job.ID)
	a.log.Printf("job #%d %s (attempt %d): %s", job.ID, job.Endpoint, job.Attempt, describe(report))
}

// logOnly writes the job to the request log instead of sending it (log mode).
func (a *Agent) logOnly(job Job) Report {
	started := time.Now()
	if err := a.requestLog.Write(job, a.cfg.ProbeVSDCURL()); err != nil {
		msg := fmt.Sprintf("log mode: could not write request log: %v", err)
		return Report{JobID: job.ID, Error: &msg, DurationMS: time.Since(started).Milliseconds()}
	}
	return Report{JobID: job.ID, Logged: true, DurationMS: time.Since(started).Milliseconds()}
}

func (a *Agent) flushOutbox(ctx context.Context) error {
	pending, err := a.outbox.Pending()
	if err != nil {
		return fmt.Errorf("reading outbox: %w", err)
	}
	for _, r := range pending {
		if err := a.platform.Report(ctx, r); err != nil {
			return fmt.Errorf("%d saved result(s) waiting for CloudOne: %w", len(pending), err)
		}
		_ = a.outbox.Remove(r.JobID)
		a.log.Printf("job #%d: delivered saved result: %s", r.JobID, describe(r))
	}
	return nil
}

// describe summarises a report for the log without dumping fiscal data.
func describe(r Report) string {
	switch {
	case r.Logged:
		return "written to the request log (log-only mode, not sent)"
	case r.Error != nil:
		return "no answer: " + *r.Error
	}
	return fmt.Sprintf("VSDC answered HTTP %d in %dms", *r.HTTPStatus, r.DurationMS)
}

// backoff is 5s, 10s, 20s, 40s, then 60s.
func backoff(failures int) time.Duration {
	d := 5 * time.Second
	for i := 1; i < failures && d < time.Minute; i++ {
		d *= 2
	}
	if d > time.Minute {
		d = time.Minute
	}
	return d
}

func orNone(s string) string {
	if s == "" {
		return "(none)"
	}
	return s
}
