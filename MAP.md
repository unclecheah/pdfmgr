# pdfmgr

This is the living map of the PHP CLI. It records agreed behavior, where the code lives and which decisions remain open. Update it as components and commands change.

## Current project

| Path | Role | Status |
| --- | --- | --- |
| `AGENTS.md` | Project brief and development conventions | Present |
| [help.txt](help.txt) | General and command-specific help with examples | Active |
| `fpdf/fpdf.php` | FPDF 1.86 for PDF output | Present |
| `fpdi/src/` | FPDI 2.6.3 for PDF import | Present |
| [pdfmgr.php](pdfmgr.php) | CLI entry point and class loader | Active |
| [src/Application.php](src/Application.php) | Command dispatch, help, console and JSON output | Active |
| [src/Arguments.php](src/Arguments.php) | Command syntax, flags and stage availability | Active |
| [src/Config.php](src/Config.php) | Version 1 configuration loader and validation | Active |
| [src/NodeResolver.php](src/NodeResolver.php) | Local, network or remote path selection and display fields | Active |
| [src/Status.php](src/Status.php) | PHP extensions, bundled libraries and converter discovery | Active |
| [src/Logger.php](src/Logger.php) | Daily logs and retention | Active |
| [src/IndexCommand.php](src/IndexCommand.php) | Local, SMB and remote index commands, progress and summaries | Active |
| [src/PathFilter.php](src/PathFilter.php) | Global and node-specific path rules | Active |
| [src/CollectionScanner.php](src/CollectionScanner.php) | Directory traversal, link handling and relative paths | Active |
| [src/IndexBuilder.php](src/IndexBuilder.php) | Streaming SHA-256, reuse decisions and file changes | Active |
| [src/IndexDatabase.php](src/IndexDatabase.php) | SQLite schema, snapshot reads and writes | Active |
| [src/IndexStore.php](src/IndexStore.php) | Index locking, staging, verification and cache publication | Active |
| [src/FpdiProbe.php](src/FpdiProbe.php) | Import every page, check for lost content and reopen the generated test PDF | Active |
| [src/PdfTools.php](src/PdfTools.php) | Inspect PDF objects with qpdf and run converters in a temporary directory | Active |
| [src/PdfInspection.php](src/PdfInspection.php) | Classify qpdf diagnostics, detect protected files and count form and annotation markers | Active |
| [src/PdfTarget.php](src/PdfTarget.php) | Resolve nodes and direct paths, apply filters and choose the backup root | Active |
| [src/PdfCommand.php](src/PdfCommand.php) | Batch progress, per-file results and summary | Active |
| [src/PdfProcessor.php](src/PdfProcessor.php) | Classify sources, verify conversions and publish eligible replacements | Active |
| [src/BackupStore.php](src/BackupStore.php) | Timestamped verified backups and same-directory replacement | Active |
| [src/SyncNode.php](src/SyncNode.php) | Resolve endpoints and acquire live or cached snapshots | Active |
| [src/PairHistory.php](src/PairHistory.php) | Shared per-path baseline on each node and in the offline cache | Active |
| [src/SyncPlanner.php](src/SyncPlanner.php) | Compare both snapshots against the baseline | Active |
| [src/RenameDetector.php](src/RenameDetector.php) | Match file moves and renames by SHA-256 and check for ambiguity or independent edits | Active |
| [src/SyncCommand.php](src/SyncCommand.php) | Coordinate locking, planning, execution and history updates | Active |
| [src/SyncPath.php](src/SyncPath.php) | Validate paths and check live filesystem preconditions | Active |
| [src/SyncExecutor.php](src/SyncExecutor.php) | Apply planned actions with destination backups | Active |
| [src/ResumableTransfer.php](src/ResumableTransfer.php) | Verify partial data, retry interrupted writes and verify SHA-256 | Active |
| [src/SyncReport.php](src/SyncReport.php) | Transfer progress, action summaries and JSON output | Active |
| [src/HelperPackage.php](src/HelperPackage.php) | Generate one PHP helper bound to a node and its filters | Active |
| [src/HelperClient.php](src/HelperClient.php) | Authenticated HTTPS requests and helper version checks | Active |
| [src/FtpClient.php](src/FtpClient.php) | Binary FTP/explicit FTPS transfers and FTPS-only helper deployment | Active |
| [src/HelperService.php](src/HelperService.php) | Server-side node lease, indexing, history and guarded file operations | Active |
| [src/RemoteCollection.php](src/RemoteCollection.php) | Remote ownership checks, changed-root archive and rollback | Active |
| [src/ScanCheckpoint.php](src/ScanCheckpoint.php) | Resume hashing across HTTPS requests without publishing an incomplete index | Active |
| [src/LocalFiles.php](src/LocalFiles.php) | Shared file checks, replacement, rename, backup and deletion on either host | Active |
| [src/RemoteNode.php](src/RemoteNode.php) | Remote sessions, server-side index refresh and validated local cache | Active |
| [src/RemoteTransfer.php](src/RemoteTransfer.php) | Upload, download, prefix verification and retry support | Active |
| [REMOTE.md](REMOTE.md) | cPanel layout, authentication, deployment, recovery and integration tests | Active |
| [config.example.json](config.example.json) | Example nodes with placeholder shares and remote settings | Active |
| `config.json` | Private settings beside the script, excluded by [.gitignore](.gitignore) | User supplied |
| [tests/stage1.php](tests/stage1.php) | CLI and resolver regression tests in a temporary installation | Passing |
| [tests/stage2.php](tests/stage2.php) | Indexing, filters, cache and failure recovery in a temporary collection | Passing |
| [tests/stage3.php](tests/stage3.php) and [tests/PdfFixtures.php](tests/PdfFixtures.php) | PDF import, both conversion paths, protected files and backup failures | Passing |
| [tests/stage4.php](tests/stage4.php) | Live and offline sync, conflict resolution, recovery and deletion safeguards | Passing |
| [tests/stage5.py](tests/stage5.py) | Disposable HTTPS, FTP and explicit FTPS servers for remote integration tests | Passing |
| [tests/support.php](tests/support.php) | Common CLI test runner, disposable installation and configuration helpers | Active |

## Getting started

Use PHP 8.1 or later. The CLI runs without Composer. These commands work from the project folder without a private configuration.

```powershell
php pdfmgr.php help
php pdfmgr.php nodes -v --config config.example.json
php pdfmgr.php status --json --config config.example.json
php tests/stage1.php
php tests/stage2.php
php tests/stage3.php
php tests/stage4.php
```

For normal use, copy the example to `config.json` beside `pdfmgr.php` and replace sample share names and remote settings. An explicit `--config` path is relative to the working directory unless absolute. The example uses blank passwords. No remote credentials are needed for local indexing.

`nodes` displays resolved paths without testing connectivity. `status` reports local prerequisites, settings and cached counts with UTC scan times. Neither reads the collection. Successful commands other than help write one JSON record per line to `logs/pdfmgr-YYYY-MM-DD.log` with UTC time, command and node count. Set `logging.enabled` to false to disable logging or change `logging.retentionDays` to a positive integer. Help needs no configuration and writes no log.

The exit codes are `0` for success, `1` for runtime errors and `2` for invalid usage, configuration errors or unavailable commands. Plain-text errors go to stderr. With `--json`, results and errors go to stdout. Quiet mode suppresses normal text output.

## Operating environment

- Run the CLI from any participating computer. Support Windows first and keep the design portable to other operating systems. Copying the project folder should be enough to deploy the PHP code without Composer. PDF conversion also needs qpdf and Ghostscript.
- `shock` and `surface9` can reach each other through Windows networking. Both use the same local root path on their respective machines. The usual intermediary is `router`, an SMB share. Each sync resolves to one source and one destination.
- Support every pairing of local, SMB and FTP/FTPS storage in both directions, including transfers between two remote sites. The example includes `web` for production and `testFile` and `testWeb` for testing.
- The shared cPanel host supports PHP scripts, SSH and HTTPS access to the music folder. Automatically deploy and update a PHP helper via FTPS. Invoke it on demand over authenticated HTTPS to hash files on the server without downloading the collection. No cron jobs are required.
- Expect roughly 5,000 files totaling 2.5 GB, infrequent changes and individual files estimated under 10 MB. These estimates are not limits. Preserve Unicode paths, including Chinese filenames.

## Command map

Run commands with `php pdfmgr.php`. Index and sync commands support local, mounted SMB, FTP and explicit FTPS nodes. See [REMOTE.md](REMOTE.md) before the first live remote command.

| Command | Behavior |
| --- | --- |
| `help`, `nodes`, `status` | Show usage, configured nodes or current status |
| `helper <node>` | Build a standalone PHP helper for a remote node locally, without connecting |
| `init <node>` | Build a full file index with SHA-256 hashes |
| `update <node>` | Refresh the index for additions, changes and removals |
| `update --full <node>` | Recalculate every included file's hash |
| `sync <source> <destination>` | Refresh both indexes and preview differences and proposed actions |
| `sync --cached <source> <destination>` | Preview saved indexes without refreshing. Warn about stale data and reject any combination with `-x` |
| `sync -x <source> <destination>` | Apply ordinary changes, preserving destination-only files and skipping conflicts |
| `sync -f <source> <destination>` | Preview source-wins replacements and destination-only deletions |
| `sync -fx <source> <destination>` | Apply the forced plan, including backed-up overwrites and deletions |
| `fpdi <target>` | Test a local or SMB node, directory or PDF. List failed imports and processing errors. Use `-v` for compatible files |
| `fpdi -x <target>` | Attempt conversion of incompatible PDFs and replace only verified results after backup |

Common options include `-v` for verbose output, `-q` for quiet output, `--json` for machine-readable output, `--config <path>` for alternate settings and `--help` for command help. Live previews may deploy or update a helper, refresh indexes and write logs. They leave collection files unchanged.

### Node selection

Use the same `config.json` on every machine. Node names are identifiers. Supply nodes on the command line, with no configured current node or default peer. Hostname matching is best effort and advisory. It must never silently select an endpoint or change transfer direction.

The computer launching a command need not be either endpoint. From `shock`, use `sync shock router` to preview one direction and `sync router shock` for the reverse. For `sync router surface9` from `shock`, use the reachable network path for `surface9`. Never substitute the launching computer's local folder for another computer's identical drive path.

Keep `rootDir` and optional `networkDir` together. For a computer with both paths, use `rootDir` on a matching host and `networkDir` otherwise. The optional `hostname` identifies the computer that owns the local path. When omitted, use the server name in a UNC network path as the hint. With no match, prefer the network path even when hostname lookup fails. Do not fall back to a different computer's local drive if the share is offline. A mapped share such as `router` can have just a `rootDir`.

### Storage layout

For local and SMB nodes, `<root>` is the collection. For remote nodes, `<root>` in this table means the dedicated `helper.privateDir` outside the document root and collection. The remote collection itself stays at `rootDir`.

| Location | Purpose |
| --- | --- |
| `<root>/.pdfmgr/index.sqlite` | Node's file index |
| `<root>/.pdfmgr/history/<peer>.sqlite` | Last synchronized state with that peer, kept on both nodes |
| `<root>/.pdfmgr/transfers/<key>.part` | Partial file on a local or SMB destination |
| `<root>/incoming/<key>.part` | Partial upload on a remote destination |
| `<root>/.pdfmgr/backup/<timestamp>/` | Preserved originals, using relative paths |
| `<app>/cache/<node>.sqlite` | Local copy of a node's index |
| `<app>/cache/history/<key>.sqlite` | Offline copy of pair history keyed by sorted node names and any root changes |
| `<app>/cache/helpers/<node>/` | Optional local helper build for manual installation |
| `<app>/cache/relay-<key>/` | Temporary files for transfers between remote nodes |
| `<app>/logs/` | Persistent logs, enabled by default with configurable 30-day retention |

Exclude the entire `.pdfmgr/` tree from collection scans and sync, including forced deletions. Prevent public HTTP access to remote indexes, history and backups. Keep helper code outside the synchronized collection.

## File indexing and selection

After configuring the paths, check them with `nodes -v` and initialize each local or mounted SMB node. Indexing needs PDO SQLite and write access to the metadata and cache directories. The first command below replaces any previous index at the selected root.

```powershell
php pdfmgr.php init shock
php pdfmgr.php update shock -v
php pdfmgr.php update --full shock
php pdfmgr.php status
```

- `init` builds from scratch. Its summary counts all files as added. `update` requires an existing index belonging to the named node. It always reads the node's copy, so losing a local cache does not require rebuilding the node.
- The summary reports file and directory counts, bytes, hashes calculated or reused, files added, changed or removed, and skipped links. A timestamp-only change triggers hashing but only different content counts as changed. Use `-v` for the affected file paths and `--json` for structured output. No indexing command deletes collection files.
- Store the SHA-256 index in SQLite on each node and keep a local cached copy for offline comparisons. The normal update reuses hashes when file size and modification time are unchanged. Use `--full` to catch changes that preserve both.
- Include all selected file types in sync. Restrict FPDI checks to PDFs.
- Apply filters in descending priority. Always exclude `.pdfmgr/`, then honor explicit includes, node-specific ignores and finally global ignores. Match case-insensitively by default, configurable in `config.json`. A directory rule such as `archive/` matches at any depth. Support wildcards such as `*.tmp` and `~$*`.
- Record directories even when empty. Skip symbolic links and Windows junctions by default. With `followLinks` enabled, only traverse in-root targets. Skip cycles, unresolved targets and links to internal metadata.

Patterns without an internal slash match a name at any depth. A trailing slash selects directories. A leading slash or an internal slash anchors the pattern to the root. Use `?` for one character, `*` for characters within a single name and `**/` for zero or more directories. For example, an include of `archive/**/keep.pdf` can recover a specific file inside an ignored `archive/` tree. Includes override ignores without turning the selection into an allowlist.

### How an index is published

1. Hold an exclusive lock on `.pdfmgr/index.lock` for the scan. For updates, copy the previous index to local scratch space and verify its SHA-256 before opening it.
2. Enumerate the tree and stream file contents as needed. Build the replacement SQLite database locally in a transaction. SQLite schema version 1 has a `metadata` row with the node, UTC time, totals and optional `generation` and `remote_root` fields, plus `entries(path, type, size, mtime, sha256)`. Earlier snapshots without those optional fields remain readable. Paths are relative with forward slashes. Directory hashes are null.
3. Copy the closed database to a temporary file beside the node index. Verify the copy and rename it into place, then rename the local snapshot into the cache. Scan failures leave the last published index in place. If the final cache rename fails after publishing the node, rerun `update` to refresh the cache.

### Verification

The Stage 2 suite uses temporary collections, including a local directory selected through `networkDir`. It covers Chinese paths, full and incremental scans, filter precedence, lock contention, missing files during a scan, corrupt indexes and offline cache access. Separate Windows checks exercised junction traversal and a 5,000-file collection in 50 directories. Initialization hashed all 5,000 files and the following update reused every hash.

## One-way sync

Start with a preview. The first argument is always the source. Each execution builds a fresh plan using the current indexes.

```powershell
php pdfmgr.php sync shock router
php pdfmgr.php sync -x shock router
php pdfmgr.php sync --cached router shock
php pdfmgr.php sync -f router surface9
php pdfmgr.php sync -fx router surface9
```

Live sync locks both node indexes, initializes missing indexes and refreshes existing ones. Both roots must exist and be distinct and non-overlapping. The plan covers paths selected by both nodes. A failed scan stops the run before collection changes. The same incremental hashing rules apply as for `update`. If edits may preserve both size and timestamp, run `update --full` on the affected node before syncing.

Each path is compared against its last successfully synchronized version. Both directions use the same history. Refreshes and previews preserve that baseline. Executions record identical files and successful actions while retaining the prior state for unresolved paths. The destination index and cache are refreshed after changes. The two history files are staged and verified separately. If only one is present, it supplies the baseline. If they disagree, live sync stops for manual review.

`--cached` reads the local copies of both indexes and any cached pair history without connecting to either node. It requires both cached indexes, warns about stale data and rejects execution. A missing history entry uses the first-sync rules.

File moves and renames are resolved before additions and deletions. A source-only file and a destination-only file can match across folders, even on first sync or when the name also changed. The SHA-256 must be unique on each side. The preview reports `rename  old -> new`. Execution verifies both hashes and both missing paths before moving the destination file in place. Directory creation precedes the move. Only forced sync removes obsolete empty directories.

Duplicate matches, case-only names and file/directory collisions require manual review even with `-fx`. If history links a moved source to an independently edited destination, ordinary sync skips both paths. Forced sync copies the source to the new path before backing up and deleting the edited file.

For possible renames with edits, look for a previously synchronized file missing from the source and a new source file in the same directory. With different hashes, one filename stem must be a prefix of the other. Both paths must have exactly one candidate. Ordinary sync warns and skips the pair. Forced sync shows a copy and a dependent deletion (`afterCopy` in JSON). Only a successful verified copy permits backup and removal of the old file. Multiple candidates in either direction remain warnings even with force. A completely different name and contents can appear as an independent addition and deletion. Review the forced preview carefully.

Use one force flag, `-f`. It overrides a hostname warning, favors the source in conflicts and includes destination-only deletions. Only `-x` applies the plan. For example, `sync -f router surface9` previews every forced action, including deletions, while `sync -fx router surface9` executes them. Force never bypasses backups or treats an incomplete source scan as evidence of deletion.

| Condition | Ordinary execution (`-x`) | Forced execution (`-fx`) |
| --- | --- | --- |
| Same path and hash | Skip regardless of timestamps | Skip |
| Unique move or rename by source | Move in place | Move in place |
| Unique move or rename by destination | Warn and skip | Restore the source path |
| Source moved, destination independently edited | Warn and skip | Copy first, then back up and delete old file |
| One-to-one possible rename with edits | Warn and skip | Copy first, then back up and delete old file |
| New source file | Copy to destination | Copy to destination |
| Only source content changed | Back up and replace destination | Back up and replace destination |
| Only destination content changed | Report and keep destination | Back up and replace destination |
| Both changed to different contents | Report conflict and skip | Back up and replace destination |
| Source deleted, destination changed | Report conflict and skip | Back up and delete destination |
| Previously synchronized file deleted at destination | Report conflict and skip | Restore from source |
| Destination only, no conflict or rename | Keep | Back up and delete |
| Ambiguous rename | Warn and skip | Warn and skip |

On first sync without shared history, compare timestamps for differing content. In ordinary mode replace an older destination after backup, report a newer destination as a conflict, and warn and skip if timestamps match. Forced sync favors the source.

### Transfer and recovery

- Rerun the same command after an interruption. Use the partial files in the storage layout above. Verify the saved prefix against the source before resuming, or restart if the bytes differ. A new source hash selects a different partial file.
- Retry a failed transfer up to three times after the first attempt. Verify the complete SHA-256 and preserve the source modification time before publishing. The terminal shows file count, percentage and transferred bytes.
- Overwrites and deletions require a verified backup. The executor checks the existing destination digest, rechecks source absence before deleting and removes only empty directories. No writes through symbolic links or junctions are allowed. With `followLinks`, the source may be read through a link within the collection.
- Individual failures return exit code 1 and leave other eligible paths free to sync. Conflicts and manual warnings are reported as skipped findings. Use `-v` for unchanged paths and backup locations. JSON includes planned action counts, individual results, bytes transferred and bytes resumed. The optional log records the node pair, flags and totals without filenames or credentials.

### Sync verification

The Stage 4 suite interrupts a transfer after 1 MiB and resumes it in another CLI process. It also covers bad partial data, retry exhaustion boundaries, reverse direction, offline comparison, blocked backups, stale destination hashes, corrupt source indexes and divergent histories.

All 284 regression checks passed after the move changes (41, 39, 65, 70 and 69 by stage). Temporary local and loopback remote tests covered moves with new names and folders, duplicate matches, reverse sync, independent edits, verified backups and keeping the edited destination when the new copy fails verification.

The live `sync shock router` preview replaced eight previous move warnings with four planned renames on `router`. It reported 3,508 unchanged entries, zero copies, replacements, deletions, directory changes, warnings or conflicts. The preview refreshed both indexes and applied no actions.

| File | Current folder on router | Planned folder on router |
| --- | --- | --- |
| `Mary's Boy Child --.pdf` | `music/archive/` | `music/scores/Hymns/` |
| `Mary's Boy Child.pdf` | `music/archive/` | `music/scores/Hymns/` |
| `Mary's Boy Child [J14].pdf` | `music/scores/Hymns/` | `music/archive/` |
| `Silent Night Holy Night [J21].pdf` | `music/scores/Hymns/` | `music/archive/` |

A separate Windows run copied 5,000 small files across 50 directories on local disk. Both the reverse execution and a cached comparison matched all 5,050 entries with no further file transfers. Windows junction checks covered in-root, outside-root, metadata and cyclic links.

## Shared backups

Before replacing, converting in place or explicitly deleting a file, save the original on the affected node under `.pdfmgr/backup/<timestamp>/<relative-path>`. If backup fails, leave the original untouched. Keep backups indefinitely for manual cleanup. For example, the backup of `Christmas/Silent Night.pdf` could be `.pdfmgr/backup/20261223-143000/Christmas/Silent Night.pdf`.

For a standalone directory outside configured roots, use that directory as the backup root. For an individual PDF outside configured roots, use its parent directory.

The backup store creates a batch only when the first file needs replacement. Batches created in the same second receive distinct suffixes. The replacement is staged beside the original and verified with SHA-256. The backup is written exclusively, verified against the original digest and retained indefinitely. The store rechecks the original immediately before renaming the staged file into place. If the source changed, backup failed or the replacement cannot be verified, the operation stops for that file.

## FPDI compatibility

Check and convert PDFs locally, then sync the results in a separate step. Accept a node, directory or individual PDF on local or SMB storage. Reject FTP/FTPS targets for both checks and conversion.

```powershell
php pdfmgr.php fpdi shock
php pdfmgr.php fpdi -v "C:\Music\Choir"
php pdfmgr.php fpdi "C:\Music\Choir\Example.pdf" --json
php pdfmgr.php fpdi -x shock
```

Direct paths work without `config.json`. An explicitly supplied `--config` must exist. Node and directory scans honor filters, including patterns relative to the containing configured node. An individual file is an explicit selection. The `.pdfmgr/` tree is excluded in every mode. The command does not require an index or update it automatically.

1. Import each page into a matching FPDF page, serialize the test document and reopen it with FPDI. If FPDI substitutes an empty stream, check whether the original page content failed to decode. The generated test PDF is discarded.
2. Count every passing file as compatible, including files with forms, signatures and annotations. These features may be absent from the combined PDF. A preview uses FPDI alone. FPDI's `COMPRESSED_XREF` error is displayed as `Unsupported PDF compression` in the console and JSON. Other failures keep their own reason.
3. With `-x`, inspect incompatible originals using qpdf JSON v2 and `--check` on a temporary copy. Skip detected encryption, digital signatures, signature fields or permissions, inconsistent page counts, unrecognized warnings and structural errors. Conversion requires qpdf and PHP `proc_open`.
4. Try qpdf with `--object-streams=disable --stream-data=preserve`. For compressed cross-references only, allow unsigned forms, annotations and recognized warnings about a missing cross-reference self-entry or linearization hints. Every warning must be recognized. Those inputs can only use qpdf. Ghostscript's PDF 1.4 writer remains a fallback for clean noninteractive sources. Each external process has a 120-second timeout.
5. Require clean qpdf output inspection and structural validation, matching page counts and matching counts of form, field, widget, XFA and annotation markers. Repeat the complete FPDI test on the candidate. The shared backup store verifies the original before replacing it. If verification fails, leave the original untouched.

Use `-v` to list compatible files too. JSON includes per-file paths, statuses, reasons where relevant, page counts when known and the converter and backup location for each replacement. Incompatibilities and skips are findings. Individual runtime failures set exit code 1 after processing the other files. Review skips and failures before using the collection.

### PDF verification

The Stage 3 suite needs qpdf and Ghostscript on PATH. All 65 Stage 3 checks passed. Fixtures exercise portrait and landscape pages, compressed objects, missing cross-reference entries, mixed warnings, unsupported second-page content, Unicode names, signature fields, forms, annotations, encryption, damaged input, changed originals and backup failures. Each dynamic feature is tested on both importable and incompatible files.

A read-only `fpdi shock` check found 2,897 compatible PDFs out of 2,950. This includes 27 files previously flagged for forms or signatures and 16 with annotations. All 53 failed imports reported unsupported compression, with 52 under `music/archive/` and one under `music/scores/`. The local report is `cache/fpdi-shock-findings.txt`.

On temporary copies, `fpdi -x` converted all 53 with qpdf, including 14 previously skipped for form markers and five for structural warnings. All 53 backups matched the original SHA-256 hashes. A second run found 53 compatible files and made no changes. FPDI combined all 141 pages into one document and reopened it with the same page count. Poppler rendered each page identically at 72 dpi before and after conversion. The live originals retained their original hashes. No sync was run.

Separate Poppler render checks at 72 dpi matched the reference pixels exactly for qpdf. Ghostscript preserved the test shapes and dimensions with a maximum RGB channel difference of 1 out of 255. The CLI checks structure and importability. Review Ghostscript results visually before distribution.

## Remote storage

Configure each remote node as described in [REMOTE.md](REMOTE.md). The client requires PHP cURL with HTTPS and FTP support. The hosting account needs PHP 8.1 or later, PDO SQLite and a writable private folder on the collection filesystem. The FTP login and PHP must see the same directory layout.

1. Live commands check the helper over verified HTTPS. With `helper.autoDeploy` enabled, a missing or outdated managed endpoint triggers deployment over verified explicit FTPS. The helper contains a token digest, node paths and filters. The FTP login and original token stay on the client. For manual deployment use `php pdfmgr.php helper testWeb`.
2. The server locks each request and keeps a renewable lease between requests. If a client disconnects, the lease expires after five minutes or three times the configured timeout, whichever is longer.
3. The server hashes files on site and checkpoints between files after about 64 MiB or eight seconds of hashing. It publishes only a completed index. The CLI receives metadata over HTTPS and rebuilds the local SQLite cache. Pair history also travels over HTTPS.
4. FTP or explicit FTPS carries selected file contents. Prefer FTPS because plain FTP exposes login details and data. Uploads are staged privately and verified before publication. The server handles backup, replacement, rename and deletion. Between remote nodes the CLI relays each selected file through its local cache and removes it after successful publication.

### Remote verification

All 67 Stage 5 checks and 175 earlier checks passed on Windows. Run `python tests/stage5.py` after installing the optional test dependencies in [REMOTE.md](REMOTE.md). The tests use disposable loopback servers and local folders for network paths. They cover automatic deployment and updates, certificate and token failures, private storage, lock contention, interrupted transfers, remote backups, offline comparisons and transfers in both directions across storage types. A 72 MiB scan used multiple HTTPS requests. An incremental update hashed 5,000 new files without downloading collection data.

## Implementation stages

| Stage | Scope and verification | State |
| --- | --- | --- |
| 1. CLI foundation | Help, configuration validation, node resolution, local status and logging. Verified on Windows with PHP 8.2.12 and isolated configurations. | Complete |
| 2. Indexing | Local and mounted SMB paths, filtering, SQLite indexes and cache. Incremental and full update tests passed on Windows. | Complete |
| 3. PDF compatibility | Shared backups, FPDI tests and verified conversion. Both converters and failure handling passed on temporary Windows fixtures. | Complete |
| 4. Synchronization | Cached and live previews, pair history, renames, conflicts, forced deletions and resumable transfers tested in both directions. | Complete |
| 5. Remote storage | Authenticated PHP helper, automatic FTPS deployment, server-side indexing and FTP/FTPS transfers verified on isolated endpoints, including remote-to-remote sync. | Complete |

## Live test through step 5

The private configuration defines six nodes. Only `testFile` and `testWeb` participated. The FTP server uses a provider certificate. The optional `tlsServerName` keeps the configured connection address while checking the provider name for FTPS. Both FTPS and HTTPS certificate checks passed.

The test helper is deployed outside the site's `data/music` collection. The initial automatic upload stopped after 16,384 bytes with cURL error 18. A separate FTPS upload matched the local build byte for byte. It was renamed into place and the verified partial upload removed. Authenticated HTTPS and server-side PDO SQLite worked. The remote index is under `pdfmgr-private/testWeb/.pdfmgr/`.

| Preview | Indexed source | Proposed changes | Destination entries retained only on that side |
| --- | --- | --- | --- |
| `testFile` to `testWeb` | 55 files, 7 directories | Copy 55 files and create one directory | 2 files |
| `testWeb` to `testFile` | 2 files, 6 directories | Copy 2 files | 55 files and one directory |

Six directories matched. Both previews reported zero conflicts, replacements, renames and deletions. No collection files changed. Local reports are in `cache/preview-testFile-testWeb.json` and `cache/preview-testWeb-testFile.json`. Testing stopped after the two previews.

## Live deployment fix and completed step 7

Reproduced the abort with a 38,559-byte random FTPS probe inside the test node's private directory. cURL counted the whole upload, but the server replied 451 and returned only 32,768 bytes. A 16 KiB upload buffer also failed, leaving 16,384 bytes. Each probe was removed after read-back. Step 7 is limited to disposable entries on `testFile` and `testWeb`.

Four private FTPS probes using verified TLS 1.2 succeeded, including a 525,077-byte transfer. Set `ftpsTlsVersion` to `"1.2"` on `testWeb` only. The default remains `"auto"`. The deployment code now verifies the staged bytes over FTPS, retries partial transfers or mismatches up to three times, then publishes once. Loopback failure injection covers FTP 451, same-size corruption, exhausted retries and restoration after a failed rename.

The live automatic update installed the 38,696-byte helper. An independent FTPS read matched the local build, authenticated HTTPS reported the expected version and no staging or rollback files remained. All 223 regression checks passed (41, 39, 37, 58 and 48 by stage). The live step 7 run uses a temporary `testFile` filter to limit both directions to one new test folder, including forced actions.

Full scans before step 7 recorded 55 local files and two remote files. The first scoped live execution created a new remote test directory and uploaded two files totaling 524,452 bytes. The remote hashes matched both originals. Renaming the Unicode file propagated on the next execution with zero file bytes transferred.

A file created on `testWeb` downloaded intact to `testFile`. Independent edits to a shared file produced one conflict. Ordinary execution skipped it and preserved both edits. The forced preview proposed one replacement, and execution preserved the prior remote bytes in a verified private backup.

Ordinary sync kept destination-only entries in both directions. After reviewing each forced preview, the test deleted one local file, two remote files and the empty remote test folder. Each deleted file's backup matched its original bytes. The disposable folder is gone on both nodes. Test backups, history and indexes remain in their configured metadata locations. Local execution reports and baseline snapshots are under `cache/pdfmgr-step7-458d2e83f8dc98/`.

Final full rehashes matched all 62 original local entries and all 8 original remote entries by path, type, size and file SHA-256. Both unrestricted previews returned the step 5 counts. Only the disposable test content was synchronized. The original collections still differ.

## Remote collection root changes

When a remote node moves, keep its name and `helper.privateDir`, change `rootDir` and run `php pdfmgr.php init web` for the node named `web`. Preview with `php pdfmgr.php sync shock web` before applying changes. Live `update` and `sync` stop on a root mismatch. Only an explicit `init` lease permits a full scan against the new root. A legacy identity stores a digest only, so the helper checks the old index's node name before accepting a changed root.

After the full scan and staging verification, the helper archives the previous identity, index, history, server cache and incoming partials under `<privateDir>/.pdfmgr/archive/<timestamp-id>/`. Backups stay in place. The new identity is published last. A reset journal supports recovery under the server lock if publication is interrupted.

Each changed root gets a fresh history identifier. The two nodes' identifiers, sorted by node name, select the same history in both directions. Once a root has changed, histories use `.pdfmgr/history/<generation-key>/<peer>.sqlite` and a separate cache key. Old peer copies remain available without affecting the new baseline. Unchanged roots retain their existing history. See [REMOTE.md](REMOTE.md) for the procedure.

Verification covered legacy identity and SQLite migration, wrong-node and busy-lease refusals, rollback after a failed archive, recovery on the next request after an interrupted publication, multi-request hashing, offline previews, local and remote peers, and moving back to an earlier root. All 240 checks passed on isolated fixtures. No production command was run during this change.

## Production web rebuild and preview

Confirmed that `shock` resolves to `C:/data/music/choir` and `web` to `choir.unclecheah.com/data`. After an earlier initialization lease expired naturally, `init web` finished at 2026-12-27 08:12:28 UTC. The server hashed all 2,464 files in the selection (2,936,593,626 bytes), counted 8 directories and reused zero hashes. It archived the previous metadata at `pdfmgr-private/web/.pdfmgr/archive/20261227-081223-498d6f3ec329a2ae` and reset history for the changed root.

The live `sync shock web` preview refreshed both indexes at 08:13 UTC. It proposed no uploads, replacements, renames, directory operations or deletions. No sync was executed. Local reports are in `cache/preview-shock-web.html` (searchable) and `cache/preview-shock-web.json`.

| Preview result | Files | Directories |
| --- | ---: | ---: |
| Matching | 2,194 | 7 |
| Keep on web only under `ppt/` | 269 | 1 |
| Conflict, newer on web | 1 | 0 |
| Excluded from the comparison by web filters | 1,306 | 4 |

The conflict is `music/scores/Hymns/Have yourself a merry little xmas.txt`. The files have different SHA-256 hashes. The copy on `shock` is 1,043 bytes (2019-12-12 UTC) and the copy on `web` is 1,006 bytes (2026-12-18 UTC). Ordinary sync would skip it. The excluded local files are under `music/archive/` (1,077) and `music/musescore/` (229).

## First sync after a remote root change

The first execution on a local peer without `.pdfmgr/history/` failed while preparing its nested history directory, before collection changes. The regression test starts with an empty local peer and a remote root that has already changed.

[PairHistory.php](src/PairHistory.php) now creates and validates the parent directory before the generation subdirectory, both during preflight and when saving. Previews leave missing peer history directories untouched. The isolated test reproduced the error before the fix and confirmed matching history files afterward. All 242 checks passed. No live sync was run for this fix.

## Edited renames and web replacement check

The failed replacement of `music/scores/Hymns/O God Beyond All Praising --.pdf` reported FTP 451 and cURL 18. The HTTPS helper confirmed the original 56,888-byte file still matched its indexed SHA-256 and reported zero staged bytes for the 60,666-byte replacement. The local replacement also matched its index.

On the same FTPS endpoint, random files in a temporary private `testWeb` folder reproduced the failure. With automatic TLS, a 1,590,760-byte upload succeeded and both 60,666-byte uploads failed, leaving 16,384 and zero bytes respectively. With TLS 1.2 all three sizes and SHA-256 hashes matched on read-back. The test folder and its contents were removed. In private `config.json`, `web` now uses `ftpsTlsVersion: "1.2"` as does `testWeb`. Certificate verification remains enabled. The actual replacement awaits execution.

Both live previews reported 3,279 unchanged entries. Ordinary `sync shock web` proposed one replacement and warned on the four paths in the two edited pairs. Forced `sync -f shock web` proposed the following actions in `music/scores/Hymns/` with zero conflicts or warnings. Neither preview executed any file changes.

| Copy or replace | Remove only after verified copy and backup |
| --- | --- |
| Copy `Mary's Boy Child.pdf` | `Mary's Boy Child [J14].pdf` |
| Copy `Once In Royal David's City.pdf` | `Once In Royal David's City [J18].pdf` |
| Replace `O God Beyond All Praising --.pdf` after backup | None |

All 296 regression checks passed (41, 39, 65, 79 and 72 by stage). Tests cover one-to-many and many-to-one matches, backup contents, repeat runs, and an isolated FTPS server rejecting all four upload attempts with 451. The old file remained intact until the retry succeeded.

## Open decisions and checks

- Verify locking, replacement and transfer recovery on a live SMB test share. Stages 2 through 5 used isolated local directories for network path selection.
- Large hosting requests remain untested on the live host.
