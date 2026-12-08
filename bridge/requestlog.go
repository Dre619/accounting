package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"time"
)

// RequestLog records requests in log mode, exactly as they would be sent to the VSDC,
// in logs\vsdc-requests-YYYY-MM-DD.log. Unlike the activity log it does contain the
// invoice details, because checking them is the point of log mode.
type RequestLog struct {
	dir string
	now func() time.Time
	mu  sync.Mutex
}

func NewRequestLog(dir string) *RequestLog {
	return &RequestLog{dir: dir, now: time.Now}
}

func (l *RequestLog) Write(job Job, vsdcBase string) error {
	l.mu.Lock()
	defer l.mu.Unlock()

	if err := os.MkdirAll(l.dir, 0o755); err != nil {
		return err
	}

	var payload bytes.Buffer
	if err := json.Indent(&payload, job.Payload, "", "  "); err != nil {
		payload.Reset()
		payload.Write(job.Payload)
	}

	target := job.Endpoint
	if vsdcBase != "" {
		target = vsdcBase + job.Endpoint
	}

	now := l.now()
	f, err := os.OpenFile(filepath.Join(l.dir, "vsdc-requests-"+now.Format("2006-01-02")+".log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o644)
	if err != nil {
		return err
	}
	defer f.Close()

	_, err = fmt.Fprintf(f, "=== %s  job #%d  POST %s  (log only: not sent) ===\n%s\n\n",
		now.Format(time.RFC3339), job.ID, target, payload.Bytes())
	return err
}
