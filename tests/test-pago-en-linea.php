<?php
/**
 * Pago en línea del representante desde la app (Payphone).
 *
 *   1. Solo el representante paga, y solo cuotas pendientes de sus hijos.
 *   2. La URL de retorno debe ser del mismo sitio.
 *   3. Un pago solo queda pagado si Payphone lo confirma con el monto y la
 *      transacción correctos: los datos del retorno no bastan.
 *
 * Payphone se simula con `pre_http_request`: la prueba no sale a internet.
 * Crea su propio colegio y lo borra al terminar.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

edu_test_case( 'Pago en línea' );

if ( ! Edu_Modules::is_active( 'pagos' ) ) {
	edu_test_skip( 'el plan de este sitio no incluye el módulo pagos' );
}

global $wpdb;
$p = $wpdb->prefix . 'edu_';

/* ── Payphone simulado ───────────────────────────────────────────────────── */

$token_previo = get_option( 'edu_payphone_token', false );
$store_previo = get_option( 'edu_payphone_store_id', false );
update_option( 'edu_payphone_token', 'token-de-prueba', false );
update_option( 'edu_payphone_store_id', 'tienda-de-prueba', false );

// Lo que Payphone responderá a la confirmación; cada caso lo ajusta.
$payphone = array( 'confirm' => array(), 'links' => array() );

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$payphone ) {
		if ( false === strpos( $url, 'payphonetodoesposible.com' ) ) {
			return $pre;
		}

		if ( false !== strpos( $url, '/Links' ) ) {
			$payphone['links'][] = json_decode( $args['body'], true );
			$body                = '"https://payp.page.link/prueba"';
		} else {
			$body = wp_json_encode( $payphone['confirm'] );
		}

		return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	},
	10,
	3
);

/* ── Fixture ─────────────────────────────────────────────────────────────── */

$sufijo = wp_generate_password( 6, false );
$ids    = array( 'est' => array(), 'user' => array(), 'padre' => array(), 'pago' => array() );

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Pagos ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'periods', array( 'institution_id' => $inst, 'name' => '2026-2027', 'regime' => 'sierra', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'is_active' => 1 ) );
$period = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'superior', 'name' => 'Octavo', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;

$usuario = function ( $rol ) use ( $sufijo, &$ids ) {
	$uid = wp_insert_user( array( 'user_login' => 'pago_' . count( $ids['user'] ) . '_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => $rol ) );
	$ids['user'][] = $uid;
	return $uid;
};

$estudiante = function () use ( $wpdb, $p, $grado, $usuario, &$ids ) {
	$uid = $usuario( 'edu_estudiante' );
	$wpdb->insert( $p . 'students', array( 'user_id' => $uid, 'grade_id' => $grado, 'status' => 'active' ) );
	$ids['est'][] = (int) $wpdb->insert_id;
	return array( $uid, (int) $wpdb->insert_id );
};

$padre = function ( $student_id ) use ( $wpdb, $p, $usuario, &$ids ) {
	$uid = $usuario( 'edu_padre' );
	$wpdb->insert( $p . 'parents', array( 'user_id' => $uid ) );
	$ids['padre'][] = (int) $wpdb->insert_id;
	$wpdb->insert( $p . 'parent_student', array( 'parent_id' => (int) $wpdb->insert_id, 'student_id' => $student_id, 'relationship' => 'madre' ) );
	return $uid;
};

$cuota = function ( $student_id, $mes, $estado = 'pending' ) use ( $wpdb, $p, $period, &$ids ) {
	$wpdb->insert( $p . 'payments', array( 'student_id' => $student_id, 'period_id' => $period, 'month' => $mes, 'concept' => 'pension', 'amount' => 45.50, 'due_date' => $mes . '-05', 'status' => $estado ) );
	$ids['pago'][] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};

list( $u_hijo, $hijo )   = $estudiante();
list( $u_ajeno, $ajeno ) = $estudiante();
$u_padre                 = $padre( $hijo );
$u_otro_padre            = $padre( $ajeno );

$pendiente = $cuota( $hijo, '2026-10' );
$pagada    = $cuota( $hijo, '2026-09', 'paid' );
$de_ajeno  = $cuota( $ajeno, '2026-10' );

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $period, $grado, $token_previo, $store_previo, &$ids ) {
		$in = static fn( $a ) => implode( ',', array_map( 'intval', $a ?: array( 0 ) ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listas de IDs pasadas por intval.
		$wpdb->query( "DELETE FROM {$p}audit WHERE entity_type = 'payment' AND entity_id IN (" . $in( $ids['pago'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}payments WHERE id IN (" . $in( $ids['pago'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}parent_student WHERE parent_id IN (" . $in( $ids['padre'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}parents WHERE id IN (" . $in( $ids['padre'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}students WHERE id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}grades WHERE id = " . (int) $grado );
		$wpdb->query( "DELETE FROM {$p}periods WHERE id = " . (int) $period );
		$wpdb->query( "DELETE FROM {$p}institutions WHERE id = " . (int) $inst );
		// phpcs:enable
		foreach ( $ids['user'] as $uid ) {
			wp_delete_user( $uid );
		}
		foreach ( array( 'edu_payphone_token' => $token_previo, 'edu_payphone_store_id' => $store_previo ) as $opcion => $valor ) {
			false === $valor ? delete_option( $opcion ) : update_option( $opcion, $valor, false );
		}
	}
);

$retorno = home_url( '/edu/#/pagos' );
$iniciar = fn( $id, $url = null ) => Edu_Payment_Service::start_online( array( 'payment_id' => $id, 'return_url' => $url ?? $retorno ) );
$estado  = fn( $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p}payments WHERE id = %d", $id ) );
$ref     = fn( $id ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT payment_ref FROM {$p}payments WHERE id = %d", $id ) );
$fila    = static function ( $lista, $id ) {
	foreach ( (array) $lista as $r ) {
		if ( (int) $r['id'] === (int) $id ) {
			return $r;
		}
	}
	return null;
};

/* ── 1. Listado ──────────────────────────────────────────────────────────── */

edu_test_as( $u_padre, $inst );
$lista = Edu_Activity_Service::payments( array( 'student_id' => $hijo ) );
edu_assert( 'la cuota pendiente se puede pagar en línea', ! empty( $fila( $lista, $pendiente )['can_pay_online'] ) );
edu_assert( 'la cuota pagada no', isset( $fila( $lista, $pagada )['can_pay_online'] ) && ! $fila( $lista, $pagada )['can_pay_online'] );

/* ── 2. Iniciar el pago ──────────────────────────────────────────────────── */

edu_test_as( $u_hijo, $inst );
edu_assert_error( 'el estudiante no inicia pagos', $iniciar( $pendiente ), 'forbidden' );

edu_test_as( $u_padre, $inst );
edu_assert_error( 'no paga la cuota de otro estudiante', $iniciar( $de_ajeno ), 'out_of_scope' );
edu_assert_error( 'no paga una cuota ya pagada', $iniciar( $pagada ), 'payment_not_pending' );
edu_assert_error( 'no acepta un retorno a otro sitio', $iniciar( $pendiente, 'https://sitio-ajeno.example/robar' ), 'invalid_return_url' );
edu_assert( 'y esos intentos no llamaron a Payphone', 0 === count( $payphone['links'] ), (string) count( $payphone['links'] ) );

$r    = $iniciar( $pendiente );
$txn  = $ref( $pendiente );
$link = end( $payphone['links'] );
edu_assert( 'el representante obtiene la URL de Payphone', ! is_wp_error( $r ) && 'https://payp.page.link/prueba' === $r['url'], is_wp_error( $r ) ? $r->get_error_code() : '' );
edu_assert( 'Payphone recibe el monto en centavos', $link && 4550 === $link['amount'] && $txn === $link['clientTransactionId'] );

$vuelta = (string) get_transient( 'edu_pay_return_' . $txn );
edu_assert( 'el retorno lleva los datos antes del #/pagos', (bool) preg_match( '/\?.*edu_payment_id=' . $pendiente . '.*#\/pagos$/', $vuelta ), $vuelta );
edu_assert( 'el inicio queda auditado', 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit WHERE action = 'pago_en_linea_iniciado' AND entity_id = %d", $pendiente ) ) );

/* ── 3. Confirmar a la vuelta ────────────────────────────────────────────── */

$confirmar = fn( $id, $extra = array() ) => Edu_Payment_Service::confirm_online(
	array_merge( array( 'payment_id' => $id, 'client_txn_id' => $txn, 'transaction_id' => '777', 'transaction_status' => '' ), $extra )
);

$payphone['confirm'] = array( 'statusCode' => 3, 'transactionStatus' => 'Approved', 'clientTransactionId' => $txn, 'amount' => 4550 );

$r = $confirmar( $pendiente, array( 'transaction_status' => '2' ) );
edu_assert( 'un rechazo de Payphone no paga la cuota', ! is_wp_error( $r ) && 'rejected' === $r['status'] && 'pending' === $estado( $pendiente ) );

$r = $confirmar( $pendiente, array( 'client_txn_id' => 'ep0inventado' ) );
edu_assert( 'una transacción inventada no paga la cuota', ! is_wp_error( $r ) && 'pending' === $r['status'] && 'pending' === $estado( $pendiente ) );

$payphone['confirm']['amount'] = 100;
$r = $confirmar( $pendiente );
edu_assert( 'un monto menor no paga la cuota', ! is_wp_error( $r ) && 'pending' === $r['status'] && 'pending' === $estado( $pendiente ) );

$payphone['confirm'] = array( 'statusCode' => 2, 'transactionStatus' => 'Canceled', 'clientTransactionId' => $txn, 'amount' => 4550 );
$r = $confirmar( $pendiente );
edu_assert( 'si Payphone no la aprueba, sigue pendiente', ! is_wp_error( $r ) && 'pending' === $r['status'] && 'pending' === $estado( $pendiente ) );

edu_test_as( $u_otro_padre, $inst );
edu_assert_error( 'otro representante no confirma esa cuota', $confirmar( $pendiente ), 'out_of_scope' );

edu_test_as( $u_padre, $inst );
$payphone['confirm'] = array( 'statusCode' => 3, 'transactionStatus' => 'Approved', 'clientTransactionId' => $txn, 'amount' => 4550 );
$r = $confirmar( $pendiente );
edu_assert( 'con la confirmación de Payphone queda pagada', ! is_wp_error( $r ) && 'paid' === $r['status'] && 'paid' === $estado( $pendiente ) );
edu_assert(
	'como pago Payphone y auditado',
	'payphone' === $wpdb->get_var( $wpdb->prepare( "SELECT payment_method FROM {$p}payments WHERE id = %d", $pendiente ) )
		&& 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit WHERE action = 'pago_payphone' AND entity_id = %d", $pendiente ) )
);

$r = $confirmar( $pendiente );
edu_assert( 'confirmar otra vez no duplica nada', ! is_wp_error( $r ) && 'paid' === $r['status'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit WHERE action = 'pago_payphone' AND entity_id = %d", $pendiente ) ) );

/* ── 4. Sin Payphone configurado ─────────────────────────────────────────── */

$otra = $cuota( $hijo, '2026-11' );
update_option( 'edu_payphone_token', '', false );

$lista = Edu_Activity_Service::payments( array( 'student_id' => $hijo ) );
edu_assert( 'sin credenciales no se ofrece el pago en línea', isset( $fila( $lista, $otra )['can_pay_online'] ) && ! $fila( $lista, $otra )['can_pay_online'] );
edu_assert_error( 'y no se puede iniciar', $iniciar( $otra ), 'payphone_error' );

edu_test_finish();
