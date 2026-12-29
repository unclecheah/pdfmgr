"""Loopback-only PHP, HTTPS, explicit FTPS and FTP integration test.

Test dependencies: python -m pip install pyftpdlib pyopenssl cryptography
No hosting account or private config is used.
"""
import contextlib
import datetime
import hashlib
import http.client
import http.server
import ipaddress
import json
import logging
from pathlib import Path
import secrets
import shutil
import socket
import sqlite3
import ssl
import subprocess
import tempfile
import threading
import time

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID
from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import TLS_FTPHandler
from pyftpdlib.servers import FTPServer

ROOT = Path(__file__).resolve().parent.parent
HOST = "127.0.0.1"
logging.disable(logging.INFO)
passes = 0


def check(value, label):
	global passes
	if not value:
		raise AssertionError(label)
	passes += 1
	print("PASS", label, flush=True)


def certificate(folder):
	key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
	name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, HOST)])
	now = datetime.datetime.now(datetime.timezone.utc)
	cert = (x509.CertificateBuilder().subject_name(name).issuer_name(name)
		.public_key(key.public_key()).serial_number(x509.random_serial_number())
		.not_valid_before(now - datetime.timedelta(minutes=5))
		.not_valid_after(now + datetime.timedelta(days=1))
		.add_extension(x509.SubjectAlternativeName([x509.IPAddress(ipaddress.ip_address(HOST))]), False)
		.add_extension(x509.BasicConstraints(ca=True, path_length=None), True)
		.sign(key, hashes.SHA256()))
	pem = folder / "test.pem"
	private = folder / "test.key"
	pem.write_bytes(cert.public_bytes(serialization.Encoding.PEM))
	private.write_bytes(key.private_bytes(serialization.Encoding.PEM,
		serialization.PrivateFormat.TraditionalOpenSSL, serialization.NoEncryption()))
	return pem, private


@contextlib.contextmanager
def services(folder, account, password, events):
	cert, key = certificate(folder)
	authorizer = DummyAuthorizer()
	authorizer.add_user("tester", password, str(account), perm="elradfmwMT")
	faults = []

	class Ftp(TLS_FTPHandler):
		fault = None

		def ftp_STOR(self, file, mode="w"):
			if faults and faults[0] == "reject-part" and Path(file).suffix == ".part":
				faults.pop(0)
				self.respond("451 Transfer aborted")
				return
			if faults and faults[0] != "rename" and Path(file).name.startswith("pdfmgr-web.php."):
				self.fault = faults.pop(0)
			return super().ftp_STOR(file, mode)

		def respond(self, resp, **kwargs):
			if self.fault == "abort" and resp.startswith("226"):
				resp = "451 Transfer aborted"
			return super().respond(resp, **kwargs)

		def ftp_RNTO(self, path):
			if faults == ["rename"] and Path(path).name == "pdfmgr-web.php":
				faults.pop()
				self.respond("550 Cannot publish")
				return
			return super().ftp_RNTO(path)

		def on_file_sent(self, path):
			events.append(("download", Path(path).name, self._prot))

		def on_file_received(self, path):
			if self.fault:
				file = Path(path)
				data = file.read_bytes()
				file.write_bytes(data[:16384] if self.fault == "abort" else data[:-1] + b"!")
				self.fault = None
			events.append(("upload", Path(path).name, self._prot))

	Ftp.authorizer = authorizer
	Ftp.certfile, Ftp.keyfile = str(cert), str(key)
	ftp = FTPServer((HOST, 0), Ftp)
	ftp_port = ftp.socket.getsockname()[1]
	threading.Thread(target=ftp.serve_forever, kwargs={"timeout": 0.1, "handle_exit": False}, daemon=True).start()

	with socket.socket() as port:
		port.bind((HOST, 0))
		backend = port.getsockname()[1]
	prepend = folder / "https.php"
	prepend.write_text("<?php $_SERVER['HTTPS']='on';")
	php = subprocess.Popen(["php", "-d", "display_errors=0", "-d", 'auto_prepend_file="../../https.php"', "-S", f"{HOST}:{backend}",
		"-t", str(account / "www")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

	class Proxy(http.server.BaseHTTPRequestHandler):
		def log_message(self, *args):
			pass

		def do_POST(self):
			data = self.rfile.read(int(self.headers["Content-Length"]))
			events.append(("request", json.loads(data)["action"], True))
			conn = http.client.HTTPConnection(HOST, backend, timeout=30)
			try:
				conn.request("POST", self.path, data, {"Content-Type": "application/json",
					"X-Pdfmgr-Token": self.headers.get("X-Pdfmgr-Token", "")})
				response = conn.getresponse()
				body = response.read()
				self.send_response(response.status)
				self.send_header("Content-Length", str(len(body)))
				self.end_headers()
				self.wfile.write(body)
			finally:
				conn.close()

	server = http.server.ThreadingHTTPServer((HOST, 0), Proxy)
	ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
	ctx.load_cert_chain(cert, key)
	server.socket = ctx.wrap_socket(server.socket, server_side=True)
	threading.Thread(target=server.serve_forever, daemon=True).start()
	try:
		for _ in range(100):
			try:
				socket.create_connection((HOST, backend), 0.1).close()
				break
			except OSError:
				time.sleep(0.05)
		yield ftp_port, server.server_port, str(cert), faults
	finally:
		server.shutdown()
		server.server_close()
		php.terminate()
		php.wait(timeout=5)
		ftp.close_all()


def exercise(app, folder, account, password, events, ports):
	ftp, https, ca, faults = ports
	local = folder / "local"
	local.mkdir()
	config = {"version": 1, "ignore": ["*.tmp"], "nodes": {"pc": {"type": "local", "rootDir": str(local)}}}
	nodes = config["nodes"]
	for name, protocol in [("web", "ftps"), ("other", "ftp")]:
		nodes[name] = {"type": protocol, "rootDir": f"www/{name}", "host": HOST, "port": ftp,
			"username": "tester", "password": password, "caFile": ca, "timeout": 15,
			"helper": {"url": f"https://{HOST}:{https}/pdfmgr-{name}.php", "path": f"www/pdfmgr-{name}.php",
				"privateDir": f"private/{name}", "token": secrets.token_hex(32)}}
		(account / "www" / name).mkdir()

	def run(*args, fail=False):
		(app / "config.json").write_text(json.dumps(config), encoding="utf-8")
		proc = subprocess.run(["php", str(app / "pdfmgr.php"), "--json", *args], capture_output=True,
			encoding="utf-8", timeout=90)
		if proc.stderr or bool(proc.returncode) != fail:
			raise AssertionError((args, proc.returncode, proc.stdout[:2000], proc.stderr[:500]))
		assert password not in proc.stdout and nodes["web"]["helper"]["token"] not in proc.stdout
		return json.loads(proc.stdout)

	web = account / "www/web"
	other = account / "www/other"
	private = account / "private/web"
	helper = account / "www/pdfmgr-web.php"
	track = "乐谱 #1%.bin"
	original = b"\x00\xFFabc" * 25000
	(web / track).write_bytes(original)
	(web / "skip.tmp").write_bytes(b"ignored")
	(web / "empty").mkdir()
	packaged = run("helper", "web")
	check(Path(packaged["file"]).is_file() and not events, "offline package build sends no requests")
	nodes["web"]["helper"]["autoDeploy"] = False
	check("missing or outdated" in run("init", "web", fail=True)["error"] and not helper.exists(), "manual deployment mode makes no FTP writes")
	nodes["web"]["helper"]["autoDeploy"] = True
	nodes["web"]["helper"]["url"] = f"http://{HOST}:{https}/pdfmgr-web.php"
	check("URL" in run("init", "web", fail=True)["error"], "reject insecure helper URL")
	nodes["web"]["helper"]["url"] = f"https://{HOST}:{https}/pdfmgr-web.php"
	nodes["web"]["caFile"] = str(folder / "missing.pem")
	check("HTTPS" in run("init", "web", fail=True)["error"] and not helper.exists(), "invalid TLS trust cannot trigger deployment")
	nodes["web"]["caFile"] = ca
	helper.write_text("<?php http_response_code(404);")
	check("unmanaged" in run("init", "web", fail=True)["error"] and "404" in helper.read_text(), "protect unrelated file at deployment path")
	helper.unlink()
	events.clear()
	nodes["web"]["ftpsTlsVersion"] = "1.2"
	faults.extend(["abort", "corrupt"])
	result = run("init", "web")
	check(sum(e[0] == "upload" for e in events) == 3 and helper.read_bytes() == Path(packaged["file"]).read_bytes(),
		"retry FTP 451 and same-size corruption before initial publication")
	check(result["hashed"] == 1 and result["directories"] == 1, "on-site SHA-256 and filters")
	check(helper.exists() and any(e[0] == "upload" and e[2] for e in events), "automatic explicit FTPS deployment")
	check(password not in helper.read_text() and nodes["web"]["helper"]["token"] not in helper.read_text(), "no raw credentials in deployed PHP")
	check((private / ".pdfmgr/index.sqlite").exists() and not (web / ".pdfmgr").exists(), "private SQLite index outside document root")
	check((app / "cache/web.sqlite").exists(), "cached remote snapshot")
	events.clear()
	check(run("update", "web")["reused"] == 1, "remote incremental reuse")
	check(run("update", "--full", "web")["hashed"] == 1, "full remote rehash")
	check(all(e[0] == "request" for e in events), "no file download or redeployment during indexing")
	token = nodes["web"]["helper"]["token"]
	nodes["web"]["helper"]["token"] = secrets.token_hex(32)
	check("authentication" in run("update", "web", fail=True)["error"], "incorrect token refused without overwriting helper")
	nodes["web"]["helper"]["token"] = token
	events.clear()
	config["ignore"].append("*.bak")
	before = helper.read_bytes()
	faults.extend(["abort"] * 4)
	failure = run("update", "web", fail=True)
	check("451" in failure["error"] and not faults and helper.read_bytes() == before
		and not list(helper.parent.glob("pdfmgr-web.php.*")), "bounded retries clean partial helper and preserve installed version")
	faults.append("rename")
	run("update", "web", fail=True)
	check(not faults and helper.read_bytes() == before and not list(helper.parent.glob("pdfmgr-web.php.*")),
		"failed publication restores the old helper and removes staging file")
	events.clear()
	run("update", "web")
	check(any(e[0] == "upload" and e[2] for e in events), "automatic helper update when filters change")
	events.clear()
	check(run("sync", "web", "pc")["counts"]["copy"] == 1 and not (local / track).exists(), "live remote preview without file transfer")
	key = hashlib.sha256((track + "\0" + hashlib.sha256(original).hexdigest()).encode()).hexdigest() + ".part"
	parts = local / ".pdfmgr/transfers"
	parts.mkdir()
	(parts / key).write_bytes(original[:3456])
	report = run("sync", "-x", "web", "pc")
	check(report["resumed"] == 3456 and (local / track).read_bytes() == original, "FTPS download resumes verified prefix with Unicode path")
	check((local / "empty").is_dir() and any(e[0] == "download" and e[2] for e in events), "FTPS data channel and empty directory")
	check((private / ".pdfmgr/history/pc.sqlite").read_bytes() == (local / ".pdfmgr/history/web.sqlite").read_bytes(), "portable pair history on both nodes")
	events.clear()
	run("sync", "--cached", "pc", "web")
	check(not events, "cached remote comparison makes zero network calls")
	updated = b"changed\x00" * 10000
	(local / track).write_bytes(updated)
	key = hashlib.sha256((track + "\0" + hashlib.sha256(updated).hexdigest()).encode()).hexdigest() + ".part"
	(private / "incoming").mkdir(exist_ok=True)
	(private / "incoming" / key).write_bytes(updated[:4321])
	report = run("sync", "-x", "pc", "web")
	check(report["resumed"] == 4321 and (web / track).read_bytes() == updated, "FTPS upload resumes verified prefix")
	check(next((private / ".pdfmgr/backup").rglob(track)).read_bytes() == original, "remote replacement backup contains original bytes")
	(local / track).rename(local / "renamed.bin")
	report = run("sync", "-x", "pc", "web")
	check(report["counts"]["rename"] == 1 and (web / "renamed.bin").read_bytes() == updated, "remote rename without retransmission")
	(local / "renamed.bin").rename(local / "empty/moved.bin")
	report = run("sync", "-x", "pc", "web")
	check(report["counts"]["rename"] == 1 and not report["bytes"] and not (web / "renamed.bin").exists()
		and (web / "empty/moved.bin").read_bytes() == updated, "remote move and rename in place")
	(web / "empty/moved.bin").rename(web / "renamed.bin")
	report = run("sync", "-x", "web", "pc")
	check(report["counts"]["rename"] == 1 and not report["bytes"] and not (local / "empty/moved.bin").exists()
		and (local / "renamed.bin").read_bytes() == updated, "remote source verifies move back to local root")
	old, new = "Hymn [J14].pdf", "Hymn.pdf"
	(local / old).write_bytes(b"old version")
	run("sync", "-x", "pc", "web")
	(local / old).unlink()
	(local / new).write_bytes(b"edited version")
	preview = run("sync", "-f", "pc", "web")
	check(preview["counts"]["copy"] == preview["counts"]["delete"] == 1 and preview["actions"][-1]["afterCopy"] == new
		and (web / old).is_file() and not (web / new).exists(), "forced remote preview links edited rename without making changes")
	faults.extend(["reject-part"] * 4)
	failed = run("sync", "-fx", "pc", "web", fail=True)
	check(not faults and failed["failed"] == 1 and "451" in failed["actions"][0]["reason"]
		and failed["actions"][-1]["result"] == "skipped" and (web / old).read_bytes() == b"old version"
		and not (web / new).exists(), "failed FTPS upload leaves the old remote file intact")
	report = run("sync", "-fx", "pc", "web")
	check(report["applied"] == 2 and not (web / old).exists() and (web / new).read_bytes() == b"edited version"
		and (account / report["actions"][-1]["backup"]).read_bytes() == b"old version",
		"retry publishes edited rename and preserves remote backup")
	(local / new).unlink()
	run("sync", "-fx", "pc", "web")
	events.clear()
	report = run("sync", "-x", "web", "other")
	check((other / "renamed.bin").read_bytes() == updated and report["bytes"] == len(updated), "FTPS to FTP relay")
	check(any(e[0] == "upload" and not e[2] for e in events), "plain FTP binary data on explicitly configured test node")
	(other / "second.txt").write_text("hello")
	run("sync", "-x", "other", "web")
	check((web / "second.txt").read_text() == "hello", "FTP to FTPS relay")
	(web / "second.txt").write_text("edited on server")
	report = run("sync", "pc", "web", "-f")
	check(report["counts"]["delete"] == 1 and (web / "second.txt").exists(), "forced preview leaves remote file intact")
	run("sync", "-fx", "pc", "web")
	check(not (web / "second.txt").exists() and next((private / ".pdfmgr/backup").rglob("second.txt")).read_text() == "edited on server", "forced remote deletion after verified backup")
	check((web / "skip.tmp").is_file(), "ignored file protected during forced remote sync")
	(local / "new folder").mkdir()
	(local / "new folder/zero").touch()
	(local / "new folder/note.txt").write_text("first")
	run("sync", "-x", "pc", "other")
	check((other / "new folder/zero").stat().st_size == 0, "plain FTP upload of empty file in a new directory")
	(other / "new folder/note.txt").write_text("updated by remote")
	run("sync", "-x", "other", "pc")
	check((local / "new folder/note.txt").read_text() == "updated by remote", "plain FTP download and replacement")
	(local / "new folder/note.txt").write_text("changed here")
	(other / "new folder/note.txt").write_text("changed there")
	report = run("sync", "-x", "pc", "other")
	check(report["counts"]["conflict"] == 1 and (other / "new folder/note.txt").read_text() == "changed there", "remote conflict preserves both edits")
	share = folder / "mounted"
	share.mkdir()
	nodes["share"] = {"type": "local", "rootDir": str(folder / "not-selected"), "hostname": "another-machine", "networkDir": str(share)}
	for remote, site in [("web", web), ("other", other)]:
		run("sync", "-x", remote, "share")
		check((share / "renamed.bin").read_bytes() == updated, f"{nodes[remote]['type']} to mounted path")
		(share / f"{remote}-mounted.txt").write_text("via networkDir")
		run("sync", "-x", "share", remote)
		check((site / f"{remote}-mounted.txt").read_text() == "via networkDir", f"mounted path to {nodes[remote]['type']}")
	for protocol in ("ftps", "ftp"):
		nodes["web"]["type"] = nodes["other"]["type"] = protocol
		(web / f"{protocol}.txt").write_text(protocol)
		run("sync", "-x", "web", "other")
		check((other / f"{protocol}.txt").read_text() == protocol, f"two {protocol} endpoints")
	nodes["web"]["type"] = "ftps"
	nodes["web"]["helper"]["autoDeploy"] = False
	check(run("update", "web")["hashed"] == 0, "preinstalled helper works with auto deployment disabled")
	nodes["web"]["helper"]["autoDeploy"] = True
	events.clear()
	for i in range(9):
		with (web / f"large{i}.bin").open("wb") as output:
			output.truncate(8 * 1024 * 1024)
	result = run("update", "--full", "web")
	check(result["hashed"] == result["files"] and result["bytes"] >= 72 * 1024 * 1024 and events.count(("request", "scan", True)) >= 2, "checkpoint and continue a 72 MiB remote scan")
	check(all(event[0] == "request" for event in events) and not (private / ".pdfmgr/scan.json").exists(), "multi-request hashing transfers no collection files and clears checkpoint")
	events.clear()
	bulk = web / "bulk"
	bulk.mkdir()
	for n in range(5000):
		(bulk / f"song-{n}.txt").write_text(f"sample {n}")
	result = run("update", "web")
	check(result["added"] == result["hashed"] == 5000 and result["reused"] >= 10, "incremental on-site indexing of 5,000 new files")
	check(all(event[0] == "request" for event in events), "bulk scan uses only HTTPS metadata requests")
	lease = private / ".pdfmgr/lease"
	lease.write_text(json.dumps({"id": secrets.token_hex(24), "expires": time.time() + 60}))
	check("lease" in run("update", "web", fail=True)["error"], "busy remote node refuses a second session")
	lease.unlink()
	# Reproduce the previous single-digest format and an offline peer with a valid old baseline.
	meta = private / ".pdfmgr"
	identity = meta / "identity"
	identity.write_bytes(json.loads(identity.read_text())["owner"].encode())
	with contextlib.closing(sqlite3.connect(meta / "index.sqlite")) as db:
		db.executescript("""
			ALTER TABLE metadata RENAME TO newer;
			CREATE TABLE metadata AS SELECT node, generated_at, files, directories, bytes FROM newer;
			DROP TABLE newer;
		""")
	old_identity = identity.read_bytes()
	old_history = (meta / "history/pc.sqlite").read_bytes()
	peer_history = local / ".pdfmgr/history/web.sqlite"
	assert old_history == peer_history.read_bytes()
	old_index = (meta / "index.sqlite").read_bytes()
	old_cache = (private / "cache/web.sqlite").read_bytes()
	old_backups = {file: file.read_bytes() for file in (meta / "backup").rglob("*") if file.is_file()}
	incoming = private / "incoming"
	(incoming / "previous.part").write_bytes(b"old partial")
	moved = account / "www/moved"
	moved.mkdir()
	nodes["web"]["rootDir"] = "www/moved"
	check("init web" in run("update", "--full", "web", fail=True)["error"], "full update cannot adopt changed root")
	check("init web" in run("sync", "-fx", "pc", "web", fail=True)["error"] and not list(moved.iterdir()),
		"forced sync cannot rebind a remote collection")
	events.clear()
	check("init web" in run("sync", "--cached", "web", "pc", fail=True)["error"] and not events,
		"offline preview rejects known stale root without connecting")
	lease.write_text(json.dumps({"id": secrets.token_hex(24), "expires": time.time() + 60}))
	check("lease" in run("init", "web", fail=True)["error"] and identity.read_bytes() == old_identity,
		"root reset honors another session's lease")
	lease.unlink()
	nodes["other"]["helper"]["privateDir"] = "private/web"
	check("does not belong" in run("init", "other", fail=True)["error"] and identity.read_bytes() == old_identity,
		"init cannot take over a different node's legacy private folder")
	nodes["other"]["helper"]["privateDir"] = "private/other"
	# A blocked archive entry fails after the old index and histories have moved.
	incoming.rename(private / "saved")
	incoming.write_bytes(b"unrelated file")
	run("init", "web", fail=True)
	check(identity.read_bytes() == old_identity and (meta / "index.sqlite").read_bytes() == old_index
		and (meta / "history/pc.sqlite").read_bytes() == old_history and (private / "cache/web.sqlite").read_bytes() == old_cache
		and incoming.read_bytes() == b"unrelated file" and not (meta / "reset").exists(), "failed archive rolls back old metadata")
	incoming.unlink()
	(private / "saved").rename(incoming)
	# Simulate loss of the PHP process after publishing the index but before committing its identity.
	interrupted = "20261201-000000-0123456789abcdef"
	staged = meta / "archive" / interrupted
	staged.mkdir()
	(staged / "next").write_bytes(b"pending identity")
	(staged / "identity").write_bytes(old_identity)
	(meta / "reset").write_text(json.dumps({"node": "web", "id": interrupted, "missing": []}))
	(meta / "history").rename(staged / "history")
	(meta / "index.sqlite").rename(staged / "index.sqlite")
	(meta / "index.sqlite").write_bytes(b"uncommitted")
	check("init web" in run("update", "web", fail=True)["error"] and (meta / "index.sqlite").read_bytes() == old_index
		and (meta / "history/pc.sqlite").read_bytes() == old_history and not (meta / "reset").exists(),
		"next request recovers an interrupted reset before checking the old identity")
	for i in range(9):
		with (moved / f"part-{i}").open("wb") as file:
			file.truncate(8 * 1024 * 1024)
	events.clear()
	reset = run("init", "web")
	archive = account / reset["archive"]
	check(events.count(("request", "scan", True)) >= 2 and reset["files"] == reset["hashed"] == 9
		and reset["reused"] == 0 and "history reset" in reset["warning"], "explicit init completes multi-request root change and warns")
	check((archive / "identity").read_bytes() == old_identity and (archive / "index.sqlite").read_bytes() == old_index
		and (archive / "history/pc.sqlite").read_bytes() == old_history and (archive / "cache.sqlite").read_bytes() == old_cache
		and (archive / "incoming/previous.part").read_bytes() == b"old partial", "previous remote identity, index, cache, history and partial preserved")
	check(old_backups and all(p.read_bytes() == data for p, data in old_backups.items())
		and (web / "renamed.bin").read_bytes() == updated and peer_history.read_bytes() == old_history,
		"reset leaves backups, old collection and peer metadata untouched")
	def fresh(report):
		return any(a["path"] == "renamed.bin" and a["action"] == "copy" for a in report["actions"])
	events.clear()
	check(fresh(run("sync", "--cached", "pc", "web")) and not events, "previous cached history cannot reappear after reset")
	for file in moved.glob("part-*"):
		file.unlink()
	# A new local peer has no history directory when the remote already has a generation.
	new_peer = folder / "fresh"
	new_peer.mkdir()
	nodes["fresh"] = {"type": "local", "rootDir": str(new_peer)}
	history = new_peer / ".pdfmgr/history"
	run("sync", "fresh", "web")
	check(not history.exists(), "preview leaves missing local history directory untouched")
	run("sync", "-x", "fresh", "web")
	saved = list(history.glob("*/web.sqlite"))
	check(len(saved) == 1 and saved[0].read_bytes() == (meta / "history" / saved[0].parent.name / "fresh.sqlite").read_bytes(),
		"first execution creates missing history parent and matching generation snapshots")
	check(fresh(run("sync", "pc", "web")) and fresh(run("sync", "other", "web")),
		"local and remote peers ignore their old histories")
	run("sync", "-x", "pc", "web")
	check((moved / "renamed.bin").read_bytes() == updated and peer_history.read_bytes() == old_history,
		"new baseline coexists with peer's old history")
	(moved / "renamed.bin").unlink()
	same = run("init", "web")
	check("archive" not in same and same["generation"] == reset["generation"]
		and run("sync", "pc", "web")["counts"]["conflict"] == 1
		and run("sync", "--cached", "pc", "web")["counts"]["conflict"] == 1,
		"same-root init preserves new live and offline conflict history")
	check(run("sync", "web", "pc")["counts"]["keep"] == 1, "reverse direction uses the same new baseline")
	run("sync", "-x", "web", "other")
	check(run("sync", "other", "web")["counts"]["same"] > 0, "two remote peers share a new history after a reset")
	nodes["web"]["rootDir"] = "www/web"
	second = run("init", "web")
	check(second["generation"] != reset["generation"] and (archive / "identity").read_bytes() == old_identity,
		"return to an earlier root establishes another fresh history and retains archives")
	nodes["web"]["helper"]["privateDir"] = "www/public-private"
	check("private storage" in run("update", "web", fail=True)["error"] and not (account / "www/public-private").exists(), "refuse private data inside document root")


if __name__ == "__main__":
	with tempfile.TemporaryDirectory(prefix="pdfmgr5-") as temp:
		folder = Path(temp)
		app = folder / "app"
		account = folder / "account"
		(account / "www").mkdir(parents=True)
		shutil.copytree(ROOT / "src", app / "src")
		for file in ["pdfmgr.php", "help.txt"]:
			shutil.copyfile(ROOT / file, app / file)
		events = []
		password = secrets.token_hex(24)
		with services(folder, account, password, events) as ports:
			exercise(app, folder, account, password, events, ports)
		print(f"{passes} remote checks passed")
