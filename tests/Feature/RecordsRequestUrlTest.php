<?php

use D076\Tracing\Models\TracingRequest;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * Stands in for Illuminate\Http\Middleware\TrustProxies, trusting the headers
 * that describe the URL the client called. As with the client address, what
 * matters is that it runs after the prepended tracing middleware has started.
 */
final class TrustsTheForwardedUrl
{
    public function handle(Request $request, Closure $next)
    {
        Request::setTrustedProxies(
            ['172.21.0.2'],
            Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        return $next($request);
    }
}

beforeEach(function () {
    config()->set('tracing.enabled', true);
    config()->set('tracing.driver', 'database');
    config()->set('tracing.ignore_paths', []);

    Route::get('/probe', fn () => response('ok'));
});

afterEach(function () {
    // Trusted proxies are static on Symfony's Request and would leak into every
    // later test in the suite.
    Request::setTrustedProxies([], 0);
});

describe('behind a trusted proxy', function () {
    beforeEach(function () {
        $this->app->make(Kernel::class)->pushMiddleware(TrustsTheForwardedUrl::class);
    });

    it('records the scheme and host the client called when tls ends at the proxy', function () {
        $this->withServerVariables(['REMOTE_ADDR' => '172.21.0.2'])
            ->get('/probe?page=2', [
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'api.example.com',
                'X-Forwarded-Port' => '443',
            ])
            ->assertOk();

        expect(TracingRequest::firstOrFail()->url)->toBe('https://api.example.com/probe?page=2');
    });

    it('records the port the client called', function () {
        $this->withServerVariables(['REMOTE_ADDR' => '172.21.0.2'])
            ->get('/probe', [
                'X-Forwarded-Proto' => 'http',
                'X-Forwarded-Host' => 'localhost',
                'X-Forwarded-Port' => '15000',
            ])
            ->assertOk();

        expect(TracingRequest::firstOrFail()->url)->toBe('http://localhost:15000/probe');
    });
});

describe('without a trusted proxy', function () {
    it('records the url the request arrived at', function () {
        $this->get('http://localhost:15000/probe?page=2')->assertOk();

        expect(TracingRequest::firstOrFail()->url)->toBe('http://localhost:15000/probe?page=2');
    });

    it('ignores forwarded headers from an untrusted source', function () {
        // Nothing is trusted here, so the headers are attacker-controlled input
        // and must not reach the record.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->get('/probe', [
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'evil.example.com',
                'X-Forwarded-Port' => '8443',
            ])
            ->assertOk();

        expect(TracingRequest::firstOrFail()->url)->toBe('http://localhost/probe');
    });
});
