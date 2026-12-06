"""Offline deployment checks. Never connect to the hosting provider."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from deploy.publish import FILES, publish


class Server:
    def __init__(self):
        self.files = {".mkm-target": b"wrong", "untouched": b"keep"}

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
try:
    publish(server)
except ValueError:
    pass
else:
    raise AssertionError("Wrong target accepted")
assert len(server.files) == 2
server.files[".mkm-target"] = b"mkm-analytics-report/app\n"
publish(server, "/CRON/mkm-analytics-report/app")
assert server.directory == "/CRON/mkm-analytics-report/app"
publish(server)
assert server.directory == "/"
assert set(server.files) == set(FILES) | {".mkm-target", "untouched"}
assert server.files["untouched"] == b"keep"
assert not any(path.startswith(("private/", "storage/", "tests/")) for path in FILES)
print("Publicación simulada y aislamiento verificados")
