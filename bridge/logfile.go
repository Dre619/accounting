package main

import (
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

// DailyLog writes to logs/bridge-YYYY-MM-DD.log, starting a new file each day
// and deleting files older than keepDays.
type DailyLog struct {
	dir      string
	keepDays int
	now      func() time.Time

	mu   sync.Mutex
	day  string
	file *os.File
}

func NewDailyLog(dir string, keepDays int) (*DailyLog, error) {
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return nil, err
	}
	return &DailyLog{dir: dir, keepDays: keepDays, now: time.Now}, nil
}

func (l *DailyLog) Write(p []byte) (int, error) {
	l.mu.Lock()
	defer l.mu.Unlock()

	day := l.now().Format("2006-01-02")
	if day != l.day || l.file == nil {
		if l.file != nil {
			l.file.Close()
		}
		f, err := os.OpenFile(filepath.Join(l.dir, "bridge-"+day+".log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o644)
		if err != nil {
			return 0, err
		}
		l.file, l.day = f, day
		l.prune()
	}
	return l.file.Write(p)
}

func (l *DailyLog) Close() error {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.file == nil {
		return nil
	}
	err := l.file.Close()
	l.file = nil
	return err
}

func (l *DailyLog) prune() {
	cutoff := l.now().AddDate(0, 0, -l.keepDays).Format("2006-01-02")
	entries, err := os.ReadDir(l.dir)
	if err != nil {
		return
	}
	for _, e := range entries {
		name := e.Name()
		if !strings.HasPrefix(name, "bridge-") || !strings.HasSuffix(name, ".log") {
			continue
		}
		if day := strings.TrimSuffix(strings.TrimPrefix(name, "bridge-"), ".log"); day < cutoff {
			os.Remove(filepath.Join(l.dir, name))
		}
	}
}
