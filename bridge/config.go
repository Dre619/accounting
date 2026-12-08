package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// Modes the bridge can run in.
const (
	// ModeLog writes each request to logs\vsdc-requests-*.log instead of sending it.
	// Everything else (pairing, polling, reporting) runs for real, so it tests the
	// connection between CloudOne and this PC without touching ZRA.
	ModeLog = "log"
	// ModeSandbox sends requests to the ZRA sandbox VSDC.
	ModeSandbox = "sandbox"
	// ModeLive sends requests to the live VSDC: real fiscal receipts.
	ModeLive = "live"
)

// Config lives in config.json in the data directory. The setup wizard and `install`
// write it; restart the service after editing it by hand.
type Config struct {
	// ServerURL is the CloudOne Accounting address, e.g. https://books.example.com.
	ServerURL string `json:"server_url"`
	// Token is the company's bridge token, obtained by pairing with a setup code.
	Token string `json:"token"`
	// Company is the company name CloudOne gave when pairing, for display only.
	Company string `json:"company,omitempty"`
	// Mode is log, sandbox or live. Default log.
	Mode string `json:"mode"`
	// SandboxVSDCURL is the sandbox VSDC's base address as seen from this PC.
	SandboxVSDCURL string `json:"sandbox_vsdc_url,omitempty"`
	// LiveVSDCURL is the live VSDC's base address as seen from this PC.
	LiveVSDCURL string `json:"live_vsdc_url,omitempty"`
	// PollSeconds is the longest wait between polls when there is nothing to do. Default 10.
	PollSeconds int `json:"poll_seconds,omitempty"`
	// MaxJobs is how many requests to take per poll. Default 5.
	MaxJobs int `json:"max_jobs,omitempty"`
	// VSDCTimeoutSeconds limits each VSDC call. Default 60.
	VSDCTimeoutSeconds int `json:"vsdc_timeout_seconds,omitempty"`
	// ServerTimeoutSeconds limits each call to CloudOne. Default 30.
	ServerTimeoutSeconds int `json:"server_timeout_seconds,omitempty"`
}

// withDefaults fills in the optional settings.
func (c Config) withDefaults() Config {
	c.ServerURL = strings.TrimRight(strings.TrimSpace(c.ServerURL), "/")
	c.SandboxVSDCURL = strings.TrimRight(strings.TrimSpace(c.SandboxVSDCURL), "/")
	c.LiveVSDCURL = strings.TrimRight(strings.TrimSpace(c.LiveVSDCURL), "/")
	c.Token = strings.TrimSpace(c.Token)
	c.Mode = strings.ToLower(strings.TrimSpace(c.Mode))
	if c.Mode == "" {
		c.Mode = ModeLog
	}
	if c.PollSeconds <= 0 {
		c.PollSeconds = 10
	}
	if c.MaxJobs <= 0 {
		c.MaxJobs = 5
	}
	if c.VSDCTimeoutSeconds <= 0 {
		c.VSDCTimeoutSeconds = 60
	}
	if c.ServerTimeoutSeconds <= 0 {
		c.ServerTimeoutSeconds = 30
	}
	return c
}

// Validate checks the settings are usable. The token only ever travels over HTTPS,
// except to a server on this machine (useful when testing).
func (c Config) Validate() error {
	if err := validateServerURL(c.ServerURL); err != nil {
		return err
	}
	if c.Token == "" {
		return errors.New("not connected to CloudOne yet (no token)")
	}
	switch c.Mode {
	case ModeLog:
	case ModeSandbox:
		if c.SandboxVSDCURL == "" {
			return errors.New("sandbox mode needs the sandbox VSDC address")
		}
	case ModeLive:
		if c.LiveVSDCURL == "" {
			return errors.New("live mode needs the live VSDC address")
		}
	default:
		return fmt.Errorf("mode must be log, sandbox or live (got %q)", c.Mode)
	}
	for name, addr := range map[string]string{"sandbox VSDC address": c.SandboxVSDCURL, "live VSDC address": c.LiveVSDCURL} {
		if addr != "" {
			if err := validateVSDCURL(addr); err != nil {
				return fmt.Errorf("%s: %w", name, err)
			}
		}
	}
	return nil
}

// ActiveVSDCURL is where requests are sent in the current mode ("" in log mode).
func (c Config) ActiveVSDCURL() string {
	switch c.Mode {
	case ModeSandbox:
		return c.SandboxVSDCURL
	case ModeLive:
		return c.LiveVSDCURL
	}
	return ""
}

// ProbeVSDCURL is the VSDC whose availability is reported to CloudOne: the active one,
// or in log mode whichever is configured, so log mode also shows whether the VSDC is up.
func (c Config) ProbeVSDCURL() string {
	if u := c.ActiveVSDCURL(); u != "" {
		return u
	}
	if c.LiveVSDCURL != "" {
		return c.LiveVSDCURL
	}
	return c.SandboxVSDCURL
}

// ModeLabel is the mode in words for people.
func ModeLabel(mode string) string {
	switch mode {
	case ModeSandbox:
		return "Sandbox (ZRA test system)"
	case ModeLive:
		return "Live"
	}
	return "Log only (nothing sent to ZRA)"
}

func (c Config) PollInterval() time.Duration { return time.Duration(c.PollSeconds) * time.Second }
func (c Config) VSDCTimeout() time.Duration  { return time.Duration(c.VSDCTimeoutSeconds) * time.Second }
func (c Config) ServerTimeout() time.Duration {
	return time.Duration(c.ServerTimeoutSeconds) * time.Second
}

func validateServerURL(raw string) error {
	if raw == "" {
		return errors.New("the CloudOne address is required")
	}
	u, err := url.Parse(raw)
	if err != nil || u.Host == "" {
		return fmt.Errorf("%q is not a valid CloudOne address", raw)
	}
	if u.Scheme != "https" && !(u.Scheme == "http" && isLoopback(u.Hostname())) {
		return fmt.Errorf("the CloudOne address must start with https:// (got %q)", raw)
	}
	return nil
}

func validateVSDCURL(raw string) error {
	u, err := url.Parse(raw)
	if err != nil || u.Host == "" || (u.Scheme != "http" && u.Scheme != "https") {
		return fmt.Errorf("%q is not a valid address; it should look like http://localhost:8080/...", raw)
	}
	return nil
}

// LoadConfig reads, defaults and validates config.json.
func LoadConfig(path string) (Config, error) {
	cfg, err := ReadConfig(path)
	if err != nil {
		return cfg, err
	}
	if err := cfg.Validate(); err != nil {
		return Config{}, fmt.Errorf("%s: %w", path, err)
	}
	return cfg, nil
}

// ReadConfig reads and defaults config.json without validating it, e.g. to edit it.
func ReadConfig(path string) (Config, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return Config{}.withDefaults(), fmt.Errorf("reading %s: %w (run the setup first)", path, err)
	}
	var cfg Config
	if err := json.Unmarshal(data, &cfg); err != nil {
		return Config{}.withDefaults(), fmt.Errorf("reading %s: %w", path, err)
	}
	return cfg.withDefaults(), nil
}

// SaveConfig writes config.json atomically, readable only by its owner where the OS supports it.
func SaveConfig(path string, cfg Config) error {
	data, err := json.MarshalIndent(cfg, "", "  ")
	if err != nil {
		return err
	}
	return writeFileAtomic(path, append(data, '\n'), 0o600)
}

// writeFileAtomic replaces path with data so readers never see a half-written file.
func writeFileAtomic(path string, data []byte, perm os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(path), ".tmp-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(data); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Chmod(tmp.Name(), perm); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
}

func isLoopback(host string) bool {
	if host == "localhost" {
		return true
	}
	ip := net.ParseIP(host)
	return ip != nil && ip.IsLoopback()
}
