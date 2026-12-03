<?php
/**
 * reports/caja_chica_api.php — Registrar o anular movimientos manuales de Caja Chica.
 * POST JSON: { action: 'crear'|'anular', csrf_token, ... }  (solo administrador)
 */
require_once '../../config/database.php';
require_once '../../includes/functions.php';
start_app_session();
header('Content-Type: application/json; charset=utf-8');

function cc_resp(bool $ok, string $msg, array $extra = []): void
{
    echo json_encode(['success' => $ok, 'message' => $msg] + $extra);
    exit;
}

if (!isset($_SESSION['user_id'])) cc_resp(false, 'Sesión no iniciada');
if (($_SESSION['tipoUsuario'] ?? '') !== 'admin') cc_resp(false, 'Solo el administrador puede registrar movimientos de caja');

$data = json_decode(file_get_contents('php://input'), true) ?: [];
if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) ($data['csrf_token'] ?? ''))) {
    cc_resp(false, 'Token de seguridad inválido. Recargue la página.');
}

require_once __DIR__ . '/_caja_chica.php';

$id_hospital = (int) ($_SESSION['id_hospital'] ?? 0);
$user_id = (int) $_SESSION['user_id'];

try {
    $conn = (new Database())->getConnection();
    cc_instalar($conn);
    $action = $data['action'] ?? '';

    if ($action === 'crear') {
        $tipo = $data['tipo'] ?? '';
        $categoria = trim((string) ($data['categoria'] ?? ''));
        $descripcion = trim((string) ($data['descripcion'] ?? ''));
        $metodo = (string) ($data['metodo'] ?? 'Efectivo');
        $monto = $data['monto'] ?? null;
        $fecha = (string) ($data['fecha'] ?? '');

        if ($tipo === 'ingreso' && $categoria === 'Saldo actual') $tipo = 'saldo';
        if ($tipo === 'ingreso' || $tipo === 'saldo') {
            if (!in_array($categoria, CC_CAT_INGRESO, true)) cc_resp(false, 'Elija una opción de ingreso válida');
        } elseif ($tipo === 'egreso') {
            if (!in_array($categoria, CC_CAT_EGRESO, true)) cc_resp(false, 'Elija una opción de gasto válida');
        } else {
            cc_resp(false, 'Tipo de movimiento inválido');
        }
        if ($tipo === 'saldo') $metodo = 'Efectivo';
        if (!in_array($metodo, CC_METODOS, true)) cc_resp(false, 'Método de pago inválido');
        if (!is_numeric($monto)) cc_resp(false, 'Ingrese un monto válido');
        $monto = round((float) $monto, 2);
        if ($monto < 0 || ($tipo !== 'saldo' && $monto <= 0)) cc_resp(false, 'El monto debe ser mayor a 0');
        if ($monto > 99999999) cc_resp(false, 'El monto es demasiado alto');

        $ts = strtotime(str_replace('T', ' ', $fecha));
        if ($fecha === '' || $ts === false) cc_resp(false, 'Ingrese una fecha válida');
        if ($ts > time() + 300) cc_resp(false, 'La fecha no puede ser futura');
        if (mb_strlen($descripcion) > 255) $descripcion = mb_substr($descripcion, 0, 255);
        if (in_array($categoria, ['Otro ingreso', 'Otro gasto'], true) && $descripcion === '') {
            cc_resp(false, 'Escriba una descripción para "' . $categoria . '"');
        }

        $st = $conn->prepare("INSERT INTO caja_chica_movimientos (id_hospital, tipo, categoria, descripcion, monto, metodo, fecha, creado_por)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $st->execute([$id_hospital, $tipo, $categoria, $descripcion !== '' ? $descripcion : null, $monto, $metodo, date('Y-m-d H:i:s', $ts), $user_id]);
        $id = (int) $conn->lastInsertId();

        if (function_exists('audit_log')) {
            audit_log('create', 'caja_chica', "Movimiento de caja: $categoria Q" . number_format($monto, 2), [
                'table_name' => 'caja_chica_movimientos', 'record_id' => $id,
                'new_data' => compact('tipo', 'categoria', 'descripcion', 'monto', 'metodo', 'fecha'),
            ]);
        }
        cc_resp(true, $tipo === 'saldo' ? 'Saldo actual registrado' : 'Movimiento registrado', ['id' => $id]);
    }

    if ($action === 'anular') {
        $id = (int) ($data['id'] ?? 0);
        $st = $conn->prepare("SELECT * FROM caja_chica_movimientos WHERE id = ? AND id_hospital = ? AND anulado = 0");
        $st->execute([$id, $id_hospital]);
        $mov = $st->fetch(PDO::FETCH_ASSOC);
        if (!$mov) cc_resp(false, 'El movimiento no existe o ya fue anulado');

        $conn->prepare("UPDATE caja_chica_movimientos SET anulado = 1, anulado_por = ?, anulado_en = NOW() WHERE id = ? AND id_hospital = ?")
             ->execute([$user_id, $id, $id_hospital]);
        if (function_exists('audit_log')) {
            audit_log('delete', 'caja_chica', "Movimiento de caja anulado: {$mov['categoria']} Q" . number_format((float) $mov['monto'], 2), [
                'table_name' => 'caja_chica_movimientos', 'record_id' => $id, 'old_data' => $mov,
            ]);
        }
        cc_resp(true, 'Movimiento anulado');
    }

    cc_resp(false, 'Acción no válida');
} catch (Throwable $e) {
    error_log('caja_chica_api: ' . $e->getMessage());
    cc_resp(false, 'No se pudo guardar. Intente de nuevo.');
}
