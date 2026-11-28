<?php

declare(strict_types=1);

namespace OCA\FilesPicoCMS\Service;

use OCP\IConfig;

/**
 * Frozen datasets (FrozenDatasets) are read-only in Nextcloud through FrozenDatasetWrapper. Writes
 * that bypass Nextcloud - rsync, scp and sftp to one's files (files_sharding's SSH access), which run
 * as the web server's user directly on the disk - must be stopped by the file system: the dataset gets
 * the system-immutable flag, recursively (FreeBSD `chflags -R schg`). Only root can set or clear it, so
 * the web server's user cannot undo it, whatever runs as it. (The user flags do not do: ZFS does not
 * support uchg, and urdonly does not stop renames, deletions or new files in a folder.)
 *
 * Nextcloud decides WHAT is frozen; root applies the flags: mfsbsd's /usr/local/sbin/frozen_flags.sh
 * (root's cron, every 5 minutes) takes this list (occ files_picocms:frozen-flags --list) and sets
 * schg on new entries, clears it from entries no longer frozen.
 */
class FrozenFlags {
	public function __construct(
		private FrozenDatasets $frozenDatasets,
		private IConfig $config,
	) {
	}

	/**
	 * Absolute paths of the frozen items on this node's home storages - existing, and inside the
	 * owner's files (realpath, so no symlink leads elsewhere).
	 *
	 * @return string[]
	 */
	public function paths(): array {
		$dataDir = rtrim($this->config->getSystemValueString('datadirectory', ''), '/');
		$out = [];
		foreach ($this->frozenDatasets->allOnHomeStorages() as [$uid, $path]) {
			$real = realpath($dataDir . '/' . $uid . '/' . $path);
			$files = $dataDir . '/' . $uid . '/files';
			if ($real !== false && ($real === $files || str_starts_with($real, $files . '/'))) {
				$out[$real] = true;
			}
		}
		$paths = array_keys($out);
		sort($paths);
		return $paths;
	}
}
