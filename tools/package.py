#!/usr/bin/env python3
"""package.py - the release package: dist/<version>/sslplugin.tar.gz (DirectAdmin's plugin manager takes .tar.gz
and names the plugin's folder after the file, so the file name carries no version: the folder does)

Runs tools/build.sh and packs dist/build with fixed times, root owner and Unix modes (pages, hooks and
scripts executable), so the same commit always gives the same file. Refuses to run with uncommitted
changes: a release is what is in git.
"""
import gzip
import hashlib
import io
import os
import re
import subprocess
import sys
import tarfile

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
os.chdir(root)
if subprocess.run(["git", "status", "--porcelain"], capture_output=True, text=True).stdout.strip():
    sys.exit("Uncommitted changes: commit first.")
subprocess.run(["bash", "tools/build.sh"], check=True)
version = re.search(r"^version=(.+)$", open("plugin.conf", encoding="utf-8").read(), re.M).group(1).strip()
os.makedirs("dist/%s" % version, exist_ok=True)
out = "dist/%s/sslplugin.tar.gz" % version
EXEC = re.compile(r"^(user|reseller|admin)/[^/]+\.(html|raw)$|^(hooks|scripts)/[^/]+\.sh$")
entries = []
for folder, dirs, names in os.walk("dist/build"):
    for d in dirs:
        entries.append(os.path.join(folder, d))
    for n in names:
        entries.append(os.path.join(folder, n))
raw = io.BytesIO()
with tarfile.open(fileobj=raw, mode="w", format=tarfile.GNU_FORMAT) as tar:
    for path in sorted(entries, key=lambda p: p.replace(os.sep, "/")):
        arc = os.path.relpath(path, "dist/build").replace(os.sep, "/")
        info = tarfile.TarInfo(arc)
        info.mtime = 1767225600
        info.uid = info.gid = 0
        info.uname = info.gname = "root"
        if os.path.isdir(path):
            info.type = tarfile.DIRTYPE
            info.mode = 0o755
            tar.addfile(info)
        else:
            data = open(path, "rb").read().replace(b"\r\n", b"\n")
            info.size = len(data)
            info.mode = 0o755 if EXEC.match(arc) else 0o644
            tar.addfile(info, io.BytesIO(data))
with open(out, "wb") as f:
    with gzip.GzipFile(fileobj=f, mode="wb", mtime=0, filename="") as gz:
        gz.write(raw.getvalue())
print("%s  %d entries  md5 %s" % (out, len(entries), hashlib.md5(open(out, "rb").read()).hexdigest()))
