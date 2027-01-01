<?php

// An application whose scheduler starts this same file for its processes, each adding its command and started keys to `PROCESS_LOG`.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\SpyglassServiceProvider;
use Orchestra\Testbench\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../../vendor/autoload.php';

define('ARTISAN_BINARY', __FILE__);
file_put_contents(getenv('PROCESS_LOG'), trim(($argv[1] ?? '').' '.getenv('SPYGLASS_MONITOR_STARTED_KEYS'))."\n", FILE_APPEND | LOCK_EX);

$app = Application::create(options: ['extra' => ['providers' => [SpyglassServiceProvider::class]]]);
// No daily task is due then.
Date::setTestNow('2026-03-01 12:00:30');

$kernel = $app->make(Kernel::class);
$status = $kernel->handle($input = new ArgvInput);
$kernel->terminate($input, $status);

exit($status);
