//go:build windows

package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/svc"
	"golang.org/x/sys/windows/svc/mgr"
)

const exeName = "cloudone-vsdc-bridge.exe"

func defaultDataDir() string {
	base := os.Getenv("ProgramData")
	if base == "" {
		base = `C:\ProgramData`
	}
	return filepath.Join(base, "CloudOne VSDC Bridge")
}

func installDir() string {
	base := os.Getenv("ProgramFiles")
	if base == "" {
		base = `C:\Program Files`
	}
	return filepath.Join(base, "CloudOne VSDC Bridge")
}

func isWindowsService() bool {
	ok, err := svc.IsWindowsService()
	return err == nil && ok
}

func requireAdmin() error {
	m, err := mgr.Connect()
	if err != nil {
		return errors.New("this needs administrator rights: right-click Command Prompt or PowerShell, choose \"Run as administrator\", and try again")
	}
	m.Disconnect()
	return nil
}

// secureDir limits the data folder (which holds the token) to SYSTEM and Administrators.
// SIDs are used instead of names so it works on non-English Windows.
func secureDir(dir string) error {
	out, err := exec.Command("icacls", dir, "/inheritance:r",
		"/grant:r", "*S-1-5-18:(OI)(CI)F", // LocalSystem, which the service runs as
		"/grant:r", "*S-1-5-32-544:(OI)(CI)F", // Administrators
	).CombinedOutput()
	if err != nil {
		return fmt.Errorf("%v: %s", err, strings.TrimSpace(string(out)))
	}
	return nil
}

// installService copies this program to Program Files and registers it as an
// automatic service that Windows restarts if it ever stops unexpectedly.
// Running it again upgrades the program and keeps the service.
func installService(dataDir string) error {
	m, err := mgr.Connect()
	if err != nil {
		return err
	}
	defer m.Disconnect()

	target := filepath.Join(installDir(), exeName)
	args := []string{"--data-dir", dataDir}

	s, err := m.OpenService(serviceName)
	exists := err == nil
	if exists {
		defer s.Close()
		fmt.Println("Stopping the running bridge to upgrade it...")
		if err := stopAndWait(s); err != nil {
			return err
		}
	}

	if err := copySelf(target); err != nil {
		return fmt.Errorf("copying program to %s: %w", target, err)
	}
	fmt.Println("Program installed to", target)

	cfg := mgr.Config{
		DisplayName:      serviceDisplayName,
		Description:      serviceDescription,
		StartType:        mgr.StartAutomatic,
		DelayedAutoStart: true, // wait for the network (and the VSDC) to come up after boot
	}

	if exists {
		current, err := s.Config()
		if err != nil {
			return err
		}
		current.DisplayName, current.Description = cfg.DisplayName, cfg.Description
		current.StartType, current.DelayedAutoStart = cfg.StartType, cfg.DelayedAutoStart
		current.BinaryPathName = quoteArgs(append([]string{target}, args...))
		if err := s.UpdateConfig(current); err != nil {
			return fmt.Errorf("updating service: %w", err)
		}
	} else {
		s, err = m.CreateService(serviceName, target, cfg, args...)
		if err != nil {
			return fmt.Errorf("creating service: %w", err)
		}
		defer s.Close()
	}

	// Restart after 10s, 30s, then every 60s if it ever exits; reset the count daily.
	if err := s.SetRecoveryActions([]mgr.RecoveryAction{
		{Type: mgr.ServiceRestart, Delay: 10 * time.Second},
		{Type: mgr.ServiceRestart, Delay: 30 * time.Second},
		{Type: mgr.ServiceRestart, Delay: 60 * time.Second},
	}, uint32((24 * time.Hour).Seconds())); err != nil {
		fmt.Println("warning: could not set automatic restart:", err)
	}

	if err := s.Start(); err != nil {
		return fmt.Errorf("starting service: %w", err)
	}
	fmt.Printf("\n%s is installed and running. It starts automatically with Windows.\nLogs: %s\n",
		serviceDisplayName, filepath.Join(dataDir, "logs"))
	return nil
}

func uninstallService() error {
	m, err := mgr.Connect()
	if err != nil {
		return err
	}
	defer m.Disconnect()

	s, err := m.OpenService(serviceName)
	if err != nil {
		fmt.Println("The bridge service is not installed.")
		return nil
	}
	defer s.Close()

	if err := stopAndWait(s); err != nil {
		return err
	}
	if err := s.Delete(); err != nil {
		return fmt.Errorf("removing service: %w", err)
	}
	fmt.Println("Service removed.")

	// The program can't delete itself while running from Program Files; ignore that case.
	if self, _ := os.Executable(); !strings.EqualFold(filepath.Dir(self), installDir()) {
		_ = os.RemoveAll(installDir())
	} else {
		fmt.Println("You can now delete", installDir())
	}
	return nil
}

func installedExePath() string { return filepath.Join(installDir(), exeName) }

func serviceInstalled() bool {
	m, err := mgr.Connect()
	if err != nil {
		return false
	}
	defer m.Disconnect()
	s, err := m.OpenService(serviceName)
	if err != nil {
		return false
	}
	s.Close()
	return true
}

func restartService() error {
	return withService(func(s *mgr.Service) error {
		if err := stopAndWait(s); err != nil {
			return err
		}
		return s.Start()
	})
}

// ensureElevated relaunches the program with administrator rights (the Windows
// "Do you want to allow this app…" prompt) unless it already has them.
// It returns true when a new elevated copy was started and this one should exit.
func ensureElevated() (bool, error) {
	if windows.GetCurrentProcessToken().IsElevated() {
		return false, nil
	}
	exe, err := os.Executable()
	if err != nil {
		return false, err
	}
	verb, _ := windows.UTF16PtrFromString("runas")
	file, _ := windows.UTF16PtrFromString(exe)
	args, _ := windows.UTF16PtrFromString(quoteArgs(os.Args[1:]))
	cwd, _ := windows.UTF16PtrFromString(filepath.Dir(exe))
	if err := windows.ShellExecute(0, verb, file, args, cwd, windows.SW_NORMAL); err != nil {
		return false, errors.New("the bridge needs administrator permission to install. Run it again and click \"Yes\" when Windows asks")
	}
	return true, nil
}

func openBrowser(url string) error {
	return exec.Command("rundll32", "url.dll,FileProtocolHandler", url).Start()
}

// shortcutPaths are the Start menu and desktop shortcuts to the settings page, for all users.
func shortcutPaths() []string {
	programData := os.Getenv("ProgramData")
	public := os.Getenv("PUBLIC")
	var paths []string
	if programData != "" {
		paths = append(paths, filepath.Join(programData, `Microsoft\Windows\Start Menu\Programs`, serviceDisplayName+".lnk"))
	}
	if public != "" {
		paths = append(paths, filepath.Join(public, "Desktop", serviceDisplayName+".lnk"))
	}
	return paths
}

// createShortcuts adds "CloudOne VSDC Bridge" to the Start menu and desktop, opening the
// settings page, so the mode can be changed later without a command prompt.
func createShortcuts(target string) error {
	quote := func(s string) string { return "'" + strings.ReplaceAll(s, "'", "''") + "'" }
	var script strings.Builder
	script.WriteString("$sh = New-Object -ComObject WScript.Shell;")
	for _, lnk := range shortcutPaths() {
		fmt.Fprintf(&script, "$s = $sh.CreateShortcut(%s); $s.TargetPath = %s; $s.Description = %s; $s.Save();",
			quote(lnk), quote(target), quote("Settings and status for the CloudOne VSDC Bridge"))
	}
	return exec.Command("powershell", "-NoProfile", "-NonInteractive", "-Command", script.String()).Run()
}

func removeShortcuts() error {
	for _, lnk := range shortcutPaths() {
		_ = os.Remove(lnk)
	}
	return nil
}

func startService() error {
	return withService(func(s *mgr.Service) error {
		if err := s.Start(); err != nil {
			return err
		}
		fmt.Println("Started.")
		return nil
	})
}

func stopService() error {
	return withService(func(s *mgr.Service) error {
		if err := stopAndWait(s); err != nil {
			return err
		}
		fmt.Println("Stopped.")
		return nil
	})
}

func serviceState() (string, error) {
	var state string
	err := withService(func(s *mgr.Service) error {
		st, err := s.Query()
		if err != nil {
			return err
		}
		state = map[svc.State]string{
			svc.Stopped: "stopped", svc.StartPending: "starting", svc.StopPending: "stopping",
			svc.Running: "running", svc.Paused: "paused",
		}[st.State]
		if state == "" {
			state = fmt.Sprintf("state %d", st.State)
		}
		return nil
	})
	return state, err
}

func withService(fn func(*mgr.Service) error) error {
	m, err := mgr.Connect()
	if err != nil {
		return errors.New("this needs administrator rights (Run as administrator)")
	}
	defer m.Disconnect()
	s, err := m.OpenService(serviceName)
	if err != nil {
		return errors.New("the bridge service is not installed; run `cloudone-vsdc-bridge install` first")
	}
	defer s.Close()
	return fn(s)
}

func stopAndWait(s *mgr.Service) error {
	st, err := s.Query()
	if err != nil {
		return err
	}
	if st.State == svc.Stopped {
		return nil
	}
	if _, err := s.Control(svc.Stop); err != nil && !errors.Is(err, windows.ERROR_SERVICE_NOT_ACTIVE) {
		return fmt.Errorf("stopping service: %w", err)
	}
	for deadline := time.Now().Add(60 * time.Second); time.Now().Before(deadline); time.Sleep(300 * time.Millisecond) {
		if st, err = s.Query(); err != nil || st.State == svc.Stopped {
			return err
		}
	}
	return errors.New("the service did not stop within 60 seconds")
}

func copySelf(target string) error {
	self, err := os.Executable()
	if err != nil {
		return err
	}
	if same, _ := filepath.Abs(self); strings.EqualFold(same, target) {
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
		return err
	}
	src, err := os.Open(self)
	if err != nil {
		return err
	}
	defer src.Close()

	tmp := target + ".new"
	dst, err := os.Create(tmp)
	if err != nil {
		return err
	}
	if _, err := io.Copy(dst, src); err != nil {
		dst.Close()
		return err
	}
	if err := dst.Close(); err != nil {
		return err
	}
	return os.Rename(tmp, target)
}

func quoteArgs(args []string) string {
	quoted := make([]string, len(args))
	for i, a := range args {
		quoted[i] = windows.EscapeArg(a)
	}
	return strings.Join(quoted, " ")
}

// ── Running under the Service Control Manager ───────────────────────────────

type bridgeService struct {
	dataDir string
}

func runAsService() error {
	dataDir := defaultDataDir()
	for i, a := range os.Args {
		if a == "--data-dir" && i+1 < len(os.Args) {
			dataDir = os.Args[i+1]
		}
	}
	return svc.Run(serviceName, &bridgeService{dataDir: dataDir})
}

func (b *bridgeService) Execute(_ []string, requests <-chan svc.ChangeRequest, status chan<- svc.Status) (bool, uint32) {
	status <- svc.Status{State: svc.StartPending}

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	done := make(chan error, 1)
	go func() { done <- runAgent(ctx, b.dataDir, nil) }()

	status <- svc.Status{State: svc.Running, Accepts: svc.AcceptStop | svc.AcceptShutdown}

	for {
		select {
		case err := <-done:
			// The agent only returns by itself when it cannot start (e.g. bad config).
			// A non-zero exit code lets Windows' recovery actions restart it later.
			if err != nil {
				return true, 1
			}
			return false, 0
		case c := <-requests:
			switch c.Cmd {
			case svc.Interrogate:
				status <- c.CurrentStatus
			case svc.Stop, svc.Shutdown:
				status <- svc.Status{State: svc.StopPending}
				cancel()
				select {
				case <-done:
				case <-time.After(20 * time.Second):
				}
				return false, 0
			}
		}
	}
}
