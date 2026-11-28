<?php

declare(strict_types=1);

namespace OCA\FilesPicoCMS\Service;

use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Frozen datasets (FrozenDatasets) are read-only in Nextcloud through FrozenDatasetWrapper. Writes
 * that bypass Nextcloud - rsync, scp and sftp to one's files (files_sharding's SSH access), which run
 * as the web server's user directly on the disk - are stopped by the file system instead: the
 * dataset gets the user-immutable flag, recursively (FreeBSD `chflags -R uchg`). The web server's
 * user owns the files, so it can set and clear the flag; a transfer cannot (SFTP has no way to change
 * flags, and rrsync does not let rsync's --force-change/--fileflags through).
 *
 * sync() brings the flags in line with the frozen set: newly frozen items get uchg, items no longer
 * frozen (unlisted, no DOI) lose it. The flagged set is kept in app config (frozen_flagged). Run by
 * FrozenFlagsJob every 5 minutes and right after a catalogue listing changes. Where the system has
 * no chflags (Linux: chattr +i needs root), it does nothing.
 *
 * Side effect: a frozen dataset cannot be deleted from disk by the web server either - deleting its
 * owner's account fails on it until the flags are cleared (chflags -R nouchg <path>).
 */
class FrozenFlags {
	private const KEY = 'frozen_flagged';

	public function __construct(
		private FrozenDatasets $frozenDatasets,
		private IConfig $config,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	public static function available(): bool {
		return PHP_OS_FAMILY === 'BSD' && is_executable('/bin/chflags');
	}

	/** @return array{flagged: int, unflagged: int, total: int} */
	public function sync(): array {
		if (!self::available()) {
			return ['flagged' => 0, 'unflagged' => 0, 'total' => 0];
		}
		$dataDir = rtrim($this->config->getSystemValueString('datadirectory', ''), '/');
		$want = [];
		foreach ($this->frozenDatasets->allOnHomeStorages() as [$uid, $path]) {
			$abs = $dataDir . '/' . $uid . '/' . $path;
			$real = realpath($abs);
			// only existing paths inside the user's files (no symlink games)
			$files = $dataDir . '/' . $uid . '/files';
			if ($real !== false && ($real === $files || str_starts_with($real, $files . '/'))) {
				$want[$real] = true;
			}
		}
		$had = json_decode($this->appConfig->getValueString('files_picocms', self::KEY, '[]'), true);
		$had = is_array($had) ? array_fill_keys($had, true) : [];
		$flagged = $unflagged = 0;
		foreach (array_keys($want) as $p) {
			if (!isset($had[$p]) && $this->chflags('uchg', $p)) {
				$flagged++;
			}
		}
		foreach (array_keys($had) as $p) {
			if (!isset($want[$p]) && $this->chflags('nouchg', $p)) {
				$unflagged++;
			} elseif (!isset($want[$p])) {
				$want[$p] = true; // could not clear: keep it on the list, retry next time
			}
		}
		$this->appConfig->setValueString('files_picocms', self::KEY, json_encode(array_keys($want)));
		if ($flagged + $unflagged > 0) {
			$this->logger->info("files_picocms: frozen datasets: {$flagged} flagged immutable, {$unflagged} cleared", ['app' => 'files_picocms']);
		}
		return ['flagged' => $flagged, 'unflagged' => $unflagged, 'total' => count($want)];
	}

	private function chflags(string $flag, string $path): bool {
		if (!file_exists($path)) {
			return $flag === 'nouchg'; // gone: nothing to clear
		}
		exec('/bin/chflags -R ' . escapeshellarg($flag) . ' ' . escapeshellarg($path) . ' 2>&1', $out, $rc);
		if ($rc !== 0) {
			$this->logger->warning("files_picocms: chflags {$flag} {$path} failed: " . implode(' ', $out), ['app' => 'files_picocms']);
		}
		return $rc === 0;
	}
}
