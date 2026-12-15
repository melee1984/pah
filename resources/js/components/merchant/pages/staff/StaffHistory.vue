<template>
  <section class="panel staff-history" aria-label="Order history">
    <form class="history-filters" @submit.prevent="page = 1; load()"><label>Placed from<input v-model="from" type="date" required></label><label>Through<input v-model="to" type="date" :min="from" required></label><label>Sort<select v-model="sort"><option value="newest">Newest first</option><option v-if="config.abilities.reports" value="fastest">Fastest served first</option></select></label><button class="btn primary" :disabled="loading">{{ loading ? 'Loading…' : 'Apply filters' }}</button></form>
    <div class="history-context"><span>{{ config.branch.name }} · {{ total }} orders</span><p>{{ sort === 'fastest' ? 'Ranked by placement to staff-recorded serving time. Orders without valid serving timestamps are excluded from this ranking.' : 'Elapsed time starts at order placement and ends when the order is served or delivered.' }}</p></div>
    <p v-if="error" class="banner error" role="alert">{{ error }}</p>
    <div class="history-scroll"><table><thead><tr><th>Order / branch</th><th>Payment · Status</th><th>Placed</th><th>Paid</th><th>Served / Delivered</th><th>{{ sort === 'fastest' ? 'Time to serve' : 'Time to serve / deliver' }}</th><th>Details</th></tr></thead><tbody><tr v-for="order in orders" :key="order.id"><td><strong>#{{ order.number }}</strong><small>{{ config.branch.name }}</small><small>{{ typeName(order.type) }} · {{ order.table_name }}</small></td><td><span class="badge" :class="order.status"><template v-if="order.cod_collected_at">COD collected · </template><template v-else-if="order.type !== 'delivery' || order.bill_id">{{ order.paid ? 'Paid · ' : 'Unpaid · ' }}</template>{{ statusName(order) }}</span><button v-if="config.abilities.pay && order.bill_id && !order.paid && order.status !== 'cancelled'" class="textbtn history-pay" @click="$emit('collect', order)">Pay Now</button><button v-if="config.abilities.cashier && order.paid && order.bill_id" class="textbtn history-pay" @click="$emit('receipt', order.bill_id)">Receipt</button></td><td>{{ timestamp(order.placed_at) }}</td><td>{{ timestamp(order.cod_collected_at || order.paid_at) }}</td><td>{{ timestamp(order.type === 'delivery' ? order.delivery_completed_at : order.served_at) }}</td><td><strong>{{ formatDuration(order.type === 'delivery' ? order.time_to_deliver_seconds : order.time_to_serve_seconds) }}</strong></td><td><details><summary>Items</summary><div class="history-items"><article v-for="(item, index) in order.items" :key="index"><b>{{ item.qty }}× {{ item.name }}</b><small v-if="item.variants">{{ item.variants }}</small><small v-if="item.note">Item note: {{ item.note }}</small></article><p v-if="order.notes"><b>Order notes:</b> {{ order.notes }}</p></div></details></td></tr></tbody></table></div>
    <div v-if="!orders.length && !loading" class="empty-state">No orders match this branch and date range.</div>
    <nav class="history-pagination" aria-label="History pages"><button class="btn" :disabled="loading || page <= 1" @click="page--; load()">Previous</button><span>Page {{ page }} of {{ lastPage }}</span><button class="btn" :disabled="loading || page >= lastPage" @click="page++; load()">Next</button></nav>
  </section>
</template>
<script>
import axios from 'axios';
import formatDuration from './formatDuration.js';
function dateString(value) { return `${value.getFullYear()}-${String(value.getMonth()+1).padStart(2,'0')}-${String(value.getDate()).padStart(2,'0')}`; }
export default {
  props: ['config'],
  data() { const today = new Date(), start = new Date(); start.setDate(start.getDate()-6); const params = new URLSearchParams(window.location.search); return {from: params.get('from') || dateString(start), to: params.get('to') || dateString(today), sort: this.config.abilities.reports && params.get('sort') === 'fastest' ? 'fastest' : 'newest', page: 1, lastPage: 1, total: 0, orders: [], loading: false, error: '', sequence: 0}; },
  mounted() { this.load(); },
  beforeDestroy() { this.sequence++; },
  methods: {
    timestamp(value) { return value ? new Date(value).toLocaleString('en-PH', {month:'short',day:'numeric',year:'numeric',hour:'2-digit',minute:'2-digit',second:'2-digit'}) : '—'; },
    formatDuration,
    statusName(order) {
      if (order.type === 'delivery' && order.status === 'served') {
        return 'Completed';
      }
      return {new:'New order',preparing:'Preparing',ready:'Ready',served:'Served',cancelled:'Cancelled',on_the_way:'With rider',arrived:'At customer'}[order.status] || order.status;
    },
    typeName(type) { return {dine_in:'Dine-in',delivery:'Delivery',pickup:'Pickup'}[type] || type; },
    async load() { const sequence = ++this.sequence; this.loading = true; this.error = ''; try { const response = await axios.get(this.config.base + '/history', {params:{branch_id:this.config.branch.id,from:this.from,to:this.to,sort:this.sort,page:this.page},headers:{Accept:'application/json'}}); if (sequence !== this.sequence) return; this.orders = response.data.orders; this.page = response.data.page; this.lastPage = response.data.last_page; this.total = response.data.total; } catch (e) { if (sequence === this.sequence) this.error = e.response?.data?.message || 'History could not load. Apply the filters to retry.'; } finally { if (sequence === this.sequence) this.loading = false; } },
  },
};
</script>
