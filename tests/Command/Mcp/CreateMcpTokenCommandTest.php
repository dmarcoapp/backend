<?php

declare(strict_types=1);

namespace App\Tests\Command\Mcp;

use App\Entity\Mcp\McpAccessToken;
use App\Entity\Platform\PlatformSettings;
use App\Enum\Mcp\McpTokenScope;
use App\Service\Mcp\McpAccessTokens;
use App\Service\Platform\PlatformSettingsProvider;
use App\Tests\Api\ApiIntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 *
 * @coversNothing
 */
final class CreateMcpTokenCommandTest extends ApiIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.PlatformSettings::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.McpAccessToken::class)->execute();
    }

    public function testPrintsATokenThatSignsIn(): void
    {
        $tester = $this->tester();
        $tester->execute(['name' => 'Claude', '--quiet-token' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $token = trim($tester->getDisplay());
        self::assertMatchesRegularExpression('/^dmarco_mcp_[a-z0-9]{16}_[A-Za-z0-9]{40}$/', $token);
        self::assertSame('Claude', self::getContainer()->get(McpAccessTokens::class)->authenticate('Bearer '.$token)?->getName());
        self::assertSame(McpTokenScope::READ, self::getContainer()->get(McpAccessTokens::class)->authenticate('Bearer '.$token)?->getScope());
        self::assertFalse(self::getContainer()->get(PlatformSettingsProvider::class)->isMcpEnabled());
    }

    public function testMakesAWriteTokenWhenAsked(): void
    {
        $tester = $this->tester();
        $tester->execute(['--write' => true, '--quiet-token' => true]);

        self::assertSame(McpTokenScope::READ_WRITE, self::getContainer()->get(McpAccessTokens::class)->authenticate('Bearer '.trim($tester->getDisplay()))?->getScope());
    }

    public function testSwitchesTheEndpointOnWhenAsked(): void
    {
        $tester = $this->tester();
        $tester->execute(['--enable' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertTrue(self::getContainer()->get(PlatformSettingsProvider::class)->isMcpEnabled());
        self::assertStringNotContainsString('The MCP endpoint is off', $tester->getDisplay());
    }

    public function testRefusesANameWithControlCharacters(): void
    {
        $tester = $this->tester();
        $tester->execute(['name' => "two\nlines"]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame(0, $this->entityManager->getRepository(McpAccessToken::class)->count([]));
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('app:mcp:token:create'));
    }
}
