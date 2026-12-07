<?php

declare(strict_types=1);

namespace App\Tests\Api;

/**
 * The documentation is built from attributes across the whole API, so one
 * property it cannot describe breaks the page for every endpoint.
 *
 * @internal
 *
 * @coversNothing
 */
final class ApiDocTest extends ApiTestCase
{
    public function testTheDocumentDescribesTheWholeApi(): void
    {
        $response = $this->requestJson(method: 'GET', uri: '/v1/doc.json', catch: false);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('/v1/oauth/authorization', $document['paths']);
        self::assertSame('object', $document['components']['schemas']['OAuthDecisionInput']['properties']['params']['type']);
        self::assertSame(
            '#/components/schemas/PolicyOverrideReasonApi',
            $document['components']['schemas']['ReportRecordApi']['properties']['overrideReasons']['items']['$ref'],
        );
    }

    public function testThePageLoads(): void
    {
        $response = $this->requestJson(method: 'GET', uri: '/v1/doc', catch: false);

        self::assertSame(200, $response->getStatusCode());
    }
}
