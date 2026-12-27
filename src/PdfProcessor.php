<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;
use Throwable;

final class PdfProcessor
{
	public function __construct(private readonly PdfTools $tools, private readonly BackupStore $backups) {}

	public function process(string $file, bool $execute): array
	{
		$dir = null;
		try {
			$hash = $execute ? @hash_file('sha256', $file) : null;
			if ($hash === false || !is_file($file)) {
				throw new RuntimeException('Cannot read source PDF.');
			}
			$test = FpdiProbe::test($file);
			if (!isset($test['error'])) {
				return ['status' => 'compatible', 'pages' => $test['pages']];
			}
			// Importability is determined by FPDI alone. Rewriting an original needs extra safeguards.
			if (!$execute) {
				return ['status' => 'incompatible', 'pages' => $test['pages'], 'reason' => $test['error']];
			}
			if (!empty($test['encrypted'])) {
				return ['status' => 'skipped', 'pages' => $test['pages'], 'reason' => $test['error']];
			}
			if (!$this->tools->hasInspector()) {
				throw new RuntimeException('Conversion requires qpdf and PHP proc_open to check the original.');
			}

			$work = sys_get_temp_dir() . '/pdfmgr-' . bin2hex(random_bytes(12));
			if (!@mkdir($work, 0700)) {
				throw new RuntimeException('Cannot create a temporary PDF directory.');
			}
			$dir = $work;
			if (!@copy($file, "$dir/source.pdf") || @hash_file('sha256', "$dir/source.pdf") !== $hash) {
				throw new RuntimeException('Cannot get a stable copy of the source PDF.');
			}
			$normalize = $test['compression'] ?? false;
			$info = $this->tools->inspect($dir, normalize: $normalize);
			if ($info['risk']) {
				return ['status' => 'skipped', 'pages' => $info['pages'] ?? null,
					'reason' => $test['error'] . ' Conversion skipped: ' . $info['risk']];
			}
			$pages = $info['pages'];
			if ($test['pages'] !== null && $pages !== $test['pages']) {
				return ['status' => 'skipped', 'pages' => $pages,
					'reason' => $test['error'] . ' Conversion skipped: page counts disagree on the original.'];
			}

			$interactive = array_sum($info['features']) > 0;
			if ($interactive && !$normalize) {
				return ['status' => 'skipped', 'pages' => $pages,
					'reason' => $test['error'] . ' Conversion skipped: form fields or annotations could be lost.'];
			}
			// Never route interactive or warning-bearing inputs through a page renderer.
			$tools = $interactive || $info['warnings'] ? ['qpdf'] : ['qpdf', 'ghostscript'];
			$failures = [];
			foreach ($tools as $tool) {
				try {
					$candidate = $this->tools->convert($dir, $tool, $info, $normalize);
					$check = FpdiProbe::test($candidate);
					if (isset($check['error']) || $check['pages'] !== $pages) {
						throw new RuntimeException($check['error'] ?? 'Candidate has a different page count.');
					}
				} catch (RuntimeException $error) {
					$failures[] = "$tool: " . $error->getMessage();
					continue;
				}
				// A publication failure must never trigger a second attempt with a different converter.
				$backup = $this->backups->replace($file, $candidate, $hash);
				return ['status' => 'converted', 'pages' => $pages, 'tool' => $tool, 'backup' => $backup];
			}
			throw new RuntimeException(implode(' / ', $failures));
		} catch (Throwable $error) {
			return ['status' => 'failed', 'reason' => $error->getMessage()];
		} finally {
			if ($dir !== null) {
				foreach (['source.pdf', 'qpdf.pdf', 'ghostscript.pdf'] as $name) {
					if (is_file("$dir/$name")) {
						@unlink("$dir/$name");
					}
				}
				@rmdir($dir);
			}
		}
	}
}
