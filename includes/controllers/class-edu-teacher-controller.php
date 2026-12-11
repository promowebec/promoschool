<?php
/**
 * Controller: ABM de docentes (wp_edu_teachers + WP user con rol edu_docente).
 *
 * @package SistemaEducativo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Edu_Teacher_Controller {

	public static function handle_save() {
		check_admin_referer( 'edu_save_teacher' );
		self::guard();

		$institution_id = Edu_Context::current_institution_id();
		$id             = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;

		global $wpdb;
		$t = $wpdb->prefix . 'edu_teachers';

		$email      = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$first_name = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
		$last_name  = sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) );
		$cedula     = sanitize_text_field( wp_unslash( $_POST['cedula'] ?? '' ) );
		$phone      = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$title      = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$hire_date  = sanitize_text_field( wp_unslash( $_POST['hire_date'] ?? '' ) );
		$is_active  = ! empty( $_POST['is_active'] ) ? 1 : 0;

		if ( ! is_email( $email ) ) {
			self::redirect( array( 'action' => $id ? 'edit' : 'new', 'id' => $id, 'status' => 'error', 'code' => 'email_invalid' ) );
		}

		// La contraseña no se sanea (cualquier carácter es válido): solo se le quitan las barras.
		$password = isset( $_POST['edu_password'] ) ? (string) wp_unslash( $_POST['edu_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' !== $password ) {
			$pw_ok = Edu_People_Service::password_check( 0, $password );
			if ( is_wp_error( $pw_ok ) ) {
				self::redirect( array( 'action' => $id ? 'edit' : 'new', 'id' => $id, 'status' => 'error', 'code' => $pw_ok->get_error_code() ) );
			}
		}
		if ( '' === $first_name || '' === $last_name ) {
			self::redirect( array( 'action' => $id ? 'edit' : 'new', 'id' => $id, 'status' => 'error', 'code' => 'name_required' ) );
		}

		if ( $id > 0 ) {
			$teacher = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ) );
			if ( ! $teacher ) {
				self::redirect( array( 'status' => 'error', 'code' => 'not_found' ) );
			}
			if ( ! self::user_belongs_to_institution( $teacher->user_id, $institution_id ) ) {
				wp_die( esc_html__( 'Sin permiso para editar este docente.', 'sistema-educativo' ) );
			}
			$user_id = (int) $teacher->user_id;

			// Antes de guardar nada: ¿se le puede cambiar la contraseña a esta cuenta?
			if ( '' !== $password ) {
				$pw_ok = Edu_People_Service::password_check( $user_id, $password );
				if ( is_wp_error( $pw_ok ) ) {
					self::redirect( array( 'action' => 'edit', 'id' => $id, 'status' => 'error', 'code' => $pw_ok->get_error_code() ) );
				}
			}

			// Cédula única (excluyendo el propio registro).
			if ( $cedula && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE cedula = %s AND id <> %d", $cedula, $id ) ) ) {
				self::redirect( array( 'action' => 'edit', 'id' => $id, 'status' => 'error', 'code' => 'cedula_duplicate' ) );
			}

			$update = wp_update_user( array(
				'ID'           => $user_id,
				'first_name'   => $first_name,
				'last_name'    => $last_name,
				'display_name' => trim( $first_name . ' ' . $last_name ),
				'user_email'   => $email,
			) );
			if ( is_wp_error( $update ) ) {
				self::redirect( array( 'action' => 'edit', 'id' => $id, 'status' => 'error', 'code' => 'user_update_failed' ) );
			}
		} else {
			// Cédula única.
			if ( $cedula && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE cedula = %s", $cedula ) ) ) {
				self::redirect( array( 'action' => 'new', 'status' => 'error', 'code' => 'cedula_duplicate' ) );
			}

			// Misma cédula = misma persona (p. ej. un representante que es docente).
			// El email de un estudiante pasa al docente; nunca se junta con él.
			$cuenta = Edu_Import_Helper::cuenta_para_alta_manual( $cedula, $email, $institution_id, 'edu_docente' );
			if ( is_wp_error( $cuenta ) ) {
				self::redirect( array( 'action' => 'new', 'status' => 'error', 'code' => $cuenta->get_error_code() ) );
			}
			$existing = $cuenta['usuario'];

			if ( $existing ) {
				$user_id = (int) $existing->ID;
				Edu_People_Service::marcar_si_ajena( $existing );
				$existing->add_role( 'edu_docente' );
				wp_update_user( array(
					'ID'         => $user_id,
					'first_name' => $first_name,
					'last_name'  => $last_name,
				) );
			} else {
				$user_id = wp_insert_user( array(
					'user_login'   => Edu_People_Service::login_para_alta( $cedula, self::generate_username( $email ) ),
					'user_email'   => $email,
					'user_pass'    => wp_generate_password( 16, true, true ),
					'first_name'   => $first_name,
					'last_name'    => $last_name,
					'display_name' => trim( $first_name . ' ' . $last_name ),
					'role'         => 'edu_docente',
				) );
				if ( is_wp_error( $user_id ) ) {
					if ( $cuenta['cedido'] ) {
						Edu_Import_Helper::cambiar_email_sin_aviso( (int) $cuenta['cedido']->ID, $email );
					}
					self::redirect( array( 'action' => 'new', 'status' => 'error', 'code' => 'user_create_failed' ) );
				}
			}

			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE user_id = %d", $user_id ) ) ) {
				self::redirect( array( 'action' => 'new', 'status' => 'error', 'code' => 'already_teacher' ) );
			}
		}

		update_user_meta( $user_id, 'edu_institution_id', $institution_id );

		$data = array(
			'user_id'   => $user_id,
			'cedula'    => $cedula ?: null,
			'phone'     => $phone ?: null,
			'title'     => $title ?: null,
			'hire_date' => $hire_date ?: null,
			'is_active' => $is_active,
		);
		$formats = array( '%d', '%s', '%s', '%s', '%s', '%d' );

		if ( $id > 0 ) {
			$wpdb->update( $t, $data, array( 'id' => $id ), $formats, array( '%d' ) );
			$saved_id = $id;
		} else {
			$wpdb->insert( $t, $data, $formats );
			$saved_id = (int) $wpdb->insert_id;
		}

		$extra = array();
		if ( '' !== $password ) {
			$pw = Edu_People_Service::set_password( array( 'user_id' => $user_id, 'password' => $password ) );
			if ( is_wp_error( $pw ) ) {
				self::redirect( array( 'action' => 'edit', 'id' => $saved_id, 'status' => 'error', 'code' => $pw->get_error_code() ) );
			}
			$extra['pw'] = 1;
		}

		// La cédula como usuario de ingreso, si se marcó en la ficha (la valida el servicio).
		if ( ! empty( $_POST['edu_login_cedula'] ) ) {
			$lc = Edu_People_Service::set_login_cedula( array( 'user_id' => $user_id ) );
			if ( is_wp_error( $lc ) ) {
				self::redirect( array( 'action' => 'edit', 'id' => $saved_id, 'status' => 'error', 'code' => 'lc_' . $lc->get_error_code() ) );
			}
			$extra['lc'] = 1;
		}

		self::redirect( array_merge( array( 'action' => 'edit', 'id' => $saved_id, 'status' => 'updated' ), $extra ) );
	}

	public static function handle_delete() {
		check_admin_referer( 'edu_delete_teacher' );
		self::guard();

		$institution_id = Edu_Context::current_institution_id();
		$id             = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$delete_wp_user = ! empty( $_POST['delete_wp_user'] );

		global $wpdb;
		$t = $wpdb->prefix . 'edu_teachers';

		$teacher = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ) );
		if ( ! $teacher ) {
			self::redirect( array( 'status' => 'error', 'code' => 'not_found' ) );
		}
		if ( ! self::user_belongs_to_institution( $teacher->user_id, $institution_id ) ) {
			wp_die( esc_html__( 'Sin permiso.', 'sistema-educativo' ) );
		}

		$user = get_user_by( 'id', $teacher->user_id );
		if ( $user ) {
			$user->remove_role( 'edu_docente' );
		}
		delete_user_meta( $teacher->user_id, 'edu_institution_id' );

		$wpdb->delete( $t, array( 'id' => $id ), array( '%d' ) );

		if ( $delete_wp_user ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $teacher->user_id );
		}

		self::redirect( array( 'status' => 'deleted' ) );
	}

	// -------------------------------------------------------------------------
	// Importación masiva CSV
	// -------------------------------------------------------------------------

	public static function handle_download_template(): void {
		check_admin_referer( 'edu_download_teachers_template' );
		self::guard();

		$institution_id = Edu_Context::current_institution_id();
		global $wpdb;
		$p = $wpdb->prefix . 'edu_';

		$inst    = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$p}institutions WHERE id = %d", $institution_id ) );
		$period  = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$p}periods WHERE institution_id = %d AND is_active = 1 LIMIT 1", $institution_id ) );
		$grados  = $wpdb->get_results( $wpdb->prepare( "SELECT name, paralelo FROM {$p}grades WHERE institution_id = %d ORDER BY sub_level, name, paralelo LIMIT 15", $institution_id ) );
		$materias = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT name FROM {$p}subjects WHERE institution_id = %d ORDER BY name", $institution_id ) );

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="plantilla_docentes.csv"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv( $out, array( '# Institución: ' . ( $inst->name ?? '' ) . ' (ID: ' . $institution_id . ')' ) );
		fputcsv( $out, array( '# Período activo: ' . ( $period->name ?? '(ninguno — crea un período activo primero)' ) ) );
		fputcsv( $out, array( '# IMPORTANTE: una fila por asignación. El mismo docente en varias materias/grados = varias filas con la misma cédula.' ) );
		fputcsv( $out, array( '# Contraseña inicial = cédula del docente.' ) );
		fputcsv( $out, array( 'cedula', 'nombres', 'apellidos', 'email', 'telefono', 'titulo', 'grado', 'paralelo', 'materia' ) );

		$gej = ! empty( $grados ) ? $grados[0]->name   : '5to EGB';
		$pej = ! empty( $grados ) ? $grados[0]->paralelo : 'A';
		$mej = ! empty( $materias ) ? $materias[0]->name : 'Matemática';
		$mej2 = count( $materias ) > 1 ? $materias[1]->name : 'Lengua y Literatura';

		fputcsv( $out, array( '1712345678', 'Juan Carlos', 'Pérez López',  'jperez@escuela.edu.ec',  '0991234567', 'Lcdo.', $gej, $pej, $mej ) );
		fputcsv( $out, array( '1712345678', 'Juan Carlos', 'Pérez López',  'jperez@escuela.edu.ec',  '',           '',      $gej, $pej, $mej2 ) );
		fputcsv( $out, array( '1787654321', 'María Elena', 'García Mora',  'mgarcia@escuela.edu.ec', '0987654321', 'Mgtr.', $gej, $pej, $mej ) );

		fputcsv( $out, array() );
		fputcsv( $out, array( '--- GRADOS REGISTRADOS EN ESTA INSTITUCIÓN ---' ) );
		foreach ( $grados as $g ) {
			fputcsv( $out, array( '', $g->name, $g->paralelo ) );
		}
		fputcsv( $out, array( '--- MATERIAS DISPONIBLES (nombres exactos) ---' ) );
		foreach ( $materias as $m ) {
			fputcsv( $out, array( '', $m->name ) );
		}
		fputcsv( $out, array( '--- TÍTULO: Lcdo. · Lcda. · Ing. · Dr. · Dra. · MSc. · PhD. ---' ) );

		fclose( $out );
		exit;
	}

	public static function handle_import_csv(): void {
		check_admin_referer( 'edu_import_teachers_csv' );
		self::guard();

		$institution_id = Edu_Context::current_institution_id();

		if ( empty( $_FILES['teachers_csv']['tmp_name'] ) || UPLOAD_ERR_OK !== (int) $_FILES['teachers_csv']['error'] ) {
			Edu_Import_Helper::guardar_resultado( 'teachers', array( 'error_fatal' => __( 'No se recibió ningún archivo.', 'sistema-educativo' ) ) );
			self::redirect( array( 'status' => 'imported' ) );
		}

		$ext = strtolower( pathinfo( sanitize_file_name( $_FILES['teachers_csv']['name'] ), PATHINFO_EXTENSION ) );
		if ( 'csv' !== $ext ) {
			Edu_Import_Helper::guardar_resultado( 'teachers', array( 'error_fatal' => __( 'Solo se aceptan archivos .csv.', 'sistema-educativo' ) ) );
			self::redirect( array( 'status' => 'imported' ) );
		}

		global $wpdb;
		$p = $wpdb->prefix . 'edu_';

		$period_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$p}periods WHERE institution_id = %d AND is_active = 1 LIMIT 1",
			$institution_id
		) );

		$inserted     = 0;
		$asignaciones = 0;
		$skipped      = 0;
		$detalle      = array();
		$row_num      = 0;
		$cedula_cache = array(); // cedula → teacher_id

		$handle = Edu_Import_Helper::abrir_csv( $_FILES['teachers_csv']['tmp_name'] );

		/*
		 * Posición de cada columna. Con cabecera se toma de ella, así que el orden
		 * da igual y `telefono` y `titulo` pueden faltar. Sin cabecera: 9 columnas
		 * (plantilla) u 8 sin `telefono`.
		 */
		$con_tel   = array_flip( array( 'cedula', 'nombres', 'apellidos', 'email', 'telefono', 'titulo', 'grado', 'paralelo', 'materia' ) );
		$sin_tel   = array_flip( array( 'cedula', 'nombres', 'apellidos', 'email', 'titulo', 'grado', 'paralelo', 'materia' ) );
		$cabecera  = null;
		$requeridas = array( 'cedula', 'nombres', 'apellidos', 'grado', 'paralelo', 'materia' );

		while ( false !== ( $row = Edu_Import_Helper::leer_fila( $handle ) ) ) {
			$row_num++;
			if ( 'cedula' === strtolower( trim( $row[0] ?? '' ) ) && 'nombres' === strtolower( trim( $row[1] ?? '' ) ) ) {
				$cabecera = array_flip( array_map( static fn( $c ) => strtolower( trim( $c ) ), $row ) );
				$faltan   = array_diff( $requeridas, array_keys( $cabecera ) );
				if ( $faltan ) {
					Edu_Import_Helper::guardar_resultado( 'teachers', array(
						/* translators: %s: columnas que faltan */
						'error_fatal' => sprintf( __( 'A la cabecera del archivo le faltan columnas: %s.', 'sistema-educativo' ), implode( ', ', $faltan ) ),
					) );
					fclose( $handle );
					self::redirect( array( 'status' => 'imported' ) );
				}
				continue;
			}
			if ( Edu_Import_Helper::es_fila_meta( $row ) ) {
				continue;
			}

			if ( $cabecera ) {
				$pos = $cabecera;
			} elseif ( count( $row ) >= 9 ) {
				$pos = $con_tel;
			} elseif ( 8 === count( $row ) ) {
				$pos = $sin_tel;
			} else {
				Edu_Import_Helper::detalle( $detalle, $row_num, 'error', sanitize_text_field( trim( $row[0] ) ), '',
					/* translators: %d: columnas encontradas */
					sprintf( __( 'Faltan columnas: se necesitan 9 (u 8 sin telefono) y la fila tiene %d.', 'sistema-educativo' ), count( $row ) ) );
				continue;
			}
			$col = static fn( $nombre ) => isset( $pos[ $nombre ] ) ? trim( (string) ( $row[ $pos[ $nombre ] ] ?? '' ) ) : '';

			$cedula    = sanitize_text_field( $col( 'cedula' ) );
			$nombres   = sanitize_text_field( $col( 'nombres' ) );
			$apellidos = sanitize_text_field( $col( 'apellidos' ) );
			$email     = sanitize_email( $col( 'email' ) );
			$telefono  = sanitize_text_field( $col( 'telefono' ) );
			$titulo    = sanitize_text_field( $col( 'titulo' ) );
			$grado_n   = sanitize_text_field( $col( 'grado' ) );
			$paralelo  = strtoupper( sanitize_text_field( $col( 'paralelo' ) ) );
			$materia_n = sanitize_text_field( $col( 'materia' ) );
			$nombre    = trim( $apellidos . ' ' . $nombres );
			$creado    = false; // El docente se creó en esta fila.

			if ( ! $cedula || ! $nombres || ! $apellidos ) {
				Edu_Import_Helper::detalle( $detalle, $row_num, 'error', $cedula, $nombre, __( 'Cédula, nombres y apellidos son obligatorios.', 'sistema-educativo' ) );
				continue;
			}

			// Crear o reutilizar docente.
			if ( ! isset( $cedula_cache[ $cedula ] ) ) {
				$existing_t = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id FROM {$p}teachers WHERE cedula = %s", $cedula ) );

				if ( $existing_t ) {
					$teacher_id = (int) $existing_t->id;

					// Reparación: el importador anterior podía dejar al docente dentro
					// de la cuenta de un estudiante que tenía su mismo email.
					$sep = Edu_Import_Helper::separar_de_estudiante( 'teachers', $teacher_id, (int) $existing_t->user_id, $cedula, $nombres, $apellidos, $email );
					if ( is_wp_error( $sep ) ) {
						Edu_Import_Helper::detalle( $detalle, $row_num, 'error', $cedula, $nombre,
							__( 'Comparte la cuenta de un estudiante y no se pudo separar.', 'sistema-educativo' )
							. ' ' . $sep->get_error_message() );
						continue;
					}
					if ( $sep ) {
						Edu_Import_Helper::detalle( $detalle, $row_num, 'actualizado', $cedula, $nombre, sprintf(
							/* translators: %s: cédula del estudiante */
							__( 'Estaba dentro de la cuenta del estudiante %s: ahora tiene cuenta propia (si es nueva, usuario y contraseña = su cédula). Sus asignaciones se conservan.', 'sistema-educativo' ),
							$sep['estudiante']
						) );
					}
				} else {
					$user_id = Edu_Import_Helper::crear_usuario( $cedula, $nombres, $apellidos, $email, 'edu_docente' );
					if ( is_wp_error( $user_id ) ) {
						Edu_Import_Helper::detalle( $detalle, $row_num, 'error', $cedula, $nombre, $user_id->get_error_message() );
						continue;
					}
					update_user_meta( $user_id, 'edu_institution_id', $institution_id );

					$exists_by_uid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}teachers WHERE user_id = %d", $user_id ) );
					if ( $exists_by_uid ) {
						$teacher_id = $exists_by_uid;
					} else {
						$wpdb->insert(
							"{$p}teachers",
							array(
								'user_id'   => $user_id,
								'cedula'    => $cedula,
								'phone'     => $telefono ?: null,
								'title'     => $titulo ?: null,
								'hire_date' => current_time( 'Y-m-d' ),
								'is_active' => 1,
							),
							array( '%d', '%s', '%s', '%s', '%s', '%d' )
						);
						$teacher_id = (int) $wpdb->insert_id;
						$inserted++;
						$creado = true;
					}
				}
				$cedula_cache[ $cedula ] = $teacher_id;
			} else {
				$teacher_id = $cedula_cache[ $cedula ];
			}

			// Si el docente se creó pero la asignación falla, el informe lo dice.
			$prefijo = $creado ? __( 'Docente creado, pero sin asignación:', 'sistema-educativo' ) . ' ' : '';

			// Resolver grade_id.
			$grade_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$p}grades WHERE institution_id = %d AND name = %s AND paralelo = %s",
				$institution_id, $grado_n, $paralelo
			) );
			if ( ! $grade_id ) {
				/* translators: 1: grado, 2: paralelo */
				Edu_Import_Helper::detalle( $detalle, $row_num, 'error', $cedula, $nombre, $prefijo . sprintf( __( 'grado "%1$s %2$s" no encontrado.', 'sistema-educativo' ), $grado_n, $paralelo ) );
				$skipped++;
				continue;
			}

			/*
			 * Resolver subject_id SOLO en la institución activa: antes se buscaba en
			 * todas, y con dos colegios con una materia del mismo nombre se podía
			 * asignar la del otro. Si hay más de una con ese nombre, gana la que
			 * está en el pensum del grado.
			 */
			$subject_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT s.id FROM {$p}subjects s
				 LEFT JOIN {$p}grade_subjects gs ON gs.subject_id = s.id AND gs.grade_id = %d
				 WHERE s.institution_id = %d AND s.name = %s
				 ORDER BY gs.id IS NULL, s.id
				 LIMIT 1",
				$grade_id, $institution_id, $materia_n
			) );
			if ( ! $subject_id ) {
				/* translators: %s: materia */
				Edu_Import_Helper::detalle( $detalle, $row_num, 'error', $cedula, $nombre, $prefijo . sprintf( __( 'materia "%s" no encontrada.', 'sistema-educativo' ), $materia_n ) );
				$skipped++;
				continue;
			}

			// Período activo requerido.
			if ( ! $period_id ) {
				Edu_Import_Helper::detalle( $detalle, $row_num, 'error', $cedula, $nombre, $prefijo . __( 'no hay período activo.', 'sistema-educativo' ) );
				$skipped++;
				continue;
			}

			// Crear asignación (omitir duplicado).
			$dup = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$p}teacher_assignments WHERE teacher_id=%d AND grade_id=%d AND subject_id=%d AND period_id=%d",
				$teacher_id, $grade_id, $subject_id, $period_id
			) );
			/* translators: 1: materia, 2: grado, 3: paralelo */
			$asignacion = sprintf( __( '%1$s en %2$s %3$s', 'sistema-educativo' ), $materia_n, $grado_n, $paralelo );
			if ( $dup ) {
				$skipped++;
				Edu_Import_Helper::detalle( $detalle, $row_num, $creado ? 'importado' : 'omitido', $cedula, $nombre,
					/* translators: %s: asignación */
					sprintf( __( 'La asignación %s ya existía.', 'sistema-educativo' ), $asignacion ) );
				continue;
			}

			$wpdb->insert(
				"{$p}teacher_assignments",
				array(
					'teacher_id' => $teacher_id,
					'grade_id'   => $grade_id,
					'subject_id' => $subject_id,
					'period_id'  => $period_id,
					'is_active'  => 1,
				),
				array( '%d', '%d', '%d', '%d', '%d' )
			);
			$asignaciones++;
			Edu_Import_Helper::detalle( $detalle, $row_num, 'importado', $cedula, $nombre,
				( $creado ? __( 'Docente creado.', 'sistema-educativo' ) : __( 'Docente ya registrado.', 'sistema-educativo' ) )
				/* translators: %s: asignación */
				. ' ' . sprintf( __( 'Asignación creada: %s.', 'sistema-educativo' ), $asignacion ) );
		}
		fclose( $handle );

		Edu_Audit::log( 'import_teachers_csv', 'teacher', null, null, array(
			'importados'   => $inserted,
			'asignaciones' => $asignaciones,
			'omitidos'     => $skipped,
			'errores'      => count( array_filter( $detalle, static fn( $d ) => 'error' === $d['estado'] ) ),
		) );

		Edu_Import_Helper::guardar_resultado( 'teachers', array(
			'inserted'     => $inserted,
			'asignaciones' => $asignaciones,
			'skipped'      => $skipped,
			'detalle'      => $detalle,
		) );
		self::redirect( array( 'status' => 'imported' ) );
	}

	private static function user_belongs_to_institution( $user_id, $institution_id ) {
		if ( Edu_Context::is_superadmin_editorial() ) {
			return true;
		}
		$bound = (int) get_user_meta( $user_id, 'edu_institution_id', true );
		return $bound === (int) $institution_id;
	}

	private static function generate_username( $email ) {
		$base     = sanitize_user( strstr( $email, '@', true ), true );
		$username = $base ?: 'docente';
		$i        = 1;
		while ( username_exists( $username ) ) {
			$username = $base . $i++;
		}
		return $username;
	}

	private static function guard() {
		if ( ! Edu_Context::can( 'edu_view_all' ) ) {
			wp_die( esc_html__( 'Sin permiso.', 'sistema-educativo' ) );
		}
		if ( ! Edu_Context::current_institution_id() ) {
			wp_die( esc_html__( 'No hay institución activa.', 'sistema-educativo' ) );
		}
	}

	private static function redirect( $args = array() ) {
		$args = array_merge( array( 'page' => 'edu-docentes' ), $args );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
