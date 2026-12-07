<?php

declare(strict_types=1);

namespace App\Command\Mcp;

use App\Enum\Mcp\McpTokenScope;
use App\Repository\Platform\PlatformSettingsRepository;
use App\Service\Mcp\McpAccessTokens;
use App\Service\Platform\PlatformSettingsProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:mcp:token:create',
    description: 'Make a token an AI assistant signs in to the MCP endpoint with, and print it once',
)]
final class CreateMcpTokenCommand extends Command
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly PlatformSettingsRepository $settingsRepository,
        private readonly McpAccessTokens $tokens,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::OPTIONAL, 'A name to tell the token by', 'Default')
            ->addOption('write', null, InputOption::VALUE_NONE, 'Let the token use the tools that change something, not only read')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Switch the MCP endpoint on as well')
            ->addOption('quiet-token', null, InputOption::VALUE_NONE, 'Print the token alone, for a script to read')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $name = trim((string) $input->getArgument('name'));
        if ('' === $name || mb_strlen($name) > 100 || 1 === preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            $io->error('Give the token a name of up to 100 characters.');

            return Command::INVALID;
        }

        if ($input->getOption('enable')) {
            $settings = $this->settings->settings();
            $settings->setMcpEnabled(true);
            $this->settingsRepository->save($settings);
        }

        [, $token] = $this->tokens->create($name, $input->getOption('write') ? McpTokenScope::READ_WRITE : McpTokenScope::READ);

        if ($input->getOption('quiet-token')) {
            $output->writeln($token);

            return Command::SUCCESS;
        }

        $io->success(sprintf('Made the MCP token "%s". It is shown this once:', $name));
        $io->writeln($token);

        if (!$this->settings->isMcpEnabled()) {
            $io->note('The MCP endpoint is off. Switch it on in Platform, or run this again with --enable.');
        }

        return Command::SUCCESS;
    }
}
