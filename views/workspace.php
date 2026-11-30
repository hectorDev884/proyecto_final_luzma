<?php
require __DIR__ . '/head.php';
$sections = [
    'Vista general' => [['overview', '⌂', 'Resumen', null]],
    'Operaciones' => [
        ['products', '◫', 'Productos', 'catalogs'],
        ['categories', '▤', 'Categorías', 'catalogs'],
        ['warehouses', '▦', 'Almacenes', 'catalogs'],
        ['movements', '⇄', 'Movimientos', 'inventory'],
        ['evidence', '◇', 'Evidencias', 'evidence'],
        ['reports', '▥', 'Reportes', 'reports'],
    ],
    'Administración' => [
        ['users', '♙', 'Usuarios', 'access'],
        ['roles', '⊞', 'Roles', 'access'],
        ['account', '⚙', 'Mi cuenta', null],
    ],
];
?>
<body class="<?= $density === 'compact' ? 'compact' : '' ?>" data-permissions="<?= $escape(implode(',', $user['permissions'])) ?>"
      data-user-id="<?= $escape($user['id']) ?>">
    <aside class="sidebar">
        <a class="brand" href="#overview"><span class="logo-mark" aria-hidden="true">I</span><span>Inventario <small>OPERATIVO</small></span></a>
        <nav class="menu" aria-label="Módulos">
            <?php foreach ($sections as $section => $entries): ?>
                <?php $visible = array_filter($entries, fn (array $entry) => $entry[3] === null || in_array($entry[3], $user['permissions'], true)); ?>
                <?php if ($visible): ?>
                    <div class="menu-group">
                        <p><?= $escape($section) ?></p>
                        <?php foreach ($visible as [$key, $icon, $label]): ?>
                            <a href="#<?= $escape($key) ?>" data-route="<?= $escape($key) ?>"><span aria-hidden="true"><?= $escape($icon) ?></span><?= $escape($label) ?></a>
                        <?php endforeach ?>
                    </div>
                <?php endif ?>
            <?php endforeach ?>
        </nav>
        <form method="post" action="/logout" class="sidebar-footer">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <button type="submit">Cerrar sesión</button>
        </form>
    </aside>
    <div class="workspace">
        <header class="topbar">
            <div class="crumb">Operación <span aria-hidden="true">/</span> <strong id="section-name">Resumen</strong></div>
            <a class="profile" href="#account">
                <span class="avatar" aria-hidden="true"><?= $escape(mb_strtoupper(mb_substr($user['name'], 0, 1))) ?></span>
                <span><strong><?= $escape($user['name']) ?></strong><small><?= $escape($user['role']) ?></small></span>
            </a>
        </header>
        <main id="main" class="content" aria-labelledby="page-title">
            <div id="screen"><h1 id="page-title">Resumen</h1><p class="muted">Cargando…</p></div>
        </main>
    </div>
    <script src="/assets/app.js" defer></script>
</body>
</html>
