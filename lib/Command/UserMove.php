<?php

declare(strict_types=1);

namespace OCA\FilesPicoCMS\Command;

use OCA\FilesPicoCMS\AppInfo\Application;
use OCP\IConfig;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * files_picocms:user-move export|import|release <user> [file]
 *
 * Moving a user to another node (files_sharding:user:move): the user's websites
 * (files_picocms rows: site name, folder path, group) are copied to the new node.
 * release deletes them on the old node DIRECTLY - SiteService::removeSite would
 * forward the deletion to the master and remove the authoritative row - so the old
 * node stops serving a stale copy and the master's redirect finds the new home. On
 * the master the rows are the authoritative ones and are kept.
 */
class UserMove extends Command {
	public function __construct(
		private IDBConnection $db,
		private IConfig       $config,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_picocms:user-move')
			->setDescription('Export, import or release a user\'s websites (used by files_sharding:user:move)')
			->addArgument('action', InputArgument::REQUIRED, 'export | import | release')
			->addArgument('user', InputArgument::REQUIRED, 'User ID')
			->addArgument('file', InputArgument::OPTIONAL, 'JSON file to write (export) or read (import)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		$file = (string)$input->getArgument('file');
		switch ((string)$input->getArgument('action')) {
			case 'export':
				$qb = $this->db->getQueryBuilder();
				$r = $qb->select('site', 'path', 'gid')->from('files_picocms')
					->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))->executeQuery();
				$sites = $r->fetchAll();
				$r->closeCursor();
				file_put_contents($file, json_encode(['sites' => $sites]));
				$output->writeln(count($sites) . ' websites');
				return 0;
			case 'import':
				$d = json_decode((string)file_get_contents($file), true);
				if (!is_array($d)) {
					$output->writeln('Unreadable file');
					return 1;
				}
				foreach ($d['sites'] ?? [] as $s) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete('files_picocms')->where($qb->expr()->eq('site', $qb->createNamedParameter($s['site'])))->executeStatement();
					$qb = $this->db->getQueryBuilder();
					$qb->insert('files_picocms')->values([
						'uid'  => $qb->createNamedParameter($uid),
						'site' => $qb->createNamedParameter($s['site']),
						'path' => $qb->createNamedParameter($s['path']),
						'gid'  => $qb->createNamedParameter((string)$s['gid']),
					])->executeStatement();
				}
				$output->writeln(count($d['sites'] ?? []) . ' websites');
				return 0;
			case 'release':
				if (Application::isMasterNode($this->config)) {
					$output->writeln('master: websites kept (authoritative)');
					return 0;
				}
				$qb = $this->db->getQueryBuilder();
				$n = $qb->delete('files_picocms')->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))->executeStatement();
				$output->writeln("removed {$n} websites");
				return 0;
		}
		$output->writeln('Action must be export, import or release');
		return 1;
	}
}
