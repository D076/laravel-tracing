<?php

/*
 * Recorded parameters are compared with toEqual, not toBe: the JSON columns are
 * read back with their keys in whatever order the backend stores them — pgsql
 * `jsonb` and MySQL `json` both normalise it, SQLite keeps the written order —
 * and only the pairs are part of the contract, never their order.
 */

use D076\Tracing\Models\OutgoingRequest;
use D076\Tracing\Models\TracingRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('tracing.enabled', true);
    config()->set('tracing.driver', 'database');
    config()->set('tracing.ignore_paths', []);
    config()->set('tracing.masked_query_params', ['token']);
    config()->set('tracing.outgoing.enabled', true);
    config()->set('tracing.outgoing.driver', 'database');
    config()->set('tracing.outgoing.ignore_urls', []);
    config()->set('tracing.outgoing.masked_query_params', ['token']);
});

describe('inbound request', function () {
    beforeEach(function () {
        Route::get('/search', fn () => response('ok'));
    });

    it('masks a listed parameter in both the url and query_params', function () {
        $this->get('/search?token=s3cr3t&page=2')->assertOk();

        $record = TracingRequest::firstOrFail();

        expect($record->url)->toBe('http://localhost/search?page=2&token=[REDACTED]')
            ->and($record->query_params)->toEqual(['page' => '2', 'token' => '[REDACTED]']);
    });

    it('masks a nested parameter addressed by dot notation', function () {
        config()->set('tracing.masked_query_params', ['filter.token']);

        $this->get('/search?filter[token]=s3cr3t&filter[city]=msk&token=plain')->assertOk();

        $record = TracingRequest::firstOrFail();

        expect($record->url)->not->toContain('s3cr3t')
            ->and($record->url)->toContain('token=plain')
            ->and($record->query_params)->toEqual([
                'filter' => ['token' => '[REDACTED]', 'city' => 'msk'],
                'token' => 'plain',
            ]);
    });

    it('masks every value of a listed array parameter', function () {
        $this->get('/search?token[]=s3cr3t-one&token[]=s3cr3t-two&page=2')->assertOk();

        $record = TracingRequest::firstOrFail();

        expect($record->url)->not->toContain('s3cr3t')
            ->and($record->query_params)->toEqual(['token' => '[REDACTED]', 'page' => '2']);
    });

    it('records the query as it came when the list is empty', function () {
        config()->set('tracing.masked_query_params', []);

        $this->get('/search?token=s3cr3t')->assertOk();

        $record = TracingRequest::firstOrFail();

        expect($record->url)->toBe('http://localhost/search?token=s3cr3t')
            ->and($record->query_params)->toEqual(['token' => 's3cr3t']);
    });

    it('leaves a url without a query string alone', function () {
        $this->get('/search')->assertOk();

        $record = TracingRequest::firstOrFail();

        expect($record->url)->toBe('http://localhost/search')
            ->and($record->query_params)->toBeNull();
    });
});

describe('outgoing request', function () {
    it('masks a listed parameter in the stored url and keeps the rest as sent', function () {
        Http::fake(['*' => Http::response('ok', 200)]);

        Http::get('https://sms.example.com/send?phone=79001234567&token=s3cr3t&text=%D0%9F%D1%80%D0%B8%D0%B2%D0%B5%D1%82');

        expect(OutgoingRequest::firstOrFail()->url)
            ->toBe('https://sms.example.com/send?phone=79001234567&token=[REDACTED]&text=%D0%9F%D1%80%D0%B8%D0%B2%D0%B5%D1%82');
    });

    it('masks a parameter passed to the client as a query array', function () {
        Http::fake(['*' => Http::response('ok', 200)]);

        Http::get('https://sms.example.com/send', ['token' => 's3cr3t', 'phone' => '79001234567']);

        $url = OutgoingRequest::firstOrFail()->url;

        expect($url)->not->toContain('s3cr3t')
            ->and($url)->toContain('token=[REDACTED]')
            ->and($url)->toContain('phone=79001234567');
    });

    it('shows the masked value in the detail view', function () {
        Gate::define('viewTracing', fn ($user = null) => true);
        Http::fake(['*' => Http::response('ok', 200)]);

        Http::get('https://sms.example.com/send?token=s3cr3t&phone=79001234567');

        $detail = $this->getJson('/tracing/api/outgoing/' . OutgoingRequest::firstOrFail()->id)
            ->assertOk()
            ->json('data');

        expect($detail['query_params'])->toBe(['token' => '[REDACTED]', 'phone' => '79001234567'])
            ->and($detail['url'])->not->toContain('s3cr3t');
    });

    it('masks the url quoted in the message of a failed connection', function () {
        Http::fake(function () {
            throw new ConnectException(
                'cURL error 28: Operation timed out after 5001 milliseconds for https://sms.example.com/send?token=s3cr3t&phone=79001234567',
                new Psr7Request('GET', 'https://sms.example.com/send?token=s3cr3t&phone=79001234567'),
            );
        });

        try {
            Http::get('https://sms.example.com/send?token=s3cr3t&phone=79001234567');
        } catch (ConnectionException) {
            // Laravel marshals the Guzzle ConnectException into a ConnectionException — expected.
        }

        $record = OutgoingRequest::firstOrFail();

        expect($record->exception_message)
            ->toBe('cURL error 28: Operation timed out after 5001 milliseconds for https://sms.example.com/send?token=[REDACTED]&phone=79001234567')
            ->and($record->url)->not->toContain('s3cr3t');
    });

    it('masks the url it logs when the record cannot be written', function () {
        Log::spy();
        Schema::drop('tracing_outgoing_requests');
        Http::fake(['*' => Http::response('ok', 200)]);

        Http::get('https://sms.example.com/send?token=s3cr3t');

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'failed to persist outgoing request')
                && $context['url'] === 'https://sms.example.com/send?token=[REDACTED]')
            ->once();
    });

    it('stores the url as sent when the list is empty', function () {
        config()->set('tracing.outgoing.masked_query_params', []);
        Http::fake(['*' => Http::response('ok', 200)]);

        Http::get('https://sms.example.com/send?token=s3cr3t');

        expect(OutgoingRequest::firstOrFail()->url)->toBe('https://sms.example.com/send?token=s3cr3t');
    });

    it('is configured apart from the inbound list', function () {
        config()->set('tracing.masked_query_params', ['token']);
        config()->set('tracing.outgoing.masked_query_params', ['api_key']);
        Http::fake(['*' => Http::response('ok', 200)]);

        Http::get('https://sms.example.com/send?token=plain&api_key=s3cr3t');

        expect(OutgoingRequest::firstOrFail()->url)
            ->toBe('https://sms.example.com/send?token=plain&api_key=[REDACTED]');
    });
});
