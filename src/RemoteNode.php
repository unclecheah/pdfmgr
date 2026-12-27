<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;
use Throwable;

final class RemoteNode
{
	public readonly HelperClient $helper;
	public readonly FtpClient $ftp;
	public readonly string $rootDir;
	public readonly string $privateDir;
	public readonly string $host;
	public string $serverRoot;
	private bool $connected = false;

	public function __construct(
		private readonly string $name, array $settings, array $filters, private readonly string $cache
	) {
		$package = new HelperPackage($name, $settings, $filters);
		if (!extension_loaded('curl') || !extension_loaded('pdo_sqlite')) {
			throw new RuntimeException('Remote operations require PHP curl and pdo_sqlite.');
		}
		$this->rootDir = $settings['rootDir'];
		$this->privateDir = $settings['helper']->privateDir;
		$this->host = strtolower($settings['host']);
		$this->ftp = new FtpClient($settings);
		$this->helper = new HelperClient($settings, $package, $this->ftp);
	}

	public function acquire(bool $init = false): void
	{
		IndexStore::directory($this->cache);
		$this->serverRoot = $this->helper->connect($init);
		$this->connected = true;
	}

	public function release(): void
	{
		if ($this->connected) {
			$this->connected = false;
			try {
				$this->helper->request('release');
			} catch (Throwable) {
				// A broken connection must not mask the original error. The lease expires automatically.
			}
		}
	}

	public function scan(?bool $init, bool $full = false, bool $verbose = false, array $invalidate = []): array
	{
		$resume = false;
		$invalidate = array_map('strval', array_keys($invalidate));
		do {
			$reply = $this->helper->request('scan', compact('init', 'full', 'verbose', 'invalidate', 'resume'));
			$resume = true;
		} while ($reply['pending'] ?? false);

		$stats = $reply['summary'] ?? [];
		$entries = $reply['entries'] ?? [];
		if (($stats['node'] ?? '') !== $this->name || !isset($reply['entries'], $stats['files'], $stats['directories'])
			|| count($entries) !== $stats['files'] + $stats['directories']) {
			throw new RuntimeException("Incomplete remote index for $this->name.");
		}
		foreach ($entries as $row) {
			SyncPath::validate($row['path']);
		}
		$path = "$this->cache/$this->name.sqlite";
		$temp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		try {
			IndexDatabase::write($temp, $stats + ['remote_root' => $this->rootDir], $entries);
			$snapshot = IndexDatabase::entries($temp, $this->name);
			IndexStore::checkFile($path);
			if (!@rename($temp, $path)) {
				throw new RuntimeException('Remote index updated but local cache publication failed.');
			}
			return [$stats + ['cache' => $path, 'via' => 'https'], $snapshot];
		} finally {
			@unlink($temp);
		}
	}

	public function check(array $step, ?array $source): void
	{
		$this->helper->request('check', compact('step', 'source'));
	}

	public function apply(array $step, ?string $expected, ?array $source): array
	{
		return $this->helper->request('apply', compact('step', 'expected', 'source'));
	}
}
