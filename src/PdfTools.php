<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class PdfTools
{
	public function __construct(private readonly ?string $qpdf, private readonly ?string $ghostscript) {}

	public static function discover(): self
	{
		return new self(Status::findExecutable(['qpdf']), Status::findExecutable(['gswin64c', 'gswin32c', 'gs']));
	}

	public function hasInspector(): bool
	{
		return $this->qpdf !== null && function_exists('proc_open');
	}

	/** Inspect decoded dictionaries, including objects hidden inside compressed object streams. */
	public function inspect(string $dir): array
	{
		[$code, $json, $error] = $this->run($dir, [$this->qpdf, '--json=2', '--json-stream-data=none',
			'--json-key=qpdf', '--json-key=pages', '--json-key=encrypt', 'source.pdf']);
		if ($code !== 0) {
			if (stripos($error, 'password') !== false || stripos($error, 'encrypted') !== false) {
				return ['risk' => 'Encrypted or password-protected PDF.'];
			}
			if (stripos($error, 'unrecognized argument') !== false) {
				throw new RuntimeException('Install a qpdf version with JSON v2 support.');
			}
			return ['risk' => 'Damaged PDF or qpdf inspection failed.'];
		}
		$data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!isset($data['encrypt']['encrypted'], $data['qpdf'][1], $data['pages'])) {
			throw new RuntimeException('Incomplete qpdf inspection.');
		}
		$pages = count($data['pages']);
		$risk = match (true) {
			$data['encrypt']['encrypted'] => 'Encrypted PDF.',
			!$pages => 'No pages.',
			default => self::risk($data['qpdf'][1]),
		};
		return ['pages' => $pages, 'risk' => $risk];
	}

	private static function risk(array $dictionary): ?string
	{
		if (isset($dictionary['/ByteRange']) || isset($dictionary['/DocMDP']) || isset($dictionary['/Perms'])
			|| ($dictionary['/Type'] ?? '') === '/Sig' || ($dictionary['/FT'] ?? '') === '/Sig') {
			return 'Digital signature or signature permissions.';
		}
		if (isset($dictionary['/AcroForm']) || isset($dictionary['/XFA']) || ($dictionary['/Subtype'] ?? '') === '/Widget') {
			return 'Interactive form or signature.';
		}
		if (!empty($dictionary['/Annots']) || ($dictionary['/Type'] ?? '') === '/Annot') {
			return 'Page annotations.';
		}
		foreach ($dictionary as $value) {
			if (is_array($value) && ($reason = self::risk($value)) !== null) {
				return $reason;
			}
		}
		return null;
	}

	public function valid(string $dir, string $file): bool
	{
		return $this->run($dir, [$this->qpdf, '--check', $file])[0] === 0;
	}

	public function convert(string $dir, string $tool): string
	{
		$file = "$tool.pdf";
		if ($tool === 'qpdf') {
			$args = [$this->qpdf, '--object-streams=disable', '--stream-data=preserve', 'source.pdf', $file];
		} else {
			if (!$this->ghostscript) {
				throw new RuntimeException('Ghostscript is missing from PATH.');
			}
			$args = [$this->ghostscript, '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dQUIET', '-dPDFSTOPONERROR',
				'-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.4', '-dAutoRotatePages=/None',
				"-sOutputFile=$file", '-f', 'source.pdf'];
		}
		[$code] = $this->run($dir, $args);
		if ($code !== 0 || !is_file("$dir/$file") || !$this->valid($dir, $file)) {
			throw new RuntimeException('Conversion or structural verification failed.');
		}
		return "$dir/$file";
	}

	/** Use an argument array and private filenames so paths never become shell or tool options. */
	private function run(string $dir, array $args): array
	{
		$out = tmpfile();
		$err = tmpfile();
		if (!$out || !$err) {
			throw new RuntimeException('Cannot capture PDF tool output.');
		}
		$process = @proc_open($args, [0 => ['pipe', 'r'], 1 => $out, 2 => $err], $pipes, $dir);
		if (!$process) {
			throw new RuntimeException('Cannot launch PDF tool.');
		}
		fclose($pipes[0]);
		$deadline = microtime(true) + 120;
		try {
			do {
				$status = proc_get_status($process);
				if (!$status['running']) {
					break;
				}
				if (microtime(true) >= $deadline) {
					proc_terminate($process);
					throw new RuntimeException('PDF tool timed out.');
				}
				usleep(10000);
			} while (true);
			rewind($out);
			rewind($err);
			return [$status['exitcode'], stream_get_contents($out), stream_get_contents($err, 4096)];
		} finally {
			proc_close($process);
			fclose($out);
			fclose($err);
		}
	}
}
