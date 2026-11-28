<?php

declare(strict_types=1);

namespace OCA\FilesPicoCMS\BackgroundJob;

use OCA\FilesPicoCMS\Service\FrozenFlags;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Every 5 minutes: frozen datasets immutable on disk, unfrozen ones writable again (FrozenFlags). */
class FrozenFlagsJob extends TimedJob {
	public function __construct(ITimeFactory $time, private FrozenFlags $flags) {
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run(mixed $argument): void {
		$this->flags->sync();
	}
}
