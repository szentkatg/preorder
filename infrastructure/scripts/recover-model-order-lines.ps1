[CmdletBinding()]
param([ValidateSet('Check','Apply')][string] $Mode = 'Check', [ValidatePattern('^[a-f0-9]{64}$')][string] $PlanHash)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$common = Get-Content -Raw -Encoding utf8 (Join-Path $PSScriptRoot 'preorder-release.php')
$boundary = $common.IndexOf("if (defined('PREORDER_DEPLOY_LIBRARY_ONLY'))")
if ($boundary -lt 0) { throw 'Backup library boundary missing' }
$library = [regex]::Replace($common.Substring(0,$boundary), '(?m)^use [^\r\n]+;\r?\n', '')
if ($Mode -eq 'Apply' -and -not $PlanHash) { throw 'Apply requires the reviewed plan SHA256' }
$body = (Get-Content -Raw -Encoding utf8 (Join-Path $PSScriptRoot 'recover-model-order-lines.php')).Substring(5).Replace('__MODE__',$Mode).Replace('__PLAN_HASH__',[string]$PlanHash)
$encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($library+$body))
$command = '/opt/alt/php83/usr/bin/php -d memory_limit=768M -r "eval(substr(base64_decode('''+$encoded+'''),5));"' + [char]10
$start = New-Object System.Diagnostics.ProcessStartInfo
$start.FileName = (Get-Command ssh.exe).Source
$config = Join-Path ([Environment]::GetFolderPath('UserProfile')) '.ssh/config'
$start.Arguments = '-F "'+$config+'" -T -p 22 -o BatchMode=yes -o ConnectTimeout=15 -o StrictHostKeyChecking=yes -o HostName=we021.tarhely.com -o HostKeyAlias=szeganet.hu cpanel-szeganet sh -s'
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
    $bytes = [Text.Encoding]::UTF8.GetBytes($command.Replace([string][char]13,''))
    $process.StandardInput.BaseStream.Write($bytes,0,$bytes.Length)
    $process.StandardInput.Close()
    $process.WaitForExit()
    $output = $stdout.GetAwaiter().GetResult()
    $errorOutput = $stderr.GetAwaiter().GetResult()
    if ($process.ExitCode -ne 0) { throw $errorOutput.Trim() }
    Write-Output $output.Trim()
} finally { $process.Dispose() }
