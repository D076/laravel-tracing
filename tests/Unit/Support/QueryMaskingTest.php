<?php

use D076\Tracing\Support\QueryMasking;
use D076\Tracing\Support\RequestParams;

/**
 * A stored URL is an audit record of what went on the wire, so masking may
 * change the value of a matching pair and nothing else: not the order, not the
 * encoding of other parameters, not repeated or valueless pairs, not the
 * fragment. Most expectations below are therefore exact strings.
 */

describe('url', function () {
    it('masks the value of a listed parameter and keeps every other byte', function () {
        expect(QueryMasking::url('https://sms.test/send?phone=79001234567&token=s3cr3t&text=a%20b+c', ['token']))
            ->toBe('https://sms.test/send?phone=79001234567&token=[REDACTED]&text=a%20b+c');
    });

    it('returns the url untouched when the list is empty', function () {
        $url = 'https://sms.test/send?token=s3cr3t';

        expect(QueryMasking::url($url, []))->toBe($url);
    });

    it('returns a url without a query string untouched', function (string $url) {
        expect(QueryMasking::url($url, ['token']))->toBe($url);
    })->with([
        'no question mark' => 'https://sms.test/send',
        'empty query' => 'https://sms.test/send?',
        'path only' => '/send',
        'question mark inside the fragment' => 'https://sms.test/send#step?token=s3cr3t',
    ]);

    it('keeps the fragment', function () {
        expect(QueryMasking::url('https://sms.test/send?token=s3cr3t#done', ['token']))
            ->toBe('https://sms.test/send?token=[REDACTED]#done');
    });

    it('masks every occurrence of a repeated parameter', function () {
        expect(QueryMasking::url('https://sms.test/send?token=one&page=2&token=two', ['token']))
            ->toBe('https://sms.test/send?token=[REDACTED]&page=2&token=[REDACTED]');
    });

    it('masks everything under a listed name', function (string $query, string $expected) {
        expect(QueryMasking::url("https://sms.test/send?{$query}", ['token']))
            ->toBe("https://sms.test/send?{$expected}");
    })->with([
        'list' => ['token[]=one&token[]=two', 'token[]=[REDACTED]&token[]=[REDACTED]'],
        'map' => ['token[a]=one&token[b][c]=two', 'token[a]=[REDACTED]&token[b][c]=[REDACTED]'],
        'encoded brackets' => ['token%5B%5D=one', 'token%5B%5D=[REDACTED]'],
    ]);

    it('reaches a nested parameter through dot notation', function () {
        expect(QueryMasking::url('https://sms.test/send?auth[token]=s3cr3t&auth%5Buser%5D=john&token=plain', ['auth.token']))
            ->toBe('https://sms.test/send?auth[token]=[REDACTED]&auth%5Buser%5D=john&token=plain');
    });

    it('matches the whole name, case-sensitively', function (string $query) {
        expect(QueryMasking::url("https://sms.test/send?{$query}", ['token']))
            ->toBe("https://sms.test/send?{$query}");
    })->with([
        'longer name' => 'access_token=s3cr3t',
        'prefix' => 'tok=s3cr3t',
        'other case' => 'Token=s3cr3t',
        'nested under another name' => 'auth[token]=s3cr3t',
    ]);

    it('recognises a percent-encoded name and keeps its encoding', function () {
        expect(QueryMasking::url('https://sms.test/send?to%6Ben=s3cr3t', ['token']))
            ->toBe('https://sms.test/send?to%6Ben=[REDACTED]');
    });

    it('names a parameter the way PHP does when it parses the query', function () {
        // parse_str turns a dot in a top-level name into an underscore, so the
        // recorded query_params know this pair as api_key.
        expect(QueryMasking::url('https://sms.test/send?api.key=s3cr3t', ['api_key']))
            ->toBe('https://sms.test/send?api.key=[REDACTED]');
    });

    it('masks the whole value, separators inside it included', function () {
        expect(QueryMasking::url('https://sms.test/send?token=a=b%26c&page=2', ['token']))
            ->toBe('https://sms.test/send?token=[REDACTED]&page=2');
    });

    it('masks a valueless or empty parameter as well', function (string $query) {
        expect(QueryMasking::url("https://sms.test/send?{$query}&page=2", ['token']))
            ->toBe('https://sms.test/send?token=[REDACTED]&page=2');
    })->with([
        'no equals sign' => 'token',
        'empty value' => 'token=',
    ]);

    it('leaves empty pairs and nameless values where they were', function () {
        expect(QueryMasking::url('https://sms.test/send?&=orphan&&token=s3cr3t&', ['token']))
            ->toBe('https://sms.test/send?&=orphan&&token=[REDACTED]&');
    });

    it('masks several listed names at once', function () {
        expect(QueryMasking::url('https://sms.test/send?api_key=k&page=2&token=t', ['token', 'api_key']))
            ->toBe('https://sms.test/send?api_key=[REDACTED]&page=2&token=[REDACTED]');
    });

    it('skips list entries that are not parameter names instead of throwing', function () {
        expect(QueryMasking::url('https://sms.test/send?token=s3cr3t&page=2', [null, 42, ['page'], '', 'token']))
            ->toBe('https://sms.test/send?token=[REDACTED]&page=2');
    });

    it('stores a url whose parameters read back masked', function () {
        $masked = QueryMasking::url('https://sms.test/send?token=s3cr3t&ids[]=1&auth[token]=x', ['token', 'auth.token']);

        expect(RequestParams::queryFromUrl($masked))->toBe([
            'token' => '[REDACTED]',
            'ids' => ['1'],
            'auth' => ['token' => '[REDACTED]'],
        ]);
    });
});

describe('inText', function () {
    it('masks the query string wherever the text quotes it', function () {
        $message = 'cURL error 28: Operation timed out after 5001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://sms.test/send?phone=7900&token=s3cr3t';

        expect(QueryMasking::inText($message, 'phone=7900&token=s3cr3t', ['token']))
            ->toBe('cURL error 28: Operation timed out after 5001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://sms.test/send?phone=7900&token=[REDACTED]');
    });

    it('catches a url whose user info was redacted before it was quoted', function () {
        $message = 'cURL error 7: Failed to connect for https://user:***@sms.test/send?token=s3cr3t';

        expect(QueryMasking::inText($message, 'token=s3cr3t', ['token']))
            ->toBe('cURL error 7: Failed to connect for https://user:***@sms.test/send?token=[REDACTED]');
    });

    it('leaves the text alone when nothing in the query is listed', function (string $query, array $maskedKeys) {
        $message = 'cURL error 7: Failed to connect for https://sms.test/send?page=2';

        expect(QueryMasking::inText($message, $query, $maskedKeys))->toBe($message);
    })->with([
        'no listed parameter' => ['page=2', ['token']],
        'empty list' => ['page=2', []],
        'no query string' => ['', ['token']],
    ]);
});
