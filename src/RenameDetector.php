<?php
declare(strict_types=1);

namespace PdfMgr;

/** Match files across the entire selection, including moves that change the filename. */
final class RenameDetector
{
	/** Return new path => old path for moves, and old path => required copy for edited destinations. */
	public static function detect(array $source, array $destination, array $base, array &$blocked, bool $force): array
	{
		$new = self::byHash(array_diff_key($source, $destination, $blocked));
		$old = self::byHash(array_diff_key($destination, $source, $blocked));
		$left = self::byHash($source);
		$right = self::byHash($destination);
		$renames = [];
		foreach (array_intersect_key($new, $old) as $hash => $paths) {
			$to = $paths[0];
			$from = $old[$hash][0];
			if (count($left[$hash]) > 1 || count($right[$hash]) > 1) {
				$reason = 'Duplicate content makes the rename ambiguous';
			} elseif (!$force && (isset($base[$to]) || (isset($base[$from]) && $base[$from]['sha256'] !== $hash))) {
				$reason = 'Possible destination rename or modified counterpart';
			} else {
				$renames[$to] = $from;
				continue;
			}
			foreach ([...$paths, ...$old[$hash]] as $path) {
				$blocked[$path] = $reason;
			}
		}

		// A source move can still match the last shared hash after an independent destination edit.
		$unmatched = array_filter(
			array_diff_key(array_intersect_key($destination, $base), $source, array_flip($renames), $blocked),
			static fn(array $entry): bool => $entry['type'] === 'file'
		);
		$prior = self::byHash(array_intersect_key($base, $unmatched));
		$unpaired = self::byHash(array_diff_key($source, $destination, $renames, $base, $blocked));
		$afterCopy = [];
		foreach (array_intersect_key($prior, $unpaired) as $hash => $paths) {
			if (count($paths) > 1 || count($left[$hash]) > 1) {
				$reason = 'Duplicate content makes the previous location ambiguous';
			} elseif (!$force) {
				$reason = 'Source moved and destination changed';
			} else {
				$afterCopy[$paths[0]] = $unpaired[$hash][0];
				continue;
			}
			foreach ([...$paths, ...$unpaired[$hash]] as $path) {
				$blocked[$path] = $reason;
			}
		}

		// An edited rename has no matching hash. Flag related stems in the same folder.
		$candidates = [];
		foreach (array_diff_key($source, $destination, $base, $renames, array_flip($afterCopy), $blocked) as $entry) {
			if ($entry['type'] === 'file') {
				$candidates[dirname($entry['path'])][] = $entry['path'];
			}
		}
		foreach (array_diff_key($unmatched, $afterCopy, $blocked) as $entry) {
			$from = $entry['path'];
			foreach ($candidates[dirname($from)] ?? [] as $to) {
				$a = strtolower(pathinfo($from, PATHINFO_FILENAME));
				$b = strtolower(pathinfo($to, PATHINFO_FILENAME));
				if ($a !== '' && $b !== '' && (str_starts_with($a, $b) || str_starts_with($b, $a))) {
					$blocked[$from] = $blocked[$to] = 'Possible rename with edits';
				}
			}
		}
		return [$renames, $afterCopy];
	}

	private static function byHash(array $entries): array
	{
		$map = [];
		foreach ($entries as $row) {
			if ($row['type'] === 'file') {
				$map[$row['sha256']][] = $row['path'];
			}
		}
		return $map;
	}
}
