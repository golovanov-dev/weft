<?php

declare(strict_types=1);

namespace Golovanov\Weft\Http;

use Golovanov\Weft\Observability\ErrorHandler;
use Golovanov\Weft\Observability\Trace;

/**
 * cURL HTTP client for outbound requests: SSL verification on, short timeouts, JSON body and
 * decoding, and request/response events on the trace (log => true; the response body is never
 * traced).
 *
 * Each request carries `X-Request-Id: <trace id>` so the receiving service can tie its records to
 * this page's trace. It is left out when the caller sends its own X-Request-Id, with
 * requestId => false, and with log => false while no trace is running (the call does not start one).
 *
 * `ok` is true only when a response arrived, its status is below 400 and, with decodeJson, its
 * body is valid JSON. `status` and the (decoded) `body` are returned either way.
 *
 * batch() sends several requests at once (curl_multi) and waits for the slowest one instead of the
 * sum of them; request() is a batch of one.
 *
 * @phpstan-type Options array{
 *   method?: string, headers?: array<int, string>, timeout?: int, connectTimeout?: int,
 *   sslVerify?: bool, body?: mixed, json?: bool, decodeJson?: bool, log?: bool, requestId?: bool
 * }
 * @phpstan-type BatchRequest array{
 *   url: string, method?: string, headers?: array<int, string>, timeout?: int, connectTimeout?: int,
 *   sslVerify?: bool, body?: mixed, json?: bool, decodeJson?: bool, log?: bool, requestId?: bool
 * }
 * @phpstan-type Result array{
 *   ok: bool, status: int, headers: array<string, string>, error: string|null, body: mixed, info?: array<string, mixed>
 * }
 * @phpstan-type TransportRequest array{
 *   method: string, url: string, headers: list<string>, body: ?string,
 *   timeout: int, connectTimeout: int, sslVerify: bool
 * }
 * @phpstan-type TransportResponse array{
 *   status: int, headers: array<string, string>, body: string|false, error: string, elapsed?: float,
 *   info?: array<string, mixed>
 * }
 * @phpstan-type Prepared array{transport: TransportRequest, log: bool, decodeJson: bool, traceUrl: string, traceQuery: array<string, mixed>}
 */
final class HttpClient
{
    /**
     * Transport seam: null means curl_multi. It gets the requests of a batch as a list and returns a
     * response for each, keyed by the request's position in that list (in any key order). Tests
     * replace it (through reflection) to answer without a network; `body` false means no response
     * arrived, `error` is the transport's message, `elapsed` is how long that request took in seconds
     * (left out when the transport does not know).
     *
     * @var null|\Closure(list<TransportRequest>): array<int, TransportResponse>
     */
    private static ?\Closure $transport = null;

    public function __construct(
        private int $timeout = 8,
        private int $connectTimeout = 5,
        private bool $sslVerify = true,
    ) {
    }

    /**
     * @param Options $options
     * @return Result
     */
    public function request(string $url, array $options = []): array
    {
        if ($url === '') {
            throw new \InvalidArgumentException('URL is required');
        }
        return $this->batch([['url' => $url] + $options])[0];
    }

    /**
     * Send the requests in parallel and return `key => result`, each result shaped as request()'s,
     * in the order of $requests. Every request has its own options and timeouts, its own
     * X-Request-Id and its own trace events; one failing (network, timeout, status, JSON) leaves
     * the others as they are. Trace order: every http_out_request in input order before anything is
     * sent, then every http_out_response in input order once the whole batch is done, each with that
     * request's own duration in `duration_ms`.
     *
     * @template K of array-key
     * @param array<K, BatchRequest> $requests `key => ['url' => ..., ...request() options]`
     * @return array<K, Result>
     * @throws \InvalidArgumentException when a request has no url; nothing is sent then
     */
    public function batch(array $requests): array
    {
        foreach ($requests as $key => $request) {
            if (!is_string($request['url'] ?? null) || $request['url'] === '') {
                throw new \InvalidArgumentException('URL is required (request ' . var_export($key, true) . ')');
            }
        }
        if ($requests === []) {
            return [];
        }

        $prepared = array_map($this->prepare(...), $requests);
        $responses = (self::$transport ?? self::curl(...))(array_column($prepared, 'transport'));

        $out = [];
        $i = 0;
        foreach ($prepared as $key => $request) {
            $out[$key] = self::result($request, $responses[$i++]);
        }
        return $out;
    }

    /**
     * Normalize one request's options into what the transport sends, and trace it.
     *
     * @param BatchRequest $request
     * @return Prepared
     */
    private function prepare(array $request): array
    {
        $opt = array_merge([
            'method' => 'GET',
            'headers' => [],
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
            'sslVerify' => $this->sslVerify,
            'body' => null,
            'json' => true,
            'decodeJson' => true,
            'log' => true,
            'requestId' => true,
        ], $request);

        $url = $request['url'];
        $method = strtoupper((string) $opt['method']);
        $json = (bool) $opt['json'];
        $log = (bool) $opt['log'];

        // Headers: strip any caller Content-Type, then set ours.
        $headers = array_filter(
            is_array($opt['headers']) ? $opt['headers'] : [],
            static fn(string $h): bool => stripos($h, 'content-type:') !== 0
        );
        $contentType = $json ? 'application/json' : 'application/x-www-form-urlencoded';
        $headers[] = 'Content-Type: ' . $contentType;

        // The trace id, unless the caller set its own or the call would have to start a trace for it.
        if (
            (bool) $opt['requestId']
            && ($log || Trace::isActive())
            && !array_filter($headers, static fn(string $h): bool => stripos($h, 'x-request-id:') === 0)
        ) {
            $headers[] = 'X-Request-Id: ' . Trace::id();
        }

        $postData = null;
        if ($opt['body'] !== null) {
            $body = $opt['body'];
            $postData = $json
                ? (is_array($body) ? (string) json_encode($body) : (string) $body)
                : (is_array($body) ? http_build_query($body) : (string) $body);
        }

        // The trace gets the URL without its query string and the query parsed, masked by key.
        [$traceUrl, $traceQuery] = Trace::splitQuery($url);
        $traceQuery = $traceQuery !== [] ? ['query' => $traceQuery] : [];

        if ($log) {
            Trace::event('http_out_request', [
                'url' => $traceUrl,
                ...$traceQuery,
                'method' => $method,
                'ssl_verify' => (bool) $opt['sslVerify'],
                // A string body sent with json off is the caller's own format (XML, text): it is
                // labelled urlencoded only because every non-JSON body is, so it is not parsed as a form.
                'body' => $postData === null
                    ? null
                    : Trace::body($postData, $contentType, parseForm: is_array($opt['body'])),
            ]);
        }

        return [
            'transport' => [
                'method' => $method,
                'url' => $url,
                'headers' => array_values($headers),
                'body' => $postData,
                'timeout' => (int) $opt['timeout'],
                'connectTimeout' => (int) $opt['connectTimeout'],
                'sslVerify' => (bool) $opt['sslVerify'],
            ],
            'log' => $log,
            'decodeJson' => (bool) $opt['decodeJson'],
            'traceUrl' => $traceUrl,
            'traceQuery' => $traceQuery,
        ];
    }

    /**
     * Turn the transport's response into request()'s result, and trace it.
     *
     * @param Prepared $request
     * @param TransportResponse $response
     * @return Result
     */
    private static function result(array $request, array $response): array
    {
        $status = $response['status'];
        $received = $response['body'] !== false && $response['error'] === '';
        $bodyOut = $response['body'] === false ? '' : $response['body'];
        $invalidJson = false;

        if ($received && $request['decodeJson'] && $bodyOut !== '') {
            $decoded = json_decode($bodyOut, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $bodyOut = $decoded;
            } else {
                $invalidJson = true;
            }
        }

        $error = match (true) {
            !$received => $response['error'] !== '' ? $response['error'] : 'HTTP request failed',
            $status >= 400 => 'HTTP ' . $status,
            $invalidJson => 'Invalid JSON in response',
            default => null,
        };

        $out = [
            'ok' => $error === null,
            'status' => $status,
            'headers' => $response['headers'],
            'error' => $error,
            'body' => $bodyOut,
        ];
        if (ErrorHandler::debug()) {
            $out['info'] = $response['info'] ?? [];
        }

        if ($request['log']) {
            Trace::event('http_out_response', [
                'url' => $request['traceUrl'],
                ...$request['traceQuery'],
                'ok' => $out['ok'],
                'status' => $status,
                'error' => $error,
                // This request's own duration, as the transport measured it: in a batch every
                // response is traced after the slowest one, so the event time does not show it.
                ...(isset($response['elapsed']) ? ['duration_ms' => round($response['elapsed'] * 1000, 2)] : []),
            ]);
        }

        return $out;
    }

    /** @param array<string, mixed>|null $query */
    public function get(string $url, ?array $query = null, array $options = []): array
    {
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return $this->request($url, ['method' => 'GET'] + $options);
    }

    public function post(string $url, mixed $body, array $options = []): array
    {
        return $this->request($url, ['method' => 'POST', 'body' => $body] + $options);
    }

    /**
     * curl_multi transport: every request on its own handle, all running at once, each bounded by
     * its own timeouts. A handle's outcome comes from curl_multi_info_read(), so a failed request
     * gets its own error even when curl_error() of the handle is empty.
     *
     * @param list<TransportRequest> $requests
     * @return array<int, TransportResponse>
     */
    private static function curl(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        $index = []; // spl_object_id of a handle => its request's position
        $headers = [];
        $responses = [];

        foreach ($requests as $i => $request) {
            $ch = curl_init($request['url']);
            if ($ch === false) {
                $responses[$i] = ['status' => 0, 'headers' => [], 'body' => false, 'error' => 'curl_init() failed'];
                continue;
            }
            $headers[$i] = [];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $request['timeout'],
                CURLOPT_CONNECTTIMEOUT => $request['connectTimeout'],
                CURLOPT_HTTPHEADER => $request['headers'],
                CURLOPT_HEADERFUNCTION => static function ($_ch, string $line) use (&$headers, $i): int {
                    $pos = strpos($line, ':');
                    if ($pos !== false) {
                        // A header sent twice (two X-Robots-Tag lines) keeps both values, comma-joined
                        // as HTTP combines a repeated field (RFC 9110, 5.3).
                        $name = trim(substr($line, 0, $pos));
                        $value = trim(substr($line, $pos + 1));
                        $headers[$i][$name] = isset($headers[$i][$name]) ? $headers[$i][$name] . ', ' . $value : $value;
                    }
                    return strlen($line);
                },
            ]);
            if (!$request['sslVerify']) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            }
            if ($request['method'] === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
            } else {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $request['method']);
            }
            if ($request['body'] !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $request['body']);
            }
            curl_multi_add_handle($multi, $ch);
            $handles[$i] = $ch;
            $index[spl_object_id($ch)] = $i;
        }

        // Run until every handle is done. Each has a timeout, so the loop ends; select() waits for
        // activity, and when it cannot (-1) a short sleep keeps the loop from spinning.
        $results = [];
        do {
            $status = curl_multi_exec($multi, $running);
            while (($done = curl_multi_info_read($multi)) !== false) {
                $results[$index[spl_object_id($done['handle'])]] = $done['result'];
            }
            if ($status !== CURLM_OK || $running === 0) {
                break;
            }
            if (curl_multi_select($multi, 1.0) === -1) {
                usleep(5000);
            }
        } while (true);

        foreach ($handles as $i => $ch) {
            $result = $results[$i] ?? null;
            $error = match (true) {
                $result === null => 'curl_multi_exec() failed: ' . curl_multi_strerror($status),
                $result !== CURLE_OK => curl_error($ch) ?: (string) curl_strerror($result),
                default => '',
            };
            $body = $error === '' ? curl_multi_getcontent($ch) : null;
            $responses[$i] = [
                'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'headers' => $headers[$i],
                'body' => is_string($body) ? $body : false,
                'error' => $error,
                // A handle the failed multi loop never finished has no duration of its own.
                ...($result === null ? [] : ['elapsed' => (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)]),
                'info' => curl_getinfo($ch) ?: [],
            ];
            curl_multi_remove_handle($multi, $ch);
        }
        curl_multi_close($multi);

        return $responses;
    }
}
