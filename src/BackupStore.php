<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

/** A backup batch is created lazily and shared across one command. */
final class BackupStore
{
	private ?string $batch = null;

	public function __construct(private readonly string $root, private readonly ?string $storage = null, ?string $batch = null)
	{
		if ($batch !== null) {
			if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}$/D', $batch) || $storage === null) {
				throw new RuntimeException('Invalid backup batch.');
			}
			$parent = self::directory($storage . DIRECTORY_SEPARATOR . '.pdfmgr' . DIRECTORY_SEPARATOR . 'backup');
			$this->batch = self::directory($parent . DIRECTORY_SEPARATOR . $batch);
		}
	}

	public function preserve(string $original, string $expected): string
	{
		$relative = self::relativePath($this->root, $original);
		if ($relative === null || $relative === '' || preg_match('~(?:^|/)(?:\.{1,2}|\.pdfmgr)(?:/|$)~i', $relative)) {
			throw new RuntimeException('Cannot back up a path outside the collection or inside its metadata.');
		}
		$this->assertOriginal($original, $expected);
		$dir = $this->batch ??= $this->startBatch();
		$parts = explode('/', $relative);
		$file = array_pop($parts);
		foreach ($parts as $part) {
			$dir = self::directory($dir . DIRECTORY_SEPARATOR . $part);
		}
		$backup = $dir . DIRECTORY_SEPARATOR . $file;
		self::copyVerified($original, $backup, $expected);
		$time = @filemtime($original);
		if ($time !== false) {
			@touch($backup, $time);
		}
		return $backup;
	}

	public function replace(string $original, string $verified, string $expected): string
	{
		$hash = @hash_file('sha256', $verified);
		if (!$hash) {
			throw new RuntimeException('Cannot read the replacement.');
		}
		$stage = dirname($original) . DIRECTORY_SEPARATOR . '.pdfmgr-' . bin2hex(random_bytes(12)) . '.tmp';
		self::copyVerified($verified, $stage, $hash);
		try {
			return $this->publishReplacement($original, $stage, $expected);
		} finally {
			if (is_file($stage)) {
				@unlink($stage);
			}
		}
	}

	/** The caller supplies an already verified file on the destination filesystem. */
	public function publishReplacement(string $original, string $stage, string $expected): string
	{
		if (PHP_OS_FAMILY !== 'Windows' && !@chmod($stage, fileperms($original) & 0777)) {
			throw new RuntimeException('Cannot preserve permissions.');
		}
		$backup = $this->preserve($original, $expected);
		$this->assertOriginal($original, $expected);
		if (!@rename($stage, $original)) {
			throw new RuntimeException("Cannot replace original. Backup saved at $backup.");
		}
		return $backup;
	}

	public function delete(string $original, string $expected): string
	{
		$backup = $this->preserve($original, $expected);
		$this->assertOriginal($original, $expected);
		if (!@unlink($original)) {
			throw new RuntimeException("Cannot delete original. Backup saved at $backup.");
		}
		return $backup;
	}

	/** Both arguments are absolute native paths. Match complete components only. */
	public static function relativePath(string $root, string $path): ?string
	{
		$root = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $root), '/');
		$path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
		$prefix = substr($path, 0, strlen($root));
		$matches = PHP_OS_FAMILY === 'Windows' ? strcasecmp($root, $prefix) === 0 : $root === $prefix;
		$suffix = substr($path, strlen($root));
		return $matches && ($suffix === '' || str_starts_with($suffix, '/')) ? ltrim($suffix, '/') : null;
	}

	private function assertOriginal(string $path, string $hash): void
	{
		clearstatcache(true);
		$resolved = realpath($path);
		if ($resolved === false || self::relativePath($this->root, $resolved) !== self::relativePath($this->root, $path)
			|| !is_file($path) || @hash_file('sha256', $path) !== $hash) {
			throw new RuntimeException('Source changed or became unavailable. Original left untouched.');
		}
	}

	private function startBatch(): string
	{
		$metadata = self::directory(rtrim($this->storage ?? $this->root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.pdfmgr');
		$parent = self::directory($metadata . DIRECTORY_SEPARATOR . 'backup');
		$base = $parent . DIRECTORY_SEPARATOR . date('Ymd-His');
		for ($i = 0; $i < 1000; $i++) {
			$path = $i ? "$base-$i" : $base;
			if (@mkdir($path, 0700)) {
				return $path;
			}
			if (!file_exists($path)) {
				break;
			}
		}
		throw new RuntimeException('Cannot create a new timestamped backup directory.');
	}

	private static function directory(string $path): string
	{
		if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
			throw new RuntimeException("Cannot create backup directory $path.");
		}
		$stat = @lstat($path);
		if (!$stat || CollectionScanner::isLink($path, $stat)) {
			throw new RuntimeException('Backup directory cannot be a link or junction.');
		}
		return $path;
	}

	private static function copyVerified(string $from, string $to, string $hash): void
	{
		$output = @fopen($to, 'xb');
		if (!$output) {
			throw new RuntimeException("Cannot create $to without overwriting an existing file.");
		}
		$input = @fopen($from, 'rb');
		$ok = $input && @stream_copy_to_stream($input, $output) !== false && @fflush($output);
		if ($input) {
			fclose($input);
		}
		$closed = @fclose($output);
		if (!$ok || !$closed || @hash_file('sha256', $to) !== $hash) {
			@unlink($to);
			throw new RuntimeException('File copy failed SHA-256 verification. Original left untouched.');
		}
	}
}
