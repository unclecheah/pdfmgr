<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

/** Validate indexed paths again at the filesystem boundary, including every parent. */
final class SyncPath
{
	public function __construct(private readonly string $root, private readonly bool $followSourceLinks = false) {}

	public static function validate(string $path): void
	{
		if (preg_match('~[\\\\:\x00-\x1f]~', $path)) {
			throw new RuntimeException("Unsafe sync path: $path");
		}
		foreach (explode('/', $path) as $part) {
			if ($part === '' || $part === '.' || $part === '..' || strcasecmp($part, '.pdfmgr') === 0
				|| (PHP_OS_FAMILY === 'Windows' && rtrim($part, '. ') !== $part)) {
				throw new RuntimeException("Unsafe sync path: $path");
			}
		}
	}

	public function resolve(string $path, bool $createParents = false): string
	{
		self::validate($path);
		clearstatcache(true);
		$current = rtrim($this->root, DIRECTORY_SEPARATOR);
		$parts = explode('/', $path);
		foreach ($parts as $i => $part) {
			$current .= DIRECTORY_SEPARATOR . $part;
			$stat = @lstat($current);
			if ($stat && CollectionScanner::isLink($current, $stat)) {
				$target = $this->followSourceLinks && !$createParents ? realpath($current) : false;
				$relative = $target ? BackupStore::relativePath($this->root, $target) : null;
				if ($relative === null || $relative === '') {
					throw new RuntimeException("Refusing to modify or transfer through a link: $path");
				}
				self::validate($relative);
				$current = $target;
			}
			if ($i < count($parts) - 1) {
				if (!$stat && $createParents) {
					IndexStore::directory($current);
				} elseif (!is_dir($current)) {
					throw new RuntimeException("Missing or invalid parent for $path.");
				}
			}
		}
		return $current;
	}

	public function verify(string $path, string $hash): string
	{
		$file = $this->resolve($path);
		if (!is_file($file) || @hash_file('sha256', $file) !== $hash) {
			throw new RuntimeException("File changed since indexing: $path. Run update --full.");
		}
		return $file;
	}

	/** A failed stat alone is insufficient evidence for deletion on a disconnected share. */
	public function requireAbsent(string $path): void
	{
		self::validate($path);
		clearstatcache(true);
		$current = $this->root;
		foreach (explode('/', $path) as $part) {
			$next = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $part;
			$stat = @lstat($next);
			if (!$stat) {
				$names = @scandir($current);
				if ($names === false || in_array($part, $names, true)) {
					throw new RuntimeException("Cannot confirm absence of $path.");
				}
				return;
			}
			if (CollectionScanner::isLink($next, $stat) || !is_dir($next)) {
				break;
			}
			$current = $next;
		}
		throw new RuntimeException("Path is no longer absent: $path.");
	}
}
