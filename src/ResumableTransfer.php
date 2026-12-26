<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class ResumableTransfer
{
	public function __construct(private readonly string $root) {}

	/** A changed hash gets a different partial, even when the filename is unchanged. */
	public function stage(string $source, array $entry, ?callable $progress = null): array
	{
		$dir = $this->root . '/.pdfmgr/transfers';
		IndexStore::directory($dir);
		$part = $dir . '/' . hash('sha256', $entry['path'] . "\0" . $entry['sha256']) . '.part';
		for ($attempt = 1; ; $attempt++) {
			IndexStore::checkFile($part);
			try {
				$resumed = $this->copy($source, $part, $entry, $progress);
				if (@hash_file('sha256', $part) !== $entry['sha256']) {
					throw new RuntimeException('Transfer failed SHA-256 verification. Check the source with update --full.');
				}
				if (!@touch($part, $entry['mtime'])) {
					throw new RuntimeException('Cannot preserve source modification time.');
				}
				return ['stage' => $part, 'resumed' => $resumed, 'attempts' => $attempt];
			} catch (RuntimeException $error) {
				if ($attempt >= 4) {
					throw $error;
				}
				usleep(100000 * $attempt);
			}
		}
	}

	private function copy(string $source, string $part, array $entry, ?callable $progress): int
	{
		$input = @fopen($source, 'rb');
		$output = @fopen($part, 'c+b');
		if (!$input || !$output) {
			throw new RuntimeException('Cannot open source or partial transfer.');
		}
		try {
			$stat = fstat($output);
			if (!$stat || $stat['nlink'] > 1 || !@flock($output, LOCK_EX | LOCK_NB)) {
				throw new RuntimeException('Cannot exclusively access partial transfer.');
			}
			$size = $entry['size'];
			$offset = $stat['size'];
			if ($offset > $size || ($offset && !self::prefixMatches($input, $output, $offset))) {
				if (!@ftruncate($output, 0) || !rewind($input) || !rewind($output)) {
					throw new RuntimeException('Cannot restart invalid partial transfer.');
				}
				$offset = 0;
			}
			$done = $offset;
			while ($done < $size) {
				$count = @stream_copy_to_stream($input, $output, min(1048576, $size - $done));
				if (!$count) {
					throw new RuntimeException('Transfer interrupted before the expected end of file.');
				}
				$done += $count;
				if ($progress) {
					$progress($done, $offset);
				}
			}
			if (!@fflush($output) || @fread($input, 1) !== '' || !feof($input)) {
				throw new RuntimeException('Source length changed or the partial could not be flushed.');
			}
			return $offset;
		} finally {
			fclose($input);
			fclose($output);
		}
	}

	private static function prefixMatches($input, $output, int $size): bool
	{
		$src = hash_init('sha256');
		$dst = hash_init('sha256');
		return @hash_update_stream($src, $input, $size) === $size
			&& @hash_update_stream($dst, $output, $size) === $size
			&& hash_final($src) === hash_final($dst);
	}
}
