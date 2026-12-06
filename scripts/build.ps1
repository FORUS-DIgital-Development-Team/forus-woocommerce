$ErrorActionPreference = 'Stop'
$projectRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$outputDir = Join-Path $projectRoot 'dist'
New-Item -ItemType Directory -Force -Path $outputDir | Out-Null
$archivePath = Join-Path $outputDir 'forus-woocommerce-v1.1.0.zip'
$paths = @('forus-woocommerce.php', 'README.md', 'CHANGELOG.md', 'LICENSE')
foreach ($dir in @('includes', 'assets', 'docs')) {
    $paths += Get-ChildItem -LiteralPath (Join-Path $projectRoot $dir) -Recurse -File | ForEach-Object { [IO.Path]::GetRelativePath($projectRoot, $_.FullName).Replace('\', '/') }
}
Add-Type -AssemblyName System.IO.Compression
$stream = [IO.File]::Open($archivePath, [IO.FileMode]::Create)
$zip = [IO.Compression.ZipArchive]::new($stream, [IO.Compression.ZipArchiveMode]::Create)
try {
    foreach ($relative in ($paths | Sort-Object)) {
        $entry = $zip.CreateEntry('forus-woocommerce/' + $relative, [IO.Compression.CompressionLevel]::Optimal)
        $entry.LastWriteTime = [DateTimeOffset]::new(2020, 1, 1, 0, 0, 0, [TimeSpan]::Zero)
        $destination = $entry.Open()
        try { $bytes = [IO.File]::ReadAllBytes((Join-Path $projectRoot $relative)); $destination.Write($bytes, 0, $bytes.Length) } finally { $destination.Dispose() }
    }
} finally { $zip.Dispose(); $stream.Dispose() }
$read = [IO.Compression.ZipFile]::OpenRead($archivePath)
try {
    if ($read.Entries.Count -ne $paths.Count) { throw 'Archive entry count mismatch' }
    foreach ($entry in $read.Entries) {
        if (-not $entry.FullName.StartsWith('forus-woocommerce/') -or $entry.FullName.Contains('..') -or $entry.FullName -match '(^|/)(\.git|tests|vendor|node_modules|\.env)(/|$)') { throw 'Unsafe package entry' }
        $original = [IO.File]::ReadAllBytes((Join-Path $projectRoot $entry.FullName.Substring(18)))
        $itemStream = $entry.Open()
        $copy = [IO.MemoryStream]::new()
        try { $itemStream.CopyTo($copy); if ([Convert]::ToBase64String($original) -cne [Convert]::ToBase64String($copy.ToArray())) { throw 'Archive content mismatch' } } finally { $itemStream.Dispose(); $copy.Dispose() }
    }
} finally { $read.Dispose() }
$digest = (Get-FileHash -Algorithm SHA256 -LiteralPath $archivePath).Hash.ToLowerInvariant()
Set-Content -LiteralPath ($archivePath + '.sha256') -Value ($digest + '  forus-woocommerce-v1.1.0.zip') -Encoding utf8
Write-Output ('Validated ' + $paths.Count + ' package files; SHA256 ' + $digest)

# WordPress sites can install identity independently of WooCommerce.
$identityRoot = Join-Path $projectRoot 'wordpress/forus-identity'
$identityArchive = Join-Path $outputDir 'forus-identity-0.2.1.zip'
$files = @('forus-identity.php', 'device-signin.php', 'device-signin.js', 'device-signin.css', 'qr-generator.js')
$stream = [IO.File]::Open($identityArchive, [IO.FileMode]::Create)
try {
    $zip = [IO.Compression.ZipArchive]::new($stream, [IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($name in $files) {
            $entry = $zip.CreateEntry('forus-identity/' + $name)
            $entry.LastWriteTime = [DateTimeOffset]::new(2020,1,1,0,0,0,[TimeSpan]::Zero)
            $file = $entry.Open()
            try { $bytes = [IO.File]::ReadAllBytes((Join-Path $identityRoot $name)); $file.Write($bytes,0,$bytes.Length) } finally { $file.Dispose() }
        }
    } finally { $zip.Dispose() }
} finally { $stream.Dispose() }
$read = [IO.Compression.ZipFile]::OpenRead($identityArchive)
try {
    if ($read.Entries.Count -ne $files.Count) { throw 'Unexpected identity package layout' }
    foreach ($name in $files) {
        $file = $read.GetEntry('forus-identity/' + $name).Open()
        try {
            $actual = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($file))
            if ($actual -cne (Get-FileHash (Join-Path $identityRoot $name)).Hash) { throw 'Identity package content mismatch' }
        } finally { $file.Dispose() }
    }
} finally { $read.Dispose() }
Write-Output "Validated WordPress identity package $identityArchive"
