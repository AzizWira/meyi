$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot
$php = (Get-Command php).Source
$opensslConfig = Join-Path (Split-Path $php) 'extras/ssl/openssl.cnf'
if (Test-Path -LiteralPath $opensslConfig) { $env:OPENSSL_CONF = $opensslConfig }
$router = Join-Path $PSScriptRoot 'server.php'
Start-Process -FilePath $php -ArgumentList @('-d','upload_max_filesize=24M','-d','post_max_size=26M','-d','memory_limit=256M','-S','127.0.0.1:8000','-t','public',$router) -WorkingDirectory $PSScriptRoot -WindowStyle Hidden
Start-Process -FilePath $php -ArgumentList @('artisan','queue:work','--tries=3','--sleep=3') -WorkingDirectory $PSScriptRoot -WindowStyle Hidden
Start-Process -FilePath $php -ArgumentList @('artisan','schedule:work') -WorkingDirectory $PSScriptRoot -WindowStyle Hidden
Write-Output 'Store Meyi: http://127.0.0.1:8000'
