<?php
declare(strict_types=1);

namespace PdfMgr;

use Generator;
use RuntimeException;

final class CollectionScanner
{
	public int $skippedLinks = 0;

	public function __construct(
		private readonly string $root,
		private readonly PathFilter $filter,
		private readonly bool $followLinks
	) {}

	public function entries(string $subdirectory = ''): Generator
	{
		$this->skippedLinks = 0;
		$parent = PathFilter::NORMAL;
		$prefix = '';
		$folder = $this->root;
		if ($subdirectory !== '') {
			foreach (explode('/', $subdirectory) as $name) {
				if (in_array($name, ['', '.', '..'], true) || strcasecmp($name, '.pdfmgr') === 0) {
					throw new RuntimeException('Invalid collection subdirectory.');
				}
				$parent = $this->filter->selection($prefix . $name, true, $parent);
				$prefix .= $name . '/';
				$folder = rtrim($folder, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
			}
		}
		if ($parent !== PathFilter::IGNORE || $this->filter->hasIncludes()) {
			yield from $this->walk($folder, $prefix, $parent, []);
		}
	}

	/** PHP on Windows can report a junction with mode zero and is_link() false. */
	public static function isLink(string $path, array $stat): bool
	{
		return ($stat['mode'] & 0170000) === 0120000
			|| (PHP_OS_FAMILY === 'Windows' && ($stat['mode'] === 0 || is_link($path)));
	}

	private function walk(string $folder, string $prefix, int $parent, array $ancestors): Generator
	{
		$ancestors[self::key($folder)] = true;
		$names = @scandir($folder);
		if ($names === false) {
			throw new RuntimeException("Cannot list directory $folder. Index unchanged.");
		}

		foreach ($names as $name) {
			if ($name === '.' || $name === '..' || strcasecmp($name, '.pdfmgr') === 0) {
				continue;
			}
			$relative = $prefix . $name;
			if (!preg_match('//u', $relative)) {
				throw new RuntimeException("Invalid UTF-8 filename in $folder.");
			}
			$path = rtrim($folder, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
			$stat = @lstat($path);
			if ($stat === false) {
				throw new RuntimeException("Cannot inspect $relative. Index unchanged.");
			}
			if (self::isLink($path, $stat)) {
				$target = $this->followLinks ? realpath($path) : false;
				if ($target === false || !$this->allowedTarget($target, $ancestors)) {
					$this->skippedLinks++;
					continue;
				}
				$path = $target;
				$stat = @stat($path);
				if ($stat === false) {
					throw new RuntimeException("Cannot inspect link target for $relative.");
				}
			}
			$kind = $stat['mode'] & 0170000;
			$directory = $kind === 0040000;
			$selection = $this->filter->selection($relative, $directory, $parent);
			if ($selection !== PathFilter::IGNORE && ($directory || $kind === 0100000)) {
				yield [
					'path' => $relative,
					'absolute' => $path,
					'type' => $directory ? 'directory' : 'file',
					'size' => $directory ? 0 : $stat['size'],
					'mtime' => $stat['mtime'],
				];
			}
			if ($directory && ($selection !== PathFilter::IGNORE || $this->filter->hasIncludes())) {
				yield from $this->walk($path, $relative . '/', $selection, $ancestors);
			}
		}
	}

	private static function key(string $path): string
	{
		$path = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $path), '/');
		return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
	}

	private function allowedTarget(string $target, array $ancestors): bool
	{
		$key = self::key($target);
		$prefix = self::key($this->root) . '/';
		return str_starts_with($key, $prefix) && !isset($ancestors[$key])
			&& !preg_match('~(?:^|/)\.pdfmgr(?:/|$)~i', substr($key, strlen($prefix)));
	}
}
