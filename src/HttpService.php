<?php

declare(strict_types=1);

namespace BorrowedData;

final readonly class HttpService implements Service
{
    /**
     * @param string $url with {name} where the name belongs, for example https://tides.example/ports/{name}
     * @param list<string> $headers for example a key: ['Authorization: Bearer ...']
     * @param \Closure(string): bool|null $accept looks at a body with status 200. Some services send a web page there
     *                                           when they are in trouble, and we would keep it for a day
     */
    public function __construct(
        private string $url,
        private int $timeoutMs = 2_000,
        private int $connectMs = 500,
        private array $headers = [],
        private int $maxBytes = 1_000_000,
        private ?\Closure $accept = null,
    ) {
    }

    public function ask(string $name): ?string
    {
        $wait = null;
        $body = '';
        $tooLong = false;
        $request = curl_init(str_replace('{name}', rawurlencode($name), $this->url));
        if ($request === false) {
            throw new Unavailable('The address is not valid');
        }
        curl_setopt_array($request, [
            CURLOPT_TIMEOUT_MS => $this->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectMs,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $this->headers,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$wait): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $wait = self::milliseconds(trim(substr($line, 12)));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($_, string $part) use (&$body, &$tooLong): int {
                $body .= $part;
                $tooLong = strlen($body) > $this->maxBytes;

                return $tooLong ? 0 : strlen($part);
            },
        ]);
        if (curl_exec($request) === false) {
            throw new Unavailable($tooLong ? "The answer is longer than $this->maxBytes bytes" : curl_error($request));
        }
        $code = curl_getinfo($request, CURLINFO_RESPONSE_CODE);

        if ($code === 404 || $code === 410) {
            return null;
        }
        if ($code !== 200) {
            throw new Unavailable("The service answered $code", $wait);
        }
        if ($this->accept !== null && !($this->accept)($body)) {
            throw new Unavailable('The service answered 200, but not with what we asked for');
        }

        return $body;
    }

    /** Retry-After holds seconds or a date (RFC 9110, section 10.2.3). */
    public static function milliseconds(string $retryAfter): ?int
    {
        if (ctype_digit($retryAfter)) {
            // Longer numbers do not fit into an integer. Rules::$longestPauseMs shortens them later.
            return (int) substr($retryAfter, 0, 12) * 1_000;
        }
        $at = strtotime($retryAfter);

        return $at === false ? null : max(0, $at - time()) * 1_000;
    }
}
