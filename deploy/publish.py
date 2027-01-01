"""Publish the runtime only to a verified directory within the FTPS account."""
import ftplib
import io
import os
from pathlib import Path, PurePosixPath
import ssl
import sys

ROOT = Path(__file__).resolve().parents[1]
FILES = (
    ".env.example", "schema.sql", "src/Api.php", "src/Analytics.php",
    "src/Report.php", "src/Sessions.php", "src/Gemini.php", "src/PathChart.php", "src/Mail.php", "src/Store.php",
    "run.sh", "report.php",
)


def read_remote(ftp, path):
    result = io.BytesIO()
    ftp.retrbinary("RETR " + path, result.write)
    return result.getvalue()


def publish(ftp, remote_dir):
    path = PurePosixPath(remote_dir)
    if (not remote_dir.startswith("/") or remote_dir.startswith("//") or path.as_posix() != remote_dir
            or ".." in path.parts or not remote_dir.isascii() or not remote_dir.isprintable()):
        raise ValueError("invalid FTP_REMOTE_DIR")
    ftp.cwd(remote_dir)
    if read_remote(ftp, ".report-target").rstrip(b"\r\n") != remote_dir.encode("ascii"):
        raise ValueError("wrong destination")
    if "src" not in [name.rstrip("/").split("/")[-1] for name in ftp.nlst()]:
        ftp.mkd("src")
    for path in FILES:
        payload = (ROOT / path).read_bytes()
        tmp = path + ".upload"
        ftp.storbinary("STOR " + tmp, io.BytesIO(payload))
        if read_remote(ftp, tmp) != payload:
            raise IOError("verification failed")
    # The CLI refuses to start during promotion, including an interrupted release.
    ftp.storbinary("STOR .deploying", io.BytesIO(b"updating"))
    for path in FILES:
        ftp.rename(path + ".upload", path)
    ftp.delete(".deploying")


if __name__ == "__main__":
    try:
        with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=30) as client:
            client.connect(os.environ["FTP_SERVER"], 21)
            client.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
            client.prot_p()
            publish(client, os.environ["FTP_REMOTE_DIR"])
    except Exception as exc:
        sys.exit(f"Publicación interrumpida ({type(exc).__name__}). Verificar destino y repetir la versión completa.")
    print("Código verificado y publicado. No se modificó el cron.")
