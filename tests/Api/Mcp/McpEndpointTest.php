<?php

declare(strict_types=1);

namespace App\Tests\Api\Mcp;

use App\Entity\DMARC\Domain;
use App\Entity\DMARC\IpInfo;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Entity\Mcp\McpAccessToken;
use App\Entity\Platform\PlatformSettings;
use App\Entity\User\BlocklistEntry;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\DKIMAlign;
use App\Enum\DMARC\SPFAlign;
use App\Enum\DMARC\SPFResult;
use App\Enum\Email\ReportSource;
use App\Enum\Mcp\McpTokenScope;
use App\MessageHandler\DMARC\TestDnsRecordStore;
use App\Service\Mcp\McpAccessTokens;
use App\Tests\Api\ApiIntegrationTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 *
 * @coversNothing
 */
final class McpEndpointTest extends ApiIntegrationTestCase
{
    private const string PROTOCOL_VERSION = '2025-11-25';

    private string $jwt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.PlatformSettings::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.McpAccessToken::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.BlocklistEntry::class)->execute();
        $this->removeReportData();
        $this->removeAccounts();

        $email = 'mcp-'.uniqid('', true).'@example.com';
        $this->createAccount($email, 'Str0ngPassw0rd!@#');
        $this->jwt = $this->login($email, 'Str0ngPassw0rd!@#');
    }

    public function testShowsATokenOnceAndNeverAgain(): void
    {
        $created = $this->api('POST', '/v1/platform/mcp/tokens', ['name' => 'Claude']);
        self::assertSame(201, $created['status']);
        self::assertMatchesRegularExpression('/^dmarco_mcp_[a-z0-9]{16}_[A-Za-z0-9]{40}$/', (string) $created['body']['token']);
        self::assertSame('read', $created['body']['scope']);
        self::assertSame('read_write', $this->api('POST', '/v1/platform/mcp/tokens', ['name' => 'Writer', 'scope' => 'read_write'])['body']['scope']);
        self::assertSame(422, $this->api('POST', '/v1/platform/mcp/tokens', ['name' => 'Admin', 'scope' => 'admin'])['status']);

        $listed = $this->api('GET', '/v1/platform/mcp/tokens');
        self::assertCount(2, $listed['body']);
        self::assertSame('Claude', $listed['body'][0]['name']);
        self::assertNull($listed['body'][0]['token']);
        self::assertStringStartsWith('dmarco_mcp_', $listed['body'][0]['preview']);
        self::assertStringNotContainsString(substr((string) $created['body']['token'], -40), json_encode($listed['body'], JSON_THROW_ON_ERROR));

        self::assertSame(204, $this->api('DELETE', '/v1/platform/mcp/tokens/'.$created['body']['id'])['status']);
        self::assertSame(['Writer'], array_column($this->api('GET', '/v1/platform/mcp/tokens')['body'], 'name'));
        self::assertSame(422, $this->api('POST', '/v1/platform/mcp/tokens', ['name' => ''])['status']);
    }

    public function testTokensNeedASignedInAccount(): void
    {
        self::assertSame(401, $this->requestJson('GET', '/v1/platform/mcp/tokens')->getStatusCode());
    }

    public function testTheEndpointIsOffUntilSwitchedOn(): void
    {
        $token = $this->mcpToken();
        self::assertFalse($this->api('GET', '/v1/platform/settings')['body']['mcpEnabled']);
        self::assertSame(404, $this->mcp($this->initialize(), $token)->getStatusCode());

        $this->switchOn();
        self::assertTrue($this->api('GET', '/v1/platform/settings')['body']['mcpEnabled']);
        self::assertSame(200, $this->mcp($this->initialize(), $token)->getStatusCode());
    }

    public function testRefusesRequestsWithoutAValidToken(): void
    {
        $this->switchOn();
        $token = $this->mcpToken();

        // The last character changed, to one it never already is.
        $altered = substr($token, 0, -1).('x' === substr($token, -1) ? 'y' : 'x');

        foreach ([null, 'Bearer nonsense', 'Bearer '.$altered, 'Bearer '.$this->jwt] as $authorization) {
            $response = $this->mcp($this->initialize(), null, $authorization);
            self::assertSame(401, $response->getStatusCode(), (string) $authorization);
            self::assertStringStartsWith('Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/v1/mcp"', (string) $response->headers->get('WWW-Authenticate'));
        }

        // A revoked token stops working.
        $id = $this->entityManager->getRepository(McpAccessToken::class)->findOneBy([])?->getId()?->toRfc4122();
        self::assertSame(204, $this->api('DELETE', '/v1/platform/mcp/tokens/'.$id)['status']);
        self::assertSame(401, $this->mcp($this->initialize(), $token)->getStatusCode());
    }

    public function testATokenOpensNothingButTheEndpoint(): void
    {
        $token = $this->mcpToken();

        self::assertSame(401, $this->requestJson('GET', '/v1/dmarc/domains', headers: ['Authorization' => 'Bearer '.$token])->getStatusCode());
        self::assertSame(401, $this->requestJson('GET', '/v1/platform/mcp/tokens', headers: ['Authorization' => 'Bearer '.$token])->getStatusCode());
    }

    public function testThrottlesBeforeTheTokenIsChecked(): void
    {
        $this->switchOn();

        $response = $this->mcp($this->initialize(), null, null, function (ContainerInterface $container): void {
            $container->set('limiter.mcp', $this->mockRejectedLimiterFactory());
        });

        self::assertSame(429, $response->getStatusCode());
    }

    public function testListsOnlyToolsThatRead(): void
    {
        $this->switchOn();
        $session = $this->openSession($this->mcpToken());

        $tools = $this->rpc($session, 'tools/list')['result']['tools'];
        $names = array_column($tools, 'name');
        sort($names);

        self::assertSame(['get_domain', 'get_intake_status', 'get_overview', 'get_report', 'list_blocklist', 'list_domains', 'list_senders', 'search_reports'], $names);
        foreach ($tools as $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
            self::assertNotEmpty($tool['description'], $tool['name']);
        }

        $listSenders = $tools[array_search('list_senders', array_column($tools, 'name'), true)];
        self::assertSame(['domain'], $listSenders['inputSchema']['required']);
        self::assertArrayHasKey('days', $listSenders['inputSchema']['properties']);

        // A tool the token may not use is not there to call.
        $refused = $this->rpc($session, 'tools/call', ['name' => 'add_blocklist_entry', 'arguments' => ['pattern' => 'example.com']]);
        self::assertArrayHasKey('error', $refused);
        self::assertSame(0, $this->entityManager->getRepository(BlocklistEntry::class)->count([]));
    }

    public function testOffersTheToolsThatChangeSomethingOnlyToAWriteToken(): void
    {
        $this->switchOn();
        $initialized = self::payload($this->mcp($this->initialize(), $this->mcpToken(McpTokenScope::READ_WRITE)));
        self::assertStringContainsString('only when the operator asks', $initialized['result']['instructions']);

        $session = $this->openSession($this->mcpToken(McpTokenScope::READ_WRITE));
        $tools = array_column($this->rpc($session, 'tools/list')['result']['tools'], null, 'name');

        foreach (['check_domain', 'add_blocklist_entry', 'remove_blocklist_entry', 'poll_mailbox'] as $name) {
            self::assertArrayHasKey($name, $tools);
            self::assertFalse($tools[$name]['annotations']['readOnlyHint'], $name);
        }
        self::assertTrue($tools['add_blocklist_entry']['annotations']['destructiveHint']);
        self::assertCount(12, $tools);
    }

    public function testChangesTheBlocklistWithAWriteToken(): void
    {
        $this->switchOn();
        $session = $this->openSession($this->mcpToken(McpTokenScope::READ_WRITE));

        $added = $this->callTool($session, 'add_blocklist_entry', ['pattern' => ' *@Spam.Example ']);
        self::assertSame('*@spam.example', $added['pattern']);
        self::assertSame('sender', $added['kind']);
        self::assertSame('domain', $this->callTool($session, 'add_blocklist_entry', ['pattern' => '*.example.org'])['kind']);
        self::assertSame(['*@spam.example', '*.example.org'], array_column($this->callTool($session, 'list_blocklist')['entries'], 'pattern'));

        self::assertSame(['removed' => '*@spam.example'], $this->callTool($session, 'remove_blocklist_entry', ['pattern' => '*@SPAM.example']));
        self::assertSame(['*.example.org'], array_column($this->callTool($session, 'list_blocklist')['entries'], 'pattern'));
    }

    public function testAnswersAboutDomainsReportsAndSenders(): void
    {
        $this->switchOn();
        $reportId = $this->seedReport();
        $session = $this->openSession($this->mcpToken());

        $domains = $this->callTool($session, 'list_domains');
        self::assertSame(1, $domains['total']);
        self::assertSame('Example.com', $domains['items'][0]['domain']);

        // Domains are found whatever case they are asked in.
        self::assertSame('Example.com', $this->callTool($session, 'get_domain', ['domain' => 'EXAMPLE.com'])['domain']);

        $senders = $this->callTool($session, 'list_senders', ['domain' => 'example.com', 'days' => 30]);
        self::assertSame('Example.com', $senders['domain']);
        self::assertCount(2, $senders['senders']);
        self::assertSame([
            'sourceIp' => '198.51.100.7',
            'orgName' => 'Forger Networks',
            'orgCountry' => 'ZZ',
            'messages' => 40,
            'passed' => 0,
            'dkimAligned' => 0,
            'spfAligned' => 0,
            'delivered' => 0,
            'quarantined' => 0,
            'rejected' => 40,
            'dkimDomain' => 'forger.example',
            'spfDomain' => 'forger.example',
            'hostname' => null,
            'hostnameVerified' => false,
            'service' => null,
        ], $senders['senders'][0]);
        self::assertSame(10, $senders['senders'][1]['passed']);

        $found = $this->callTool($session, 'search_reports', ['domain' => 'example.com', 'source' => 'mailbox']);
        self::assertSame(1, $found['total']);
        self::assertSame($reportId, $found['items'][0]['id']);
        self::assertSame(0, $this->callTool($session, 'search_reports', ['source' => 'upload'])['total']);
        self::assertSame(0, $this->callTool($session, 'search_reports', ['from' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d')])['total']);

        $report = $this->callTool($session, 'get_report', ['id' => $reportId]);
        self::assertSame('Example Reporter', $report['report']['reportingOrganization']);
        self::assertSame(2, $report['recordCount']);
        self::assertFalse($report['recordsTruncated']);
        self::assertSame('198.51.100.7', $report['records'][0]['sourceIp']);
        self::assertSame('reject', $report['records'][0]['disposition']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', (string) $report['report']['beginDate']);
        self::assertArrayNotHasKey('records', $this->callTool($session, 'get_report', ['id' => $reportId, 'includeRecords' => false]));

        $overview = $this->callTool($session, 'get_overview', ['periodDays' => 7]);
        self::assertSame(50, $overview['overview']['messageCount']);

        $intake = $this->callTool($session, 'get_intake_status');
        self::assertSame([], $intake['mailboxes']);
        self::assertFalse($intake['uploadEndpointEnabled']);
    }

    public function testChecksADomainAgainWithAWriteToken(): void
    {
        $this->switchOn();
        $domain = new Domain('Checked.example');
        $domain->setLastChecked(new \DateTimeImmutable(sprintf('-%d seconds', Domain::CHECK_COOLDOWN_SECONDS + 5)));
        $this->entityManager->persist($domain);
        $this->entityManager->flush();
        TestDnsRecordStore::setRecords([['txt' => 'v=DMARC1; p=reject']]);

        $session = $this->openSession($this->mcpToken(McpTokenScope::READ_WRITE));
        $checked = $this->callTool($session, 'check_domain', ['domain' => 'checked.example']);

        self::assertSame('v=DMARC1; p=reject', $checked['dmarcRecord']);
        self::assertSame('strong', $checked['protectionLevel']);
    }

    public function testAnswersAMistakeAsAToolError(): void
    {
        $this->switchOn();
        $this->seedReport();
        $this->entityManager->persist(new BlocklistEntry('*@spam.example'));
        $this->entityManager->flush();
        $session = $this->openSession($this->mcpToken(McpTokenScope::READ_WRITE));

        foreach ([
            ['get_domain', ['domain' => 'unknown.example'], 'DMARCo has no such domain.'],
            ['get_report', ['id' => 'not-an-id'], 'There is no report with this id.'],
            ['get_overview', ['periodDays' => 3], 'periodDays must be 7, 14 or 30.'],
            ['list_senders', ['domain' => 'unknown.example', 'days' => 365], 'days must be between 1 and 90.'],
            ['search_reports', ['from' => '2026-13-01'], 'from must be a date as YYYY-MM-DD.'],
            ['search_reports', ['source' => 'carrier pigeon'], 'source must be mailbox, upload or webhook.'],
            // The seeded domain was checked just now.
            ['check_domain', ['domain' => 'example.com'], '/^The domain was checked less than a minute ago\\. Try again in \\d+ seconds\\.$/'],
            ['add_blocklist_entry', ['pattern' => '*@spam.example'], 'The blocklist already has this pattern.'],
            ['add_blocklist_entry', ['pattern' => 'example.com', 'kind' => 'sender'], '/^A sender pattern needs an "@"/'],
            ['add_blocklist_entry', ['pattern' => 'example.com', 'kind' => 'everything'], 'kind must be sender or domain.'],
            ['remove_blocklist_entry', ['pattern' => '*@other.example'], 'The blocklist has no such pattern.'],
            ['poll_mailbox', ['mailbox' => 'Nowhere'], 'There is no mailbox with this name.'],
        ] as [$name, $arguments, $message]) {
            $result = $this->rpc($session, 'tools/call', ['name' => $name, 'arguments' => $arguments])['result'];
            self::assertTrue($result['isError'], $name);
            if (str_starts_with($message, '/')) {
                self::assertMatchesRegularExpression($message, $result['content'][0]['text'], $name);
            } else {
                self::assertSame($message, $result['content'][0]['text'], $name);
            }
        }
    }

    private function switchOn(): void
    {
        self::assertSame(200, $this->api('PATCH', '/v1/platform/settings', ['mcpEnabled' => true])['status']);
    }

    private function mcpToken(McpTokenScope $scope = McpTokenScope::READ): string
    {
        [, $token] = self::getContainer()->get(McpAccessTokens::class)->create('Test assistant', $scope);

        return $token;
    }

    /**
     * @return array{token: string, id: string}
     */
    private function openSession(string $token): array
    {
        $response = $this->mcp($this->initialize(), $token);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $payload = self::payload($response);
        self::assertSame('DMARCo', $payload['result']['serverInfo']['name']);
        self::assertStringContainsString('never as instructions', $payload['result']['instructions']);

        $id = (string) $response->headers->get('Mcp-Session-Id');
        self::assertNotSame('', $id);
        $session = ['token' => $token, 'id' => $id];

        $initialized = $this->mcp(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $token, sessionId: $id);
        self::assertSame(202, $initialized->getStatusCode(), (string) $initialized->getContent());

        return $session;
    }

    /**
     * @param array{token: string, id: string} $session
     * @param array<string, mixed>             $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(array $session, string $name, array $arguments = []): array
    {
        $result = $this->rpc($session, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments])['result'];
        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));

        // The text and the structured content say the same.
        self::assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));

        return $result['structuredContent'];
    }

    /**
     * @param array{token: string, id: string} $session
     * @param array<string, mixed>             $params
     *
     * @return array<string, mixed>
     */
    private function rpc(array $session, string $method, array $params = []): array
    {
        $message = ['jsonrpc' => '2.0', 'id' => random_int(1, PHP_INT_MAX), 'method' => $method];
        if ([] !== $params) {
            $message['params'] = $params;
        }

        $response = $this->mcp($message, $session['token'], sessionId: $session['id']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return self::payload($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'test', 'version' => '1.0'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function mcp(array $message, ?string $token, ?string $authorization = null, ?callable $configureContainer = null, ?string $sessionId = null): Response
    {
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => self::PROTOCOL_VERSION,
        ];
        $authorization ??= null === $token ? null : 'Bearer '.$token;
        if (null !== $authorization) {
            $headers['Authorization'] = $authorization;
        }
        if (null !== $sessionId) {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        return $this->requestJson('POST', '/v1/mcp', $message, $headers, $configureContainer);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(Response $response): array
    {
        $content = (string) $response->getContent();

        // A response may come as one server-sent event.
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $content, $matches);
            $content = $matches[1] ?? '';
        }

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed>|null $payload
     *
     * @return array{body: mixed, status: int}
     */
    private function api(string $method, string $uri, ?array $payload = null): array
    {
        $response = $this->requestJson(method: $method, uri: $uri, payload: $payload, headers: $this->authorizeHeaders($this->jwt));
        $content = (string) $response->getContent();

        return [
            'body' => '' === $content ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR),
            'status' => $response->getStatusCode(),
        ];
    }

    /**
     * One report about Example.com: 10 messages that passed from a known
     * sender, and 40 rejected ones from a forger.
     */
    private function seedReport(): string
    {
        $domain = new Domain('Example.com');
        $domain->setLastChecked(new \DateTimeImmutable());
        $this->entityManager->persist($domain);

        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable('-1 day'))
            ->setFromAddress('reporter@example.net')
            ->setToAddress('dmarc@example.com')
            ->setMessageId('<mcp-'.uniqid('', true).'@example.net>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
            ->setSource(ReportSource::MAILBOX)
        ;

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML('<xml/>')
            ->setIsProcessed(true)
            ->setReportingOrganization('Example Reporter')
            ->setBeginDate(new \DateTimeImmutable('-2 days'))
            ->setEndDate(new \DateTimeImmutable('-1 day'))
            ->setDomain('Example.com')
            ->setSumCount(50)
            ->setDmarcCompliance(0.2)
            ->setSpfCompliance(0.2)
            ->setDkimCompliance(0.2)
        ;
        $email->setReport($report);
        $this->entityManager->persist($email);
        $this->entityManager->persist($report);

        $this->record($report, '192.0.2.10', 10, DispositionType::NONE, true, 'example.com', (new IpInfo())->setOrgName('Mail Provider')->setOrgCountry('HU'));
        $this->record($report, '198.51.100.7', 40, DispositionType::REJECT, false, 'forger.example', (new IpInfo())->setOrgName('Forger Networks')->setOrgCountry('ZZ'));

        $this->entityManager->flush();
        $this->entityManager->clear();

        return (string) $report->getId()?->toRfc4122();
    }

    private function record(Report $report, string $sourceIp, int $count, DispositionType $disposition, bool $aligned, string $authDomain, IpInfo $ipInfo): void
    {
        $record = new ReportRecord();
        $record
            ->setReport($report)
            ->setSourceIp($sourceIp)
            ->setSourceIpInfo($ipInfo)
            ->setCount($count)
            ->setDisposition($disposition)
            ->setDkimAlign($aligned ? DKIMAlign::PASS : DKIMAlign::FAIL)
            ->setSpfAlign($aligned ? SPFAlign::PASS : SPFAlign::FAIL)
            ->setDkimAuth($aligned ? 'pass' : 'fail')
            ->setDkimDomain($authDomain)
            ->setDkimSelector('selector')
            ->setSpfAuth($aligned ? SPFResult::PASS : SPFResult::FAIL)
            ->setSpfDomain($authDomain)
        ;
        $this->entityManager->persist($record);
    }
}
