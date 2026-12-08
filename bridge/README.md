# CloudOne VSDC Bridge

CloudOne Accounting runs in the cloud. A ZRA Smart Invoice VSDC usually runs on the
client's own PC or local network, where the cloud cannot reach it. The bridge is a small
agent installed next to the VSDC that relays requests between the two.

```
CloudOne (cloud)                          Client network
┌──────────────────────┐   HTTPS, out    ┌─────────────────────────┐   HTTP   ┌──────┐
│ vsdc_requests queue  │ ◄────────────── │ cloudone-vsdc-bridge    │ ───────► │ VSDC │
│ /api/vsdc-bridge/*   │   poll, report  │ (Windows service)       │          └──────┘
└──────────────────────┘                 └─────────────────────────┘
```

- It only makes **outgoing** connections, so nothing has to be opened on the router.
- Each company has **its own token**. A bridge can only see and answer its own company's requests.
- The **VSDC address is set on the bridge**, not on the server. The bridge only calls API
  paths under that address, so the server can't use it to reach other machines.
- The bridge passes on the VSDC's **raw answer**. CloudOne reads `resultCd` and decides
  whether the request succeeded, needs retrying or failed.
- **Results are written to disk before they are reported.** If the report doesn't
  arrive (network drop, server down, PC restart), the saved result is delivered later.
  The request isn't sent to the VSDC a second time, so a sale is fiscalised only once.

## Setting up a company (no technical knowledge needed)

1. **CloudOne admin:** go to *Admin → Companies → VSDC* for the company. Set
   **Connection** to *Bridge*, fill in the branch ID and device serial, and save.
   Then either click **Download installer for …** and send the file to the client, or
   let the client download it themselves: the company's owner or an admin finds the same
   button under **ZRA Smart Invoice** in the main menu, once the connection is *Bridge*.
   The installer has your server address and a one-time setup code built in.
   It works once, within 7 days.
2. **On the computer that runs the VSDC**, the client double-clicks
   `CloudOne-VSDC-Bridge-Setup.exe` and clicks **Yes** when Windows asks for permission.
   A setup page opens in their browser:
   1. **Connect.** The code is already filled in, so they just click *Connect*.
   2. **Choose how invoices are handled:**
      - **Log only.** Invoices travel all the way from CloudOne to this PC and are
        written to `logs\vsdc-requests-YYYY-MM-DD.log`. Nothing is sent to ZRA. Start here
        to prove the connection works.
      - **Sandbox.** Invoices are sent to the ZRA test VSDC.
      - **Live.** Invoices are sent to the live VSDC and become real fiscal receipts.

      They enter the VSDC address for Sandbox and/or Live. **Find** looks for a VSDC
      on the usual ports of this PC, and **Test** checks that the address answers.
   3. **Install.** The bridge is installed as the Windows service *CloudOne VSDC Bridge*.
      It runs in the background, starts with Windows even when nobody is logged in, and
      restarts itself if it stops. The page then checks CloudOne, the VSDC and the service.
3. **Back in CloudOne:** within a few seconds the VSDC page shows the bridge as
   *online*, along with its mode. Click **Initialize device**.

**Switching mode later** (for example from Log only to Live): open **CloudOne VSDC
Bridge** from the Start menu or the desktop, choose the new mode, and click *Save
changes*. Invoices that were only logged can be sent again with **Resend logged** on the
ZRA Smart Invoice page (or the admin page), or with *Submit to ZRA* on each invoice.

If the installer was passed on some other way, or the code expired: click **Get a setup
code** on the ZRA Smart Invoice page (or the admin page) and type the code (and the CloudOne address) into the setup page.

Windows may show *"Windows protected your PC"* the first time, because the program
isn't code-signed. Click *More info → Run anyway*. Signing the `.exe` with a
code-signing certificate removes this warning.

## Commands

Double-clicking the program opens the setup page. For IT staff and scripting:

| Command | What it does |
| --- | --- |
| `setup` | Open the setup page. |
| `install --server URL --code XXXX-XXXX [--mode log\|sandbox\|live] [--sandbox-vsdc URL] [--live-vsdc URL]` | Connect with a setup code, save settings, install or upgrade the service, and start it. Flags you leave out keep their saved values. `--token` can be used instead of `--code`. |
| `mode log\|sandbox\|live` | Switch mode and restart the service. With no argument, show the current mode. |
| `test` | Check the connection to CloudOne and the VSDC. |
| `status` | Show the service state, then run `test`. |
| `start` / `stop` | Start or stop the service. |
| `uninstall [--purge]` | Remove the service and shortcuts. `--purge` also deletes settings and logs. It refuses while results are still waiting to reach CloudOne. |
| `run` | Run in the console instead of as a service, for troubleshooting. |
| `version` | Print the version. |

**Upgrading:** run the new version and click *Save changes* on the setup page, or run
`install` again. The saved settings are kept.

## Files

Everything is kept in `C:\ProgramData\CloudOne VSDC Bridge` (on Linux,
`/var/lib/cloudone-vsdc-bridge`). The folder is readable only by SYSTEM and
Administrators, because it holds the token.

- `config.json`: the settings (below). Restart the service after editing it.
- `logs\bridge-YYYY-MM-DD.log`: activity log, kept for 30 days. It doesn't contain invoice contents.
- `logs\vsdc-requests-YYYY-MM-DD.log`: in log-only mode, each request exactly as it would have been sent.
- `outbox\`: VSDC answers that haven't reached CloudOne yet.

```json
{
  "server_url": "https://books.example.com",
  "token": "cvb_…",
  "company": "Shop Ltd",
  "mode": "log",
  "sandbox_vsdc_url": "http://localhost:8080/sandboxvsdc",
  "live_vsdc_url": "http://localhost:8080/vsdc",
  "poll_seconds": 10,
  "max_jobs": 5,
  "vsdc_timeout_seconds": 60,
  "server_timeout_seconds": 30
}
```

`server_url` must use `https://`. Plain `http://` is accepted only for a server on the same machine.

## Troubleshooting

- **"This setup code is wrong or has expired":** each code works once, within 7 days.
  Get a new code (or a new installer) from the admin page.
- **"rejected the bridge token (HTTP 401)":** the bridge was set up again on another
  computer, which disconnects this one. Run the setup on this computer again with a new code.
- **"not set to bridge mode (HTTP 403)":** set the company's connection to *Bridge* in CloudOne.
- **VSDC "Nothing is answering":** check that the VSDC program is running, and check the
  address and port. Open the address in a browser on the same PC to check.
- **Invoices show "Logged by the VSDC bridge, not sent to ZRA":** the bridge is in Log
  only mode. Switch it to Sandbox or Live, then resend.
- **Requests marked failed in CloudOne:** "VSDC returned error [...]" means ZRA rejected
  the data. Fix the invoice (for example, missing ZRA item codes) and submit it again.
  Connection problems are retried automatically with growing waits, for up to 8
  attempts, then marked failed. *Retry failed* on the VSDC page queues them again.

## Server API (for developers)

All calls except `pair` send `Authorization: Bearer <company bridge token>`.

| Call | Body | Answer |
| --- | --- | --- |
| `POST /api/vsdc-bridge/pair` | `{code, hostname}` | `{token, company, tpin, branch_id}`. One-time code, max 10 tries per minute. |
| `GET /api/vsdc-bridge/hello` | — | `{company, tpin, branch_id, initialized, server_time}` |
| `POST /api/vsdc-bridge/poll` | `{agent_version, hostname, mode, vsdc_reachable, max_jobs}` | `{jobs: [{id, endpoint, payload, attempt}], poll_after_seconds}` |
| `POST /api/vsdc-bridge/jobs/{id}/result` | `{http_status, body, error, duration_ms}` or `{logged: true}` | `{status}` |

A poll is also the heartbeat. A leased job that gets no result within 120 seconds is
handed out again. Results can be delivered more than once; a repeat for a job that
already succeeded is acknowledged and ignored.

The per-company installer is the agent `.exe` followed by
`[JSON {server_url, code, company}][JSON length, uint32 little-endian]["CVBSETUP"]`.
Windows ignores bytes after the end of an `.exe`. See
`app/Services/Vsdc/VsdcBridgeInstaller.php` and `bridge/setupdata.go`.

## Building

```
powershell -ExecutionPolicy Bypass -File bridge\build.ps1 -Version 1.0.0
```

This runs the tests and builds `cloudone-vsdc-bridge.exe` (and a Linux binary) into
`storage/app/private/vsdc-bridge/`, where the admin page offers it for download. It needs the Go version in `bridge/go.mod`.
