<?php
declare(strict_types=1);

namespace PdfMgr;

/** Interpret qpdf diagnostics and decoded objects independently of the FPDI import test. */
final class PdfInspection
{
	private const RECOVERABLE = [
		'xref entry for the xref stream itself is missing',
		'xref entry for the xref stream itself is missing - a common error handled correctly by qpdf and most other applications',
		'linearized file contains an uncompressed object after a compressed one in a cross-reference stream',
		'page # has shared identifier entries',
		'page #: shared object #: in hint table but not computed list',
		'part # is empty but nshared_total > nshared_first_page',
		'first shared object offset mismatch: hint table = #; computed = #',
	];

	/** Only accept known cross-reference and linearization warnings while reading the original. */
	public static function accepted(int $code, string $diagnostics, bool $normalize): bool
	{
		if ($code === 0) {
			return true;
		}
		if (!$normalize || $code !== 3) {
			return false;
		}
		$lines = preg_split('/\R/', trim($diagnostics));
		$summary = array_pop($lines);
		if (!$lines || !in_array($summary, [
			'qpdf: operation succeeded with warnings',
			'qpdf: operation succeeded with warnings; resulting file may have some problems',
		], true)) {
			return false;
		}
		$prefix = 'WARNING: source.pdf: ';
		foreach ($lines as $line) {
			$message = preg_replace('/\d+/', '#', substr($line, strlen($prefix)));
			if (!str_starts_with($line, $prefix) || !in_array($message, self::RECOVERABLE, true)) {
				return false;
			}
		}
		return true;
	}

	public static function analyze(array $data): array
	{
		if (!is_bool($data['encrypt']['encrypted'] ?? null) || !is_array($data['qpdf'][1] ?? null)
			|| !is_array($data['pages'] ?? null)) {
			throw new \RuntimeException('Incomplete qpdf inspection.');
		}
		$pages = count($data['pages']);
		$features = array_fill_keys(['forms', 'fields', 'widgets', 'xfa', 'annotations'], 0);
		$risk = match (true) {
			$data['encrypt']['encrypted'] => 'Encrypted PDF.',
			!$pages => 'No pages.',
			self::signed($data['qpdf'][1], $features) => 'Digital signature or signature permissions.',
			default => null,
		};
		return compact('pages', 'risk', 'features');
	}

	/** A form can contain a signature in a different object. Scan beyond the first form marker. */
	private static function signed(array $dict, array &$features): bool
	{
		if (isset($dict['/ByteRange']) || isset($dict['/DocMDP']) || isset($dict['/Perms'])
			|| in_array($dict['/Type'] ?? '', ['/Sig', '/DocTimeStamp'], true) || ($dict['/FT'] ?? '') === '/Sig') {
			return true;
		}
		$features['forms'] += (int) isset($dict['/AcroForm']);
		$features['fields'] += (int) isset($dict['/FT']);
		$features['widgets'] += (int) (($dict['/Subtype'] ?? '') === '/Widget');
		$features['xfa'] += (int) isset($dict['/XFA']);
		$features['annotations'] += (int) (($dict['/Type'] ?? '') === '/Annot');
		if (!empty($dict['/Annots'])) {
			$features['annotations'] += is_array($dict['/Annots']) ? count($dict['/Annots']) : 1;
		}
		foreach ($dict as $value) {
			if (is_array($value) && self::signed($value, $features)) {
				return true;
			}
		}
		return false;
	}
}
