<?php
// Módulo de proveedores homologados: listado por año, alta/edición/baja, cambio rápido de estados,
// importación desde Excel (solo administrador) y búsqueda en vivo. Procesa los POST y muestra la página.
// Variables de la página (usadas por el layout) y dependencias de sesión/BD
$paginaActiva = 'proveedores';
$tituloPagina = 'Proveedores';
require_once __DIR__ . '/auth.php';
require __DIR__ . '/bd_conexion.php';

// Permisos: sin 'ver' se bloquea el acceso; el resto habilita cada acción
exigirPermiso('Proveedores', 'ver');
$puedeCrear = puede('Proveedores', 'crear');
$puedeEditar = puede('Proveedores', 'editar');
$puedeEliminar = puede('Proveedores', 'eliminar');
$esAdmin = (int)($_SESSION['rol_id'] ?? 0) === 1;

// Charset de la conexión y token CSRF de la sesión
$conexion->set_charset('utf8mb4');
// Columnas de contacto: se crean si faltan (también en producción)
foreach (['persona_contacto' => 120, 'correo' => 120, 'celular' => 20, 'pagina_web' => 200,
    'cobranza_persona' => 120, 'cobranza_correo' => 120, 'cobranza_celular' => 20,
    'pagos_persona' => 120, 'pagos_correo' => 120, 'pagos_celular' => 20,
    'moneda_cuenta' => 7, 'moneda_cuenta2' => 7, 'moneda_cuenta3' => 7, 'moneda_detracciones' => 7] as $col => $largo) {
    if ($conexion->query("SHOW COLUMNS FROM proveedores LIKE '$col'")->num_rows === 0) {
        $conexion->query("ALTER TABLE proveedores ADD COLUMN `$col` VARCHAR($largo) NOT NULL DEFAULT ''");
    }
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
// Escapa texto para imprimirlo de forma segura en HTML
function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function normalizarMonedas($seleccion, bool &$invalida, array $permitidas = ['USD', 'PEN']): string
{
    if (!is_array($seleccion)) {
        $invalida = true;
        return '';
    }
    $valores = [];
    foreach ($seleccion as $moneda) {
        if (!is_string($moneda) || !in_array($moneda, $permitidas, true)) {
            $invalida = true;
        } else {
            $valores[] = $moneda;
        }
    }
    return implode(',', array_values(array_intersect($permitidas, $valores)));
}

// Listas de valores permitidos (también sirven para validar los POST)
$MESES = ['', 'ENE','FEB','MAR','ABR','MAY','JUN','JUL','AGO','SET','OCT','NOV','DIC'];
$CERTIFICADOS = ['BASC', 'OEA', 'NA', 'NO TIENE'];
$TRI = ['SI','NO','NO APLICA'];
$STATUS = ['PENDIENTE','HOMOLOGADO'];
$SINO = ['', 'SI','NO'];
$BANCOS = [
    'Banco de Crédito del Perú', 'BBVA', 'Interbank', 'Scotiabank',
    'Pichincha', 'Banbif', 'Banco GNB', 'Mibanco',
];
$BANCO_DETRACCIONES = 'Banco de la Nación';

// Procesamiento POST: valida CSRF y ejecuta la acción; luego redirige (patrón PRG con mensaje flash)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = $err = '';
    $accion = $_POST['accion'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $err = 'Sesión inválida, recarga la página.';
    } elseif ($accion === 'guardar') {
        // Alta (id = 0) o edición: exige el permiso correspondiente
        $nuevo = $id === 0;
        if (($nuevo && !$puedeCrear) || (!$nuevo && !$puedeEditar)) {
            $err = 'No tienes permiso para realizar esta acción.';
        } else {
            // Lectura y limpieza de los campos del formulario
            $razon = trim($_POST['razon_social'] ?? '');
            $ruc = trim($_POST['ruc'] ?? '');
            $tipo = mb_strtoupper(trim($_POST['tipo'] ?? ''));
            $cert = mb_strtoupper(trim($_POST['certificado'] ?? ''));
            $banco = trim($_POST['banco'] ?? '');
            $numeroCuenta = trim($_POST['numero_cuenta'] ?? '');
            $cci = trim($_POST['cci'] ?? '');
            $banco2 = trim($_POST['banco2'] ?? '');
            $numeroCuenta2 = trim($_POST['numero_cuenta2'] ?? '');
            $cci2 = trim($_POST['cci2'] ?? '');
            $banco3 = trim($_POST['banco3'] ?? '');
            $numeroCuenta3 = trim($_POST['numero_cuenta3'] ?? '');
            $cci3 = trim($_POST['cci3'] ?? '');
            $bancoDetracciones = trim($_POST['banco_detracciones'] ?? '');
            $cuentaDetracciones = trim($_POST['cuenta_detracciones'] ?? '');
            $monedasInvalidas = false;
            $monedaCuenta = normalizarMonedas($_POST['monedas_cuenta'] ?? [], $monedasInvalidas);
            $monedaCuenta2 = normalizarMonedas($_POST['monedas_cuenta2'] ?? [], $monedasInvalidas);
            $monedaCuenta3 = normalizarMonedas($_POST['monedas_cuenta3'] ?? [], $monedasInvalidas);
            $monedaDetracciones = normalizarMonedas($_POST['monedas_detracciones'] ?? [], $monedasInvalidas, ['PEN']);
            $personaContacto = trim($_POST['persona_contacto'] ?? '');
            $correo = trim($_POST['correo'] ?? '');
            $celular = trim($_POST['celular'] ?? '');
            $paginaWeb = trim($_POST['pagina_web'] ?? '');
            // Si la web se escribe sin esquema, se asume https
            if ($paginaWeb !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $paginaWeb)) {
                $paginaWeb = 'https://' . $paginaWeb;
            }
            $cobranzaPersona = trim($_POST['cobranza_persona'] ?? '');
            $cobranzaCorreo = trim($_POST['cobranza_correo'] ?? '');
            $cobranzaCelular = trim($_POST['cobranza_celular'] ?? '');
            $pagosPersona = trim($_POST['pagos_persona'] ?? '');
            $pagosCorreo = trim($_POST['pagos_correo'] ?? '');
            $pagosCelular = trim($_POST['pagos_celular'] ?? '');
            $contactoInvalido = mb_strlen($personaContacto) > 120
                || ($correo !== '' && (mb_strlen($correo) > 120 || !filter_var($correo, FILTER_VALIDATE_EMAIL)))
                || ($celular !== '' && !preg_match('/^[0-9+()\s-]{6,20}$/', $celular))
                || ($paginaWeb !== '' && (mb_strlen($paginaWeb) > 200 || !filter_var($paginaWeb, FILTER_VALIDATE_URL)
                    || !in_array(strtolower((string)parse_url($paginaWeb, PHP_URL_SCHEME)), ['http', 'https'], true)));
            // Misma validación para los contactos de cobranza y de pagos
            foreach ([[$cobranzaPersona, $cobranzaCorreo, $cobranzaCelular], [$pagosPersona, $pagosCorreo, $pagosCelular]] as [$cp, $cc, $ct]) {
                if (mb_strlen($cp) > 120
                    || ($cc !== '' && (mb_strlen($cc) > 120 || !filter_var($cc, FILTER_VALIDATE_EMAIL)))
                    || ($ct !== '' && !preg_match('/^[0-9+()\s-]{6,20}$/', $ct))) {
                    $contactoInvalido = true;
                }
            }
            $mes = $_POST['mes'] ?? '';
            $certificadoValido = $cert === '' || in_array($cert, $CERTIFICADOS, true);
            if (!$certificadoValido && !$nuevo) {
                $s = $conexion->prepare("SELECT certificado FROM proveedores WHERE id=? LIMIT 1");
                $s->bind_param('i', $id);
                $s->execute();
                $certificadoActual = $s->get_result()->fetch_column();
                $certificadoValido = $certificadoActual !== false && $cert === $certificadoActual;
            }
            $ac = $_POST['acuerdo_seguridad'] ?? '';
            $dj = $_POST['ddjj'] ?? '';
            $fi = $_POST['filtros_aplicados'] ?? '';
            $stt = $_POST['status'] ?? '';
            $reg = $_POST['registrado_sistema'] ?? '';
            // Las altas exigen los datos identificadores; en ediciones se permiten vacíos por completar.
            if ($razon === '' || ($ruc === '' ? $nuevo : !preg_match('/^\d{11}$/', $ruc)) || $tipo === '' || mb_strlen($razon) > 200
                || mb_strlen($tipo) > 40 || mb_strlen($cert) > 60 || !$certificadoValido
                || ($banco !== '' && !in_array($banco, $BANCOS, true))
                || mb_strlen($numeroCuenta) > 30
                || ($cci !== '' && !preg_match('/^\d{20}$/', $cci))
                || ($banco2 !== '' && !in_array($banco2, $BANCOS, true)) || mb_strlen($numeroCuenta2) > 30 || ($cci2 !== '' && !preg_match('/^\d{20}$/', $cci2))
                || ($banco3 !== '' && !in_array($banco3, $BANCOS, true)) || mb_strlen($numeroCuenta3) > 30 || ($cci3 !== '' && !preg_match('/^\d{20}$/', $cci3))
                || ($bancoDetracciones !== '' && $bancoDetracciones !== $BANCO_DETRACCIONES)
                || mb_strlen($cuentaDetracciones) > 30
                || $contactoInvalido || $monedasInvalidas
                || !in_array($mes, $MESES, true) || ($nuevo && $mes === '')
                || !in_array($ac, $TRI, true) || !in_array($dj, $TRI, true)
                || !in_array($fi, $TRI, true) || !in_array($stt, $STATUS, true)
                || !in_array($reg, $SINO, true) || ($nuevo && $reg === '')) {
                $err = 'Revisa los datos: razón social y tipo son obligatorios; selecciona un certificado válido, verifica el RUC, los bancos y monedas, el CCI, el correo, celular y página web.';
            } elseif ($nuevo) {
                // INSERT de un proveedor nuevo (consulta preparada)
                $s = $conexion->prepare("INSERT INTO proveedores (razon_social,ruc,tipo,certificado,banco,numero_cuenta,cci,banco2,numero_cuenta2,cci2,banco3,numero_cuenta3,cci3,banco_detracciones,cuenta_detracciones,persona_contacto,correo,celular,pagina_web,cobranza_persona,cobranza_correo,cobranza_celular,pagos_persona,pagos_correo,pagos_celular,mes,acuerdo_seguridad,ddjj,filtros_aplicados,status,registrado_sistema,moneda_cuenta,moneda_cuenta2,moneda_cuenta3,moneda_detracciones) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $s->bind_param(str_repeat('s', 35), $razon, $ruc, $tipo, $cert, $banco, $numeroCuenta, $cci, $banco2, $numeroCuenta2, $cci2, $banco3, $numeroCuenta3, $cci3, $bancoDetracciones, $cuentaDetracciones, $personaContacto, $correo, $celular, $paginaWeb, $cobranzaPersona, $cobranzaCorreo, $cobranzaCelular, $pagosPersona, $pagosCorreo, $pagosCelular, $mes, $ac, $dj, $fi, $stt, $reg, $monedaCuenta, $monedaCuenta2, $monedaCuenta3, $monedaDetracciones);
                $s->execute();
                $ok = 'Proveedor agregado correctamente.';
            } else {
                // UPDATE completo del proveedor existente
                $s = $conexion->prepare("UPDATE proveedores SET razon_social=?,ruc=?,tipo=?,certificado=?,banco=?,numero_cuenta=?,cci=?,banco2=?,numero_cuenta2=?,cci2=?,banco3=?,numero_cuenta3=?,cci3=?,banco_detracciones=?,cuenta_detracciones=?,persona_contacto=?,correo=?,celular=?,pagina_web=?,cobranza_persona=?,cobranza_correo=?,cobranza_celular=?,pagos_persona=?,pagos_correo=?,pagos_celular=?,mes=?,acuerdo_seguridad=?,ddjj=?,filtros_aplicados=?,status=?,registrado_sistema=?,moneda_cuenta=?,moneda_cuenta2=?,moneda_cuenta3=?,moneda_detracciones=? WHERE id=?");
                $s->bind_param(str_repeat('s', 35) . 'i', $razon, $ruc, $tipo, $cert, $banco, $numeroCuenta, $cci, $banco2, $numeroCuenta2, $cci2, $banco3, $numeroCuenta3, $cci3, $bancoDetracciones, $cuentaDetracciones, $personaContacto, $correo, $celular, $paginaWeb, $cobranzaPersona, $cobranzaCorreo, $cobranzaCelular, $pagosPersona, $pagosCorreo, $pagosCelular, $mes, $ac, $dj, $fi, $stt, $reg, $monedaCuenta, $monedaCuenta2, $monedaCuenta3, $monedaDetracciones, $id);
                $s->execute();
                $ok = 'Proveedor actualizado correctamente.';
            }
        }
    } elseif ($accion === 'acuerdo') {
        // Cambio rápido de un solo campo; la lista blanca evita columnas/valores arbitrarios
        $campo = $_POST['campo'] ?? '';
        $permitidos = ['acuerdo_seguridad' => $TRI, 'ddjj' => $TRI, 'filtros_aplicados' => $TRI, 'registrado_sistema' => $SINO, 'status' => $STATUS];
        $valor = $_POST['valor'] ?? '';
        if (!$puedeEditar) {
            $err = 'No tienes permiso para realizar esta acción.';
        } elseif ($id <= 0 || !isset($permitidos[$campo]) || !in_array($valor, $permitidos[$campo], true)) {
            $err = 'Valor no válido.';
        } else {
            $s = $conexion->prepare("UPDATE proveedores SET `$campo`=? WHERE id=?");
            $s->bind_param('si', $valor, $id);
            $s->execute();
            $ok = 'Dato actualizado.';
        }
    } elseif ($accion === 'importar') {
        // Importación de Excel: solo admin, año válido y archivo .xlsx de hasta 10 MB
        $anioImp = (int)($_POST['anio'] ?? 0);
        $f = $_FILES['excel'] ?? null;
        if (!$esAdmin) {
            $err = 'Solo el administrador puede importar un Excel.';
        } elseif ($anioImp < 2000 || $anioImp > 2100) {
            $err = 'Año no válido.';
        } elseif (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 10000000
            || strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            $err = 'Selecciona un archivo Excel (.xlsx) de hasta 10 MB.';
        } else {
            try {
                // Lee y valida todo el Excel antes de tocar la base de datos
                require_once __DIR__ . '/excel_proveedores.php';
                $res = proveedores_desde_excel(file_get_contents($f['tmp_name']));
                if ($res['errores']) {
                    $err = 'No se importó nada. ' . implode(' · ', array_slice($res['errores'], 0, 5))
                        . (count($res['errores']) > 5 ? ' · (y ' . (count($res['errores']) - 5) . ' más)' : '');
                } else {
                    // Transacción: borra los proveedores del año y los reemplaza por los del Excel
                    $creado = $anioImp . '-01-01 00:00:00';
                    $conexion->begin_transaction();
                    try {
                        $d = $conexion->prepare("DELETE FROM proveedores WHERE YEAR(creado) = ?");
                        $d->bind_param('i', $anioImp);
                        $d->execute();
                        $s = $conexion->prepare("INSERT INTO proveedores (razon_social,ruc,tipo,certificado,mes,acuerdo_seguridad,ddjj,filtros_aplicados,status,registrado_sistema,creado) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                        foreach ($res['filas'] as $p) {
                            $s->bind_param('sssssssssss', $p['razon_social'], $p['ruc'], $p['tipo'], $p['certificado'], $p['mes'],
                                $p['acuerdo_seguridad'], $p['ddjj'], $p['filtros_aplicados'], $p['status'], $p['registrado_sistema'], $creado);
                            $s->execute();
                        }
                        $conexion->commit();
                        $_SESSION['anio_prov'] = $anioImp;
                        $ok = 'Excel importado: ' . count($res['filas']) . ' proveedores en ' . $anioImp . '.';
                    } catch (Throwable $ex) {
                        $conexion->rollback();
                        $err = 'No se pudo guardar la información; no se hicieron cambios.';
                    }
                }
            } catch (Throwable $ex) {
                $err = $ex->getMessage();
            }
        }
    } elseif ($accion === 'eliminar') {
        // Baja de un proveedor por id (requiere permiso 'eliminar')
        if (!$puedeEliminar) {
            $err = 'No tienes permiso para realizar esta acción.';
        } else {
            $s = $conexion->prepare("DELETE FROM proveedores WHERE id=?");
            $s->bind_param('i', $id);
            $s->execute();
            $ok = 'Proveedor eliminado.';
        }
    }
    // Guarda el mensaje y redirige conservando la búsqueda actual
    $_SESSION['flash'] = ['ok' => $ok, 'err' => $err];
    header('Location: proveedores.php' . (!empty($_SESSION['q_prov']) ? '?q=' . urlencode($_SESSION['q_prov']) : ''));
    exit;
}

// Recupera (y consume) el mensaje flash del POST anterior
$flash = $_SESSION['flash'] ?? ['ok' => '', 'err' => ''];
unset($_SESSION['flash']);
$ok = $flash['ok'];
$err = $flash['err'];

// Año seleccionado (GET o sesión) y lista de años disponibles para el selector
if (isset($_GET['anio']) && preg_match('/^\d{4}$/', $_GET['anio'])) {
    $_SESSION['anio_prov'] = (int)$_GET['anio'];
}
$anio = $_SESSION['anio_prov'] ?? (int)date('Y');
$anios = array_map('intval', array_column(
    $conexion->query("SELECT DISTINCT YEAR(creado) a FROM proveedores")->fetch_all(MYSQLI_ASSOC), 'a'));
$anios[] = (int)date('Y');
$anios[] = $anio;
$anios = array_unique($anios);
rsort($anios);
// Consulta de los proveedores del año y filtros aplicados al dashboard y al listado
$st = $conexion->prepare("SELECT * FROM proveedores WHERE YEAR(creado) = ? ORDER BY id");
$st->bind_param('i', $anio);
$st->execute();
$filasAnio = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$tiposDisponibles = array_values(array_unique(array_filter(array_column($filasAnio, 'tipo'))));
sort($tiposDisponibles, SORT_NATURAL | SORT_FLAG_CASE);
$buscar = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$filtroMes = (string)($_GET['mes'] ?? '');
$filtroTipo = mb_substr(trim((string)($_GET['tipo'] ?? '')), 0, 40);
$filtroEstado = (string)($_GET['estado'] ?? '');
$filtroAtencion = (string)($_GET['atencion'] ?? '') === '1';
$filtroDocumento = (string)($_GET['documento'] ?? '');
if (!in_array($filtroMes, $MESES, true)) $filtroMes = '';
if (!in_array($filtroTipo, $tiposDisponibles, true)) $filtroTipo = '';
if (!in_array($filtroEstado, $STATUS, true)) $filtroEstado = '';
if (!in_array($filtroDocumento, ['acuerdo_seguridad', 'ddjj', 'filtros_aplicados', 'registrado_sistema'], true)) $filtroDocumento = '';
if ($buscar !== '' && mb_strlen($buscar) > 100) $buscar = mb_substr($buscar, 0, 100);
$_SESSION['q_prov'] = $buscar;
$filas = array_values(array_filter($filasAnio, function ($p) use ($filtroMes, $filtroTipo, $filtroEstado, $buscar, $filtroAtencion, $filtroDocumento) {
    if ($filtroMes !== '' && $p['mes'] !== $filtroMes) return false;
    if ($filtroTipo !== '' && $p['tipo'] !== $filtroTipo) return false;
    if ($filtroEstado !== '' && $p['status'] !== $filtroEstado) return false;
    if ($filtroDocumento !== '') {
        $valoresCumplidos = $filtroDocumento === 'registrado_sistema' ? ['SI'] : ['SI', 'NO APLICA'];
        if (!in_array($p[$filtroDocumento], $valoresCumplidos, true)) return false;
    }
    if ($filtroAtencion && $p['status'] === 'HOMOLOGADO'
        && in_array($p['acuerdo_seguridad'], ['SI', 'NO APLICA'], true)
        && in_array($p['ddjj'], ['SI', 'NO APLICA'], true)
        && in_array($p['filtros_aplicados'], ['SI', 'NO APLICA'], true)
        && $p['registrado_sistema'] === 'SI') return false;
    if ($buscar !== '') {
        $busqueda = mb_strtolower($buscar);
        $contenido = mb_strtolower($p['razon_social'] . ' ' . $p['ruc'] . ' ' . $p['tipo']);
        if (mb_strpos($contenido, $busqueda) === false) return false;
    }
    return true;
}));
$total = count($filas);
$homologados = count(array_filter($filas, fn($p) => $p['status'] === 'HOMOLOGADO'));
$pendientes = $total - $homologados;
$porcentaje = $total ? (int)round($homologados * 100 / $total) : 0;
$visibles = $filas;
$camposDocumentales = [
    'acuerdo_seguridad' => 'Acuerdo de seguridad / Safety agreement',
    'ddjj' => 'DDJJ / Sworn declaration',
    'filtros_aplicados' => 'Filtros aplicados / Screening completed',
    'registrado_sistema' => 'Registro en sistema / System registration',
];
$documentacion = [];
foreach ($camposDocumentales as $campo => $etiqueta) {
    $valoresCumplidos = $campo === 'registrado_sistema' ? ['SI'] : ['SI', 'NO APLICA'];
    $cumplidos = count(array_filter($filas, fn($p) => in_array($p[$campo], $valoresCumplidos, true)));
    $documentacion[] = [
        'campo' => $campo,
        'etiqueta' => $etiqueta,
        'porcentaje' => $total ? (int)round($cumplidos * 100 / $total) : 0,
    ];
}
$tipos = array_count_values(array_column($filas, 'tipo'));
arsort($tipos, SORT_NUMERIC);
$maxTipo = max(array_values($tipos) ?: [1]);
$evolucion = array_fill_keys(array_slice($MESES, 1), 0);
foreach ($filas as $p) {
    if (isset($evolucion[$p['mes']])) $evolucion[$p['mes']]++;
}
$maxMes = max(array_values($evolucion) ?: [1]);
$atencion = array_values(array_filter($filas, function ($p) {
    return $p['status'] !== 'HOMOLOGADO'
        || !in_array($p['acuerdo_seguridad'], ['SI', 'NO APLICA'], true)
        || !in_array($p['ddjj'], ['SI', 'NO APLICA'], true)
        || !in_array($p['filtros_aplicados'], ['SI', 'NO APLICA'], true)
        || $p['registrado_sistema'] !== 'SI';
}));
$incompletos = count($atencion);
$hayFiltros = $filtroMes !== '' || $filtroTipo !== '' || $filtroEstado !== '' || $buscar !== '' || $filtroAtencion || $filtroDocumento !== '';
// Fecha mostrada y bandera para mostrar la columna de acciones
$fecha = date('d/m/Y');
$puedeModificar = $puedeEditar || $puedeEliminar;

function enlaceProveedoresDashboard(int $anio, array $cambios = []): string
{
    $params = $_GET;
    $params['anio'] = $anio;
    foreach ($cambios as $clave => $valor) {
        if ($valor === '' || $valor === null) {
            unset($params[$clave]);
        } else {
            $params[$clave] = $valor;
        }
    }
    return 'proveedores.php?' . http_build_query($params) . '#listado-proveedores';
}

// Devuelve la clase CSS (badge) según el valor
function clase($v) {
    return match ($v) {
        'SI' => 'b-si', 'NO' => 'b-no', 'NO APLICA' => 'b-na',
        'HOMOLOGADO' => 'b-hom', 'PENDIENTE' => 'b-pen', default => ''
    };
}
function etiquetaProveedor($valor) {
    return $valor === 'NO APLICA' ? 'N/A' : $valor;
}
// Imprime las <option> de un select marcando la seleccionada
function opciones($filas, $sel = '') {
    foreach ($filas as $o) {
        $etiqueta = $o === '' ? 'Por completar' : etiquetaProveedor($o);
        echo '<option value="' . e($o) . '"' . ($o === $sel ? ' selected' : '') . '>' . e($etiqueta) . '</option>';
    }
}

// Imprime una celda: select con envío automático si se puede editar; si no, solo texto
function celdaSelect($etiqueta, $campo, $opts, $p, $editable) {
    echo '<td data-label="' . e($etiqueta) . '" class="' . clase($p[$campo]) . '">';
    if ($editable) {
        echo '<form method="POST" class="form-inline">'
           . '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
           . '<input type="hidden" name="accion" value="acuerdo">'
           . '<input type="hidden" name="campo" value="' . e($campo) . '">'
           . '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
           . '<select name="valor" class="select-celda" aria-label="' . e($etiqueta) . '" onchange="this.form.submit()">';
        opciones($opts, $p[$campo]);
        echo '</select></form>';
    } else {
        echo e(etiquetaProveedor($p[$campo]));
    }
    echo '</td>';
}

// Cabecera común de la página (menú, estilos)
require __DIR__ . '/layout_inicio.php';
?>

<?php /* Dashboard de homologación */ ?>
<section id="dashboard-proveedores" class="prov-dashboard">
<div class="prov-cabecera">
    <div class="prov-identidad">
        <img class="prov-logo" src="../logo/SBC_TRANSPORT.jpg" alt="SMART Transporte de Carga Pesada">
        <div>
            <p class="prov-kicker">Proveedores / Suppliers</p>
            <h1>Dashboard de homologación <?= (int)$anio ?> <span>/ Supplier approval</span></h1>
            <p class="subtitulo">Control interno y seguimiento del proceso · Updated <?= e($fecha) ?></p>
        </div>
    </div>
    <a class="btn-sec prov-enlace-listado" href="#listado-proveedores">Ver listado / View list</a>
</div>

<?php /* Alertas de éxito o error */ ?>
<?php if ($ok): ?><div class="alerta ok"><?= e($ok) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alerta err"><?= e($err) ?></div><?php endif; ?>

<form method="GET" class="prov-filtros" role="search">
    <label>Año / Year
        <select name="anio" onchange="this.form.submit()">
            <?php foreach ($anios as $a): ?>
                <option value="<?= $a ?>"<?= $a === $anio ? ' selected' : '' ?>><?= $a ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Mes / Month
        <select name="mes">
            <option value="">Todos / All</option>
            <?php foreach (array_slice($MESES, 1) as $mes): ?><option value="<?= e($mes) ?>"<?= $filtroMes === $mes ? ' selected' : '' ?>><?= e($mes) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label>Tipo / Type
        <select name="tipo">
            <option value="">Todos / All</option>
            <?php foreach ($tiposDisponibles as $tipo): ?><option value="<?= e($tipo) ?>"<?= $filtroTipo === $tipo ? ' selected' : '' ?>><?= e($tipo) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label>Estado / Status
        <select name="estado">
            <option value="">Todos / All</option>
            <?php foreach ($STATUS as $estado): ?><option value="<?= e($estado) ?>"<?= $filtroEstado === $estado ? ' selected' : '' ?>><?= e($estado) ?></option><?php endforeach; ?>
        </select>
    </label>
    <label class="prov-filtro-busqueda">Buscar / Search
        <input type="search" name="q" value="<?= e($buscar) ?>" maxlength="100" placeholder="Razón social, RUC o tipo">
    </label>
    <button type="submit">Actualizar / Update</button>
    <?php if ($hayFiltros): ?><a class="btn btn-sec" href="proveedores.php?anio=<?= (int)$anio ?>">Limpiar / Clear</a><?php endif; ?>
</form>

<?php if ($hayFiltros): ?>
<div class="prov-filtro-activo">
    <span>Resultados filtrados / Filtered results: <strong><?= $total ?></strong></span>
    <a href="proveedores.php?anio=<?= (int)$anio ?>">Quitar filtros / Clear filters</a>
</div>
<?php endif; ?>

<div class="prov-kpis">
    <a class="prov-kpi" href="<?= e(enlaceProveedoresDashboard($anio, ['mes' => '', 'tipo' => '', 'estado' => '', 'q' => '', 'atencion' => '', 'documento' => ''])) ?>" aria-label="Mostrar todos los proveedores">
        <span class="prov-kpi-icono">≡</span>
        <div><small>Total de proveedores / Suppliers</small><strong><?= $total ?></strong></div>
    </a>
    <a class="prov-kpi prov-kpi-verde" href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => 'HOMOLOGADO', 'atencion' => '', 'documento' => ''])) ?>" aria-label="Mostrar proveedores homologados">
        <span class="prov-kpi-icono">✓</span>
        <div><small>Homologados / Approved</small><strong><?= $homologados ?></strong></div>
    </a>
    <a class="prov-kpi prov-kpi-amarillo" href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => 'PENDIENTE', 'atencion' => '', 'documento' => ''])) ?>" aria-label="Mostrar proveedores pendientes">
        <span class="prov-kpi-icono">◷</span>
        <div><small>Pendientes / Pending</small><strong><?= $pendientes ?></strong></div>
    </a>
    <a class="prov-kpi prov-kpi-azul" href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => 'HOMOLOGADO', 'atencion' => '', 'documento' => ''])) ?>" aria-label="Mostrar proveedores incluidos en el avance">
        <span class="prov-kpi-icono">%</span>
        <div><small>Avance / Progress</small><strong><?= $porcentaje ?>%</strong></div>
    </a>
    <a class="prov-kpi prov-kpi-rojo" href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => '', 'atencion' => '1', 'documento' => ''])) ?>" aria-label="Mostrar proveedores que requieren atención">
        <span class="prov-kpi-icono">!</span>
        <div><small>Requieren atención / Attention</small><strong><?= $incompletos ?></strong></div>
    </a>
</div>

<div class="prov-graficos">
    <article class="prov-panel prov-panel-estado">
        <h2><span>◉</span> Estado de homologación / Approval status</h2>
        <?php $pendientePorcentaje = $total ? 100 - $porcentaje : 0; ?>
        <div class="prov-dona-wrap">
            <div class="prov-dona<?= $total ? '' : ' sin-datos' ?>" style="--homologados: <?= $porcentaje ?>; --pendientes: <?= $pendientePorcentaje ?>">
                <div><strong><?= $total ?></strong><span>Proveedores<br>Suppliers</span></div>
            </div>
            <div class="prov-leyenda">
                <a href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => 'HOMOLOGADO', 'atencion' => '', 'documento' => ''])) ?>"><i class="homologado"></i>Homologados / Approved <strong><?= $homologados ?> (<?= $porcentaje ?>%)</strong></a>
                <a href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => 'PENDIENTE', 'atencion' => '', 'documento' => ''])) ?>"><i class="pendiente"></i>Pendientes / Pending <strong><?= $pendientes ?> (<?= $pendientePorcentaje ?>%)</strong></a>
            </div>
        </div>
    </article>
    <article class="prov-panel">
        <h2><span>▰</span> Proveedores por tipo / Suppliers by type</h2>
        <div class="prov-barras">
            <?php if (!$tipos): ?><p class="prov-vacio">Sin datos / No data</p><?php endif; ?>
            <?php foreach ($tipos as $tipo => $cantidad): ?>
                <a class="prov-barra-grafico" href="<?= e(enlaceProveedoresDashboard($anio, ['tipo' => $tipo, 'estado' => '', 'atencion' => '', 'documento' => ''])) ?>">
                    <span><?= e($tipo ?: 'SIN TIPO / NO TYPE') ?></span>
                    <div><i style="width: <?= (int)round($cantidad * 100 / $maxTipo) ?>%"></i></div>
                    <strong><?= $cantidad ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
    </article>
    <article class="prov-panel">
        <h2><span>▣</span> Cumplimiento documental / Documentation</h2>
        <div class="prov-progreso-lista">
            <?php foreach ($documentacion as $item): ?>
                <a href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => '', 'atencion' => '', 'documento' => $item['campo']])) ?>">
                    <span><?= e($item['etiqueta']) ?></span>
                    <div class="prov-progreso"><i style="width: <?= $item['porcentaje'] ?>%"></i></div>
                    <strong><?= $item['porcentaje'] ?>%</strong>
                </a>
            <?php endforeach; ?>
        </div>
    </article>
    <article class="prov-panel prov-panel-evolucion">
        <h2><span>▥</span> Evolución mensual / Monthly trend</h2>
        <div class="prov-columnas">
            <?php foreach ($evolucion as $mes => $cantidad): ?>
                <a class="prov-columna" href="<?= e(enlaceProveedoresDashboard($anio, ['mes' => $mes, 'estado' => '', 'atencion' => '', 'documento' => ''])) ?>" aria-label="Mostrar proveedores del mes <?= e($mes) ?>">
                    <span><?= $cantidad ?></span>
                    <div><i style="height: <?= $maxMes ? max(3, (int)round($cantidad * 100 / $maxMes)) : 3 ?>%"></i></div>
                    <small><?= e($mes) ?></small>
                </a>
            <?php endforeach; ?>
        </div>
    </article>
</div>

<article class="prov-panel prov-atencion">
    <div class="prov-atencion-cabecera">
        <h2><span>!</span> Proveedores que requieren atención / Suppliers requiring attention</h2>
        <strong><?= $incompletos ?> pendiente<?= $incompletos === 1 ? '' : 's' ?></strong>
    </div>
    <?php if (!$atencion): ?>
        <p class="prov-vacio prov-vacio-ok">Todo completo / Everything complete</p>
    <?php else: ?>
        <div class="tabla-scroll">
            <table>
                <thead><tr><th>N°</th><th>Proveedor / Supplier</th><th>Tipo / Type</th><th>Observación / Issue</th><th>Estado / Status</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($atencion, 0, 5) as $i => $p):
                    $faltantes = [];
                    if ($p['acuerdo_seguridad'] !== 'SI' && $p['acuerdo_seguridad'] !== 'NO APLICA') $faltantes[] = 'acuerdo';
                    if ($p['ddjj'] !== 'SI' && $p['ddjj'] !== 'NO APLICA') $faltantes[] = 'DDJJ';
                    if ($p['filtros_aplicados'] !== 'SI' && $p['filtros_aplicados'] !== 'NO APLICA') $faltantes[] = 'filtros';
                    if ($p['registrado_sistema'] !== 'SI') $faltantes[] = 'registro';
                    $observacion = $faltantes ? 'Falta / Missing: ' . implode(', ', $faltantes) : 'Homologación pendiente / Pending approval';
                ?>
                    <tr>
                        <td><?= $i + 1 ?></td><td><?= e($p['razon_social']) ?></td><td><?= e($p['tipo']) ?></td>
                        <td><span class="prov-observacion"><?= e($observacion) ?></span></td>
                        <td><span class="prov-estado <?= $p['status'] === 'HOMOLOGADO' ? 'ok' : '' ?>"><?= e($p['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($incompletos > 5): ?><a class="prov-ver-todos" href="<?= e(enlaceProveedoresDashboard($anio, ['estado' => '', 'atencion' => '1', 'documento' => ''])) ?>">Ver todos / View all (<?= $incompletos ?>)</a><?php endif; ?>
    <?php endif; ?>
</article>
</section>

<?php /* Tabla de proveedores: encabezados, mensaje de vacío y una fila por proveedor */ ?>
<div id="listado-proveedores" class="card prov-listado">
<div class="prov-listado-cabecera">
    <div><p class="prov-kicker">Gestión / Management</p><h2>Listado de proveedores / Supplier list</h2></div>
    <?php if ($puedeCrear): ?><button type="button" id="btn-nuevo">+ Agregar proveedor / Add supplier</button><?php endif; ?>
</div>
<div class="tabla-scroll tabla-scroll-proveedores" id="scroll-tabla" role="region" aria-label="Listado de proveedores" tabindex="0">
    <table class="tabla-prov">
        <tr>
            <th>N°</th><th>Razón social</th><th>RUC</th><th>Tipo</th><th>Certificado</th><th>Mes</th>
            <th>Acuerdo de seguridad</th><th>DDJJ</th><th>Filtros aplicados</th><th>Status</th><th>Registrado en el sistema</th>
            <th>Acciones</th>
        </tr>
        <?php if (!$visibles): ?>
            <tr><td colspan="12"><?= $buscar             !== '' ? 'Sin resultados para «' . e($buscar) . '».' : 'No hay proveedores registrados en ' . (int)$anio . '.' ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($visibles as $i => $p): ?>
                    <tr>
            <td data-label="N°"><?= $i + 1 ?></td>
            <td data-label="Razón social"><?= e($p['razon_social']) ?></td>
            <td data-label="RUC"><?= e($p['ruc'] !== '' ? $p['ruc'] : 'Por completar') ?></td>
            <td data-label="Tipo"><?= e($p['tipo']) ?></td>
            <td data-label="Certificado"><?= e($p['certificado'] !== '' ? $p['certificado'] : 'Por completar') ?></td>
            <td data-label="Mes"><?= e($p['mes'] !== '' ? $p['mes'] : 'Por completar') ?></td>
            <?php celdaSelect('Acuerdo de seguridad', 'acuerdo_seguridad', $TRI, $p, $puedeEditar); ?>
            <?php celdaSelect('DDJJ', 'ddjj', $TRI, $p, $puedeEditar); ?>
            <?php celdaSelect('Filtros aplicados', 'filtros_aplicados', $TRI, $p, $puedeEditar); ?>
            <?php celdaSelect('Status', 'status', $STATUS, $p, $puedeEditar); ?>
            <?php celdaSelect('Registrado en el sistema', 'registrado_sistema', $SINO, $p, $puedeEditar); ?>
            <td data-label="Acciones" class="celda-acciones">
                <div class="prov-acciones">
                <button type="button" class="prov-accion prov-accion-ver btn-ver-proveedor" data-p="<?= e(json_encode($p, JSON_UNESCAPED_UNICODE)) ?>" aria-label="Ver proveedor <?= e($p['razon_social']) ?>" title="Ver / View">
                    <svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/>
                    </svg>
                </button>
                <?php if ($puedeEditar): ?>
                <button type="button" class="prov-accion prov-accion-editar btn-editar" data-p="<?= e(json_encode($p, JSON_UNESCAPED_UNICODE)) ?>" aria-label="Editar proveedor <?= e($p['razon_social']) ?>" title="Editar / Edit">
                    <svg aria-hidden="true" focusable="false" width="17" height="17" viewBox="0 0 24 24" fill="none">
                        <path d="m14.7 5.3 4 4M4 20l4.2-1 11-11a2.8 2.8 0 0 0-4-4l-11 11L4 20Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <?php endif; ?>
                <?php if ($puedeEliminar): ?>
                <form method="POST" class="prov-accion-form form-inline" onsubmit="return confirm('¿Eliminar este proveedor?');">
                    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                    <input type="hidden" name="accion" value="eliminar">
                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                    <button type="submit" class="prov-accion prov-accion-eliminar" aria-label="Eliminar proveedor <?= e($p['razon_social']) ?>" title="Eliminar / Delete">
                        <svg aria-hidden="true" focusable="false" width="17" height="17" viewBox="0 0 24 24" fill="none">
                            <path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </button>
                </form>
                <?php endif; ?>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>
</div>

<script>
    (() => {
        const contenedor = document.getElementById("scroll-tabla");
        const tabla = contenedor.querySelector(".tabla-prov");
        const cabecera = tabla.querySelector("tr");
        const filas = Array.from(tabla.querySelectorAll("tr"))
            .filter((fila) => fila.querySelector("td[data-label='RUC']"));

        const actualizarAltura = () => {
            if (!window.matchMedia("(min-width: 801px)").matches) {
                contenedor.style.removeProperty("--altura-tabla-proveedores");
                return;
            }
            const alturas = filas.filter((fila) => !fila.hidden)
                .map((fila) => fila.getBoundingClientRect().height);
            if (alturas.length <= 12) {
                contenedor.style.removeProperty("--altura-tabla-proveedores");
                return;
            }
            // Una fila adicional permite ver 11 completas incluso durante el desplazamiento.
            let suma = alturas.slice(0, 12).reduce((total, altura) => total + altura, 0);
            let mayor = suma;
            for (let i = 12; i < alturas.length; i++) {
                suma += alturas[i] - alturas[i - 12];
                mayor = Math.max(mayor, suma);
            }
            const altura = Math.ceil(cabecera.getBoundingClientRect().height + mayor + 20);
            contenedor.style.setProperty("--altura-tabla-proveedores", altura + "px");
        };
        window.addEventListener("resize", actualizarAltura);
        const observador = new MutationObserver(actualizarAltura);
        filas.forEach((fila) => observador.observe(fila, { attributes: true, attributeFilter: ["hidden"] }));
        if (window.ResizeObserver) {
            const observadorTamano = new ResizeObserver(actualizarAltura);
            observadorTamano.observe(tabla);
            filas.forEach((fila) => observadorTamano.observe(fila));
        }
        actualizarAltura();
    })();
</script>

<?php /* Modal de alta/edición (solo con permiso de crear o editar) */ ?>
<?php if ($puedeCrear || $puedeEditar): ?>
<dialog id="modal-prov">
    <header class="vista-prov-cabecera">
        <div>
            <p class="vista-prov-etiqueta">Gestión de proveedores</p>
            <h2 id="m_titulo">Proveedor</h2>
        </div>
        <span class="vista-prov-estado">Formulario</span>
    </header>
    <form method="POST">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="accion" value="guardar">
        <input type="hidden" name="id" id="f_id" value="0">
        <div class="form-prov-secciones">
            <div class="form-prov-columna">
            <section class="form-prov-seccion">
                <h3>Identificación del proveedor</h3>
                <div class="form-prov-grid">
                    <div class="form-grupo form-prov-ancho"><label for="f_razon_social">Razón social</label><input type="text" name="razon_social" id="f_razon_social" maxlength="200" required></div>
                    <div class="form-grupo"><label for="f_ruc">RUC</label><input type="text" name="ruc" id="f_ruc" inputmode="numeric" pattern="\d{11}" maxlength="11" title="11 dígitos"></div>
                    <div class="form-grupo"><label for="f_tipo">Tipo</label><input type="text" name="tipo" id="f_tipo" list="tipos" maxlength="40" required>
                        <datalist id="tipos"><option value="TRANSPORTE"><option value="RESGUARDO"></datalist></div>
                    <div class="form-grupo"><label for="f_certificado">Certificado</label><select name="certificado" id="f_certificado"><?php opciones(array_merge([''], $CERTIFICADOS)); ?></select></div>
                </div>
            </section>
            <section class="form-prov-seccion">
                <h3>Contacto</h3>
                <div class="form-prov-grid">
                    <div class="form-grupo form-prov-ancho"><label for="f_persona_contacto">Persona de contacto</label><input type="text" name="persona_contacto" id="f_persona_contacto" maxlength="120"></div>
                    <div class="form-grupo"><label for="f_correo">Correo electrónico</label><input type="email" name="correo" id="f_correo" maxlength="120"></div>
                    <div class="form-grupo"><label for="f_celular">Número de celular</label><input type="tel" name="celular" id="f_celular" maxlength="20" pattern="[0-9+()\s\-]{6,20}" title="Solo números, espacios, + ( ) -"></div>
                    <div class="form-grupo form-prov-ancho"><label for="f_pagina_web">Página web</label><input type="text" name="pagina_web" id="f_pagina_web" maxlength="200" placeholder="https://www.ejemplo.com"></div>
                </div>
            </section>
            <section class="form-prov-seccion">
                <h3>Contacto de cobranza</h3>
                <div class="form-prov-grid">
                    <div class="form-grupo form-prov-ancho"><label for="f_cobranza_persona">Persona de contacto</label><input type="text" name="cobranza_persona" id="f_cobranza_persona" maxlength="120"></div>
                    <div class="form-grupo"><label for="f_cobranza_correo">Correo electrónico</label><input type="email" name="cobranza_correo" id="f_cobranza_correo" maxlength="120"></div>
                    <div class="form-grupo"><label for="f_cobranza_celular">Número de celular</label><input type="tel" name="cobranza_celular" id="f_cobranza_celular" maxlength="20" pattern="[0-9+()\s\-]{6,20}" title="Solo números, espacios, + ( ) -"></div>
                </div>
            </section>
            <section class="form-prov-seccion">
                <h3>Contacto de pagos</h3>
                <div class="form-prov-grid">
                    <div class="form-grupo form-prov-ancho"><label for="f_pagos_persona">Persona de contacto</label><input type="text" name="pagos_persona" id="f_pagos_persona" maxlength="120"></div>
                    <div class="form-grupo"><label for="f_pagos_correo">Correo electrónico</label><input type="email" name="pagos_correo" id="f_pagos_correo" maxlength="120"></div>
                    <div class="form-grupo"><label for="f_pagos_celular">Número de celular</label><input type="tel" name="pagos_celular" id="f_pagos_celular" maxlength="20" pattern="[0-9+()\s\-]{6,20}" title="Solo números, espacios, + ( ) -"></div>
                </div>
            </section>
            <section class="form-prov-seccion">
                <h3>Cuenta de detracciones</h3>
                <div class="form-prov-grid">
                    <div class="form-grupo"><label for="f_banco_detracciones">Banco de la Nación</label><select name="banco_detracciones" id="f_banco_detracciones"><option value="">— Seleccionar —</option><option value="<?= e($BANCO_DETRACCIONES) ?>"><?= e($BANCO_DETRACCIONES) ?></option></select></div>
                    <div class="form-grupo"><label for="f_cuenta_detracciones">Número de cuenta de detracciones</label><input type="text" name="cuenta_detracciones" id="f_cuenta_detracciones" maxlength="30"></div>
                    <div class="form-grupo form-moneda" role="group" aria-label="Moneda de la cuenta de detracciones">
                        <label><input type="checkbox" name="monedas_detracciones[]" value="PEN" id="f_monedas_detracciones_pen"> S/. Soles</label>
                    </div>
                </div>
            </section>
            </div>
            <div class="form-prov-columna">
            <section class="form-prov-seccion">
                <h3>Información bancaria</h3>
                <div class="form-prov-grid">
                    <h4 class="form-prov-subtitulo">Banco principal</h4>
                    <div class="form-grupo form-prov-ancho"><label for="f_banco">Banco</label><select name="banco" id="f_banco"><option value="">— Seleccionar —</option><?php opciones($BANCOS); ?></select></div>
                    <div class="form-grupo"><label for="f_numero_cuenta">Número de cuenta</label><input type="text" name="numero_cuenta" id="f_numero_cuenta" maxlength="30"></div>
                    <div class="form-grupo"><label for="f_cci">CCI</label><input type="text" name="cci" id="f_cci" inputmode="numeric" pattern="\d{20}" maxlength="20" title="20 dígitos"></div>
                    <div class="form-grupo form-moneda" role="group" aria-label="Moneda de la cuenta principal">
                        <label><input type="checkbox" name="monedas_cuenta[]" value="USD" id="f_monedas_cuenta_usd"> $ Dólares</label>
                        <label><input type="checkbox" name="monedas_cuenta[]" value="PEN" id="f_monedas_cuenta_pen"> S/. Soles</label>
                    </div>
                    <h4 class="form-prov-subtitulo">Banco adicional 1</h4>
                    <div class="form-grupo form-prov-ancho"><label for="f_banco2">Banco</label><select name="banco2" id="f_banco2"><option value="">— Seleccionar —</option><?php opciones($BANCOS); ?></select></div>
                    <div class="form-grupo"><label for="f_numero_cuenta2">Número de cuenta</label><input type="text" name="numero_cuenta2" id="f_numero_cuenta2" maxlength="30"></div>
                    <div class="form-grupo"><label for="f_cci2">CCI</label><input type="text" name="cci2" id="f_cci2" inputmode="numeric" pattern="\d{20}" maxlength="20" title="20 dígitos"></div>
                    <div class="form-grupo form-moneda" role="group" aria-label="Moneda de la cuenta adicional 1">
                        <label><input type="checkbox" name="monedas_cuenta2[]" value="USD" id="f_monedas_cuenta2_usd"> $ Dólares</label>
                        <label><input type="checkbox" name="monedas_cuenta2[]" value="PEN" id="f_monedas_cuenta2_pen"> S/. Soles</label>
                    </div>
                    <h4 class="form-prov-subtitulo">Banco adicional 2</h4>
                    <div class="form-grupo form-prov-ancho"><label for="f_banco3">Banco</label><select name="banco3" id="f_banco3"><option value="">— Seleccionar —</option><?php opciones($BANCOS); ?></select></div>
                    <div class="form-grupo"><label for="f_numero_cuenta3">Número de cuenta</label><input type="text" name="numero_cuenta3" id="f_numero_cuenta3" maxlength="30"></div>
                    <div class="form-grupo"><label for="f_cci3">CCI</label><input type="text" name="cci3" id="f_cci3" inputmode="numeric" pattern="\d{20}" maxlength="20" title="20 dígitos"></div>
                    <div class="form-grupo form-moneda" role="group" aria-label="Moneda de la cuenta adicional 2">
                        <label><input type="checkbox" name="monedas_cuenta3[]" value="USD" id="f_monedas_cuenta3_usd"> $ Dólares</label>
                        <label><input type="checkbox" name="monedas_cuenta3[]" value="PEN" id="f_monedas_cuenta3_pen"> S/. Soles</label>
                    </div>
                </div>
            </section>
            <section class="form-prov-seccion">
                <h3>Homologación</h3>
                <div class="form-prov-grid">
                    <div class="form-grupo"><label for="f_mes">Mes</label><select name="mes" id="f_mes"><?php opciones($MESES); ?></select></div>
                    <div class="form-grupo"><label for="f_acuerdo_seguridad">Acuerdo de seguridad</label><select name="acuerdo_seguridad" id="f_acuerdo_seguridad"><?php opciones($TRI); ?></select></div>
                    <div class="form-grupo"><label for="f_ddjj">DDJJ</label><select name="ddjj" id="f_ddjj"><?php opciones($TRI); ?></select></div>
                    <div class="form-grupo"><label for="f_filtros_aplicados">Filtros aplicados</label><select name="filtros_aplicados" id="f_filtros_aplicados"><?php opciones($TRI); ?></select></div>
                    <div class="form-grupo"><label for="f_status">Status</label><select name="status" id="f_status"><?php opciones($STATUS); ?></select></div>
                    <div class="form-grupo"><label for="f_registrado_sistema">Registrado en el sistema</label><select name="registrado_sistema" id="f_registrado_sistema"><?php opciones($SINO); ?></select></div>
                </div>
            </section>
            </div>
        </div>
        <div class="modal-acciones">
            <button type="button" class="btn-sec" id="f_cancelar">Cancelar</button>
            <button type="submit">Guardar</button>
        </div>
    </form>
</dialog>
<script>
    // Control del modal: abrir() lo rellena con el proveedor (editar) o con valores por defecto (nuevo)
    const modal = document.getElementById("modal-prov");
    const mesActual = <?= json_encode($MESES[(int)date('n')], JSON_UNESCAPED_UNICODE) ?>;
    const campos = ["razon_social","ruc","tipo","certificado","banco","numero_cuenta","cci","banco2","numero_cuenta2","cci2","banco3","numero_cuenta3","cci3","banco_detracciones","cuenta_detracciones","persona_contacto","correo","celular","pagina_web","cobranza_persona","cobranza_correo","cobranza_celular","pagos_persona","pagos_correo","pagos_celular","mes","acuerdo_seguridad","ddjj","filtros_aplicados","status","registrado_sistema"];
    const camposMoneda = {
        moneda_cuenta: "monedas_cuenta",
        moneda_cuenta2: "monedas_cuenta2",
        moneda_cuenta3: "monedas_cuenta3",
        moneda_detracciones: "monedas_detracciones",
    };
    const monedasPorCampo = {
        moneda_cuenta: ["USD", "PEN"],
        moneda_cuenta2: ["USD", "PEN"],
        moneda_cuenta3: ["USD", "PEN"],
        moneda_detracciones: ["PEN"],
    };
    function abrir(p) {
        document.getElementById("m_titulo").textContent = p ? "Editar proveedor" : "Agregar proveedor";
        document.getElementById("f_id").value = p ? p.id : 0;
        document.getElementById("f_ruc").required = !p;
        const certificado = document.getElementById("f_certificado");
        certificado.querySelectorAll("option[data-legacy]").forEach((opcion) => opcion.remove());
        if (p && p.certificado && !Array.from(certificado.options).some((opcion) => opcion.value === p.certificado)) {
            const opcion = document.createElement("option");
            opcion.value = p.certificado;
            opcion.textContent = p.certificado + " (valor anterior)";
            opcion.dataset.legacy = "true";
            certificado.append(opcion);
        }
        campos.forEach((c) => {
            const el = document.getElementById("f_" + c);
            el.value = p ? p[c] : (c === "tipo" ? "TRANSPORTE" : (el.tagName === "SELECT" ? (c === "status" ? "PENDIENTE" : (c === "mes" ? mesActual : (c === "banco" || c === "banco2" || c === "banco3" || c === "banco_detracciones" ? "" : "NO"))) : ""));
        });
        Object.entries(camposMoneda).forEach(([campo, grupo]) => {
            const seleccionadas = p ? (p[campo] || "").split(",") : [];
            const cuentaDetraccionesRegistrada = p && (p.banco_detracciones || p.cuenta_detracciones);
            const marcadas = campo === "moneda_detracciones" && (seleccionadas.length || cuentaDetraccionesRegistrada) ? ["PEN"] : seleccionadas;
            monedasPorCampo[campo].forEach((moneda) => {
                document.getElementById("f_" + grupo + "_" + moneda.toLowerCase()).checked = marcadas.includes(moneda);
            });
        });
        modal.showModal();
    }
    // Enlaza los botones Editar, Agregar y Cancelar
    document.querySelectorAll(".btn-editar").forEach((b) => b.addEventListener("click", () => abrir(JSON.parse(b.dataset.p))));
    const nuevo = document.getElementById("btn-nuevo");
    if (nuevo) nuevo.addEventListener("click", () => abrir(null));
    document.getElementById("f_cancelar").addEventListener("click", () => modal.close());
</script>
<?php endif; ?>
<dialog id="modal-ver-prov">
    <header class="vista-prov-cabecera">
        <div>
            <p class="vista-prov-etiqueta">Ficha del proveedor</p>
            <h2 id="titulo-ver-prov">Datos del proveedor</h2>
        </div>
        <span id="estado-ver-prov" class="vista-prov-estado"></span>
    </header>
    <div id="datos-ver-prov" class="vista-prov-secciones"></div>
    <div class="modal-acciones">
        <button type="button" class="btn-sec" id="cerrar-ver-prov">Cerrar</button>
    </div>
</dialog>
<script>
    const modalVerProveedor = document.getElementById("modal-ver-prov");
    const camposVistaProveedor = [
        {
            seccion: "Identificación",
            campos: [
                ["Razón social", "razon_social"],
                ["RUC", "ruc"],
                ["Tipo de proveedor", "tipo"],
                ["Certificado", "certificado"],
            ],
        },
        {
            seccion: "Contacto",
            campos: [
                ["Persona de contacto", "persona_contacto"],
                ["Correo electrónico", "correo"],
                ["Número de celular", "celular"],
                ["Página web", "pagina_web"],
            ],
        },
        {
            seccion: "Contacto de cobranza",
            campos: [
                ["Persona de contacto", "cobranza_persona"],
                ["Correo electrónico", "cobranza_correo"],
                ["Número de celular", "cobranza_celular"],
            ],
        },
        {
            seccion: "Contacto de pagos",
            campos: [
                ["Persona de contacto", "pagos_persona"],
                ["Correo electrónico", "pagos_correo"],
                ["Número de celular", "pagos_celular"],
            ],
        },
        {
            seccion: "Información bancaria",
            cuentas: [
                {
                    titulo: "Cuenta principal",
                    campos: [
                        ["Entidad bancaria", "banco"],
                        ["Moneda", "moneda_cuenta"],
                        ["Número de cuenta", "numero_cuenta"],
                        ["CCI", "cci"],
                    ],
                },
                {
                    titulo: "Cuenta adicional 1",
                    campos: [
                        ["Entidad bancaria", "banco2"],
                        ["Moneda", "moneda_cuenta2"],
                        ["Número de cuenta", "numero_cuenta2"],
                        ["CCI", "cci2"],
                    ],
                },
                {
                    titulo: "Cuenta adicional 2",
                    campos: [
                        ["Entidad bancaria", "banco3"],
                        ["Moneda", "moneda_cuenta3"],
                        ["Número de cuenta", "numero_cuenta3"],
                        ["CCI", "cci3"],
                    ],
                },
                {
                    titulo: "Cuenta de detracciones",
                    campos: [
                        ["Entidad bancaria", "banco_detracciones"],
                        ["Moneda", "moneda_detracciones"],
                        ["Número de cuenta", "cuenta_detracciones"],
                    ],
                },
            ],
        },
        {
            seccion: "Homologación",
            campos: [
                ["Mes de registro", "mes"],
                ["Acuerdo de seguridad", "acuerdo_seguridad"],
                ["DDJJ", "ddjj"],
                ["Filtros aplicados", "filtros_aplicados"],
                ["Estado", "status"],
                ["Registrado en el sistema", "registrado_sistema"],
            ],
        },
        {
            seccion: "Control del registro",
            campos: [
                ["N° de registro", "id"],
                ["Fecha de registro", "creado"],
                ["Última actualización", "actualizado"],
            ],
        },
    ];
    function textoCampoProveedor(proveedor, campo) {
        let texto = proveedor[campo] || "";
        if (["acuerdo_seguridad", "ddjj", "filtros_aplicados"].includes(campo) && texto === "NO APLICA") {
            texto = "N/A";
        }
        if (campo === "moneda_detracciones" && (texto || proveedor.banco_detracciones || proveedor.cuenta_detracciones)) {
            texto = "S/. Soles";
        } else if (campo.startsWith("moneda_") && texto) {
            texto = texto.split(",").map((moneda) => ({
                USD: "$ Dólares",
                PEN: "S/. Soles",
            }[moneda] || moneda)).join(" · ");
        }
        if (["creado", "actualizado"].includes(campo) && proveedor[campo]) {
            const fecha = proveedor[campo].match(/^(\d{4})-(\d{2})-(\d{2})(?:\s+(\d{2}):(\d{2})(?::\d{2})?)?$/);
            if (fecha) {
                texto = `${fecha[3]}/${fecha[2]}/${fecha[1]}${fecha[4] ? ` ${fecha[4]}:${fecha[5]}` : ""}`;
            }
        }
        return texto || "Sin registrar";
    }
    function agregarCamposProveedor(datos, campos, proveedor) {
        campos.forEach(([etiqueta, campo]) => {
            const titulo = document.createElement("dt");
            titulo.textContent = etiqueta;
            const valor = document.createElement("dd");
            valor.textContent = textoCampoProveedor(proveedor, campo);
            datos.append(titulo, valor);
        });
    }
    document.querySelectorAll(".btn-ver-proveedor").forEach((boton) => {
        boton.addEventListener("click", () => {
            const proveedor = JSON.parse(boton.dataset.p);
            const lista = document.getElementById("datos-ver-prov");
            lista.replaceChildren();
            document.getElementById("titulo-ver-prov").textContent = proveedor.razon_social || "Datos del proveedor";
            const estado = document.getElementById("estado-ver-prov");
            estado.textContent = proveedor.status || "Sin estado";
            estado.className = "vista-prov-estado" + (proveedor.status === "HOMOLOGADO" ? " homologado" : " pendiente");
            camposVistaProveedor.forEach(({ seccion, campos, cuentas }) => {
                const bloque = document.createElement("section");
                bloque.className = "vista-prov-seccion";
                const encabezado = document.createElement("h3");
                encabezado.textContent = seccion;
                if (cuentas) {
                    const listaCuentas = document.createElement("div");
                    listaCuentas.className = "vista-prov-cuentas";
                    cuentas.forEach(({ titulo, campos: camposCuenta }) => {
                        if (!camposCuenta.some(([, campo]) => proveedor[campo])) return;
                        const cuenta = document.createElement("div");
                        cuenta.className = "vista-prov-cuenta";
                        const tituloCuenta = document.createElement("h4");
                        tituloCuenta.textContent = titulo;
                        const datosCuenta = document.createElement("dl");
                        datosCuenta.className = "datos-ver-prov";
                        agregarCamposProveedor(datosCuenta, camposCuenta, proveedor);
                        cuenta.append(tituloCuenta, datosCuenta);
                        listaCuentas.append(cuenta);
                    });
                    if (!listaCuentas.childElementCount) {
                        const vacio = document.createElement("p");
                        vacio.className = "vista-prov-sin-cuentas";
                        vacio.textContent = "No hay cuentas bancarias registradas.";
                        listaCuentas.append(vacio);
                    }
                    bloque.append(encabezado, listaCuentas);
                } else {
                    const datos = document.createElement("dl");
                    datos.className = "datos-ver-prov";
                    agregarCamposProveedor(datos, campos, proveedor);
                    bloque.append(encabezado, datos);
                }
                lista.append(bloque);
            });
            modalVerProveedor.showModal();
        });
    });
    document.getElementById("cerrar-ver-prov").addEventListener("click", () => modalVerProveedor.close());
</script>
<script>
    // Filtro en vivo mientras se escribe (razón social, RUC o tipo)
    (() => {
        const input = document.querySelector(".prov-buscar input[name=q]");
        const filas = [...document.querySelectorAll(".tabla-prov tr")].filter((tr) => tr.querySelector("td[data-label='RUC']"));
        if (!input) return;
        const norm = (s) => s.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toUpperCase();
        const celdas = (tr) => ["Razón social", "RUC", "Tipo"].map((l) => tr.querySelector("td[data-label='" + l + "']").textContent).join(" ");
        const textos = filas.map((tr) => norm(celdas(tr)));
        const vacio = document.createElement("tr");
        vacio.innerHTML = '<td colspan="12"></td>';
        vacio.hidden = true;
        if (filas.length) filas[0].parentNode.appendChild(vacio);
        input.addEventListener("input", () => {
            const q = norm(input.value.trim());
            let n = 0;
            filas.forEach((tr, i) => {
                const ver = textos[i].includes(q);
                tr.hidden = !ver;
                if (ver) n++;
            });
            vacio.hidden = n > 0 || !filas.length;
            vacio.firstChild.textContent = "Sin resultados para «" + input.value.trim() + "».";
        });
        input.form.addEventListener("submit", (e) => e.preventDefault());
        if (input.value) input.dispatchEvent(new Event("input"));
    })();
</script>

<?php /* Cierre del layout */ ?>
<?php require __DIR__ . '/layout_fin.php'; ?>
