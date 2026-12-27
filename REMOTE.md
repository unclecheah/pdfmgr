# Remote nodes on cPanel

Use `testWeb` and a disposable local folder first. The CLI only needs PHP, the existing project files and PHP extensions. It does not need Composer, SSH or cron. Keep the app and its private configuration on your computer.

## 1. Check the hosting layout

The helper needs PHP 8.1 or later with PDO SQLite. On the computer running pdfmgr, enable PHP cURL with FTP, TLS and HTTPS support, and PDO SQLite. Run `php pdfmgr.php status` after setting up the configuration to check local prerequisites.

Use one FTP account that can reach the web document root and a private sibling folder. The helper and data must be visible through the same directory layout to PHP and to the FTP login. These example paths start at the FTP login directory.

```text
test.example.com/                 HTTPS document root
    pdfmgr-test.php               deployed helper
    music/                        existing collection
pdfmgr-private/
    testWeb/                      outside all public websites
        .pdfmgr/
            backup/
            history/
            index.sqlite
        cache/
        incoming/
```

The document root and collection must already exist. PHP creates the private directories and needs write access there. Transfers also require the FTP account to read the collection and write to the private incoming directory. Keep the private folder on the same filesystem as the collection so verified files can be renamed into place. Never expose private storage through another website, alias or link. The helper checks the current site's document root.

## 2. Configure the node

Copy [config.example.json](config.example.json) to `config.json` if you have no private configuration. Edit the example node to match your account. Use a different helper filename, private directory and token for each node.

| Setting | Meaning |
| --- | --- |
| `type` | Prefer `ftps` for explicit TLS, normally on port 21. `ftp` sends the login and file data in cleartext. |
| `host`, `port`, `username`, `password` | FTP connection details. The certificate normally covers the FTP hostname. |
| `tlsServerName` | Optional provider hostname for FTPS when the certificate covers a different name. cURL connects to `host` and uses `tlsServerName` for TLS and certificate checks, including helper deployment. Confirm the name with your provider. HTTPS always uses the helper URL. |
| `ftpsTlsVersion` | Defaults to `"auto"`. Set `"1.2"` on an affected node if explicit FTPS uploads abort with FTP 451 and cURL 18 under TLS 1.3 and verified TLS 1.2 succeeds. This applies to FTPS data and helper deployment. HTTPS negotiates independently. |
| `rootDir` | FTP-relative collection directory, e.g. `test.example.com/music`. |
| `helper.url` | Direct HTTPS address of the PHP helper. Redirects are disabled. |
| `helper.path` | FTP-relative PHP filename, e.g. `test.example.com/pdfmgr-test.php`. Use a filename starting with `pdfmgr` and ending in `.php` that matches the URL. |
| `helper.privateDir` | Dedicated FTP-relative private folder, e.g. `pdfmgr-private/testWeb`. |
| `helper.token` | Unique random secret of at least 32 characters, shared only by trusted CLI installations. |
| `helper.autoDeploy` | Defaults to true. Initial installation and updates use verified explicit FTPS, including for FTP data nodes. |
| `timeout` | Per-request limit in seconds, default 60. |
| `caFile` | Optional absolute local path to a trusted CA bundle for both HTTPS and FTPS. |
| `verify_certificate` | Defaults to true. Applies to FTPS data operations. HTTPS and helper deployment always verify certificates. |
| `verify_remote_contents` | Defaults to true. Recheck a newly published upload on the server. Staged transfers always require SHA-256 verification. |

Use forward slashes without a leading or trailing slash for FTP-relative paths. The helper locates the FTP account root by walking up from its own file using the number of components in `helper.path`. Keep the folder hierarchy consistent with that assumption.

Generate a token locally and put it in the private configuration. Do not reuse the FTP password. Anyone with this token can request changes in that collection.

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

## 3. Validate and initialize

```powershell
php pdfmgr.php nodes -v
php pdfmgr.php helper testWeb
php pdfmgr.php init testWeb
php pdfmgr.php update testWeb
php pdfmgr.php status
```

The first two commands work offline. The optional `helper` command writes a deployable file to `cache/helpers/testWeb/`. Its contents include the filters, node paths and a digest of the token. The FTP password and original token stay on the client.

Live commands, including sync previews, check the helper over HTTPS. An HTTP 404 or a different managed version triggers FTPS deployment when enabled. The CLI refuses to overwrite an unrelated file. Authentication failure stops the command. Use a dedicated PHP URL that returns a real 404 when missing, forwards the `X-Pdfmgr-Token` header to PHP and serves PHP with HTTPS enabled. Turn off PHP error display for this endpoint. Configure the site to allow JSON requests large enough for pair history.

Automatic deployment reads back the staged PHP file over verified FTPS and checks every byte before renaming it. It retries interrupted staging and content mismatches up to three times. Publication runs once. A failed rename triggers an attempt to restore the old file and clean up the staging copy. Check the reported filenames if the server disconnects during recovery.

If automatic deployment is unavailable, set `helper.autoDeploy` to false, build the helper and upload it through the hosting file manager to the exact configured path. Rebuild and replace it after changing the helper code, token, filters or storage settings. For token rotation, replace the helper manually because the previously installed endpoint rejects the new token. A PHP opcode cache may need refreshing after replacement.

## 4. Preview and apply

```powershell
php pdfmgr.php sync testFile testWeb
php pdfmgr.php sync -x testFile testWeb
php pdfmgr.php sync testWeb testFile
php pdfmgr.php sync --cached testFile testWeb
```

Both nodes must be dedicated test collections for these examples. A live preview can initialize indexes and deploy a helper. Only `-x` applies collection changes. Review `sync -f` before using `sync -fx`, which can replace newer files and delete destination-only files. Original files are backed up in the destination's private folder. Remove old backups manually.

Remote scans hash on the server. The CLI receives metadata and builds its local SQLite cache. Server requests checkpoint hashing after about 64 MiB or eight seconds of work. Transfers use FTP or FTPS, verify prefixes before resuming and verify the whole file before publication. Between two remote nodes, only selected changes pass through the CLI machine. Allow space in the local cache for the largest changed file.

If a transfer stops, rerun the command. A lost connection can leave a lease active for up to five minutes or three times the configured timeout, whichever is longer. If the two history copies disagree, inspect them before continuing.

## Changing the collection root

For a new root on the same remote node, change `rootDir` and keep the node name and `helper.privateDir` unchanged. Confirm that the selected folder exists and has the intended layout. Use the updated CLI on each computer. With automatic deployment disabled, rebuild and install the helper first.

```powershell
php pdfmgr.php nodes -v
php pdfmgr.php init web
php pdfmgr.php sync shock web
```

Only explicit `init` can adopt a changed root. Live `update` and `sync` stop until it succeeds. The helper fully hashes the new collection, then archives the prior identity, SQLite index, server cache, history and any incoming partials under `helper.privateDir/.pdfmgr/archive/<timestamp-id>/`. The command reports the actual path. Backups remain in `.pdfmgr/backup/`. The helper leaves both collections untouched.

The next sync with each peer uses first-sync rules. Old peer histories remain on disk and are ignored. Run a live preview on other computers to refresh their offline caches. Review the proposed paths and timestamps before using `-x`. Repeating `init` on an unchanged root preserves the current sync history. Never share a private directory between node names.

## Integration tests

The optional test harness uses temporary accounts, a temporary CA, PHP's loopback server, an HTTPS proxy and an FTP server supporting explicit TLS. It never loads your configuration. Python dependencies are for these tests only.

```powershell
python -m pip install pyftpdlib pyopenssl cryptography
python tests/stage5.py
```
