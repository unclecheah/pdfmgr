<?php
declare(strict_types=1);

namespace PdfMgr;

use RuntimeException;

final class PdfCommand
{
	public function __construct(private readonly string $app) {}

	public function execute(Arguments $args, Config $config, string $host): array
	{
		$target = PdfTarget::resolve($args->operands[0], $config, $host);
		foreach (['fpdf/fpdf.php', 'fpdi/src/autoload.php'] as $library) {
			if (!is_file("$this->app/$library")) {
				throw new RuntimeException("Missing PDF library: $library");
			}
			require_once "$this->app/$library";
		}
		$execute = isset($args->flags['-x']);
		$worker = new PdfProcessor(PdfTools::discover(), new BackupStore($target->root));
		$results = ['target' => $args->operands[0], 'execute' => $execute, 'total' => 0,
			'compatible' => 0, 'incompatible' => 0, 'skipped' => 0, 'converted' => 0, 'failed' => 0, 'files' => []];
		$lines = [];
		if ($target->warning) {
			$results['warning'] = $target->warning;
			$lines[] = 'WARNING: ' . $target->warning;
		}
		// Complete enumeration before conversion so new backups cannot enter the work list.
		$files = iterator_to_array($target->files($config->filters));
		$show = stream_isatty(STDERR) && !isset($args->flags['-q']) && !isset($args->flags['--json']);
		foreach ($files as $relative => $path) {
			if ($show) {
				fprintf(STDERR, "\rTesting PDF %d/%d", $results['total'] + 1, count($files));
			}
			$row = ['path' => $relative] + $worker->process($path, $execute);
			$results['files'][] = $row;
			$status = $row['status'];
			$results[$status]++;
			$results['total']++;
			if ($status !== 'compatible' || isset($args->flags['-v'])) {
				$line = "$status  $relative";
				if (isset($row['pages'])) {
					$line .= ' (' . $row['pages'] . ($row['pages'] === 1 ? ' page)' : ' pages)');
				}
				if (isset($row['reason'])) {
					$line .= '  ' . $row['reason'];
				}
				if (isset($row['tool'])) {
					$line .= '  via ' . $row['tool'] . '  Backup: ' . $row['backup'];
				}
				$lines[] = $line;
			}
		}
		if ($show && $files) {
			fwrite(STDERR, PHP_EOL);
		}
		$summary = sprintf('%d PDFs: %d compatible, %d incompatible',
			$results['total'], $results['compatible'], $results['incompatible']);
		if ($execute) {
			$summary .= sprintf(', %d skipped, %d converted', $results['skipped'], $results['converted']);
		}
		$lines[] = $summary . sprintf(', %d failed', $results['failed']);
		return [$results, implode(PHP_EOL, $lines)];
	}
}
