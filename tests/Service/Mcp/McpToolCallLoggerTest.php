<?php

declare(strict_types=1);

namespace App\Tests\Service\Mcp;

use App\Entity\Mcp\McpAccessToken;
use App\Service\Mcp\McpCaller;
use App\Service\Mcp\McpToolCallLogger;
use Mcp\Event\RequestEvent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * @internal
 */
#[CoversClass(McpToolCallLogger::class)]
final class McpToolCallLoggerTest extends TestCase
{
    public function testLogsEachToolCallWithItsCaller(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
        $dispatcher = new McpToolCallLogger(McpCaller::fromToken(new McpAccessToken('Claude', 'lookup', 'hash')), $logger);
        $session = $this->createStub(SessionInterface::class);

        $call = new RequestEvent(new CallToolRequest('add_blocklist_entry', ['pattern' => 'example.com']), $session);
        self::assertSame($call, $dispatcher->dispatch($call));
        $dispatcher->dispatch(new RequestEvent(new ListToolsRequest(), $session));
        $dispatcher->dispatch(new \stdClass());

        self::assertCount(1, $logger->records);
        [$level, $message, $context] = $logger->records[0];
        self::assertSame('info', $level);
        self::assertSame('MCP tool called', $message);
        self::assertSame('add_blocklist_entry', $context['tool']);
        self::assertSame('Claude', $context['caller']);
        self::assertSame('token', $context['via']);
        self::assertSame(['pattern' => 'example.com'], $context['arguments']);
    }
}
