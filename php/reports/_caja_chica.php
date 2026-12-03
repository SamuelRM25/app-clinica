<?php
/**
 * reports/_caja_chica.php — Datos de la pestaña "Caja Chica" de Reportes.
 *
 * Ingresos automáticos: farmacia, consultas, Prociegos, laboratorio, ultrasonido,
 * rayos X, electrocardiograma, procedimientos y hospitalización (mismas fuentes que Contabilidad).
 * Egresos automáticos: gastos del módulo de Gastos.
 * Movimientos manuales: tabla caja_chica_movimientos (ingresos, egresos y "Saldo actual").
 *
 * "Saldo actual" es un conteo de caja: desde ese momento el saldo en caja pasa a ser
 * ese monto y se le suman/restan los movimientos posteriores.
 */

const CC_CAT_INGRESO = ['Saldo actual', 'Fondo / depósito a caja', 'Reposición de caja', 'Abono de cliente', 'Otro ingreso'];
const CC_CAT_EGRESO  = ['Compra menor', 'Pago a proveedor', 'Pago de servicios', 'Viáticos y transporte', 'Retiro / depósito a banco', 'Otro gasto'];
const CC_METODOS     = ['Efectivo', 'Transferencia', 'Tarjeta', 'Cheque'];

/** Crea la tabla de movimientos manuales si no existe. */
function cc_instalar(PDO $conn): void
{
    static $hecho = false;
    if ($hecho) return;
    $conn->exec("CREATE TABLE IF NOT EXISTS caja_chica_movimientos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_hospital INT NOT NULL,
        tipo ENUM('ingreso','egreso','saldo') NOT NULL,
        categoria VARCHAR(60) NOT NULL,
        descripcion VARCHAR(255) NULL,
        monto DECIMAL(12,2) NOT NULL,
        metodo VARCHAR(30) NOT NULL DEFAULT 'Efectivo',
        fecha DATETIME NOT NULL,
        creado_por INT NULL,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        anulado TINYINT(1) NOT NULL DEFAULT 0,
        anulado_por INT NULL,
        anulado_en DATETIME NULL,
        INDEX idx_cc_hosp_fecha (id_hospital, fecha)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $hecho = true;
}

/**
 * Sub-consultas de movimientos. Columnas: fecha, origen, descripcion, metodo, monto, tipo, id_mov, usuario.
 * tipo: 'ingreso' | 'egreso' | 'saldo'. id_mov solo en los manuales (para poder anularlos).
 * Cada una usa 3 parámetros en este orden: desde, hasta, id_hospital.
 */
function cc_fuentes(): array
{
    $no_lab = "(er.tipo_examen IS NULL OR (er.tipo_examen NOT LIKE '%ultrasonido%' AND er.tipo_examen NOT LIKE '%rayos x%' AND er.tipo_examen NOT LIKE '%rx%'))";
    return [
        "SELECT v.fecha_venta AS fecha, 'Farmacia' AS origen,
                CONCAT('Venta #', v.id_venta, ' — ', COALESCE(NULLIF(v.nombre_cliente, ''), 'Consumidor final')) AS descripcion,
                v.tipo_pago AS metodo, SUM(dv.cantidad_vendida * dv.precio_unitario) AS monto, 'ingreso' AS tipo,
                NULL AS id_mov, NULL AS usuario
         FROM ventas v JOIN detalle_ventas dv ON dv.id_venta = v.id_venta
         WHERE v.fecha_venta BETWEEN ? AND ? AND v.id_hospital = ? AND v.tipo_pago != 'Traslado' AND dv.precio_unitario > 0
         GROUP BY v.id_venta, v.fecha_venta, v.nombre_cliente, v.tipo_pago",
        "SELECT c.fecha_consulta, IF(c.tipo_consulta = 'Prociegos', 'Prociegos', 'Consultas'),
                CONCAT(COALESCE(c.tipo_consulta, 'Consulta'), ' — ', COALESCE(CONCAT(p.nombre, ' ', p.apellido), 'Paciente')),
                c.tipo_pago, c.cantidad_consulta, 'ingreso', NULL, NULL
         FROM cobros c LEFT JOIN pacientes p ON p.id_paciente = c.paciente_cobro
         WHERE c.fecha_consulta BETWEEN ? AND ? AND c.id_hospital = ?",
        "SELECT er.fecha_examen, 'Laboratorio',
                CONCAT(COALESCE(er.tipo_examen, 'Examen'), IF(COALESCE(er.nombre_paciente, '') = '', '', CONCAT(' — ', er.nombre_paciente))),
                er.tipo_pago, er.cobro, 'ingreso', NULL, NULL
         FROM examenes_realizados er
         WHERE er.fecha_examen BETWEEN ? AND ? AND er.id_hospital = ? AND $no_lab",
        "SELECT u.fecha_ultrasonido, 'Ultrasonido', CONCAT(COALESCE(u.tipo_ultrasonido, 'Ultrasonido'), ' — ', COALESCE(u.nombre_paciente, '')),
                u.tipo_pago, u.cobro, 'ingreso', NULL, NULL
         FROM ultrasonidos u WHERE u.fecha_ultrasonido BETWEEN ? AND ? AND u.id_hospital = ?",
        "SELECT er.fecha_examen, 'Ultrasonido', CONCAT(COALESCE(er.tipo_examen, 'Ultrasonido'), ' — ', COALESCE(er.nombre_paciente, '')),
                er.tipo_pago, er.cobro, 'ingreso', NULL, NULL
         FROM examenes_realizados er WHERE er.fecha_examen BETWEEN ? AND ? AND er.id_hospital = ? AND er.tipo_examen LIKE '%ultrasonido%'",
        "SELECT rx.fecha_estudio, 'Rayos X', CONCAT(COALESCE(rx.tipo_estudio, 'Rayos X'), ' — ', COALESCE(rx.nombre_paciente, '')),
                rx.tipo_pago, rx.cobro, 'ingreso', NULL, NULL
         FROM rayos_x rx WHERE rx.fecha_estudio BETWEEN ? AND ? AND rx.id_hospital = ?",
        "SELECT er.fecha_examen, 'Rayos X', CONCAT(COALESCE(er.tipo_examen, 'Rayos X'), ' — ', COALESCE(er.nombre_paciente, '')),
                er.tipo_pago, er.cobro, 'ingreso', NULL, NULL
         FROM examenes_realizados er WHERE er.fecha_examen BETWEEN ? AND ? AND er.id_hospital = ? AND (er.tipo_examen LIKE '%rayos x%' OR er.tipo_examen LIKE '%rx%')",
        "SELECT ec.fecha_realizado, 'Electrocardiograma', CONCAT('Electrocardiograma — ', COALESCE(CONCAT(p.nombre, ' ', p.apellido), 'Paciente')),
                ec.tipo_pago, ec.precio, 'ingreso', NULL, NULL
         FROM electrocardiogramas ec LEFT JOIN pacientes p ON p.id_paciente = ec.id_paciente
         WHERE ec.fecha_realizado BETWEEN ? AND ? AND ec.id_hospital = ?",
        "SELECT pm.fecha_procedimiento, 'Procedimientos', CONCAT(COALESCE(pm.procedimiento, 'Procedimiento'), ' — ', COALESCE(pm.nombre_paciente, '')),
                pm.tipo_pago, pm.cobro, 'ingreso', NULL, NULL
         FROM procedimientos_menores pm WHERE pm.fecha_procedimiento BETWEEN ? AND ? AND pm.id_hospital = ?",
        "SELECT e.fecha_alta, 'Hospitalización', CONCAT('Cuenta de encamamiento #', e.id_encamamiento),
                NULL, ch.total_general, 'ingreso', NULL, NULL
         FROM cuenta_hospitalaria ch JOIN encamamientos e ON e.id_encamamiento = ch.id_encamamiento
         WHERE e.fecha_alta BETWEEN ? AND ? AND e.id_hospital = ?",
        "SELECT g.fecha, 'Gastos',
                CONCAT(IF(g.categoria = 'Otra' AND COALESCE(g.categoria_otra, '') <> '', g.categoria_otra, COALESCE(g.categoria, 'Gasto')), ' — ', COALESCE(g.descripcion, '')),
                NULL, g.total, 'egreso', NULL, NULL
         FROM gastos g WHERE g.fecha BETWEEN ? AND ? AND g.id_hospital = ?",
        // Movimientos registrados a mano en la caja
        "SELECT m.fecha, m.categoria, COALESCE(NULLIF(m.descripcion, ''), m.categoria),
                m.metodo, m.monto, m.tipo, m.id, TRIM(CONCAT(COALESCE(u.nombre, ''), ' ', COALESCE(u.apellido, '')))
         FROM caja_chica_movimientos m LEFT JOIN usuarios u ON u.idUsuario = m.creado_por
         WHERE m.fecha BETWEEN ? AND ? AND m.id_hospital = ? AND m.anulado = 0",
    ];
}

function cc_union(string $desde, string $hasta, int $id_hospital): array
{
    $fuentes = cc_fuentes();
    $params = [];
    foreach ($fuentes as $_) { array_push($params, $desde, $hasta, $id_hospital); }
    return ['(' . implode(")\nUNION ALL\n(", $fuentes) . ')', $params];
}

/** Movimientos entre dos fechas, en orden (en la misma hora, el "Saldo actual" va primero). */
function cc_movimientos(PDO $conn, int $id_hospital, string $desde, string $hasta): array
{
    [$union, $params] = cc_union($desde, $hasta, $id_hospital);
    $st = $conn->prepare("SELECT * FROM ($union) m
                          WHERE m.monto <> 0 OR m.tipo = 'saldo'
                          ORDER BY m.fecha, FIELD(m.tipo, 'saldo', 'ingreso', 'egreso')");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$m) {
        $m['monto'] = (float) $m['monto'];
        // Para la vista "Solo efectivo": los gastos y los saldos siempre son de la caja
        $m['efectivo'] = $m['tipo'] !== 'ingreso' || ($m['metodo'] ?? '') === 'Efectivo';
    }
    return $rows;
}

/** Recorre movimientos aplicando el saldo: el "Saldo actual" reemplaza al saldo que se llevaba. */
function cc_aplicar(float $saldo, array $movs, bool $solo_efectivo): float
{
    foreach ($movs as $m) {
        if ($solo_efectivo && !$m['efectivo']) continue;
        if ($m['tipo'] === 'saldo') $saldo = $m['monto'];
        elseif ($m['tipo'] === 'ingreso') $saldo += $m['monto'];
        else $saldo -= $m['monto'];
    }
    return $saldo;
}

/**
 * Datos de un mes completo (YYYY-MM).
 * El saldo con el que arranca el mes sale del último "Saldo actual" registrado antes del mes
 * más los movimientos desde ese conteo; si nunca se registró uno, el mes arranca en Q0.
 */
function cc_datos_mes(PDO $conn, int $id_hospital, string $mes): array
{
    cc_instalar($conn);
    $desde = $mes . '-01 00:00:00';
    $hasta = date('Y-m-t 23:59:59', strtotime($mes . '-01'));

    $st = $conn->prepare("SELECT fecha, monto FROM caja_chica_movimientos
                          WHERE id_hospital = ? AND tipo = 'saldo' AND anulado = 0 AND fecha < ?
                          ORDER BY fecha DESC, id DESC LIMIT 1");
    $st->execute([$id_hospital, $desde]);
    $ultimo = $st->fetch(PDO::FETCH_ASSOC);

    $inicio = 0.0; $inicio_ef = 0.0; $desde_conteo = null;
    if ($ultimo) {
        $desde_conteo = $ultimo['fecha'];
        $previos = cc_movimientos($conn, $id_hospital, $ultimo['fecha'], date('Y-m-d H:i:s', strtotime($desde) - 1));
        $inicio = cc_aplicar(0, $previos, false);
        $inicio_ef = cc_aplicar(0, $previos, true);
    }

    $movs = cc_movimientos($conn, $id_hospital, $desde, $hasta);
    $ingresos = 0.0; $egresos = 0.0; $por_origen = [];
    foreach ($movs as $m) {
        if ($m['tipo'] === 'ingreso') {
            $ingresos += $m['monto'];
            $por_origen[$m['origen']] = ($por_origen[$m['origen']] ?? 0) + $m['monto'];
        } elseif ($m['tipo'] === 'egreso') {
            $egresos += $m['monto'];
        }
    }
    arsort($por_origen);

    return [
        'mes'          => $mes,
        'movimientos'  => $movs,
        'inicio'       => $inicio,
        'inicio_efectivo' => $inicio_ef,
        'desde_conteo' => $desde_conteo,
        'ingresos'     => $ingresos,
        'egresos'      => $egresos,
        'saldo'        => cc_aplicar($inicio, $movs, false),
        'por_origen'   => $por_origen,
    ];
}
