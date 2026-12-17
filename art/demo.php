<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application;
use RodriguesKaua\RouteSweep\RouteSweepServiceProvider;
use Symfony\Component\Console\Output\StreamOutput;

require __DIR__.'/../vendor/autoload.php';

$database = sys_get_temp_dir().'/route-sweep-demo.sqlite';
file_exists($database) && unlink($database);
touch($database);

$app = Application::create(options: ['extra' => ['providers' => [RouteSweepServiceProvider::class]]]);

config([
    'app.name' => 'Acme Store',
    'database.default' => 'demo',
    'database.connections.demo' => ['driver' => 'sqlite', 'database' => $database],
    'route-sweep.except' => [],
]);

Schema::create('customers', function (Blueprint $table) {
    $table->id();
    $table->string('name');
});

Schema::create('orders', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('customer_id')->index();
    $table->string('status')->index();
    $table->decimal('total', 10, 2);
    $table->dateTime('created_at')->index();
});

mt_srand(7);
DB::transaction(function () {
    DB::table('customers')->insert(array_map(fn ($id) => ['id' => $id, 'name' => "Customer {$id}"], range(1, 40)));

    foreach (array_chunk(range(1, 150000), 500) as $chunk) {
        DB::table('orders')->insert(array_map(fn () => [
            'customer_id' => mt_rand(1, 40),
            'status' => ['paid', 'paid', 'pending', 'shipped'][mt_rand(0, 3)],
            'total' => mt_rand(1000, 90000) / 100,
            'created_at' => date('Y-m-d H:i:s', time() - mt_rand(0, 365 * 86400)),
        ], $chunk));
    }
});

class Customer extends Model
{
    public $timestamps = false;
}

class Order extends Model
{
    public $timestamps = false;
}

$stage = 'before';

Route::get('/customers', function () use (&$stage) {
    $customers = DB::table('customers')->get();

    if ($stage === 'before') {
        $counts = DB::table('orders')->selectRaw('customer_id, count(*) as total')->groupBy('customer_id')->pluck('total', 'customer_id');

        return $customers->map(fn ($customer) => ['name' => $customer->name, 'orders' => $counts[$customer->id] ?? 0]);
    }

    return $customers->map(fn ($customer) => [
        'name' => $customer->name,
        'orders' => DB::table('orders')->where('customer_id', $customer->id)->count(),
    ]);
});

Route::get('/customers/{customer}', fn (Customer $customer) => [
    'customer' => $customer,
    'orders' => DB::table('orders')->where('customer_id', $customer->id)->limit(20)->get(),
])->where('customer', '[0-9]+')->middleware(SubstituteBindings::class);

Route::get('/dashboard', fn () => [
    'by_status' => DB::table('orders')->selectRaw('status, count(*) as total, sum(total) as revenue')->groupBy('status')->get(),
    'by_month' => DB::table('orders')->selectRaw("strftime('%Y-%m', created_at) as month, sum(total) as revenue")->groupBy('month')->get(),
    'top' => DB::table('orders')->selectRaw('customer_id, sum(total) as revenue')->groupBy('customer_id')->orderByDesc('revenue')->limit(10)->get(),
]);

Route::get('/orders', fn () => DB::table('orders')->orderByDesc('created_at')->limit(500)->get());
Route::get('/orders/recent', fn () => DB::table('orders')->orderByDesc('created_at')->limit(10)->get());
Route::get('/status', fn () => ['ok' => true]);
Route::get('/health', fn () => 'ok');
Route::get('/orders/{order}', fn (Order $order) => $order)->where('order', '[0-9]+')->middleware(SubstituteBindings::class);
Route::get('/orders/by-status', fn () => DB::table('orders')->selectRaw('status, count(*) as total')->groupBy('status')->get());
Route::get('/orders/paid-total', fn () => ['total' => DB::table('orders')->where('status', 'paid')->sum('total')]);
Route::get('/orders/pending', fn () => DB::table('orders')->where('status', 'pending')->orderByDesc('created_at')->limit(100)->get());
Route::get('/customers/top', fn () => DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')->groupBy('customers.id', 'customers.name')->orderByRaw('sum(orders.total) desc')->limit(10)->get(['customers.name', DB::raw('sum(orders.total) as revenue')]));
Route::get('/customers/search', fn () => DB::table('customers')->where('name', 'like', '%1%')->get());
Route::get('/customers/{customer}/orders', fn (Customer $customer) => [
    'customer' => $customer,
    'orders' => DB::table('orders')->where('customer_id', $customer->id)->orderByDesc('created_at')->limit(50)->get(),
    'total' => DB::table('orders')->where('customer_id', $customer->id)->sum('total'),
])->where('customer', '[0-9]+')->middleware(SubstituteBindings::class);
Route::get('/customers/{customer}/summary', fn (Customer $customer) => [
    'paid' => DB::table('orders')->where('customer_id', $customer->id)->where('status', 'paid')->sum('total'),
    'pending' => DB::table('orders')->where('customer_id', $customer->id)->where('status', 'pending')->count(),
    'last' => DB::table('orders')->where('customer_id', $customer->id)->max('created_at'),
])->where('customer', '[0-9]+')->middleware(SubstituteBindings::class);
Route::get('/stats/monthly', fn () => DB::table('orders')->selectRaw("strftime('%Y-%m', created_at) as month, count(*) as total, sum(total) as revenue")->groupBy('month')->orderBy('month')->get());
Route::get('/stats/daily', fn () => DB::table('orders')->selectRaw('date(created_at) as day, sum(total) as revenue')->where('created_at', '>=', date('Y-m-d', time() - 30 * 86400))->groupBy('day')->get());
Route::get('/stats/heaviest', fn () => DB::table('orders')->orderByDesc('total')->limit(2000)->get());
Route::get('/export/{month}', fn (string $month) => DB::table('orders')->where('created_at', 'like', "{$month}%")->get());
Route::get('/reports/legacy', fn () => DB::table('orders')->where('status', 'archived')->sum('total') / 0);

$baseline = sys_get_temp_dir().'/route-sweep-demo-baseline.json';

Artisan::call('route:sweep', ['--runs' => 3, '--param' => ['month=2026-01'], '--save-baseline' => $baseline]);

$stage = 'after';

Artisan::call('route:sweep', [
    '--html' => $argv[1] ?? __DIR__.'/report.html',
    '--param' => ['month=2026-01'],
    '--runs' => 3,
    '--max-time' => 150,
    '--baseline' => $baseline,
    '--locale' => $argv[2] ?? 'en',
], new StreamOutput(fopen('php://stdout', 'w'), decorated: true));

echo "\n";
unlink($database);
unlink($baseline);
