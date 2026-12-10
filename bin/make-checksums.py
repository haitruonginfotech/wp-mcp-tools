#!/usr/bin/env python3
"""Write checksums.json: the SHA-256 of every file the release zip contains.

Run from the repository root (the release workflow does):

    python3 bin/make-checksums.py checksums.json

It hashes exactly what `git archive HEAD` would put in the zip (so .gitattributes export-ignore is honoured),
without checksums.json itself. The plugin's `wpmcp-check-integrity` tool compares the installed files with this
list; the list is signed by the release workflow (checksums.json.sig) so it cannot be swapped quietly.
"""
import datetime
import hashlib
import json
import re
import subprocess
import sys
import tarfile

out = sys.argv[1] if len(sys.argv) > 1 else "checksums.json"

main = open("wp-mcp-tools.php", encoding="utf-8").read()
m = re.search(r"define\(\s*'WPMCP_VERSION',\s*'([^']+)'", main)
version = m.group(1) if m else ""

proc = subprocess.Popen(["git", "archive", "--format=tar", "HEAD"], stdout=subprocess.PIPE)
files = {}
with tarfile.open(fileobj=proc.stdout, mode="r|") as tar:
    for member in tar:
        if not member.isfile() or member.name in ("checksums.json", "checksums.json.sig"):
            continue
        data = tar.extractfile(member).read()
        files[member.name] = hashlib.sha256(data).hexdigest()
if proc.wait() != 0:
    sys.exit("git archive failed")

doc = {
    "plugin": "wp-mcp-tools",
    "version": version,
    "algorithm": "sha256",
    "generated": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
    "files": dict(sorted(files.items())),
}
with open(out, "w", encoding="utf-8", newline="\n") as fh:
    json.dump(doc, fh, indent=1, sort_keys=False)
    fh.write("\n")
print("wrote %s (%d files, version %s)" % (out, len(files), version))
