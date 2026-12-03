Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$projectRoot = Split-Path -Parent $PSScriptRoot
$example = Join-Path $projectRoot '.env.example'
$target = Join-Path $projectRoot '.env'

if (-not (Test-Path -LiteralPath $target)) {
    Copy-Item -LiteralPath $example -Destination $target
}

$content = Get-Content -LiteralPath $target -Raw
$templateLines = Get-Content -LiteralPath $example
foreach ($line in $templateLines) {
    if ($line -notmatch '^([A-Z][A-Z0-9_]*)=') { continue }
    $key = $Matches[1]
    if ($content -notmatch ('(?m)^' + [regex]::Escape($key) + '=')) {
        $content = $content.TrimEnd("`r", "`n") + "`n" + $line + "`n"
    }
}
$keys = @('APP_USER_PASSWORD', 'DB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'DISCOVERY_API_KEY', 'SEARXNG_SECRET', 'SCRAPER_API_TOKEN')
foreach ($key in $keys) {
    $pattern = '(?m)^' + [regex]::Escape($key) + '=$'
    if ($content -match $pattern) {
        $secret = [Convert]::ToHexString([System.Security.Cryptography.RandomNumberGenerator]::GetBytes(24)).ToLowerInvariant()
        $content = [regex]::Replace($content, $pattern, $key + '=' + $secret)
    }
}

[System.IO.File]::WriteAllText($target, $content, [System.Text.UTF8Encoding]::new($false))
Write-Output 'Konfiguracja .env jest gotowa. Hasła i klucze są zapisane lokalnie w .env.'
