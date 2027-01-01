"""Offline deployment checks. Never connect to the hosting provider."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from deploy.publish import FILES, publish


class Server:
    def __init__(self):
        self.files = {".report-target": b"wrong", "untouched": b"keep"}

    def cwd(self, directory):
        self.directory = directory

    def retrbinary(self, command, write):
        write(self.files[command.split()[1]])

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
    except ValueError:
        pass
    else:
        raise AssertionError(f"Wrong target accepted: {invalid_target!r}")
    assert len(server.files) == 2
publish(server, target)
assert server.directory == target
server.files[".report-target"] = b"/\n"
publish(server, "/")
assert server.directory == "/"
assert set(server.files) == set(FILES) | {".report-target", "untouched"}
assert server.files["untouched"] == b"keep"
assert not any(path.startswith(("private/", "storage/", "tests/")) for path in FILES)
print("Publicación simulada y aislamiento verificados")
