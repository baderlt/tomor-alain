<?php

declare(strict_types=1);

// Standalone, read-only operator check. Does not load Laravel, .env or any credentials.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(2); }

function bytes(string $input): ?int {
    if (!preg_match('/^\s*([1-9][0-9]*)([KMG]?)\s*$/iD',$input,$parts)) { return null; }
    $multiplier=[''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824][strtoupper($parts[2])];
    return (int) $parts[1] > intdiv(PHP_INT_MAX,$multiplier) ? null : (int) $parts[1]*$multiplier;
}
$fail=[];
if (version_compare(PHP_VERSION,'8.3','<')) { $fail[]='PHP 8.3+ required'; }
foreach (['fileinfo','mbstring','pdo_mysql','openssl','gd','dom'] as $ext) {
    if (!extension_loaded($ext)) { $fail[]='missing PHP extension: '.$ext; }
}
if (!function_exists('imagewebp') || !(gd_info()['WebP Support']??false)) { $fail[]='GD with WebP encoding is required'; }
foreach (['upload_max_filesize'=>50,'post_max_size'=>128,'memory_limit'=>256] as $key=>$minimum) {
    $value=(string) ini_get($key); $actual=bytes($value);
    if ($actual===null || $actual<$minimum*1048576) {
        $fail[]="$key=$value must be an explicit finite PHP quantity of at least ".$minimum.'M';
    }
}
if ((int)ini_get('max_file_uploads')<20 || !filter_var(ini_get('file_uploads'),FILTER_VALIDATE_BOOLEAN)) {
    $fail[]='enable uploads with max_file_uploads >= 20';
}
foreach ($fail as $issue) { fwrite(STDERR,"BLOCK: ".$issue.PHP_EOL); }
echo 'PHP '.PHP_VERSION.' (CLI); Imagick '.(extension_loaded('imagick')?'installed':'not installed; GD fallback').PHP_EOL;
echo "CLI checks do not verify PHP-FPM/Apache overrides, Nginx limits, provider acceptance, production data or network settings.".PHP_EOL;
exit($fail?1:0);
