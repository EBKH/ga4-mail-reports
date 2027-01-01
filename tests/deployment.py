"""Offline deployment checks. Never connect to the hosting provider."""
import ftplib
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from deploy.publish import FILES, PublishError, publish


class Server:
    def __init__(self):
        self.files = {".report-target": b"wrong", "untouched": b"keep"}

    def cwd(self, directory):
        self.directory = directory

    def retrbinary(self, command, write):
        path = command.split()[1]
        if path not in self.files:
            raise ftplib.error_perm("550 internal path and server response")
        write(self.files[path])

    def storbinary(self, command, stream):
        self.files[command.split()[1]] = stream.read()

    def nlst(self):
        return ["src"]

    def rename(self, old, new):
        self.files[new] = self.files.pop(old)

    def delete(self, path):
        del self.files[path]


server = Server()
target = "/site-one/app"
server.files[".report-target"] = (target + "\n").encode("ascii")
for invalid_target in ("", "site-one/app", "/site-one/../site-two/app", "/site-two/app"):
    try:
        publish(server, invalid_target)
    except PublishError:
        pass
    else:
        raise AssertionError(f"Wrong target accepted: {invalid_target!r}")
    assert len(server.files) == 2
del server.files[".report-target"]
try:
    publish(server, target)
except PublishError as exc:
    assert str(exc) == "lectura del marcador .report-target: FTP 550"
else:
    raise AssertionError("Missing marker accepted")
assert server.files == {"untouched": b"keep"}
server.files[".report-target"] = (target + "\n").encode("ascii")
publish(server, target)
assert server.directory == target
server.files[".report-target"] = b"/\n"
publish(server, "/")
assert server.directory == "/"
assert set(server.files) == set(FILES) | {".report-target", "untouched"}
assert server.files["untouched"] == b"keep"
assert not any(path.startswith(("private/", "storage/", "tests/")) for path in FILES)
print("Publicación simulada y aislamiento verificados")
