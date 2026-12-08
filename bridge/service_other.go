//go:build !windows

package main

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
)

// On Linux and macOS the bridge runs under systemd (or launchd); `install` saves the
// settings and prints a unit file instead of registering a service itself.

func defaultDataDir() string       { return "/var/lib/cloudone-vsdc-bridge" }
func installDir() string           { return "/usr/local/bin" }
func installedExePath() string     { exe, _ := os.Executable(); return exe }
func isWindowsService() bool       { return false }
func runAsService() error          { return errors.New("not supported on this system") }
func serviceInstalled() bool       { return false }
func createShortcuts(string) error { return nil }
func removeShortcuts() error       { return nil }

func requireAdmin() error {
	if os.Geteuid() != 0 {
		return errors.New("run this as root (sudo)")
	}
	return nil
}

func ensureElevated() (bool, error) { return false, requireAdmin() }

func openBrowser(url string) error { return exec.Command("xdg-open", url).Start() }

func secureDir(dir string) error { return os.Chmod(dir, 0o700) }

func installService(dataDir string) error {
	self, err := os.Executable()
	if err != nil {
		return err
	}
	fmt.Printf(`
To run the bridge at boot, save this as /etc/systemd/system/cloudone-vsdc-bridge.service:

[Unit]
Description=%s
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=%s run --data-dir %s
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target

then run:  systemctl daemon-reload && systemctl enable --now cloudone-vsdc-bridge
`, serviceDisplayName, self, dataDir)
	return nil
}

func uninstallService() error {
	fmt.Println("Run: systemctl disable --now cloudone-vsdc-bridge && rm /etc/systemd/system/cloudone-vsdc-bridge.service")
	return nil
}

func startService() error { return errors.New("use: systemctl start cloudone-vsdc-bridge") }
func stopService() error  { return errors.New("use: systemctl stop cloudone-vsdc-bridge") }
func restartService() error {
	return exec.Command("systemctl", "restart", "cloudone-vsdc-bridge").Run()
}

func serviceState() (string, error) {
	return "", errors.New("use: systemctl status cloudone-vsdc-bridge")
}
