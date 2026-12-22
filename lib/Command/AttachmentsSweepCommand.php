<?php

declare(strict_types=1);

/**
 * `occ ticketcheck:attachments:sweep` - report by default; deletes row-less
 * files only with an explicit --delete (BQ-W5-1) and only when older than the
 * in-flight guard age.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Command;

use OCA\Ticketcheck\Service\AttachmentCleanupService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class AttachmentsSweepCommand extends Command
{
	public function __construct(
		private readonly AttachmentCleanupService $attachmentCleanup,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('ticketcheck:attachments:sweep')
			->setDescription('Report row-less attachment files; delete them only with --delete.')
			->addOption('delete', null, InputOption::VALUE_NONE, 'Actually delete row-less files (explicit admin action)')
			->addOption('min-age', null, InputOption::VALUE_REQUIRED, 'Only delete files older than this many seconds', '7200')
			->addOption('max-ticket-dirs', null, InputOption::VALUE_REQUIRED, 'Bound the directory scan', '500')
			->addOption('ticket', null, InputOption::VALUE_REQUIRED, 'Restrict to one ticket id');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$maxDirs = (int)$input->getOption('max-ticket-dirs');
		$ticketRaw = $input->getOption('ticket');
		$ticketId = $ticketRaw !== null ? (int)$ticketRaw : null;
		$report = $this->attachmentCleanup->storageReport($maxDirs, $ticketId);
		$io->table(['Metric', 'Value'], [
			['Files without a row', (string)$report['files_without_rows']],
			['Orphan bytes', (string)$report['orphan_bytes']],
			['Rows without a file', (string)$report['rows_missing_files']],
		]);

		if (!(bool)$input->getOption('delete')) {
			$io->note('Report only. Nothing was deleted; pass --delete to remove row-less files (BQ-W5-1).');
			return Command::SUCCESS;
		}

		$result = $this->attachmentCleanup->deleteOrphanFiles((int)$input->getOption('min-age'), $maxDirs, $ticketId);
		$io->table(['Deleted', 'Skipped (young)', 'Failed'], [
			[(string)$result['deleted'], (string)$result['skipped_young'], (string)$result['failed']],
		]);

		return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
	}
}
