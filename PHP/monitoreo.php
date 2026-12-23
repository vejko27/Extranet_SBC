<?php
$paginaActiva = 'monitoreo';
$tituloPagina = 'Monitoreo de conexiones / Connection monitoring';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/monitoreo_helper.php';

exigirPermiso('Monitoreo', 'ver');
header('Cache-Control: no-store');
if (!monitoreoAsegurarEstructura($conexion)) {
    http_response_code(503);
    exit('No se pudo preparar el monitoreo. / Monitoring could not be initialized.');
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$puedeCerrarSesion = puede('Monitoreo', 'editar');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$puedeCerrarSesion) {
        http_response_code(403);
        exit('No tienes permiso para cerrar sesiones. / You are not allowed to close sessions.');
    }
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Sesión inválida. Recarga la página. / Invalid session. Reload the page.');
    }
    $conexionIdRaw = $_POST['conexion_id'] ?? null;
    if (!is_string($conexionIdRaw)
        || !preg_match('/^[1-9]\d{0,17}$/D', $conexionIdRaw)
        || (float)$conexionIdRaw > PHP_INT_MAX
    ) {
        http_response_code(400);
        exit('La conexión seleccionada no es válida. / The selected connection is invalid.');
    }
    $conexionId = (int)$conexionIdRaw;
    $cerrar = $conexion->prepare(
        'UPDATE usuario_conexiones
         SET desconectado_en = CURRENT_TIMESTAMP, ultima_actividad = CURRENT_TIMESTAMP
         WHERE id = ? AND desconectado_en IS NULL
         AND ultima_actividad >= CURRENT_TIMESTAMP - INTERVAL 120 MINUTE'
    );
    if (!$cerrar) {
        error_log('Extranet_SBC: no se pudo preparar el cierre remoto: ' . $conexion->error);
        http_response_code(500);
        exit('No se pudo cerrar la sesión. / The session could not be closed.');
    }
    $cerrar->bind_param('i', $conexionId);
    if (!$cerrar->execute()) {
        $detalle = $cerrar->error;
        $cerrar->close();
        error_log('Extranet_SBC: no se pudo cerrar la sesión remota: ' . $detalle);
        http_response_code(500);
        exit('No se pudo cerrar la sesión. / The session could not be closed.');
    }
    $cerrada = $cerrar->affected_rows === 1;
    $cerrar->close();
    $_SESSION['monitoreo_mensaje'] = $cerrada
        ? 'La sesión fue cerrada; el usuario será expulsado en su próxima acción. / The session was closed; the user will be signed out on their next action.'
        : 'La sesión seleccionada ya estaba cerrada o inactiva. / The selected session was already closed or inactive.';
    header('Location: monitoreo.php#registro-conexiones');
    exit;
}

function monitoreoEscapar($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function monitoreoFecha($valor): string
{
    if (!$valor) {
        return '—';
    }
    $fecha = new DateTimeImmutable($valor, new DateTimeZone('America/Lima'));
    return $fecha->format('d/m/Y H:i:s');
}

$resultado = $conexion->query(
    "SELECT id, usuario_id, nombre_usuario, usuario, ip, conectado_en, ultima_actividad, desconectado_en,
        CASE
            WHEN desconectado_en IS NULL
             AND ultima_actividad >= CURRENT_TIMESTAMP - INTERVAL 120 MINUTE
            THEN 1 ELSE 0
        END AS conectado
     FROM usuario_conexiones
     ORDER BY conectado DESC, conectado_en DESC
     LIMIT 250"
);
if (!$resultado) {
    error_log('Extranet_SBC: no se pudieron consultar las conexiones: ' . $conexion->error);
    http_response_code(500);
    exit('No se pudieron consultar las conexiones. / Connections could not be loaded.');
}
$conexiones = $resultado->fetch_all(MYSQLI_ASSOC);
$conteo = $conexion->query(
    "SELECT COUNT(*) AS total
     FROM usuario_conexiones
     WHERE desconectado_en IS NULL
       AND ultima_actividad >= CURRENT_TIMESTAMP - INTERVAL 120 MINUTE"
);
if (!$conteo) {
    error_log('Extranet_SBC: no se pudo contar las conexiones activas: ' . $conexion->error);
    http_response_code(500);
    exit('No se pudieron contar las conexiones activas. / Active connections could not be counted.');
}
$conectadosAhora = (int)$conteo->fetch_assoc()['total'];

$usuarioHistorial = 0;
if (isset($_GET['usuario_historial'])) {
    if (!is_string($_GET['usuario_historial']) || !preg_match('/^(?:0|[1-9]\d{0,9})$/D', $_GET['usuario_historial'])) {
        http_response_code(400);
        exit('El filtro de usuario no es válido. / The user filter is invalid.');
    }
    $usuarioHistorial = (int)$_GET['usuario_historial'];
}
$resultadoUsuariosHistorial = $conexion->query(
    "SELECT usuario_id, MAX(nombre_usuario) AS nombre_usuario, MAX(usuario) AS usuario, COUNT(*) AS ingresos
     FROM usuario_conexiones
     WHERE usuario_id > 0
     GROUP BY usuario_id
     ORDER BY nombre_usuario, usuario"
);
if (!$resultadoUsuariosHistorial) {
    error_log('Extranet_SBC: no se pudieron consultar los usuarios del historial: ' . $conexion->error);
    http_response_code(500);
    exit('No se pudieron consultar los usuarios. / Users could not be loaded.');
}
$usuariosHistorial = $resultadoUsuariosHistorial->fetch_all(MYSQLI_ASSOC);
$sqlHistorial = "SELECT id, usuario_id, nombre_usuario, usuario, conectado_en
                 FROM usuario_conexiones";
if ($usuarioHistorial > 0) {
    $sqlHistorial .= ' WHERE usuario_id = ?';
}
$sqlHistorial .= ' ORDER BY conectado_en DESC, id DESC LIMIT 500';
$consultaHistorial = $conexion->prepare($sqlHistorial);
if (!$consultaHistorial) {
    error_log('Extranet_SBC: no se pudo preparar el historial de ingresos: ' . $conexion->error);
    http_response_code(500);
    exit('No se pudo preparar el historial. / The history could not be prepared.');
}
if ($usuarioHistorial > 0) {
    $consultaHistorial->bind_param('i', $usuarioHistorial);
}
if (!$consultaHistorial->execute()) {
    error_log('Extranet_SBC: no se pudo consultar el historial de ingresos: ' . $consultaHistorial->error);
    http_response_code(500);
    exit('No se pudo consultar el historial. / The history could not be loaded.');
}
$historial = $consultaHistorial->get_result()->fetch_all(MYSQLI_ASSOC);
$consultaHistorial->close();
$mensaje = $_SESSION['monitoreo_mensaje'] ?? '';
unset($_SESSION['monitoreo_mensaje']);

require __DIR__ . '/layout_inicio.php';
?>
<div class="cabecera-marca">
    <img class="logo-marca" src="../logo/SBC_TRANSPORT.jpg" alt="SMART Transporte de Carga Pesada">
    <div>
        <h1>Monitoreo de conexiones <span class="texto-bilingue">/ Connection monitoring</span></h1>
        <p class="subtitulo">Usuarios, direcciones IP y actividad reciente. / Users, IP addresses, and recent activity.</p>
    </div>
</div>

<div class="monitoreo-resumen">
    <div class="card monitoreo-indicador">
        <strong><?= $conectadosAhora ?></strong>
        <span>Conectados ahora / Connected now</span>
    </div>
    <div class="card monitoreo-indicador">
        <strong><?= count($conexiones) ?></strong>
        <span>Conexiones recientes / Recent connections</span>
    </div>
    <div class="card monitoreo-indicador">
        <strong>2 h</strong>
        <span>Tiempo de inactividad / Inactivity timeout</span>
    </div>
</div>

<div class="card historial-ingresos" id="historial-ingresos">
    <h2>Historial de ingresos / Login history</h2>
    <p class="subtitulo">Ingresos correctos registrados desde la instalación. Hora de Perú. / Successful logins recorded since installation. Peru time.</p>
    <form method="get" action="monitoreo.php#historial-ingresos" class="monitoreo-filtro">
        <div class="form-grupo">
            <label for="usuario-historial">Usuario / User</label>
            <select id="usuario-historial" name="usuario_historial">
                <option value="0">Todos los usuarios / All users</option>
                <?php foreach ($usuariosHistorial as $usuario): ?>
                    <option value="<?= (int)$usuario['usuario_id'] ?>"<?= $usuarioHistorial === (int)$usuario['usuario_id'] ? ' selected' : '' ?>>
                        <?= monitoreoEscapar($usuario['nombre_usuario'] . ' (' . $usuario['usuario'] . ')') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit">Consultar / Search</button>
    </form>
    <div class="tabla-wrap">
        <table class="historial-ingresos-tabla">
            <thead>
                <tr>
                    <th>Usuario / User</th>
                    <th>Fecha y hora de ingreso / Login date and time</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$historial): ?>
                <tr><td colspan="2" class="monitoreo-vacio">No hay ingresos para el filtro seleccionado. / No logins match the selected filter.</td></tr>
            <?php else: ?>
                <?php foreach ($historial as $ingreso): ?>
                    <tr>
                        <td data-label="Usuario / User"><?= monitoreoEscapar($ingreso['nombre_usuario'] . ' (' . $ingreso['usuario'] . ')') ?></td>
                        <td data-label="Fecha y hora de ingreso / Login date and time"><?= monitoreoFecha($ingreso['conectado_en']) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if (count($historial) === 500): ?>
        <p class="monitoreo-limite">Se muestran los 500 ingresos más recientes. / Showing the 500 most recent logins.</p>
    <?php endif; ?>
</div>

<div class="card" id="registro-conexiones">
    <div class="monitoreo-cabecera-tabla">
        <div>
            <h2>Registro de accesos / Access log</h2>
            <p class="subtitulo">Se muestran las 250 conexiones más recientes. Hora de Lima (UTC−5). / Showing the latest 250 connections. Lima time (UTC−5).</p>
        </div>
        <a class="btn" href="monitoreo.php">Actualizar / Refresh</a>
    </div>
    <?php if ($mensaje): ?><div class="alerta ok" role="status"><?= monitoreoEscapar($mensaje) ?></div><?php endif; ?>
    <div class="tabla-wrap">
        <table class="monitoreo-tabla">
            <thead>
                <tr>
                    <th>Usuario / User</th>
                    <th>Nombre / Name</th>
                    <th>Dirección IP / IP address</th>
                    <th>Conectado / Connected</th>
                    <th>Última actividad / Last activity</th>
                    <th>Desconectado / Disconnected</th>
                    <th>Estado / Status</th>
                    <?php if ($puedeCerrarSesion): ?><th>Acciones / Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (!$conexiones): ?>
                <tr><td colspan="<?= $puedeCerrarSesion ? 8 : 7 ?>" class="monitoreo-vacio">Aún no hay conexiones registradas. / No connections have been recorded yet.</td></tr>
            <?php else: ?>
                <?php foreach ($conexiones as $registro): ?>
                    <tr>
                        <td data-label="Usuario / User"><?= monitoreoEscapar($registro['usuario']) ?></td>
                        <td data-label="Nombre / Name"><?= monitoreoEscapar($registro['nombre_usuario']) ?></td>
                        <td data-label="Dirección IP / IP address"><code><?= monitoreoEscapar($registro['ip']) ?></code></td>
                        <td data-label="Conectado / Connected"><?= monitoreoFecha($registro['conectado_en']) ?></td>
                        <td data-label="Última actividad / Last activity"><?= monitoreoFecha($registro['ultima_actividad']) ?></td>
                        <td data-label="Desconectado / Disconnected"><?= monitoreoFecha($registro['desconectado_en']) ?></td>
                        <td data-label="Estado / Status">
                            <?php if ((int)$registro['conectado'] === 1): ?>
                                <span class="monitoreo-estado conectado">Conectado / Connected</span>
                            <?php elseif (!$registro['desconectado_en']): ?>
                                <span class="monitoreo-estado inactivo">Inactivo / Inactive</span>
                            <?php else: ?>
                                <span class="monitoreo-estado cerrado">Cerrado / Closed</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($puedeCerrarSesion): ?>
                            <td data-label="Acciones / Actions">
                                <?php if ((int)$registro['conectado'] === 1): ?>
                                    <form method="post" action="monitoreo.php#registro-conexiones" class="monitoreo-cerrar-form" onsubmit="return confirm('¿Cerrar esta sesión? El usuario perderá el acceso en su próxima acción.\\n\\nClose this session? The user will lose access on their next action.');">
                                        <input type="hidden" name="csrf" value="<?= monitoreoEscapar($_SESSION['csrf']) ?>">
                                        <input type="hidden" name="conexion_id" value="<?= (int)$registro['id'] ?>">
                                        <button type="submit" class="btn-cerrar-sesion">Cerrar sesión / Sign out</button>
                                    </form>
                                <?php else: ?>
                                    <span class="monitoreo-sin-accion">No disponible / Unavailable</span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/layout_fin.php'; ?>
