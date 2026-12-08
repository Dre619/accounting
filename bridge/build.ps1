# Builds the CloudOne VSDC Bridge for Windows and puts it where the admin
# VSDC page offers it for download (storage/app/private/vsdc-bridge).
#
#   powershell -ExecutionPolicy Bypass -File bridge\build.ps1 [-Version 1.0.0]
param(
    [string]$Version = "1.0.0"
)

$ErrorActionPreference = "Stop"
Push-Location $PSScriptRoot
try {
    go test ./...
    if ($LASTEXITCODE -ne 0) { throw "tests failed" }

    $out = Join-Path $PSScriptRoot "..\storage\app\private\vsdc-bridge"
    New-Item -ItemType Directory -Force $out | Out-Null

    $env:GOOS = "windows"; $env:GOARCH = "amd64"; $env:CGO_ENABLED = "0"
    go build -trimpath -ldflags "-s -w -X main.version=$Version" -o (Join-Path $out "cloudone-vsdc-bridge.exe") .
    if ($LASTEXITCODE -ne 0) { throw "build failed" }

    $env:GOOS = "linux"
    go build -trimpath -ldflags "-s -w -X main.version=$Version" -o (Join-Path $out "cloudone-vsdc-bridge-linux-amd64") .
    if ($LASTEXITCODE -ne 0) { throw "linux build failed" }

    Write-Host "Built CloudOne VSDC Bridge $Version into $out"
}
finally {
    Remove-Item Env:GOOS, Env:GOARCH, Env:CGO_ENABLED -ErrorAction SilentlyContinue
    Pop-Location
}
