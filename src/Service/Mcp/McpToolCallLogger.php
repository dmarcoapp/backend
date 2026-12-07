<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use Mcp\Event\RequestEvent;
use Mcp\Schema\Request\CallToolRequest;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * Logs every tool an assistant calls, with the token or connected app it
 * came through, so the operator can tell afterwards which assistant changed
 * what. The MCP SDK
 * hands it each request as an event; everything else passes through.
 */
final readonly class McpToolCallLogger implements EventDispatcherInterface
{
    public function __construct(
        private McpCaller $caller,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function dispatch(object $event): object
    {
        if (!$event instanceof RequestEvent) {
            return $event;
        }

        $request = $event->getRequest();
        if ($request instanceof CallToolRequest) {
            $this->logger->info('MCP tool called', [
                'arguments' => $request->arguments,
                'caller' => $this->caller->name,
                'callerId' => $this->caller->id,
                'tool' => $request->name,
                'via' => $this->caller->via,
            ]);
        }

        return $event;
    }
}
