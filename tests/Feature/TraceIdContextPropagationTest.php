<?php

use D076\Tracing\Context\TraceId;
use D076\Tracing\Models\OutgoingRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

class TraceIdPropagationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function handle(): void
    {
        Http::get('https://api.example.com/from-job');
    }
}

class TraceIdWorkerProbeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** @var array<string, array{first: string, second: string, context: mixed}> */
    public static array $seen = [];

    public function __construct(public string $label)
    {
    }

    public function handle(TraceId $traceId): void
    {
        $first = $traceId->get();

        Http::get("https://api.example.com/{$this->label}");

        self::$seen[$this->label] = [
            'first' => $first,
            'second' => $traceId->get(),
            'context' => Context::get('tracing.trace_id'),
        ];
    }
}

beforeEach(function () {
    config()->set('tracing.outgoing.enabled', true);
    config()->set('tracing.outgoing.driver', 'database');
    config()->set('tracing.outgoing.ignore_urls', []);
    config()->set('queue.default', 'sync');
});

it('writes the trace id to Laravel Context on every HTTP request', function () {
    Route::get('/probe', fn () => Context::get('tracing.trace_id'));

    $response = $this->get('/probe')->assertOk();

    expect($response->getContent())->not->toBeEmpty()
        ->and($response->headers->get('X-Trace-Id'))->toBe($response->getContent());
});

it('leaves an inherited trace id in place on reset()', function () {
    Context::add('tracing.trace_id', 'parent-trace-xyz');

    $traceId = app(TraceId::class);
    $traceId->reset();

    expect($traceId->get())->toBe('parent-trace-xyz');
});

it('prefers Context over a stale singleton value (worker reusing TraceId across jobs)', function () {
    $traceId = app(TraceId::class);

    // Симулируем состояние воркера после первой джобы: в singleton сидит старый id.
    Context::add('tracing.trace_id', 'job-1-id');
    $traceId->get();

    // Приходит следующая джоба, Laravel восстанавливает её Context — старый singleton не должен победить.
    Context::add('tracing.trace_id', 'job-2-id');

    expect($traceId->get())->toBe('job-2-id');
});

it('issues a new trace id once Context no longer holds the previous one', function () {
    $traceId = app(TraceId::class);

    Context::add('tracing.trace_id', 'request-a');
    $traceId->get();

    Context::flush();

    $id = $traceId->get();

    expect($id)->not->toBe('request-a')
        ->and($id)->toBeUuid()
        ->and(Context::get('tracing.trace_id'))->toBe($id)
        ->and($traceId->get())->toBe($id);
});

it('propagates trace id from the dispatching context into a queued job', function () {
    Http::fake(['*' => Http::response('ok')]);

    Context::add('tracing.trace_id', 'parent-trace-xyz');

    TraceIdPropagationJob::dispatch();

    expect(OutgoingRequest::first()->trace_id)->toBe('parent-trace-xyz');
});

describe('in a long-running queue worker', function () {
    beforeEach(function () {
        // A real database queue drained by one `queue:work` run, so between
        // jobs the worker resets its scope and hydrates Context exactly as it
        // does in production, while the TraceId singleton survives. The queue
        // gets its own in-memory SQLite, outside the connection that
        // RefreshDatabase wraps in a transaction.
        config()->set('database.connections.queue', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        config()->set('queue.connections.worker', [
            'driver' => 'database',
            'connection' => 'queue',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        config()->set('queue.default', 'worker');
        config()->set('queue.failed.driver', 'null');

        Schema::connection('queue')->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Http::fake(['*' => Http::response('ok')]);
        TraceIdWorkerProbeJob::$seen = [];

        $this->work = fn () => Artisan::call('queue:work', [
            'connection' => 'worker',
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--tries' => 1,
            '--memory' => 1024,
        ]);
    });

    it('gives a job dispatched without a trace id a new one, not the previous job\'s', function () {
        Context::add('tracing.trace_id', 'request-a');
        TraceIdWorkerProbeJob::dispatch('from-request');

        Context::flush();
        TraceIdWorkerProbeJob::dispatch('from-scheduler');
        TraceIdWorkerProbeJob::dispatch('from-scheduler-again');

        expect(($this->work)())->toBe(0);

        $seen = TraceIdWorkerProbeJob::$seen;

        expect($seen)->toHaveKeys(['from-request', 'from-scheduler', 'from-scheduler-again'])
            ->and($seen['from-request']['first'])->toBe('request-a')
            ->and($seen['from-scheduler']['first'])->toBeUuid()
            ->and($seen['from-scheduler']['first'])->not->toBe('request-a')
            ->and($seen['from-scheduler-again']['first'])->toBeUuid()
            ->and($seen['from-scheduler-again']['first'])->not->toBeIn([
                'request-a',
                $seen['from-scheduler']['first'],
            ]);
    });

    it('hands a job the trace id of the request that dispatched it', function () {
        TraceIdWorkerProbeJob::dispatch('from-scheduler');

        Route::get('/dispatch', function () {
            TraceIdWorkerProbeJob::dispatch('from-request');

            return 'ok';
        });

        $requestId = $this->get('/dispatch')->assertOk()->headers->get('X-Trace-Id');

        expect(($this->work)())->toBe(0);

        $seen = TraceIdWorkerProbeJob::$seen;

        expect($requestId)->toBeUuid()
            ->and($seen['from-request']['first'])->toBe($requestId)
            ->and($seen['from-scheduler']['first'])->not->toBe($requestId)
            ->and(OutgoingRequest::where('url', 'https://api.example.com/from-request')->value('trace_id'))
            ->toBe($requestId);
    });

    it('keeps one trace id for the whole job and puts it into Context', function () {
        Context::add('tracing.trace_id', 'request-a');
        TraceIdWorkerProbeJob::dispatch('from-request');

        Context::flush();
        TraceIdWorkerProbeJob::dispatch('from-scheduler');

        expect(($this->work)())->toBe(0);

        $ids = TraceIdWorkerProbeJob::$seen['from-scheduler'];

        expect($ids['first'])->not->toBe('request-a')
            ->and($ids['second'])->toBe($ids['first'])
            ->and($ids['context'])->toBe($ids['first'])
            ->and(OutgoingRequest::where('url', 'https://api.example.com/from-scheduler')->value('trace_id'))
            ->toBe($ids['first']);
    });
});
