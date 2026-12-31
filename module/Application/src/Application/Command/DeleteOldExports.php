<?php

namespace Application\Command;

use Application\Model\TempMailTable;
use Application\Service\TempFile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DeleteOldExports extends Command
{
    public function __construct(private TempMailTable $tempMailTable)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Delete the exports and PDFs older than 7 days');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // A queued email still needs its PDF
        $deleted = TempFile::deleteOld($this->tempMailTable->pendingAttachments());
        $output->writeln(date('Y-m-d H:i:s') . ' Old exports deleted: ' . $deleted);
        return Command::SUCCESS;
    }
}
