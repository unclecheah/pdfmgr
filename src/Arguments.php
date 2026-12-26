<?php
declare(strict_types=1);

namespace PdfMgr;

use InvalidArgumentException;

final class Arguments
{
	public const COMMANDS = [
		'help' => 'help [command]',
		'nodes' => 'nodes',
		'status' => 'status',
		'helper' => 'helper <node>',
		'init' => 'init <node>',
		'update' => 'update [--full] <node>',
		'fpdi' => 'fpdi [-x] <target>',
		'sync' => 'sync [-f] [-x | --cached] <source> <destination>',
	];

	private const OPTIONS = [
		'update' => ['--full'],
		'fpdi' => ['-x'],
		'sync' => ['-x', '-f', '--cached'],
	];

	private function __construct(
		public readonly string $command,
		public readonly array $operands,
		public readonly array $flags,
		public readonly ?string $config
	) {}

	public static function parse(array $tokens): self
	{
		$words = $flags = [];
		$config = null;
		$literal = false;
		while ($tokens) {
			$token = array_shift($tokens);
			if ($literal || !str_starts_with($token, '-')) {
				$words[] = $token;
			} elseif ($token === '--') {
				$literal = true;
			} elseif ($token === '--config' || str_starts_with($token, '--config=')) {
				if ($config !== null) {
					throw new InvalidArgumentException('Specify --config only once.');
				}
				$config = $token === '--config' ? array_shift($tokens) : substr($token, 9);
				if ($config === null || trim($config) === '' || str_starts_with($config, '-')) {
					throw new InvalidArgumentException('Expected a file path after --config.');
				}
			} elseif (preg_match('/^-[vqxf]+$/D', $token)) {
				foreach (str_split(substr($token, 1)) as $option) {
					$flags['-' . $option] = true;
				}
			} else {
				$flags[$token] = true;
			}
		}

		$command = array_shift($words) ?? 'help';
		if (!isset(self::COMMANDS[$command])) {
			throw new InvalidArgumentException('Unknown command. Run php pdfmgr.php help.');
		}
		$allowed = array_merge(['--help', '--json', '-q', '-v'], self::OPTIONS[$command] ?? []);
		foreach ($flags as $option => $_) {
			if (!in_array($option, $allowed, true)) {
				throw new InvalidArgumentException("Unsupported option for $command. Run php pdfmgr.php $command --help.");
			}
		}
		if (isset($flags['-q'], $flags['-v'])) {
			throw new InvalidArgumentException('Choose either -q or -v.');
		}
		if (isset($flags['--cached'], $flags['-x'])) {
			throw new InvalidArgumentException('--cached is preview only. Remove -x to compare saved indexes.');
		}
		if (isset($flags['--help']) && $command !== 'help') {
			$words = [$command];
			$command = 'help';
		}
		$expected = match ($command) {
			'help' => count($words) <= 1 && (!$words || isset(self::COMMANDS[$words[0]])),
			'nodes', 'status' => !$words,
			'sync' => count($words) === 2,
			default => count($words) === 1,
		};
		if (!$expected || in_array('', $words, true)) {
			throw new InvalidArgumentException('Usage: php pdfmgr.php ' . self::COMMANDS[$command]);
		}
		return new self($command, $words, $flags, $config);
	}
}
