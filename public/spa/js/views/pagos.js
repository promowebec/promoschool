/**
 * Pagos del hijo en foco (portal del representante).
 *
 * El pago en línea va a Payphone y vuelve aquí con los datos de la
 * transacción en la URL. Esos datos los trae el navegador y no prueban nada:
 * la app solo los reenvía al servidor, que confirma con Payphone antes de dar
 * la cuota por pagada.
 */

import { eduApi } from '@edu/api.js';
import { store, currentStudent } from '@edu/store.js';

export const VistaPagos = {
	data: () => ( {
		cargando: true,
		error: null,
		lista: [],

		pagando: null,
		errorPago: null,
		confirmando: false,
		/** Resultado del retorno de Payphone: { texto, tono }. */
		resultado: null,
	} ),

	computed: {
		estudiante() {
			return currentStudent.value;
		},

		pendientes() {
			return this.lista.filter( ( p ) => p.status === 'pending' );
		},

		vencidos() {
			return this.lista.filter( ( p ) => p.status === 'overdue' );
		},

		deuda() {
			return [ ...this.pendientes, ...this.vencidos ]
				.reduce( ( total, p ) => total + Number( p.amount || 0 ), 0 );
		},
	},

	watch: {
		'$root.studentId'() {
			this.cargar();
		},
	},

	async mounted() {
		await this.confirmarRetorno();
		this.cargar();
	},

	methods: {
		async cargar() {
			if ( ! store.studentId ) return;

			this.cargando = true;
			this.error = null;

			try {
				this.lista = await eduApi.get( '/payments', { student_id: store.studentId } );
			} catch ( e ) {
				this.error = e;
			} finally {
				this.cargando = false;
			}
		},

		/**
		 * Lleva al representante a Payphone. Al terminar, Payphone lo
		 * devuelve a esta misma pantalla.
		 */
		async pagar( pago ) {
			if ( this.pagando ) return;

			this.pagando = pago.id;
			this.errorPago = null;
			this.resultado = null;

			try {
				const r = await eduApi.post( `/payments/${ pago.id }/pay`, {
					return_url: window.location.origin + window.location.pathname + '#/pagos',
				} );

				window.location.href = r.url;
			} catch ( e ) {
				this.errorPago = e;
				this.pagando = null;
			}
		},

		/** Si se vuelve de Payphone, pide al servidor que confirme el pago. */
		async confirmarRetorno() {
			const q = new URLSearchParams( window.location.search );
			if ( ! q.get( 'edu_pay_return' ) || ! q.get( 'edu_payment_id' ) ) return;

			// Se limpia la URL para que recargar la página no repita la confirmación.
			window.history.replaceState( null, '', window.location.pathname + window.location.hash );

			this.confirmando = true;

			try {
				const r = await eduApi.post( `/payments/${ parseInt( q.get( 'edu_payment_id' ), 10 ) }/confirm`, {
					client_txn_id: q.get( 'edu_client_txn_id' ) || '',
					transaction_id: q.get( 'transactionId' ) || q.get( 'id' ) || '',
					transaction_status: q.get( 'transactionStatus' ) ?? '',
				} );

				this.resultado = {
					paid: { texto: 'Pago recibido. ¡Gracias!', tono: 'ok' },
					rejected: { texto: 'Payphone rechazó el pago. No se hizo ningún cobro; puedes intentarlo de nuevo.', tono: 'error' },
				}[ r.status ] || {
					texto: 'Payphone todavía no confirma el pago. Si se debitó, se reflejará aquí en unos minutos.',
					tono: 'aviso',
				};
			} catch ( e ) {
				this.resultado = { texto: e.message || 'No se pudo confirmar el pago.', tono: 'error' };
			} finally {
				this.confirmando = false;
			}
		},

		etiqueta( estado ) {
			return {
				pending: 'Pendiente',
				paid: 'Pagado',
				overdue: 'Vencido',
				waived: 'Exonerado',
			}[ estado ] || estado;
		},

		tono( estado ) {
			return {
				pending: 'aviso',
				paid: 'ok',
				overdue: 'malo',
				waived: 'info',
			}[ estado ] || 'neutro';
		},

		concepto( c ) {
			return c === 'matricula' ? 'Matrícula' : 'Pensión';
		},

		dinero( v ) {
			return '$' + Number( v || 0 ).toFixed( 2 );
		},
	},

	template: `
	<div>
		<div class="edu-content-header">
			<h2 class="edu-page-title">Pagos</h2>
			<p class="edu-page-sub" v-if="estudiante">
				{{ estudiante.nombres }} {{ estudiante.apellidos }}
			</p>
		</div>

		<edu-loading v-if="confirmando" texto="Confirmando el pago con Payphone…" />

		<div v-if="resultado" class="edu-aviso" :class="'edu-aviso-' + resultado.tono">
			{{ resultado.texto }}
		</div>
		<div v-if="errorPago" class="edu-aviso edu-aviso-error">
			{{ errorPago.message || 'No se pudo iniciar el pago.' }}
		</div>

		<edu-loading v-if="cargando" texto="Cargando pagos…" />
		<edu-error v-else-if="error" :error="error" @retry="cargar" />
		<edu-empty v-else-if="!lista.length" texto="No hay pagos registrados." />

		<template v-else>
			<div class="edu-stats-row">
				<edu-stat label="Por pagar" :value="dinero(deuda)"
				          :color="deuda > 0 ? '#d97706' : '#059669'" />
				<edu-stat label="Pendientes" :value="pendientes.length" />
				<edu-stat label="Vencidos" :value="vencidos.length"
				          :color="vencidos.length ? '#dc2626' : '#1e293b'" />
			</div>

			<edu-card>
				<div class="edu-table-wrap">
					<table class="edu-table">
						<thead>
							<tr>
								<th>Concepto</th>
								<th>Mes</th>
								<th>Vence</th>
								<th class="edu-th-num">Valor</th>
								<th>Estado</th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="p in lista" :key="p.id">
								<td>{{ concepto(p.concept) }}</td>
								<td>{{ p.month }}</td>
								<td>{{ p.due_date }}</td>
								<td class="edu-td-num">{{ dinero(p.amount) }}</td>
								<td><edu-badge :texto="etiqueta(p.status)" :tono="tono(p.status)" /></td>
								<td class="edu-td-right">
									<button v-if="p.can_pay_online" class="edu-btn edu-btn-primary"
									        :disabled="!!pagando" @click="pagar(p)">
										{{ pagando === p.id ? 'Abriendo Payphone…' : 'Pagar en línea' }}
									</button>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</edu-card>
		</template>
	</div>`,
};
