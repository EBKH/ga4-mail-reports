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
target = "ga4-report-example/app"
try:
    publish(server, target)
except ValueError:
    pass
else:
    raise AssertionError("Wrong target accepted")
assert len(server.files) == 2
server.files[".report-target"] = (target + "\n").encode("ascii")
publish(server, target, "/CRON/ga4-report-example/app")
assert server.directory == "/CRON/ga4-report-example/app"
publish(server, target)
assert server.directory == "/"
assert set(server.files) == set(FILES) | {".report-target", "untouched"}
assert server.files["untouched"] == b"keep"
assert not any(path.startswith(("private/", "storage/", "tests/")) for path in FILES)
print("Publicación simulada y aislamiento verificados")
