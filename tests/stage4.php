<?php
declare(strict_types=1);

use PdfMgr\ResumableTransfer;
use PdfMgr\SyncPath;

require __DIR__ . '/support.php';
foreach (['CollectionScanner', 'IndexStore', 'ResumableTransfer', 'SyncPath'] as $class) {
	require dirname(__DIR__) . "/src/$class.php";
}

function syncResult(string $app, string ...$args): array
{
	[$code, $out, $err] = cli($app, 'sync', '--json', ...$args);
	clearstatcache(true);
	if ($code || $err !== '') {
		throw new RuntimeException(implode(' ', $args) . " failed: $out $err");
	}
	$report = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
	$report['paths'] = array_column($report['actions'], null, 'path');
	return $report;
}

function indexRows(string $file): array
{
	$db = new PDO("sqlite:$file");
	return $db->query('SELECT path, sha256 FROM entries')->fetchAll(PDO::FETCH_KEY_PAIR);
}

$app = fixture();
try {
	$a = "$app/source";
	$b = "$app/target";
	mkdir("$a/music/empty", 0700, true);
	mkdir($b);
	$settings = [
		'version' => 1, 'logging' => ['enabled' => false], 'ignore' => ['*.tmp'],
		'nodes' => [
			'a' => ['type' => 'local', 'rootDir' => $a, 'ignore' => ['private/']],
			'b' => ['type' => 'local', 'rootDir' => "$app/wrong", 'networkDir' => $b, 'hostname' => 'other-pc', 'ignore' => ['*.bak']],
			'alias' => ['type' => 'local', 'rootDir' => $a],
			'child' => ['type' => 'local', 'rootDir' => "$a/music"],
			'web' => ['type' => 'ftps', 'host' => 'test.invalid', 'rootDir' => 'remote', 'username' => 'test', 'password' => ''],
		],
	];
	writeConfig($app, $settings);
	[$code, $out] = cli($app, 'sync', '--help');
	check(!$code && str_contains($out, 'sync -fx') && str_contains($out, 'resume') && str_contains($out, 'Backups'), 'active help covers forced changes, backups and resuming');
	foreach ([['a','a'], ['a','alias'], ['a','child'], ['a','missing'], ['a','web'], ['--cached','a','b'], ['--cached','-fx','a','b']] as $args) {
		[$code, $out, $err] = cli($app, 'sync', ...$args);
		check($code !== 0 && !$out && $err !== '', 'reject ' . implode(' ', $args));
	}
	check(!is_dir("$a/.pdfmgr") && !is_dir("$b/.pdfmgr"), 'invalid requests never initialize roots');

	$now = time() - 100;
	file_put_contents("$a/music/乐谱.txt", "abc\x00def");
	file_put_contents("$a/0", '');
	file_put_contents("$a/hidden.bak", 'ignored by destination');
	file_put_contents("$b/ignored.tmp", 'ignored by both');
	mkdir("$b/private");
	file_put_contents("$b/private/local.txt", 'ignored by source');
	file_put_contents("$b/extra.txt", 'only on b');
	foreach (['older' => -10, 'newer' => 10, 'equal' => 0, 'same' => 20] as $file => $offset) {
		file_put_contents("$a/$file", "a-$file");
		file_put_contents("$b/$file", $file === 'same' ? 'a-same' : "b-$file");
		touch("$a/$file", $now);
		touch("$b/$file", $now + $offset);
	}
	$preview = syncResult($app, 'a', 'b');
	check(!$preview['execute'] && $preview['counts']['copy'] === 2 && $preview['counts']['mkdir'] === 2, 'live preview auto-initializes both indexes and includes empty directories');
	check($preview['paths']['older']['action'] === 'replace' && $preview['counts']['conflict'] === 2, 'first sync honors newer destination and equal-time conflicts');
	check($preview['counts']['same'] === 1 && $preview['counts']['keep'] === 1, 'skip equal hashes and preserve destination-only files');
	check(!file_exists("$b/music") && !is_dir("$a/.pdfmgr/history") && !is_dir("$b/.pdfmgr/backup"), 'preview leaves files, backups and baseline alone');
	$forced = syncResult($app, '-f', 'a', 'b');
	check($forced['counts']['delete'] === 1 && $forced['counts']['replace'] === 3 && is_file("$b/extra.txt"), 'forced preview includes overwrites and removals without applying');
	$ordinary = syncResult($app, 'a', '-x', 'b');
	check($ordinary['applied'] === 5 && is_dir("$b/music/empty") && is_file("$b/0") && !file_exists("$app/wrong"), 'execute using networkDir and create zero-length file');
	check(file_get_contents("$b/music/乐谱.txt") === "abc\x00def" && filemtime("$b/music/乐谱.txt") === filemtime("$a/music/乐谱.txt"), 'binary data and Unicode path with preserved mtime');
	check(file_get_contents($ordinary['paths']['older']['backup']) === 'b-older' && file_get_contents("$b/older") === 'a-older', 'verify backup on normal overwrite');
	check(file_get_contents("$b/newer") === 'b-newer' && file_get_contents("$b/equal") === 'b-equal' && is_file("$b/extra.txt"), 'ordinary conflicts and destination-only content stay untouched');
	$ha = "$a/.pdfmgr/history/b.sqlite";
	$hb = "$b/.pdfmgr/history/a.sqlite";
	check(hash_file('sha256', $ha) === hash_file('sha256', $hb) && count(indexRows($ha)) === 4, 'pair history contains only synchronized paths on both nodes');
	check(indexRows("$app/cache/b.sqlite")['older'] === hash('sha256','a-older'), 'refresh destination cache after execution');

	$done = syncResult($app, '-fx', 'a', 'b');
	check($done['counts']['delete'] === 1 && !file_exists("$b/extra.txt") && file_get_contents($done['paths']['extra.txt']['backup']) === 'only on b', 'forced deletion preserves original in backup');
	check(!file_exists("$b/hidden.bak") && is_file("$b/private/local.txt") && is_file("$b/ignored.tmp"), 'force honors both node filters');
	check(file_get_contents("$b/newer") === 'a-newer' && file_get_contents($done['paths']['newer']['backup']) === 'b-newer', 'force backs up and overwrites newer content');
	check(syncResult($app, '-x', 'a', 'b')['applied'] === 0, 'repeat execution is idempotent');
	writeConfig($app, array_replace($settings, ['logging' => ['enabled' => true]]));
	[$code, $out, $err] = cli($app, 'sync', '-q', '--cached', 'a', 'b');
	$record = json_decode(file_get_contents(glob("$app/logs/*.log")[0]), true, 512, JSON_THROW_ON_ERROR);
	check(!$code && !$out && !$err && $record['cached'] && $record['counts']['same'] > 0 && !isset($record['actions']), 'quiet cached preview logs summary without file paths');
	writeConfig($app, $settings);
	$baseline = hash_file('sha256', $ha);
	file_put_contents("$a/same", 'source changed');
	touch("$a/same", $now - 100);
	file_put_contents("$b/equal", 'changed on b');
	file_put_contents("$a/older", 'changed on a');
	file_put_contents("$b/older", 'changed differently on b');
	unlink("$a/newer");
	file_put_contents("$b/newer", 'different copy on b');
	unlink("$b/0");
	file_put_contents("$a/0", 'changed after delete');
	$bidirectional = syncResult($app, 'a', 'b');
	check($bidirectional['counts']['conflict'] === 4 && $bidirectional['paths']['same']['action'] === 'replace', 'use baseline over timestamps and detect edit/delete conflicts');
	check(hash_file('sha256', $ha) === $baseline && hash_file('sha256', $hb) === $baseline, 'live previews preserve pair baseline');
	rename($a, "$app/offline-a");
	rename($b, "$app/offline-b");
	$cached = syncResult($app, 'a', 'b', '--cached');
	check($cached['warnings'] && $cached['actions'] === $bidirectional['actions'], 'offline preview uses cached pair history and warns about stale data');
	rename("$app/offline-a", $a);
	rename("$app/offline-b", $b);
	$partial = syncResult($app, 'a', 'b', '-x');
	check($partial['applied'] === 1 && indexRows($ha)['older'] === hash('sha256', 'a-older'), 'successful paths advance while conflicts retain history');
	$reverse = syncResult($app, 'b', 'a', '-x');
	check($reverse['paths']['equal']['action'] === 'replace' && file_get_contents("$a/equal") === 'changed on b', 'reverse direction shares baseline');
	$resolve = syncResult($app, '-xf', 'a', 'b');
	check(!is_file("$b/newer") && file_get_contents("$b/0") === 'changed after delete' && $resolve['counts']['conflict'] === 0, 'force resolves delete/edit conflicts in favor of source');

	rename("$a/music/乐谱.txt", "$a/music/renamed.txt");
	$rename = syncResult($app, '-x', 'a', 'b');
	check($rename['counts']['rename'] === 1 && $rename['bytes'] === 0 && !is_file("$b/music/乐谱.txt") && is_file("$b/music/renamed.txt"), 'same-directory rename without copying or force');
	check(!isset(indexRows($ha)['music/乐谱.txt']) && isset(indexRows($ha)['music/renamed.txt']), 'rename moves baseline');
	rmdir("$a/music/empty");
	syncResult($app, '-fx', 'a', 'b');
	check(!is_dir("$b/music/empty"), 'forced removal of empty directory');

	mkdir("$b/archive");
	mkdir("$a/music/scores");
	$old = "archive/Mary's Boy Child --.pdf";
	$new = "music/scores/Mary's Boy Child --.pdf";
	file_put_contents("$b/$old", 'unique score');
	file_put_contents("$a/$new", 'unique score');
	$preview = syncResult($app, 'a', 'b');
	check($preview['paths'][$new]['from'] === $old && $preview['counts']['rename'] === 1
		&& !$preview['counts']['copy'] && !$preview['counts']['delete'] && is_file("$b/$old") && !is_dir("$b/music/scores"),
		'preview a cross-directory move without history or changes');
	$move = syncResult($app, '-x', 'a', 'b');
	check($move['counts']['rename'] === 1 && !$move['bytes'] && !is_file("$b/$old") && is_dir("$b/archive")
		&& file_get_contents("$b/$new") === 'unique score', 'ordinary move creates new parent and leaves empty directory');
	check(syncResult($app, '--cached', 'a', 'b')['counts']['rename'] === 0 && isset(indexRows($ha)[$new]),
		'move refreshes indexes and history');
	rename("$b/$new", "$b/$old");
	$reverseMove = syncResult($app, '-x', 'a', 'b');
	check($reverseMove['counts']['warning'] === 2 && is_file("$b/$old") && !is_file("$b/$new"),
		'ordinary execution protects an independent destination move');
	$restore = syncResult($app, '-fx', 'a', 'b');
	check($restore['counts']['rename'] === 1 && !$restore['bytes'] && is_file("$b/$new") && !is_dir("$b/archive"),
		'force restores source location before removing obsolete directory');
	rename("$a/$new", "$a/乐谱.pdf");
	rmdir("$a/music/scores");
	$move = syncResult($app, '-fx', 'a', 'b');
	check($move['paths']['乐谱.pdf']['from'] === $new && !$move['bytes'] && !is_dir("$b/music/scores")
		&& file_get_contents("$b/乐谱.pdf") === 'unique score', 'move to root and change filename without transfer');
	check(!isset(indexRows($ha)[$new]) && isset(indexRows($ha)['乐谱.pdf']) && syncResult($app, '-x', 'b', 'a')['applied'] === 0,
		'new baseline replaces the old path and reverse execution is idempotent');

	file_put_contents("$a/edited.txt", 'original');
	syncResult($app, '-x', 'a', 'b');
	rename("$a/edited.txt", "$a/music/different.txt");
	file_put_contents("$b/edited.txt", 'destination edit');
	$edited = syncResult($app, '-x', 'a', 'b');
	check($edited['counts']['warning'] === 2 && !is_file("$b/music/different.txt") && is_file("$b/edited.txt"),
		'baseline identifies an independently edited file despite change of folder and name');
	copy("$a/music/different.txt", "$a/music/another.txt");
	$ambiguous = syncResult($app, '-fx', 'a', 'b');
	check($ambiguous['counts']['warning'] === 3 && !$ambiguous['applied'] && is_file("$b/edited.txt"),
		'duplicate matches against the last shared hash cannot force removal of an edited file');
	unlink("$a/music/another.txt");
	$forced = syncResult($app, '-f', 'a', 'b');
	check($forced['paths']['edited.txt']['afterCopy'] === 'music/different.txt' && $forced['counts']['copy'] === 1
		&& $forced['counts']['delete'] === 1, 'forced preview links deletion to a successful copy');
	$mtime = filemtime("$a/music/different.txt");
	file_put_contents("$a/music/different.txt", 'tampered');
	touch("$a/music/different.txt", $mtime);
	[$code, $out] = cli($app, 'sync', '-fx', '--json', 'a', 'b');
	$failed = array_column(json_decode($out, true, 512, JSON_THROW_ON_ERROR)['actions'], null, 'path');
	check($code === 1 && $failed['edited.txt']['result'] === 'skipped' && file_get_contents("$b/edited.txt") === 'destination edit',
		'keep edited destination when moved source fails verification');
	file_put_contents("$a/music/different.txt", 'original');
	$resolved = syncResult($app, '-fx', 'a', 'b');
	check(file_get_contents("$b/music/different.txt") === 'original' && !is_file("$b/edited.txt")
		&& file_get_contents($resolved['paths']['edited.txt']['backup']) === 'destination edit',
		'force publishes the moved source and backs up the independent destination edit');

	file_put_contents("$a/duplicate1", 'dup');
	file_put_contents("$a/duplicate2", 'dup');
	file_put_contents("$a/Case.txt", 'case');
	file_put_contents("$a/move.txt", 'move');
	file_put_contents("$a/song.txt", 'song');
	file_put_contents("$a/title.txt", 'title');
	file_put_contents("$a/other-a.txt", 'other-a');
	file_put_contents("$a/other-b.txt", 'other-b');
	syncResult($app, '-x', 'a', 'b');
	rename("$a/duplicate1", "$a/music/duplicate3");
	rename("$a/Case.txt", "$a/case.txt");
	rename("$a/move.txt", "$a/music/move.txt");
	rename("$a/song.txt", "$a/song-edited.txt");
	file_put_contents("$a/song-edited.txt", 'edited song content');
	unlink("$a/title.txt");
	file_put_contents("$a/title-a.txt", 'new title a');
	file_put_contents("$a/title-b.txt", 'new title b');
	unlink("$a/other-a.txt");
	unlink("$a/other-b.txt");
	file_put_contents("$a/other.txt", 'new other');
	$ordinary = syncResult($app, '-x', 'a', 'b');
	check($ordinary['paths']['song.txt']['action'] === 'warning' && $ordinary['paths']['song-edited.txt']['action'] === 'warning'
		&& is_file("$b/song.txt") && !is_file("$b/song-edited.txt"), 'ordinary sync leaves edited rename untouched');
	check($ordinary['applied'] === 1 && $ordinary['paths']['music/move.txt']['from'] === 'move.txt'
		&& !is_file("$b/move.txt") && is_file("$b/music/move.txt"), 'ordinary sync still applies unambiguous move');
	$preview = syncResult($app, '-f', 'a', 'b');
	check($preview['paths']['song.txt']['afterCopy'] === 'song-edited.txt' && $preview['counts']['delete'] === 1
		&& $preview['counts']['copy'] === 1 && is_file("$b/song.txt") && !is_file("$b/song-edited.txt"),
		'one-to-one edited rename preview pairs copy with deletion and leaves files alone');
	$manual = syncResult($app, '-fx', 'a', 'b');
	foreach (['duplicate1','Case.txt','title.txt','other-a.txt','other-b.txt'] as $name) {
		check($manual['paths'][$name]['action'] === 'warning' && is_file("$b/$name"), "protect ambiguous rename $name");
	}
	foreach (['title-a.txt','title-b.txt','other.txt'] as $name) {
		check($manual['paths'][$name]['action'] === 'warning' && !is_file("$b/$name"), "protect ambiguous target $name");
	}
	check($manual['paths']['music/duplicate3']['action'] === 'warning' && !is_file("$b/music/duplicate3"),
		'forced execution skips both sides of ambiguous cross-folder move');
	check($manual['applied'] === 2 && !is_file("$b/song.txt") && file_get_contents("$b/song-edited.txt") === 'edited song content'
		&& file_get_contents($manual['paths']['song.txt']['backup']) === 'song', 'force copies edited rename and backs up old contents');
	check(!isset(indexRows($ha)['song.txt']) && isset(indexRows($ha)['song-edited.txt'])
		&& syncResult($app, '-fx', 'a', 'b')['applied'] === 0, 'edited rename updates history and is idempotent');
	mkdir("$a/collision");
	file_put_contents("$a/collision/inside.txt", 'inside');
	file_put_contents("$b/collision", 'existing');
	$types = syncResult($app, '-fx', 'a', 'b');
	check($types['paths']['collision/inside.txt']['action'] === 'warning' && is_file("$b/collision"), 'file-directory collisions protect children');

	$large = str_repeat('abcdef', 400000);
	file_put_contents("$a/large.bin", $large);
	$entry = ['path' => 'large.bin', 'size' => strlen($large), 'mtime' => filemtime("$a/large.bin"), 'sha256' => hash('sha256', $large)];
	$transfer = new ResumableTransfer($b);
	try {
		$transfer->stage("$a/large.bin", $entry, static function (): void {
			throw new LogicException('Simulated process interruption');
		});
	} catch (LogicException) {
		// Interrupt after the first chunk, leaving the persisted partial for the next CLI process.
	}
	$parts = glob("$b/.pdfmgr/transfers/*.part");
	check(count($parts) === 1 && filesize($parts[0]) === 1048576 && !file_exists("$b/large.bin"), 'interruption keeps only a resumable partial');
	$resume = syncResult($app, 'a', 'b', '-x');
	check($resume['resumed'] === 1048576 && $resume['bytes'] === strlen($large) - 1048576 && hash_file('sha256', "$b/large.bin") === $entry['sha256'], 'new process verifies prefix and resumes to correct SHA-256');
	$entry['path'] = 'retry.bin';
	$attempts = 0;
	$retry = $transfer->stage("$a/large.bin", $entry, static function () use (&$attempts): void {
		if (++$attempts <= 3) {
			throw new RuntimeException('Transient error');
		}
	});
	check($retry['attempts'] === 4 && hash_file('sha256', $retry['stage']) === $entry['sha256'], 'retry three times after transient failures');
	file_put_contents($retry['stage'], 'wrong partial contents');
	$restart = $transfer->stage("$a/large.bin", $entry);
	check(!$restart['resumed'] && hash_file('sha256', $restart['stage']) === $entry['sha256'], 'restart if partial prefix is invalid');

	$lock = fopen("$b/.pdfmgr/index.lock", 'c+b');
	flock($lock, LOCK_EX);
	file_put_contents("$a/after-lock", 'safe');
	[$code] = cli($app, 'sync', '-fx', 'a', 'b');
	fclose($lock);
	check($code === 1 && !is_file("$b/after-lock"), 'both locks required before executing');
	file_put_contents("$a/same", 'newer source version');
	rename("$b/.pdfmgr/backup", "$b/.pdfmgr/saved");
	file_put_contents("$b/.pdfmgr/backup", 'blocked');
	[$code, $out, $err] = cli($app, 'sync', '-x', '--json', 'a', 'b');
	$failed = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
	check($code === 1 && !$err && $failed['failed'] === 1 && file_get_contents("$b/same") === 'source changed', 'backup failure prevents overwrite and reports failure');
	check(is_file("$b/after-lock") && indexRows($ha)['same'] === hash('sha256', 'source changed') && isset(indexRows($ha)['after-lock']), 'individual failure preserves prior history and allows other files');
	unlink("$b/.pdfmgr/backup");
	rename("$b/.pdfmgr/saved", "$b/.pdfmgr/backup");
	syncResult($app, '-x', 'a', 'b');
	check(file_get_contents("$b/same") === 'newer source version', 'retry publication after backup issue is fixed');
	mkdir("$b/orphan");
	file_put_contents("$b/orphan/excluded.tmp", 'ignored');
	file_put_contents("$b/orphan/remove", 'will be removed');
	$clean = syncResult($app, '-fx', 'a', 'b');
	check(is_file("$b/orphan/excluded.tmp") && !file_exists("$b/orphan/remove")
		&& $clean['paths']['orphan']['result'] === 'skipped', 'never recursively remove a directory with excluded content');

	file_put_contents("$b/stale", 'version1');
	syncResult($app, 'a', 'b');
	$mtime = filemtime("$b/stale");
	file_put_contents("$b/stale", 'version2');
	touch("$b/stale", $mtime);
	[$code, $out] = cli($app, 'sync', '--json', '-fx', 'a', 'b');
	check($code === 1 && json_decode($out, true)['failed'] === 1 && file_get_contents("$b/stale") === 'version2',
		'refuse forced deletion when destination content changed without a metadata change');
	[$code] = cli($app, 'update', '--full', 'b');
	check(!$code && syncResult($app, '-fx', 'a', 'b')['paths']['stale']['result'] === 'applied', 'full refresh clears stale-content failure');

	file_put_contents("$b/guard", 'keep');
	file_put_contents($ha, 'conflicting history');
	[$code, , $err] = cli($app, 'sync', '-fx', 'a', 'b');
	check($code === 1 && str_contains($err, 'histories disagree') && is_file("$b/guard"), 'conflicting history copies stop forced sync before writes');
	copy($hb, $ha);
	file_put_contents("$a/.pdfmgr/index.sqlite", 'invalid index');
	[$code, , $err] = cli($app, 'sync', '-fx', 'a', 'b');
	check($code === 1 && is_file("$b/guard") && str_contains($err, 'Unreadable index'), 'invalid source index cannot drive deletions');
	foreach (['../escape', 'nested/.pdfmgr/backup', '/absolute', 'C:/drive', 'a\\b'] as $path) {
		try {
			SyncPath::validate($path);
			throw new LogicException("Unexpectedly accepted $path");
		} catch (RuntimeException) {
			check(true, "reject unsafe path $path");
		}
	}
} finally {
	removeFixture($app);
}
