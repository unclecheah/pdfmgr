<?php
declare(strict_types=1);

function check(bool $ok, string $label): void
{
	if (!$ok) {
		throw new RuntimeException("Failed: $label");
	}
	echo "PASS $label\n";
}

function cli(string $app, string ...$args): array
{
	$process = proc_open([PHP_BINARY, "$app/pdfmgr.php", ...$args], [
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	], $pipes, dirname($app));
	if (!is_resource($process)) {
		throw new RuntimeException('Failed to launch PHP.');
	}
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return [proc_close($process), $out, $err];
}

function writeConfig(string $app, array $data): void
{
	file_put_contents("$app/config.json", "\xEF\xBB\xBF" . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

function fixture(): string
{
	$root = dirname(__DIR__);
	$app = sys_get_temp_dir() . '/pdfmgr test ' . bin2hex(random_bytes(8));
	if (!mkdir($app, 0700)) {
		throw new RuntimeException('Cannot create test directory.');
	}
	mkdir("$app/src");
	foreach (['pdfmgr.php', 'help.txt', 'config.example.json'] as $file) {
		copy("$root/$file", "$app/$file");
	}
	foreach (glob("$root/src/*.php") as $file) {
		copy($file, "$app/src/" . basename($file));
	}
	return $app;
}

function removeFixture(string $dir): void
{
	foreach (new FilesystemIterator($dir) as $entry) {
		$path = $entry->getPathname();
		if ($entry->isLink() || !$entry->isDir()) {
			unlink($path);
		} else {
			removeFixture($path);
		}
	}
	rmdir($dir);
}
