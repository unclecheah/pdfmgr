<?php
declare(strict_types=1);

use PdfMgr\CollectionScanner;
use PdfMgr\IndexBuilder;
use PdfMgr\IndexDatabase;
use PdfMgr\IndexStore;
use PdfMgr\PathFilter;

require __DIR__ . '/support.php';
foreach (['CollectionScanner', 'IndexBuilder', 'IndexDatabase', 'IndexStore', 'PathFilter'] as $class) {
	require dirname(__DIR__) . "/src/$class.php";
}

function runJson(string $app, string ...$args): array
{
	[$code, $out, $err] = cli($app, '--json', ...$args);
	if ($code || $err !== '') {
		throw new RuntimeException(implode(' ', $args) . " failed: $out $err");
	}
	return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
}

function rows(string $index): array
{
	$db = new PDO("sqlite:$index");
	return $db->query('SELECT path, type, size, mtime, sha256 FROM entries')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

$app = fixture();
try {
	$root = "$app/collection";
	$index = "$root/.pdfmgr/index.sqlite";
	$cache = "$app/cache/choir.sqlite";
	$settings = [
		'version' => 1, 'logging' => ['enabled' => false],
		'ignore' => ['archive/', '*.tmp', '~$*', '/private/*', 'work/'],
		'include' => ['keep.tmp', 'private/allowed.txt', '.pdfmgr/**'],
		'nodes' => [
			'choir' => [
				'type' => 'local', 'rootDir' => "$app/wrong", 'hostname' => 'different-computer',
				'networkDir' => $root, 'ignore' => ['*.bak', 'keep.tmp'],
				'include' => ['music/archive/**/voice?.bak'],
			],
			'web' => ['type' => 'ftps', 'host' => 'test.invalid', 'rootDir' => 'web', 'username' => 'user', 'password' => ''],
		],
	];
	writeConfig($app, $settings);
	[$code, $out] = cli($app, 'update', '--help');
	check(!$code && str_contains($out, '.pdfmgr/index.sqlite') && !str_contains($out, 'not yet available'), 'active index help');
	foreach ([['init', 'missing'], ['init', 'web'], ['init', 'choir']] as $args) {
		[$code, $out, $err] = cli($app, ...$args);
		check($code !== 0 && !$out && $err && !file_exists("$app/cache"), 'reject unavailable ' . implode(' ', $args));
	}
	foreach (['music/Archive/sub', 'music/empty', 'private', 'work', '.pdfmgr/backup', 'music/.PDFMGR'] as $dir) {
		mkdir("$root/$dir", 0700, true);
	}
	$files = [
		'music/华语 楽譜.pdf' => 'first', 'music/track.wav' => "\x00\xFFbinary",
		'empty.txt' => '', 'music/keep.tmp' => 'ok', 'private/allowed.txt' => 'ok',
		'music/Archive/sub/voice1.bak' => 'kept', '123' => 'number',
	];
	$ignored = [
		'~$doc' => '', 'music/Archive/other.pdf' => '', 'music/test.bak' => '',
		'music/Archive/sub/voice10.bak' => '', 'music/ignored.TMP' => '',
		'private/other.txt' => '', 'work/other' => '', '.pdfmgr/backup/keep.tmp' => '',
		'music/.PDFMGR/keep.tmp' => '',
	];
	foreach ($files + $ignored as $path => $contents) {
		file_put_contents("$root/$path", $contents);
	}
	[$code, , $err] = cli($app, 'update', 'choir');
	check($code === 1 && str_contains($err, 'init choir') && !is_file($index), 'update needs an initialized node');
	$init = runJson($app, 'init', 'choir', '-v');
	check($init['via'] === 'networkDir' && !is_dir("$app/wrong"), 'select networkDir without using local fallback');
	check($init['files'] === count($files) && $init['hashed'] === count($files) && !$init['reused'], 'full initial hash count');
	check($init['bytes'] === array_sum(array_map('strlen', $files)), 'total indexed bytes');
	check(hash_file('sha256', $index) === hash_file('sha256', $cache), 'identical local and node SQLite snapshots');
	$entries = rows($index);
	foreach ($files as $path => $contents) {
		check(($entries[$path]['sha256'] ?? null) === hash('sha256', $contents), "content hash $path");
	}
	check(!array_intersect_key($entries, $ignored), 'global, per-node and internal exclusions');
	check($entries['music/empty']['type'] === 'directory' && $entries['music/empty']['sha256'] === null, 'index empty directories');
	check(!isset($entries['work']) && !isset($entries['music/Archive']) && !isset($entries['.pdfmgr']), 'excluded directories');
	$update = runJson($app, 'update', 'choir');
	check($update['reused'] === count($files) && !$update['hashed'] && !$update['removed'], 'incremental reuse');
	$oldTime = $entries['music/华语 楽譜.pdf']['mtime'];
	file_put_contents("$root/music/华语 楽譜.pdf", 'other');
	touch("$root/music/华语 楽譜.pdf", $oldTime);
	file_put_contents("$root/music/track.wav", 'longer content');
	file_put_contents("$root/new.txt", 'new');
	unlink("$root/123");
	rmdir("$root/music/empty");
	unlink($cache);
	$update = runJson($app, 'update', '-v', 'choir');
	check($update['hashed'] === 2 && $update['changed'] === 1 && $update['added'] === 1 && $update['removed'] === 1, 'detect additions, size changes and removals');
	check(in_array(['removed', '123'], $update['changes'], true), 'verbose paths preserve numeric names');
	check(!isset(rows($index)['music/empty']) && is_file($cache), 'remove empty directory and restore missing cache');
	check(rows($cache)['music/华语 楽譜.pdf']['sha256'] === hash('sha256', 'first'), 'quick scan reuses same size and time');
	$full = runJson($app, 'update', 'choir', '--full');
	check($full['changed'] === 1 && $full['hashed'] === count($files) && !$full['reused'], 'full scan rehashes everything');
	check(rows($cache)['music/华语 楽譜.pdf']['sha256'] === hash('sha256', 'other'), 'full scan catches preserved timestamp edit');
	touch("$root/new.txt", time() - 300);
	$update = runJson($app, 'update', 'choir');
	check($update['hashed'] === 1 && !$update['changed'], 'metadata change alone refreshes hash without content change');
	$settings['caseSensitive'] = true;
	writeConfig($app, $settings);
	runJson($app, 'update', 'choir');
	check(isset(rows($cache)['music/ignored.TMP']), 'case-sensitive filtering');
	$settings['caseSensitive'] = false;
	writeConfig($app, $settings);
	[$code, $out, $err] = cli($app, '-q', 'init', 'choir');
	check(!$code && !$out && !$err && !isset(rows($cache)['music/ignored.TMP']), 'quiet rebuild after filter changes');

	$before = hash_file('sha256', $index);
	$lock = fopen("$root/.pdfmgr/index.lock", 'c+b');
	flock($lock, LOCK_EX);
	[$code, , $err] = cli($app, 'update', 'choir');
	fclose($lock);
	check($code === 1 && str_contains($err, 'lock'), 'prevent concurrent indexing');
	$scanner = new CollectionScanner(realpath($root), new PathFilter($settings, $settings['nodes']['choir']), false);
	$store = new IndexStore($root, "$app/cache", 'choir');
	file_put_contents("$root/zzzz.tmp2", 'disappearing');
	$failed = false;
	try {
		$store->refresh(new IndexBuilder($scanner), false, true, false, static function (int $done) use ($root): void {
			if ($done === 1) {
				unlink("$root/zzzz.tmp2");
			}
		});
	} catch (RuntimeException $e) {
		$failed = str_contains($e->getMessage(), 'zzzz.tmp2');
	}
	check($failed && $before === hash_file('sha256', $index) && $before === hash_file('sha256', $cache), 'interrupted scan preserves both snapshots');
	check(!glob("$app/cache/*.tmp") && !glob("$root/.pdfmgr/*.tmp"), 'cleanup after failure');

	rename($root, "$app/offline");
	[$code] = cli($app, 'update', 'choir');
	check($code === 1 && !is_dir($root) && $before === hash_file('sha256', $cache), 'offline share leaves cache intact');
	$status = runJson($app, 'status');
	check($status['cache'][0]['node'] === 'choir' && $status['cache'][0]['files'] === count($files), 'offline status reads the local snapshot');
	rename("$app/offline", $root);
	file_put_contents($index, 'broken');
	[$code, $out, $err] = cli($app, 'update', 'choir', '--json');
	check($code === 1 && !$err && !json_decode($out, true)['ok'] && $before === hash_file('sha256', $cache), 'corrupt node index never overwrites good cache');
	runJson($app, 'init', 'choir');
	check(count(rows($index)) === count($entries) - 1, 'init rebuilds damaged index');
	$settings['nodes']['blank'] = ['type' => 'local', 'rootDir' => "$app/empty"];
	mkdir("$app/empty");
	writeConfig($app, $settings);
	$empty = runJson($app, 'init', 'blank');
	check(!$empty['files'] && !$empty['directories'] && !$empty['bytes'], 'empty root');

	$settings['nodes']['合唱團'] = ['type' => 'local', 'rootDir' => "$app/合唱團"];
	mkdir("$app/合唱團");
	file_put_contents("$app/合唱團/曲目.txt", 'songs');
	writeConfig($app, $settings);
	runJson($app, 'init', '合唱團');
	$wide = runJson($app, 'update', '合唱團');
	check($wide['reused'] === 1 && is_file("$app/cache/合唱團.sqlite"), 'Unicode CLI node, root, filename and cache');
	$settings['nodes']['other'] = $settings['nodes']['choir'];
	writeConfig($app, $settings);
	[$code, , $err] = cli($app, 'update', 'other');
	check($code === 1 && str_contains($err, 'does not belong') && !is_file("$app/cache/other.sqlite"), 'reject a different node identity on update');
} finally {
	removeFixture($app);
}
