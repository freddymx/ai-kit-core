<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use SolutionForest\AiKit\Ingestion\IngestionService;
use SolutionForest\AiKit\Models\Collection;
use SolutionForest\AiKit\Models\Document;

uses(RefreshDatabase::class);

function urlCollection(): Collection
{
    return Collection::create(['name' => 'Web', 'slug' => 'web']);
}

it('blocks private and reserved targets', function (string $url): void {
    Http::fake();

    expect(fn () => app(IngestionService::class)->createFromUrl(urlCollection(), $url))
        ->toThrow(RuntimeException::class, 'private or reserved');

    Http::assertNothingSent();
    expect(Document::count())->toBe(0);
})->with([
    'loopback' => 'http://127.0.0.1/secret',
    'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
    'private 10/8' => 'http://10.0.0.5/',
    'private 192.168/16' => 'http://192.168.1.10/',
    'ipv6 loopback' => 'http://[::1]/',
]);

it('blocks non-http schemes before any request', function (): void {
    Http::fake();

    expect(fn () => app(IngestionService::class)->createFromUrl(urlCollection(), 'ftp://93.184.216.34/file'))
        ->toThrow(RuntimeException::class, 'Only http and https');

    Http::assertNothingSent();
});

it('ingests a public target', function (): void {
    Http::fake([
        'http://93.184.216.34/*' => Http::response('<html><head><title>Public</title></head><body>Hello</body></html>'),
    ]);

    $document = app(IngestionService::class)->createFromUrl(urlCollection(), 'http://93.184.216.34/page', sync: true);

    expect($document->title)->toBe('Public');
});

it('re-validates every redirect hop', function (): void {
    Http::fake([
        'http://93.184.216.34/start' => Http::response('', 302, [
            'Location' => 'http://169.254.169.254/latest/meta-data/',
        ]),
        '*' => Http::response('should not be reached'),
    ]);

    expect(fn () => app(IngestionService::class)->createFromUrl(urlCollection(), 'http://93.184.216.34/start'))
        ->toThrow(RuntimeException::class, 'private or reserved');

    Http::assertSentCount(1);
});

it('follows a relative redirect on a public host', function (): void {
    Http::fake([
        'http://93.184.216.34/start' => Http::response('', 301, ['Location' => '/final']),
        'http://93.184.216.34/final' => Http::response('<html><head><title>Final</title></head><body>Hello</body></html>'),
    ]);

    $document = app(IngestionService::class)->createFromUrl(urlCollection(), 'http://93.184.216.34/start', sync: true);

    expect($document->title)->toBe('Final');
});

it('stops after the configured number of redirects', function (): void {
    config()->set('ai-kit.ingestion.url.max_redirects', 1);

    Http::fake([
        'http://93.184.216.34/a' => Http::response('', 302, ['Location' => '/b']),
        'http://93.184.216.34/b' => Http::response('', 302, ['Location' => '/c']),
    ]);

    expect(fn () => app(IngestionService::class)->createFromUrl(urlCollection(), 'http://93.184.216.34/a'))
        ->toThrow(RuntimeException::class, 'redirected too many times');

    Http::assertSentCount(2);
});

it('rejects responses over the size limit', function (): void {
    config()->set('ai-kit.ingestion.url.max_bytes', 10);

    Http::fake(['*' => Http::response(str_repeat('x', 50))]);

    expect(fn () => app(IngestionService::class)->createFromUrl(urlCollection(), 'http://93.184.216.34/big'))
        ->toThrow(RuntimeException::class, 'size limit');
});

it('can be relaxed for internal knowledge bases', function (): void {
    config()->set('ai-kit.ingestion.url.allow_private', true);

    Http::fake([
        'http://127.0.0.1/*' => Http::response('<html><head><title>Internal</title></head><body>Hello</body></html>'),
    ]);

    $document = app(IngestionService::class)->createFromUrl(urlCollection(), 'http://127.0.0.1/wiki', sync: true);

    expect($document->title)->toBe('Internal');
});
