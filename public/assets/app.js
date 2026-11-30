'use strict';

const outlet = document.querySelector('#screen');
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const permissions = new Set(document.body.dataset.permissions.split(','));
const ownId = Number(document.body.dataset.userId);
const resourceNames = {
    products: ['Productos', 'producto'],
    categories: ['Categorías', 'categoría'],
    warehouses: ['Almacenes', 'almacén'],
    users: ['Usuarios', 'usuario'],
    roles: ['Roles', 'rol'],
};
const permissionNames = {
    catalogs: 'Administrar catálogos',
    inventory: 'Consultar y registrar movimientos',
    evidence: 'Administrar evidencias',
    reports: 'Consultar y exportar reportes',
};
const movementTypes = [['entrada', 'Entrada'], ['salida', 'Salida'], ['transferencia', 'Transferencia']];
const number = new Intl.NumberFormat('es-MX');
let generation = 0;

const element = (tag, className = '', content = '') => {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = content;
    return node;
};

async function api(path, {method = 'GET', data, download = false} = {}) {
    const headers = {'X-CSRF-Token': csrf};
    const multipart = data instanceof FormData;
    if (data !== undefined && !multipart) headers['Content-Type'] = 'application/json';
    const response = await fetch('/api/' + path, {
        method, headers, body: data === undefined || multipart ? data : JSON.stringify(data),
    });
    if (!response.ok) {
        if (response.status === 401) location.assign('/login');
        const error = await response.json().catch(() => ({}));
        throw new Error(error.error || 'La solicitud no se pudo completar.');
    }
    return download ? response.blob() : response.json();
}

function button(text, className = 'btn-outline-secondary', action = null, type = 'button') {
    const node = element('button', 'btn ' + className, text);
    node.type = type;
    if (action) node.addEventListener('click', action);
    return node;
}

function link(text, href, primary = false) {
    const node = element('a', 'btn ' + (primary ? 'btn-primary' : 'btn-outline-secondary'), text);
    node.href = href;
    return node;
}

function panel(title) {
    const node = element('section', 'panel');
    if (title) node.append(element('h2', '', title));
    return node;
}

function heading(title, description = '', hero = false) {
    const node = element('div', hero ? 'hero' : 'section-top');
    const copy = element('div');
    const label = element('h1', '', title);
    label.id = 'page-title';
    copy.append(label);
    if (description) copy.append(element('p', '', description));
    node.append(copy);
    return node;
}

function notice() {
    const node = element('p', 'notice');
    node.setAttribute('role', 'status');
    return node;
}

function message(node, text = '', state = '') {
    node.className = 'notice' + (state ? ' ' + state : '');
    node.setAttribute('role', state === 'error' ? 'alert' : 'status');
    node.textContent = text;
}

async function perform(control, status, action) {
    control.disabled = true;
    message(status);
    try {
        await action();
    } catch (error) {
        message(status, error.message, 'error');
    } finally {
        control.disabled = false;
    }
}

function table(headings, rows, empty = 'No hay registros para mostrar.') {
    if (!rows.length) return element('p', 'empty', empty);
    const wrapper = element('div', 'table-scroll');
    wrapper.tabIndex = 0;
    wrapper.setAttribute('role', 'region');
    wrapper.setAttribute('aria-label', 'Tabla con desplazamiento');
    const node = element('table', 'data-table');
    const titleRow = node.createTHead().insertRow();
    for (const title of headings) {
        const th = element('th', '', title);
        th.scope = 'col';
        titleRow.append(th);
    }
    const body = node.createTBody();
    for (const row of rows) {
        const tr = body.insertRow();
        for (const value of row) {
            const td = tr.insertCell();
            if (value instanceof Node) td.append(value);
            else td.textContent = value ?? '—';
        }
    }
    wrapper.append(node);
    return wrapper;
}

function field(label, name, options = {}) {
    const wrapper = element('label', '', label);
    let control;
    if (options.choices) {
        control = element('select', 'form-select');
        for (const [value, title] of options.choices) {
            const option = element('option', '', title);
            option.value = value;
            control.append(option);
        }
    } else {
        control = element('input', 'form-control');
        for (const [key, value] of Object.entries(options)) control[key] = value;
    }
    control.name = name;
    wrapper.append(control);
    return wrapper;
}

function check(name, label, active = false) {
    const wrapper = element('label', 'check-label');
    const control = element('input', 'form-check-input');
    control.type = 'checkbox';
    control.name = name;
    control.checked = active;
    wrapper.append(control, document.createTextNode(label));
    return wrapper;
}

function choices(rows, placeholder, display = row => row.name) {
    return [['', placeholder], ...rows.map(row => [row.id, display(row)])];
}

function formData(form) {
    return Object.fromEntries(new FormData(form));
}

function emptyReport(host, report) {
    host.replaceChildren(table(report.headings, report.rows));
    if (report.truncated) host.append(element('p', 'muted', 'Se muestran las primeras 150 filas. Aplica filtros para acotar el informe.'));
}

async function overview() {
    const page = element('div');
    const hero = heading('Control de inventario', 'Consulta tus existencias y la actividad reciente.', true);
    page.append(hero);
    if (permissions.has('inventory')) hero.append(link('Registrar movimiento', '#movements', true));
    if (![...permissions].some(item => ['catalogs', 'inventory', 'reports'].includes(item))) {
        page.append(element('p', 'empty', 'Selecciona un módulo en el menú.'));
        return page;
    }
    const data = await api('overview');
    const stats = element('div', 'stats');
    for (const [key, label] of Object.entries({products: 'Productos activos', warehouses: 'Almacenes activos', units: 'Unidades en inventario', today: 'Movimientos de hoy'})) {
        const card = element('div', 'stat');
        card.append(element('small', '', label), element('strong', '', number.format(data[key])));
        stats.append(card);
    }
    page.append(stats);
    if (permissions.has('inventory') || permissions.has('reports')) {
        const recent = await api(permissions.has('inventory') ? 'movements' : 'reports/movements');
        const activity = panel('Movimientos recientes');
        activity.append(table(recent.headings.slice(0, 8), recent.rows.slice(0, 6).map(row => row.slice(0, 8)), 'Los movimientos aparecerán aquí al registrar la primera entrada.'));
        page.append(activity);
    }
    return page;
}

async function manage(resource) {
    const [title, noun] = resourceNames[resource];
    const group = ['users', 'roles'].includes(resource) ? 'access' : 'catalogs';
    const endpoint = group + '/' + resource;
    const [rows, related] = await Promise.all([
        api(endpoint),
        resource === 'products' ? api('catalogs/categories') : resource === 'users' ? api('access/roles') : [],
    ]);
    const page = element('div');
    page.append(heading(title));
    const edit = panel();
    edit.hidden = true;
    const records = panel();
    const toolbar = element('div', 'toolbar');
    const status = notice();
    const search = element('input', 'form-control');
    search.type = 'search';
    search.placeholder = 'Buscar ' + title.toLowerCase();
    search.setAttribute('aria-label', search.placeholder);
    const results = element('div');
    records.append(toolbar, status, results);
    toolbar.append(element('h2', '', 'Registros'), button('Crear ' + noun, 'btn-primary', () => editor()));
    records.insertBefore(search, results).classList.add('mb-3');
    page.append(edit, records);

    function editor(row = null) {
        edit.hidden = false;
        const form = element('form', 'fields');
        const feedback = notice();
        const name = field('Nombre', 'name', {required: true, maxLength: resource === 'roles' || resource === 'users' ? 100 : 120});
        name.lastElementChild.value = row?.name ?? '';
        form.append(name);
        if (resource === 'products') {
            const sku = field('SKU', 'sku', {required: true, maxLength: 50});
            sku.lastElementChild.value = row?.sku ?? '';
            const category = field('Categoría', 'category_id', {choices: choices(related, 'Selecciona una categoría')});
            category.lastElementChild.required = true;
            category.lastElementChild.value = row?.category_id ?? '';
            form.append(sku, category);
        } else if (resource === 'users') {
            const email = field('Correo electrónico', 'email', {type: 'email', required: true, maxLength: 254});
            email.lastElementChild.value = row?.email ?? '';
            const role = field('Rol', 'role_id', {choices: choices(related, 'Selecciona un rol')});
            role.lastElementChild.required = true;
            role.lastElementChild.value = row?.role_id ?? '';
            form.append(email, role);
            if (!row) form.append(field('Contraseña inicial', 'password', {type: 'password', required: true, minLength: 12, maxLength: 72, autocomplete: 'new-password'}));
        }
        if (resource === 'roles') {
            const box = element('fieldset', 'field-box');
            box.append(element('legend', '', 'Permisos'));
            for (const [value, label] of Object.entries(permissionNames)) {
                const checkbox = check('permissions', label, row?.permissions.includes(value));
                checkbox.firstElementChild.value = value;
                box.append(checkbox);
            }
            form.append(box);
        } else {
            form.append(check('active', 'Activo', row?.active ?? true));
        }
        const controls = element('div', 'inline');
        const save = button('Guardar', 'btn-primary', null, 'submit');
        controls.append(save, button('Cancelar', 'btn-outline-secondary', () => { edit.hidden = true; }));
        form.append(feedback, controls);
        edit.replaceChildren(element('h2', '', row ? 'Editar ' + noun : 'Crear ' + noun), form);
        name.lastElementChild.focus();
        form.addEventListener('submit', event => {
            event.preventDefault();
            perform(save, feedback, async () => {
                const values = formData(form);
                if (resource === 'roles') values.permissions = new FormData(form).getAll('permissions');
                else values.active = form.elements.active.checked;
                await api(endpoint + (row ? '/' + row.id : ''), {method: row ? 'PUT' : 'POST', data: values});
                if (resource === 'users' && row?.id === ownId) location.reload();
                else {
                    edit.hidden = true;
                    await refresh('Registro guardado.');
                }
            });
        });
    }

    function draw() {
        const term = search.value.trim().toLocaleLowerCase('es');
        let headings = ['Nombre', 'Estado', 'Acciones'];
        if (resource === 'products') headings = ['SKU', 'Nombre', 'Categoría', 'Estado', 'Acciones'];
        if (resource === 'users') headings = ['Nombre', 'Correo', 'Rol', 'Estado', 'Acciones'];
        if (resource === 'roles') headings = ['Nombre', 'Permisos', 'Acciones'];
        const visible = rows.filter(row => [row.name, row.sku, row.email, row.role, row.category]
            .some(value => value?.toLocaleLowerCase('es').includes(term)));
        results.replaceChildren(table(headings, visible.map(row => {
            const actions = element('div', 'actions');
            if (!row.is_admin) {
                actions.append(button('Editar', 'btn-outline-secondary btn-sm', () => editor(row)));
                if (resource !== 'users' || row.id !== ownId) {
                    const remove = button('Eliminar', 'btn-danger-link btn-sm', () => {
                        if (!window.confirm('¿Eliminar «' + row.name + '»?')) return;
                        perform(remove, status, async () => {
                            await api(endpoint + '/' + row.id, {method: 'DELETE'});
                            await refresh('Registro eliminado.');
                        });
                    });
                    actions.append(remove);
                }
            }
            const state = element('span', 'quiet-tag' + (row.active ? '' : ' inactive'), row.active ? 'Activo' : 'Inactivo');
            if (resource === 'products') return [row.sku, row.name, row.category, state, actions];
            if (resource === 'users') return [row.name, row.email, row.role, state, actions];
            if (resource === 'roles') return [row.name, row.is_admin ? 'Todos los permisos' : row.permissions.map(key => permissionNames[key]).join(', ') || 'Sin permisos', actions];
            return [row.name, state, actions];
        })));
    }

    async function refresh(label) {
        const data = await api(endpoint);
        rows.splice(0, rows.length, ...data);
        draw();
        message(status, label, 'success');
    }
    draw();
    search.addEventListener('input', draw);
    return page;
}

async function movements() {
    const [products, warehouses, history, stock] = await Promise.all([
        api('catalogs/products'), api('catalogs/warehouses'), api('movements'), api('stock'),
    ]);
    const activeProducts = products.filter(row => row.active && row.category_active);
    const activeWarehouses = warehouses.filter(row => row.active);
    const page = element('div');
    page.append(heading('Movimientos', 'Registra entradas, salidas y transferencias entre almacenes.'));
    const entry = panel('Registrar movimiento');
    const log = panel('Historial');
    const balances = panel('Existencias por almacén');
    const logData = element('div');
    const balanceData = element('div');
    emptyReport(logData, history);
    emptyReport(balanceData, stock);
    log.append(logData);
    balances.append(balanceData);
    page.append(entry, balances, log);
    if (!activeProducts.length || !activeWarehouses.length) {
        entry.append(element('p', 'empty', 'Se necesita un producto con categoría activa y al menos un almacén activo.'));
        if (permissions.has('catalogs')) entry.append(link('Abrir productos', '#products'), document.createTextNode(' '), link('Abrir almacenes', '#warehouses'));
        return page;
    }

    const form = element('form', 'fields');
    const group = element('div', 'field-grid');
    const type = field('Tipo', 'type', {choices: movementTypes});
    const origin = field('Almacén de origen', 'origin_id', {choices: choices(activeWarehouses, 'Selecciona el origen')});
    const destination = field('Almacén de destino', 'destination_id', {choices: choices(activeWarehouses, 'Selecciona el destino')});
    const note = field('Nota', 'note', {maxLength: 500});
    group.append(type, origin, destination);
    const lines = element('div');
    const status = notice();
    const controls = element('div', 'inline');
    const submit = button('Registrar', 'btn-primary', null, 'submit');
    controls.append(button('Agregar producto', 'btn-outline-secondary', addLine), submit);
    form.append(group, lines, note, controls, status);
    entry.append(form);
    let operationKey = null;
    let operationData = '';

    function syncType() {
        origin.hidden = form.elements.type.value === 'entrada';
        destination.hidden = form.elements.type.value === 'salida';
        origin.lastElementChild.required = !origin.hidden;
        destination.lastElementChild.required = !destination.hidden;
    }
    type.addEventListener('change', syncType);
    syncType();
    addLine();

    function addLine() {
        if (lines.children.length >= 50) return;
        const row = element('div', 'item-row');
        const product = field('Producto', 'product_id', {choices: choices(activeProducts, 'Selecciona un producto', item => item.sku + ' · ' + item.name)});
        product.lastElementChild.required = true;
        const quantity = field('Cantidad', 'quantity', {type: 'number', required: true, min: 1, max: 2147483647, step: 1});
        const remove = button('Quitar', 'btn-danger-link', () => {
            if (lines.children.length > 1) row.remove();
            else {
                product.lastElementChild.value = '';
                quantity.lastElementChild.value = '';
            }
        });
        row.append(product, quantity, remove);
        lines.append(row);
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        perform(submit, status, async () => {
            const data = {
                type: form.elements.type.value,
                origin_id: origin.lastElementChild.value,
                destination_id: destination.lastElementChild.value,
                note: note.lastElementChild.value,
                items: [...lines.children].map(row => ({
                    product_id: row.querySelector('[name="product_id"]').value,
                    quantity: row.querySelector('[name="quantity"]').value,
                })),
            };
            const serialized = JSON.stringify(data);
            if (serialized !== operationData) {
                operationKey = crypto.randomUUID();
                operationData = serialized;
            }
            const {id} = await api('movements', {method: 'POST', data: {...data, request_key: operationKey}});
            operationData = '';
            form.reset();
            lines.replaceChildren();
            addLine();
            syncType();
            message(status, 'Movimiento registrado con folio ' + id + '.', 'success');
            try {
                const [latest, current] = await Promise.all([api('movements'), api('stock')]);
                emptyReport(logData, latest);
                emptyReport(balanceData, current);
            } catch {
                message(status, 'Movimiento ' + id + ' guardado. Recarga la página para actualizar las existencias.', 'success');
            }
        });
    });
    return page;
}

async function reports() {
    const [products, categories, warehouses, initial] = await Promise.all([
        api('catalogs/products'), api('catalogs/categories'), api('catalogs/warehouses'), api('reports/stock'),
    ]);
    const page = element('div');
    const filter = panel('Filtros');
    const results = panel('Resultados');
    const reportBody = element('div');
    const filters = element('form', 'fields');
    const row = element('div', 'field-grid');
    const dates = element('div', 'field-grid');
    const feedback = notice();
    const downloads = element('div', 'inline mb-3');
    const run = button('Aplicar filtros', 'btn-primary', null, 'submit');
    const kind = field('Informe', 'kind', {choices: [['stock', 'Existencias'], ['movements', 'Movimientos']]});
    row.append(
        kind,
        field('Producto', 'product_id', {choices: choices(products, 'Todos', item => item.sku + ' · ' + item.name)}),
        field('Categoría', 'category_id', {choices: choices(categories, 'Todas')}),
        field('Almacén', 'warehouse_id', {choices: choices(warehouses, 'Todos')}),
    );
    dates.append(
        field('Desde', 'from', {type: 'date'}),
        field('Hasta', 'to', {type: 'date'}),
        field('Tipo de movimiento', 'type', {choices: [['', 'Todos'], ...movementTypes]}),
    );
    dates.hidden = true;
    kind.addEventListener('change', () => { dates.hidden = kind.lastElementChild.value === 'stock'; });
    const controls = element('div', 'inline');
    controls.append(run);
    filters.append(row, dates, controls, feedback);
    filter.append(filters);
    results.append(downloads, reportBody);
    page.append(heading('Reportes'), filter, results);
    let selected = 'stock';
    let query = '';
    for (const [format, title] of [['xlsx', 'Excel'], ['pdf', 'PDF'], ['csv', 'CSV']]) {
        const download = button('Descargar ' + title, 'btn-outline-secondary', () => {
            perform(download, feedback, async () => {
                const report = selected;
                const file = await api('reports/' + report + '/' + format + query, {download: true});
                saveBlob(file, (report === 'stock' ? 'existencias' : 'movimientos') + '.' + format);
            });
        });
        downloads.append(download);
    }
    emptyReport(reportBody, initial);
    filters.addEventListener('submit', event => {
        event.preventDefault();
        perform(run, feedback, async () => {
            const {kind: next, ...values} = formData(filters);
            if (next === 'stock') for (const key of ['from', 'to', 'type']) delete values[key];
            const search = new URLSearchParams(values).toString();
            const report = await api('reports/' + next + '?' + search);
            selected = next;
            query = '?' + search;
            emptyReport(reportBody, report);
        });
    });
    return page;
}

function saveBlob(file, filename) {
    const url = URL.createObjectURL(file);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    document.body.append(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1500);
}

async function evidence() {
    const page = element('div');
    const card = panel('Archivos y carpetas');
    const tools = element('div', 'panel-grid');
    const feedback = notice();
    const locationBar = element('div', 'toolbar');
    const listing = element('div');
    card.append(feedback, locationBar, listing);
    page.append(heading('Evidencias'), tools, card);
    let path = '';
    let sequence = 0;
    const submitButtons = [];
    for (const action of ['folders', 'upload']) {
        const folder = action === 'folders';
        const block = panel(folder ? 'Crear carpeta' : 'Subir archivo');
        const form = element('form', 'fields');
        const submit = button(folder ? 'Crear' : 'Subir', 'btn-primary', null, 'submit');
        submitButtons.push(submit);
        form.append(folder
            ? field('Nombre', 'name', {required: true, maxLength: 180})
            : field('Archivo', 'file', {type: 'file', required: true}), submit);
        form.addEventListener('submit', event => {
            event.preventDefault();
            perform(submit, feedback, async () => {
                const here = path;
                const data = folder ? {...formData(form), path: here} : new FormData(form);
                if (!folder) data.append('path', here);
                await api('evidence/' + action, {method: 'POST', data});
                form.reset();
                await load(path, folder ? 'Carpeta creada.' : 'Archivo subido.');
            });
        });
        block.append(form);
        tools.append(block);
    }

    function navigate(target, control) {
        perform(control, feedback, () => load(target));
    }

    async function load(target, confirmation = '') {
        const request = ++sequence;
        const files = await api('evidence?' + new URLSearchParams({path: target}));
        if (request !== sequence) return;
        path = target;
        locationBar.replaceChildren(element('strong', '', path ? 'Carpeta / ' + path : 'Carpeta principal'));
        if (path) {
            const parent = path.split('/').slice(0, -1).join('/');
            const back = button('Volver a la carpeta superior', 'btn-outline-secondary btn-sm', () => navigate(parent, back));
            locationBar.append(back);
        }
        listing.replaceChildren(table(['Nombre', 'Tipo', 'Tamaño', 'Acciones'], files.map(file => {
            const actions = element('div', 'actions');
            const open = button(file.directory ? 'Abrir' : 'Descargar', 'btn-outline-secondary btn-sm', () => {
                if (file.directory) navigate(file.path, open);
                else perform(open, feedback, async () => {
                    const blob = await api('evidence/download?' + new URLSearchParams({path: file.path}), {download: true});
                    saveBlob(blob, file.name);
                });
            });
            const remove = button('Eliminar', 'btn-danger-link btn-sm', () => {
                if (!window.confirm('¿Eliminar «' + file.name + '»?')) return;
                perform(remove, feedback, async () => {
                    await api('evidence', {method: 'DELETE', data: {path: file.path, directory: file.directory}});
                    await load(path, 'Evidencia eliminada.');
                });
            });
            actions.append(open, remove);
            const size = file.directory || file.size === null ? null : number.format(file.size) + ' bytes';
            return [file.name, file.directory ? 'Carpeta' : 'Archivo', size, actions];
        }), 'Esta carpeta está vacía.'));
        message(feedback, confirmation, confirmation ? 'success' : '');
    }
    try {
        await load('');
    } catch (error) {
        for (const control of submitButtons) control.disabled = true;
        message(feedback, error.message, 'error');
    }
    return page;
}

function account() {
    const page = element('div');
    const security = panel('Contraseña');
    const display = panel('Densidad de las tablas');
    const securityStatus = notice();
    const displayStatus = notice();
    const reset = button('Enviar enlace de cambio', 'btn-primary', () => {
        perform(reset, securityStatus, async () => {
            const {message: text} = await api('password/change', {method: 'POST'});
            message(securityStatus, text, 'success');
        });
    });
    security.append(reset, securityStatus);
    const options = element('div', 'inline');
    for (const [value, title] of [['comfortable', 'Cómoda'], ['compact', 'Compacta'], ['forget', 'Eliminar preferencia']]) {
        const select = button(title, 'btn-outline-secondary', () => {
            perform(select, displayStatus, async () => {
                await api('preference', {method: 'PATCH', data: {value}});
                document.body.classList.toggle('compact', value === 'compact');
                message(displayStatus, value === 'forget' ? 'Preferencia eliminada.' : 'Preferencia guardada durante 30 días.', 'success');
            });
        });
        options.append(select);
    }
    display.append(options, displayStatus);
    page.append(heading('Mi cuenta'), security, display);
    return page;
}

const routes = {
    overview: ['Resumen', overview],
    movements: ['Movimientos', movements],
    evidence: ['Evidencias', evidence],
    reports: ['Reportes', reports],
    account: ['Mi cuenta', account],
};
for (const key of Object.keys(resourceNames)) routes[key] = [resourceNames[key][0], () => manage(key)];

async function render() {
    const id = ++generation;
    const requested = location.hash.slice(1);
    const current = [...document.querySelectorAll('[data-route]')].find(item => item.dataset.route === requested);
    const route = current ? requested : 'overview';
    const [title, view] = routes[route];
    document.querySelector('#section-name').textContent = title;
    const placeholder = heading(title);
    placeholder.append(element('p', 'muted', 'Cargando…'));
    outlet.replaceChildren(placeholder);
    for (const item of document.querySelectorAll('[data-route]')) {
        if (item.dataset.route === route) item.setAttribute('aria-current', 'page');
        else item.removeAttribute('aria-current');
    }
    try {
        const page = await view();
        if (generation === id) outlet.replaceChildren(page);
    } catch (error) {
        if (generation !== id) return;
        const feedback = notice();
        message(feedback, error.message, 'error');
        outlet.replaceChildren(heading(title), feedback, button('Reintentar', 'btn-outline-secondary', render));
    }
}

window.addEventListener('hashchange', render);
render();
