<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class RemoteTransfer
{
	public function __construct(private readonly RemoteNode $node) {}

	public function download(string $dir, array $entry, ?callable $progress): array
	{
		IndexStore::directory($dir);
		$path = $entry['path'];
		$part = $dir . '/' . hash('sha256', $path . "\0" . $entry['sha256']) . '.part';
		IndexStore::checkFile($part);
		$restart = false;
		for ($attempt = 1; ; $attempt++) {
			clearstatcache();
			$offset = !$restart && is_file($part) ? filesize($part) : 0;
			if ($offset > $entry['size']) {
				$offset = 0;
			}
			$info = $this->node->helper->request('download', [
				'step' => ['path' => $path], 'source' => $entry, 'offset' => $offset,
			]);
			if ($offset && @hash_file('sha256', $part) !== $info['prefix']) {
				$offset = 0;
			}
			try {
				if (!$offset || $offset < $entry['size']) {
					$this->node->ftp->download($this->node->rootDir . '/' . $path, $part, $offset);
				}
				if (@hash_file('sha256', $part) !== $entry['sha256'] || !@touch($part, $entry['mtime'])) {
					throw new RuntimeException('Download failed SHA-256 or timestamp verification.');
				}
				if ($progress) {
					$progress($entry['size'], $offset);
				}
				return ['stage' => $part, 'resumed' => $offset, 'attempts' => $attempt];
			} catch (RuntimeException $error) {
				if ($attempt >= 4) {
					throw $error;
				}
				$restart = $offset > 0;
				usleep(100000 * $attempt);
			}
		}
	}

	public function upload(string $file, array $entry, ?callable $progress): array
	{
		if (@hash_file('sha256', $file) !== $entry['sha256']) {
			throw new RuntimeException('Source changed before upload. Run update --full.');
		}
		$restart = false;
		$args = ['step' => ['path' => $entry['path'], 'action' => 'copy'], 'source' => $entry];
		for ($attempt = 1; ; $attempt++) {
			$partial = $this->node->helper->request('partial', $args);
			$offset = $restart || $partial['size'] > $entry['size'] ? 0 : $partial['size'];
			if ($offset) {
				$input = @fopen($file, 'rb');
				if (!$input) {
					throw new RuntimeException('Cannot read upload prefix.');
				}
				$ctx = hash_init('sha256');
				if (hash_update_stream($ctx, $input, $offset) !== $offset || hash_final($ctx) !== $partial['hash']) {
					$offset = 0;
				}
				fclose($input);
			}
			try {
				if (!$offset || $offset < $entry['size']) {
					$key = hash('sha256', $entry['path'] . "\0" . $entry['sha256']) . '.part';
					$this->node->ftp->upload($file, $this->node->privateDir . '/incoming/' . $key, $offset);
					$partial = $this->node->helper->request('partial', $args);
				}
				if ($partial['hash'] !== $entry['sha256']) {
					throw new RuntimeException('Upload failed SHA-256 verification.');
				}
				if ($progress) {
					$progress($entry['size'], $offset);
				}
				return ['resumed' => $offset, 'attempts' => $attempt];
			} catch (RuntimeException $error) {
				if ($attempt >= 4) {
					throw $error;
				}
				$restart = $offset > 0;
				usleep(100000 * $attempt);
			}
		}
	}
}
