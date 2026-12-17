<?php

namespace RodriguesKaua\RouteSweep\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as Orchestra;
use RodriguesKaua\RouteSweep\RouteSweepServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [RouteSweepServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('route-sweep.except', []);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('post_id');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
        });

        $this->app['db']->table('posts')->insert([['title' => 'a'], ['title' => 'b'], ['title' => 'c'], ['title' => 'd']]);
    }

    protected function sweep(array $options = []): PendingCommand
    {
        return $this->artisan('route:sweep', $options + ['--runs' => 1]);
    }

    protected function sweepJson(array $options = []): array
    {
        $path = tempnam(sys_get_temp_dir(), 'sweep');
        $this->sweep(['--json' => $path] + $options)->run();
        $data = json_decode((string) file_get_contents($path), true);
        unlink($path);

        $byUri = [];

        foreach ($data as $row) {
            $byUri[$row['uri']] = $row;
        }

        return $byUri;
    }
}
