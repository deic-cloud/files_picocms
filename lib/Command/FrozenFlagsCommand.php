<?php

declare(strict_types=1);

namespace OCA\FilesPicoCMS\Command;

use OCA\FilesPicoCMS\Service\FrozenFlags;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The frozen (published) datasets on this node, one absolute path per line - for root's
 * frozen_flags.sh, which makes them immutable on disk (chflags -R schg).
 */
class FrozenFlagsCommand extends Command {
	public function __construct(private FrozenFlags $flags) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_picocms:frozen-paths')
			->setDescription('List the frozen (published) datasets on this node, one path per line (for root\'s frozen_flags.sh)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		foreach ($this->flags->paths() as $p) {
			$output->writeln($p);
		}
		return 0;
	}
}
