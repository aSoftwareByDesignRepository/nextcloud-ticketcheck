<?php

declare(strict_types=1);

/**
 * `occ ticketcheck:attachments:report` - read-only attachment storage report
 * (PM-09-AC5): rows vs files vs bytes and both orphan directions.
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

class AttachmentsReportCommand extends Command
{
	public function __construct(
		private readonly AttachmentCleanupService $attachmentCleanup,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('ticketcheck:attachments:report')
			->setDescription('Report attachment storage (rows, files, bytes, orphans). Read-only.')
			->addOption('json', null, InputOption::VALUE_NONE, 'Machine-readable JSON output')
			->addOption('max-ticket-dirs', null, InputOption::VALUE_REQUIRED, 'Bound the directory scan', '500')
			->addOption('ticket', null, InputOption::VALUE_REQUIRED, 'Restrict to one ticket id');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$ticketRaw = $input->getOption('ticket');
		$report = $this->attachmentCleanup->storageReport(
			(int)$input->getOption('max-ticket-dirs'),
			$ticketRaw !== null ? (int)$ticketRaw : null,
		);
		if ((bool)$input->getOption('json')) {
			$output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
			return Command::SUCCESS;
		}
		$io = new SymfonyStyle($input, $output);
		$io->table(['Metric', 'Value'], [
			['Attachment rows', (string)$report['rows']],
			['Bytes referenced by rows', (string)$report['row_bytes']],
			['Files on disk', (string)$report['files']],
			['Bytes on disk', (string)$report['file_bytes']],
			['Rows without a file', (string)$report['rows_missing_files']],
			['Files without a row', (string)$report['files_without_rows']],
			['Orphan bytes', (string)$report['orphan_bytes']],
		]);
		if ($report['files_without_rows'] > 0) {
			$io->note('Files without rows are reported only. Delete them explicitly with ticketcheck:attachments:sweep --delete (BQ-W5-1).');
		}

		return Command::SUCCESS;
	}
}
