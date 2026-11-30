"""Verify the application over HTTP against an isolated PostgreSQL database."""
import concurrent.futures
import csv
from email import policy
from email.parser import BytesParser
from http.cookiejar import CookieJar
import io
import json
import os
from pathlib import Path
import re
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile

from pypdf import PdfReader


BASE = os.environ.get('TEST_BASE_URL', 'http://localhost:8080')
PEER = os.environ.get('TEST_PEER_URL')
FIXTURE_PASSWORD = 'Temporary-test-' + uuid.uuid4().hex
PREFIX = 'Prueba-' + uuid.uuid4().hex[:8]


class Client:
    def __init__(self):
        self.cookies = CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cookies))
        self.csrf = ''

    def request(self, path, method='GET', data=None, status=200, encoding=None, base=BASE):
        headers = {'X-CSRF-Token': self.csrf}
        if data is not None:
            headers['Content-Type'] = encoding or 'application/json'
            if isinstance(data, dict):
                data = (urllib.parse.urlencode(data) if encoding else json.dumps(data)).encode()
        request = urllib.request.Request(base + path, data=data, headers=headers, method=method)
        try:
            response = self.opener.open(request, timeout=25)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            content = response.read()
            if response.status != status:
                raise AssertionError(f'{method} {path.split("?")[0]}: esperado {status}, recibido {response.status}')
        return content

    def token(self, path, status=200):
        html = self.request(path, status=status).decode()
        self.csrf = re.search(r'name="csrf-token" content="([a-f0-9]+)"', html)[1]
        return html

    def form(self, path, **values):
        return self.request(path, 'POST', {**values, 'csrf': self.csrf}, encoding='application/x-www-form-urlencoded')

    def login(self, email, password):
        self.token('/login')
        self.form('/login', email=email, password=password)
        assert 'Cerrar sesión' in self.token('/')

    def api(self, path, method='GET', data=None, status=200, base=BASE):
        return json.loads(self.request('/api/' + path, method, data, status, base=base))


def movement(client, kind, product, quantity, origin=None, destination=None, key=None, status=200, base=BASE):
    data = {
        'type': kind,
        'origin_id': origin,
        'destination_id': destination,
        'items': [{'product_id': product, 'quantity': quantity}],
        'request_key': key or str(uuid.uuid4()),
    }
    return client.api('movements', 'POST', data, status, base)


def inventory(admin):
    category = admin.api('catalogs/categories', 'POST', {'name': PREFIX, 'active': True})['id']
    origin = admin.api('catalogs/warehouses', 'POST', {'name': PREFIX + '-A', 'active': True})['id']
    destination = admin.api('catalogs/warehouses', 'POST', {'name': PREFIX + '-B', 'active': True})['id']
    product = admin.api('catalogs/products', 'POST', {'name': PREFIX, 'sku': PREFIX, 'category_id': category, 'active': True})['id']
    request_key = str(uuid.uuid4())
    entry = movement(admin, 'entrada', product, 10, destination=origin, key=request_key)
    assert entry == movement(admin, 'entrada', product, 10, destination=origin, key=request_key)
    movement(admin, 'entrada', product, 11, destination=origin, key=request_key, status=409)
    movement(admin, 'salida', product, 3, origin=origin)
    movement(admin, 'transferencia', product, 2, origin, destination)
    movement(admin, 'salida', product, 6, origin=origin, status=409)
    movement(admin, 'transferencia', product, 1, origin, origin, status=422)
    assert [row[-1] for row in admin.api(f'stock?product_id={product}')['rows']] == [5, 2]
    assert len(admin.api(f'movements?product_id={product}')['rows']) == 3
    admin.api(f'catalogs/products/{product}', 'DELETE', status=409)

    qs = f'?warehouse_id={origin}&product_id={product}'
    stock = admin.api('reports/stock' + qs)
    row = stock['rows'][0]
    assert row[-1] == 5 and row[-2] == PREFIX + '-A'
    exported_csv = admin.request('/api/reports/stock/csv' + qs).decode('utf-8-sig')
    assert list(csv.reader(io.StringIO(exported_csv))) == [stock['headings'], list(map(str, row))]
    exported_xlsx = admin.request('/api/reports/stock/xlsx' + qs)
    with zipfile.ZipFile(io.BytesIO(exported_xlsx)) as workbook:
        assert PREFIX in workbook.read('xl/sharedStrings.xml').decode()
        assert '<v>5</v>' in workbook.read('xl/worksheets/sheet1.xml').decode()
    exported_pdf = admin.request('/api/reports/stock/pdf' + qs)
    pdf_text = PdfReader(io.BytesIO(exported_pdf)).pages[0].extract_text()
    assert PREFIX + '-A' in pdf_text and 'Existencias' in pdf_text
    assert len(admin.api(f'reports/movements?product_id={product}&type=transferencia')['rows']) == 1
    print('Inventario, reintentos y exportación CSV, XLSX y PDF correctos.')
    return category, product, origin


def concurrent_stock(admin, product, origin):
    if not PEER:
        return
    barrier = threading.Barrier(2)

    def spend(base):
        client = Client()
        client.login(os.environ['TEST_ADMIN_EMAIL'], os.environ['TEST_ADMIN_PASSWORD'])
        data = {
            'type': 'salida', 'origin_id': origin,
            'items': [{'product_id': product, 'quantity': 4}], 'request_key': str(uuid.uuid4()),
        }
        barrier.wait(timeout=12)
        headers = {'Content-Type': 'application/json', 'X-CSRF-Token': client.csrf}
        request = urllib.request.Request(base + '/api/movements', json.dumps(data).encode(), headers, method='POST')
        try:
            with client.opener.open(request, timeout=20) as response:
                return response.status
        except urllib.error.HTTPError as error:
            return error.code

    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        assert sorted(pool.map(spend, [BASE, PEER])) == [200, 409]
    assert admin.api(f'stock?product_id={product}&warehouse_id={origin}')['rows'][0][-1] == 1
    print('Dos salidas concurrentes dejaron un saldo válido.')


def access(admin):
    reader_role = admin.api('access/roles', 'POST', {'name': PREFIX, 'permissions': ['reports']})['id']
    email = PREFIX.lower() + '@example.test'
    user_data = {'name': PREFIX, 'email': email, 'role_id': reader_role, 'active': True}
    user = admin.api('access/users', 'POST', {**user_data, 'password': FIXTURE_PASSWORD})['id']
    admin.api(f'access/roles/{reader_role}', 'PUT', {'name': PREFIX + '-Rol', 'permissions': ['reports']})
    admin.api(f'access/users/{user}', 'PUT', {**user_data, 'name': PREFIX + '-Usuario'})
    reader = Client()
    reader.login(email, FIXTURE_PASSWORD)
    reader.api('reports/stock')
    reader.api('access/users', status=403)
    reader.api('evidence', status=403)
    reader.api('catalogs/categories', 'POST', {'name': 'Rechazada', 'active': True}, status=403)
    reader.api('movements', 'POST', {}, status=403)
    reader.api('preference', 'PATCH', {'value': 'compact'})
    assert 'class="compact"' in reader.token('/')
    reader.api('preference', 'PATCH', {'value': 'forget'})
    assert 'class="compact"' not in reader.token('/')
    saved = reader.csrf
    reader.csrf = ''
    reader.api('preference', 'PATCH', {'value': 'compact'}, status=403)
    reader.csrf = saved
    print('CRUD de acceso, permisos, CSRF y cookies correctos.')
    return reader, email, user, reader_role


def password_flow(reader, email):
    mail_dir = os.environ.get('TEST_MAIL_DIR')
    if not mail_dir:
        return
    mail_dir = Path(mail_dir)
    old_messages = set(mail_dir.glob('*.eml'))
    reader.api('password/change', 'POST')
    guest = Client()
    guest.token('/password/forgot')
    guest.form('/password/forgot', email=email)
    for _ in range(40):
        captured = set(mail_dir.glob('*.eml')) - old_messages
        if len(captured) >= 2:
            break
        time.sleep(.1)
    assert len(captured) == 2
    paths = []
    for file in captured:
        mail = BytesParser(policy=policy.default).parsebytes(file.read_bytes())
        assert mail['To'].addresses[0].addr_spec == email
        text = mail.get_payload(decode=True).decode('utf-8')
        paths.append(re.search(r'/password/reset\?token=[a-f0-9]{64}', text)[0])

    # Expire one token directly in the isolated database to exercise the HTTP expiry.
    if os.environ.get('TEST_EXPIRE_TOKEN') == '1':
        import subprocess
        subprocess.run(['php', 'tests/expire-token.php'], input=paths[1].split('=')[1], text=True, check=True)
        guest.request(paths[1], status=422)

    guest.token(paths[0])
    new_password = 'Changed-' + uuid.uuid4().hex
    guest.form('/password/reset', token=paths[0].split('=')[1], password=new_password, confirmation=new_password)
    for path in paths:
        guest.request(path, status=422)
    reader.api('reports/stock', status=401)
    guest.login(email, new_password)
    expiry = ', caducidad' if os.environ.get('TEST_EXPIRE_TOKEN') == '1' else ''
    print(f'Recuperación SMTP, cambio{expiry} e invalidación de tokens y sesiones correctos.')


def evidence(admin):
    if not os.environ.get('TEST_FTP_DIR'):
        return
    name = PREFIX + ' Evidencias'
    admin.api('evidence/folders', 'POST', {'path': '', 'name': name})
    root = admin.api('evidence')
    assert any(entry['directory'] and entry['name'] == name for entry in root)
    boundary = 'evidence-' + uuid.uuid4().hex
    body = (
        f'--{boundary}\r\nContent-Disposition: form-data; name="path"\r\n\r\n{name}\r\n'
        f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="nota.txt"\r\n'
        'Content-Type: text/plain\r\n\r\nEvidencia del movimiento\r\n'
        f'--{boundary}--\r\n'
    ).encode()
    multipart = 'multipart/form-data; boundary=' + boundary
    admin.request('/api/evidence/upload', 'POST', body, encoding=multipart)
    admin.request('/api/evidence/upload', 'POST', body, status=409, encoding=multipart)
    query = '?' + urllib.parse.urlencode({'path': name})
    assert admin.api('evidence' + query)[0]['name'] == 'nota.txt'
    admin.api('evidence', 'DELETE', {'path': name, 'directory': True}, status=409)
    path = name + '/nota.txt'
    assert admin.request('/api/evidence/download?' + urllib.parse.urlencode({'path': path})) == b'Evidencia del movimiento'
    admin.api('evidence', 'DELETE', {'path': path, 'directory': False})
    admin.api('evidence', 'DELETE', {'path': name, 'directory': True})
    admin.api('evidence?path=..', status=422)
    print('Creación, carga, listado, descarga y eliminación por FTP correctos.')


admin = Client()
admin.login(os.environ['TEST_ADMIN_EMAIL'], os.environ['TEST_ADMIN_PASSWORD'])
category, product, origin = inventory(admin)
concurrent_stock(admin, product, origin)
reader, email, user, role = access(admin)
password_flow(reader, email)
admin.api(f'access/users/{user}', 'DELETE')
admin.api(f'access/roles/{role}', 'DELETE')
admin.api(f'catalogs/products/{product}', 'PUT', {'name': PREFIX, 'sku': PREFIX, 'category_id': category, 'active': False})
movement(admin, 'salida', product, 1, origin=origin, status=422)
evidence(admin)
admin.form('/logout')
admin.api('overview', status=401)
print('Integración HTTP correcta.')
