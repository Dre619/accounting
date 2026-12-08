<?php

namespace App\Services\Vsdc;

use App\Models\Company;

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

    public function binaryPath(): string
    {
        return (string) config('services.vsdc_bridge.binary');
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
}
