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
	public function inspect(string $dir, string $file = 'source.pdf', bool $normalize = false): array
	{
		$normalize = $normalize && $file === 'source.pdf';
		[$code, $json, $error] = $this->run($dir, [$this->qpdf, '--json=2', '--json-stream-data=none',
			'--json-key=qpdf', '--json-key=pages', '--json-key=encrypt', $file]);
		if (!PdfInspection::accepted($code, $error, $normalize)) {
			if (stripos($error, 'password') !== false || stripos($error, 'encrypted') !== false) {
				return ['risk' => 'Encrypted or password-protected PDF.'];
			}
			if (stripos($error, 'unrecognized argument') !== false) {
				throw new RuntimeException('Install a qpdf version with JSON v2 support.');
			}
			return ['risk' => 'Damaged PDF or qpdf inspection failed.'];
		}
		$info = PdfInspection::analyze(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
		if ($info['risk']) {
			return $info;
		}
		[$check, , $diagnostics] = $this->run($dir, [$this->qpdf, '--check', $file]);
		if (!PdfInspection::accepted($check, $diagnostics, $normalize)) {
			$info['risk'] = 'Failed the qpdf integrity check.';
		}
		$info['warnings'] = $code === 3 || $check === 3;
		return $info;
	}

	public function convert(string $dir, string $tool, array $source, bool $normalize): string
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
		[$code, , $error] = $this->run($dir, $args);
		if (!PdfInspection::accepted($code, $error, $normalize && $tool === 'qpdf') || !is_file("$dir/$file")) {
			throw new RuntimeException('Conversion or structural verification failed.');
		}
		// Output inspection is always strict, even if the input had recoverable warnings.
		$info = $this->inspect($dir, $file);
		if ($info['risk']) {
			throw new RuntimeException('Unsafe conversion result: ' . $info['risk']);
		}
		if ($info['pages'] !== $source['pages'] || $info['features'] !== $source['features']) {
			throw new RuntimeException('Conversion changed the page count or form and annotation counts.');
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
			return [$status['exitcode'], stream_get_contents($out), stream_get_contents($err)];
		} finally {
			proc_close($process);
			fclose($out);
			fclose($err);
		}
	}
}
