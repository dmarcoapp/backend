<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\DMARC\Domain;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Entity\User\BlocklistEntry;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\DKIMAlign;
use App\Enum\DMARC\SPFAlign;
use App\Enum\DMARC\SPFResult;

/**
 * @internal
 *
 * @coversNothing
 */
final class DomainDeleteTest extends ApiIntegrationTestCase
{
    private const string PASSWORD = 'Str0ngPassw0rd!@#';

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
        $this->entityManager->createQuery('DELETE FROM '.BlocklistEntry::class)->execute();
        $this->removeAccounts();
    }

    public function testDeleteRemovesTheDomainWithItsReportsOnly(): void
    {
        $token = $this->signIn();
        $domain = $this->domainWithReports('gone.example', 2);
        $this->domainWithReports('kept.example', 1);

        $response = $this->requestJson(
            method: 'DELETE',
            uri: '/v1/dmarc/domains/'.$domain->getId(),
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['blocklisted' => false, 'deletedReportCount' => 2], $payload);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(Domain::class)->findOneBy(['domain' => 'gone.example']));
        self::assertSame(0, $this->entityManager->getRepository(Report::class)->count(['domain' => 'gone.example']));
        self::assertSame(1, $this->entityManager->getRepository(Report::class)->count(['domain' => 'kept.example']));
        self::assertSame(1, $this->entityManager->getRepository(Email::class)->count([]));
        self::assertSame(1, $this->entityManager->getRepository(ReportRecord::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(BlocklistEntry::class)->count([]));
    }

    public function testDeleteCanPutTheDomainOnTheBlocklist(): void
    {
        $token = $this->signIn();
        $domain = $this->domainWithReports('Gone.Example', 1);

        $response = $this->requestJson(
            method: 'DELETE',
            uri: '/v1/dmarc/domains/'.$domain->getId(),
            payload: ['blocklist' => true],
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['blocklisted' => true, 'deletedReportCount' => 1], $payload);

        $this->entityManager->clear();
        $entries = $this->entityManager->getRepository(BlocklistEntry::class)->findAll();
        self::assertCount(1, $entries);
        self::assertSame('gone.example', $entries[0]->getPattern());

        $list = $this->requestJson(method: 'GET', uri: '/v1/blocklist', headers: $this->authorizeHeaders($token));
        $listPayload = json_decode((string) $list->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('domain', $listPayload['items'][0]['kind']);
    }

    public function testDeleteKeepsAnExistingBlocklistEntry(): void
    {
        $token = $this->signIn();
        $this->entityManager->persist(new BlocklistEntry('gone.example'));
        $domain = $this->domainWithReports('gone.example', 0);

        $response = $this->requestJson(
            method: 'DELETE',
            uri: '/v1/dmarc/domains/'.$domain->getId(),
            payload: ['blocklist' => true],
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
        $this->entityManager->clear();
        self::assertSame(1, $this->entityManager->getRepository(BlocklistEntry::class)->count([]));
    }

    public function testDeleteNeedsAnAccount(): void
    {
        $domain = $this->domainWithReports('gone.example', 0);

        $response = $this->requestJson(method: 'DELETE', uri: '/v1/dmarc/domains/'.$domain->getId());

        self::assertSame(401, $response->getStatusCode());
        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->getRepository(Domain::class)->findOneBy(['domain' => 'gone.example']));
    }

    public function testTheDomainShowsWhenItBecameInactive(): void
    {
        $token = $this->signIn();
        $domain = new Domain('expired.example');
        $domain->setLastChecked(new \DateTimeImmutable());
        $domain->recordMissingFromDns(new \DateTimeImmutable('-2 days'));
        $domain->recordMissingFromDns(new \DateTimeImmutable('-1 day'));
        $domain->recordMissingFromDns(new \DateTimeImmutable());
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/dmarc/domains/'.$domain->getId(),
            headers: $this->authorizeHeaders($token),
        );

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotNull($payload['inactiveSince']);
        self::assertNotNull($payload['missingSince']);
    }

    private function signIn(): string
    {
        $this->createAccount('owner@example.com', self::PASSWORD);

        return $this->login('owner@example.com', self::PASSWORD);
    }

    private function domainWithReports(string $name, int $reportCount): Domain
    {
        $domain = new Domain($name);
        $domain->setLastChecked(new \DateTimeImmutable());
        $this->entityManager->persist($domain);

        for ($i = 0; $i < $reportCount; ++$i) {
            $email = new Email()
                ->setCreatedAt(new \DateTimeImmutable())
                ->setFromAddress('reporter@example.org')
                ->setToAddress('reports@example.org')
                ->setMessageId(sprintf('<%s-%d@example.org>', $name, $i))
                ->setAttachmentFilename('report.xml')
                ->setAttachmentContentType('application/xml')
            ;
            $report = new Report()
                ->setEmail($email)
                ->setDomain($name)
                ->setReportId(sprintf('%s-%d', $name, $i))
                ->setReportingOrganization('Example')
                ->setBeginDate(new \DateTimeImmutable('2026-11-30'))
            ;
            $record = new ReportRecord()
                ->setReport($report)
                ->setSourceIp('192.0.2.1')
                ->setCount(1)
                ->setDisposition(DispositionType::NONE)
                ->setDkimAlign(DKIMAlign::PASS)
                ->setSpfAlign(SPFAlign::PASS)
                ->setSpfAuth(SPFResult::PASS)
            ;
            $this->entityManager->persist($email);
            $this->entityManager->persist($report);
            $this->entityManager->persist($record);
        }

        $this->entityManager->flush();

        return $domain;
    }
}
