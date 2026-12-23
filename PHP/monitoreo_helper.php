<?php
function monitoreoAsegurarEstructura(mysqli $conexion): bool
{
    $conexion->set_charset('utf8mb4');
    $tabla = "CREATE TABLE IF NOT EXISTS usuario_conexiones (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        usuario_id INT NOT NULL,
        nombre_usuario VARCHAR(120) NOT NULL,
        usuario VARCHAR(100) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        user_agent VARCHAR(255) NOT NULL DEFAULT '',
        session_id_hash CHAR(64) NOT NULL,
        conectado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ultima_actividad DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        desconectado_en DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uk_usuario_conexiones_sesion (session_id_hash),
        KEY idx_usuario_conexiones_usuario (usuario_id),
        KEY idx_usuario_conexiones_actividad (ultima_actividad),
        KEY idx_usuario_conexiones_desconexion (desconectado_en)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if (!$conexion->query($tabla)) {
        error_log('Extranet_SBC: no se pudo preparar la tabla de monitoreo: ' . $conexion->error);
        return false;
    }

    $existe = $conexion->query("SELECT id FROM modulos WHERE nombre = 'Monitoreo' LIMIT 1");
    if (!$existe) {
        error_log('Extranet_SBC: no se pudo consultar el módulo Monitoreo: ' . $conexion->error);
        return false;
    }
    if ($existe->num_rows === 0 && !$conexion->query("INSERT INTO modulos (nombre) VALUES ('Monitoreo')")) {
        error_log('Extranet_SBC: no se pudo crear el módulo Monitoreo: ' . $conexion->error);
        return false;
    }
    return true;
}

function monitoreoRegistrarConexion(mysqli $conexion, int $usuarioId, string $nombre, string $usuario): ?int
{
    if (!monitoreoAsegurarEstructura($conexion)) {
        return null;
    }

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ip = substr($ip, 0, 45);
    $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $sessionHash = hash('sha256', session_id());
    $sql = "INSERT INTO usuario_conexiones
        (usuario_id, nombre_usuario, usuario, ip, user_agent, session_id_hash, conectado_en, ultima_actividad)
        VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ON DUPLICATE KEY UPDATE
            usuario_id = VALUES(usuario_id),
            nombre_usuario = VALUES(nombre_usuario),
            usuario = VALUES(usuario),
            ip = VALUES(ip),
            user_agent = VALUES(user_agent),
            ultima_actividad = CURRENT_TIMESTAMP,
            desconectado_en = NULL,
            id = LAST_INSERT_ID(id)";
    $stmt = $conexion->prepare($sql);
    if (!$stmt) {
        error_log('Extranet_SBC: no se pudo preparar el registro de conexión: ' . $conexion->error);
        return null;
    }
    $stmt->bind_param('isssss', $usuarioId, $nombre, $usuario, $ip, $userAgent, $sessionHash);
    if (!$stmt->execute()) {
        error_log('Extranet_SBC: no se pudo registrar la conexión: ' . $stmt->error);
        $stmt->close();
        return null;
    }
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id > 0 ? $id : null;
}

function monitoreoActualizarActividad(mysqli $conexion, int $conexionId, int $usuarioId): void
{
    $stmt = $conexion->prepare(
        'UPDATE usuario_conexiones
         SET ultima_actividad = CURRENT_TIMESTAMP
         WHERE id = ? AND usuario_id = ? AND desconectado_en IS NULL'
    );
    if (!$stmt) {
        error_log('Extranet_SBC: no se pudo preparar la actividad de conexión: ' . $conexion->error);
        return;
    }
    $stmt->bind_param('ii', $conexionId, $usuarioId);
    if (!$stmt->execute()) {
        error_log('Extranet_SBC: no se pudo actualizar la actividad de conexión: ' . $stmt->error);
    }
    $stmt->close();
}

function monitoreoConexionEstaAbierta(mysqli $conexion, int $conexionId, int $usuarioId): bool
{
    $stmt = $conexion->prepare(
        'SELECT 1
         FROM usuario_conexiones
         WHERE id = ? AND usuario_id = ? AND desconectado_en IS NULL
         LIMIT 1'
    );
    if (!$stmt) {
        error_log('Extranet_SBC: no se pudo preparar la validación de conexión: ' . $conexion->error);
        return false;
    }
    $stmt->bind_param('ii', $conexionId, $usuarioId);
    if (!$stmt->execute()) {
        error_log('Extranet_SBC: no se pudo validar la conexión: ' . $stmt->error);
        $stmt->close();
        return false;
    }
    $abierta = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $abierta;
}

function monitoreoCerrarConexion(mysqli $conexion, int $conexionId, int $usuarioId): void
{
    $stmt = $conexion->prepare(
        'UPDATE usuario_conexiones
         SET desconectado_en = CURRENT_TIMESTAMP, ultima_actividad = CURRENT_TIMESTAMP
         WHERE id = ? AND usuario_id = ? AND desconectado_en IS NULL'
    );
    if (!$stmt) {
        error_log('Extranet_SBC: no se pudo preparar el cierre de conexión: ' . $conexion->error);
        return;
    }
    $stmt->bind_param('ii', $conexionId, $usuarioId);
    if (!$stmt->execute()) {
        error_log('Extranet_SBC: no se pudo registrar el cierre de conexión: ' . $stmt->error);
    }
    $stmt->close();
}
