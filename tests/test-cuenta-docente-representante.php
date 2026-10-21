<?php
/**
 * Un mismo email para el docente, su hijo estudiante y el representante.
 *
 * El docente y el representante son la misma persona (misma cédula): una sola
 * cuenta con los dos roles y el email real. El hijo tiene su propia cuenta con
 * un email provisional. Debe salir igual en cualquier orden de carga, por
 * importación o por el formulario manual, y sin mandar correos.
 *
 * - Los tres órdenes de importación.
 * - Alta manual de docente con el email del hijo, y luego importación como
 *   representante (login del docente ≠ cédula).
 * - Reparación: docente que el importador anterior dejó dentro de la cuenta
 *   del hijo.
 * - Un colegio no le quita el email a un estudiante de otro.
 * - Dos adultos con otra cédula no comparten cuenta en el alta manual.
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

$sufijo = strtolower( wp_generate_password( 6, false ) );
$base   = '96' . wp_rand( 10000, 99999 );   // Cédulas ficticias.
$c      = array();
foreach ( array( 's1', 't1', 's2', 't2', 's3', 't3', 's4', 't4', 's5', 't5', 's6', 'r6', 't7' ) as $n => $k ) {
	$c[ $k ] = $base . str_pad( (string) ( $n + 1 ), 3, '0', STR_PAD_LEFT );
}
$e = array();
foreach ( array( 1, 2, 3, 4, 5, 6 ) as $n ) {
	$e[ $n ] = 'familia' . $n . '.' . $sufijo . '@ejemplo.test';
}

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Familias ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'media', 'name' => '5to Prueba', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Vecino ' . $sufijo, 'regime' => 'sierra' ) );
$inst_b = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst_b, 'level' => 'basica', 'sub_level' => 'media', 'name' => '5to Vecino', 'paralelo' => 'A' ) );
$grado_b = (int) $wpdb->insert_id;

$audit_desde = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$p}audit" );

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $inst_b, $grado, $grado_b, $c, $e, $audit_desde, $admin ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$uids = array();
		foreach ( $c as $ced ) {
			$u = get_user_by( 'login', $ced );
			if ( $u ) {
				$uids[] = $u->ID;
			}
			foreach ( array( 'teachers', 'parents' ) as $t ) {
				$uids[] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$p}{$t} WHERE cedula = %s", $ced ) );
			}
		}
		foreach ( $e as $correo ) {
			$u = get_user_by( 'email', $correo );
			if ( $u ) {
				$uids[] = $u->ID;
			}
		}
		$sids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}students WHERE grade_id IN (%d, %d)", $grado, $grado_b ) );
		foreach ( $sids as $sid ) {
			$wpdb->delete( $p . 'parent_student', array( 'student_id' => $sid ) );
		}
		foreach ( $c as $ced ) {
			foreach ( array( 'teachers', 'parents', 'students' ) as $t ) {
				$wpdb->delete( $p . $t, array( 'cedula' => $ced ) );
			}
		}
		foreach ( array_unique( array_filter( $uids ) ) as $uid ) {
			if ( (int) $uid !== (int) $admin ) {
				wp_delete_user( $uid );
			}
		}
		$wpdb->delete( $p . 'grades', array( 'id' => $grado ) );
		$wpdb->delete( $p . 'grades', array( 'id' => $grado_b ) );
		$wpdb->delete( $p . 'institutions', array( 'id' => $inst ) );
		$wpdb->delete( $p . 'institutions', array( 'id' => $inst_b ) );
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$p}audit WHERE id > %d AND ( action LIKE %s OR action = 'email_transferido' )",
			$audit_desde,
			'%import%'
		) );
		foreach ( array( 'students', 'parents', 'teachers' ) as $k ) {
			delete_transient( 'edu_import_' . $k . '_' . $admin );
			delete_transient( 'edu_import_informe_' . $k . '_' . $admin );
		}
	}
);

edu_test_as( $admin, $inst );
$GLOBALS['edu_admin'] = $admin;
$GLOBALS['edu_inst']  = $inst;

// Ningún correo debe salir: se cuentan y no se envían.
$GLOBALS['edu_correos'] = array();
add_filter(
	'pre_wp_mail',
	function ( $r, $atts ) {
		$GLOBALS['edu_correos'][] = $atts['subject'] ?? '';
		return true;
	},
	10,
	2
);

/** Corre un handler real de importación y devuelve el resultado. */
function edu_test_importar( $clave, $contenido ) {
	$tmp = wp_tempnam( 'edu-import' );
	file_put_contents( $tmp, $contenido );

	$campos = array( 'students' => 'students_csv', 'parents' => 'parents_csv', 'teachers' => 'teachers_csv' );
	$_FILES[ $campos[ $clave ] ] = array( 'name' => 'x.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK );
	$_REQUEST['_wpnonce']        = wp_create_nonce( 'edu_import_' . $clave . '_csv' );
	$_POST                       = array();

	$cortar = function () {
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		if ( 'students' === $clave ) {
			Edu_Student_Controller::handle_import_csv();
		} elseif ( 'parents' === $clave ) {
			Edu_Parent_Controller::handle_import_csv();
		} else {
			Edu_Teacher_Controller::handle_import_csv();
		}
	} catch ( RuntimeException $ex ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );
	unlink( $tmp );
	edu_test_as( $GLOBALS['edu_admin'], $GLOBALS['edu_inst'] );

	return Edu_Import_Helper::obtener_resultado( $clave );
}

/** Alta manual (formulario de wp-admin). Devuelve la URL de redirección. */
function edu_test_alta_manual( $tipo, $datos ) {
	$_POST                = $datos;
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'teacher' === $tipo ? 'edu_save_teacher' : 'edu_save_parent' );

	$destino = '';
	$cortar  = function ( $url ) use ( &$destino ) {
		$destino = $url;
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		'teacher' === $tipo ? Edu_Teacher_Controller::handle_save() : Edu_Parent_Controller::handle_save();
	} catch ( RuntimeException $ex ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );
	$_POST = array();
	edu_test_as( $GLOBALS['edu_admin'], $GLOBALS['edu_inst'] );

	return $destino;
}

function edu_test_uid( $cedula ) {
	$u = get_user_by( 'login', $cedula );
	return $u ? (int) $u->ID : 0;
}

function edu_test_ficha_uid( $tabla, $cedula ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}edu_{$tabla} WHERE cedula = %s", $cedula ) );
}

function edu_test_roles( $uid ) {
	$u = $uid ? get_userdata( $uid ) : null;
	return $u ? array_values( array_filter( $u->roles, static fn( $r ) => str_starts_with( $r, 'edu_' ) ) ) : array();
}

/**
 * Comprobación común a cada familia: el adulto tiene una sola cuenta con los
 * dos roles y el email real; el hijo, la suya con email provisional.
 */
function edu_test_familia( $etiqueta, $ced_est, $ced_adulto, $correo ) {
	$hijo   = edu_test_ficha_uid( 'students', $ced_est );
	$doc    = edu_test_ficha_uid( 'teachers', $ced_adulto );
	$rep    = edu_test_ficha_uid( 'parents', $ced_adulto );
	$roles  = edu_test_roles( $doc );
	$rhijo  = edu_test_roles( $hijo );

	edu_assert( "$etiqueta: docente y representante en la misma cuenta", $doc && $doc === $rep, "doc=$doc rep=$rep" );
	edu_assert( "$etiqueta: esa cuenta tiene los dos roles", in_array( 'edu_docente', $roles, true ) && in_array( 'edu_padre', $roles, true ), implode( ',', $roles ) );
	edu_assert( "$etiqueta: el email real es del adulto", $doc && $correo === get_userdata( $doc )->user_email, $doc ? get_userdata( $doc )->user_email : '' );
	edu_assert( "$etiqueta: el hijo tiene cuenta aparte", $hijo && $hijo !== $doc );
	edu_assert( "$etiqueta: el hijo solo es estudiante", array( 'edu_estudiante' ) === $rhijo, implode( ',', $rhijo ) );
	edu_assert( "$etiqueta: el hijo con email provisional", $hijo && Edu_Import_Helper::email_provisional( $ced_est ) === get_userdata( $hijo )->user_email );
}

$cab_est = "cedula;nombres;apellidos;email;fecha_nacimiento;grado;paralelo\r\n";
$cab_rep = "cedula;nombres;apellidos;email;telefono;whatsapp;cedula_estudiante;parentesco\r\n";
$cab_doc = "cedula;nombres;apellidos;email;titulo;grado;paralelo;materia\r\n";

/** Filas de una familia: estudiante, docente y representante con el mismo email. */
function edu_test_filas( $ced_est, $ced_adulto, $correo ) {
	return array(
		'est' => "{$ced_est};Hijo;Familia Prueba;{$correo};;5to Prueba;A\r\n",
		'doc' => "{$ced_adulto};Papa;Familia Prueba;{$correo};Lic.;5to Prueba;A;Materia Inexistente\r\n",
		'rep' => "{$ced_adulto};Papa;Familia Prueba;{$correo};;;{$ced_est};padre\r\n",
	);
}

/* ── Los tres órdenes de importación ─────────────────────────────────────── */

edu_test_case( 'Estudiantes → Docentes → Representantes' );
$f = edu_test_filas( $c['s1'], $c['t1'], $e[1] );
edu_test_importar( 'students', $cab_est . $f['est'] );
edu_test_importar( 'teachers', $cab_doc . $f['doc'] );
edu_test_importar( 'parents', $cab_rep . $f['rep'] );
edu_test_familia( 'E→D→R', $c['s1'], $c['t1'], $e[1] );

edu_test_case( 'Docentes → Estudiantes → Representantes' );
$f = edu_test_filas( $c['s2'], $c['t2'], $e[2] );
edu_test_importar( 'teachers', $cab_doc . $f['doc'] );
edu_test_importar( 'students', $cab_est . $f['est'] );
edu_test_importar( 'parents', $cab_rep . $f['rep'] );
edu_test_familia( 'D→E→R', $c['s2'], $c['t2'], $e[2] );

edu_test_case( 'Estudiantes → Representantes → Docentes' );
$f = edu_test_filas( $c['s3'], $c['t3'], $e[3] );
edu_test_importar( 'students', $cab_est . $f['est'] );
edu_test_importar( 'parents', $cab_rep . $f['rep'] );
edu_test_importar( 'teachers', $cab_doc . $f['doc'] );
edu_test_familia( 'E→R→D', $c['s3'], $c['t3'], $e[3] );

/* ── Alta manual del docente con el email del hijo ───────────────────────── */

edu_test_case( 'Alta manual de docente con el email del hijo' );
$f = edu_test_filas( $c['s4'], $c['t4'], $e[4] );
edu_test_importar( 'students', $cab_est . $f['est'] );
$hijo4 = edu_test_ficha_uid( 'students', $c['s4'] );

$url = edu_test_alta_manual( 'teacher', array(
	'email' => $e[4], 'first_name' => 'Papa', 'last_name' => 'Familia Prueba', 'cedula' => $c['t4'], 'is_active' => '1',
) );
$doc4 = edu_test_ficha_uid( 'teachers', $c['t4'] );
edu_assert( 'el docente se guarda', false !== strpos( $url, 'status=updated' ), $url );
edu_assert( 'el docente NO queda dentro de la cuenta del hijo', $doc4 && $doc4 !== $hijo4 );
edu_assert( 'el hijo conserva su nombre', 'Hijo' === get_userdata( $hijo4 )->first_name );
edu_assert( 'al hijo no se le da el rol docente', array( 'edu_estudiante' ) === edu_test_roles( $hijo4 ), implode( ',', edu_test_roles( $hijo4 ) ) );

// Su login viene del email, no de la cédula: la importación lo reconoce igual.
edu_test_importar( 'parents', $cab_rep . $f['rep'] );
edu_test_familia( 'manual + import', $c['s4'], $c['t4'], $e[4] );

/* ── Reparación del daño del importador anterior ─────────────────────────── */

edu_test_case( 'Docente dentro de la cuenta del hijo (importador anterior)' );
$hijo5 = wp_insert_user( array( 'user_login' => $c['s5'], 'user_pass' => $c['s5'], 'user_email' => $e[5],
	'first_name' => 'Papa', 'last_name' => 'Familia Prueba', 'role' => 'edu_estudiante' ) );
get_userdata( $hijo5 )->add_role( 'edu_docente' );
$wpdb->insert( $p . 'students', array( 'user_id' => $hijo5, 'grade_id' => $grado, 'cedula' => $c['s5'], 'enrollment_date' => '2026-09-01', 'status' => 'active' ) );
$wpdb->insert( $p . 'teachers', array( 'user_id' => $hijo5, 'cedula' => $c['t5'], 'is_active' => 1 ) );
$tid5 = (int) $wpdb->insert_id;

$f   = edu_test_filas( $c['s5'], $c['t5'], $e[5] );
$res = edu_test_importar( 'teachers', $cab_doc . $f['doc'] );
$doc5 = edu_test_ficha_uid( 'teachers', $c['t5'] );
edu_assert( 'fila marcada como actualizada', in_array( 'actualizado', array_column( $res['detalle'] ?? array(), 'estado' ), true ), wp_json_encode( array_column( $res['detalle'] ?? array(), 'motivo' ) ) );
edu_assert( 'la ficha del docente es la misma (asignaciones intactas)', $tid5 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}teachers WHERE cedula = %s", $c['t5'] ) ) );
edu_assert( 'el docente tiene cuenta propia', $doc5 && $doc5 !== $hijo5 );
edu_assert( 'al hijo se le quita el rol docente', array( 'edu_estudiante' ) === edu_test_roles( $hijo5 ), implode( ',', edu_test_roles( $hijo5 ) ) );
edu_assert( 'separación auditada', (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}audit WHERE id > %d AND action = 'import_separa_docente'", $audit_desde ) ) );
edu_test_importar( 'parents', $cab_rep . $f['rep'] );
edu_test_familia( 'reparado', $c['s5'], $c['t5'], $e[5] );

/* ── Otra institución ────────────────────────────────────────────────────── */

edu_test_case( 'No se toca a un estudiante de otro colegio' );
$vecino = wp_insert_user( array( 'user_login' => $c['s6'], 'user_pass' => $c['s6'], 'user_email' => $e[6], 'first_name' => 'Vecino', 'role' => 'edu_estudiante' ) );
$wpdb->insert( $p . 'students', array( 'user_id' => $vecino, 'grade_id' => $grado_b, 'cedula' => $c['s6'], 'enrollment_date' => '2026-09-01', 'status' => 'active' ) );

edu_test_importar( 'parents', $cab_rep . "{$c['r6']};Otra;Persona Prueba;{$e[6]};;;{$c['s1']};madre\r\n" );
$r6 = edu_test_ficha_uid( 'parents', $c['r6'] );
edu_assert( 'el estudiante del otro colegio conserva su email', $e[6] === get_userdata( $vecino )->user_email );
edu_assert( 'el representante queda con email provisional', $r6 && Edu_Import_Helper::email_provisional( $c['r6'] ) === get_userdata( $r6 )->user_email );

$url = edu_test_alta_manual( 'parent', array(
	'email' => $e[6], 'first_name' => 'Otra', 'last_name' => 'Persona Prueba', 'cedula' => $c['t7'],
) );
edu_assert( 'alta manual con ese email: rechazada', false !== strpos( $url, 'code=email_otra_persona' ), $url );
edu_assert( 'y el estudiante del otro colegio sigue igual', $e[6] === get_userdata( $vecino )->user_email );

/* ── Dos adultos distintos con el mismo email ────────────────────────────── */

edu_test_case( 'Alta manual: otro adulto con el email del docente' );
$url = edu_test_alta_manual( 'teacher', array(
	'email' => $e[1], 'first_name' => 'Mama', 'last_name' => 'Familia Prueba', 'cedula' => $c['t7'], 'is_active' => '1',
) );
edu_assert( 'rechazada: no se junta con la cuenta de otra persona', false !== strpos( $url, 'code=email_otra_persona' ), $url );
edu_assert( 'la cuenta del docente 1 sigue con un solo nombre', 'Papa' === get_userdata( edu_test_uid( $c['t1'] ) )->first_name );

/* ── Correos ─────────────────────────────────────────────────────────────── */

edu_test_case( 'Sin correos' );
edu_assert( 'no se envió ningún aviso de cambio de email', array() === $GLOBALS['edu_correos'], implode( ' | ', $GLOBALS['edu_correos'] ) );

edu_test_finish();
