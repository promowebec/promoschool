/**
 * Evaluación sumativa del trimestre: examen final y, desde EGB Media, proyecto.
 *
 * Va debajo de la grilla de calificaciones y es del trimestre, no del parcial:
 * cambiar de parcial no la cambia.
 *
 * Reglas que la pantalla respeta:
 * - La fórmula y la nota del trimestre las da el servidor (`formula`,
 *   `computed_score`, `cualitativa`). Aquí no se calcula nada.
 * - Solo se envían las celdas que el docente tocó; lo que no se envía conserva
 *   su valor guardado.
 * - Un estudiante con el trimestre cerrado no admite cambios.
 */

import { eduApi } from '@edu/api.js';

export const EduSumativa = {
	props: {
		/** Selección del selector de curso: grade_id, subject_id, trimester_id. */
		curso: { type: Object, required: true },
	},

	data: () => ( {
		cargando: false,
		guardando: false,
		error: null,
		datos: null,

		/** Valores editados: "studentId:exam" | "studentId:proyecto" → texto. */
		editado: {},

		resultado: null,
	} ),

	computed: {
		items() {
			return this.datos?.items || [];
		},

		/** Media, Superior y Bachillerato: examen + proyecto (Instructivo 2025). */
		conProyecto() {
			return this.datos?.formula === 'sumativa_proyecto';
		},

		hayCambios() {
			return Object.keys( this.editado ).length > 0;
		},

		hayInvalidas() {
			return Object.keys( this.editado ).some( ( k ) => this.textoInvalido( this.editado[ k ] ) );
		},

		/** Se recarga solo si cambia el trimestre, no el parcial. */
		claveCurso() {
			const c = this.curso || {};
			return [ c.grade_id, c.subject_id, c.trimester_id ].join( ':' );
		},
	},

	watch: {
		claveCurso: {
			handler() {
				this.cargar();
			},
			immediate: true,
		},
	},

	methods: {
		async cargar() {
			if ( ! this.curso?.trimester_id ) return;

			this.cargando = true;
			this.error = null;
			this.editado = {};
			this.resultado = null;

			try {
				this.datos = await eduApi.get( '/trimester-scores', {
					grade_id: this.curso.grade_id,
					subject_id: this.curso.subject_id,
					trimester_id: this.curso.trimester_id,
				} );
			} catch ( e ) {
				this.error = e;
				this.datos = null;
			} finally {
				this.cargando = false;
			}
		},

		valor( item, campo ) {
			const k = item.student_id + ':' + campo;
			if ( k in this.editado ) return this.editado[ k ];

			const guardado = 'exam' === campo ? item.final_exam_score : item.proyecto_score;
			return guardado === null || guardado === undefined ? '' : String( guardado );
		},

		editar( item, campo, evento ) {
			this.editado[ item.student_id + ':' + campo ] = evento.target.value;
		},

		textoInvalido( texto ) {
			const t = String( texto ).trim().replace( ',', '.' );
			if ( '' === t ) return false;

			const n = Number( t );
			return isNaN( n ) || n < 0 || n > 10;
		},

		invalida( item, campo ) {
			const k = item.student_id + ':' + campo;
			return k in this.editado && this.textoInvalido( this.editado[ k ] );
		},

		async guardar() {
			if ( ! this.hayCambios || this.guardando || this.hayInvalidas ) return;

			this.guardando = true;
			this.error = null;
			this.resultado = null;

			// Una fila por estudiante, solo con los campos que se tocaron.
			const filas = {};
			for ( const [ k, texto ] of Object.entries( this.editado ) ) {
				const [ sid, campo ] = k.split( ':' );
				filas[ sid ] = filas[ sid ] || { student_id: Number( sid ) };
				filas[ sid ][ campo ] = String( texto ).trim();
			}

			try {
				const r = await eduApi.put( '/trimester-scores', {
					grade_id: this.curso.grade_id,
					subject_id: this.curso.subject_id,
					trimester_id: this.curso.trimester_id,
					students: Object.values( filas ),
				} );

				await this.cargar();
				this.resultado = r;
			} catch ( e ) {
				this.error = e;
			} finally {
				this.guardando = false;
			}
		},

		descartar() {
			this.editado = {};
			this.resultado = null;
		},
	},

	template: `
	<edu-card :titulo="'Evaluación sumativa del trimestre (30%)'">
		<edu-loading v-if="cargando" texto="Cargando examen y proyecto…" />
		<edu-error v-else-if="error" :error="error" @retry="cargar" />

		<template v-else-if="datos">
			<p class="edu-muted edu-small">
				<template v-if="conProyecto">Trimestre = aportes × 70% + ((Examen + Proyecto) / 2) × 30%.</template>
				<template v-else>Trimestre = aportes × 70% + Examen × 30%.</template>
				La nota del trimestre la calcula el sistema al guardar.
			</p>

			<edu-empty v-if="!items.length" texto="Este curso no tiene estudiantes activos." />

			<div v-else class="edu-table-wrap">
				<table class="edu-table edu-gradebook">
					<thead>
						<tr>
							<th class="edu-col-alumno">Estudiante</th>
							<th class="edu-th-num">{{ conProyecto ? 'Examen (15%)' : 'Examen (30%)' }}</th>
							<th v-if="conProyecto" class="edu-th-num">Proyecto (15%)</th>
							<th class="edu-th-num">Trimestre</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="i in items" :key="i.student_id" :class="{ 'edu-fila-cerrada': i.is_closed }">
							<td class="edu-col-alumno">
								{{ i.apellidos }} {{ i.nombres }}
								<span v-if="i.is_closed" class="edu-muted edu-small"> · cerrado</span>
							</td>
							<td class="edu-td-num">
								<input class="edu-nota-input" :class="{ 'edu-input-error': invalida(i, 'exam') }"
								       type="text" inputmode="decimal" placeholder="—"
								       :disabled="i.is_closed" :value="valor(i, 'exam')"
								       @input="editar(i, 'exam', $event)">
							</td>
							<td v-if="conProyecto" class="edu-td-num">
								<input class="edu-nota-input" :class="{ 'edu-input-error': invalida(i, 'proyecto') }"
								       type="text" inputmode="decimal" placeholder="—"
								       :disabled="i.is_closed" :value="valor(i, 'proyecto')"
								       @input="editar(i, 'proyecto', $event)">
							</td>
							<td class="edu-td-num">
								<edu-nota :score="i.computed_score" :cualitativa="i.cualitativa" />
							</td>
						</tr>
					</tbody>
				</table>
			</div>

			<div v-if="resultado" class="edu-aviso"
			     :class="resultado.errors.length ? 'edu-aviso-parcial' : 'edu-aviso-ok'">
				Se guardó la sumativa de {{ resultado.saved }} estudiante(s).
				<template v-if="resultado.errors.length">
					{{ resultado.errors.length }} no se pudieron guardar:
					<ul class="edu-lista-errores">
						<li v-for="(x, n) in resultado.errors" :key="n">{{ x.message }}</li>
					</ul>
				</template>
			</div>

			<div v-if="hayCambios" class="edu-barra-guardar">
				<span>{{ Object.keys(editado).length }} cambio(s) sin guardar</span>
				<span v-if="hayInvalidas" class="edu-texto-error">Hay notas fuera del rango 0–10</span>
				<button class="edu-btn" @click="descartar">Descartar</button>
				<button class="edu-btn edu-btn-primary" :disabled="guardando || hayInvalidas" @click="guardar">
					{{ guardando ? 'Guardando…' : 'Guardar sumativa' }}
				</button>
			</div>
		</template>
	</edu-card>`,
};
