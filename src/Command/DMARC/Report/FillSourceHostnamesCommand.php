<?php

declare(strict_types=1);

namespace App\Command\DMARC\Report;

use App\Service\IpLookup\SourceHostnameLookup;
use App\Service\Platform\PlatformSettingsProvider;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Records stored before reverse DNS was asked have no name for their source.
 * This asks DNS once for every such address and writes the answer into all
 * its records without one. The name is today's, not the one the address had
 * when the report was sent.
 */
#[AsCommand(
    name: 'app:dmarc:record:fill-hostnames',
    description: 'Look up the reverse DNS name and sending service of stored records that have none',
)]
final class FillSourceHostnamesCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SourceHostnameLookup $hostnameLookup,
        private readonly PlatformSettingsProvider $settings,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Ask about this many addresses at most');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->settings->ipLookupEnabled()) {
            $io->warning('IP lookup is switched off on the Platform page, so no address is sent to DNS.');

            return Command::SUCCESS;
        }

        $limit = $input->getOption('limit');
        $sql = 'SELECT DISTINCT source_ip FROM report_record WHERE source_ip_info_hostname IS NULL ORDER BY source_ip';
        if (null !== $limit) {
            $sql .= ' LIMIT '.max(1, (int) $limit);
        }

        /** @var list<string> $addresses */
        $addresses = $this->connection->fetchFirstColumn($sql);
        if ([] === $addresses) {
            $io->success('Every record already has its source\'s name, or none was found for it.');

            return Command::SUCCESS;
        }

        $named = 0;
        $records = 0;
        $io->progressStart(count($addresses));
        foreach ($addresses as $address) {
            $io->progressAdvance();

            try {
                $result = $this->hostnameLookup->lookup($address);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (null === $result['hostname']) {
                continue;
            }

            ++$named;
            $records += (int) $this->connection->executeStatement(
                'UPDATE report_record
                 SET source_ip_info_hostname = :hostname,
                     source_ip_info_hostname_verified = :verified,
                     source_ip_info_service = :service
                 WHERE source_ip = :address AND source_ip_info_hostname IS NULL',
                [
                    'hostname' => mb_substr($result['hostname'], 0, 255),
                    'verified' => $result['hostnameVerified'],
                    'service' => $result['service'],
                    'address' => $address,
                ],
                ['verified' => ParameterType::BOOLEAN],
            );
        }
        $io->progressFinish();

        $io->success(sprintf(
            '%d of %d addresses have a name in reverse DNS; %d records updated.',
            $named,
            count($addresses),
            $records,
        ));

        return Command::SUCCESS;
    }
}
