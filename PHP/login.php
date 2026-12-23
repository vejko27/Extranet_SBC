<?php
// Valida las credenciales enviadas desde index.php e inicia la sesión del usuario.
require __DIR__ . '/sesion.php';
require 'bd_conexion.php';
require_once __DIR__ . '/monitoreo_helper.php';

// Solo se acepta POST; cualquier otro acceso vuelve al inicio
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../index.php');
    exit;
}

// Datos recibidos del formulario
$usuario = $_POST['usuario'] ?? '';
$password = $_POST['password'] ?? '';

// Límite de intentos: 5 fallos por sesión bloquean 5 minutos
if (($_SESSION['login_bloqueo'] ?? 0) > time()) {
    header('Location: ../index.php?error=credenciales');
    exit;
}

// Busca al usuario por nombre de usuario con consulta preparada
$stmt = $conexion->prepare("SELECT * FROM usuarios WHERE usuario = ?");
$stmt->bind_param("s", $usuario);
$stmt->execute();
$resultado = $stmt->get_result();

// Si existe, verifica la contraseña contra el hash guardado
if ($resultado->num_rows > 0) {
    $user = $resultado->fetch_assoc();

    if (password_verify($password, $user['password'])) {
        // Rechaza usuarios que no estén activos
        if ($user['estado'] !== 'activo') {
            header('Location: ../index.php?error=inactivo');
            exit;
        }

        // Login correcto: renueva el id de sesión y guarda los datos del usuario
        session_regenerate_id(true);
        unset($_SESSION['login_fallos'], $_SESSION['login_bloqueo']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $_SESSION['id_usuario'] = $user['id'];
        $_SESSION['rol_id'] = $user['rol_id'];
        $_SESSION['nombre'] = $user['nombre'];
        $_SESSION['usuario'] = $user['usuario'];
        $_SESSION['ultima_actividad'] = time();
        $conexionId = monitoreoRegistrarConexion(
            $conexion,
            (int)$user['id'],
            (string)$user['nombre'],
            (string)$user['usuario']
        );
        if ($conexionId !== null) {
            $_SESSION['id_conexion'] = $conexionId;
        }

        header('Location: dashboard.php');
        exit;
    }
}

// Usuario inexistente o contraseña incorrecta
$_SESSION['login_fallos'] = ($_SESSION['login_fallos'] ?? 0) + 1;
if ($_SESSION['login_fallos'] >= 5) {
    $_SESSION['login_bloqueo'] = time() + 300;
    $_SESSION['login_fallos'] = 0;
}
header('Location: ../index.php?error=credenciales');
exit;
