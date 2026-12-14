[CmdletBinding()]
param(
    [ValidateSet('Both', 'Nas', 'Staging')][string] $Target = 'Both',
    [ValidateSet('Check', 'Deploy', 'Resume', 'PrepareCatalog')][string] $Mode = 'Check',
    [switch] $Publish,
    [switch] $PrepareOrderStatusAudit,
    [switch] $PrepareCatalogProcessing,
    [switch] $PrepareAdminColumnPresets,
    [switch] $PrepareCatalogDeletionGuards,
    [switch] $PrepareErpOrderApi,
    [switch] $PrepareOrderReferenceNumbers,
    [switch] $PreparePartnerAddressGrants,
    [string] $RunId
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$releaseRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$releaseTemplate = Get-Content -Raw -Encoding utf8 -LiteralPath (Join-Path $PSScriptRoot 'preorder-release.php')
$catalogLibrary = [Convert]::ToBase64String([IO.File]::ReadAllBytes((Join-Path $PSScriptRoot 'catalog-runtime.php')))
$releaseTargets = if ($Target -eq 'Both') { @('Nas', 'Staging') } else { @($Target) }
$releaseBranches = @{ Nas = 'feature/pricing-module'; Staging = 'release/pricing-staging-20261029' }

function Invoke-ReleaseGit {
    param([string[]] $Arguments)
    $output = @(& git -C $releaseRoot @Arguments)
    if ($LASTEXITCODE -ne 0) { throw ('Git failed: ' + ($Arguments -join ' ')) }
    return ($output -join [Environment]::NewLine).Trim()
}

function Assert-ReleasePaths {
    param([string[]] $Paths)
    foreach ($path in $Paths) {
        if ($PrepareOrderStatusAudit -and $path -ceq 'database/migrations/2026_11_26_090000_create_order_status_logs_table.php') { continue }
        if ($PrepareCatalogProcessing -and $path -ceq 'database/migrations/2026_11_30_100000_create_catalog_processing_tables.php') { continue }
        if ($PrepareAdminColumnPresets -and $path -ceq 'database/migrations/2026_12_03_100000_create_admin_column_presets_table.php') { continue }
        if ($PrepareCatalogDeletionGuards -and $path -ceq 'database/migrations/2026_12_03_120000_protect_ordered_and_partner_visible_catalog_items.php') { continue }
        if ($PrepareErpOrderApi -and $path -ceq 'database/migrations/2026_12_08_100000_create_erp_order_api_tables.php') { continue }
        if ($PrepareOrderReferenceNumbers -and $path -ceq 'database/migrations/2026_12_14_100000_limit_order_references_and_assign_partner_numbers.php') { continue }
        if ($PreparePartnerAddressGrants -and $path -ceq 'database/migrations/2026_12_14_150000_create_partner_user_address_grants_table.php') { continue }
        if ($path -match '^(?:\.env(?:$|\.)|public/(?:\.htaccess|error_log)$|composer\.(?:json|lock)$|package(?:-lock)?\.json$|yarn\.lock$|pnpm-lock\.|vite\.config\.|resources/(?:js|css)/|database/migrations/|infrastructure/(?:docker/|compose\.|docker-compose)|docker-compose|\.github/workflows/|\.gitmodules$|\.codex/|\.agents/)') {
            throw "Separate schema/build/dependency/configuration preparation required: $path. No maintenance has started."
        }
    }
}

function Invoke-ReleaseRemote {
    param(
        [ValidateSet('Nas', 'Staging')][string] $Environment,
        [ValidateSet('inspect', 'backup', 'deploy', 'verify', 'health', 'catalog-runtime')][string] $Operation,
        [string] $Baseline
    )
    if ($Baseline -notmatch '^[a-f0-9]{40}$') { throw 'Invalid remote baseline' }
    $code = $releaseTemplate.Replace('__TARGET__', $Environment).Replace('__MODE__', $Operation).
        Replace('__COMMIT__', $releaseCommit).Replace('__BASE_COMMIT__', $Baseline).Replace('__RUN_ID__', $RunId).
        Replace('__PREPARE_ORDER_STATUS_AUDIT__', $(if ($PrepareOrderStatusAudit) { '1' } else { '0' })).
        Replace('__PREPARE_CATALOG_PROCESSING__', $(if ($PrepareCatalogProcessing) { '1' } else { '0' })).
        Replace('__PREPARE_ADMIN_COLUMN_PRESETS__', $(if ($PrepareAdminColumnPresets) { '1' } else { '0' })).
        Replace('__PREPARE_CATALOG_DELETION_GUARDS__', $(if ($PrepareCatalogDeletionGuards) { '1' } else { '0' })).
        Replace('__PREPARE_ERP_ORDER_API__', $(if ($PrepareErpOrderApi) { '1' } else { '0' })).
        Replace('__PREPARE_ORDER_REFERENCE_NUMBERS__', $(if ($PrepareOrderReferenceNumbers) { '1' } else { '0' })).
        Replace('__PREPARE_PARTNER_ADDRESS_GRANTS__', $(if ($PreparePartnerAddressGrants) { '1' } else { '0' })).
        Replace('__CATALOG_RUNTIME_LIBRARY__', $catalogLibrary)
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($code))
    $evaluation = "eval(substr(base64_decode('$encoded'), 5));"
    $remoteCommand = if ($Environment -eq 'Nas') {
        'sudo -n /usr/local/sbin/preorder-admin artisan tinker --execute="' + $evaluation + '"' + [char]10
    } else {
        '/opt/alt/php83/usr/bin/php -d memory_limit=512M -r "' + $evaluation + '"' + [char]10
    }
    if ($Operation -eq 'inspect') {
        $hostProbe = @'
printf '__PREORDER_HOST_DOCKER_WRITABLE__='; if test -w /var/run/docker.sock; then echo yes; else echo no; fi
printf '__PREORDER_HOST_CRONTAB__='; command -v crontab || printf '\n'
printf '__PREORDER_HOST_SCHEDULER__='; if test -r /etc/crontab; then grep -c 'preorder.*schedule:run' /etc/crontab || true; else echo unreadable; fi
'@
        $remoteCommand = $hostProbe + [char]10 + $remoteCommand
    }
    $sshConfig = Join-Path ([Environment]::GetFolderPath('UserProfile')) '.ssh/config'
    if (-not (Test-Path -LiteralPath $sshConfig -PathType Leaf)) { throw 'The existing pinned SSH configuration is required' }
    $endpoint = if ($Environment -eq 'Nas') { 'ds.szeganet.hu' } else { 'cpanel-szeganet' }
    $port = if ($Environment -eq 'Nas') { 500 } else { 22 }
    $hostOptions = if ($Environment -eq 'Staging') { ' -o HostName=we021.tarhely.com -o HostKeyAlias=szeganet.hu' } else { '' }
    $start = New-Object System.Diagnostics.ProcessStartInfo
    $start.FileName = (Get-Command ssh.exe -ErrorAction Stop).Source
    $start.Arguments = '-F "' + $sshConfig + '" -T -p ' + $port + ' -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=yes -o ServerAliveInterval=15 -o ServerAliveCountMax=3' + $hostOptions + ' ' + $endpoint + ' sh -s'
    $start.UseShellExecute = $false
    $start.CreateNoWindow = $true
    $start.RedirectStandardInput = $true
    $start.RedirectStandardOutput = $true
    $start.RedirectStandardError = $true
    $process = New-Object System.Diagnostics.Process
    $process.StartInfo = $start
    try {
        $null = $process.Start()
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        $bytes = [Text.Encoding]::UTF8.GetBytes($remoteCommand.Replace([string][char]13, ''))
        $process.StandardInput.BaseStream.Write($bytes, 0, $bytes.Length)
        $process.StandardInput.Close()
        $process.WaitForExit()
        $out = $stdout.GetAwaiter().GetResult()
        $err = $stderr.GetAwaiter().GetResult()
        if ($process.ExitCode -ne 0) { throw "Remote $Environment / $Operation failed: $($err.Trim())" }
        $json = @($out -split '\r?\n' | Where-Object { $_ -match '^\{.*\}$' } | Select-Object -Last 1)
        if ($json.Count -ne 1) { throw "Missing structured result: $Environment / $Operation" }
        Write-Host $json[0]
        $result = $json[0] | ConvertFrom-Json
        if ($Operation -eq 'inspect') {
            $hostFacts = @{}
            foreach ($line in ($out -split '\r?\n')) {
                if ($line -match '^__PREORDER_HOST_([A-Z_]+)__=(.*)$') { $hostFacts[$Matches[1]] = $Matches[2] }
            }
            $result | Add-Member -NotePropertyName host_capabilities -NotePropertyValue $hostFacts
            Write-Host ('Host capabilities: ' + ($hostFacts | ConvertTo-Json -Compress))
        }
        return $result
    } finally { $process.Dispose() }
}

$releaseMutex = New-Object System.Threading.Mutex($false, 'Local\PreorderNasStagingDeployment')
$releaseHasLock = $false
try {
    $releaseHasLock = $releaseMutex.WaitOne(0)
    if (-not $releaseHasLock) { throw 'Another NAS/staging deployment command is running' }
    if ($Publish -and $Mode -ne 'Deploy') { throw '-Publish is only valid with -Mode Deploy' }
    if ($Mode -eq 'PrepareCatalog' -and -not $PrepareCatalogProcessing) { throw 'PrepareCatalog requires -PrepareCatalogProcessing' }
    if (@($PrepareOrderStatusAudit, $PrepareCatalogProcessing, $PrepareAdminColumnPresets, $PrepareCatalogDeletionGuards, $PrepareErpOrderApi, $PrepareOrderReferenceNumbers, $PreparePartnerAddressGrants).Where({ $_ }).Count -gt 1) { throw 'Only one specifically reviewed schema preparation may be selected' }
    if ($Mode -eq 'Resume' -and -not $RunId) { throw 'Resume requires the RunId printed by the interrupted deployment' }
    if (-not $RunId) { $RunId = [DateTime]::UtcNow.ToString('yyyyMMddTHHmmssZ') + '-' + [Guid]::NewGuid().ToString('N').Substring(0, 12) }
    if ($RunId -notmatch '^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$') { throw 'Invalid RunId' }
    $releaseCommit = Invoke-ReleaseGit -Arguments @('rev-parse', 'HEAD')
    if ($releaseCommit -notmatch '^[a-f0-9]{40}$') { throw 'Invalid local HEAD' }
    if ((Invoke-ReleaseGit -Arguments @('branch', '--show-current')) -ne 'feature/pricing-module') { throw 'Run this command from the feature/pricing-module worktree' }
    $origin = Invoke-ReleaseGit -Arguments @('remote', 'get-url', 'origin')
    if ($origin -notmatch '^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)szentkatg/preorder(?:\.git)?/?$') { throw 'Unexpected Git repository' }
    $dirty = Invoke-ReleaseGit -Arguments @('status', '--porcelain', '--untracked-files=all')
    if ($dirty -and $Mode -in @('Deploy','PrepareCatalog')) { throw 'Commit the reviewed local changes first. This command never creates a commit or discards files.' }
    if ($dirty -and $Mode -eq 'Check') { Write-Warning 'Local changes exist. Check describes committed HEAD only; nothing will be deployed.' }
    if ($PrepareOrderStatusAudit) {
        $migrationText = [IO.File]::ReadAllText((Join-Path $releaseRoot 'database/migrations/2026_11_26_090000_create_order_status_logs_table.php')).Replace("`r`n", "`n")
        $migrationHasher = [Security.Cryptography.SHA256]::Create()
        try { $migrationHash = [BitConverter]::ToString($migrationHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($migrationText))).Replace('-', '').ToLowerInvariant() }
        finally { $migrationHasher.Dispose() }
        if ($migrationHash -ne 'b315e15326a85730fdd853efa9adb6c58c0fee1cbfdc89cc12e6e783d7b2c168') { throw 'The reviewed audit migration content changed; no maintenance has started.' }
    }
    if ($PrepareCatalogProcessing) {
        $migrationText = [IO.File]::ReadAllText((Join-Path $releaseRoot 'database/migrations/2026_11_30_100000_create_catalog_processing_tables.php')).Replace("`r`n", "`n")
        $migrationHasher = [Security.Cryptography.SHA256]::Create()
        try { $migrationHash = [BitConverter]::ToString($migrationHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($migrationText))).Replace('-', '').ToLowerInvariant() }
        finally { $migrationHasher.Dispose() }
        if ($migrationHash -ne 'd6725284bb9413f8ba31bbc22d896a9c5f63ee590a6d1531f1c42b00525c528c') { throw 'The reviewed catalogue migration changed; no maintenance has started.' }
    }
    if ($PrepareAdminColumnPresets) {
        $migrationText = [IO.File]::ReadAllText((Join-Path $releaseRoot 'database/migrations/2026_12_03_100000_create_admin_column_presets_table.php')).Replace("`r`n", "`n")
        $migrationHasher = [Security.Cryptography.SHA256]::Create()
        try { $migrationHash = [BitConverter]::ToString($migrationHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($migrationText))).Replace('-', '').ToLowerInvariant() }
        finally { $migrationHasher.Dispose() }
        if ($migrationHash -ne '30cb211d924224c1caaad543e60aba056280f2810588abd1d5c6a01a786fdbea') { throw 'The reviewed column preset migration changed; no maintenance has started.' }
    }
    if ($PrepareCatalogDeletionGuards) {
        $migrationText = [IO.File]::ReadAllText((Join-Path $releaseRoot 'database/migrations/2026_12_03_120000_protect_ordered_and_partner_visible_catalog_items.php')).Replace("`r`n", "`n")
        $migrationHasher = [Security.Cryptography.SHA256]::Create()
        try { $migrationHash = [BitConverter]::ToString($migrationHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($migrationText))).Replace('-', '').ToLowerInvariant() }
        finally { $migrationHasher.Dispose() }
        if ($migrationHash -ne 'df4e8c409240e55d05ea4f2e79bbaf1a3a3d7a29bc7e67b3e1bf272f1cd4f87b') { throw 'The reviewed catalog deletion migration changed; no maintenance has started.' }
    }
    if ($PrepareErpOrderApi) {
        $migrationText = [IO.File]::ReadAllText((Join-Path $releaseRoot 'database/migrations/2026_12_08_100000_create_erp_order_api_tables.php')).Replace("`r`n", "`n")
        $migrationHasher = [Security.Cryptography.SHA256]::Create()
        try { $migrationHash = [BitConverter]::ToString($migrationHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($migrationText))).Replace('-', '').ToLowerInvariant() }
        finally { $migrationHasher.Dispose() }
        if ($migrationHash -ne '5aaf5f67972f4ad2424224a312b8722869efd3947d000c41bc6f30135b475646') { throw 'The reviewed ERP order API migration changed; no maintenance has started.' }
    }
    if ($PrepareOrderReferenceNumbers) {
        $referenceSources = @{
            'database/migrations/2026_12_14_100000_limit_order_references_and_assign_partner_numbers.php' = '58e36affa5f33f44303b371686b91599c73d09148af150740936de325099f067'
            'app/Services/Orders/OrderReferenceNumbers.php' = '731c9ec086aed804a060d525c0edb45a41c4aeded9244b2b0faca18aa62d4a20'
        }
        foreach ($referencePath in $referenceSources.Keys) {
            $referenceText = [IO.File]::ReadAllText((Join-Path $releaseRoot $referencePath)).Replace("`r`n", "`n")
            $referenceHasher = [Security.Cryptography.SHA256]::Create()
            try { $referenceHash = [BitConverter]::ToString($referenceHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($referenceText))).Replace('-', '').ToLowerInvariant() }
            finally { $referenceHasher.Dispose() }
            if ($referenceHash -ne $referenceSources[$referencePath]) { throw "Reviewed reference source changed: $referencePath. No maintenance has started." }
        }
    }
    if ($PreparePartnerAddressGrants) {
        $grantText = [IO.File]::ReadAllText((Join-Path $releaseRoot 'database/migrations/2026_12_14_150000_create_partner_user_address_grants_table.php')).Replace("`r`n", "`n")
        $grantHasher = [Security.Cryptography.SHA256]::Create()
        try { $grantHash = [BitConverter]::ToString($grantHasher.ComputeHash([Text.Encoding]::UTF8.GetBytes($grantText))).Replace('-', '').ToLowerInvariant() }
        finally { $grantHasher.Dispose() }
        if ($grantHash -ne '0e1c16895601f56e534e0420dad415f69906528b5e25ef1348fab6d42dd9b729') { throw 'Reviewed address-grant migration changed; no maintenance has started.' }
    }
    Write-Host "Preorder $Mode | $Target | $($releaseCommit.Substring(0, 7)) | RunId: $RunId"
    $states = @{}
    foreach ($environment in $releaseTargets) {
        $state = Invoke-ReleaseRemote -Environment $environment -Operation inspect -Baseline $releaseCommit
        if ($state.head -notmatch '^[a-f0-9]{40}$') { throw "Invalid installed commit on $environment" }
        if (@($state.pending_migrations).Count -ne 0) { throw "$environment has pending migrations; prepare them separately" }
        if ($Mode -ne 'Resume' -and $state.maintenance) { throw "$environment is already in maintenance; inspect it before proceeding" }
        $states[$environment] = $state
        if ($Mode -ne 'Resume' -and $state.head -ne $releaseCommit) {
            & git -C $releaseRoot cat-file -e ($state.head + '^{commit}') 2>$null
            if ($LASTEXITCODE -ne 0) { $null = Invoke-ReleaseGit -Arguments @('fetch', '--no-tags', 'origin', ('refs/heads/' + $releaseBranches[$environment])) }
            $null = Invoke-ReleaseGit -Arguments @('merge-base', '--is-ancestor', $state.head, $releaseCommit)
            $changes = Invoke-ReleaseGit -Arguments @('diff', '--name-only', $state.head, $releaseCommit)
            Assert-ReleasePaths -Paths @($changes -split '\r?\n' | Where-Object { $_ })
            if (-not $state.dump_available) { throw "$environment is missing its backup executable" }
        }
    }
    if ($Mode -eq 'PrepareCatalog') {
        foreach ($environment in $releaseTargets) {
            $null = Invoke-ReleaseRemote -Environment $environment -Operation catalog-runtime -Baseline $states[$environment].head
        }
        Write-Host 'CATALOG RUNTIME PREPARATION OK. No code/database installation or maintenance was performed.'
        exit 0
    }
    if ($Mode -eq 'Deploy') {
        if ($Publish) {
            $pushArguments = @('push', '--atomic', 'origin') + @($releaseTargets | ForEach-Object { 'HEAD:refs/heads/' + $releaseBranches[$_] })
            $null = Invoke-ReleaseGit -Arguments $pushArguments
        }
        foreach ($environment in $releaseTargets) {
            $published = Invoke-ReleaseGit -Arguments @('ls-remote', '--exit-code', 'origin', ('refs/heads/' + $releaseBranches[$environment]))
            if (($published -split '\s+')[0] -ne $releaseCommit) { throw "Publish the reviewed commit to $environment first, or use -Publish" }
        }
    }
    foreach ($environment in $releaseTargets) {
        if ((Invoke-ReleaseGit -Arguments @('rev-parse', 'HEAD')) -ne $releaseCommit) { throw 'Local HEAD changed during this run' }
        $baseline = $states[$environment].head
        if ($Mode -eq 'Deploy' -and $baseline -ne $releaseCommit) {
            $null = Invoke-ReleaseRemote -Environment $environment -Operation backup -Baseline $baseline
            $null = Invoke-ReleaseRemote -Environment $environment -Operation deploy -Baseline $baseline
            $null = Invoke-ReleaseRemote -Environment $environment -Operation verify -Baseline $baseline
        } elseif ($Mode -eq 'Resume') {
            $baseline = $states[$environment].resume_baseline
            if ($baseline -notmatch '^[a-f0-9]{40}$') { throw "No matching interrupted release was found on $environment" }
            if (-not $states[$environment].verified -or $states[$environment].maintenance) {
                $null = Invoke-ReleaseRemote -Environment $environment -Operation verify -Baseline $baseline
            }
        }
        if ($states[$environment].head -eq $releaseCommit -or $Mode -ne 'Check') {
            $null = Invoke-ReleaseRemote -Environment $environment -Operation health -Baseline $baseline
        }
    }
    Write-Host "PREORDER $($Mode.ToUpperInvariant()) OK: $Target @ $($releaseCommit.Substring(0, 7)). Production was not a target."
} catch {
    Write-Error $_ -ErrorAction Continue
    if ($Mode -ne 'Check' -and $RunId) {
        Write-Host "Stopped safely. RunId: $RunId. No automatic code/database rollback. A failed post-install check can be resumed with the same script, -Mode Resume -RunId $RunId."
    }
    exit 1
} finally {
    if ($releaseHasLock) { $releaseMutex.ReleaseMutex() }
    $releaseMutex.Dispose()
}
