// Command cloudone-vsdc-bridge connects CloudOne Accounting to a ZRA Smart Invoice
// VSDC on the client's own network.
//
// CloudOne runs in the cloud and cannot reach a VSDC on a shop or office LAN. This
// agent runs on a PC next to the VSDC, asks CloudOne for invoices and bills waiting to
// be fiscalised, sends them to the VSDC and reports the VSDC's answers back. It only
// makes outgoing HTTPS connections, so no ports need opening on the router.
//
// Double-click it (no arguments) to open the setup page. Command-line use:
//
//	cloudone-vsdc-bridge install --server URL --code SETUP-CODE [--mode log|sandbox|live] [--vsdc URL]
//	cloudone-vsdc-bridge mode log|sandbox|live
//	cloudone-vsdc-bridge setup | test | status | start | stop | uninstall [--purge] | run | version
package main

import (
	"bufio"
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"log"
	"os"
	"os/signal"
	"path/filepath"
	"runtime"
	"syscall"
	"time"
)

// version is set at build time: go build -ldflags "-X main.version=1.0.0".
var version = "dev"

const (
	serviceName        = "CloudOneVsdcBridge"
	serviceDisplayName = "CloudOne VSDC Bridge"
	serviceDescription = "Relays ZRA Smart Invoice requests between CloudOne Accounting and the VSDC on this network."
)

func main() {
	if isWindowsService() {
		if err := runAsService(); err != nil {
			os.Exit(1)
		}
		return
	}

	args := os.Args[1:]
	if len(args) == 0 {
		if runtime.GOOS != "windows" {
			usage(os.Stdout)
			return
		}
		// Double-clicked: open the setup page, and keep the window open on errors
		// so a non-technical person can read them.
		if err := runSetupWizard(defaultDataDir()); err != nil {
			fmt.Fprintln(os.Stderr, "\nSetup could not start:", err)
			fmt.Fprintln(os.Stderr, "\nPress Enter to close this window.")
			_, _ = bufio.NewReader(os.Stdin).ReadString('\n')
			os.Exit(1)
		}
		return
	}

	var err error
	switch args[0] {
	case "setup":
		err = cmdSetup(args[1:])
	case "install":
		err = cmdInstall(args[1:])
	case "mode":
		err = cmdMode(args[1:])
	case "uninstall":
		err = cmdUninstall(args[1:])
	case "start":
		err = startService()
	case "stop":
		err = stopService()
	case "status":
		err = cmdStatus(args[1:])
	case "test":
		err = cmdTest(args[1:])
	case "run":
		err = cmdRun(args[1:])
	case "version", "--version", "-v":
		fmt.Println("cloudone-vsdc-bridge", version)
	case "help", "--help", "-h":
		usage(os.Stdout)
	default:
		usage(os.Stderr)
		err = fmt.Errorf("unknown command %q", args[0])
	}

	if err != nil {
		fmt.Fprintln(os.Stderr, "error:", err)
		os.Exit(1)
	}
}

func usage(w io.Writer) {
	fmt.Fprintf(w, `CloudOne VSDC Bridge %s

Double-click the program to open the setup page in your browser. Or:

  cloudone-vsdc-bridge setup      Open the setup page.
  cloudone-vsdc-bridge install --server URL --code SETUP-CODE [--mode log|sandbox|live]
                               [--sandbox-vsdc URL] [--live-vsdc URL]
        Connect to CloudOne with a setup code, install the bridge as a service
        that starts with the computer, and start it. Run again to change settings
        or upgrade (flags you leave out keep their saved values).
  cloudone-vsdc-bridge mode log|sandbox|live
        Switch mode and restart the service. log writes requests to a log file
        instead of sending them to the VSDC.
  cloudone-vsdc-bridge test       Check the connection to CloudOne and the VSDC.
  cloudone-vsdc-bridge status     Show whether the service is running, then test.
  cloudone-vsdc-bridge start | stop
  cloudone-vsdc-bridge uninstall [--purge]
        Remove the service. --purge also deletes settings, logs and saved results.
  cloudone-vsdc-bridge run        Run in this window instead of as a service (Ctrl+C stops).
  cloudone-vsdc-bridge version

Settings and logs are kept in %s
`, version, defaultDataDir())
}

// dataDirFlag adds --data-dir to a command.
func dataDirFlag(fs *flag.FlagSet) *string {
	return fs.String("data-dir", defaultDataDir(), "folder for config.json, logs and saved results")
}

func configPath(dataDir string) string { return filepath.Join(dataDir, "config.json") }

func cmdSetup(args []string) error {
	fs := flag.NewFlagSet("setup", flag.ExitOnError)
	dataDir := dataDirFlag(fs)
	_ = fs.Parse(args)
	return runSetupWizard(*dataDir)
}

func cmdInstall(args []string) error {
	fs := flag.NewFlagSet("install", flag.ExitOnError)
	server := fs.String("server", "", "CloudOne Accounting address, e.g. https://books.example.com")
	code := fs.String("code", "", "one-time setup code from Admin → Companies → VSDC")
	token := fs.String("token", "", "bridge token (instead of --code)")
	mode := fs.String("mode", "", "log (default), sandbox or live")
	sandboxURL := fs.String("sandbox-vsdc", "", "sandbox VSDC address as seen from this PC")
	liveURL := fs.String("live-vsdc", "", "live VSDC address as seen from this PC")
	vsdcURL := fs.String("vsdc", "", "VSDC address for the chosen mode (sandbox address in sandbox mode, otherwise live)")
	skipCheck := fs.Bool("skip-check", false, "install even if CloudOne cannot be reached right now")
	dataDir := dataDirFlag(fs)
	_ = fs.Parse(args)

	if err := requireAdmin(); err != nil {
		return err
	}

	// Start from the saved settings so a reinstall/upgrade needs no flags.
	cfg, _ := ReadConfig(configPath(*dataDir))
	if *server != "" {
		cfg.ServerURL = *server
	}
	if *token != "" {
		cfg.Token = *token
	}
	if *mode != "" {
		cfg.Mode = *mode
	}
	if *sandboxURL != "" {
		cfg.SandboxVSDCURL = *sandboxURL
	}
	if *liveURL != "" {
		cfg.LiveVSDCURL = *liveURL
	}
	if *vsdcURL != "" {
		if cfg.withDefaults().Mode == ModeSandbox {
			cfg.SandboxVSDCURL = *vsdcURL
		} else {
			cfg.LiveVSDCURL = *vsdcURL
		}
	}
	cfg = cfg.withDefaults()

	if *code != "" {
		if err := validateServerURL(cfg.ServerURL); err != nil {
			return err
		}
		hostname, _ := os.Hostname()
		ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
		defer cancel()
		res, err := NewPlatform(cfg, version).Pair(ctx, *code, hostname)
		if err != nil {
			return fmt.Errorf("connecting to CloudOne: %w", err)
		}
		cfg.Token, cfg.Company = res.Token, res.Company
		fmt.Printf("Connected to CloudOne for %s.\n", res.Company)
	}

	if err := cfg.Validate(); err != nil {
		return fmt.Errorf("%w\n\nExample:\n  cloudone-vsdc-bridge install --server https://books.example.com --code K7QF-29XM --mode log", err)
	}

	if !*skipCheck {
		if err := checkSettings(cfg, os.Stdout); err != nil {
			if IsAuthError(err) {
				return err
			}
			fmt.Printf("\nwarning: %v\nInstalling anyway; the service will keep retrying.\n\n", err)
		}
	}

	if err := os.MkdirAll(*dataDir, 0o700); err != nil {
		return err
	}
	if err := secureDir(*dataDir); err != nil {
		fmt.Printf("warning: could not restrict access to %s: %v\n", *dataDir, err)
	}
	if err := SaveConfig(configPath(*dataDir), cfg); err != nil {
		return fmt.Errorf("saving settings: %w", err)
	}
	fmt.Println("Settings saved to", configPath(*dataDir))

	if err := installService(*dataDir); err != nil {
		return err
	}
	_ = createShortcuts(installedExePath())
	fmt.Println("Mode:", ModeLabel(cfg.Mode))
	return nil
}

func cmdMode(args []string) error {
	fs := flag.NewFlagSet("mode", flag.ExitOnError)
	dataDir := dataDirFlag(fs)
	_ = fs.Parse(args)

	cfg, err := ReadConfig(configPath(*dataDir))
	if err != nil {
		return err
	}
	if fs.NArg() == 0 {
		fmt.Println("Mode:", ModeLabel(cfg.Mode))
		return nil
	}
	if err := requireAdmin(); err != nil {
		return err
	}
	cfg.Mode = fs.Arg(0)
	cfg = cfg.withDefaults()
	if err := cfg.Validate(); err != nil {
		return err
	}
	if err := SaveConfig(configPath(*dataDir), cfg); err != nil {
		return err
	}
	if serviceInstalled() {
		if err := restartService(); err != nil {
			return fmt.Errorf("mode saved, but the service did not restart: %w", err)
		}
	}
	fmt.Println("Mode is now:", ModeLabel(cfg.Mode))
	return nil
}

func cmdUninstall(args []string) error {
	fs := flag.NewFlagSet("uninstall", flag.ExitOnError)
	purge := fs.Bool("purge", false, "also delete settings, logs and saved results")
	dataDir := dataDirFlag(fs)
	_ = fs.Parse(args)

	if err := requireAdmin(); err != nil {
		return err
	}
	if err := uninstallService(); err != nil {
		return err
	}
	_ = removeShortcuts()
	if *purge {
		if pending, _ := countPending(*dataDir); pending > 0 {
			return fmt.Errorf("service removed, but %d VSDC result(s) have not reached CloudOne yet; not deleting %s", pending, *dataDir)
		}
		if err := os.RemoveAll(*dataDir); err != nil {
			return err
		}
		fmt.Println("Deleted", *dataDir)
	}
	return nil
}

func cmdStatus(args []string) error {
	state, err := serviceState()
	if err != nil {
		fmt.Println("Service:", err)
	} else {
		fmt.Println("Service:", state)
	}
	return cmdTest(args)
}

func cmdTest(args []string) error {
	fs := flag.NewFlagSet("test", flag.ExitOnError)
	dataDir := dataDirFlag(fs)
	_ = fs.Parse(args)

	cfg, err := LoadConfig(configPath(*dataDir))
	if err != nil {
		return err
	}
	fmt.Println("Mode:     ", ModeLabel(cfg.Mode))
	if n, _ := countPending(*dataDir); n > 0 {
		fmt.Printf("Results waiting to be delivered to CloudOne: %d\n", n)
	}
	return checkSettings(cfg, os.Stdout)
}

// checkSettings verifies the token with CloudOne and that the VSDC address answers.
func checkSettings(cfg Config, out io.Writer) error {
	ctx := context.Background()

	fmt.Fprintf(out, "CloudOne   %s ... ", cfg.ServerURL)
	hello, err := NewPlatform(cfg, version).Hello(ctx)
	if err != nil {
		fmt.Fprintln(out, "FAILED")
		return err
	}
	fmt.Fprintf(out, "OK (%s, TPIN %s, branch %s)\n", hello.Company, hello.TPIN, hello.BranchID)

	if u := cfg.ProbeVSDCURL(); u != "" {
		fmt.Fprintf(out, "VSDC       %s ... ", u)
		if !NewVSDC(u, cfg.VSDCTimeout()).Reachable(ctx) {
			fmt.Fprintln(out, "NOT REACHABLE")
			if cfg.Mode != ModeLog {
				return errors.New("nothing is answering at the VSDC address; check the VSDC is running and the address is right")
			}
		} else {
			fmt.Fprintln(out, "OK")
		}
	} else {
		fmt.Fprintln(out, "VSDC       no address set (log-only mode)")
	}

	if !hello.Initialized {
		fmt.Fprintln(out, "\nNext: initialize the device in CloudOne (Admin → Companies → VSDC).")
	}
	return nil
}

// cmdRun runs the agent in the foreground, logging to the console and the log file.
func cmdRun(args []string) error {
	fs := flag.NewFlagSet("run", flag.ExitOnError)
	dataDir := dataDirFlag(fs)
	_ = fs.Parse(args)

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	return runAgent(ctx, *dataDir, os.Stdout)
}

// runAgent is shared by `run` and the Windows service.
func runAgent(ctx context.Context, dataDir string, console io.Writer) error {
	logDir := filepath.Join(dataDir, "logs")
	logs, err := NewDailyLog(logDir, 30)
	if err != nil {
		return err
	}
	defer logs.Close()

	var out io.Writer = logs
	if console != nil {
		out = io.MultiWriter(console, logs)
	}
	logger := log.New(out, "", log.LstdFlags)

	cfg, err := LoadConfig(configPath(dataDir))
	if err != nil {
		logger.Print(err)
		return err
	}
	outbox, err := NewOutbox(filepath.Join(dataDir, "outbox"))
	if err != nil {
		logger.Print(err)
		return err
	}
	hostname, _ := os.Hostname()

	NewAgent(cfg, outbox, NewRequestLog(logDir), logger, hostname).Run(ctx)
	return nil
}

func countPending(dataDir string) (int, error) {
	if _, err := os.Stat(filepath.Join(dataDir, "outbox")); err != nil {
		return 0, nil
	}
	outbox, err := NewOutbox(filepath.Join(dataDir, "outbox"))
	if err != nil {
		return 0, err
	}
	pending, err := outbox.Pending()
	return len(pending), err
}
