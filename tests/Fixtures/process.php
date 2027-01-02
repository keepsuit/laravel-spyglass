<?php

// Scenarios that need a PHP process of their own: the end of the process, or a second concurrent writer.
// Not through the testbench CLI, which copies files into the shared skeleton.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\SpyglassServiceProvider;
use Keepsuit\Spyglass\Tests\Fixtures\ConcurrentException;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../../vendor/autoload.php';

$app = Application::create(options: ['extra' => ['providers' => [SpyglassServiceProvider::class]]]);

if (in_array($argv[1], ['terminating', 'fatal', 'fork'], true)) {
    foreach ([__DIR__.'/../../database/migrations', __DIR__.'/../database/migrations'] as $path) {
        $app->make(Kernel::class)->call('migrate', ['--path' => $path, '--realpath' => true]);
    }
}

match ($argv[1]) {
    'terminating' => (function () use ($app) {
        $app->terminating(fn () => Spyglass::insert('spyglass_test_entries', ['name' => 'late']));
        $app->terminate();
    })(),
    'fatal' => (function () {
        ini_set('memory_limit', '64M');
        str_repeat('x', 128 * 1024 * 1024);
    })(),
    'fork' => (function () {
        $count = fn (string $name) => Spyglass::upsert('spyglass_test_counters', ['bucket' => 'b1', 'name' => $name], increment: ['count' => 1]);
        $fork = function (Closure $child) {
            if (($pid = pcntl_fork()) === 0) {
                $child();
                // After the shutdown function of Spyglass: extensions such as grpc hang a fork when PHP unloads them.
                register_shutdown_function(fn () => posix_kill(getmypid(), SIGKILL));
                exit;
            }

            pcntl_waitpid($pid, $status);
        };
        // A SQLite connection must not be carried across a fork.
        DB::purge();

        $count('inherited');
        $fork(fn () => null);
        $fork(function () use ($count) {
            $count('inherited');
            $count('child');
        });
    })(),
    'report' => (function () {
        report(ConcurrentException::make());
        report(ConcurrentException::make());
        Spyglass::flush();
    })(),
};
