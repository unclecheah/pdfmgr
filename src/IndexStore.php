<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class IndexStore
{
	private readonly string $metadata;
	private readonly string $index;
	private readonly string $cache;

	public function __construct(string $root, string $cacheDir, private readonly string $node)
	{
		$this->metadata = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.pdfmgr';
		$this->index = $this->metadata . '/index.sqlite';
		$this->cache = $cacheDir . "/$node.sqlite";
	}

	public function refresh(IndexBuilder $builder, bool $init, bool $full, bool $verbose, ?callable $progress): array
	{
		if (!$init && !is_file($this->index)) {
			throw new RuntimeException("No index for $this->node. Run php pdfmgr.php init $this->node first.");
		}
		$lock = $this->lock();
		try {
			return $this->refreshLocked($builder, $init, $full, $verbose, $progress)[0];
		} finally {
			fclose($lock);
		}
	}

	/** Keep the handle open across both scans and execution during a sync. */
	public function lock()
	{
		self::directory($this->metadata);
		self::directory(dirname($this->cache));
		$lockPath = $this->metadata . '/index.lock';
		self::checkFile($lockPath);
		$lock = @fopen($lockPath, 'c+b');
		if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) {
			throw new RuntimeException("Cannot lock the index for $this->node. Check permissions or retry after the other scan finishes.");
		}
		return $lock;
	}

	/** Return the summary and the exact snapshot just published. Null selects init for a new node. */
	public function refreshLocked(IndexBuilder $builder, ?bool $init, bool $full = false, bool $verbose = false,
		?callable $progress = null, array $invalidate = [], ?RemoteCollection $collection = null): array
	{
		$init ??= !is_file($this->index);
		if (!$init && !is_file($this->index)) {
			throw new RuntimeException("No index for $this->node. Run php pdfmgr.php init $this->node first.");
		}
		$suffix = '.' . bin2hex(random_bytes(12)) . '.tmp';
		$local = $this->cache . $suffix;
		$staged = $this->index . $suffix;
		try {
			self::checkFile($this->index);
			self::checkFile($this->cache);
			$previous = [];
			if (!$init) {
				self::copySnapshot($this->index, $local);
				try {
					$previous = IndexDatabase::files($local, $this->node);
				} catch (\PDOException $error) {
					throw new RuntimeException("Unreadable index for $this->node. Check the file or rebuild with init $this->node.", 0, $error);
				}
				if (!@unlink($local)) {
					throw new RuntimeException('Cannot release temporary index.');
				}
			}
			[$summary, $entries] = $builder->build($this->node, array_diff_key($previous, $invalidate), $init || $full, $verbose, $progress);
			if ($collection && $collection->generation !== '') {
				$summary['generation'] = $collection->generation;
			}
			IndexDatabase::write($local, $summary, $entries);
			self::copySnapshot($local, $staged);
			if ($collection?->changed) {
				$collection->archive();
			}
			// Same-directory renames keep partial files out of both published locations.
			if (!@rename($staged, $this->index)) {
				throw new RuntimeException("Cannot publish the index for $this->node. Check permissions and open files.");
			}
			if (!@rename($local, $this->cache)) {
				throw new RuntimeException("Node index updated, but the cache is stale. Retry update $this->node.");
			}
			if ($collection?->changed) {
				$collection->commit();
			}
			return [$summary + ['index' => $this->index, 'cache' => $this->cache], $entries];
		} finally {
			foreach ([$local, $local . '-journal', $staged] as $file) {
				if (is_file($file)) {
					@unlink($file);
				}
			}
			if ($collection?->changed) {
				$collection->recover();
			}
		}
	}

	public static function copySnapshot(string $from, string $to): void
	{
		clearstatcache();
		if (!@copy($from, $to) || !($size = @filesize($from)) || @filesize($to) !== $size) {
			throw new RuntimeException('Cannot copy the complete index. Check storage space and permissions.');
		}
		$hash = @hash_file('sha256', $from);
		if ($hash === false || $hash !== @hash_file('sha256', $to)) {
			throw new RuntimeException('Index copy failed SHA-256 verification. Retry the scan.');
		}
	}

	public static function directory(string $path): void
	{
		if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
			throw new RuntimeException("Cannot create directory $path.");
		}
		$stat = @lstat($path);
		if (!$stat || CollectionScanner::isLink($path, $stat)) {
			throw new RuntimeException("Expected a regular directory at $path.");
		}
	}

	public static function checkFile(string $path): void
	{
		$stat = @lstat($path);
		if ($stat && (CollectionScanner::isLink($path, $stat) || !is_file($path))) {
			throw new RuntimeException("Expected a regular file at $path.");
		}
	}
}
