<?php
/**
 * Carga bajo demanda de las clases del plugin.
 *
 * Antes el archivo principal hacía `require_once` de las 77 clases en cada
 * visita, incluso en las páginas públicas que no usan ninguna. Ahora PHP
 * carga cada archivo la primera vez que el código nombra su clase: una página
 * del tema solo lee lo que necesita para arrancar, y los controllers, servicios
 * y portales se cargan cuando un formulario, una ruta o un shortcode los usa.
 *
 * El mapa es explícito, no se deduce del nombre: las carpetas no siguen una
 * regla única (Edu_Modules vive en class-edu-modules-helper.php). Al crear una
 * clase nueva hay que agregarla aquí; tests/test-arranque.php comprueba que
 * cada archivo de clase del plugin esté en el mapa.
 *
 * @package SistemaEducativo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Edu_Autoloader {

	/** Clase → archivo, relativo a EDU_PLUGIN_DIR. */
	const MAPA = array(
		// Núcleo.
		'Edu_Loader'                     => 'includes/class-edu-loader.php',
		'Edu_I18n'                       => 'includes/class-edu-i18n.php',
		'Edu_Roles'                      => 'includes/class-edu-roles.php',
		'Edu_Context'                    => 'includes/class-edu-context.php',
		'Edu_Activator'                  => 'includes/class-edu-activator.php',
		'Edu_Deactivator'                => 'includes/class-edu-deactivator.php',
		'Edu_Audit'                      => 'includes/class-edu-audit.php',
		'Edu_Plan'                       => 'includes/class-edu-plan.php',
		'Edu_PWA'                        => 'includes/class-edu-pwa.php',
		'Edu_Spa'                        => 'includes/class-edu-spa.php',

		// Helpers.
		'Edu_Import_Helper'              => 'includes/helpers/class-edu-import-helper.php',
		'Edu_Modules'                    => 'includes/helpers/class-edu-modules-helper.php',
		'Edu_Qualitativa_Helper'         => 'includes/helpers/class-edu-qualitativa-helper.php',

		// Servicios.
		'Edu_Service'                    => 'includes/services/class-edu-service.php',
		'Edu_Activity_Service'           => 'includes/services/class-edu-activity-service.php',
		'Edu_Announcement_Service'       => 'includes/services/class-edu-announcement-service.php',
		'Edu_Assignment_Service'         => 'includes/services/class-edu-assignment-service.php',
		'Edu_Attendance_Service'         => 'includes/services/class-edu-attendance-service.php',
		'Edu_Catalog_Service'            => 'includes/services/class-edu-catalog-service.php',
		'Edu_Certificate_Service'        => 'includes/services/class-edu-certificate-service.php',
		'Edu_Curriculum_Service'         => 'includes/services/class-edu-curriculum-service.php',
		'Edu_File_Service'               => 'includes/services/class-edu-file-service.php',
		'Edu_Gradebook_Service'          => 'includes/services/class-edu-gradebook-service.php',
		'Edu_Payment_Service'            => 'includes/services/class-edu-payment-service.php',
		'Edu_People_Service'             => 'includes/services/class-edu-people-service.php',
		'Edu_Report_Service'             => 'includes/services/class-edu-report-service.php',
		'Edu_Score_Service'              => 'includes/services/class-edu-score-service.php',
		'Edu_Submission_Service'         => 'includes/services/class-edu-submission-service.php',
		'Edu_Trimester_Score_Service'    => 'includes/services/class-edu-trimester-score-service.php',

		// Controllers de wp-admin.
		'Edu_Account_Controller'         => 'includes/controllers/class-edu-account-controller.php',
		'Edu_Announcement_Controller'    => 'includes/controllers/class-edu-announcement-controller.php',
		'Edu_Assignment_Controller'      => 'includes/controllers/class-edu-assignment-controller.php',
		'Edu_Assignment_Task_Controller' => 'includes/controllers/class-edu-assignment-task-controller.php',
		'Edu_Attendance_Controller'      => 'includes/controllers/class-edu-attendance-controller.php',
		'Edu_Boletin_Controller'         => 'includes/controllers/class-edu-boletin-controller.php',
		'Edu_Curriculum_Controller'      => 'includes/controllers/class-edu-curriculum-controller.php',
		'Edu_Grade_Controller'           => 'includes/controllers/class-edu-grade-controller.php',
		'Edu_Institution_Controller'     => 'includes/controllers/class-edu-institution-controller.php',
		'Edu_Parent_Controller'          => 'includes/controllers/class-edu-parent-controller.php',
		'Edu_Payment_Controller'         => 'includes/controllers/class-edu-payment-controller.php',
		'Edu_Period_Controller'          => 'includes/controllers/class-edu-period-controller.php',
		'Edu_Score_Controller'           => 'includes/controllers/class-edu-score-controller.php',
		'Edu_Settings_Controller'        => 'includes/controllers/class-edu-settings-controller.php',
		'Edu_Student_Controller'         => 'includes/controllers/class-edu-student-controller.php',
		'Edu_Subject_Controller'         => 'includes/controllers/class-edu-subject-controller.php',
		'Edu_Submission_Controller'      => 'includes/controllers/class-edu-submission-controller.php',
		'Edu_Teacher_Controller'         => 'includes/controllers/class-edu-teacher-controller.php',
		'Edu_Trimester_Score_Controller' => 'includes/controllers/class-edu-trimester-score-controller.php',
		'Edu_Year_Score_Controller'      => 'includes/controllers/class-edu-year-score-controller.php',

		// API REST edu/v1.
		'Edu_Api'                        => 'includes/api/class-edu-api.php',
		'Edu_Api_Auth'                   => 'includes/api/class-edu-api-auth.php',
		'Edu_Api_Jwt'                    => 'includes/api/class-edu-api-jwt.php',
		'Edu_Api_Activity_Routes'        => 'includes/api/routes/class-edu-api-activity-routes.php',
		'Edu_Api_Auth_Routes'            => 'includes/api/routes/class-edu-api-auth-routes.php',
		'Edu_Api_Catalog_Routes'         => 'includes/api/routes/class-edu-api-catalog-routes.php',
		'Edu_Api_Gradebook_Routes'       => 'includes/api/routes/class-edu-api-gradebook-routes.php',
		'Edu_Api_Me_Routes'              => 'includes/api/routes/class-edu-api-me-routes.php',
		'Edu_Api_Report_Routes'          => 'includes/api/routes/class-edu-api-report-routes.php',
		'Edu_Api_Write_Routes'           => 'includes/api/routes/class-edu-api-write-routes.php',

		// Módulos.
		'Edu_Boletin_Generator'          => 'modules/boletines/class-edu-boletin-generator.php',
		'Edu_Certificado_Generator'      => 'modules/boletines/class-edu-certificado-generator.php',
		'Edu_Grade_Calculator'           => 'modules/calificaciones/class-edu-grade-calculator.php',
		'Edu_Payment_Manager'            => 'modules/pagos/class-edu-payment-manager.php',
		'Edu_Payphone'                   => 'modules/pagos/class-edu-payphone.php',
		'Edu_Mineduc_Exporter'           => 'modules/reportes/class-edu-mineduc-exporter.php',
		'Edu_Xlsx_Writer'                => 'modules/reportes/class-edu-xlsx-writer.php',
		'Edu_Whatsapp'                   => 'modules/whatsapp/class-edu-whatsapp.php',
		'Edu_Whatsapp_Notifier'          => 'modules/whatsapp/class-edu-whatsapp-notifier.php',
		'Edu_Whatsapp_Queue'             => 'modules/whatsapp/class-edu-whatsapp-queue.php',

		// Portales shortcode.
		'Edu_Shortcode_Comunicados'      => 'public/shortcodes/class-edu-shortcode-comunicados.php',
		'Edu_Shortcode_Docente'          => 'public/shortcodes/class-edu-shortcode-docente.php',
		'Edu_Shortcode_Estudiante'       => 'public/shortcodes/class-edu-shortcode-estudiante.php',
		'Edu_Shortcode_Padre'            => 'public/shortcodes/class-edu-shortcode-padre.php',
		'Edu_Shortcode_Rector'           => 'public/shortcodes/class-edu-shortcode-rector.php',
		'Edu_Shortcode_Tareas'           => 'public/shortcodes/class-edu-shortcode-tareas.php',

		// Solo wp-admin.
		'Edu_Admin'                      => 'admin/class-edu-admin.php',
		'Edu_User_Profile'               => 'admin/class-edu-user-profile.php',
	);

	public static function register() {
		spl_autoload_register( array( __CLASS__, 'cargar' ) );
	}

	/**
	 * Carga el archivo de una clase del plugin. Las clases ajenas (las de
	 * WordPress, mPDF u otros plugins) no están en el mapa y se ignoran.
	 */
	public static function cargar( string $clase ) {
		if ( isset( self::MAPA[ $clase ] ) ) {
			require_once EDU_PLUGIN_DIR . self::MAPA[ $clase ];
		}
	}
}
