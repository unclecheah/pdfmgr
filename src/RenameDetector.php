<?php
declare(strict_types=1);

namespace PdfMgr;

/** Only a one-to-one, same-directory content match can be renamed automatically. */
final class RenameDetector
{
	public static function detect(array $source, array $destination, array $base, array &$blocked): array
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
			} elseif (dirname($from) !== dirname($to)) {
				$reason = 'Possible move or directory rename';
				foreach ([$from, $to] as $path) {
					for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
						if (!isset($source[$dir], $destination[$dir])) {
							$blocked[$dir] = $reason;
						}
					}
				}
			} elseif (isset($base[$to]) || (isset($base[$from]) && $base[$from]['sha256'] !== $hash)) {
				$reason = 'Possible destination rename or modified counterpart';
			} else {
				$renames[$to] = $from;
				continue;
			}
			foreach ([...$paths, ...$old[$hash]] as $path) {
				$blocked[$path] = $reason;
			}
		}

		// An edited rename has no matching hash. Flag related stems in the same folder.
		$candidates = [];
		foreach (array_diff_key($source, $destination, $base, $renames, $blocked) as $entry) {
			if ($entry['type'] === 'file') {
				$candidates[dirname($entry['path'])][] = $entry['path'];
			}
		}
		foreach (array_diff_key(array_intersect_key($destination, $base), $source, array_flip($renames), $blocked) as $entry) {
			$from = $entry['path'];
			foreach ($candidates[dirname($from)] ?? [] as $to) {
				$a = strtolower(pathinfo($from, PATHINFO_FILENAME));
				$b = strtolower(pathinfo($to, PATHINFO_FILENAME));
				if ($a !== '' && $b !== '' && (str_starts_with($a, $b) || str_starts_with($b, $a))) {
					$blocked[$from] = $blocked[$to] = 'Possible rename with edits';
				}
			}
		}
		return $renames;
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
