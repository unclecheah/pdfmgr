<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;
use RuntimeException;

final class Application
{
	public function __construct(private readonly string $app) {}

	public function run(array $tokens): int
	{
		$json = in_array('--json', $tokens, true);
		try {
			$args = Arguments::parse($tokens);
			$json = isset($args->flags['--json']);
			$command = $args->command;
			if ($command === 'help') {
				$text = $this->help($args->operands[0] ?? null);
				$result = ['help' => $text];
			} else {
				$path = $args->config ?? $this->app . '/config.json';
				$standalone = $command === 'fpdi' && $args->config === null && !file_exists($path);
				$config = $standalone ? Config::standalone() : Config::load($path);
				$host = gethostname() ?: '';
				$verbose = isset($args->flags['-v']);
				if ($command === 'nodes') {
					[$result, $text] = $this->nodes($config, $host, $verbose);
				} elseif ($command === 'helper') {
					$name = $args->operands[0];
					$node = $config->nodes[$name] ?? null;
					if (!$node || $node['type'] === 'local') {
						throw new InvalidArgumentException('Specify a configured FTP or FTPS node.');
					}
					$package = new HelperPackage($name, $node, $config->filters);
					$file = $package->save($this->app . '/cache', $name, basename($node['helper']->path));
					$result = ['node' => $name, 'file' => $file, 'version' => $package->version];
					$text = "Helper built locally at $file";
				} elseif ($command === 'init' || $command === 'update') {
					[$result, $text] = (new IndexCommand($this->app))->execute($args, $config, $host);
				} elseif ($command === 'fpdi') {
					[$result, $text] = (new PdfCommand($this->app))->execute($args, $config, $host);
				} elseif ($command === 'sync') {
					[$result, $text] = (new SyncCommand($this->app))->execute($args, $config, $host);
				} else {
					$result = Status::inspect($config, $host, $this->app);
					$lines = [];
					foreach ($result as $key => $value) {
						$lines[] = str_pad($key, 14) . $value;
					}
					$result['cache'] = Status::cache($config, $this->app);
					foreach ($result['cache'] as $row) {
						$lines[] = 'Cache ' . $row['node'] . '  ' . ($row['error']
							?? sprintf('%d files, %d directories, %s', $row['files'], $row['directories'], $row['generated_at']));
					}
					$text = implode(PHP_EOL, $lines);
				}
				if ($verbose) {
					$result['config'] = $standalone ? null : $path;
					$text .= PHP_EOL . 'Configuration: ' . ($standalone ? 'standalone defaults' : $path);
				}
				if ($config->logging) {
					(new Logger($this->app . '/logs'))->record($command, count($config->nodes), $config->retentionDays, $result);
				}
			}
			$failed = ($result['failed'] ?? 0) > 0;
			if ($json) {
				$this->json(['ok' => !$failed, 'command' => $command] + $result);
			} elseif ($failed && isset($args->flags['-q'])) {
				fwrite(STDERR, 'pdfmgr: ' . $result['failed'] . " $command operations failed." . PHP_EOL);
			} elseif (!isset($args->flags['-q'])) {
				fwrite(STDOUT, rtrim($text) . PHP_EOL);
			}
			return $failed ? 1 : 0;
		} catch (InvalidArgumentException | RuntimeException $error) {
			$code = $error instanceof InvalidArgumentException ? 2 : 1;
			if ($json) {
				$this->json(['ok' => false, 'error' => $error->getMessage()]);
			} else {
				fwrite(STDERR, 'pdfmgr: ' . $error->getMessage() . PHP_EOL);
			}
			return $code;
		}
	}

	private function json(array $data): void
	{
		fwrite(STDOUT, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
	}

	private function nodes(Config $config, string $host, bool $verbose): array
	{
		$resolver = new NodeResolver($host);
		$rows = $lines = [];
		foreach ($config->nodes as $name => $node) {
			$row = $resolver->resolve((string) $name, $node);
			$rows[] = $row;
			$location = isset($row['host']) ? $row['host'] . ':' . $row['port'] . ' ' : '';
			$line = sprintf('%-14s %-6s %-12s %s%s', $name, $row['type'], $row['via'], $location, $row['path']);
			if (isset($row['warning'])) {
				$line .= '  WARNING: ' . $row['warning'];
			}
			$lines[] = $line;
		}
		if ($verbose) {
			array_unshift($lines, 'Host: ' . ($host ?: 'unknown') . ' (paths only, no connectivity checks)');
		}
		return [['host' => $host, 'nodes' => $rows], implode(PHP_EOL, $lines)];
	}

	private function help(?string $topic): string
	{
		$page = @file_get_contents($this->app . '/help.txt');
		if ($page === false) {
			throw new RuntimeException('Cannot read help.txt.');
		}
		if ($topic === null) {
			return $page;
		}
		$sections = preg_split('/\R\R/', trim($page));
		$selected = ['general options', $topic];
		if (in_array($topic, ['init', 'update'], true)) {
			$selected[] = 'index storage';
		}
		if (in_array($topic, ['init', 'update', 'sync', 'helper'], true)) {
			$selected[] = 'remote nodes';
		}
		if (in_array($topic, ['sync', 'fpdi'], true)) {
			$selected[] = 'backups';
		}
		$parts = ['Usage: php pdfmgr.php ' . Arguments::COMMANDS[$topic]];
		foreach ($sections as $block) {
			$title = strtolower(strtok($block, "\r\n"));
			if (in_array($title, $selected, true)) {
				$parts[] = $block;
			}
		}
		return implode(PHP_EOL . PHP_EOL, $parts);
	}
}
