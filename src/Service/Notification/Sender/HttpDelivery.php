<?php

declare(strict_types=1);

namespace App\Service\Notification\Sender;

use App\Service\Notification\ChannelDeliveryException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Posts to a notification service the same careful way for every channel:
 * short timeouts, no redirects followed, and an answer read only as far as
 * an error message needs.
 */
final readonly class HttpDelivery
{
    private const int MAX_ERROR_BODY = 300;

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {}

    /**
     * @param array<string, string> $headers
     *
     * @throws ChannelDeliveryException
     */
    public function post(string $url, string $body, array $headers, string $service): void
    {
        try {
            $response = $this->httpClient->request('POST', $url, [
                'body' => $body,
                'headers' => $headers + ['User-Agent' => 'DMARCo'],
                'max_duration' => 15,
                'max_redirects' => 0,
                'timeout' => 10,
            ]);

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return;
            }

            $content = mb_substr($response->getContent(false), 0, self::MAX_ERROR_BODY);
            $retryAfter = self::retryAfter($response->getHeaders(false), $content);
        } catch (ExceptionInterface $e) {
            throw new ChannelDeliveryException(sprintf('%s could not be reached: %s', $service, $e->getMessage()), retryable: true, previous: $e);
        }

        $detail = self::errorDetail($content);
        $message = sprintf('%s answered %d%s', $service, $status, '' === $detail ? '.' : ': '.$detail);

        // Too many requests, and the server's own trouble, can pass. A refused
        // token or a deleted webhook will be refused again.
        $retryable = 429 === $status || 408 === $status || $status >= 500;

        throw new ChannelDeliveryException($message, $retryable, $retryAfter);
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private static function retryAfter(array $headers, string $content): ?int
    {
        $header = $headers['retry-after'][0] ?? null;
        if (null !== $header && is_numeric($header)) {
            return (int) ceil((float) $header);
        }

        // Discord says it in the body, in seconds.
        $decoded = json_decode($content, true);
        if (is_array($decoded) && isset($decoded['retry_after']) && is_numeric($decoded['retry_after'])) {
            return (int) ceil((float) $decoded['retry_after']);
        }

        return null;
    }

    private static function errorDetail(string $content): string
    {
        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            foreach (['error', 'message'] as $key) {
                if (isset($decoded[$key]) && is_string($decoded[$key])) {
                    return $decoded[$key];
                }
            }
        }

        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($content)));

        return mb_substr($text, 0, 200);
    }
}
