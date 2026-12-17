<?php

namespace RodriguesKaua\RouteSweep\Tests;

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

class SweepTest extends TestCase
{
    public function test_it_counts_queries_and_flags_a_repeated_one(): void
    {
        Route::get('/n-plus-one', function () {
            foreach ([1, 2, 3, 4] as $id) {
                DB::table('posts')->where('id', $id)->first();
            }

            return ['ok' => true];
        });

        Route::get('/single', fn () => DB::table('posts')->get());

        $rows = $this->sweepJson();

        $this->assertSame(4, $rows['n-plus-one']['queries']);
        $this->assertSame(4, $rows['n-plus-one']['repeated']);
        $this->assertStringContainsString('from "posts" where "id" = ?', $rows['n-plus-one']['repeated_queries'][0]['sql']);
        $this->assertStringContainsString('SweepTest.php', (string) $rows['n-plus-one']['repeated_queries'][0]['origin']);

        $this->assertSame(1, $rows['single']['queries']);
        $this->assertSame(0, $rows['single']['repeated']);
    }

    public function test_it_resolves_a_bound_model_by_sampling_the_first_record(): void
    {
        Route::get('/posts/{post}', fn (Post $post) => $post)->middleware(SubstituteBindings::class);

        $rows = $this->sweepJson();

        $this->assertSame(200, $rows['posts/{post}']['status']);
    }

    public function test_it_skips_a_route_with_a_parameter_it_cannot_fill(): void
    {
        Route::get('/reports/{month}', fn () => 'x');

        $this->assertArrayNotHasKey('reports/{month}', $this->sweepJson());

        $this->assertSame(200, $this->sweepJson(['--param' => ['month=2026-01']])['reports/{month}']['status']);
    }

    public function test_it_authenticates_as_the_given_user(): void
    {
        config(['auth.providers.users.model' => TestUser::class]);
        TestUser::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'x']);
        Route::get('/me', fn () => ['id' => auth()->id()])->middleware('auth');

        $this->assertArrayNotHasKey('me', $this->sweepJson());
        $this->assertSame(200, $this->sweepJson(['--user' => 'ana@example.com'])['me']['status']);
    }

    public function test_routes_that_check_token_abilities_work_for_the_given_user(): void
    {
        config(['auth.providers.users.model' => TestUser::class]);
        TestUser::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'x']);
        Route::aliasMiddleware('ability', CheckForAnyAbility::class);
        Route::get('/reports', fn () => 'ok')->middleware('ability:reports:read');

        $this->assertSame(200, $this->sweepJson(['--user' => 'ana@example.com'])['reports']['status']);
    }

    public function test_throttled_routes_are_not_blocked_by_repeated_runs(): void
    {
        $hits = 0;
        Route::get('/limited', function () use (&$hits) {
            $hits++;

            return 'ok';
        })->middleware('throttle:1,1');

        $this->sweep(['--runs' => 4])->run();

        $this->assertSame(4, $hits);
    }

    public function test_writes_made_by_a_get_route_are_rolled_back(): void
    {
        Route::get('/touch', function () {
            DB::table('posts')->insert(['title' => 'created by a GET']);

            return 'ok';
        });

        $this->sweep(['--runs' => 2])->run();

        $this->assertSame(4, DB::table('posts')->count());
    }

    public function test_an_exception_is_reported_as_a_failure(): void
    {
        Route::get('/boom', fn () => throw new \RuntimeException('nope'));

        $this->sweep()->assertExitCode(1)->run();

        $boom = $this->sweepJson()['boom'];

        $this->assertSame(500, $boom['status']);
        $this->assertStringContainsString('RuntimeException: nope', $boom['error']);
    }

    public function test_budgets_decide_the_exit_code(): void
    {
        Route::get('/many', function () {
            foreach (range(1, 5) as $i) {
                DB::table('posts')->count();
            }

            return 'ok';
        });

        $this->sweep()->assertExitCode(0);
        $this->sweep(['--max-queries' => 10])->assertExitCode(0);
        $this->sweep(['--max-queries' => 3])->expectsOutputToContain('5 queries is over the 3 budget')->assertExitCode(1);
        $this->sweep(['--max-repeated' => 2])->assertExitCode(1);
    }

    public function test_a_per_route_budget_overrides_the_default(): void
    {
        Route::get('/heavy', function () {
            foreach (range(1, 5) as $i) {
                DB::table('posts')->count();
            }

            return 'ok';
        });

        config(['route-sweep.budgets.queries' => 3, 'route-sweep.budgets.routes' => ['heavy' => ['queries' => 20]]]);

        $this->sweep()->assertExitCode(0);
    }

    public function test_a_baseline_fails_only_on_regressions(): void
    {
        $count = 2;
        Route::get('/changing', function () use (&$count) {
            foreach (range(1, $count) as $i) {
                DB::table('posts')->count();
            }

            return 'ok';
        });

        $path = tempnam(sys_get_temp_dir(), 'base');
        $this->sweep(['--save-baseline' => $path])->assertExitCode(0)->run();

        $this->sweep(['--baseline' => $path])->assertExitCode(0);

        $count = 3;
        $this->sweep(['--baseline' => $path])->expectsOutputToContain('3 queries, the baseline had 2')->assertExitCode(1);

        unlink($path);
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->sweep()->expectsOutputToContain('Refusing to run in production')->assertExitCode(1);
        $this->sweep(['--force' => true])->assertExitCode(0);
    }

    public function test_the_html_report_is_self_contained_and_escapes_the_data(): void
    {
        Route::get('/<script>alert(1)</script><!--', fn () => 'ok');
        $path = tempnam(sys_get_temp_dir(), 'html');

        $this->sweep(['--html' => $path])->run();
        $html = (string) file_get_contents($path);
        unlink($path);

        $this->assertStringContainsString('const DATA = {', $html);
        $this->assertSame(2, substr_count($html, '<script'));
        $this->assertSame(1, substr_count($html, 'url(data:font/woff2;base64,'));
        $this->assertStringNotContainsString('url(http', $html);
        $this->assertStringNotContainsString('<!--', $html);
        $this->assertStringNotContainsString('src="http', $html);
        $this->assertStringNotContainsString('href="http', $html);
    }

    public function test_only_and_except_filter_routes(): void
    {
        Route::get('/api/a', fn () => 'a');
        Route::get('/api/b', fn () => 'b');
        Route::get('/web/c', fn () => 'c');

        $this->assertEqualsCanonicalizing(['api/a', 'api/b'], array_keys($this->sweepJson(['--only' => ['api/*']])));
        $this->assertSame(['api/a'], array_keys($this->sweepJson(['--only' => ['api/*'], '--except' => ['api/b']])));

        config(['route-sweep.except' => ['web/*']]);
        $this->assertEqualsCanonicalizing(['api/a', 'api/b'], array_keys($this->sweepJson()));
    }

    public function test_it_reaches_routes_registered_on_a_domain(): void
    {
        Route::domain('{team}.example.test')->get('/overview', fn () => request()->getHost());

        $this->assertArrayNotHasKey('overview', $this->sweepJson());

        $this->assertSame(200, $this->sweepJson(['--param' => ['team=acme']])['overview']['status']);
    }

    public function test_it_prints_a_summary_of_the_run(): void
    {
        Route::get('/one', fn () => 'a');
        Route::get('/two', fn () => 'b');

        $this->sweep()->expectsOutputToContain('2 routes · median')->run();
    }

    public function test_the_html_report_shows_the_baseline_values_for_comparison(): void
    {
        $count = 2;
        Route::get('/changing', function () use (&$count) {
            foreach (range(1, $count) as $i) {
                DB::table('posts')->count();
            }

            return 'ok';
        });

        $baseline = tempnam(sys_get_temp_dir(), 'base');
        $html = tempnam(sys_get_temp_dir(), 'html');
        $this->sweep(['--save-baseline' => $baseline])->run();

        $count = 5;
        $this->sweep(['--baseline' => $baseline, '--html' => $html])->run();

        $this->assertStringContainsString('"previous":{"changing":{"queries":2', (string) file_get_contents($html));

        unlink($baseline);
        unlink($html);
    }

    public function test_the_output_and_the_report_can_be_in_portuguese(): void
    {
        Route::get('/many', function () {
            foreach (range(1, 5) as $i) {
                DB::table('posts')->count();
            }

            return 'ok';
        });

        $html = tempnam(sys_get_temp_dir(), 'html');

        $this->sweep(['--locale' => 'pt_BR', '--max-queries' => 3, '--html' => $html])
            ->expectsOutputToContain('Varrendo 1 rota sem usuário')
            ->expectsOutputToContain('5 consultas passam do orçamento de 3')
            ->assertExitCode(1)
            ->run();

        $this->assertStringContainsString('"ui_title":"Sweeperia de rotas"', (string) file_get_contents($html));
        $this->assertStringContainsString('<html lang="pt-BR">', (string) file_get_contents($html));
        $this->assertSame('en', app()->getLocale());

        unlink($html);
    }

    public function test_the_locale_can_come_from_the_config(): void
    {
        Route::get('/one', fn () => 'a');
        config(['route-sweep.locale' => 'pt_BR']);

        $this->sweep()->expectsOutputToContain('Nenhuma rota passou de um orçamento.')->assertExitCode(0);
    }

    public function test_routes_the_user_cannot_reach_are_skipped_not_measured(): void
    {
        Route::get('/open', fn () => 'ok');
        Route::get('/secret', fn () => abort(403));
        Route::get('/login-only', fn () => abort(401));

        $json = tempnam(sys_get_temp_dir(), 'json');

        $this->sweep(['--json' => $json, '-v' => true])
            ->expectsOutputToContain('responded 403, not available to this user')
            ->assertExitCode(0)
            ->run();

        $uris = array_column(json_decode((string) file_get_contents($json), true), 'uri');

        $this->assertSame(['open'], $uris);

        unlink($json);
    }

    public function test_a_missing_baseline_stops_before_sweeping(): void
    {
        Route::get('/home', fn () => 'ok');

        $this->sweep(['--baseline' => sys_get_temp_dir().'/does-not-exist.json'])
            ->expectsOutputToContain('Could not read the baseline file')
            ->assertExitCode(1)
            ->run();
    }

    public function test_the_base_url_can_be_given_on_the_command(): void
    {
        Route::get('/home', fn () => 'ok')->middleware(OnlyShopHost::class);

        $this->assertSame(404, $this->sweepJson()['home']['status']);
        $this->assertSame(200, $this->sweepJson(['--url' => 'http://shop.example.test'])['home']['status']);
    }
}
