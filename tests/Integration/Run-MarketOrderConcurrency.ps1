param([string]$MySqlBase='C:\wamp64\bin\mysql\mysql8.3.0',[ValidateSet('Order','Payment','Notice','Release')][string]$Suite='Order')
$phase=if($Suite -eq 'Release'){12}elseif($Suite -eq 'Notice'){10}elseif($Suite -eq 'Payment'){9}else{8}
$ErrorActionPreference='Stop'
$base=(Resolve-Path -LiteralPath $MySqlBase).Path; $exe=Join-Path $base 'bin\mysqld.exe'
$root=(Resolve-Path -LiteralPath ([IO.Path]::GetTempPath())).Path; $name=('tomor-phase'+$phase+'-mysql-')+[guid]::NewGuid().ToString('N'); $tmp=(New-Item -ItemType Directory -Path (Join-Path $root $name)).FullName; $data=(New-Item -ItemType Directory -Path (Join-Path $tmp 'data')).FullName; $ini=Join-Path $tmp 'setup.sql';$err=Join-Path $tmp 'process.log';$init=$null;$svc=$null; $shutdown=$false
try {
 $sock=[Net.Sockets.TcpListener]::new([net.ipaddress]::Loopback,0);$sock.Start();$port=$sock.LocalEndpoint.Port;$sock.Stop(); if($port -lt 1025 -or $port -in @(3306,33060)){throw 'unsafe port'}
 $pw=[guid]::NewGuid().ToString('N');$rpw=[guid]::NewGuid().ToString('N')
 @("ALTER USER 'root'@'localhost' IDENTIFIED BY '$rpw';","CREATE DATABASE isolated_cart CHARACTER SET utf8mb4;", "CREATE USER 'cartsmoke'@'127.0.0.1' IDENTIFIED BY '$pw';", "GRANT ALL PRIVILEGES ON isolated_cart.* TO 'cartsmoke'@'127.0.0.1';","GRANT SHUTDOWN ON *.* TO 'cartsmoke'@'127.0.0.1';") | Set-Content -LiteralPath $ini -Encoding ascii
 if($Suite -eq 'Release'){@("CREATE DATABASE isolated_restore CHARACTER SET utf8mb4;", "GRANT ALL PRIVILEGES ON isolated_restore.* TO 'cartsmoke'@'127.0.0.1';") | Add-Content -LiteralPath $ini -Encoding ascii; $env:SMOKE_MYSQL_BIN=Join-Path $base 'bin'}
 $common=@('--no-defaults',('"--basedir='+$base+'"'),('"--datadir='+$data+'"'),('"--log-error='+$err+'"'),'--skip-log-bin','--innodb-buffer-pool-size=32M')
 $init=Start-Process -FilePath $exe -ArgumentList ($common + @('--initialize-insecure')) -WorkingDirectory $tmp -WindowStyle Hidden -PassThru
 if(-not $init.WaitForExit(65000) -or $init.ExitCode -ne 0){throw 'Temporary MySQL initialization failed.'}
 $svc=Start-Process -FilePath $exe -ArgumentList ($common+@('--bind-address=127.0.0.1',('--port='+$port),'--mysqlx=OFF','--skip-name-resolve',('"--init-file='+$ini+'"'),('"--pid-file='+(Join-Path $tmp 'scratch.pid')+'"'))) -WorkingDirectory $tmp -WindowStyle Hidden -PassThru
 for($i=0;$i -lt 70;$i++){if($svc.HasExited){throw 'Owned instance exited'};if((Test-Path -LiteralPath $err) -and (Select-String -LiteralPath $err -Pattern 'ready for connections' -Quiet)){break};Start-Sleep -Milliseconds 300}
 if($svc.HasExited -or -not (Select-String -LiteralPath $err -Pattern 'ready for connections' -Quiet)){throw 'Owned MySQL not ready; not connecting.'}
 $env:SMOKE_DIR=$tmp;$env:EXPECTED_DATA=$data;$env:APP_ENV='testing';$env:APP_KEY='base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=';$env:DB_CONNECTION='mysql';$env:DB_HOST='127.0.0.1';$env:DB_PORT="$port";$env:DB_DATABASE='isolated_cart';$env:DB_USERNAME='cartsmoke';$env:DB_PASSWORD=$pw;$env:DB_URL='';$env:DB_SOCKET='';$env:CACHE_STORE='array';$env:SESSION_DRIVER='array';$env:QUEUE_CONNECTION='sync';$env:MAIL_MAILER='array';$env:XDEBUG_MODE='off'
 $repo=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..')).Path; $script=if($Suite -eq 'Release'){Join-Path $PSScriptRoot 'MarketReleaseRehearsal.php'}else{Join-Path $PSScriptRoot ('Market'+$Suite+'Concurrency.php')}
 & php -d post_max_size=64M $script
 if($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath (Join-Path $tmp 'verified.ok'))){throw 'Temporary MySQL consistency smoke failed or did not reach its final assertion.'}
 $svc.WaitForExit(10000) | Out-Null
} finally {
 $resolved=(Resolve-Path -LiteralPath $tmp).Path
 if($resolved -cne (Join-Path $root $name) -or $name -notmatch ('^tomor-phase'+$phase+'-mysql-[0-9a-f]{32}$')){throw 'Invalid disposable cleanup target.'}
 if($svc -and -not $svc.HasExited){$svc.Kill();$svc.WaitForExit(4200) | Out-Null}
 if($init -and -not $init.HasExited){$init.Kill();$init.WaitForExit(4200) | Out-Null}
 $owned=@(Get-CimInstance Win32_Process -Filter "name='mysqld.exe'" | Where-Object { $_.ExecutablePath -eq $exe -and $_.CommandLine -and $_.CommandLine.Contains($data) -and $_.CommandLine.Contains('--no-defaults') })
 foreach($x in $owned){$check=Get-CimInstance Win32_Process -Filter ("ProcessId="+$x.ProcessId);if($check.ExecutablePath -eq $exe -and $check.CommandLine.Contains($data) -and $check.CreationDate -eq $x.CreationDate){Stop-Process -Id $x.ProcessId -Force}}
 for($i=0;$i -lt 12;$i++){try{Remove-Item -LiteralPath $resolved -Recurse -Force -ErrorAction Stop;break}catch{if($i -eq 11){throw};Start-Sleep -Milliseconds 650}}
 if(Test-Path -LiteralPath $resolved){throw 'Temporary datadir cleanup incomplete.'}
}