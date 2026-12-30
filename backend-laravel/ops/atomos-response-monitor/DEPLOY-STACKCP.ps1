param(
    [Parameter(Mandatory=$true)][string]$SshTarget,
    [Parameter(Mandatory=$true)][string]$IdentityFile,
    [string]$RemoteRoot = 'supportcenter-production',
    [int]$Port = 22,
    [string]$RemotePhp = '/usr/bin/php84'
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if ($SshTarget -notmatch '^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+$') { throw 'Invalid SSH target' }
if ($RemoteRoot -notmatch '^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$') { throw 'RemoteRoot must be a relative project path within your SSH home' }
if ($RemotePhp -notmatch '^/[A-Za-z0-9_./-]+$' -or $RemotePhp.Contains('..')) { throw 'Invalid remote PHP binary' }
if (-not (Test-Path -LiteralPath $IdentityFile -PathType Leaf)) { throw 'SSH private key file not found' }
if ($Port -lt 1 -or $Port -gt 65535) { throw 'Invalid SSH port' }
$files = @('Rules.php','Monitor.php','run.php','test.php','README.md')
$stage = '.atomos-monitor-stage-' + [Guid]::NewGuid().ToString('N')
$backup = '.atomos-monitor-backup-' + [Guid]::NewGuid().ToString('N')
$sshArgs = @('-p',"$Port",'-i',$IdentityFile,'-o','IdentitiesOnly=yes')
$scpArgs = @('-P',"$Port",'-i',$IdentityFile,'-o','IdentitiesOnly=yes')
$localFiles = @($files | ForEach-Object {
    $p = Join-Path $PSScriptRoot $_
    if (-not (Test-Path -LiteralPath $p -PathType Leaf)) { throw "Missing file: $_" }
    $p
})
# Never send a private configuration, vendor, database, .env, or SSH key itself.
$manifest = @($localFiles | ForEach-Object { "'" + (Get-FileHash -Algorithm SHA256 -LiteralPath $_).Hash.ToLowerInvariant() + '  ' + (Split-Path -Leaf $_) + "'" }) -join ' '
$preflight = "set -eu; cd '$RemoteRoot'; test -f artisan; test -f vendor/autoload.php; test -f bootstrap/app.php; test -x '$RemotePhp'; umask 077; mkdir -p ops; mkdir 'ops/$stage'; '$RemotePhp' -v"
& ssh.exe @sshArgs $SshTarget $preflight
if ($LASTEXITCODE -ne 0) { throw 'Remote application preflight failed. No live files replaced.' }
$destination = "${SshTarget}:$RemoteRoot/ops/$stage/"
& scp.exe @scpArgs @localFiles $destination
if ($LASTEXITCODE -ne 0) { throw "SCP failed; live files unchanged. Staging directory: ops/$stage" }
$verify = "set -eu; cd '$RemoteRoot/ops/$stage'; printf '%s\n' $manifest | sha256sum -c -; '$RemotePhp' -l Rules.php; '$RemotePhp' -l Monitor.php; '$RemotePhp' -l run.php; '$RemotePhp' -l test.php; '$RemotePhp' test.php"
& ssh.exe @sshArgs $SshTarget $verify
if ($LASTEXITCODE -ne 0) { throw "Remote checksum or tests failed. Live files unchanged. Staging directory: ops/$stage" }
# Keep old module as a recoverable sibling. If the new directory cannot be installed,
# restore the previous one. No other application files or existing cron are altered.
$activate = "set -eu; cd '$RemoteRoot/ops'; if test -e atomos-response-monitor; then mv atomos-response-monitor '$backup'; fi; if ! mv '$stage' atomos-response-monitor; then if test -e '$backup'; then mv '$backup' atomos-response-monitor; fi; exit 1; fi; echo ATOMOS_MONITOR_FILES_DEPLOYED"
& ssh.exe @sshArgs $SshTarget $activate
if ($LASTEXITCODE -ne 0) { throw 'Activation failed. Inspect the remote ops directory before retrying.' }
Write-Host 'ATOMOS_MONITOR_DEPLOY_PASS (files and offline rules verified; first installation has mail disabled until configured)'
Write-Host "SSH into the server, cd $RemoteRoot, then run:"
Write-Host "$RemotePhp ops/atomos-response-monitor/run.php --fields"
Write-Host "$RemotePhp ops/atomos-response-monitor/run.php --configure"
Write-Host "$RemotePhp ops/atomos-response-monitor/run.php --init"
Write-Host "$RemotePhp ops/atomos-response-monitor/run.php --scan"
Write-Host "$RemotePhp ops/atomos-response-monitor/run.php --test-email"
Write-Host "$RemotePhp ops/atomos-response-monitor/run.php --enable"
Write-Host 'Verify the recipient inbox and scan output before enabling. See README for the separate StackCP cron and status checks.'
