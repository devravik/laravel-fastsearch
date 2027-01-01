<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Lifecycle\EngineLifecycle;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\SyncWorker;
use DevRavik\FastSearch\Tests\Fixtures\FakeEngine;
use DevRavik\FastSearch\Tests\Fixtures\Product;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

final class SynchronizationAndCommandsTest extends TestCase
{
    private FakeEngine $fakeEngine;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('fastsearch.models', [Product::class]);
        $app['config']->set('fastsearch.sync.driver', 'outbox');
        $app['config']->set('fastsearch.sync.max_attempts', 3);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeEngine = new FakeEngine;
        $this->app->instance(EngineInterface::class, $this->fakeEngine);

        Schema::create('products', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('sku');
            $table->string('status')->default('active');
            $table->unsignedInteger('category_id')->default(1);
            $table->integer('price')->default(0);
            $table->string('secret_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    public function test_observer_records_committed_changes_and_drops_rolled_back_transactions(): void
    {
        $changes = $this->app->make(ChangeRepository::class);

        try {
            DB::transaction(function (): void {
                Product::query()->create([
                    'tenant_id' => 1,
                    'name' => 'Rolled Back Product',
                    'sku' => 'RB-01',
                ]);
                throw new RuntimeException('Simulated rollback');
            });
        } catch (RuntimeException $e) {
            // expected
        }

        $this->assertSame(0, $changes->pendingCount());

        $product = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Committed Product',
            'sku' => 'CM-01',
        ]);
        $product->update(['name' => 'Updated Product']);
        $product->delete();

        $this->assertSame(3, $changes->pendingCount('products'));
    }

    public function test_sync_worker_applies_authoritative_state_and_handles_retries(): void
    {
        $changes = $this->app->make(ChangeRepository::class);
        $worker = $this->app->make(SyncWorker::class);

        $live = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Original Name',
            'sku' => 'LIVE-1',
        ]);
        $live->update(['name' => 'Latest Authoritative Name']);

        $gone = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Will Be Deleted',
            'sku' => 'DEL-1',
        ]);
        $gone->delete();

        // Simulate transient engine outage -> attempts incremented, rows retained
        $this->fakeEngine->throwUnavailable = true;
        $failed = $worker->process(100);
        $this->assertSame(4, $failed['failed']);
        $this->assertSame(4, $changes->pendingCount());

        // Engine recovers -> worker replays idempotently using current SQL state
        $this->fakeEngine->throwUnavailable = false;
        $summary = $worker->process(100);
        $this->assertSame(4, $summary['processed']);
        $this->assertSame(1, $summary['upserted']);
        $this->assertSame(1, $summary['deleted']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame(0, $changes->pendingCount());

        $indexed = $this->fakeEngine->indexes['products'][(string) $live->id] ?? [];
        $this->assertSame('Latest Authoritative Name', $indexed['name'] ?? null);
        $this->assertArrayNotHasKey((string) $gone->id, $this->fakeEngine->indexes['products'] ?? []);
    }

    public function test_artisan_commands_execute_cleanly(): void
    {
        $this->withoutMockingConsoleOutput();

        Product::query()->create([
            'tenant_id' => 1,
            'name' => 'CLI Product',
            'sku' => 'CLI-1',
        ]);

        $this->assertCommandSucceedsWithOutput('fastsearch:index', ['--all' => true], 'Indexed 1 record(s)');
        $this->assertCommandSucceedsWithOutput('fastsearch:stats', ['model' => Product::class], 'active_docs: 1');
        $this->assertCommandSucceedsWithOutput('fastsearch:compact', [], 'Compacted index products.');
        $this->assertCommandSucceedsWithOutput('fastsearch:verify', [], 'Verified index products.');
        $this->assertCommandSucceedsWithOutput('fastsearch:sync', [], 'Processed 1 change(s)');
        $this->assertCommandSucceedsWithOutput('fastsearch:status', [], 'Laravel FastSearch');
        $doctorBuffer = new BufferedOutput;
        $doctorExit = Artisan::call('fastsearch:doctor', [], $doctorBuffer);
        $this->assertSame(1, $doctorExit);
        $this->assertStringContainsString('Outbox table: present', $doctorBuffer->fetch());
        $this->assertCommandSucceedsWithOutput('fastsearch:reindex', ['model' => Product::class], 'Reindexed 1 record(s)');
        $this->assertCommandSucceedsWithOutput('fastsearch:drop', ['model' => Product::class], 'Dropped index');
        $this->assertCommandSucceedsWithOutput('fastsearch:benchmark', ['model' => Product::class, '--query' => 'CLI', '--iterations' => 5], 'SQL LIKE:');
        $this->assertSame(0, Artisan::call('fastsearch:stop'));
    }

    public function test_install_command_downloads_verifies_checksum_and_elf_compatibility_from_https_url(): void
    {
        $tempDir = sys_get_temp_dir().'/fastsearch-remote-install-'.bin2hex(random_bytes(5));
        mkdir($tempDir, 0700, true);
        $destBinary = $tempDir.'/bin/fastsearchd';
        config()->set('fastsearch.binary', $destBinary);
        config()->set('fastsearch.socket', $tempDir.'/sockets/engine.sock');
        config()->set('fastsearch.index_path', $tempDir.'/indexes');
        $this->app->forgetInstance(EngineLifecycle::class);
        $this->app->forgetInstance(FastSearchManager::class);

        $hostArch = strtolower(php_uname('m'));
        $hostMachine = match ($hostArch) {
            'x86_64', 'amd64' => 0x3E,
            'aarch64', 'arm64' => 0xB7,
            default => 0x3E,
        };
        $fakeElf = "\x7fELF\x02\x01\x01".str_repeat("\x00", 11).pack('v', $hostMachine).'payload';
        $digest = hash('sha256', $fakeElf);
        $manifest = "{$digest}  fastsearchd\n";

        Http::fake([
            'https://releases.example.test/v1.0.0/SHA256SUMS.txt' => Http::response($manifest, 200),
            'https://releases.example.test/v1.0.0/fastsearchd' => Http::response($fakeElf, 200),
        ]);

        // Reject insecure HTTP URLs
        $insecureExit = Artisan::call('fastsearch:install', [
            '--url' => 'http://releases.example.test/v1.0.0/fastsearchd',
            '--sha256' => $digest,
            '--no-start' => true,
        ]);
        $this->assertSame(1, $insecureExit);

        // Succeed with HTTPS URL + SHA256SUMS.txt manifest
        $this->assertCommandSucceedsWithOutput('fastsearch:install', [
            '--url' => 'https://releases.example.test/v1.0.0/fastsearchd',
            '--checksums-url' => 'https://releases.example.test/v1.0.0/SHA256SUMS.txt',
            '--no-start' => true,
        ], 'Installation completed successfully.');

        $this->assertFileExists($destBinary);
        $this->assertSame($digest, hash_file('sha256', $destBinary));

        @unlink($destBinary);
        @rmdir($tempDir.'/bin');
        @rmdir($tempDir);
    }

    /**
     * Uses Artisan::call()/output() instead of expectsOutputToContain() for Laravel 8.x compatibility.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function assertCommandSucceedsWithOutput(string $command, array $parameters, string $expected): void
    {
        $buffer = new BufferedOutput;
        $exitCode = Artisan::call($command, $parameters, $buffer);
        $this->assertSame(0, $exitCode, "Command {$command} failed.");
        $this->assertStringContainsString($expected, $buffer->fetch());
    }
}
