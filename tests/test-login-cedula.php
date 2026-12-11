<?php
/**
 * La cédula como usuario de ingreso, opcional por institución.
 *
 * Apagada no cambia nada. Encendida: las altas manuales nacen con la cédula
 * como usuario y Cuentas ofrece ponerla a las cuentas que tienen otro. Lo que
 * no puede pasar nunca: cambiarle el usuario a una cuenta que ya existía en el
 * sitio (reutilizada por email), a una con otros roles del sitio, a un
 * administrador o a una de otra institución. Corre los handlers reales.
 *
 * Crea sus propios colegios y los borra al terminar.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';

global $wpdb;
$p = $wpdb->prefix . 'edu_';

$admin = edu_test_admin_id();
if ( ! $admin ) {
	edu_test_skip( 'no hay administrador' );
}

/* ── Fixture ─────────────────────────────────────────────────────────────── */

$sufijo  = strtolower( wp_generate_password( 6, false ) );
$base    = '96' . wp_rand( 10000, 99999 ); // Cédulas ficticias.
$ced     = static fn( $n ) => $base . str_pad( (string) $n, 3, '0', STR_PAD_LEFT );
$creados = array();

$usuario = function ( $slug, $roles, $login = '' ) use ( $sufijo, &$creados ) {
	$roles = (array) $roles;
	$id    = wp_insert_user( array(
		'user_login' => $login ?: "lc_{$slug}_{$sufijo}",
		'user_pass'  => 'clave-' . $sufijo,
		'user_email' => "lc.{$slug}.{$sufijo}@ejemplo.test",
		'first_name' => ucfirst( $slug ),
		'last_name'  => 'Prueba',
		'role'       => array_shift( $roles ),
	) );
	foreach ( $roles as $r ) {
		get_userdata( $id )->add_role( $r );
	}
	$creados[] = $id;
	return $id;
};

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Cedula ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Otro ' . $sufijo, 'regime' => 'sierra' ) );
$inst_b = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'media', 'name' => '6to Cedula', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst_b, 'level' => 'basica', 'sub_level' => 'media', 'name' => '6to Otro', 'paralelo' => 'A' ) );
$grado_b = (int) $wpdb->insert_id;

$ficha = function ( $uid, $cedula, $g ) use ( $wpdb, $p ) {
	$wpdb->insert( $p . 'students', array( 'user_id' => $uid, 'grade_id' => $g, 'cedula' => $cedula ?: null, 'enrollment_date' => '2026-09-01', 'status' => 'active' ) );
	return (int) $wpdb->insert_id;
};

$rector    = $usuario( 'rector', 'edu_rector' );
update_user_meta( $rector, 'edu_institution_id', $inst );

$manual    = $usuario( 'manual', 'edu_estudiante' );                          // Alta manual vieja: se puede.
$sitio     = $usuario( 'sitio', array( 'subscriber', 'edu_estudiante' ) );     // Usuario del sitio con otro rol.
$marcada   = $usuario( 'marcada', 'edu_estudiante' );                         // Reutilizada y marcada.
update_user_meta( $marcada, Edu_People_Service::META_CUENTA_AJENA, 1 );
$adm       = $usuario( 'adm', array( 'administrator', 'edu_estudiante' ) );
$ya        = $usuario( 'ya', 'edu_estudiante', $ced( 5 ) );                   // Ya entra con la cédula.
$chocan    = $usuario( 'chocan', 'edu_estudiante' );                          // Su cédula es el usuario de otro.
$ocupante  = $usuario( 'ocupante', 'subscriber', $ced( 6 ) );
$sin       = $usuario( 'sin', 'edu_estudiante' );
$ajeno     = $usuario( 'ajeno', 'edu_estudiante' );                           // Otra institución.

$ficha( $manual, $ced( 1 ), $grado );
$ficha( $sitio, $ced( 2 ), $grado );
$ficha( $marcada, $ced( 3 ), $grado );
$ficha( $adm, $ced( 4 ), $grado );
$ficha( $ya, $ced( 5 ), $grado );
$ficha( $chocan, $ced( 6 ), $grado );
$ficha( $sin, '', $grado );
$ficha( $ajeno, $ced( 8 ), $grado_b );
$de_ficha    = $usuario( 'deficha', 'edu_estudiante' );                        // Se cambiará desde su ficha.
$de_ficha_id = $ficha( $de_ficha, $ced( 20 ), $grado );
$sitio_id    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}students WHERE user_id = %d", $sitio ) );

$audit_desde = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$p}audit" );
$correos     = array( "lc.alta1.{$sufijo}@ejemplo.test", "lc.alta2.{$sufijo}@ejemplo.test" );
$del_sitio   = $usuario( 'delsitio', 'subscriber' ); // Se reutilizará por email en un alta manual.
$importado   = $usuario( 'importado', 'subscriber' ); // Se reutilizará por email en una importación.

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $inst_b, $grado, $grado_b, &$creados, $audit_desde, $correos, $admin ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $correos as $c ) {
			$u = get_user_by( 'email', $c );
			if ( $u ) {
				$creados[] = $u->ID;
			}
		}
		foreach ( $creados as $uid ) {
			$wpdb->delete( $p . 'students', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}students WHERE grade_id IN (%d, %d)", $grado, $grado_b ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}grades WHERE id IN (%d, %d)", $grado, $grado_b ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}institutions WHERE id IN (%d, %d)", $inst, $inst_b ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}audit WHERE id > %d AND action IN ('usuario_renombrado','login_cedula_opcion','import_students_csv')", $audit_desde ) );
		delete_option( Edu_People_Service::OPCION_LOGIN_CEDULA . $inst );
		delete_option( Edu_People_Service::OPCION_LOGIN_CEDULA . $inst_b );
		delete_transient( 'edu_import_students_' . $admin );
		delete_transient( 'edu_import_informe_students_' . $admin );
	}
);

/** Corre un handler y devuelve los parámetros de la redirección. */
function edu_test_handler( $callable, $nonce, array $post, array $files = array() ) {
	$_POST                = $post;
	$_FILES               = $files;
	$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce );

	$destino = '';
	$cortar  = function ( $url ) use ( &$destino ) {
		$destino = $url;
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		call_user_func( $callable );
	} catch ( RuntimeException $e ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );

	parse_str( (string) wp_parse_url( $destino, PHP_URL_QUERY ), $q );
	return $q;
}

function edu_test_login( $user_id ) {
	clean_user_cache( $user_id );
	return get_userdata( $user_id )->user_login;
}

$alta = function ( $correo, $cedula ) use ( $grado ) {
	return edu_test_handler( array( 'Edu_Student_Controller', 'handle_save' ), 'edu_save_student', array(
		'email' => $correo, 'first_name' => 'Alta', 'last_name' => 'Prueba', 'cedula' => $cedula, 'grade_id' => $grado, 'status' => 'active',
	) );
};

edu_test_as( $rector, $inst );

/* ── Apagada: nada cambia ────────────────────────────────────────────────── */

edu_test_case( 'Opción apagada (por defecto)' );

edu_assert( 'nace apagada', ! Edu_People_Service::login_cedula_activo( $inst ) );
edu_assert_error( 'no se puede renombrar', Edu_People_Service::set_login_cedula( array( 'user_id' => $manual ) ), 'login_cedula_off' );
$alta( $correos[0], $ced( 10 ) );
$u = get_user_by( 'email', $correos[0] );
edu_assert( 'alta manual: usuario como siempre (inicio del correo)', $u && $ced( 10 ) !== $u->user_login, $u ? $u->user_login : 'no creado' );

/* ── Encender ────────────────────────────────────────────────────────────── */

edu_test_case( 'Encender la opción' );

edu_assert_error( 'el rector no la cambia en otra institución', Edu_People_Service::set_login_cedula_option( array( 'institution_id' => $inst_b, 'activo' => true ) ), 'out_of_scope' );
edu_assert_ok( 'el rector la enciende en la suya', Edu_People_Service::set_login_cedula_option( array( 'institution_id' => $inst, 'activo' => true ) ) );
edu_assert( 'queda encendida solo en esa', Edu_People_Service::login_cedula_activo( $inst ) && ! Edu_People_Service::login_cedula_activo( $inst_b ) );
edu_assert( 'encenderla no cambió ninguna cuenta', "lc_manual_{$sufijo}" === edu_test_login( $manual ) );

/* ── Acción masiva de Cuentas ────────────────────────────────────────────── */

edu_test_case( 'Cuentas → «Poner la cédula como usuario»' );

$q = edu_test_handler( array( 'Edu_Account_Controller', 'handle_bulk' ), 'edu_bulk_account_status', array(
	'bulk_action' => 'login_cedula',
	'user_ids'    => array( $manual, $sitio, $marcada, $adm, $ya, $chocan, $sin, $ajeno, $rector ),
) );
edu_assert( 'cambia solo 1 de 9', 'renamed' === ( $q['status'] ?? '' ) && '1' === ( $q['changed'] ?? '' ), wp_json_encode( $q ) );
edu_assert( 'el alta manual vieja ahora entra con su cédula', $ced( 1 ) === edu_test_login( $manual ), edu_test_login( $manual ) );
edu_assert( 'cuenta con otro rol del sitio: intacta', "lc_sitio_{$sufijo}" === edu_test_login( $sitio ) );
edu_assert( 'cuenta marcada como ya existente: intacta', "lc_marcada_{$sufijo}" === edu_test_login( $marcada ) );
edu_assert( 'administrador: intacto', "lc_adm_{$sufijo}" === edu_test_login( $adm ) );
edu_assert( 'cédula que ya es usuario de otro: intacta', "lc_chocan_{$sufijo}" === edu_test_login( $chocan ) && $ced( 6 ) === edu_test_login( $ocupante ) );
edu_assert( 'sin cédula y otra institución: intactas', "lc_sin_{$sufijo}" === edu_test_login( $sin ) && "lc_ajeno_{$sufijo}" === edu_test_login( $ajeno ) );
edu_assert( 'los motivos llegan a la pantalla', false !== strpos( $q['omitidas'] ?? '', 'cuenta_ajena-3' ) && false !== strpos( $q['omitidas'], 'login_ocupado-1' ) && false !== strpos( $q['omitidas'], 'sin_cedula-1' ) && false !== strpos( $q['omitidas'], 'out_of_scope-1' ), $q['omitidas'] ?? '' );

$entra = wp_authenticate( $ced( 1 ), 'clave-' . $sufijo );
edu_assert( 'entra con cédula y su contraseña de siempre', $entra instanceof WP_User && $manual === $entra->ID );
edu_assert( 'el usuario viejo ya no existe', is_wp_error( wp_authenticate( "lc_manual_{$sufijo}", 'clave-' . $sufijo ) ) );
$por_mail = wp_authenticate( "lc.manual.{$sufijo}@ejemplo.test", 'clave-' . $sufijo );
edu_assert( 'el email sigue sirviendo', $por_mail instanceof WP_User && $manual === $por_mail->ID );

$fila = $wpdb->get_row( $wpdb->prepare( "SELECT old_value, new_value FROM {$p}audit WHERE id > %d AND action = 'usuario_renombrado' AND entity_id = %d", $audit_desde, $manual ) );
edu_assert( 'auditado con el usuario anterior (se puede deshacer)', $fila && false !== strpos( (string) $fila->old_value, "lc_manual_{$sufijo}" ), $fila ? (string) $fila->old_value : 'sin fila' );

/* ── Altas con la opción encendida ───────────────────────────────────────── */

edu_test_case( 'Altas con la opción encendida' );

$alta( $correos[1], $ced( 11 ) );
$u = get_user_by( 'email', $correos[1] );
edu_assert( 'alta manual nueva: el usuario es la cédula', $u && $ced( 11 ) === $u->user_login, $u ? $u->user_login : 'no creado' );

$alta( "lc.delsitio.{$sufijo}@ejemplo.test", $ced( 12 ) );
edu_assert( 'alta sobre una cuenta del sitio: conserva su usuario', "lc_delsitio_{$sufijo}" === edu_test_login( $del_sitio ) );
edu_assert( 'y queda marcada como ya existente', (bool) get_user_meta( $del_sitio, Edu_People_Service::META_CUENTA_AJENA, true ) );
get_userdata( $del_sitio )->remove_role( 'subscriber' ); // Aunque luego pierda su otro rol…
edu_assert_error( '…nunca se le cambia el usuario', Edu_People_Service::set_login_cedula( array( 'user_id' => $del_sitio ) ), 'cuenta_ajena' );

$tmp = wp_tempnam( 'edu-import' );
file_put_contents( $tmp, "cedula;nombres;apellidos;email;fecha_nacimiento;grado;paralelo\r\n{$ced( 13 )};Imp;Prueba;lc.importado.{$sufijo}@ejemplo.test;;6to Cedula;A\r\n" );
edu_test_handler( array( 'Edu_Student_Controller', 'handle_import_csv' ), 'edu_import_students_csv', array(), array( 'students_csv' => array( 'name' => 'x.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK ) ) );
unlink( $tmp );
edu_assert( 'importar sobre una cuenta del sitio: conserva su usuario y queda marcada', "lc_importado_{$sufijo}" === edu_test_login( $importado ) && (bool) get_user_meta( $importado, Edu_People_Service::META_CUENTA_AJENA, true ) );

/* ── Desde la ficha ──────────────────────────────────────────────────────── */

edu_test_case( 'Ficha del estudiante → casilla «Poner la cédula como usuario»' );

$guardar = function ( $id, $slug, $cedula, $marcar ) use ( $grado, $sufijo ) {
	$post = array( 'id' => $id, 'student_id' => $id, 'email' => "lc.{$slug}.{$sufijo}@ejemplo.test", 'first_name' => 'Ficha', 'last_name' => 'Prueba', 'cedula' => $cedula, 'grade_id' => $grado, 'status' => 'active' );
	if ( $marcar ) {
		$post['edu_login_cedula'] = '1';
	}
	return edu_test_handler( array( 'Edu_Student_Controller', 'handle_save' ), 'edu_save_student', $post );
};

$edu_pw_user = get_userdata( $de_ficha );
ob_start();
include EDU_PLUGIN_DIR . 'admin/views/_campo-password.php';
$html = ob_get_clean();
edu_assert( 'la ficha ofrece la casilla', false !== strpos( $html, 'name="edu_login_cedula"' ) );

$q = $guardar( $de_ficha_id, 'deficha', $ced( 20 ), false );
edu_assert( 'guardar sin marcarla no cambia el usuario', 'updated' === ( $q['status'] ?? '' ) && "lc_deficha_{$sufijo}" === edu_test_login( $de_ficha ), wp_json_encode( $q ) );

$q = $guardar( $de_ficha_id, 'deficha', $ced( 21 ), true );
edu_assert( 'marcada: el usuario pasa a ser la cédula que se acaba de guardar', 'updated' === ( $q['status'] ?? '' ) && '1' === ( $q['lc'] ?? '' ) && $ced( 21 ) === edu_test_login( $de_ficha ), wp_json_encode( $q ) . ' ' . edu_test_login( $de_ficha ) );

$edu_pw_user = get_userdata( $de_ficha );
ob_start();
include EDU_PLUGIN_DIR . 'admin/views/_campo-password.php';
$html = ob_get_clean();
edu_assert( 'después la ficha dice que ya es su cédula', false === strpos( $html, 'name="edu_login_cedula"' ) && false !== strpos( $html, 'Es su cédula' ) );

$edu_pw_user = get_userdata( $sitio );
ob_start();
include EDU_PLUGIN_DIR . 'admin/views/_campo-password.php';
$html = ob_get_clean();
edu_assert( 'cuenta del sitio: la ficha no ofrece la casilla', false === strpos( $html, 'name="edu_login_cedula"' ) && false !== strpos( $html, 'no se cambia' ) );

$q = $guardar( $sitio_id, 'sitio', $ced( 2 ), true );
edu_assert( 'y forzar la casilla tampoco la cambia', 'lc_cuenta_ajena' === ( $q['code'] ?? '' ) && "lc_sitio_{$sufijo}" === edu_test_login( $sitio ), wp_json_encode( $q ) );

/* ── Pantalla ────────────────────────────────────────────────────────────── */

edu_test_case( 'Pantalla de Cuentas' );

require_once ABSPATH . 'wp-admin/includes/template.php'; // submit_button() de la vista.
$_GET = array( 'edu_login_filter' => 'otro' );
ob_start();
include EDU_PLUGIN_DIR . 'admin/views/cuentas.php';
$html = ob_get_clean();
edu_assert( 'el filtro lista solo las que no entran con cédula', false !== strpos( $html, "lc_sitio_{$sufijo}" ) && false === strpos( $html, '<code>' . $ced( 1 ) . '</code>' ) );
edu_assert( 'avisa cuáles no se cambian', substr_count( $html, 'cuenta del sitio: no se cambia' ) >= 3, (string) substr_count( $html, 'cuenta del sitio: no se cambia' ) );
edu_assert( 'ofrece la acción masiva', false !== strpos( $html, 'value="login_cedula"' ) );

Edu_People_Service::set_login_cedula_option( array( 'institution_id' => $inst, 'activo' => false ) );
ob_start();
include EDU_PLUGIN_DIR . 'admin/views/cuentas.php';
$html = ob_get_clean();
edu_assert( 'apagada: no ofrece la acción y dice dónde activarla', false === strpos( $html, 'value="login_cedula"' ) && false !== strpos( $html, 'en Institución' ) );

edu_test_finish();
