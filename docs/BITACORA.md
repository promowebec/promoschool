# Bitácora del proyecto · Sistema Educativo Integral

Registro de todo lo construido en el plugin, desde el scaffolding hasta la versión actual.
Documento vivo: agregar una entrada nueva por cada fase o cambio relevante.

- **Plugin:** Sistema Educativo Integral
- **Versión actual:** 1.14.0 (`EDU_VERSION`); esquema en 1.0.10 (`EDU_DB_VERSION`)
- **Stack:** WordPress 6.x · PHP 8.2+ · MySQL 8 / MariaDB 10.6+ · mPDF · sin dependencias JS de build
- **Última actualización de esta bitácora:** 11 de octubre de 2026

---

## 1. Resumen ejecutivo

| Métrica | Valor |
|---|---|
| Tablas propias en base de datos | **31** (prefijo `wp_edu_`) |
| Pantallas del backend WordPress | **25** ítems de menú + 1 subvista (`tareas-detalle`) |
| Portales frontend (shortcodes) | **4** portales (CONGELADOS) + **2** shortcodes sueltos |
| App propia (SPA) | `[edu_app]` · Vue 3 sin build · **los 4 portales** · 23 módulos JS |
| Pestañas dentro de los portales | **30** |
| Roles personalizados | **4** (`edu_rector`, `edu_docente`, `edu_estudiante`, `edu_padre`) |
| Capabilities propias | **17** |
| Controllers (capa de escritura) | **21** clases |
| Servicios (lógica sin HTTP) | **15** clases (`includes/services/`) |
| Clases de la API REST `edu/v1` | **10** (`includes/api/`) · **59** rutas (índice de `/wp-json/edu/v1`) |
| Módulos de dominio | **6** (calificaciones, boletines, pagos, reportes, whatsapp, PWA) |
| Módulos activables/desactivables | **11** desde Ajustes, dentro del plan contratado (`Edu_Plan`) |
| Handlers `admin_post_*` registrados | **60+** |
| Archivos PHP del plugin (sin vendor) | ~80 |

---

## 2. Línea de tiempo por fases

### Fase 0 — Scaffolding, roles y base de datos ✅
Archivo principal `sistema-educativo.php` con constantes (`EDU_VERSION`, `EDU_DB_VERSION`, `EDU_PLUGIN_DIR`, `EDU_PLUGIN_URL`), carga de dependencias y `edu_bootstrap()` colgado de `plugins_loaded`.

Creado:
- `includes/class-edu-loader.php` — registro centralizado de hooks.
- `includes/class-edu-activator.php` — crea las tablas con `dbDelta()`, precarga el catálogo Mineduc, versiona el esquema en `wp_options.edu_db_version` y ejecuta migraciones incrementales.
- `includes/class-edu-deactivator.php`, `includes/class-edu-i18n.php`.
- `includes/class-edu-roles.php` — 4 roles + 17 capabilities, con `ROLES_VERSION` y `maybe_sync_roles()` para re-sincronizar cuando cambian las caps.
- `includes/class-edu-context.php` — institución activa, `Edu_Context::can()`, `is_superadmin_editorial()`.
- `includes/class-edu-audit.php` — escritura en `wp_edu_audit`.
- `uninstall.php` — solo borra tablas si se define `EDU_DROP_TABLES_ON_UNINSTALL`.

Decisiones tomadas:
- `dbDelta()` ignora FOREIGN KEY → la integridad referencial se aplica desde PHP.
- El esquema canónico vive en `docs/sistema_educativo_schema.sql`; el activator lo replica.
- Prefijo `wp_edu_` para tablas, `edu_` para funciones/opciones/hooks, `Edu_` para clases.

### Fase 1 — ABM institucional ✅
Pantallas y controllers para Institución, Períodos lectivos (+ trimestres), Grados y paralelos, Materias.

- `Edu_Institution_Controller`, `Edu_Period_Controller`, `Edu_Grade_Controller`, `Edu_Subject_Controller`.
- Catálogo Mineduc (`wp_edu_subjects_catalog`) con 18 materias oficiales precargadas; cada institución "adopta" materias del catálogo o crea propias (`is_custom = 1`).
- Selector de institución activa (`admin/views/_institution-switcher.php`) para el perfil Superadmin Editorial.
- Importación CSV con plantilla descargable para grados, docentes, estudiantes y representantes (`Edu_Import_Helper`).

### Fase 2 — Calificaciones ✅
El corazón del sistema.

- `Pensum` (`wp_edu_grade_subjects`): qué materias se dictan en cada grado y con cuántas horas/semana.
- `Componentes evaluables` (`wp_edu_grade_components`): filas por (materia, trimestre, parcial); el peso dejó de usarse en la 1.17.0.
- `Calificaciones`: matriz estudiantes × componentes; cada celda genera una fila en `wp_edu_grades_log`.
- `Examen final`: captura del examen y del proyecto por (grado, materia, trimestre).
- `Cierres`: cierre de parcial y de trimestre con bloqueo de escritura.
- `Resumen anual`: T1/T2/T3, promedio, estado y captura de supletorio/remedial/gracia.
- `modules/calificaciones/class-edu-grade-calculator.php` — servicio de cálculo puro.

Cadena de recálculo por hooks:

```
edu_grade_logged      → Edu_Grade_Calculator::on_grade_logged      → recalculate_parcial
edu_partial_closed    → Edu_Grade_Calculator::on_partial_closed    → recalculate_trimester
edu_trimester_closed  → Edu_Grade_Calculator::on_trimester_closed  → recalculate_year
```

Regla de cálculo del parcial (desde la 1.17.0): **promedio simple de todas las notas del parcial**; cada nota vale igual.
Hasta la 1.16.0 era `Σ(nota_componente × peso) ÷ Σ(pesos con nota)`, con los componentes sin nota excluidos y los pesos renormalizados.

### Fase 3 — Tareas y entregas ✅
- `Edu_Assignment_Task_Controller` (CRUD de tareas + adjuntos) y `Edu_Submission_Controller` (entregas y calificación).
- Estados de tarea: `draft` → `published` → `closed`.
- Archivos en `wp-content/uploads/edu-privado/`, protegidos con `.htaccess`, servidos solo a través del controller con nonce (máx. 10 MB; pdf, doc(x), ppt(x), xls(x), jpg, png, zip).
- **Vínculo tarea → componente:** `wp_edu_assignments.component_id`. Al calificar una entrega, la nota se escribe en `wp_edu_grades_log` bajo ese componente y dispara el recálculo. Esto es lo que hace que una tarea "cuente" para el parcial.
- Sistema de **mejora/recuperación** de tareas (`allow_recovery`, `recovery_due_date`, campos `recovery_*` en submissions).

### Fase 4 — Comunicados ✅
- `Edu_Announcement_Controller` + tablas `announcements`, `announcement_recipients`, `announcement_templates`.
- Acuse de recibo por destinatario (padre/estudiante), con handler `nopriv` para acuse desde email.
- Shortcode suelto `[edu_mis_comunicados]`.

### Fase 5 — Asistencia y dashboard ✅
- `Edu_Attendance_Controller` + tabla `attendance` (diaria y por materia).
- Dashboard de Inicio diferenciado: rector ve métricas institucionales y alertas de asistencia baja; docente ve la asistencia del día y accesos rápidos.
- Portal del rector con Rendimiento, Alertas y carga de notas por docente.

### Fase 6 — PWA ✅
- `includes/class-edu-pwa.php` — manifest dinámico + service worker, inyectados solo en las páginas de portal declaradas en Ajustes.
- Atajos de acceso directo por rol desde el ícono de la app.

### Fase 7 — Integraciones ✅
Especificación en `docs/superpowers/specs/2026-06-12-fase7-integraciones-design.md`.

- **7A · Cuentas** — `Edu_Account_Controller`: suspender/activar usuarios con cascada padre → hijos. Bloqueo de login por `edu_account_status` vía filtro `authenticate` (prioridad 30) + compatibilidad con Ultimate Member (`um_custom_authenticate_error_codes`).
- **7B · Pagos Payphone** — `modules/pagos/`: `Edu_Payphone` (cliente API), `Edu_Payment_Manager` (generación mensual, morosidad, links de pago públicos por token), `Edu_Payment_Controller` (UI + REST webhook + cron diario `edu_payment_daily_cron`). Tablas `payments` y `payment_config`.
- **7C · WhatsApp** — `modules/whatsapp/`: `Edu_Whatsapp` (Twilio, Meta Cloud API o, desde la 1.14.0, WAHA) y `Edu_Whatsapp_Notifier` (comunicados, notas de trimestre, pagos vencidos, faltas). Plantillas aprobadas configurables por tipo de mensaje.
- **7D · Exportes Mineduc** — `modules/reportes/`: `Edu_Mineduc_Exporter` (acta consolidada, nómina, distributivo docente, asistencia acumulada) y `Edu_Xlsx_Writer`, escritor .xlsx propio sin dependencias (solo requiere `ext-zip`).

> Decisión de proyecto: **no se agregó PhpSpreadsheet**. Se escribió `Edu_Xlsx_Writer` a mano para no sumar dependencias de Composer.

### Extras posteriores a la Fase 7 ✅

**Fórmula sumativa Media/Superior/Bachillerato.**
Columnas `final_exam_score` y `proyecto_score` en `trimester_scores`.

```
inicial / preparatoria / elemental:
  Nota_Trimestre = ((P1 + P2) / 2) × 0.70 + Examen × 0.30

media / superior / bg / bt (Instructivo 2025):
  Nota_Trimestre = ((P1 + P2) / 2) × 0.70 + ((Examen + Proyecto) / 2) × 0.30
```
Detección: `in_array($sub_level, ['media','superior','bg','bt'])`.

```
Nota_Anual = (T1 + T2 + T3) / 3
≥ 7 → aprobado · 5–6.99 → supletorio · reprueba supletorio → remedial
→ reprueba remedial → gracia · reprueba gracia → reprobado
```

**Equivalencia cualitativa (Instructivo 2025).**
`includes/helpers/class-edu-qualitativa-helper.php`: redondea al entero más cercano (1–10) y devuelve código (A+ … E-) y color. Métodos `::codigo()`, `::color()`, `::badge()`. Aplicada en todas las vistas de nota.

**Componentes propios del docente.**
`grade_components.created_by`: `0` = institucional (definido por rectorado, solo lectura para el docente); `>0` = user_id del docente creador, que puede editarlo y borrarlo.

**Panel de docentes.**
Vista de supervisión para el rector: por asignación académica muestra componentes definidos, tareas creadas, notas registradas, % de avance y última actividad. Con detalle expandible por componente.

**Módulos activables.**
`includes/helpers/class-edu-modules-helper.php`: 10 módulos que se encienden/apagan desde Ajustes. Un módulo apagado desaparece del menú admin, de los tabs de los portales y no registra handlers, hooks ni cron. **Los datos nunca se borran.** Filtro `edu_module_active` para que plugins externos fuercen el estado.

**Hardening (revisión integral, jul 2026 · v1.0.9).**
- Payphone: el pago solo se marca como pagado vía `confirm_and_mark_paid()`.
- `edu-privado` protegido (en Nginx la regla debe agregarse manualmente).
- Gate `edu_db_version`: hay que subir `EDU_DB_VERSION` cada vez que cambia el esquema.

---

## 2.bis · Entradas de bitácora

### 2026-12-11 — La cédula como usuario de ingreso, opcional por institución (v1.23.0)
**Qué se hizo:** en giro22 la cédula no servía para entrar en algunas cuentas. Causa: WordPress
solo acepta usuario o email, y la cédula es el usuario únicamente en las cuentas que la
importación crea nuevas; una alta manual nace con el inicio del correo, y una cuenta reutilizada
(mismo email, o ficha previa) conserva su usuario y su contraseña.
- **Diagnóstico (siempre visible):** Cuentas muestra la columna «Usuario de ingreso» (✓ es su
  cédula / ⚠ no es su cédula / sin cédula), un aviso con los totales y el filtro «Usuario distinto
  de la cédula».
- **Opción por institución** (Institución → Cuentas, `edu_login_cedula_{id}`, **apagada por
  defecto**; encenderla no cambia ninguna cuenta). Encendida: las altas manuales nuevas usan la
  cédula como usuario, y Cuentas ofrece la acción masiva «Poner la cédula como usuario».
- **Lo que nunca se renombra** (`Edu_People_Service::es_cuenta_del_sistema()`): una cuenta
  marcada `usermeta.edu_cuenta_ajena` (existía en el sitio y se reutilizó por email; la marca se
  pone desde ahora en importación y altas manuales), una con algún rol que no sea `edu_*`, la de
  un administrador, la propia, la de otra institución, una sin cédula o cuya cédula ya usa otra
  cuenta. La pantalla dice cuántas quedaron sin cambio y por qué.
- El cambio (`set_login_cedula()`) escribe `users.user_login` directo (la API de WordPress no lo
  permite), cierra las sesiones de la cuenta, no toca contraseña ni email y audita
  `usuario_renombrado` con el usuario anterior, que es lo que permite deshacerlo.
- **También desde la ficha** (estudiante, docente, representante): con la opción encendida, la
  fila «Usuario» de `_campo-password.php` dice si ya es la cédula y, si no, ofrece la casilla
  «Poner la cédula como usuario de ingreso al guardar» (`edu_login_cedula`). Se aplica después
  de guardar, así que usa la cédula recién corregida. A una cuenta del sitio no se le ofrece, y
  el servicio la rechaza igual (`lc_cuenta_ajena`). Se agregó porque en la primera prueba en
  Local se encendió la opción y se esperaba entrar con la cédula: encenderla no cambia cuentas,
  y la ficha decía «No se puede cambiar».
**Archivos tocados:** `includes/services/class-edu-people-service.php`, controllers de cuentas,
institución, estudiante, docente y representante, `includes/helpers/class-edu-import-helper.php`,
`admin/views/cuentas.php`, `admin/views/institucion.php`, `admin/views/_campo-password.php`,
`admin/views/estudiantes.php`, `docentes.php`, `padres.php`, `sistema-educativo.php` (versión),
`tests/test-login-cedula.php` (nuevo, 34 comprobaciones con los handlers reales).
**Cambios de esquema:** ninguno (una opción por institución y un usermeta).
**Riesgos / notas de despliegue:** las cuentas reutilizadas ANTES de esta versión no tienen la
marca; las protege la regla de roles (cualquier rol no `edu_*` = no se toca). En giro22 los
estudiantes con roles de libros del tema quedan por eso sin renombrar: es lo pedido («no cambiar
usuarios que no son del sistema»). No se agregó «entrar con la cédula además del usuario» porque
no se pudo probar contra el formulario de Ultimate Member. Cuentas lista estudiantes y
representantes, no docentes. Falta verlo con clics en el navegador.

### 2026-12-09 — Contraseña desde la ficha de estudiante, docente y representante (v1.22.0)
**Qué se hizo:** en wp-admin, las fichas de Estudiantes, Docentes y Representantes muestran el **usuario**
con el que la persona inicia sesión y un campo **Contraseña** (con botón Ver). En una ficha
existente, vacío = no se cambia; en un alta nueva, vacío = aleatoria como hasta ahora. Hasta hoy
un alta manual nacía con contraseña al azar y la única salida era «¿Olvidaste tu contraseña?»,
que no sirve con emails provisionales. La regla vive en `Edu_People_Service::password_check()` /
`set_password()`: exige `edu_view_all`, 6–100 caracteres sin espacios al borde, la cuenta debe
ser de la institución activa (docente/representante por `edu_institution_id`, estudiante por su
grado), **nunca** la de un administrador del sitio (salvo el superadmin) ni la propia. Usa
`wp_set_password()`: cierra las sesiones de esa cuenta y no envía correo. Se audita
`password_cambiada` sin la contraseña. Si la contraseña es inválida no se guarda nada de la ficha.
**Archivos tocados:** `includes/services/class-edu-people-service.php`, controllers de estudiante,
docente y representante, `admin/views/_campo-password.php` (nuevo, compartido),
`admin/views/estudiantes.php`, `docentes.php` y `padres.php`, `sistema-educativo.php` (versión),
`tests/test-password-ficha.php` (nuevo, 21 comprobaciones con los handlers reales). Suite: 24/24, ya sobre WordPress 7.2 (Local
se actualizó solo durante la sesión).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** `_campo-password.php` es archivo nuevo: si no se sube, las tres
fichas dan error. La pantalla de Representantes exige `edu_manage_parents`, pero cambiar la
contraseña exige además `edu_view_all` (el rector tiene las dos). La app (SPA) no tiene esto:
es wp-admin. Falta verlo con clics en el navegador.

### 2026-10-24 — Fase A: el portal docente de la app alcanza al viejo (v1.21.0)
**Qué se hizo:** el usuario notó que la app del docente no estaba igual que el portal, aunque
el checklist B.6 lo daba por completo. Se comparó pantalla por pantalla y faltaba:
- **Inicio:** próximas entregas (con «vence mañana», «venció hace 2 días»), alertas de
  estudiantes y acciones rápidas. «Crear nueva tarea» abre el formulario (`#/tareas?nueva=1`).
- **Tareas:** botón eliminar (con confirmación), la lista de quién **no entregó** y el
  comentario que el estudiante escribió al entregar.
- **Asistencia:** toma por materia (además de la general) y el resumen del mes con % de
  asistencia, que calcula el servidor.
- **Comunicados:** casilla de WhatsApp (si el módulo está activo), materia de referencia que se
  antepone al asunto como en el portal, y la columna «Para» en los enviados.
Servidor (todo aditivo, contrato §8.7): `submissions( $id, array( 'include_pending' ) )`,
`attendance()` con `month` por estudiante, `dashboard_docente()` con `proximas` y `alertas`, y
`whatsapp_omitted` también cuando no hay proveedor.
**Arreglos de paso:**
- `Edu_Attendance_Service::save()` aceptaba asistencia por materia de **cualquier** materia de
  la institución: un docente podía registrar asistencia en una materia que no dicta. Ahora exige
  `teacher_has_assignment()` (nivel 3). El portal viejo pasa por el mismo servicio.
- Las alertas de notas bajas del portal viejo miraban todas las materias del grado y todos los
  períodos; las de la app solo las materias del docente en el período activo.
**Deuda encontrada:** «Notificar a padres» al crear una tarea solo guarda
`assignments.notify_parents`; ningún código envía el aviso, ni en el portal ni en wp-admin. No
se llevó a la app para no prometer algo que no ocurre. Si se quiere, va como trabajo aparte
(encolar comunicado/WhatsApp al publicar la tarea).
Prueba `tests/test-docente-paridad.php` (18 comprobaciones). Suite: 23/23; 20 plantillas compilan.
**Archivos tocados:** `includes/services/class-edu-activity-service.php`,
`includes/services/class-edu-report-service.php`,
`includes/services/class-edu-attendance-service.php`,
`includes/services/class-edu-announcement-service.php`,
`includes/api/routes/class-edu-api-activity-routes.php`,
`public/spa/js/views/docente/{inicio,tareas,asistencia,comunicados}.js`,
`public/spa/css/app.css`, docs.
**Cambios de esquema:** ninguno.

### 2026-10-24 — Fase A: pago en línea del representante en la app (v1.21.0)
**Qué se hizo:** el representante paga sus cuotas con Payphone desde la app, como en el portal
viejo. En «Pagos», cada cuota pendiente o vencida de su hijo tiene el botón «Pagar en línea»
(solo si Payphone está configurado); al volver de Payphone la app pide al servidor que confirme
y muestra «Pago recibido», «rechazado» o «todavía no confirmado».
Dos rutas nuevas: `POST /payments/{id}/pay` y `POST /payments/{id}/confirm` (contrato §8.6;
sustituyen a la `init` que el contrato tenía planeada). La lógica pasa a
`Edu_Payment_Service::start_online()` / `confirm_online()`, y `confirm_and_mark_paid()` se
muda del controller al servicio: el webhook y el retorno del portal viejo delegan en él, así
que la regla «solo se marca pagado si Payphone lo confirma» sigue existiendo una sola vez.
`GET /payments` agrega `can_pay_online`.
**Mejoras de paso:** el pago Payphone confirmado ahora queda en la auditoría (`pago_payphone`),
también el que llega por webhook o por el portal viejo; antes solo se auditaba el registro
manual. El inicio del pago también se audita. La referencia dice «Matricula» cuando lo es (el
portal viejo pone siempre «Pension»).
Prueba `tests/test-pago-en-linea.php` (21 comprobaciones, Payphone simulado con
`pre_http_request`: no sale a internet). Suite: 22/22. Falta el pago real en el navegador.
**Archivos tocados:** `includes/services/class-edu-payment-service.php`,
`includes/controllers/class-edu-payment-controller.php`,
`includes/services/class-edu-activity-service.php`,
`includes/api/routes/class-edu-api-report-routes.php`, `modules/pagos/class-edu-payphone.php`
(`is_configured()`), `public/spa/js/views/pagos.js`, `public/spa/css/app.css`,
`sistema-educativo.php`, `docs/API_CONTRATO_V1.md` (§7.8 y §8.6), `docs/MANUAL_PANTALLAS.md` (B.6).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** el retorno depende de que la URL de respuesta configurada en
el portal de Payphone sea el webhook (`/wp-json/edu/v1/payphone/webhook`), igual que para el
portal viejo. Si se configuró apuntando a la página del portal del representante, quien pague
desde la app volverá al portal viejo: el pago se confirma igual (allí o por el webhook), pero
conviene revisarlo antes de anunciarlo. Como el resto de la app, se prueba primero con un pago
real pequeño.

### 2026-10-24 — Fase A: mejora de tareas en la app (v1.20.0)
**Qué se hizo:** la app nueva alcanza al portal viejo en la mejora de tareas, el único hueco que
les quedaba a docente y estudiante en el checklist B.6. El docente activa la mejora sobre una
tarea cerrada (con plazo opcional), ve en cada entrega una fila de mejora con sus archivos y su
comentario, y la califica. El estudiante la entrega aparte de la original y ve su nota. En la
lista cuenta la mejor de las dos notas, que es la que queda en el registro. El representante
ve el estado. La API ya tenía las tres rutas: faltaba que `GET /assignments/{id}/submissions`
devolviera el estado de la mejora (objeto `recovery`) y separara sus archivos (`is_recovery`,
que se deduce de la subcarpeta `recovery/`, sin exponer `file_url`).
**Arreglos del servidor**, que también corrigen el portal viejo:
- `submit_recovery()` no comprobaba que el estudiante fuera del grado de la tarea (sí lo hacía
  la entrega normal): cualquier estudiante con el ID de una tarea con mejora abierta podía
  crear una entrega en ella. Hueco de alcance de nivel 3.
- La mejora se podía calificar más de una vez, y cada calificación reemplazaba la nota del
  registro por `max(original, nueva)`: calificar 9 y luego 4 dejaba el 6 original y perdía
  el 9. Ahora responde `recovery_already_graded`, como la entrega original.
- La mejora se podía reenviar mientras esperaba calificación, y se sobrescribía. Ahora
  responde `recovery_already_submitted`. El portal viejo no lo ofrecía, así que no cambia nada
  visible allí.
Prueba `tests/test-mejora-tareas.php` (17 comprobaciones; con el código anterior fallan 9).
Suite: 21/21. Las plantillas compilan; la prueba de clics en el navegador con cuentas de
docente y estudiante queda pendiente.
**Archivos tocados:** `includes/services/class-edu-submission-service.php`,
`includes/services/class-edu-activity-service.php`,
`includes/controllers/class-edu-submission-controller.php` (mensaje del código nuevo),
`public/spa/js/views/docente/tareas.js`, `public/spa/js/views/tareas.js`,
`public/spa/css/app.css`, `sistema-educativo.php`, `docs/API_CONTRATO_V1.md` (§8.5; también
se corrige la ruta de la entrega de mejora, que es `POST /assignments/{id}/recovery`, y la
capability de `recovery-settings`), `docs/MANUAL_PANTALLAS.md` (B.6).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** solo se agregan campos a la respuesta de entregas, así que
la API sigue siendo compatible. Los módulos JS se versionan por fecha de modificación: al
subirlos, el navegador pide los nuevos.

### 2026-10-23 — Menos memoria: clases bajo demanda y traducciones a su hora (v1.19.1)
**Qué se hizo:** consecuencia del incidente del 22 oct. El archivo principal hacía `require_once`
de las 77 clases en cada visita, aunque la página no usara el plugin. Ahora
`Edu_Autoloader` (mapa explícito clase → archivo, `spl_autoload_register`) carga cada archivo
la primera vez que el código nombra su clase. Los shortcodes de los portales y sus dos AJAX
se registran en `edu_bootstrap()` con el nombre de la clase, sin cargarla (los portales pesan
más de 300 KB), y la comparación de `edu_db_version` se hace antes de tocar `Edu_Activator`.
Medido en Local, sin opcache, en una página del tema: de 74 archivos del plugin (1,2 MB de
código, +3,7 MB de memoria) a 10 (103 KB, +0,2 MB); el pico baja unos 3,3 MB. Con opcache
(producción) el código compilado vive en memoria compartida y el ahorro por visita es menor,
pero se evita igual leer y enlazar las clases. Renderizar los 7 shortcodes y las 25 pantallas
de wp-admin da la misma salida que antes.
Además desaparece el aviso `_load_textdomain_just_in_time` de WordPress 6.7+: lo disparaba
`Edu_Modules::is_active()`, que en `plugins_loaded` armaba `catalog()` (con `__()`) solo para
leer las claves. Las claves y dependencias pasan a la constante `Edu_Modules::MODULOS`;
`catalog()` queda solo para los textos. `load_plugin_textdomain()` pasa a `init`.
**Arreglo de paso (portal rector):** el bloque «Carga de notas por docente» de la pestaña
Inicio no salía nunca: filtraba por `teachers.institution_id`, columna que no existe (trampa
conocida del esquema), y MySQL devolvía error. Ahora el docente es de la institución por sus
asignaciones activas, y cuentan solo los componentes de esas asignaciones en los que registró
alguna nota (antes habría contado notas de cualquier colegio). `grades_log` se lee una vez en
una tabla derivada: con 300.000 notas simuladas tarda 0,25 s frente a 0,56 s de un `EXISTS`
por componente. Prueba `tests/test-rector-carga-docentes.php` (8 comprobaciones; con la
consulta vieja fallan 4).
**Archivos tocados:** `includes/class-edu-autoloader.php` (nuevo), `sistema-educativo.php`,
`includes/helpers/class-edu-modules-helper.php`, los 6 `public/shortcodes/*.php` (se quita
`register()`), `tests/test-arranque.php` (cada clase está en el mapa; shortcodes y AJAX
resuelven; `MODULOS` y `catalog()` coinciden).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** **una clase nueva hay que agregarla a
`Edu_Autoloader::MAPA`**; si no, el error aparece solo cuando alguien la usa (la prueba de
arranque lo detecta antes). Un módulo nuevo del catálogo va en `MODULOS` y en `catalog()`.
Subir los 9 archivos con `sistema-educativo.php` de último (si llega antes, pide
`class-edu-autoloader.php` y no existe).

### 2026-10-22 — Incidente en giro22: error crítico por memoria tras subir 1.18.1/1.19.0 (sin cambio de código)
**Qué pasó:** tras subir la 1.19.0, toda página que renderiza el tema daba «Ha habido un error
crítico» con sesión iniciada; sin sesión no se notaba porque SpeedyCache servía copias viejas
(`x-speedycache-source: Server`), y la API seguía respondiendo. Con `WP_DEBUG_LOG` el registro
mostró `Allowed memory size of 134217728 bytes exhausted` en `elementor/includes/autoloader.php`:
el límite de PHP es 128 MB, el sitio ya rozaba el tope en junio (Elementor, Jetpack) y el
plugin lo terminó de cruzar. No es un fallo del código del plugin. `WP_MEMORY_LIMIT` en 256M no
tuvo efecto: el hosting fija `memory_limit`.
**Estado:** plugin reactivado; las páginas cargan, pero sin margen.
**Resuelto el mismo día:** el usuario subió la memoria, quitó `WP_DEBUG` y borró los registros
(`debug.log` verificado en 404). Las mejoras al plugin salieron en la 1.19.1.
**Pendiente original:** subir `memory_limit` a 256M–512M en el panel del hosting (o `.user.ini`); borrar
el `wp-content/debug.log` viejo, que es público; quitar `WP_DEBUG` de `wp-config.php`. Mejoras
propuestas para el plugin: cargar clases bajo demanda y corregir el aviso
`_load_textdomain_just_in_time` (traducciones de `sistema-educativo` cargadas antes de `init`).
**Cómo diagnosticarlo otra vez:** pedir la página con `?x=1` para saltar la caché y activar
`WP_DEBUG_LOG` con una ruta dentro de `wp-content` y nombre no adivinable (fuera de la carpeta
pública el hosting no deja escribir).

### 2026-10-22 — PWA: el service worker ya no falla sin conexión (fix, sin versión)
**Qué se hizo:** en giro22 apareció «Uncaught (in promise) TypeError: Failed to convert value to
'Response'» desde `edu-sw.js` tras un corte momentáneo de red. Sin red, el service worker
buscaba la página offline en caché y, si no estaba, entregaba `undefined` a `respondWith()`.
Ahora una navegación sin red ni página offline guardada recibe un aviso «Sin conexión» (503) con
botón de reintentar, y cualquier otro recurso recibe un error de red normal. La instalación
guarda cada asset por separado (con `addAll()` un CSS fallido dejaba sin guardar la página
offline). `CACHE_VERSION` pasa a `edu-v3` para que cada navegador reinstale el service worker.
**Archivos tocados:** `includes/class-edu-pwa.php`.
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** subir solo ese archivo. Verificado ejecutando en Node el
service worker de producción (reproduce el error) y el nuevo, simulando la caída de red.

### 2026-10-21 — Un email para docente, hijo y representante; sin avisos de «email cambiado» (fix, sin versión)
**Qué se hizo:** caso típico: el docente es representante de su hijo y el hijo se registró con
el correo del papá. El arreglo anterior solo pasaba el email del hijo al **representante**; un
**docente** importado después de los estudiantes quedaba con email provisional, y el **alta
manual de docente** seguía juntando cuentas por email (rol docente sobre la cuenta del hijo y
nombre sobrescrito). Ahora, en `Edu_Import_Helper`:
- `usuario_por_cedula()`: la persona se reconoce por la cédula en el login **o** en su ficha
  de docente o representante (el alta manual crea logins derivados del email), ignorando una
  cuenta de estudiante. Docente y representante con la misma cédula = una cuenta, dos roles.
- El email de un estudiante pasa a cualquier adulto (docente o representante), **solo si el
  estudiante es de la institución activa**; uno de otro colegio no se toca.
- `cambiar_email_sin_aviso()`: WordPress mandaba «tu email cambió» a la dirección anterior
  por cada estudiante; reimportar en giro22 habría disparado un correo por hermano.
- `cuenta_para_alta_manual()`: usada por los formularios de docente y representante. Un email
  de otra persona del colegio con otra cédula se rechaza (`email_otra_persona`).
- `separar_de_estudiante()`: la reparación ahora vale también para **docentes** (auditado
  `import_separa_docente`); la de representantes se movió aquí.
**Archivos tocados:** `includes/helpers/class-edu-import-helper.php`, controllers de docente y
representante, vistas `docentes.php` y `padres.php`,
`tests/test-cuenta-docente-representante.php` (nuevo, 46 comprobaciones: los tres órdenes de
carga, alta manual, reparación, otra institución y cero correos; se comprobó que sin el filtro
la prueba falla con 4 avisos).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** al reimportar docentes en giro22, los que estaban dentro de
la cuenta de un hijo pasan a su cuenta propia (usuario = cédula, contraseña = cédula si es
nueva): avisarles. Orden recomendado: representantes, docentes y luego estudiantes con
«Actualizar datos».

### 2026-10-21 — Importación: el email ya no junta cuentas (hermanos y representantes) (fix, sin versión)
**Qué se hizo:** en giro22 los estudiantes se importaron con el email del representante y
luego los representantes con el mismo email. `Edu_Import_Helper::crear_usuario()` reutilizaba
la cuenta por email, así que: el segundo hermano no se creaba y le cambiaba el nombre al
primero, y el representante quedaba **dentro de la cuenta del hijo** (rol `edu_padre` sobre el
usuario del estudiante, nombre del hijo sobrescrito, el representante sin login propio). Ahora
solo la cédula identifica a la persona; el email solo reutiliza una cuenta que no tenga roles
`edu_*` (usuario normal del sitio). Si el email es de un estudiante y se crea un representante,
el email pasa al representante y el estudiante queda con `{login}@nodisponible.edu.ec`; en
cualquier otro choque la cuenta nueva lleva el provisional. **Reparación sin scripts:**
reimportar representantes separa a los que comparten cuenta con un estudiante (cuenta nueva
con login = cédula, `parents.user_id` actualizado, se quita `edu_padre` al hijo, vínculos
intactos, auditado `import_separa_representante`); reimportar estudiantes con la casilla nueva
«Actualizar datos de los ya registrados» corrige nombres, fecha de nacimiento, sexo y dirección
(no el grado) y crea a los hermanos que faltaban. El formulario manual de representante tenía el
mismo defecto y se corrigió igual. Nuevo estado «Actualizado» en el informe.
**Archivos tocados:** `includes/helpers/class-edu-import-helper.php`, controllers de estudiante
y representante, vistas `estudiantes.php` y `padres.php`,
`tests/test-importacion-email-compartido.php` (nuevo, 26 comprobaciones: reproduce el daño de
producción y lo repara).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** orden en producción: subir, reimportar **representantes**
y después **estudiantes con la casilla marcada**. Un estudiante que cedió su email ya no puede
entrar con el email (sí con su cédula).

### 2026-10-21 — Importación de docentes: materia por institución y columnas por cabecera (fix, sin versión)
**Qué se hizo:** la materia de cada asignación se buscaba por nombre en **todas** las
instituciones (`SELECT id FROM subjects WHERE name = %s`): con dos colegios con una materia del
mismo nombre se podía asignar la del otro. Ahora se busca solo en la institución activa y, si hay
varias con ese nombre, gana la que está en el pensum del grado. La lista de materias de la
plantilla también se acota a la institución. Con cabecera, las columnas se leen por nombre (el
orden da igual; `telefono` y `titulo` pueden faltar y una cabecera sin columna obligatoria da un
error claro); sin cabecera se aceptan 9 columnas u 8 sin `telefono`. El panel de wp-admin no
mencionaba `telefono` aunque era la 5.ª columna: ahora sí, y explica que un usuario existente
(login = cédula o mismo email) recibe el rol docente sin perder el suyo ni su contraseña.
**Archivos tocados:** `includes/controllers/class-edu-teacher-controller.php`,
`admin/views/docentes.php`, `tests/test-importacion-docentes.php` (nuevo, 14 comprobaciones).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** solo PHP. Un docente cuyo login no es la cédula y cuyo email
en el CSV no coincide con el de su cuenta sigue creando una cuenta nueva: el panel lo advierte.

### 2026-10-21 — Importación CSV: informe fila por fila (fix, sin versión)
**Qué se hizo:** al importar estudiantes, representantes o docentes, el aviso de wp-admin ya no
es solo un conteo: muestra cada fila del archivo agrupada en **No importados** (abierto, con el
motivo), **Omitidos** (ya estaban registrados; en estudiantes dice en qué grado) e
**Importados** (con el grado, y si el representante quedó vinculado o no se encontró). Botón
«Descargar informe» → CSV con `;` y BOM (abre directo en Excel en español), disponible una hora
(transient `edu_import_informe_{clave}_{usuario}`, handler `admin_post_edu_import_informe`, exige
la misma capability que la importación). Cada importación deja una entrada de resumen en
auditoría (`import_students_csv`, `import_parents_csv`, `import_teachers_csv`). En estudiantes
también se detecta un INSERT fallido (antes contaba como importado).
**Archivos tocados:** `includes/helpers/class-edu-import-helper.php`, controllers de estudiante,
representante y docente, vistas `estudiantes.php`, `padres.php`, `docentes.php`,
`sistema-educativo.php` (hook), `tests/test-importacion-informe.php` (nuevo, 21 comprobaciones).
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** el informe contiene cédulas y nombres de menores: solo lo ve
y descarga el usuario que importó, y caduca en una hora. Representantes y docentes probados
solo con `php -l`; estudiantes con el handler real.

### 2026-10-21 — Importación CSV: separador punto y coma y Excel en Windows-1252 (fix, sin versión)
**Qué se hizo:** la importación de estudiantes (y de representantes, docentes y grados) decía
«Fila N: faltan columnas» aunque el archivo tuviera el formato pedido. Causa: Excel con
configuración regional de Ecuador guarda el CSV separado por **punto y coma**, y el lector solo
aceptaba coma, así que cada fila llegaba como una sola columna. Ahora
`Edu_Import_Helper::abrir_csv()` detecta el separador (`,` `;` o tabulador) en la cabecera y
`leer_fila()` lo usa; además convierte a UTF-8 las celdas en Windows-1252 (si no,
`sanitize_text_field()` vaciaba los nombres con tilde o eñe y salía «nombres o apellidos
vacíos»), y deja de leer en la sección «--- NOTAS ---» de la plantilla. Se quitó el salto ciego
de la primera línea: la cabecera se reconoce por su contenido (`cedula` / `nombre_grado`), así
que un archivo sin cabecera ya no pierde el primer registro y la cabecera de la plantilla ya no
da «grado no encontrado». El número de fila del error coincide ahora con la línea del archivo.
**Archivos tocados:** `includes/helpers/class-edu-import-helper.php`, controllers de estudiante,
representante, docente y grado.
**Cambios de esquema:** ninguno.
**Riesgos / notas de despliegue:** solo PHP; subir los cinco archivos. Probado con lector sobre
CSV con coma + BOM, punto y coma + Windows-1252, sin cabecera y plantilla de grados.

### 2026-10-21 — Fase A: examen y proyecto en la app + alcance del docente al escribir notas (v1.19.0)

**Qué se hizo.** Arranca la Fase A de la hoja de ruta (paridad de la app con los portales
shortcode; checklist nuevo en `MANUAL_PANTALLAS.md` §B.6).

- **Seguridad (nivel 3):** `Edu_Score_Service::save_batch()` (grilla) y
  `Edu_Trimester_Score_Service::save_exam()` (examen y proyecto) solo validaban la institución.
  Un docente podía escribir notas en materias o grados que no dicta, por la API
  (`POST /gradebook/scores`, `PUT /trimester-scores`) o por el formulario. Ahora los dos llaman
  a `Edu_Service::can_view_grade_subject()`, igual que las lecturas: un docente sin asignación
  recibe `out_of_scope` (403). Rector y administrador no cambian.
- **App del docente:** la pantalla Calificaciones trae debajo de la grilla la **evaluación
  sumativa del trimestre** (`views/docente/sumativa.js`), que lee `GET /trimester-scores` y
  guarda con `PUT /trimester-scores`. Proyecto solo en Media, Superior y Bachillerato, según la
  `formula` que da el servidor; la nota del trimestre y la cualitativa vienen del servidor. Una
  fila con el trimestre cerrado no se edita.

**Archivos tocados:** `includes/services/class-edu-score-service.php`,
`includes/services/class-edu-trimester-score-service.php`, `public/spa/js/views/docente/sumativa.js`
(nuevo), `public/spa/js/views/docente/calificaciones.js`, `sistema-educativo.php` (1.19.0),
`tests/test-alcance-docente-notas.php` (nuevo), `docs/MANUAL_PANTALLAS.md`.

**Cambios de esquema:** ninguno.

**Riesgos / notas de despliegue:**
- Un docente que hoy califica una materia **sin tener la asignación activa** en wp-admin
  (Asignaciones) deja de poder guardar. Antes de subir, revisar en giro22 que cada docente que
  califica tenga su asignación: si no, verá «Este recurso está fuera de tu alcance».
- Afecta a la grilla de wp-admin, del portal shortcode del docente y de la app.

### 2026-10-20 — Materias propias por nivel (v1.18.0)

**Qué se hizo.** Pedido del usuario: al crear una materia propia se elige si se ofrece en
**todos los niveles** o **solo en uno**. Hasta ahora toda materia propia aparecía en el pensum
de todos los grados, de Inicial a Bachillerato.

- Columna nueva `wp_edu_subjects.sub_levels` (lista con comas, mismos valores que
  `grades.sub_level`). `NULL` = todos los niveles, así que las materias propias existentes
  siguen como estaban.
- **Materias** (`admin/views/materias.php`): el formulario tiene «Se ofrece en: Todos los
  niveles / Solo un nivel: [selector]» y el listado de materias propias muestra el nivel.
- **Pensum** (`admin/views/pensum.php`): una materia propia solo aparece en los grados de su
  nivel. Si ya estaba asignada a un grado de otro nivel, sigue apareciendo ahí (no se pierde de
  vista ni se desasigna sola); se quita desmarcándola en el pensum.
- La lógica salió del controller: `Edu_Curriculum_Service::save_subject()` (valida nombre,
  nivel, institución y que la materia sea propia) y `sub_level_labels()`.
  `Edu_Subject_Controller::handle_save()` queda como adaptador. Borrar y adoptar no cambian.
- API: `GET /subjects` devuelve `sub_levels` (`null` = todos).

**Archivos tocados:** `sistema-educativo.php` (1.18.0 / esquema 1.0.12),
`includes/class-edu-activator.php`, `includes/services/class-edu-curriculum-service.php`,
`includes/services/class-edu-catalog-service.php`,
`includes/controllers/class-edu-subject-controller.php`, `admin/views/materias.php`,
`admin/views/pensum.php`, `tests/test-materia-por-nivel.php` (nuevo),
`docs/sistema_educativo_schema.sql`, contrato de la API, CLAUDE.md.

**Cambios de esquema:** `wp_edu_subjects.sub_levels varchar(100) DEFAULT NULL`.
`EDU_DB_VERSION` 1.0.11 → 1.0.12: dbDelta agrega la columna en la primera carga tras subir los
archivos, sin reactivar el plugin. Puede afectar a Flipbook solo si lee `wp_edu_subjects` con
`SELECT *` posicional (columna añadida al final).

**Riesgos / notas de despliegue:**
- Ninguna nota ni pensum cambia: las materias propias existentes quedan en «todos los niveles».
  El colegio debe editar cada una para acotarla.
- El formulario elige un solo nivel; el servicio y la columna ya aceptan varios para cuando se
  pida.
- `POST/PUT /subjects` siguen sin existir en la API aunque el contrato los lista (inconsistencia
  previa, ver §9).

### 2026-10-16 — Parciales sin ponderación (v1.17.0)

**Qué se hizo.** Decisión del usuario: en los parciales **todas las notas valen igual**, sin
pesos. Vale para **todos los colegios** (es la regla estándar, no una opción) y coincide con el
cálculo del aplicativo del Ministerio auditado en agosto. El 70% sigue siendo `(P1+P2)/2`.

```
Nota_Parcial = promedio simple de todas las notas del parcial
Ej.: Tareas 10, 8, 9 · Prueba 6 → (10+8+9+6)/4 = 8.25   (antes, con pesos 1 y 2: 7.00)
```

- `Edu_Grade_Calculator::recalculate_parcial()` usa en los dos modos el mismo `AVG` sobre todas
  las filas de `grades_log` del parcial (antes solo el modo trimestre). Cada nota cuenta igual,
  también cuando un componente tiene varias (decisión del usuario: no se promedia antes por
  componente).
- **Recálculo de las notas existentes** (decisión del usuario): `maybe_recalcular_sin_pesos()`
  corre una sola vez en `admin_init`, por tandas de 100 y con tope de 10 s por visita, sobre los
  parciales **abiertos** cuyo trimestre tampoco está cerrado; refresca también el trimestre.
  Los cerrados no se tocan. Progreso en la opción `edu_recalculo_sin_pesos` (cursor →
  `hecho`). Auditoría `recalculo_sin_pesos`: una entrada por parcial que cambia (entidad
  `parcial_score`, con la nota ponderada anterior y la nueva, para poder responder al colegio)
  y una de resumen al final (`revisados` / `cambiados`).
- Pesos fuera de las pantallas: Componentes (sin columna ni suma), Calificaciones (sin aviso de
  suma ni peso en la cabecera), Panel de docentes, Institución, Tareas; en la app, grilla del
  docente, desglose de Notas y de Cierres. La columna `weight` se conserva en la tabla y en la
  API (`POST /components` la sigue aceptando) por compatibilidad; guardar componentes sin peso
  conserva el que tenían.
- **Portal shortcode del docente (corrección):** su columna «Parcial» repetía la fórmula
  ponderada en la vista; ahora es el promedio simple, como el servidor.
- **Fallo de la 1.16.0 corregido:** en la grilla del docente de la app, en modo trimestre la
  tabla de notas no aparecía: el aviso «sin pesos» quedó entre `edu-empty` y `edu-card v-else`
  y se quedó con el `v-else`. Se quitó el aviso y el texto va dentro de la tarjeta.

**Archivos tocados:** `modules/calificaciones/class-edu-grade-calculator.php`,
`includes/class-edu-audit.php`, `sistema-educativo.php` (1.17.0 + hook),
`includes/services/class-edu-curriculum-service.php`, `class-edu-score-service.php`,
`class-edu-service.php`, `includes/controllers/class-edu-curriculum-controller.php`,
`admin/views/componentes.php`, `calificaciones.php`, `panel-docentes.php`, `institucion.php`,
`tareas.php`, `public/shortcodes/class-edu-shortcode-docente.php`,
`public/spa/js/views/docente/calificaciones.js`, `docente/tareas.js`, `notas.js`,
`rector/cierres.js`, `tests/test-parcial-sin-pesos.php` (nuevo, 21 comprobaciones),
`tests/test-modo-trimestre.php`, CLAUDE.md, contrato y manual.

**Cambios de esquema:** ninguno.

**Riesgos / notas de despliegue:**
- **Cambia notas visibles en giro22:** al entrar a wp-admin después de subir los archivos, los
  parciales abiertos con componentes de pesos distintos cambian de valor. Avisar al colegio
  antes. Los boletines ya emitidos de trimestres cerrados no cambian.
- El recálculo necesita que alguien entre a wp-admin; con muchos datos termina en varias
  visitas. Hasta entonces conviven valores viejos y nuevos en los parciales abiertos.
- La nota anual no se recalcula aquí: se sigue actualizando al cerrar cada trimestre.

### 2026-10-14 — Modo de calificación «solo trimestre» (v1.16.0)

**Qué se hizo.** Segundo modo de calificación, por institución, alineado con el aplicativo del
Ministerio. Decisiones del usuario: en ese modo **los parciales desaparecen**, **los pesos se
ignoran**, la **sumativa sigue por subnivel** (Instructivo 2025) y se **redondea** como siempre
(de 5 en adelante sube). Es opcional: «por parciales» sigue siendo el modo por defecto y nada
cambia para quien no lo active (giro22).

```
Modo trimestre:  Nota_Trimestre = promedio_simple(todas las notas del trimestre) × 0.70 + sumativa × 0.30
```

- Opción `edu_modo_notas_{institución}` (`parciales` | `trimestre`), sin cambio de esquema.
  Se elige en wp-admin → Institución → «Calificación». `Edu_Trimester_Score_Service::set_grading_mode()`
  exige `edu_view_all` + la propia institución, y se niega con `mode_locked` si el período
  activo ya tiene notas, o con `second_parcial_components` si hay componentes en el parcial 2.
  Se audita (`modo_notas`).
- Internamente todo vive en `parcial_num = 1`: `parcial_scores` del parcial 1 guarda el
  promedio de aportes y `trimester_scores.parcial1_score` lo copia. Las tablas y las consultas
  por parcial no cambian. `validate_parcial(2)` responde `invalid_parcial` en ese modo y
  `Edu_Service::normalize_parcial()` manda al bloque 1 las tareas y componentes que pidan el 2
  (incluidas las llamadas externas a `resolve_or_create_component()`).
- **La fórmula del trimestre estaba duplicada** (`Edu_Grade_Calculator` y `save_exam`); ahora
  vive solo en `Edu_Service::trimester_score()`.
- En modo trimestre cada nota recalcula el trimestre al momento (no hay cierre de parcial que
  lo cree), y `close_trimester()` cierra el bloque de aportes junto con el trimestre.
- La API publica `modo` en el contexto de la grilla, en `/trimester-scores` y en la boleta.

**Archivos tocados:** `includes/services/class-edu-service.php`,
`class-edu-trimester-score-service.php`, `class-edu-gradebook-service.php`,
`class-edu-assignment-service.php`, `class-edu-curriculum-service.php`,
`modules/calificaciones/class-edu-grade-calculator.php`,
`includes/api/routes/class-edu-api-write-routes.php`, `includes/class-edu-audit.php`,
`includes/controllers/class-edu-institution-controller.php`, `admin/views/institucion.php`,
`docs/API_CONTRATO_V1.md`, `tests/test-modo-trimestre.php` (nuevo, 36 comprobaciones).

**Cambios de esquema:** ninguno.

**Etapa 2 — interfaz (mismo día).** Todas las pantallas leen el modo; en modo trimestre:
- wp-admin: Calificaciones, Componentes y Tareas sin selector de parcial (rotulan «Aportes del
  trimestre» y avisan que los pesos no se usan); Examen final con una columna «Promedio de
  aportes (70%)»; Cierres sin botones de parcial («Cierre de trimestre»); Panel de docentes sin
  la columna P1/P2.
- **Examen final calculaba su nota proyectada con una tercera copia de la fórmula**: ahora usa
  `Edu_Service::trimester_score()` (mismo resultado en modo parciales).
- SPA: `GET /me` publica `institution.grading_mode`; el selector del docente oculta el parcial,
  la grilla rotula «Aportes» sin pesos, Cierres del rector ya no pide la grilla del parcial 2
  (habría fallado entera) y Notas del estudiante/representante muestra una columna de aportes.
- Boletín PDF: columna «Aport.» en vez de P1/P2.
- La prueba renderiza las pantallas y el boletín en ambos modos: 47 comprobaciones.

Archivos de la etapa 2: `admin/views/calificaciones.php`, `componentes.php`, `tareas.php`,
`examen-final.php`, `cierres.php`, `panel-docentes.php`,
`modules/boletines/class-edu-boletin-generator.php`,
`includes/api/routes/class-edu-api-me-routes.php`, `public/spa/js/store.js`,
`views/docente/selector.js`, `views/docente/calificaciones.js`, `views/rector/cierres.js`,
`views/notas.js`, `sistema-educativo.php` (1.16.0), `docs/MANUAL_PANTALLAS.md`.

**Revisión en el navegador (mismo día).** Con Unidad Giro22 de Local en modo trimestre de forma
temporal: Cierres de la app (columna «Aportes», desglose sin pesos, sin errores en consola),
Calificaciones, Examen final y Cierres de wp-admin, todo correcto. Destapó un **fallo previo
en Cierres de wp-admin**: los conteos y el «trimestre cerrado» no filtraban por grado, así que
otro grado con la misma materia inflaba «Estudiantes con nota» (6 / 4) y, si ya había cerrado
su trimestre, ocultaba el botón de cierre de este. Corregido en ambos modos.

**Riesgos / notas:**
- No se vieron en el navegador la grilla del docente ni las notas del estudiante/representante
  de la app (piden iniciar sesión con esos usuarios); compilan y usan el mismo `modo`.
- El portal shortcode del docente (congelado) aún ofrece el parcial 2: en modo trimestre
  responde «no hay segundo parcial». Usar la app.
- La nota anual sigue siendo el promedio de los trimestres con nota (igual en los dos modos).
- Un trimestre **sin cerrar** de un período ya no activo se recalcularía con el modo nuevo si
  alguien registra una nota ahí; los cerrados no se tocan.
- Los portales shortcode (congelados) no conocerán el modo.

### 2026-10-14 — Certificado de promoción (v1.14.0, esquema 1.0.11)

**Qué se hizo.** PDF oficial de fin de año por estudiante, con firma del rector, firma del
secretario/a y sello en imagen. Decisiones del usuario: firman rector + secretario/a; el grado
al que se promueve lo escribe el rector por grado («grado siguiente»); sin comportamiento
(PromoSchool aún no lo registra). Lo descargan rector/secretaría y —cambio pedido después— el
representante, solo de sus hijos, desde la pestaña Boletines de la app; el estudiante y el
docente no. La lista del grado sigue siendo solo de rector/secretaría.

- `Edu_Certificate_Service` (servicio 16) decide el derecho: cada materia calificada del grado
  con **todos** los trimestres cerrados (`trimester_scores.is_closed`, por estudiante; la
  columna `trimesters.is_closed` no la marca ningún flujo) y `year_scores.status = 'aprobado'`
  (incluye supletorio/remedial/gracia aprobados, que el PDF anota). Una materia que nadie del
  grado tiene calificada no cuenta; una que el resto sí tiene y el estudiante no, bloquea.
  Códigos: `year_open`, `not_promoted`, `no_next_grade`.
- Firmas y sello en `uploads/edu-privado/certificados/{institución}/`, validados por cabecera
  (PNG/JPG, 1 MB). Entran al PDF por ruta de disco y la vista previa de wp-admin es data URI:
  nunca tienen URL. Subir/quitar y cada emisión quedan en la auditoría
  (`certificado_firmas`, `certificado_emitido`).
- `Edu_Certificado_Generator` (mPDF): nota en número, en letras («OCHO COMA CINCUENTA») y
  cualitativa; promedio general; «es promovido/a a …» según `students.sexo`. No cita artículos
  del reglamento: dice «de conformidad con la normativa educativa vigente».
- wp-admin: Institución (AMIE, ciudad, firmantes, imágenes), Grados («grado siguiente»),
  Boletines (columna de certificado con el motivo si no corresponde + ZIP de los promovidos).
- API: `GET /reports/certificado` (URL firmada) y `GET /reports/certificados` (estado del
  grado); caso `certificado` en `/files/download`, que revalida y audita. SPA del rector:
  botón «Certificado» en Reportes.

**Archivos tocados:** `includes/services/class-edu-certificate-service.php` (nuevo),
`modules/boletines/class-edu-certificado-generator.php` (nuevo),
`includes/controllers/class-edu-boletin-controller.php`, `class-edu-institution-controller.php`,
`class-edu-grade-controller.php`, `admin/views/institucion.php`, `grados.php`, `boletines.php`,
`includes/api/routes/class-edu-api-report-routes.php`, `includes/class-edu-audit.php`,
`includes/class-edu-activator.php`, `public/spa/js/views/rector/reportes.js`,
`sistema-educativo.php`, `tests/test-certificado.php` (nuevo, 32 comprobaciones).

**Cambios de esquema (1.0.11):** `institutions` + `amie_code`, `city`, `rector_name`,
`secretary_name`; `grades` + `next_grade_name`. Las agrega `dbDelta()` sola al subir archivos.
Puede afectar a Flipbook si lee esas tablas con `SELECT *` (solo agrega columnas).

**Riesgos / notas de despliegue:**
- Antes de emitir, cada colegio debe llenar AMIE, ciudad, firmantes y subir las imágenes, y el
  «grado siguiente» de **cada** grado (vacío en 3ro de bachillerato).
- Si un colegio no cierra los trimestres desde Cierres, nadie tendrá certificado: el motivo
  sale en Boletines («Año sin cerrar»).
- El texto del certificado no es el formato oficial del Mineduc al pie de la letra; revisarlo
  con la secretaría del colegio piloto antes de imprimirlo en serie.

**Plantilla editable (v1.15.0, mismo día).** Pedido del usuario: poder cambiar el diseño sin
programar. En Institución → «Textos del certificado»: título, párrafos de introducción,
promoción y cierre con marcadores (`{estudiante}`, `{grado_siguiente}`, …), cargos bajo las
firmas, mostrar u ocultar las columnas de letras y cualitativa, y color principal. Se guarda en
la opción `edu_cert_plantilla_{institución}` (sin cambio de esquema); un campo vacío vuelve al
texto de fábrica. Texto plano: el generador escapa todo y solo pone en negrita los datos del
estudiante. «Ver certificado de muestra» genera el PDF con datos inventados y marca de agua
«MUESTRA». La auditoría registra los cambios (acción renombrada a «Configuración del
certificado»). Prueba: 47 comprobaciones.

### 2026-10-12 — Cola de WhatsApp por lotes y tope diario (v1.14.0, esquema 1.0.10)

**Qué se hizo.** Ningún WhatsApp se envía ya en línea: todo entra a una cola y sale por lotes.
Resuelve el riesgo #1 para el colegio de 1.500 estudiantes, y es requisito para usar WAHA (un
número no oficial que manda cientos de mensajes seguidos arriesga el bloqueo).

- **Antes:** el comunicado institucional era un solo loop dentro de un cron (timeout con cientos
  de destinatarios); las notas de trimestre y las faltas se enviaban **dentro de la petición del
  docente**, uno por representante. Con WAHA cada envío puede tardar hasta 60 s.
- **`Edu_Whatsapp_Queue`** (`modules/whatsapp/class-edu-whatsapp-queue.php`) y tabla
  **`wp_edu_wa_queue`**. Cron `edu_wa_cola` cada minuto (intervalo propio `edu_cada_minuto`):
  lote de 20 con presupuesto de 45 s; con WAHA, pausa aleatoria de 4–9 s entre mensajes.
  Ajustable con el filtro `edu_wa_cola_config`.
- **Tope diario = licencia** (`limites.whatsapp_dia`, nuevo `--whatsapp-dia` en
  `tools/emitir-licencia.php`). Sin tope en la licencia o sin licencia (giro22), no hay tope: nada
  cambia para quien ya usa Meta. Lo que excede el tope sale al día siguiente, en orden.
  `Edu_Plan::limite()` generaliza la lectura de límites.
- Tres intentos por mensaje; tres fallos seguidos cortan el lote sin gastar los intentos del resto
  (sesión caída). Lo pendiente más de 72 h caduca. Candado (`edu_wa_cola_lock`) para que dos
  wp-cron no procesen a la vez. Las filas no pendientes se borran a los 30 días: guardan
  teléfonos y nombres.
- El notificador ahora encola (comunicados, notas, pagos, faltas) y el destinatario del comunicado
  se registra en `announcement_recipients` **cuando el envío sale**, no al encolar.
- Ajustes muestra el estado de la cola.
- **Decisión del usuario (opción b):** con plan limitado (tope diario en la licencia), los
  comunicados de grado o institución **no** van por WhatsApp, solo por portal y correo; por
  WhatsApp quedan los avisos individuales (comunicado a un estudiante, faltas, notas, pagos).
  Regla única `Edu_Whatsapp_Queue::permite_comunicado()`, aplicada en
  `Edu_Announcement_Service::send()` (responde `whatsapp_omitted`) y en el notificador. Sin tope
  (giro22) no cambia nada. La SPA del rector y wp-admin lo avisan; los portales congelados solo
  heredan la regla del servidor.

**Archivos tocados.** `modules/whatsapp/class-edu-whatsapp-queue.php` (nuevo),
`modules/whatsapp/class-edu-whatsapp-notifier.php`, `includes/class-edu-plan.php`,
`includes/class-edu-activator.php`, `includes/class-edu-deactivator.php`, `sistema-educativo.php`,
`admin/views/ajustes.php`, `tools/emitir-licencia.php`, `docs/sistema_educativo_schema.sql`,
`tests/test-whatsapp-cola.php` (nuevo), `CLAUDE.md`, `docs/MANUAL_PANTALLAS.md`.

**Cambios de esquema.** Tabla nueva `wp_edu_wa_queue`; `EDU_DB_VERSION` 1.0.9 → **1.0.10** (la
crea `maybe_migrate()` sola al subir los archivos). No toca tablas que lea Flipbook.

**Verificación.** `tests/test-whatsapp-cola.php`, 25 comprobaciones con WAHA simulado: lotes en
orden, tope de una licencia firmada (par de claves en memoria), comunicado registrado solo al
enviar, reintentos, corte por fallos seguidos, caducidad, candado (incluido uno de un proceso
muerto) y que una falta encola sin enviar. Suite completa: **10 pruebas en verde**. Migración
aplicada en Local (`edu_db_version` = 1.0.10).

**Riesgos / notas de despliegue.**
- **wp-cron solo corre con visitas.** En producción, desactivar `DISABLE_WP_CRON` no basta: hay
  que poner un cron real del servidor cada minuto (`wp-cron.php`), o la cola avanza solo cuando
  alguien entra al sitio.
- Con 50/día, **la nota de trimestre por WhatsApp no conviene activarla** en un colegio grande:
  cerrar un trimestre encola un mensaje por materia por representante (cientos por grado) y se
  comería el tope de varios días. Recomendado para el colegio de 1.500: faltas y pagos sí, notas
  no (`edu_wa_notify_notas` apagado); las notas se ven en el portal.
- A ritmo de WAHA (≈6–10 por minuto) un lote grande tarda: 1.500 mensajes ≈ 3–4 horas sin tope.

### 2026-10-11 — WhatsApp por WAHA (v1.14.0)

**Qué se hizo.** Tercer proveedor de WhatsApp: **WAHA**, el mismo servidor que la agencia ya
opera para el CRM (`crm_agencia`, en el VPS). PromoSchool no instala WAHA: se conecta a él. Cada
colegio usa **su propia sesión**, es decir su propio número. La API key es la del servidor. Como
WAHA no tiene un panel a la vista (en el CRM todo pasa por su conector), PromoSchool trae **su
propio panel «Conectar número»**, con el mismo ciclo que `WahaProvider` del CRM.

- `Edu_Whatsapp::send_waha()`: `POST /api/sendText` con `session`, `chatId` (`593…@c.us`) y
  `X-Api-Key`. Timeout de 60 s: el CRM aprendió (14 sep 2026) que con 15 s el primer mensaje a un
  contacto nuevo se marcaba fallido aunque llegaba.
- `test_waha()` («Probar conexión»): `GET /api/sessions/{sesión}`, sin enviar nada. Distingue
  conectada (y muestra el número), esperando QR, sesión inexistente y API key rechazada.
- Ajustes: opción «WAHA (servidor de PromoWebEc)» con URL, API key y sesión
  (`edu_wa_waha_url`, `edu_wa_waha_key`, `edu_wa_waha_session`). La sesión se sugiere única por
  sitio (`promoschool-<host>`) y solo admite letras, números, `-` y `_`. Con WAHA no hay
  plantillas de Meta: todo sale como texto, el camino que el notificador ya usaba con Twilio.
- **Panel «Conectar número»** (Ajustes, solo `manage_options`): estado de la sesión, botón
  Conectar (crea/arranca la sesión), QR que se renueva cada 3 s hasta que se escanea, número
  conectado, Desconectar (logout) y Volver a vincular (borra y recrea, para la sesión que queda
  FAILED). Lógica en `Edu_Whatsapp::waha_estado/conectar/qr/desconectar/revincular()` (array o
  WP_Error); adaptador `Edu_Settings_Controller::handle_waha()` por `wp_ajax_edu_waha` con nonce.
  Conectar, desconectar y revincular se auditan (`whatsapp_sesion`). La sesión se crea sin
  webhook: PromoSchool solo envía.
- `tests/test-reglas-entrega.php` se salta si el plan del sitio no incluye `entregas` (con la
  licencia base puesta fallaba en falso).

**Archivos tocados.** `modules/whatsapp/class-edu-whatsapp.php`,
`includes/controllers/class-edu-settings-controller.php`, `includes/class-edu-audit.php`,
`sistema-educativo.php`, `admin/views/ajustes.php`, `tests/test-whatsapp-waha.php` (nuevo),
`tests/test-reglas-entrega.php`, `CLAUDE.md`, `docs/MANUAL_PANTALLAS.md`.

**Cambios de esquema.** Ninguno: tres opciones nuevas.

**Verificación.** `tests/test-whatsapp-waha.php`, 35 comprobaciones contra un WAHA simulado con
`pre_http_request` (ningún mensaje sale): envío, «Probar conexión», y el ciclo completo de la
sesión (crear → QR → conectado → desconectar → reconectar → revincular una FAILED), más el AJAX
real con auditoría, acción desconocida y usuario sin permiso. El handler de Ajustes guarda los tres campos (URL sin
barra final) y se restauraron las 26 opciones `edu_*`. Suite completa: 9 pruebas en verde. **No se
probó contra un WAHA real**: en esta PC Docker estaba apagado.

**Riesgos / notas de despliegue.**
- ~~El envío masivo era un solo loop síncrono~~ — resuelto con la cola por lotes (entrada del
  12 oct 2026).
- La sesión de un colegio no se comparte con otro colegio ni con el CRM: los mensajes saldrían
  con el número equivocado.
- **Exponer WAHA del VPS.** En el `docker-compose.yml` del CRM, WAHA vive en la red interna
  (`http://waha:3000`) y el puerto 3000 lleva el comentario «quitar en producción». PromoSchool
  corre en otro hosting, así que hace falta un subdominio con HTTPS en el Nginx del VPS (p. ej.
  `waha.<dominio>` → `waha:3000`) protegido por la API key. **No** abrir el 3000 en HTTP plano:
  la API key viajaría en claro.
- **El webhook global del CRM** (`WHATSAPP_HOOK_URL`) también recibirá los eventos de las
  sesiones de PromoSchool. El CRM los rechaza con 404 «Sesión desconocida»
  (`apps/whatsapp/views.py`): es inofensivo, pero ensucia el log de WAHA.
- El panel es de `manage_options` (la agencia). El rector no lo ve: el QR se escanea con el
  teléfono del colegio durante la instalación.

### 2026-10-11 — Plan contratado: licencias firmadas y módulo «Entregas» (v1.14.0)

**Qué se hizo.** El colegio deja de elegir sus módulos: los elige una licencia que emite
PromoWebEc. Es lo que permite vender por ediciones (base, particulares, fiscales, editoriales)
y cobrar los módulos que se agregan después, con una sola base de código.

- **`Edu_Plan`** (`includes/class-edu-plan.php`). La licencia es `PS1.<payload>.<firma>`,
  firmada con Ed25519 (libsodium; dentro de WordPress también vale `sodium_compat`, que trae el
  núcleo). El plugin solo lleva la clave **pública**: verifica, no puede fabricar. El payload
  trae dominios, edición, módulos, capacidad y `actualizaciones_hasta`. La clave pública **no**
  se puede sobrescribir desde wp-config ni con filtros, a propósito.
- **`Edu_Modules::is_active()`** exige plan **y** Ajustes. Ajustes solo apaga. El filtro
  `edu_module_active` corre antes del plan: puede apagar, ya no encender (nadie lo usaba, se
  buscó en todo `wp-content`).
- **Sin licencia, dos casos, decididos una sola vez** (`edu_plan_inicial`): *heredado* si la
  instalación ya tenía instituciones al llegar la 1.14.0 —conserva todo, como hasta ahora: es
  lo que protege a giro22— y *nuevo* si no, que queda solo con el núcleo. Si la consulta falla
  no se decide nada, para no apagarle módulos a un colegio por un error de base.
- **Vencer `actualizaciones_hasta` no apaga nada** (el sistema se vende con pago único). Superar
  `limites.estudiantes` solo muestra un aviso en las pantallas del plugin.
- **Módulo `entregas`**, separado de `tareas`: sin él, el docente publica y registra notas y el
  estudiante solo consulta. Se valida en `Edu_Submission_Service::submit()` y
  `submit_recovery()` (404 `module_disabled`), en las dos rutas REST de subida, en los handlers
  `admin_post`, y se ocultan los botones en la SPA y en los portales congelados (corrección,
  no función nueva). Depende de `tareas`: apagar una apaga la otra.
- **Ajustes**: recuadro «Plan contratado», pegar/quitar licencia (auditado como
  `licencia_actualizada`), módulos fuera del plan deshabilitados. Guardar ya no escribe 0 en
  los módulos fuera del plan: si no, quedarían apagados el día que se contraten.
- **`tools/emitir-licencia.php`**: herramienta de la agencia, sin WordPress.
  `--generar-claves` crea el par (la privada en `%USERPROFILE%\.promowebec\`); luego emite
  por edición (`--edicion=base --agregar=entregas`). Las plantillas de edición viven ahí, no
  en el plugin.

**Arreglo de paso en las pruebas.** `tests/bootstrap.php` hacía `exit(1)` en la primera función
de cierre, y eso cancelaba todas las `edu_test_cleanup()`: **una prueba que fallaba dejaba su
fixture escrito en la base**. Pasó en esta sesión (dejó `edu_modules` con Tareas apagado y tumbó
la prueba siguiente); el valor original se recuperó del binlog de MySQL. Ahora la salida con
error se re-registra para correr la última. `tests/run.php` repone también `sodium`.

**Archivos tocados.** `includes/class-edu-plan.php` (nuevo), `tools/emitir-licencia.php`
(nuevo), `tests/test-plan-licencia.php` (nuevo), `includes/helpers/class-edu-modules-helper.php`,
`includes/class-edu-audit.php`, `includes/controllers/class-edu-settings-controller.php`,
`includes/services/class-edu-submission-service.php`,
`includes/api/routes/class-edu-api-write-routes.php`, `sistema-educativo.php`,
`admin/views/ajustes.php`, `public/shortcodes/class-edu-shortcode-estudiante.php`,
`public/shortcodes/class-edu-shortcode-tareas.php`, `public/spa/js/views/tareas.js`,
`tests/bootstrap.php`, `tests/run.php`, `CLAUDE.md`, `docs/API_CONTRATO_V1.md`,
`docs/MANUAL_PANTALLAS.md`.

**Cambios de esquema.** Ninguno: solo opciones (`edu_plan_licencia`, `edu_plan_inicial`).
`EDU_DB_VERSION` sigue en 1.0.9. No afecta a Flipbook.

**Verificación.** `tests/test-plan-licencia.php`, 33 comprobaciones: firma válida, payload
alterado, otra clave, otro dominio, comodín de subdominio, sin clave pública; el script emite
licencias que el plugin acepta y rechaza `entregas` sin `tareas`; heredado conserva y nuevo solo
núcleo; un filtro no enciende lo que el plan no incluye; `/me` informa `entregas`; sin entregas
el servicio y la API rechazan la subida (404). Suite completa: **8 pruebas, 78 comprobaciones,
en verde**, y la base queda como estaba. Ajustes renderizado en modo heredado y nuevo.

**Riesgos / notas de despliegue.**
- **Clave pública puesta** (`qP6WaKC9…`, generada por la agencia el 11 oct 2026). Probado de
  punta a punta con la clave real: una licencia de edición base para `sistema-educativo.local`
  valida con sus 7 módulos y se rechaza en otro dominio. giro22 y Local siguen como *heredados*
  hasta que se les cargue una licencia; un colegio **nuevo** necesita la suya antes de usarse.
  `--mostrar-publica` reimprime la pública desde la privada.
- La clave privada no entra al repo. Si se pierde, hay que generar otra y publicar una versión
  con la nueva pública; las licencias emitidas dejan de valer.
- `tools/` no se sube a los servidores de los colegios.
- La protección es la del contrato más las actualizaciones: el código es GPL y quien tenga acceso
  al servidor puede modificarlo. Por eso el colegio recibe el rol `edu_rector`, no
  `administrator`.

### 2026-08-19 — "Mis libros" en la app (v1.13.0)

**Qué se hizo.** Una pestaña en la SPA que muestra los textos ya asignados a quien entra.
Tres piezas y ninguna regla nueva.

**Lo importante es lo que NO se hizo.** El criterio de quién ve qué texto **no se toca ni se
copia**. En giro22 vive en el `functions.php` del tema: un mapa de 289 roles de WordPress a
páginas, cada una con su flipbook y su material. `GET /me/texts` reenvía el HTML que ese
shortcode produce, sin reinterpretarlo. Duplicar ese criterio aquí habría garantizado que
algún día el portal y la app le mostraran cosas distintas al mismo docente.

**Por qué se puede devolver HTML.** Es la única ruta de `edu/v1` que lo hace. Se sostiene
porque ese shortcode es HTML puro —tarjetas con enlace, imagen y un `<style>` en línea— y por
eso sobrevive a viajar por REST. Uno que dependa de `wp_enqueue_script()` no serviría: en una
petición REST esas llamadas no llegan a ninguna parte. Conviene tenerlo escrito porque en la
sesión del 17 de agosto se dio por hecho lo contrario —mirando el shortcode de Flipbook, que
sí necesita su JavaScript— y eso llevó a construir un modelo entero de asignación que para
este objetivo sobraba.

**Archivos tocados.** `includes/api/routes/class-edu-api-me-routes.php`,
`public/spa/js/views/textos.js` (nuevo), `public/spa/js/app.js`, `tests/test-me-textos.php`
(nuevo), `docs/API_CONTRATO_V1.md`.

**Cambios de esquema.** Ninguno. `edu/v1` pasa de 61 a **62 rutas**.

**Verificación.** `tests/test-me-textos.php`, 9 comprobaciones: la ruta existe, sin sesión da
401, con sesión da 200 con `html` y `vacio`, `vacio` concuerda con el contenido real
descontando el `<style>`, el HTML no trae scripts, y con el módulo `textos` apagado responde
**404, no 403**. Suite completa: 7 pruebas en verde, incluidas las 19 plantillas de la SPA.

**Riesgos / notas de despliegue.** Sin cambio de esquema: se sube y ya. Si el tab fallara, se
quita su línea de `app.js` y la SPA queda como estaba. **En Local el tab se ve raro** y es
esperado: allí quien registra `[mis_textos]` es Flipbook, cuyo HTML sí necesita JavaScript, así
que las portadas no abren. En producción el proveedor es el tema y son enlaces normales.

**Aparcado.** La rama `textos-por-institucion` tiene un modelo de asignación dentro del plugin
—catálogo de textos, acceso por institución/grado/usuario y pantalla de wp-admin— probado y
documentado, **sin fusionar**. Resuelve el día que poner roles uno por uno no escale; hoy no
hace falta. Si se retoma, hay que renumerarla: reclamaba la 1.13.0, que se llevó esta entrada.

### 2026-08-16 — Suite de pruebas y "Mis materias" en la app (v1.12.0)

**Qué se hizo.** Dos cosas: versionar las pruebas y cerrar una de las dos brechas de
paridad de la SPA.

**Pruebas (`tests/`, deuda técnica #7).** Hasta ahora cada verificación se escribía, se
corría y se tiraba. Eso costó caro: el desglose salió a producción rechazando al estudiante
y al representante, y el script de limpieza habría borrado notas reales — los dos habrían
salido en una suite que ya existiera. Ahora son **6 pruebas y 36 comprobaciones en ~50 s**,
sin dependencias nuevas.

Cada prueba corre en **su propio proceso**: un fatal en una no se lleva las demás y el estado
global de WordPress no se contamina entre pruebas que cambian de usuario. El runner repone
las extensiones de PHP a los procesos hijos cuando el padre las recibió por `-d` en vez de
por `php.ini`, que es el caso de un entorno Local.

Ninguna prueba deja nada escrito: el fixture se deshace en el shutdown pase lo que pase.

**"Mis materias" del docente.** Lo que dicta agrupado por grado, con cuántas tareas tiene
publicadas y cuántas entregas le esperan. `GET /teacher-assignments` gana `n_tareas` y
`n_entregas` como subconsultas acotadas al docente dueño de la asignación —dos docentes
pueden compartir grado y materia—. Pulsar "Notas" o "Tareas" **preselecciona el curso** en la
vista destino, vía `store.cursoPendiente`, que el selector consume y limpia al montarse.

**Archivos tocados.** `tests/` (nuevo, 8 archivos), `public/spa/js/views/docente/materias.js`
(nuevo), `public/spa/js/app.js`, `public/spa/js/store.js`,
`public/spa/js/views/docente/selector.js`, `public/spa/css/app.css`,
`includes/services/class-edu-people-service.php`.

**Cambios de esquema.** Ninguno.

**Lo que NO se pudo hacer: el tab "Mis textos".** Es la otra brecha de paridad y está
**bloqueada por el entorno**. En Local, Flipbook registra `[flipbook]` pero **`mis_textos` no
existe** —comprobado en runtime— y por eso `Edu_Modules::is_active('textos')` da falso. En
producción sí existe: el tab se ve y funciona. O sea que la pieza con la que hay que integrar
no está en el entorno de desarrollo, y construirla a ciegas sería adivinar qué devuelve ese
shortcode y si sobrevive a una llamada REST.

Hay además una duda técnica real que solo se resuelve con el código delante: un shortcode que
encola su propio CSS y JS **no funciona igual servido por REST**, porque `wp_enqueue_*` durante
`do_shortcode()` no llega a ninguna parte. Si ese es el caso, la integración correcta no es
devolver HTML sino enlazar al portal, que ya lo renderiza bien.

Para desbloquearlo hace falta una de dos: instalar en Local la versión de Flipbook que corre
en producción, o saber qué plugin registra `mis_textos` allí.


### 2026-08-14 — Una entrega, una calificación (v1.11.0)

**Qué se hizo.** Tres reglas de integridad, con un principio de fondo: **una nota con respaldo
no se sustituye por una sin respaldo**. La nota que sale de calificar una entrega se apoya en
el archivo que subió el estudiante; una tecleada en la grilla no se apoya en nada.

1. **El estudiante entrega una sola vez.** Antes podía reenviar mientras la tarea no estuviera
   calificada, y al docente le constaban varias entregas del mismo estudiante. Una entrega en
   `returned` sí admite reenvío: esa segunda entrega la pidió el docente.
2. **El docente califica una sola vez.** Recalificar en silencio borraba el vínculo con la
   entrega sin dejar constancia de por qué cambió la nota.
3. **La grilla no edita celdas con respaldo.** Si la nota del componente salió de una entrega
   calificada, el campo queda bloqueado. Las celdas vacías y las de notas manuales se siguen
   editando: ahí el docente no está pisando ninguna evidencia.

**La vía de corrección: devolver el trabajo.** `PUT /submissions/{id}/return` deja la entrega
en `returned`, **borra la nota de `grades_log`** para que deje de contar en el promedio,
recalcula el parcial y lo audita. El estudiante puede reenviar y el docente volver a calificar.
Es la única forma de deshacer una calificación, y a diferencia de recalificar deja rastro de
las dos rondas.

**Archivos tocados.** `includes/services/class-edu-submission-service.php`,
`includes/services/class-edu-score-service.php`,
`includes/services/class-edu-gradebook-service.php`,
`includes/api/routes/class-edu-api-write-routes.php`, `public/spa/js/views/tareas.js`,
`public/spa/js/views/docente/tareas.js`, `public/spa/js/views/docente/calificaciones.js`,
`public/spa/css/app.css`.

**Cambios de esquema.** Ninguno. `edu/v1` pasa de 60 a **61 rutas**.

**Verificación.** Prueba que crea su propia tarea y la borra al terminar, 9 de 9:
primera entrega aceptada y segunda rechazada (`already_submitted`); primera calificación
aceptada y segunda rechazada (`already_graded`); el gradebook marca la celda como bloqueada y
`save_batch()` la rechaza (`graded_from_assignment`); devolver deja la entrega en `returned` y
borra la nota del registro; y tras devolver, el estudiante puede reenviar.

**Riesgos / notas de despliegue.** **Cambia comportamiento.** Conviene avisar a los docentes de
que para corregir una nota ya puesta usen el botón **Devolver**, porque el campo de la grilla
va a aparecerles bloqueado con un candado y sin explicación no se entiende.


### 2026-08-14 — Desglose de las notas de cada componente, y el bug que destapó

**Qué se hizo.** La celda de un componente es el **promedio** de sus filas de `grades_log`, y
no había forma de ver de qué estaba hecha: cuando un representante reclamaba una nota, nadie
podía responder sin entrar a la base de datos.

- `Edu_Gradebook_Service::component_breakdown()` — por componente del parcial devuelve su
  promedio, cuántas notas lo forman y el detalle de cada una. Las que vienen de una tarea
  traen su título; las escritas a mano se marcan `manual`. Solo lectura.
- `GET /students/{id}/component-breakdown` — `edu/v1` pasa de 59 a **60 rutas**.
- `/gradebook` agrega `score_counts` junto a `scores`, con un `COUNT(*)` en la misma consulta.
- Interfaz en las **tres** pantallas: notas del estudiante y representante (celdas de P1 y P2),
  grilla del docente ("N notas" bajo cada celda) y tabla de cierres del rector.

**El bug que se me escapó y cómo.** La primera versión usaba `can_view_grade_subject()`, que
exige asignación docente: **al estudiante y al representante los rechazaba siempre** con "Este
recurso está fuera de tu alcance", en todas sus materias. Pasó porque la primera prueba corrió
**solo como administrador**. Ahora hay una matriz de permisos con un usuario real de cada
perfil; administrador, estudiante, representante y docente de la materia pasan, y el docente
ajeno y el representante ajeno reciben `out_of_scope`.

> Lección: en este proyecto el nivel 3 es donde han aparecido casi todos los agujeros. Probar
> un endpoint con un solo perfil no es probarlo.

**El bug de datos que destapó la función.** Con datos reales aparecieron **50 filas
duplicadas** en `grades_log` y **una celda donde una corrección había quedado promediada con
la nota equivocada** (tres valores entre 6.00 y 8.00, promedio 7.00).

Causa: la grilla tiene **un input por componente**, pero `Edu_Score_Service` hacía `INSERT` en
cada guardado, nunca reemplazaba. Guardar dos veces duplicaba; corregir un 6.00 a 8.00 dejaba
al estudiante con 7.00. El camino de las tareas ya lo resolvía bien.

Corregido: la grilla borra las notas **manuales** previas de esa celda antes de insertar. Las
notas de tareas **no se tocan** —varias tareas en un mismo componente se siguen promediando,
que es el modelo—. La sustitución se audita (`notas_sustituidas`) y se devuelve en `replaced`.

**Archivos tocados.** `includes/services/class-edu-gradebook-service.php`,
`includes/services/class-edu-score-service.php`,
`includes/api/routes/class-edu-api-gradebook-routes.php`, `public/spa/js/views/notas.js`,
`public/spa/js/views/docente/calificaciones.js`, `public/spa/js/views/rector/cierres.js`,
`public/spa/css/app.css`, `tools/limpiar-notas-duplicadas.php` (nuevo).

**Cambios de esquema.** Ninguno.

**Riesgos / notas de despliegue.** `tools/limpiar-notas-duplicadas.php` **simula por defecto**;
hay que pasar `--aplicar`. Conserva la nota más reciente de cada celda, recalcula los parciales
afectados y deja constancia en `wp_edu_audit`. Avisa en pantalla de cada celda donde la nota
vigente cambia. **Correr primero la simulación en producción y revisar esas líneas**, porque
son notas de estudiantes reales.

**Documentación corregida.** Dos cosas que decían lo contrario del código:
- `CLAUDE.md` afirmaba que `grades_log` es append-only y que nunca se borran filas. Hay dos
  reemplazos deliberados y acotados; queda descrito.
- `INTEGRATION-FLIPBOOK.md` documentaba 7 funciones públicas y 7 hooks como obligatorios.
  **Ninguno de los 14 existe.** Se le antepuso un aviso: es el diseño previsto, no el estado
  actual.

### 2026-08-14 — Entrega de tareas en la app del estudiante

**Qué se hizo.** La vista de tareas del estudiante en la SPA era **solo de lectura**: listaba
tareas, mostraba el estado y descargaba el material del docente, pero **no tenía forma de
entregar**. No era un bug: la interfaz nunca se construyó. El endpoint
`POST /assignments/{id}/submissions` existía y funcionaba desde la Fase 1, sin nadie que lo
llamara.

Se añadió el bloque "Mi entrega" dentro de la fila desplegada de cada tarea:
- Muestra la entrega existente —estado, fecha, comentario y adjuntos descargables— o avisa de
  que todavía no hay ninguna.
- Formulario con comentario y archivos múltiples, que envía por `eduApi.postForm()`.
- Reenviar reemplaza la entrega anterior; el botón cambia a "Reemplazar entrega".
- Si la entrega ya fue calificada, el formulario desaparece y se explica por qué (el servicio
  devuelve `already_graded` 409).
- Si la tarea está cerrada, tampoco se ofrece.
- Entregar fuera de plazo **sí se permite**, avisando que quedará marcada como atrasada: es el
  servidor quien decide el estado `late`, y es lo que el docente espera ver.
- El **representante no entrega por su hijo**: la vista es compartida entre estudiante y
  padre, y `edu_submit_assignment` es capability solo del estudiante. Se oculta en la interfaz
  además de estar cerrado en el servidor.

**Archivos tocados.** `public/spa/js/views/tareas.js`, `public/spa/css/app.css`.

**Cambios de esquema.** Ninguno.

**Verificación.** Se escribió un arnés que compila **las 17 plantillas** de la SPA con el mismo
`vue.global.prod.js` que se sirve en producción: 17 compilan, 0 errores. Vale la pena anotar
cómo, porque costó tres intentos: el build declara `var Vue` dentro de un IIFE (hay que
evaluarlo y exponerlo en el global, porque el código de render generado resuelve `Vue` ahí), y
Vue decodifica entidades HTML de los atributos usando el DOM real — se dispara con cualquier
`&`, y las plantillas usan `&&` en las expresiones constantemente, así que el stub de
`document` tiene que devolver valores de verdad.

**Riesgos / notas de despliegue.** Solo dos archivos, ambos estáticos. Se suben sobrescribiendo
y el navegador los recoge en la siguiente carga (el import map versiona por `EDU_VERSION`, así
que conviene subir la versión si se quiere forzar el refresco).

### 2026-08-13 — Desplegado en producción y publicado (v1.9.0)

**Qué se hizo.** Se subió la v1.9.0 a producción (`online.giro22.com.ec`) y se publicó el
repositorio: PR #1 mergeado a `main`, tag `v1.9.0` y GitHub Release con el ZIP de distribución
(47.359.273 bytes) como asset.

**La sorpresa: producción venía de la 1.0.0, no de la 1.4.0.** El repositorio no tiene ese
código, así que **no se pudo calcular un parche por diff** y hubo que subir el árbol completo.

**El actualizador de wp-admin no sirve en este servidor.** `Plugins → Subir plugin → Reemplazar`
falla con "algunos archivos no se han podido copiar", listando los `*.pack` de las carpetas
`.git` que hay dentro de `vendor/` —la misma herencia de `composer install --prefer-source` que
había en el repo—. Git los deja en solo lectura y el usuario del servidor web no puede ni
hacerles `chmod`. El fallo es **inocuo**: la comprobación de escritura de
`WP_Upgrader::clear_destination()` corre *antes* de borrar nada, así que el sitio quedó intacto.

**Método que funcionó:** FileZilla en modo **binario** (el modo Auto corrompe los `.ttf` de
mPDF), subiendo todo menos `sistema-educativo.php`, y ese archivo **de último** porque contiene
los `require_once` de los archivos nuevos. **Solo sobrescribir, nunca borrar.** `vendor/` no se
subió: su contenido no cambia entre versiones y se validó generando un boletín.

**Trampa de Windows al preparar el paquete:** descomprimir el ZIP con el Explorador en una ruta
profunda **pierde archivos en silencio** — en una prueba se perdieron 549 de 1241, medio mPDF
incluido, por el límite de 260 caracteres. El ZIP se genera con `git archive` y se extrae en
ruta corta, verificando el conteo.

**Cambios de esquema.** Ninguno que aplicar a mano: `Edu_Activator::maybe_migrate()` corre en
cada carga y se auto-controla por `edu_db_version`, así que el salto 1.0.0 → 1.9.0 aplicó
`dbDelta()` y las migraciones incrementales solo. **No hizo falta desactivar y reactivar.**

**Verificado en producción:** `readme.txt` sirve `Stable tag: 1.9.0`; `public/spa/js/app.js` y
`vue.global.prod.js` responden 200; `/wp-json/edu/v1` responde 200. Confirmado por el usuario:
**pagos, tareas y boletines funcionan**.

**Pendientes que deja abiertos.**
1. **Borrar las 8 carpetas `.git` de `vendor/` en el servidor** (~106 MB). Mientras sigan ahí,
   toda actualización desde wp-admin va a fallar igual.
2. Los 21 escenarios de adaptadores siguen sin correrse como suite. Lo que sí se comprobó:
   los 72 handlers `admin_post_*` resuelven a métodos existentes y los 102 PHP pasan `php -l`.
3. No hay auto-updater: WordPress no ofrece la actualización solo.

### 2026-08-13 — Repositorio publicable y preparación del despliegue (v1.9.0)

**Qué se hizo.** Hasta hoy todo el trabajo de las fases 1 y 2 vivía sin commitear: el
repositorio `promowebec/promoschool` tenía un único commit (`0182f25`, snapshot inicial) con
la versión 1.4.0. Se llevó el árbol a un estado publicable y se dejó listo el despliegue.

**El bug que bloqueaba todo.** El snapshot inicial había commiteado los 8 paquetes de Composer
como **gitlinks (submódulos) sin `.gitmodules`**, porque se instalaron con `--prefer-source` y
cada uno arrastraba su propio `.git`. Efecto real: quien clonara el repositorio recibía
`vendor/mpdf/mpdf` **vacío** y los boletines PDF reventaban con class-not-found. Se eliminaron
los `.git` internos y se versionó el árbol de archivos tal cual corre hoy.

No se reinstaló con Composer a propósito: `composer.lock` está desfasado de `composer.json` y
el PHP del PATH no trae `ext-gd`, así que reinstalar arriesgaba mover la versión de mPDF sin
ninguna necesidad. `vendor/` pasó de 237 MB a 132 MB — los 106 MB de diferencia eran los `.git`
internos.

**Decisión: `vendor/` se versiona.** El plugin se distribuye como ZIP para wp-admin y los
servidores de las instituciones no tienen Composer, así que mPDF tiene que viajar dentro.

**Archivos tocados.**
- `.gitignore` (nuevo) — excluye `.claude/`, la caché `tmp/` de mPDF y `demo-seed.php`.
- `.gitattributes` (nuevo) — marca `.ttf`/`.otf` como binarios; sin esto la normalización de
  finales de línea corrompería las fuentes de mPDF.
- `sistema-educativo.php`, `readme.txt` — versión 1.4.0 → 1.9.0.
- `CHANGELOG.md` — solo tenía la plantilla; se abre el registro formal en la 1.9.0.
- `readme.txt` — el `== Changelog ==` llegaba a 1.0.0 con `Stable tag: 1.9.0`; se agrega la
  entrada 1.9.0 y una sección `== Upgrade Notice ==`.
- `docs/BITACORA.md` §5 — el inventario decía 8 servicios y 36 rutas cuando el §1 ya decía 15 y
  59. Corregido contra el código.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9 y la BD ya está en 1.0.9: no
hay migración pendiente.

**Verificación ejecutada.**
- `vendor/autoload.php` carga; `Mpdf\Mpdf` y el `PdfParser` de fpdi resuelven; una generación
  de PDF de prueba devuelve 28 KB con cabecera `%PDF-`.
- Los 16 archivos PHP tocados pasan `php -l`.
- Cargando WordPress 7.0.4 completo: el plugin arranca **sin fatales**, `rest_get_server()`
  devuelve 60 patrones bajo `/edu/v1` (el índice del namespace + las 59 rutas), los 7
  shortcodes se registran —`edu_app` incluido— y `Edu_Spa`, `Edu_Submission_Service`,
  `Edu_Payment_Service`, `Edu_Report_Service`, `Edu_Attendance_Service`, `Edu_Api_Write_Routes`
  y `Edu_Api_Report_Routes` existen.

**Riesgos / notas de despliegue.**
- **La actualización es aditiva.** Sin migración, y la SPA solo aparece si se crea una página
  con `[edu_app]`. Los cuatro portales shortcode siguen registrados sirviendo sus mismas URLs:
  actualizar el plugin no cambia nada de lo que ven hoy docentes ni familias.
- **Lo que sí toca código vivo** son los refactors de `Edu_Submission_Controller` (−734 líneas)
  y `Edu_Payment_Controller`. Los handlers públicos conservan nombre y firma, pero **falta
  correr los 21 escenarios de adaptadores de wp-admin** comparando URLs de redirección antes de
  subir a producción. Es el pendiente que separa "el código está" de "sé que no rompí las
  entregas ni los pagos".
- **No hay auto-updater.** WordPress no va a ofrecer la actualización solo; hay que subir el
  ZIP por wp-admin o hacer `git pull` en el servidor. Un update checker contra GitHub Releases
  queda como trabajo posterior.
- Recordar la regla de Nginx para `uploads/edu-privado/`, que el `.htaccess` no cubre.

### 2026-08-12 — Fase 2 completa: portal del rector y adjuntos en la app (v1.9.0)

**Qué se hizo.** La app propia cubre ya los **cuatro portales**. Se sumó el del rector
—panel institucional, avance de docentes, cierres, comunicados, pagos y reportes— y se cerró
el circuito de archivos, que era el único trozo del negocio que la API no sabía servir.
El namespace REST suma una ruta (`GET /files/{id}/link`) y queda en **59**, contadas sobre el
índice de `/wp-json/edu/v1`: el "59" de la entrada anterior salía de otro conteo que incluía
la raíz del namespace.

**El rector, en seis pantallas.** Panel con KPIs y rendimiento por grado con su equivalencia
cualitativa; avance por asignación de cada docente; cierres de parcial y trimestre;
comunicados con alcance institucional; pensiones con registro manual, exoneración y enlace de
cobro; y reportes (boletines PDF y los cuatro exportes Mineduc).

En **Cierres**, cada botón pide una segunda confirmación en la propia fila en vez de abrir un
`confirm()` del navegador, porque el cierre no se deshace desde la app. El botón de trimestre
queda deshabilitado mientras los dos parciales sigan abiertos.

**Tres fallos reales que salieron al probar, no al leer.**

1. **Ninguna descarga funcionaba en el navegador.** El enlace firmado se abre con
   `window.open`, y una navegación normal no puede poner la cabecera `X-WP-Nonce`. Sin nonce,
   WordPress descarta la cookie en REST (`rest_cookie_check_errors` hace
   `wp_set_current_user( 0 )`), así que la comprobación de identidad del token fallaba y las
   cinco descargas —boletín y los cuatro exportes— respondían **401**. Se arregla incluyendo
   el nonce dentro de la URL firmada. Se descartó la alternativa de recuperar la identidad
   desde el token: habría convertido el enlace en una credencial portátil, y la garantía de
   que el enlace es personal importa tratándose de datos de menores. Con el nonce dentro, un
   tercero sin la cookie sigue recibiendo 401.

2. **`PUT` con adjuntos llegaba vacío.** PHP solo parsea `multipart/form-data` en POST: editar
   una tarea adjuntando un archivo perdía todos los campos y el servidor respondía "falta el
   título". `eduApi.postForm()` ahora envía siempre POST y pide el método real con
   `X-HTTP-Method-Override`, que WP REST ya interpreta.

3. **Borrar una tarea dejaba filas huérfanas.** El código confiaba en el `ON DELETE CASCADE`
   del esquema, pero `dbDelta()` descarta las FOREIGN KEY: en la base real **no existe ni una**
   (verificado contra `information_schema`). Se borran a mano los hijos en tres sitios:
   tareas (adjuntos, entregas, archivos de entrega, rúbricas), comunicados (destinatarios) y
   grados (pensum). Se limpiaron además **47 filas huérfanas** ya acumuladas: 1 adjunto,
   44 destinatarios de comunicados borrados y 2 filas de pensum de un grado inexistente.

**Descarga de adjuntos, que no existía.** El comentario del servicio decía "las descargas van
por URL firmada (§10)", pero el tipo `attachment` nunca se implementó: la app mostraba el
nombre del archivo y nada más. Ahora `GET /files/{id}/link?type=assignment|submission` emite el
enlace y `Edu_File_Service::locate_attachment()` decide el permiso a partir del padre —la tarea
o la entrega—, no del archivo suelto, y lo revalida al descargar. Las entregas del alumno
incluyen sus archivos (una sola consulta para todas), así que el docente por fin puede abrir lo
que le entregaron.

**Un cambio que se probó y se deshizo.** Se endureció el cierre de trimestre para exigir dos
parciales cerrados por estudiante. La suite de servicios lo rechazó: cerrar un parcial sin
notas es una vía válida y deliberada, y estaba cubierta por una prueba. Se revirtió.

**Archivos nuevos.** `public/spa/js/views/rector/` con `inicio.js`, `docentes.js`,
`cierres.js`, `pagos.js`, `reportes.js` y `comunicados.js`.

**Archivos modificados.** `includes/services/class-edu-file-service.php` (nonce en la URL
firmada, `locate_attachment()`, `attachment_link()`),
`includes/api/routes/class-edu-api-report-routes.php` (ruta del enlace y caso `attachment`),
`includes/services/class-edu-activity-service.php` (archivos de cada entrega),
`includes/services/class-edu-assignment-service.php` y
`includes/services/class-edu-announcement-service.php` (borrado explícito de hijos),
`includes/controllers/class-edu-grade-controller.php` (ídem para el pensum),
`public/spa/js/api.js` (`abrirAdjunto`, override de método), `public/spa/js/app.js`
(rutas del rector), `public/spa/js/views/tareas.js` y `views/docente/tareas.js` (adjuntos),
`public/spa/css/app.css`.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9.

**Verificación.** 261 pruebas automatizadas en verde (JWT 14, API 39, servicios 41,
lecturas 60, escrituras 46, reportes 40, más los 21 escenarios de adaptadores con las mismas
URLs de redirección de wp-admin) y 23 módulos JS sin errores. En Chrome, con un rector y un
docente reales: las seis pantallas del rector renderizan con datos; las cinco descargas
devuelven binarios válidos (`PK` en los .xlsx, `%PDF` en el boletín) y siguen rechazando el
acceso sin cookie (401), con nonce alterado (403) y con firma alterada (403); un adjunto se
sube, se descarga con su contenido exacto, se reemplaza al editar y desaparece al borrar la
tarea, sin dejar filas ni archivos sueltos. La base queda en 14 filas ↔ 14 archivos y **cero
huérfanas** en las nueve comprobaciones de integridad.

**Pendiente.** Retirar los portales shortcode cuando se confirme la paridad en producción.


### 2026-08-12 — Fase 2: portal del docente en la app (v1.8.0)

**Qué se hizo.** La app propia cubre ahora el portal del docente, el más complejo de los
cuatro: inicio, grilla de calificaciones, tareas con calificación de entregas, toma de
asistencia y comunicados. El namespace REST pasa de 56 a **59 rutas**.

**Hueco de la API que salió a la luz.** Al construir la grilla apareció que **las escrituras
de calificaciones nunca se habían expuesto**. Los servicios existían desde la etapa 1b, pero
la 1d expuso solo tareas, asistencia y comunicados, y la 1e pagos y reportes: las de notas se
quedaron sin endpoint. Se añadieron los siete que faltaban:

```
POST /gradebook/scores            POST /components        PUT /components
PUT  /trimester-scores            POST /trimester-scores/close-parcial
POST /trimester-scores/close-trimester                    PUT /grades/{id}/pensum
```

Con esto la API sí cubre los seis dominios completos, lectura y escritura.

**La grilla de calificaciones** respeta las reglas del negocio al pie de la letra: una celda
vacía es *sin calificar*, no cero; solo se envían las celdas que el docente tocó; una celda
inválida no tumba el guardado —el servidor guarda el resto y devuelve el detalle—; y la fila de
un estudiante con el parcial cerrado queda bloqueada. Incluye crear un componente evaluable al
vuelo sin salir de la pantalla.

**Los selectores no cuestan llamadas.** Grado, materia y trimestre salen de `GET /me`, que ya
trae las asignaciones del docente y los trimestres del período activo.

**Cache de módulos, resuelto.** Los módulos ES se importan por URL y esas URLs no llevaban
versión: al actualizar un archivo, el navegador seguía sirviendo el anterior de su caché. Ahora
`Edu_Spa::print_import_map()` genera un *import map* con la fecha de modificación de cada
archivo, y los imports usan especificadores `@edu/...`. Es el equivalente sin compilación al
hash de un bundler. Va en `wp_footer` con prioridad 5, porque `wp_head` ya se imprimió cuando
el shortcode se renderiza.

**Dos correcciones de la primera entrega de la Fase 2.**
1. `GET /me` devuelve el tipo de perfil en inglés (`teacher`), y el mapeo a portal solo
   traducía `student` y `parent`: al docente le salía "esta parte todavía no está en la app".
2. Un enlace directo a una ruta del docente caía en Inicio, porque el hash se leía antes de
   saber qué portal era. Ahora se relee al cargar el perfil.

**Archivos nuevos.** `public/spa/js/views/docente/` con `selector.js`, `inicio.js`,
`calificaciones.js`, `tareas.js`, `asistencia.js` y `comunicados.js`.

**Archivos modificados.** `includes/class-edu-spa.php` (import map),
`includes/api/routes/class-edu-api-write-routes.php` (7 endpoints),
`public/spa/js/app.js` (rutas por portal), `public/spa/js/store.js` (mapeo de perfil),
`public/spa/css/app.css`, `readme.txt`. Todos los módulos JS pasaron a importar con `@edu/`.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9.

**Verificación.** Probado en Chrome con un docente real: se creó un componente evaluable desde
la grilla, se cargó una nota escrita con coma ("8,5") y el servidor devolvió el parcial
calculado 8.50 con su cualitativa A-; se marcó un atraso y la asistencia quedó registrada. Se
comprobó además el rechazo de una nota fuera de rango: el campo se marca en rojo, el servidor
responde "Se guardaron 0 nota(s). 1 celda(s) no se pudieron guardar" y **la nota anterior se
conserva**. 226 pruebas automatizadas en verde y 17 módulos JS sin errores de sintaxis.

**Pendiente.** El portal del rector. Y en la SPA del docente faltan los adjuntos de tarea
(subida de archivos) y los cierres de parcial y trimestre, que ya tienen endpoint.


### 2026-08-12 — Fase 2 arranca: app propia para estudiante y representante (v1.7.0)

**Qué se hizo.** Primera entrega de la aplicación propia, que consume la API `edu/v1`.
Cubre los portales de **estudiante** y **representante**, los dos más simples y los que casi
solo consultan datos.

**Decisiones de arranque.**
- **Vue 3 sin compilación.** Se empaqueta `vue.global.prod.js` (154 KB) en el plugin y los
  componentes son objetos JS planos con la plantilla en una cadena. **No hay npm, ni Vite, ni
  paso de build**: desplegar es copiar archivos, igual que el resto del plugin. Los módulos ES
  nativos (`type="module"`) dan `import`/`export` sin compilar nada.
- **Mismo dominio que WordPress**, así que la app se autentica con la cookie de sesión más
  `X-WP-Nonce`. Sin CORS y sin guardar tokens en el navegador. El token Bearer de la API sigue
  disponible para una app instalada o integraciones.
- **Se reutiliza `public/css/portales.css` tal cual**: mismo lenguaje visual que los portales
  que va a reemplazar. `spa/css/app.css` solo añade lo que faltaba (estados de carga, chips,
  badges, listas).

**Cómo se monta.** Shortcode `[edu_app]` en cualquier página. `Edu_Spa` encola los assets,
pasa los datos mínimos de arranque y renderiza `<div id="edu-app">`. Si el visitante no tiene
sesión, muestra un aviso con enlace al login del sitio (respeta Ultimate Member).

**Estructura.**

```
public/spa/
├── vendor/vue.global.prod.js
├── css/app.css
└── js/
    ├── api.js          cliente REST con nonce y errores normalizados
    ├── store.js        estado compartido y formateadores
    ├── components.js   piezas reutilizables (tarjeta, métrica, nota, badge)
    ├── app.js          layout, menú, router por hash y arranque
    └── views/          inicio · notas · tareas · asistencia · comunicados · pagos · boletines
```

Las vistas de notas, tareas y asistencia **sirven a los dos portales**: lo único que cambia es
qué `student_id` hay en el store. El representante con más de un hijo ve un selector que
recarga todas las vistas al cambiar.

**Portales congelados.** Los 4 shortcodes pasan a mantenimiento correctivo: se corrigen
errores, no se agregan funciones. Llevan un aviso en la cabecera del archivo. Motivo: mantener
dos interfaces vivas obliga a construir y depurar cada pantalla dos veces, y mientras se les
sigan añadiendo funciones la paridad nunca llega. **No afecta a wp-admin.**

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9.

**Verificación.** Probada en Chrome contra el sitio real, con una institución de demostración
y dos sesiones (estudiante y representante):
- El promedio, la asistencia y las cualitativas coinciden con los datos cargados (8.68 · 90.91%
  · A-/B+), y la fórmula sumativa se detecta por el subnivel del grado.
- El acuse de recibo de un comunicado funciona de punta a punta: el contador baja y queda
  registrada la fecha de confirmación.
- El selector de hijo recarga todas las vistas (al pasar a un hijo con 6.30 aparece C+ naranja
  y la asistencia queda vacía, que es lo correcto).
- Los menús de Pagos y Boletines solo aparecen para el representante; las secciones de módulos
  apagados no se muestran.
- Sin errores en la consola del navegador. Sintaxis de los 11 módulos JS verificada con Node.

**Pendiente conocido.** El ancho de la app lo limita la plantilla del tema; conviene usar una
plantilla a ancho completo en la página que la aloje. Faltan los portales de docente y rector.


### 2026-08-12 — API `edu/v1` etapa 1e: pagos, reportes y dashboards (v1.6.0) · **Fase 1 completa**

**Qué se hizo.** Los últimos 12 endpoints. El namespace queda en **56 rutas** y la API cubre
los seis dominios: calificaciones, tareas, asistencia, comunicados, pagos y boletines/reportes.
Con esto el frontend propio (Fase 2) puede construirse entero sin ninguna pantalla de WordPress.

| Servicio nuevo | Contenido |
|---|---|
| `Edu_Payment_Service` | configuración, generación de cuotas, pago manual, exoneración, links de pago y suspensión de morosos |
| `Edu_Report_Service` | dashboard del rector, del docente, panel de docentes y autorización de binarios |

```
GET/PUT /payment-config          POST /payments/generate-monthly
POST    /payments/{id}/manual    POST /payments/{id}/waive
POST    /payments/{id}/link      POST /payments/suspend-overdue
GET     /reports/boletin         GET  /reports/mineduc/{tipo}
GET     /dashboard/rector        GET  /dashboard/docente
GET     /dashboard/teacher-panel GET  /files/download
```

`GET /dashboard/teacher-panel` cierra la **deuda técnica #3**: el panel de docentes existía
solo en wp-admin y ahora la app lo tiene igual.

**Descargas firmadas.** Los reportes no devuelven el binario: validan permiso y responden
`{url, expires_at}` con un token HMAC de 5 minutos atado al usuario. El navegador abre esa URL
—donde no puede mandar la cabecera `Authorization`— y `/files/download` verifica firma,
vencimiento y titular, **revalida el permiso** y recién entonces sirve el PDF o el .xlsx con
los generadores de siempre (mPDF y `Edu_Xlsx_Writer`). Compartir el enlace no sirve: emitido
para otra cuenta responde 403.

**Lo que NO se tocó, a propósito.** El circuito de Payphone (inicio, retorno del navegador y
webhook) sigue en el controller: son redirecciones y llamadas de la pasarela. La invariante del
hardening v1.0.9 sigue intacta: **un pago solo se marca pagado desde
`confirm_and_mark_paid()`**, con confirmación server-side.

**Hardening.** `waive`, `register_manual` y `generate_link` solo miraban la capability: con el
ID bastaba para exonerar o marcar pagada una cuota **de otra institución**. Ahora todas validan
pertenencia. `suspend_overdue` tampoco validaba el período ni acotaba por institución: podía
suspender cuentas ajenas. Corregido. Y se añadió auditoría a exonerar, registrar pago manual y
suspender morosos, que antes no dejaban rastro — algo llamativo tratándose de dinero.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9 desde hace seis versiones.

**Verificación.** 40 pruebas por HTTP real: los tres dashboards con cifras comprobadas
(promedio 8.40 con su cualitativa B+, alerta de asistencia al 25%), el ciclo completo de pagos
y las URLs firmadas, incluido el rechazo de un token emitido para otra cuenta y de uno
manipulado. Total acumulado de la Fase 1: **253 pruebas en verde** (14 JWT + 39 API + 41
servicios + 60 lecturas + 46 escrituras + 40 reportes + 13 adaptadores de wp-admin).


### 2026-08-12 — API `edu/v1` etapa 1d: escrituras de tareas, asistencia y comunicados (v1.5.0)

**Qué se hizo.** Los cuatro dominios que quedaban salieron de sus controllers, y con ellos
llegaron **15 endpoints de escritura**. El namespace pasa de 36 a **44 rutas**. Con esto la
app puede operar el día a día del docente y del estudiante, no solo consultarlo.

| Servicio nuevo | Contenido |
|---|---|
| `Edu_File_Service` | Almacenamiento privado compartido por tareas y entregas: tamaño y extensiones permitidas, `ensure_protected_dir()`, `store_uploads()`, `url_to_path()`, `delete_physical()`, `download_url()`, `stream()` |
| `Edu_Assignment_Service` | `save()`, `publish()`, `close()`, `delete()`, adjuntos, `derive_type()`, `load_for_manage()`, `can_access()` |
| `Edu_Submission_Service` | `submit()`, `grade()`, `save_recovery_settings()`, `submit_recovery()`, `grade_recovery()`, `can_download()` |
| `Edu_Attendance_Service` | `save()`, `flatten_matrix()` |
| `Edu_Announcement_Service` | `send()`, `acknowledge()`, `delete()` |

Los cuatro controllers correspondientes quedaron como adaptadores. Se conservan como
envoltorios delegantes `Edu_Assignment_Task_Controller::ensure_protected_dir()`,
`::get_download_url()`, `::derive_type()`, `::handle_file_uploads()` y sus constantes, porque
los usan el activator, las vistas y los portales.

**Endpoints nuevos.**

```
POST   /assignments                      PUT/PATCH /assignments/{id}
DELETE /assignments/{id}                 POST      /assignments/{id}/publish
POST   /assignments/{id}/close           PUT       /assignments/{id}/recovery-settings
POST   /assignments/{id}/submissions     POST      /assignments/{id}/recovery
PUT    /submissions/{id}/grade           PUT       /submissions/{id}/recovery-grade
PUT    /attendance
POST   /announcements                    DELETE    /announcements/{id}
POST   /announcements/{id}/acknowledge
```

**Hardening.** Tres huecos que la extraccion dejo a la vista:

1. **Borrado de comunicados sin dueno.** `handle_delete()` solo miraba la capability:
   cualquiera con `edu_grade_students` podia borrar el comunicado de otro sabiendo el ID.
   Ahora quien no ve toda la institucion solo borra lo que el envio, y el rector solo dentro
   de su institucion.
2. **Acuse de recibo sin verificar destinatario.** Se podia marcar como leido un comunicado
   ajeno. Ahora se exige ser destinatario.
3. **Calificacion de entregas ajenas.** Calificar y configurar la mejora no comprobaban la
   materia: un docente podia calificar entregas de una materia que no dicta. Ahora pasan por
   `can_view_grade_subject()`.

**Correccion menor.** `handle_save_recovery_settings()` pasaba `'NULL'` como formato de
`$wpdb->update()` (los validos son `%s`, `%d`, `%f`). Ahora usa `%s`.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9.

**Verificacion.** 46 pruebas por HTTP real que recorren el circuito completo: crear tarea con
componente al vuelo (el tipo se deduce solo: "Lecciones" da `leccion`), publicar, entregar,
calificar 16/20 con normalizacion a 8.00, comprobar que la nota aparece en el gradebook,
recalificar sin duplicar filas, cerrar, habilitar la mejora, entregarla y calificarla
conservando la MEJOR de las dos notas. Mas asistencia (incluido que guardar el dia sin
novedades marca presente), comunicados con destinatarios, bandeja y acuse de recibo, y todos
los accesos cruzados que deben fallar. Y 13 pruebas de adaptadores que confirman que las nueve
pantallas de wp-admin siguen redirigiendo exactamente igual. Las suites anteriores siguen en
verde: 14 del JWT, 39 de la 1a, 41 de la 1b y 60 de la 1c.


### 2026-08-11 — API `edu/v1` etapa 1c: endpoints de lectura (v1.4.0)

**Qué se hizo.** 27 endpoints `GET` que cubren los seis dominios. El namespace `edu/v1` pasa
de 9 a **36 rutas**. Con esto la app de la Fase 2 se puede construir entera sin exponer
todavía ninguna escritura.

| Servicio de lectura nuevo | Cubre |
|---|---|
| `Edu_Catalog_Service` | instituciones, períodos, trimestres, grados, catálogo Mineduc, materias, pensum |
| `Edu_People_Service` | docentes, estudiantes (paginado), representantes, asignaciones |
| `Edu_Gradebook_Service` | componentes, gradebook, notas de trimestre, resumen anual, boleta |
| `Edu_Activity_Service` | tareas, entregas, asistencia, comunicados, bandeja propia, pagos, auditoría |

Rutas nuevas en `includes/api/routes/`: `catalog`, `gradebook`, `activity`.

**Alcance personal en todas las lecturas.** Helpers nuevos en `Edu_Service`: `identity()`,
`own_children_ids()`, `own_grade_ids()`, `teacher_has_assignment()`, `can_view_student()`,
`can_view_grade_subject()`. El docente solo ve sus grados, materias, estudiantes y
asignaciones; el representante solo a sus hijos; el estudiante solo a sí mismo. Cada regla
tiene una prueba que intenta el acceso cruzado y exige un 403.

**`GET /gradebook`** cumple el §8.1 del contrato: `scores` como mapa `component_id → nota`,
`null` para "sin calificar" (que no es cero), promedio y no última nota, `computed_score` y
`cualitativa` resueltos en el servidor, y `context.formula` derivada del subnivel.

**Corrección de seguridad hallada probando.** Sin token, `/gradebook` respondía **400** en vez
de 401: WordPress valida los parámetros obligatorios **antes** del `permission_callback`, así
que la petición anónima moría en la validación y revelaba qué parámetros espera la ruta. Se
añadió un corte en `rest_authentication_errors` que exige sesión en las rutas privadas de
`edu/v1` antes del dispatch, exceptuando `/auth/token`, `/auth/refresh`, `/payphone/webhook`,
el índice del namespace y el preflight `OPTIONS`.

**Dos bugs preexistentes más del `institution_id` inexistente**, en
`public/shortcodes/class-edu-shortcode-rector.php` (el portal del rector, no el wp-admin):

1. El KPI "Docentes" usaba `wp_edu_teachers WHERE institution_id` — columna que no existe.
   Mostraba 0 y escribía un error de base de datos en cada carga. Es el mismo bug corregido
   en `admin/views/inicio.php` en la v1.2.0.
2. Peor: la consulta de **comunicados** tenía la misma referencia dentro de un `EXISTS`, lo que
   hacía fallar **toda** la consulta. El listado de comunicados del portal del rector salía
   siempre vacío. El "fix con condición triple" registrado en mayo nunca llegó a funcionar por
   esto. Ahora el vínculo docente–institución se resuelve por sus asignaciones y por
   `usermeta.edu_institution_id`.

**Archivos nuevos.** `includes/services/class-edu-catalog-service.php`,
`class-edu-people-service.php`, `class-edu-gradebook-service.php`,
`class-edu-activity-service.php`; `includes/api/routes/class-edu-api-catalog-routes.php`,
`class-edu-api-gradebook-routes.php`, `class-edu-api-activity-routes.php`.

**Archivos modificados.** `includes/services/class-edu-service.php` (helpers de alcance),
`includes/api/class-edu-api.php` (`from_service()`, `from_service_collection()`, registro de
rutas), `includes/api/class-edu-api-auth.php` (corte de 401),
`public/shortcodes/class-edu-shortcode-rector.php` (los dos bugs), `sistema-educativo.php`
(requires + v1.4.0), `readme.txt`.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9.

**Verificación.** 60 pruebas por HTTP real con cuatro sesiones simultáneas (rector, docente,
representante y estudiante) sobre una institución de prueba con dos grados, dos materias, tres
estudiantes, notas cargadas y un docente asignado a una sola materia. Cubren el contenido del
gradebook, la paginación con `X-WP-Total`, el gate de módulos encendido y apagado, la
validación de fechas, el 401 sin sesión y los accesos cruzados que deben fallar. Las suites
anteriores siguen en verde: 39 de la 1a, 41 de la 1b, 14 del JWT y los 10 adaptadores de
wp-admin con sus URLs intactas.

### 2026-08-11 — API `edu/v1` etapa 1b: capa de servicios de calificaciones (v1.3.0)

**Qué se hizo.** El dominio de calificaciones dejó de vivir dentro de los controllers. Ahora
la lógica está en `includes/services/` y los controllers son adaptadores de transporte: nonce,
traducción de `$_POST` y redirección. Es el patrón que permite que la app y el wp-admin
compartan una sola implementación de cada regla.

| Servicio | Métodos |
|---|---|
| `Edu_Service` (base) | `error()`, `require_cap()`, `require_institution()`, `validate_parcial()`, `check_scope()`, `active_student_ids()`, `uses_sumativa()`, `formula()`, `parse_score()` |
| `Edu_Score_Service` | `save_batch()`, `flatten_matrix()` |
| `Edu_Trimester_Score_Service` | `save_exam()`, `close_parcial()`, `close_trimester()` |
| `Edu_Curriculum_Service` | `save_pensum()`, `save_components()`, `resolve_or_create_component()`, `puede_crear_componente()` |

Un servicio nunca lee `$_POST`, no imprime, no redirige y no llama a `wp_die()`: recibe un
array ya saneado y devuelve un array o un `WP_Error`. Los códigos de error son los mismos
strings que ya usaban las vistas (`invalid_scope`, `no_components`, `invalid_parcial`,
`invalid_subject`, `invalid_trimester`, `no_students`, `parcials_open`, `invalid_grade`), así
que ningún mensaje de admin cambió. La capa REST les antepondrá `edu_`.

**Hardening que salió a la luz al extraer.** Dos huecos previos, ninguno con efecto en el uso
normal de las pantallas:

1. **Notas en un parcial cerrado.** La pantalla deshabilita las casillas de los estudiantes con
   el parcial cerrado, pero el servidor no lo comprobaba: un POST fabricado insertaba filas en
   `grades_log`. No alteraban la nota (el calculador se niega a recalcular un parcial cerrado),
   pero ensuciaban el log y habrían contado si el parcial se reabría. Ahora se rechazan y se
   reportan como `partial_closed`.
2. **Cierres sin validar institución.** `close_parcial()` y `close_trimester()` solo miraban la
   capability: un rector podía cerrar un parcial de otra institución con un POST fabricado.
   Ahora pasan por `check_scope()`. Se agregó el mensaje de `invalid_scope` a la vista Cierres.

**Corrección a la especificación.** El contrato decía que un parcial cerrado devolvería 409
para todo el lote. Es incorrecto: `parcial_scores.is_closed` es **por estudiante**. El servicio
salta a los cerrados y guarda los demás. Corregido el §8.2 del contrato.

**Archivos nuevos.** `includes/services/class-edu-service.php`,
`class-edu-score-service.php`, `class-edu-trimester-score-service.php`,
`class-edu-curriculum-service.php`.

**Archivos modificados.** Los tres controllers (`score`, `trimester-score`, `curriculum`)
reescritos como adaptadores; `sistema-educativo.php` (requires + v1.3.0);
`admin/views/cierres.php` (mensaje de `invalid_scope`); `readme.txt`.
`Edu_Curriculum_Controller::resolve_or_create_component()` queda como envoltorio delegante:
lo llama `Edu_Assignment_Task_Controller` y lo llamarán las integraciones externas.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9.

**Verificación.** 41 pruebas funcionales de los servicios sobre una institución de prueba
creada y borrada por la propia suite: renormalización de pesos (un estudiante con un solo
componente calificado saca 7.00, no 4.67), promedio de varias notas en el mismo componente,
fórmula sumativa con proyecto, conservación del examen al enviar solo el proyecto, los dos
cierres y su orden, protección de componentes con notas, aislamiento entre instituciones y
permisos por rol. Más 10 pruebas de los adaptadores que ejecutan cada handler con nonce y
`$_POST` reales y comparan la URL de redirección con la que esperaba cada vista: las diez
coinciden exactamente con el comportamiento anterior. Las 39 pruebas de la etapa 1a siguen en
verde y no aparecieron errores nuevos en el log.

### 2026-08-11 — API `edu/v1` etapa 1a: puerta de entrada (v1.2.0)

**Qué se hizo.** Primera implementación del contrato: la infraestructura de la API y el
flujo completo de autenticación. Con esto una app externa ya puede iniciar sesión y
preguntar quién es; falta exponer los dominios (notas, tareas, etc.).

Endpoints vivos: `POST /auth/token`, `POST /auth/refresh`, `POST /auth/revoke`,
`GET /me`, `PUT /me/password`, `GET /me/sessions`.

- **JWT propio HS256** escrito a mano con `hash_hmac()` — sin dependencias de Composer.
  Access de 15 min; rechaza `alg=none`, firma alterada, emisor ajeno y token vencido.
- **Refresh rotatorio** de 30 días, guardado **hasheado** (SHA-256) en
  `usermeta.edu_refresh_tokens` con etiqueta de dispositivo; máximo 10 dispositivos. Al
  refrescar se invalida el anterior: reutilizarlo devuelve 401.
- **Revocación inmediata** vía `usermeta.edu_token_version`, que va dentro del token. Se
  sube al suspender la cuenta, al cambiar la contraseña y con `revoke?all=true`.
- **Rate limit** de 5 intentos fallidos por (usuario + IP) cada 15 min → 429 con `Retry-After`.
- **`GET /me`** devuelve en una sola llamada: perfil, roles, capabilities, institución,
  período activo con sus trimestres, mapa de módulos activos y el bloque que corresponda
  (asignaciones del docente, grado del estudiante, hijos del representante).
- El login pasa por `wp_authenticate()`, así que sigue corriendo el bloqueo de cuentas
  suspendidas y la compatibilidad con Ultimate Member.

**Hallazgo de seguridad durante las pruebas.** `rest_send_cors_headers()` del core de
WordPress refleja `Access-Control-Allow-Origin` para **cualquier** origen, y con
`Allow-Credentials: true`. Añadir las cabeceras propias no basta: hay que **retirar** las del
core con `header_remove()` cuando el origen no está en la lista blanca. Sin eso, la lista
blanca no servía de nada. Corregido y cubierto con una prueba de origen hostil.

**Archivos nuevos.** `includes/api/class-edu-api-jwt.php`, `includes/api/class-edu-api-auth.php`,
`includes/api/class-edu-api.php`, `includes/api/routes/class-edu-api-auth-routes.php`,
`includes/api/routes/class-edu-api-me-routes.php`.

**Archivos modificados.** `sistema-educativo.php` (requires + `Edu_Api::register()`, v1.2.0),
`includes/class-edu-context.php` (nuevo `override_institution_id()`, solo en memoria),
`includes/class-edu-activator.php` (genera `edu_api_secret`),
`includes/controllers/class-edu-account-controller.php` (nuevo hook `edu_account_suspended`),
`includes/controllers/class-edu-settings-controller.php` y `admin/views/ajustes.php`
(sección "API REST": dominios autorizados y casilla para cerrar todas las sesiones),
`readme.txt`.

**Bug preexistente corregido de paso.** `admin/views/inicio.php` contaba docentes con
`SELECT COUNT(*) FROM wp_edu_teachers WHERE institution_id = %d`, pero esa tabla **no tiene**
`institution_id`: el KPI "Docentes" del dashboard del rector mostraba 0 y llenaba el log de
errores de base de datos. Ahora hace JOIN con `usermeta.edu_institution_id`, el mismo criterio
que ya usaba la lista de `admin/views/docentes.php`. Verificado: cuenta 2 de 2, sin error.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9; `EDU_VERSION` sube a 1.2.0.
Lo nuevo vive en opciones (`edu_api_secret`, `edu_api_allowed_origins`) y usermeta
(`edu_token_version`, `edu_refresh_tokens`).

**Verificación.** 39 pruebas end-to-end por HTTP contra el sitio de Local (con usuario
temporal, creado y borrado por la propia prueba) y 14 unitarias del JWT. Todas en verde.
wp-admin y los portales sin regresión: el filtro `determine_current_user` solo actúa si llega
una cabecera `Authorization: Bearer`, de modo que la autenticación por cookie queda intacta.

**Notas de despliegue.** En Apache hace falta `CGIPassAuth On` (o la `RewriteRule` que copia
la cabecera) para que llegue el `Authorization`. En producción el login exige HTTPS; en
entornos `local`/`development` se permite HTTP para poder desarrollar con Local. Si la app
vivirá en otro dominio, hay que cargarlo en **Ajustes → API REST → Dominios autorizados**.

### 2026-08-11 — Contrato de la API `edu/v1` (Fase 1 de plataforma propia)

**Qué se hizo.** Documento de diseño `docs/API_CONTRATO_V1.md`: el contrato completo de la
API REST que convierte al plugin en backend único de la plataforma propia (Opción A). Es
diseño, **no hay código nuevo**.

Contenido: convenciones (URL, formatos, paginación, errores), autenticación, autorización en
tres niveles, gate de módulos, catálogo de ~90 endpoints en 9 dominios, detalle fino de los
dos endpoints críticos (`GET /gradebook` y `POST /gradebook/scores`), formas canónicas de los
recursos, manejo de archivos, catálogo de códigos de error, invariantes de seguridad y plan de
implementación en 5 etapas.

**Hallazgo que condiciona todo el diseño.** Los controllers **no son reutilizables desde REST**:
`check_admin_referer()`, lectura directa de `$_POST`, `wp_die()` y `wp_safe_redirect() + exit`.
El contrato define por eso una **capa de servicios** (`includes/services/`) con métodos puros
que devuelven `array|WP_Error`, y deja controllers y endpoints REST como dos adaptadores
delgados sobre ella. Sin esa extracción, la promesa de la Opción A —*un cambio aplica a plugin
y app*— no se cumple.

**Decisiones fijadas.**
- Auth por **JWT propio HMAC-SHA256** (access 15 min + refresh rotatorio 30 días), implementado
  a mano con `hash_hmac()` — sin nuevas dependencias de Composer. Revocación masiva vía
  `usermeta.edu_token_version`. Application Passwords para integraciones; cookie+nonce sigue
  válido en el mismo dominio.
- Formato de error nativo de `WP_Error`, reutilizando los códigos internos existentes
  (`invalid_scope`, `no_components`, `invalid_parcial`) con prefijo `edu_`.
- **Las fórmulas de cálculo y la equivalencia cualitativa se resuelven siempre en el servidor.**
  La API entrega `computed_score` y `cualitativa` ya calculados: nunca se duplican en JavaScript.
- Módulo apagado → **404** (no 403), y `GET /me` publica el mapa de módulos activos.
- Binarios (PDF/XLSX/ZIP) y archivos privados vía **URL firmada de 5 minutos**, porque el
  navegador no puede mandar `Authorization` en una descarga directa.

**Archivos tocados.** `docs/API_CONTRATO_V1.md` (nuevo), `docs/BITACORA.md`.

**Cambios de esquema.** Ninguno, ni ahora ni en la implementación prevista: todo lo nuevo vive
en `wp_options` y `wp_usermeta`. `EDU_DB_VERSION` sigue en 1.0.9.

**Notas de despliegue.** Apache descarta la cabecera `Authorization` salvo `CGIPassAuth On` o
una regla `RewriteRule` — mismo tipo de gotcha que la regla de Nginx para `edu-privado`.
Quedan 5 decisiones abiertas en la §14 del contrato, previas a escribir código.

### 2026-07-29 — Componente evaluable unificado y creado al vuelo (v1.1.0)

**Qué se hizo.** El formulario de tarea pedía dos campos que en la práctica decían lo
mismo (*Componente evaluable* y *Tipo*), y para poder elegir un componente había que
salir antes a la pantalla *Componentes evaluables*. Ahora es **un solo campo**,
*"Se evalúa como"*, con tres modos: elegir un componente existente, `➕ Crear componente
nuevo…` (escribiendo el nombre ahí mismo) o *Sin vincular*.

- El campo `Tipo` desapareció del formulario. La columna `assignments.type` se conserva
  (la usan el filtro del listado y los exportes Mineduc) y se rellena automáticamente
  con `Edu_Assignment_Task_Controller::derive_type()`, que deduce el tipo por palabras
  clave del nombre del componente (o del título si no hay componente).
- Componente nuevo nace con peso **1.00**, es decir pesa igual que los demás. Si se
  escribe un nombre que ya existe en el mismo parcial **no se duplica**: se reutiliza el
  existente y las notas se promedian entre sí.
- Los permisos se validan en el helper: el rector puede crear en cualquier materia de su
  institución; el docente solo en materias de sus asignaciones activas.
- En *Componentes evaluables*, un peso vacío ya no descartaba la fila en silencio: ahora
  asume 1.00.

**Archivos tocados.**
- `includes/controllers/class-edu-curriculum-controller.php` — nuevo
  `resolve_or_create_component()` + `puede_crear_componente()`; peso vacío → 1.00.
- `includes/controllers/class-edu-assignment-task-controller.php` — constantes
  `VALID_TYPES` y `TYPE_KEYWORDS`, nuevo `derive_type()`, resolución del componente en
  `handle_save()`, carga de `$existing` adelantada.
- `admin/views/tareas.php` — campo unificado + JS del toggle.
- `admin/views/componentes.php` — pesos por defecto en 1.00 y textos de ayuda.
- `public/shortcodes/class-edu-shortcode-docente.php` — mismo campo en los formularios de
  nueva tarea y edición; nuevas funciones JS `eduFillComponentes()` y
  `eduToggleNuevoComponente()`.

**Cambios de esquema.** Ninguno. `EDU_DB_VERSION` sigue en 1.0.9; `EDU_VERSION` sube a 1.1.0.

**Notas de despliegue.** Retrocompatible: el controller sigue aceptando un `type`
explícito si algún llamador externo lo envía, lo que deja el camino listo para el puente
con Flipbook/H5P. Las tareas existentes conservan su tipo.

---

## 3. Mapa de versiones y migraciones de esquema

Las migraciones incrementales viven en `Edu_Activator::run_incremental_migrations()` y se disparan desde `maybe_migrate()` cuando `edu_db_version` es distinta de `EDU_DB_VERSION`.

| Versión | Cambio de esquema | Motivo |
|---|---|---|
| 1.0.0 | 28 tablas iniciales + catálogo Mineduc | Fase 0 |
| 1.0.1 | `assignments.component_id` | Vincular tarea con componente evaluable |
| 1.0.2 – 1.0.3 | (sin cambio de esquema) | Fases 3–5, solo UI y controllers |
| 1.0.4 | `assignments.allow_recovery`, `assignments.recovery_due_date`, `submissions.recovery_*` | Mejora/recuperación de tareas |
| 1.0.5 | `trimester_scores.final_exam_score`, `trimester_scores.proyecto_score` | Fórmula sumativa Instructivo 2025 |
| 1.0.6 | Tablas `payments` y `payment_config` | Módulo de pensiones Payphone |
| 1.0.7 | `grade_components.created_by` | Componentes propios del docente |
| 1.0.8 | `students.sexo`, `students.direccion` | Nómina AMIE |
| 1.0.9 | (sin cambio de esquema) | Hardening y revisión integral |
| 1.1.0 | (sin cambio de esquema) | Componente evaluable unificado y creado al vuelo |
| 1.2.0 | (sin cambio de esquema) | API `edu/v1` etapa 1a: autenticación por token y `GET /me` |
| 1.3.0 | (sin cambio de esquema) | API `edu/v1` etapa 1b: capa de servicios de calificaciones |
| 1.4.0 | (sin cambio de esquema) | API `edu/v1` etapa 1c: 27 endpoints de lectura |
| 1.5.0 | (sin cambio de esquema) | API `edu/v1` etapa 1d: 15 endpoints de escritura |
| 1.6.0 | (sin cambio de esquema) | API `edu/v1` etapa 1e: pagos, reportes y dashboards — Fase 1 completa |
| 1.7.0 | (sin cambio de esquema) | Fase 2: app propia (Vue 3 sin build) para estudiante y representante |
| 1.8.0 | (sin cambio de esquema) | Fase 2: portal del docente + escrituras de calificaciones en la API |
| 1.9.0 | (sin cambio de esquema) | Fase 2 completa: portal del rector, descarga de adjuntos y arreglo de las descargas firmadas |
| 1.16.0 | (sin cambio de esquema) | Modo de calificación «solo trimestre» por institución (1.10–1.15: ver entradas de la §2.bis) |
| 1.17.0 | (sin cambio de esquema) | Parciales sin ponderación: cada nota vale igual; recálculo único de las notas abiertas |
| 1.18.0 | `subjects.sub_levels` (esquema 1.0.12) | Materias propias en todos los niveles o solo en uno |
| 1.18.1 | (sin cambio de esquema) | Solo producción (giro22): arreglos de importación CSV del 21 oct sobre la 1.18.0, sin la Fase A. En el repositorio va dentro de la 1.19.0 |
| 1.19.0 | (sin cambio de esquema) | Fase A: examen y proyecto en la app; el docente solo escribe notas en sus materias |
| 1.19.1 | (sin cambio de esquema) | Clases bajo demanda (`Edu_Autoloader`), sin aviso de traducciones tempranas; portal rector: carga de notas por docente |
| 1.20.0 | (sin cambio de esquema) | Mejora de tareas en la app (docente la activa y califica, estudiante la entrega); la mejora se entrega y se califica una vez, solo del grado de la tarea |
| 1.21.0 | (sin cambio de esquema) | Pago en línea del representante en la app (Payphone); portal docente de la app completo (inicio, tareas, asistencia por materia y resumen, comunicados) |

---

## 4. Inventario de base de datos (31 tablas)

**Core institucional (7):** `institutions`, `periods`, `trimesters`, `grades`, `subjects_catalog`, `subjects`, `grade_subjects`

**Personas (5):** `teachers`, `students`, `parents`, `parent_student`, `teacher_assignments`

**Académico (11):** `assignments`, `assignment_files`, `submissions`, `submission_files`, `rubrics`, `rubric_scores`, `grade_components`, `grades_log`, `parcial_scores`, `trimester_scores`, `year_scores`

**Asistencia (1):** `attendance`

**Comunicación (3):** `announcement_templates`, `announcements`, `announcement_recipients`

**Pagos (2):** `payments`, `payment_config`

**Auditoría (1):** `audit`

---

## 5. Inventario de código

### Servicios — `includes/services/` (16)
Base: `Edu_Service` (capabilities, `check_scope()`, alcance personal).
Escritura: `Edu_Score_Service`, `Edu_Trimester_Score_Service`, `Edu_Curriculum_Service`,
`Edu_Assignment_Service`, `Edu_Submission_Service`, `Edu_Attendance_Service`,
`Edu_Announcement_Service`, `Edu_Payment_Service`, `Edu_File_Service`.
Lectura: `Edu_Catalog_Service`, `Edu_People_Service`, `Edu_Gradebook_Service`,
`Edu_Activity_Service`, `Edu_Report_Service`, `Edu_Certificate_Service`.
Lógica de negocio sin HTTP, compartida por los controllers y la API REST.

### API REST — `includes/api/` (10)
`Edu_Api_Jwt`, `Edu_Api_Auth`, `Edu_Api` + rutas `auth`, `me`, `catalog`, `gradebook`,
`activity`, `write` (mutaciones) y `report` (reportes). Namespace `edu/v1`, **59 rutas**.

> Cómo se cuentan: `rest_get_server()->get_routes()` devuelve 60 patrones bajo
> `/edu/v1`, de los cuales uno es el índice del propio namespace que registra
> WordPress. Contar `register_rest_route` da menos (42) porque varias rutas
> declaran más de un método en la misma llamada.

### Controllers — `includes/controllers/` (20)
`institution`, `period`, `grade`, `subject`, `teacher`, `student`, `parent`, `curriculum` (pensum + componentes), `assignment`, `assignment-task`, `submission`, `score`, `trimester-score`, `year-score`, `attendance`, `announcement`, `boletin`, `account`, `payment`, `settings`. El helper de import vive en `includes/helpers/`.

### Helpers — `includes/helpers/` (3)
`Edu_Import_Helper` (CSV), `Edu_Qualitativa_Helper` (equivalencias A+/E-), `Edu_Modules` (módulos activables).

### Módulos de dominio — `modules/` (6 clases núcleo)
- `calificaciones/class-edu-grade-calculator.php`
- `boletines/class-edu-boletin-generator.php` (mPDF)
- `pagos/class-edu-payphone.php`, `pagos/class-edu-payment-manager.php`
- `reportes/class-edu-mineduc-exporter.php`, `reportes/class-edu-xlsx-writer.php`
- `whatsapp/class-edu-whatsapp.php`, `whatsapp/class-edu-whatsapp-notifier.php`

### Vistas admin — `admin/views/` (26 archivos)
`inicio`, `institucion`, `periodos`, `grados`, `materias`, `docentes`, `estudiantes`, `padres`, `asignaciones`, `comunicados`, `pensum`, `componentes`, `tareas`, `tareas-detalle`, `calificaciones`, `examen-final`, `asistencia`, `panel-docentes`, `cierres`, `resumen-anual`, `boletines`, `exportes-mineduc`, `cuentas`, `pagos`, `auditoria`, `ajustes` + parcial `_institution-switcher`.

### Shortcodes — `public/shortcodes/` (6)
| Shortcode | Clase | Tabs |
|---|---|---|
| `[edu_portal_rector]` | `Edu_Shortcode_Rector` | 10 |
| `[edu_portal_docente]` | `Edu_Shortcode_Docente` | 7 |
| `[edu_portal_estudiante]` | `Edu_Shortcode_Estudiante` | 6 |
| `[edu_portal_padre]` | `Edu_Shortcode_Padre` | 7 |
| `[edu_mis_tareas]` | `Edu_Shortcode_Tareas` | — |
| `[edu_mis_comunicados]` | `Edu_Shortcode_Comunicados` | — |

---

## 6. Roles y capabilities

| Rol | Capabilities |
|---|---|
| `edu_rector` | `edu_view_all`, `edu_manage_grades`, `edu_manage_subjects`, `edu_manage_teachers`, `edu_manage_students`, `edu_manage_parents`, `edu_manage_assignments`, `edu_manage_curriculum`, `edu_view_audit`, `edu_generate_reports`, `edu_close_partial`, `edu_send_institutional_announcements` + todas las de docente |
| `edu_docente` | `edu_grade_students`, `edu_create_assignment`, `edu_take_attendance`, `edu_send_grade_announcement`, `edu_view_own_grades` |
| `edu_estudiante` | `edu_submit_assignment`, `edu_view_own_grades`, `edu_view_assignments` |
| `edu_padre` | `edu_view_child_grades`, `edu_view_child_attendance`, `edu_read_announcements`, `edu_acknowledge_announcement` |

Estudiantes y representantes **no entran al wp-admin**: `Edu_Admin::redirect_non_admin_roles()` los devuelve al home. Su único acceso son los portales frontend.

---

## 7. Hooks públicos del plugin

```php
do_action( 'edu_grade_logged',     $student_id, $component_id, $score );
do_action( 'edu_partial_closed',   $student_id, $subject_id, $trimester_id, $parcial_num );
do_action( 'edu_trimester_closed', $student_id, $subject_id, $trimester_id );
do_action( 'edu_announcement_sent',$announcement_id );
do_action( 'edu_payment_overdue',  $payment, $student );
do_action( 'edu_payment_confirmed',$payment_id );
do_action( 'edu_attendance_absence', $student_id, $fecha, $tipo );
do_action( 'edu_account_suspended', $user_id );
do_action( 'edu_audit', $user_id, $action, $entity_type, $entity_id, $old, $new );

apply_filters( 'edu_module_active', bool $activo, string $modulo );
```

---

## 8. Seguridad implementada

- Nonces en todos los formularios (`wp_nonce_field` + `check_admin_referer`).
- Sanitización de entrada y escapado de salida en todas las vistas (WPCS).
- Validación de capability **en cada controller**, no solo en la UI.
- Validación de pertenencia a la institución activa antes de escribir (`invalid_scope`).
- Archivos de estudiantes fuera del árbol público (`uploads/edu-privado/` + `.htaccess`), servidos por controller con nonce.
- Auditoría de cambios sensibles en `wp_edu_audit`.
- Bloqueo de login para cuentas suspendidas.
- Componentes con notas registradas **no se pueden eliminar** (protección de integridad).
- Parciales y trimestres cerrados no se recalculan ni se sobrescriben.

---

## 9. Deuda técnica y pendientes conocidos

| # | Tema | Detalle |
|---|---|---|
| 1 | ~~Componente al vuelo~~ | ✅ Resuelto en v1.1.0. |
| 2 | Integración Flipbook | Hoy es solo visual: el tab "Mis textos" ejecuta `do_shortcode('[mis_textos]')`. No existe puente para que una asignación creada desde Flipbook genere una tarea con componente en el sistema educativo. |
| 3 | ~~Panel de docentes en portal~~ | ✅ Resuelto en v1.6.0: `GET /dashboard/teacher-panel`. |
| 4 | Perfil "solo calificaciones" | Los módulos ya se apagan uno por uno, pero no hay un preset de un clic para una institución que solo quiere notas + asistencia. |
| 5 | Reportes por componente | No hay exporte/visual analítico por componente para presentar a instituciones. |
| 6 | Nginx | La protección de `edu-privado` con `.htaccess` no aplica; requiere regla manual en el server block. |
| 7 | Tests | **Parcialmente resuelto (16 ago 2026):** `tests/` con 6 pruebas y 36 comprobaciones, sin PHPUnit. Cubre calificaciones, permisos, arranque y las plantillas de la SPA. Falta cubrir asistencia, comunicados, pagos y los adaptadores de wp-admin. |
| 8 | Demo seed | `demo-seed.php` se carga si existe; debe eliminarse en producción real. |
| 9 | Escritura de materias en la API | El contrato lista `POST /subjects`, `PUT/DELETE /subjects/{id}` y `POST /subjects/adopt`, pero solo existe `GET /subjects`. Crear/editar ya tiene servicio (`Edu_Curriculum_Service::save_subject()`); faltan las rutas y mover borrar/adoptar al servicio. |

---

## 10. Cómo mantener esta bitácora

Al cerrar cada cambio relevante, agregar una entrada con este formato:

```
### YYYY-MM-DD — Título del cambio (vX.Y.Z)
**Qué se hizo:** …
**Archivos tocados:** …
**Cambios de esquema:** … (si hubo, subir EDU_DB_VERSION)
**Riesgos / notas de despliegue:** …
```
