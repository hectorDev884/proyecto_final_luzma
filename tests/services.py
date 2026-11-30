"""Local capture services for integration tests. Bind only to IPv4 loopback."""
import os
import signal
import threading
import uuid
from pathlib import Path

from aiosmtpd.controller import Controller
from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import FTPHandler
from pyftpdlib.servers import FTPServer


class Capture:
    async def handle_DATA(self, server, session, envelope):
        destination = mail_dir / f'{uuid.uuid4()}.eml'
        staging = destination.with_suffix('.tmp')
        staging.write_bytes(envelope.original_content)
        staging.replace(destination)
        return '250 Captured'


mail_dir = Path(os.environ['TEST_MAIL_DIR']).resolve()
ftp_dir = Path(os.environ['TEST_FTP_DIR']).resolve()
mail_dir.mkdir(parents=True, exist_ok=True)
ftp_dir.mkdir(parents=True, exist_ok=True)
authorizer = DummyAuthorizer()
authorizer.add_user(os.environ['FTP_USER'], os.environ['FTP_PASSWORD'], str(ftp_dir), perm='elradfmw')
FTPHandler.authorizer = authorizer
ftp = FTPServer(('127.0.0.1', int(os.environ['FTP_PORT'])), FTPHandler)
smtp = Controller(Capture(), hostname='127.0.0.1', port=int(os.environ['SMTP_PORT']))
smtp.start()
stop = threading.Event()
for requested_signal in (signal.SIGINT, signal.SIGTERM):
    signal.signal(requested_signal, lambda *_: stop.set())
thread = threading.Thread(target=ftp.serve_forever, daemon=True)
thread.start()
print('SMTP y FTP de prueba listos.', flush=True)
try:
    stop.wait()
finally:
    ftp.close_all()
    smtp.stop()
