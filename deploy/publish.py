"""Publish the runtime only to a verified directory within the FTPS account."""
from contextlib import contextmanager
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


class PublishError(Exception):
    pass


@contextmanager
def ftp_step(stage):
    try:
        yield
    except ftplib.all_errors as exc:
        code = str(exc)[:3]
        if isinstance(exc, (ftplib.error_perm, ftplib.error_temp)) and code.isascii() and code.isdigit():
            raise PublishError(f"{stage}: FTP {code}") from None
        raise PublishError(f"{stage}: {type(exc).__name__}") from None


def read_remote(ftp, path):
    result = io.BytesIO()
    ftp.retrbinary("RETR " + path, result.write)
    return result.getvalue()


def publish(ftp, remote_dir):
    path = PurePosixPath(remote_dir)
    if (not remote_dir.startswith("/") or remote_dir.startswith("//") or path.as_posix() != remote_dir
            or ".." in path.parts or not remote_dir.isascii() or not remote_dir.isprintable()):
        raise PublishError("ruta de destino inválida")
    with ftp_step("acceso al directorio remoto"):
        ftp.cwd(remote_dir)
    with ftp_step("lectura del marcador .report-target"):
        marker = read_remote(ftp, ".report-target")
    if marker.rstrip(b"\r\n") != remote_dir.encode("ascii"):
        raise PublishError("el marcador .report-target no coincide con el destino configurado")
    with ftp_step("preparación de la carpeta de código"):
        if "src" not in [name.rstrip("/").split("/")[-1] for name in ftp.nlst()]:
            ftp.mkd("src")
    with ftp_step("subida o verificación de archivos"):
        for path in FILES:
            payload = (ROOT / path).read_bytes()
            tmp = path + ".upload"
            ftp.storbinary("STOR " + tmp, io.BytesIO(payload))
            if read_remote(ftp, tmp) != payload:
                raise PublishError("un archivo subido no coincide con el original")
    # The CLI refuses to start during promotion, including an interrupted release.
    with ftp_step("publicación de archivos verificados"):
        ftp.storbinary("STOR .deploying", io.BytesIO(b"updating"))
        for path in FILES:
            ftp.rename(path + ".upload", path)
        ftp.delete(".deploying")


if __name__ == "__main__":
    try:
        with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=30) as client:
            with ftp_step("conexión al servidor"):
                client.connect(os.environ["FTP_SERVER"], 21)
            with ftp_step("negociación TLS"):
                client.auth()
            with ftp_step("autenticación FTPS"):
                client.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
            with ftp_step("protección del canal de datos"):
                client.prot_p()
            publish(client, os.environ["FTP_REMOTE_DIR"])
    except PublishError as exc:
        sys.exit(f"Publicación interrumpida. {exc}.")
    except Exception as exc:
        sys.exit(f"Publicación interrumpida ({type(exc).__name__}). Verificar destino y repetir la versión completa.")
    print("Código verificado y publicado. No se modificó el cron.")
