<?php

use Illuminate\Support\Facades\DB;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;

class FingerprintTarget
{
    public function sync(bool $early): never
    {
        if ($early) {
            throw new RuntimeException('early');
        }

        throw new RuntimeException('late');
    }

    public function import(): never
    {
        throw new RuntimeException('import');
    }
}

it('groups by the function that threw, so moving the throw site keeps the group', function () {
    $sync = fn (bool $early) => thrown(fn () => (new FingerprintTarget)->sync($early));

    expect(ExceptionFingerprint::for($sync(true)))->toBe(ExceptionFingerprint::for($sync(false)))
        ->and(ExceptionFingerprint::for($sync(true)))->not->toBe(ExceptionFingerprint::for(thrown(fn () => (new FingerprintTarget)->import())));
});

it('groups by class and throw site, ignoring the message', function () {
    $make = fn (string $message) => new RuntimeException($message);

    expect(ExceptionFingerprint::for($make('order 1')))->toBe(ExceptionFingerprint::for($make('order 2')))
        ->and(ExceptionFingerprint::for(new RuntimeException('x')))->not->toBe(ExceptionFingerprint::for(new LogicException('x')));
});

it('does not depend on the deploy path', function () {
    $thrownAt = function (string $file): RuntimeException {
        $exception = new RuntimeException('x');
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $file);

        return $exception;
    };

    $release = $thrownAt(base_path('app/Jobs/SyncOrders.php'));
    $otherRelease = $thrownAt('/srv/releases/42/app/Jobs/SyncOrders.php');

    $fingerprint = ExceptionFingerprint::for($release);
    expect($fingerprint)->toBe(sha1(RuntimeException::class.'|app/Jobs/SyncOrders.php|'.$release->getLine()));

    app()->setBasePath('/srv/releases/42');

    expect(ExceptionFingerprint::for($otherRelease))->toBe($fingerprint);
});

function thrown(Closure $callback): Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    throw new LogicException('Nothing was thrown.');
}

it('locates exceptions thrown by vendor code at the first application frame', function () {
    app()->setBasePath(dirname(__DIR__));

    $line = __LINE__ + 1;
    $first = thrown(fn () => throw_if(true, RuntimeException::class));
    $second = thrown(fn () => throw_if(true, RuntimeException::class));
    $query = thrown(fn () => DB::select('select * from spyglass_missing'));
    $otherQuery = thrown(fn () => DB::select('select * from spyglass_missing'));

    expect(ExceptionFingerprint::location($first))->toBe(['tests/ExceptionFingerprintTest.php', $line])
        ->and(ExceptionFingerprint::for($first))->not->toBe(ExceptionFingerprint::for($second))
        ->and(ExceptionFingerprint::for($query))->not->toBe(ExceptionFingerprint::for($otherQuery));
});

it('treats the files of the configured vendor packages as application code', function (array $packages, string $file, int $line) {
    $exception = new RuntimeException('x');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, base_path('vendor/acme/cms/src/Kernel.php'));
    (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, 10);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, [
        ['file' => base_path('vendor/acme/cms/src/Pipeline.php'), 'line' => 30, 'function' => 'boot', 'class' => 'Acme\Cms\Kernel', 'type' => '->'],
        ['file' => base_path('app/Http/Middleware/Wrap.php'), 'line' => 20, 'function' => 'run', 'class' => 'Acme\Cms\Pipeline', 'type' => '->'],
        ['file' => base_path('vendor/laravel/framework/src/Pipeline.php'), 'line' => 40, 'function' => 'handle', 'class' => 'App\Http\Middleware\Wrap', 'type' => '->'],
    ]);

    config(['spyglass.modules.'.ExceptionsModule::class.'.application_packages' => $packages]);

    expect(ExceptionFingerprint::location($exception))->toBe([$file, $line])
        ->and(ExceptionFingerprint::for($exception))->toBe(sha1(RuntimeException::class."|{$file}|".($line === 10 ? 'Acme\Cms\Kernel->boot' : 'App\Http\Middleware\Wrap->handle')));
})->with([
    'not listed' => [[], 'app/Http/Middleware/Wrap.php', 20],
    'another package' => [['acme/shop', 'other/*'], 'app/Http/Middleware/Wrap.php', 20],
    'listed' => [['acme/cms'], 'vendor/acme/cms/src/Kernel.php', 10],
    'wildcard' => [['acme/*'], 'vendor/acme/cms/src/Kernel.php', 10],
]);

it('locates an exception whose only application frame is an entry point at the throw site', function (string $entryPoint, string $kernel, ?string $publicPath) {
    if ($publicPath !== null) {
        app()->usePublicPath(base_path($publicPath));
    }

    $thrownIn = function (string $file, int $line) use ($entryPoint, $kernel): RuntimeException {
        $exception = new RuntimeException('x');
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, base_path($file));
        (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, $line);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, [
            ['file' => base_path('vendor/laravel/framework/src/Foundation/Application.php'), 'line' => 30, 'function' => 'process', 'class' => 'Illuminate\Foundation\Application', 'type' => '->'],
            ['file' => base_path('vendor/laravel/framework/src/'.$kernel.'.php'), 'line' => 40, 'function' => 'handle', 'class' => 'Illuminate\\Foundation\\'.str_replace('/', '\\', $kernel), 'type' => '->'],
            ['file' => base_path($entryPoint), 'line' => 35, 'function' => $kernel === 'Console/Kernel' ? 'handleCommand' : 'handleRequest', 'class' => 'Illuminate\Foundation\Application', 'type' => '->'],
        ]);

        return $exception;
    };

    $carbon = $thrownIn('vendor/nesbot/carbon/src/Carbon/Traits/Units.php', 10);
    $other = $thrownIn('vendor/acme/lib/src/Client.php', 20);

    expect(ExceptionFingerprint::location($carbon))->toBe(['vendor/nesbot/carbon/src/Carbon/Traits/Units.php', 10])
        ->and(ExceptionFingerprint::for($carbon))->not->toBe(ExceptionFingerprint::for($other))
        ->and(ExceptionFingerprint::location($thrownIn($entryPoint, 35)))->toBe([$entryPoint, 35]);
})->with([
    'artisan' => ['artisan', 'Console/Kernel', null],
    'public/index.php' => ['public/index.php', 'Http/Kernel', null],
    'a custom public path' => ['public_html/index.php', 'Http/Kernel', 'public_html'],
]);

it('locates a callback that throws in an entry point at its own line', function () {
    $thrownAt = function (int $line): RuntimeException {
        $exception = new RuntimeException('x');
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, base_path('public/index.php'));
        (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, $line);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, [
            ['file' => base_path('app/Runner.php'), 'line' => 5, 'function' => '{closure}'],
            ['file' => base_path('public/index.php'), 'line' => 20, 'function' => 'run', 'class' => 'App\Runner', 'type' => '->'],
        ]);

        return $exception;
    };

    expect(ExceptionFingerprint::location($thrownAt(4)))->toBe(['public/index.php', 4])
        ->and(ExceptionFingerprint::for($thrownAt(4)))->not->toBe(ExceptionFingerprint::for($thrownAt(7)));
});

it('keeps the entry points as application paths for the closures defined in them', function () {
    expect(ExceptionFingerprint::applicationPath(base_path('artisan')))->toBe('artisan');
});
