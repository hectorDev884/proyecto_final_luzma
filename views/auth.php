<?php require __DIR__ . '/head.php'; ?>
<body class="auth-body">
    <main class="auth-shell">
        <div class="auth-brand"><span class="logo-mark" aria-hidden="true">I</span><span>Inventario <small>OPERATIVO</small></span></div>
        <div class="auth-panel">
            <?php if ($mode === 'login'): ?>
                <h1>Iniciar sesión</h1>
                <p>Accede a tu espacio de inventario.</p>
                <?php if (isset($_GET['changed'])): ?><p class="notice success" role="status">Contraseña actualizada.</p><?php endif ?>
                <form method="post" action="/login" class="fields">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <label>Correo electrónico <input class="form-control" type="email" name="email" autocomplete="username" maxlength="254" required></label>
                    <label>Contraseña <input class="form-control" type="password" name="password" autocomplete="current-password" maxlength="72" required></label>
                    <button class="btn btn-primary" type="submit">Entrar</button>
                </form>
                <a class="auth-link" href="/password/forgot">¿Olvidaste tu contraseña?</a>
            <?php elseif ($mode === 'forgot'): ?>
                <h1>Recuperar contraseña</h1>
                <p>Escribe el correo asociado a tu cuenta.</p>
                <form method="post" action="/password/forgot" class="fields">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <label>Correo electrónico <input class="form-control" type="email" name="email" autocomplete="email" maxlength="254" required></label>
                    <button class="btn btn-primary" type="submit">Enviar enlace</button>
                </form>
                <a class="auth-link" href="/login">Volver al inicio de sesión</a>
            <?php elseif ($mode === 'reset'): ?>
                <h1>Nueva contraseña</h1>
                <p>Usa un mínimo de 12 caracteres.</p>
                <form method="post" action="/password/reset" class="fields">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <input type="hidden" name="token" value="<?= $escape($token) ?>">
                    <label>Contraseña <input class="form-control" type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
                    <label>Confirmar contraseña <input class="form-control" type="password" name="confirmation" autocomplete="new-password" minlength="12" maxlength="72" required></label>
                    <button class="btn btn-primary" type="submit">Guardar contraseña</button>
                </form>
            <?php elseif ($mode === 'sent'): ?>
                <h1>Revisa tu correo</h1>
                <p>Si existe una cuenta activa con ese correo, recibirás un enlace válido por 30 minutos.</p>
                <a class="auth-link" href="/login">Volver al inicio de sesión</a>
            <?php else: ?>
                <h1>Revisa la solicitud</h1>
                <p class="notice error" role="alert"><?= $escape($message) ?></p>
                <a class="auth-link" href="/">Volver al inicio</a>
            <?php endif ?>
        </div>
    </main>
</body>
</html>
