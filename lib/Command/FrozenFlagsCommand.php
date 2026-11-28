<?php

declare(strict_types=1);

namespace OCA\FilesPicoCMS\Command;

use OCA\FilesPicoCMS\Service\FrozenFlags;
use OCP\IAppConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Bring the frozen datasets' immutable flags (uchg) in line now; --list shows the flagged paths. */
class FrozenFlagsCommand extends Command {
	public function __construct(private FrozenFlags $flags, private IAppConfig $appConfig) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_picocms:frozen-flags')
			->setDescription('Make frozen (published) datasets immutable on disk (uchg) and clear unfrozen ones')
			->addOption('list', 'l', InputOption::VALUE_NONE, 'List the flagged paths');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!FrozenFlags::available()) {
			$output->writeln('No chflags on this system (FreeBSD only): nothing done.');
			return 0;
		}
		$r = $this->flags->sync();
		$output->writeln("{$r['flagged']} flagged, {$r['unflagged']} cleared, {$r['total']} frozen item(s) immutable");
		if ($input->getOption('list')) {
			foreach (json_decode($this->appConfig->getValueString('files_picocms', 'frozen_flagged', '[]'), true) ?: [] as $p) {
				$output->writeln('  ' . $p);
			}
		}
		return 0;
	}
}
