<?php

namespace App\Services\Vsdc;

use App\Models\Company;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Builds the per-company installer: the bridge agent with its setup details appended,
 * so the person installing it only has to double-click and choose where the VSDC is.
 *
 * Layout (read by bridge/setupdata.go):
 *   [agent .exe][JSON {server_url, code, company}][JSON length: uint32 little-endian]["CVBSETUP"]
 * Windows ignores bytes after the end of an .exe, so the file still runs normally.
 * The setup code works once and expires, so a leaked installer is of no lasting use.
 */
class VsdcBridgeInstaller
{
    public const MAGIC = 'CVBSETUP';

    /**
     * The agent's location. A relative VSDC_BRIDGE_BINARY is taken from the app folder:
     * web requests run from public/, so a bare relative path would only work in artisan.
     */
    public function binaryPath(): string
    {
        $path = (string) config('services.vsdc_bridge.binary');

        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            return $path;
        }

        return base_path($path);
    }

    public function isAvailable(): bool
    {
        return is_file($this->binaryPath());
    }

    public function trailer(Company $company, string $setupCode): string
    {
        $json = json_encode([
            'server_url' => rtrim((string) config('app.url'), '/'),
            'code'       => $setupCode,
            'company'    => $company->name,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $json.pack('V', strlen($json)).self::MAGIC;
    }

    /**
     * The company's installer: the agent with the server address and a fresh one-time
     * setup code built in. Issuing it replaces any unused setup code.
     */
    public function download(Company $company): StreamedResponse
    {
        abort_unless($company->usesVsdcBridge(), 422, 'This company is not set up to use the VSDC bridge.');
        abort_unless($this->isAvailable(), 404, 'The bridge agent has not been built on this server. Run bridge/build.ps1.');

        $path = $this->binaryPath();
        $trailer = $this->trailer($company, $company->issueVsdcBridgeSetupCode());

        return response()->streamDownload(function () use ($path, $trailer) {
            readfile($path);
            echo $trailer;
        }, 'CloudOne-VSDC-Bridge-Setup.exe', [
            'Content-Type'   => 'application/vnd.microsoft.portable-executable',
            'Content-Length' => (string) (filesize($path) + strlen($trailer)),
        ]);
    }
}
