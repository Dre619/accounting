package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
)

// Report is what the agent tells CloudOne about one job: the VSDC's raw answer,
// or why there was none. CloudOne decides what the answer means.
type Report struct {
	JobID int64 `json:"job_id"`
	// Logged is set in log mode: the request was written to the log, not sent.
	Logged     bool    `json:"logged,omitempty"`
	HTTPStatus *int    `json:"http_status"`
	Body       *string `json:"body"`
	Error      *string `json:"error"`
	DurationMS int64   `json:"duration_ms"`
}

// Outbox keeps reports on disk until CloudOne has acknowledged them, one file per job.
//
// This is what stops a sale being fiscalised twice: once the VSDC has answered, the
// answer is saved before it is reported, so if the report is lost (network drop,
// server down, PC restarted) the saved answer is delivered later instead of the job
// being sent to the VSDC again.
type Outbox struct {
	dir string
}

func NewOutbox(dir string) (*Outbox, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, fmt.Errorf("creating outbox %s: %w", dir, err)
	}
	return &Outbox{dir: dir}, nil
}

func (o *Outbox) path(id int64) string {
	return filepath.Join(o.dir, strconv.FormatInt(id, 10)+".json")
}

// Put saves a report, replacing any earlier one for the same job.
func (o *Outbox) Put(r Report) error {
	data, err := json.Marshal(r)
	if err != nil {
		return err
	}
	return writeFileAtomic(o.path(r.JobID), data, 0o600)
}

// Get returns the saved report for a job, if there is one.
func (o *Outbox) Get(id int64) (Report, bool) {
	data, err := os.ReadFile(o.path(id))
	if err != nil {
		return Report{}, false
	}
	var r Report
	if json.Unmarshal(data, &r) != nil {
		return Report{}, false
	}
	return r, true
}

// Remove forgets a report once CloudOne has it.
func (o *Outbox) Remove(id int64) error {
	err := os.Remove(o.path(id))
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	return err
}

// Pending lists the saved reports, oldest job first. Unreadable files are skipped.
func (o *Outbox) Pending() ([]Report, error) {
	entries, err := os.ReadDir(o.dir)
	if err != nil {
		return nil, err
	}
	var reports []Report
	for _, e := range entries {
		name := e.Name()
		if e.IsDir() || !strings.HasSuffix(name, ".json") {
			continue
		}
		id, err := strconv.ParseInt(strings.TrimSuffix(name, ".json"), 10, 64)
		if err != nil {
			continue
		}
		if r, ok := o.Get(id); ok {
			reports = append(reports, r)
		}
	}
	sort.Slice(reports, func(i, j int) bool { return reports[i].JobID < reports[j].JobID })
	return reports, nil
}
