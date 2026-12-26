<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class PathFilter
{
	public const IGNORE = -1;
	public const NORMAL = 0;
	public const INCLUDE = 1;

	private array $includes;
	private array $ignores;

	public function __construct(array $global, array $node)
	{
		$case = $global['caseSensitive'] ? '' : 'i';
		$this->includes = self::compile([...$global['include'], ...($node['include'] ?? [])], $case);
		$this->ignores = self::compile([...($node['ignore'] ?? []), ...$global['ignore']], $case);
	}

	/** A directory's selection is inherited. An explicit include can reopen an ignored subtree. */
	public function selection(string $path, bool $directory, int $parent): int
	{
		if ($parent === self::INCLUDE || self::matches($this->includes, $path, $directory)) {
			return self::INCLUDE;
		}
		if ($parent === self::IGNORE || self::matches($this->ignores, $path, $directory)) {
			return self::IGNORE;
		}
		return self::NORMAL;
	}

	public function hasIncludes(): bool
	{
		return $this->includes !== [];
	}

	public function allows(string $path, bool $directory): bool
	{
		$parts = explode('/', $path);
		$name = array_pop($parts);
		$prefix = '';
		$parent = self::NORMAL;
		foreach ($parts as $part) {
			$parent = $this->selection($prefix . $part, true, $parent);
			$prefix .= $part . '/';
		}
		return $this->selection($prefix . $name, $directory, $parent) !== self::IGNORE;
	}

	private static function compile(array $patterns, string $case): array
	{
		$rules = [];
		foreach ($patterns as $pattern) {
			$pattern = str_replace('\\', '/', $pattern);
			$directory = str_ends_with($pattern, '/');
			$pattern = rtrim($pattern, '/');
			// Bare names apply at every depth. A slash anchors a pattern at the collection root.
			$prefix = str_contains($pattern, '/') ? '^' : '(?:^|/)';
			$glob = strtr(preg_quote(ltrim($pattern, '/'), '~'), [
				'\*\*/' => '(?:.*/)?',
				'\*\*' => '.*',
				'\*' => '[^/]*',
				'\?' => '[^/]',
			]);
			$rules[] = [$directory, "~$prefix$glob\\z~u$case"];
		}
		return $rules;
	}

	private static function matches(array $rules, string $path, bool $directory): bool
	{
		foreach ($rules as [$onlyDirectories, $expression]) {
			if ($onlyDirectories && !$directory) {
				continue;
			}
			$match = @preg_match($expression, $path);
			if ($match === false) {
				throw new RuntimeException("Cannot evaluate a filter for $path.");
			}
			if ($match === 1) {
				return true;
			}
		}
		return false;
	}
}
