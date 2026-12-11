<?php

declare(strict_types=1);

namespace Golovanov\Weft\Tests\Http;

use Golovanov\Weft\Http\HttpClient;
use Golovanov\Weft\Observability\Trace;
use Golovanov\Weft\Tests\TestCase;

/**
 * What a call returns for the response it gets, and what the trace keeps about it: the body as
 * HttpClient hands it to Trace::body() (how a body is parsed and masked is TraceTest's) and the
 * URL with its query string parsed out. The transport is a closure, so no network is involved; the
 * one test of the curl transport itself reads a local file:// URL.
 */
final class HttpClientTest extends TestCase
{
    private const URL = 'https://crm.example/leads';

    protected function setUp(): void
    {
        parent::setUp();
        self::fakeHttp(static fn(): array => ['body' => '{"id":1}']);
    }

    /** @return array{0: array<string, mixed>, 1: string} data of an event of the current trace, and its raw line */
    private function outgoing(string $event): array
    {
        $id = Trace::id();
        Trace::flush();
        foreach (glob(Trace::directory() . '/*.jsonl') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $record = json_decode($line, true);
                if (is_array($record) && ($record['trace_id'] ?? null) === $id && ($record['event'] ?? null) === $event) {
                    return [$record['data'], $line];
                }
            }
        }
        $this->fail($event . ' was not written');
    }

    public function testErrorStatusIsNotOkAndKeepsStatusAndBody(): void
    {
        self::fakeHttp(static fn(): array => ['status' => 503, 'body' => '{"error":"maintenance"}']);

        $response = (new HttpClient())->get(self::URL);

        $this->assertFalse($response['ok']);
        $this->assertSame(503, $response['status']);
        $this->assertSame('HTTP 503', $response['error']);
        $this->assertSame(['error' => 'maintenance'], $response['body']);
        $this->assertFalse($this->outgoing('http_out_response')[0]['ok']);
    }

    public function testBodyIsParsedByDefault(): void
    {
        (new HttpClient())->post(self::URL, ['name' => 'Ann', 'email' => 'ann@example.com']);

        $this->assertSame(
            ['size' => 40, 'content_type' => 'application/json', 'data' => ['name' => 'Ann', 'email' => 'ann@example.com']],
            $this->outgoing('http_out_request')[0]['body'],
        );
    }

    public function testArrayBodyWithJsonOffIsParsedAsAFormAndMaskedByKey(): void
    {
        (new HttpClient())->post(self::URL, ['name' => 'Ann', 'password' => 's3cret'], ['json' => false]);

        [$data, $line] = $this->outgoing('http_out_request');
        $this->assertSame('application/x-www-form-urlencoded', $data['body']['content_type']);
        $this->assertSame(['name' => 'Ann', 'password' => '[REDACTED]'], $data['body']['data']);
        $this->assertStringNotContainsString('s3cret', $line);
    }

    public function testStringBodyWithJsonOffIsLoggedAsTheRawString(): void
    {
        $xml = '<?xml version="1.0"?><lead><name>Ann</name></lead>';

        (new HttpClient())->post(self::URL, $xml, ['json' => false]);

        $body = $this->outgoing('http_out_request')[0]['body'];
        $this->assertSame('application/x-www-form-urlencoded', $body['content_type'], 'what is sent does not change');
        $this->assertSame($xml, $body['data']);
    }

    public function testJsonStringBodyWithJsonOffIsStillParsed(): void
    {
        (new HttpClient())->post(self::URL, '{"name":"Ann","password":"s3cret"}', ['json' => false]);

        [$data, $line] = $this->outgoing('http_out_request');
        $this->assertSame(['name' => 'Ann', 'password' => '[REDACTED]'], $data['body']['data']);
        $this->assertStringNotContainsString('s3cret', $line);
    }

    public function testUrlIsLoggedWithoutItsQueryAndTheQueryIsMaskedByKey(): void
    {
        (new HttpClient())->get(self::URL, ['page' => '2', 'api_key' => 'k3y-value']);

        foreach (['http_out_request', 'http_out_response'] as $event) {
            [$data, $line] = $this->outgoing($event);
            $this->assertSame(self::URL, $data['url'], $event);
            $this->assertSame(['page' => '2', 'api_key' => '[REDACTED]'], $data['query'], $event);
            $this->assertStringNotContainsString('k3y-value', $line, $event);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string> the X-Request-Id lines the transport got
     */
    private static function requestIdHeaders(array $options = []): array
    {
        $sent = [];
        self::fakeHttp(static function (array $request) use (&$sent): array {
            $sent = $request['headers'];
            return ['body' => '{}'];
        });

        (new HttpClient())->get(self::URL, null, $options);

        return array_values(array_filter($sent, static fn(string $h): bool => stripos($h, 'x-request-id:') === 0));
    }

    public function testRequestCarriesTheTraceId(): void
    {
        $sent = self::requestIdHeaders();

        $this->assertSame(['X-Request-Id: ' . Trace::id()], $sent);
    }

    public function testCallersOwnRequestIdWins(): void
    {
        $this->assertSame(['x-request-id: upstream-7'], self::requestIdHeaders(['headers' => ['x-request-id: upstream-7']]));
    }

    public function testRequestIdOffSendsNoHeader(): void
    {
        $this->assertSame([], self::requestIdHeaders(['requestId' => false]));
    }

    public function testUntracedCallWithoutATraceSendsNoHeaderAndStartsNone(): void
    {
        $this->assertSame([], self::requestIdHeaders(['log' => false]));
        $this->assertFalse(Trace::isActive());
    }

    public function testUntracedCallInsideATraceCarriesItsId(): void
    {
        $id = Trace::id();

        $this->assertSame(['X-Request-Id: ' . $id], self::requestIdHeaders(['log' => false]));
    }

    public function testCallersHeaderWithALongerNameIsNotTheirRequestId(): void
    {
        $this->assertSame(['X-Request-Id: ' . Trace::id()], self::requestIdHeaders(['headers' => ['X-Request-Id-Foo: x']]));
    }

    /**
     * Replace the transport with $transport, which gets the whole batch; $batches collects what it got.
     *
     * @param \Closure(list<array<string, mixed>>): array<int, array<string, mixed>> $transport
     * @param list<list<array<string, mixed>>> $batches
     */
    private static function batchTransport(\Closure $transport, ?array &$batches = null): void
    {
        $batches = [];
        (new \ReflectionProperty(HttpClient::class, 'transport'))->setValue(
            null,
            static function (array $requests) use ($transport, &$batches): array {
                $batches[] = $requests;
                return $transport($requests);
            },
        );
    }

    /** @return array{status: int, headers: array<string, string>, body: string|false, error: string} */
    private static function answer(string $body, int $status = 200): array
    {
        return ['status' => $status, 'headers' => [], 'body' => $body, 'error' => ''];
    }

    public function testBatchReturnsResultsByKeyInInputOrderWhateverOrderTheyArriveIn(): void
    {
        // The last request answers first: the transport keys responses by position, not by arrival.
        self::batchTransport(static function (array $requests): array {
            $responses = [];
            foreach (array_reverse($requests, true) as $i => $request) {
                $responses[$i] = self::answer((string) json_encode(['url' => $request['url']]));
            }
            return $responses;
        });

        $results = (new HttpClient())->batch([
            'rates' => ['url' => 'https://api.example/rates'],
            7 => ['url' => 'https://api.example/seven'],
            'news' => ['url' => 'https://api.example/news'],
        ]);

        $this->assertSame(['rates', 7, 'news'], array_keys($results));
        $this->assertSame('https://api.example/rates', $results['rates']['body']['url']);
        $this->assertSame('https://api.example/seven', $results[7]['body']['url']);
        $this->assertSame('https://api.example/news', $results['news']['body']['url']);
    }

    public function testEachRequestOfABatchKeepsItsOwnOptions(): void
    {
        self::batchTransport(static fn(array $requests): array => array_map(
            static fn(array $r): array => self::answer($r['method'] === 'POST' ? '{"saved":true}' : 'plain text'),
            $requests,
        ), $batches);

        $results = (new HttpClient())->batch([
            'save' => ['url' => self::URL, 'method' => 'post', 'body' => ['name' => 'Ann'], 'timeout' => 3],
            'page' => ['url' => self::URL . '/1', 'decodeJson' => false, 'json' => false, 'body' => ['q' => 'x']],
        ]);

        [$save, $page] = $batches[0];
        $this->assertSame(['POST', '{"name":"Ann"}', 3], [$save['method'], $save['body'], $save['timeout']]);
        $this->assertSame(['GET', 'q=x', 8], [$page['method'], $page['body'], $page['timeout']]);
        $this->assertContains('Content-Type: application/x-www-form-urlencoded', $page['headers']);
        $this->assertSame(['saved' => true], $results['save']['body']);
        $this->assertSame('plain text', $results['page']['body']);
        $this->assertTrue($results['page']['ok']);
    }

    public function testOneFailingRequestLeavesTheOthersAlone(): void
    {
        self::fakeHttp(static fn(array $r): array => match (basename($r['url'])) {
            'down' => ['status' => 0, 'body' => false, 'error' => 'Operation timed out after 2000 milliseconds'],
            'broken' => ['status' => 503, 'body' => '{"error":"maintenance"}'],
            'garbled' => ['body' => '{not json'],
            default => ['body' => '{"id":1}'],
        });

        $results = (new HttpClient())->batch([
            'down' => ['url' => self::URL . '/down', 'timeout' => 2],
            'broken' => ['url' => self::URL . '/broken'],
            'garbled' => ['url' => self::URL . '/garbled'],
            'fine' => ['url' => self::URL . '/fine'],
        ]);

        $this->assertSame(
            [
                'down' => [false, 'Operation timed out after 2000 milliseconds'],
                'broken' => [false, 'HTTP 503'],
                'garbled' => [false, 'Invalid JSON in response'],
                'fine' => [true, null],
            ],
            array_map(static fn(array $r): array => [$r['ok'], $r['error']], $results),
        );
        $this->assertSame(['id' => 1], $results['fine']['body']);
    }

    public function testEachRequestIsTracedRequestsFirstThenResponsesInInputOrder(): void
    {
        $id = Trace::id();

        (new HttpClient())->batch([
            'a' => ['url' => 'https://api.example/a'],
            'quiet' => ['url' => 'https://api.example/quiet', 'log' => false],
            'b' => ['url' => 'https://api.example/b?token=t0ken-value'],
        ]);

        $events = array_values(array_filter(
            $this->traceEvents($id),
            static fn(array $e): bool => str_starts_with((string) ($e['event'] ?? ''), 'http_out_'),
        ));
        $this->assertSame(
            [
                ['http_out_request', 'https://api.example/a'],
                ['http_out_request', 'https://api.example/b'],
                ['http_out_response', 'https://api.example/a'],
                ['http_out_response', 'https://api.example/b'],
            ],
            array_map(static fn(array $e): array => [$e['event'], $e['data']['url']], $events),
        );
        $this->assertSame(['token' => '[REDACTED]'], $events[1]['data']['query']);
    }

    public function testEachResponseOfABatchIsTracedWithItsOwnDuration(): void
    {
        $id = Trace::id();
        self::fakeHttp(static fn(array $r): array => match (basename($r['url'])) {
            'slow' => ['elapsed' => 1.2345678],
            'fast' => ['elapsed' => 0.0421],
            'down' => ['status' => 0, 'body' => false, 'error' => 'Operation timed out', 'elapsed' => 2.0004912],
            default => [],
        });

        (new HttpClient())->batch([
            ['url' => self::URL . '/slow'],
            ['url' => self::URL . '/fast'],
            ['url' => self::URL . '/down'],
            ['url' => self::URL . '/unknown'],
        ]);

        $responses = array_values(array_filter(
            $this->traceEvents($id),
            static fn(array $e): bool => ($e['event'] ?? null) === 'http_out_response',
        ));
        $this->assertSame(
            [
                ['slow', 1234.57],
                ['fast', 42.1],
                ['down', 2000.49],
                ['unknown', null],
            ],
            array_map(
                static fn(array $e): array => [basename($e['data']['url']), $e['data']['duration_ms'] ?? null],
                $responses,
            ),
        );
        $this->assertArrayNotHasKey('duration_ms', $responses[3]['data'], 'no duration from the transport, no field');
    }

    public function testSingleRequestIsTracedWithItsDurationOnlyWhenTheTransportGivesIt(): void
    {
        $id = Trace::id();
        self::fakeHttp(static fn(): array => ['body' => '{"id":1}', 'elapsed' => 0.31234]);
        (new HttpClient())->get(self::URL . '/timed');
        self::fakeHttp(static fn(): array => ['body' => '{"id":1}']);
        (new HttpClient())->get(self::URL . '/untimed');

        $responses = array_column(array_column(array_filter(
            $this->traceEvents($id),
            static fn(array $e): bool => ($e['event'] ?? null) === 'http_out_response',
        ), 'data'), null, 'url');
        $this->assertSame(312.34, $responses[self::URL . '/timed']['duration_ms'] ?? null);
        $this->assertArrayNotHasKey('duration_ms', $responses[self::URL . '/untimed']);
    }

    /**
     * curl's own timing reaches the trace: the real transport, on a file:// URL instead of a network.
     * Only the duration is checked; the file is a temporary one, so the repository path does not matter.
     */
    public function testCurlTransportGivesTheDuration(): void
    {
        if (!in_array('file', curl_version()['protocols'] ?? [], true)) {
            $this->markTestSkipped('curl is built without the file protocol');
        }
        $file = tempnam(sys_get_temp_dir(), 'weft');
        $this->assertIsString($file, 'a temporary file for the request');
        try {
            $path = str_replace('\\', '/', $file);
            if (preg_match('~^[A-Za-z0-9/._:-]+$~', $path) !== 1) {
                $this->markTestSkipped('the temporary path is not usable in a file:// URL (spaces or non-ASCII): ' . $path);
            }
            (new \ReflectionProperty(HttpClient::class, 'transport'))->setValue(null, null);

            (new HttpClient())->get('file://' . (str_starts_with($path, '/') ? '' : '/') . $path, options: ['decodeJson' => false]);

            $traced = $this->outgoing('http_out_response')[0];
            $this->assertArrayHasKey('duration_ms', $traced);
            $this->assertIsNumeric($traced['duration_ms']);
        } finally {
            unlink($file);
        }
    }

    public function testEachRequestOfABatchCarriesTheTraceIdUnlessItOptsOut(): void
    {
        self::batchTransport(static fn(array $requests): array => array_map(static fn(): array => self::answer('{}'), $requests), $batches);

        (new HttpClient())->batch([
            ['url' => self::URL . '/1'],
            ['url' => self::URL . '/2', 'requestId' => false],
            ['url' => self::URL . '/3', 'log' => false],
        ]);

        $ids = array_map(
            static fn(array $r): array => array_values(array_filter($r['headers'], static fn(string $h): bool => stripos($h, 'x-request-id:') === 0)),
            $batches[0],
        );
        $this->assertSame([['X-Request-Id: ' . Trace::id()], [], ['X-Request-Id: ' . Trace::id()]], $ids);
    }

    public function testEmptyBatchSendsNothing(): void
    {
        self::batchTransport(static fn(): array => [], $batches);

        $this->assertSame([], (new HttpClient())->batch([]));
        $this->assertSame([], $batches);
    }

    public function testRequestWithoutUrlFailsTheBatchBeforeAnythingIsSent(): void
    {
        self::batchTransport(static fn(array $requests): array => array_map(static fn(): array => self::answer('{}'), $requests), $batches);

        try {
            (new HttpClient())->batch(['ok' => ['url' => self::URL], 'missing' => ['method' => 'POST']]);
            $this->fail('no exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("'missing'", $e->getMessage());
        }
        $this->assertSame([], $batches);
        $this->assertFalse(Trace::isActive(), 'no event was traced');
    }

    public function testRequestIsABatchOfOne(): void
    {
        self::batchTransport(static fn(array $requests): array => [self::answer('{"id":1}')], $batches);

        $response = (new HttpClient())->get(self::URL);

        $this->assertCount(1, $batches);
        $this->assertSame([self::URL], array_column($batches[0], 'url'));
        $this->assertSame(['id' => 1], $response['body']);
    }
}
