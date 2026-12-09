<template>
  <div>
  <staff-checkout v-if="checkout && bill" :bill="bill" :methods="data.payment_methods" :preferred="bill.payment_method_id || ''" :endpoint="url('/bills/' + submitted.bill_id + '/payment')" @back="checkout = false; showPanel()" @done="newOrder" @busy="busy = $event" @paid="paymentSaved" @receipt="$emit('receipt', $event)" />
  <section v-show="!checkout" class="pos-terminal" aria-label="Point of sale">
    <div class="pos-catalog" :inert="(compact && panelOpen) || draft ? '' : null">
      <div class="pos-catalog-heading"><div><div class="pos-eyebrow">PAHATUD POINT OF SALE</div><h1>Let’s take an order</h1><p>Good food, just a tap away.</p></div><div class="pos-catalog-actions"><span class="pos-menu-count">{{ data.menu.length }} menu items</span><button type="button" class="btn pos-fullscreen-toggle" :aria-label="(fullscreen ? 'Exit POS full screen' : 'POS full screen') + ', keyboard shortcut F'" :aria-pressed="fullscreen" @click="$emit('toggle-fullscreen')"><pos-icon name="expand" />{{ fullscreen ? 'Exit full screen' : 'Full screen' }} <kbd aria-hidden="true">F</kbd></button></div></div>
      <label class="pos-search"><pos-icon name="search" /><input v-model="search" type="search" placeholder="Search food, drinks, and more…" aria-label="Search products"><kbd>/</kbd></label>
      <nav class="pos-categories" aria-label="Product categories"><button type="button" :class="{active: category === 'all'}" :aria-pressed="category === 'all'" @click="category = 'all'">All items <span>{{ data.menu.length }}</span></button><button v-for="c in categories" :key="c.id" type="button" :class="{active: category === c.id}" :aria-pressed="category === c.id" @click="category = c.id">{{ c.name }} <span>{{ c.count }}</span></button></nav>
      <div class="pos-results"><strong>{{ categoryName }}</strong><span>{{ products.length }} {{ products.length === 1 ? 'item' : 'items' }}</span></div>
      <div v-if="products.length" class="pos-product-grid">
        <button v-for="product in products" :key="product.id" type="button" class="pos-product-card" :aria-label="(product.variants.length ? 'Customize ' : 'Add ') + product.name + ', ' + money(product.price)" :disabled="busy || !!submitted || reviewing || !type" @click="customize(product, $event)">
          <div class="pos-product-photo"><img v-if="product.image && !failedImages[product.id]" :src="product.image" alt="" loading="lazy" @error="$set(failedImages, product.id, true)"><div v-else class="pos-photo-placeholder"><pos-icon name="chef" /><span>Fresh from the menu</span></div><span class="pos-product-add" aria-hidden="true">+</span></div>
          <div class="pos-product-copy"><small>{{ product.category }}</small><h2>{{ product.name }}</h2><div><strong>{{ money(product.price) }}</strong><span v-if="product.variants.length">Customize <span aria-hidden="true">↗</span></span></div></div>
        </button>
      </div>
      <div v-else class="pos-empty-products"><pos-icon name="search" /><h2>{{ data.menu.length ? 'No items found' : 'Your menu is empty' }}</h2><p>{{ data.menu.length ? 'Try another name or category.' : 'Available branch products will appear here.' }}</p><button v-if="data.menu.length" type="button" @click="search = ''; category = 'all'">Clear filters</button></div>
    </div>

    <div v-if="draft" class="pos-customizer-backdrop" @click.self="cancelCustomize">
      <form ref="customizer" class="pos-customizer pos-customizer-modal" role="dialog" aria-modal="true" aria-labelledby="pos-customizer-title" @submit.prevent="saveItem" @keydown="customizerKeydown">
        <header class="pos-customizer-heading"><div><div class="pos-eyebrow">MAKE IT THEIR OWN</div><h2 id="pos-customizer-title" ref="customizerTitle" tabindex="-1">Customize item</h2></div><button type="button" aria-label="Close item customizer" @click="cancelCustomize">×</button></header>
        <div class="pos-panel-scroll">
          <div class="pos-detail-photo"><img v-if="draft.product.image && !failedImages[draft.product.id]" :src="draft.product.image" alt="" @error="$set(failedImages, draft.product.id, true)"><div v-else class="pos-photo-placeholder"><pos-icon name="chef" /></div></div>
          <div class="pos-detail-title"><h3>{{ draft.product.name }}</h3><strong>{{ money(draft.product.price) }}</strong></div><p v-if="draft.product.description" class="pos-description">{{ draft.product.description }}</p>
          <div class="pos-quantity-row"><label for="pos-quantity">Quantity</label><div class="pos-stepper"><button type="button" aria-label="Decrease quantity" :disabled="draft.qty <= 1" @click="draft.qty--">−</button><input id="pos-quantity" v-model.number="draft.qty" type="number" min="1" max="100" required><button type="button" aria-label="Increase quantity" :disabled="draft.qty >= 100" @click="draft.qty++">+</button></div></div>
          <fieldset v-for="group in draft.product.variants" :key="group.id" class="pos-options"><legend>{{ group.name }} <small>{{ group.required ? 'Required' : 'Optional' }} · {{ group.multiple ? 'Choose any' : 'Choose one' }}</small></legend>
            <label v-if="!group.multiple && !group.required" class="pos-option"><input v-model="draft.options[group.id]" type="radio" :name="'variant-' + group.id" value=""><span>No selection</span></label>
            <label v-for="option in group.options" :key="option.id" class="pos-option" :class="{selected: optionSelected(group, option.id)}"><input v-if="group.multiple" v-model="draft.options[group.id]" type="checkbox" :value="option.id"><input v-else v-model="draft.options[group.id]" type="radio" :name="'variant-' + group.id" :value="option.id" :required="group.required"><span>{{ option.name }}</span><strong>{{ option.price ? '+ ' + money(option.price) : 'Included' }}</strong></label>
          </fieldset>
          <label class="pos-field">Special instructions <small>For this item only</small><textarea v-model.trim="draft.instruction" maxlength="250" rows="3" placeholder="e.g. No onions, sauce on the side"></textarea></label>
          <p v-if="customError" class="pos-error" role="alert">{{ customError }}</p>
        </div>
        <footer class="pos-panel-footer"><button class="pos-checkout" type="submit"><span>{{ editingIndex === null ? 'Add to order' : 'Save item' }}</span><strong>{{ money(draftTotal) }}</strong></button><button class="pos-secondary" type="button" @click="cancelCustomize">Cancel</button></footer>
      </form>
    </div>

    <button v-if="compact && panelOpen && !draft" class="pos-scrim" type="button" aria-label="Dismiss order overlay" tabindex="-1" @click="closePanel"></button>
    <aside ref="panel" class="pos-order-panel" :class="{'is-open': panelOpen}" :inert="draft ? '' : null" :role="compact && panelOpen && !draft ? 'dialog' : 'complementary'" :aria-modal="compact && panelOpen && !draft ? 'true' : null" aria-labelledby="pos-panel-title" @keydown="panelKeydown">
      <header class="pos-panel-heading"><div><div class="pos-eyebrow">{{ submitted ? 'SENT TO THE KITCHEN' : reviewing ? 'CHECK EVERYTHING' : 'A FRESH START' }}</div><h2 id="pos-panel-title" ref="panelTitle" tabindex="-1">{{ submitted ? 'Order #' + submitted.number : reviewing ? 'Review order' : 'Current order' }} <span v-if="!submitted" class="pos-item-count">{{ itemCount }}</span></h2></div><button class="pos-panel-close" type="button" aria-label="Close order panel" :disabled="busy" @click="closePanel">×</button></header>

      <form v-if="!submitted && !reviewing" class="pos-basket-form" @submit.prevent="reviewOrder">
        <div class="pos-panel-scroll">
          <section class="pos-fulfillment-picker" aria-labelledby="pos-fulfillment-heading"><div class="pos-table-picker-heading"><h3 id="pos-fulfillment-heading">Dine in or takeaway?</h3><span v-if="type"><button type="button" :disabled="lines.length > 0" @click="changeType('')">Change</button></span></div><div class="pos-order-types"><button v-for="option in fulfillmentOptions" :key="option.type" type="button" :class="{active: type === option.type}" :aria-pressed="type === option.type" :disabled="lines.length > 0 && type !== option.type" @click="changeType(option.type)"><pos-icon :name="option.type === 'dine_in' ? 'table' : 'orders'" /><strong>{{ option.type === 'dine_in' ? 'Dine in' : 'Takeaway' }}</strong><small>{{ option.type === 'dine_in' ? 'Serve at a table' : 'Pack for collection' }}</small></button></div><p v-if="!type" class="pos-table-hint">Choose the order type first. Menu items will be available after your selection.</p></section>
          <template v-if="type">
            <section v-if="type === 'dine_in'" class="pos-table-picker" aria-labelledby="pos-table-heading"><div class="pos-table-picker-heading"><h3 id="pos-table-heading">Choose a table</h3><span>Dine-in order</span></div><div class="pos-selected-table" v-if="table && !choosingTable"><pos-icon name="table" /><div><strong>{{ selectedTable?.name }}</strong><small>{{ selectedTable ? tableStatus(selectedTable) : 'Table unavailable' }}</small></div><button type="button" :disabled="busy" @click="choosingTable = true">Change table</button></div><div v-else class="pos-table-grid"><button v-for="t in data.tables" :key="t.id" type="button" class="pos-table-card" :class="{selected: table === t.id, occupied: tableOrders(t.id).length}" :aria-pressed="table === t.id" :aria-label="t.name + ', ' + tableStatus(t)" :disabled="busy || !t.active || !t.is_available" @click="table = t.id; choosingTable = false"><pos-icon name="table" /><strong>{{ t.name }}</strong><span>{{ tableStatus(t) }}</span><small v-if="tableOrders(t.id).length">{{ tableOrders(t.id).every(o => o.paid) ? 'Paid' : 'Open balance' }}</small><small v-else>{{ t.capacity }} seats</small></button></div><p v-if="!data.tables.length" class="pos-error">No tables are configured for this branch.</p><p v-if="!table" class="pos-table-hint">Select a table before placing the order.</p></section>
            <div v-if="!lines.length" class="pos-empty-basket"><div><pos-icon name="orders" /></div><h3>Something delicious starts here</h3><p>Tap a menu item to customize it<br>and add it to this order.</p></div>
            <div v-else class="pos-basket-lines"><article v-for="(line, index) in lines" :key="line.key" class="pos-basket-line"><div class="pos-line-top"><button type="button" :disabled="busy" :aria-label="'Edit ' + line.product.name" @click="editItem(index)"><strong>{{ line.product.name }}</strong></button><strong>{{ money(lineTotal(line)) }}</strong></div><p v-if="optionNames(line).length">{{ optionNames(line).join(' · ') }}</p><p v-if="line.instruction" class="pos-line-note">{{ line.instruction }}</p><div class="pos-line-controls"><div class="pos-stepper"><button type="button" :aria-label="'Decrease ' + line.product.name" :disabled="busy || line.qty <= 1" @click="line.qty--">−</button><span>{{ line.qty }}</span><button type="button" :aria-label="'Increase ' + line.product.name" :disabled="busy || line.qty >= 100" @click="line.qty++">+</button></div><button class="pos-remove" type="button" :disabled="busy" :aria-label="'Remove ' + line.product.name" @click="lines.splice(index, 1)">Remove</button></div></article></div>
            <details class="pos-customer"><summary>Customer details <small>Optional</small></summary><div class="pos-form-fields"><label class="pos-field">Customer name<input v-model.trim="name" :disabled="busy" maxlength="150" placeholder="Walk-in customer"></label><label class="pos-field">Mobile<input v-model.trim="mobile" :disabled="busy" maxlength="30" type="tel" placeholder="09XX XXX XXXX"></label></div></details>
            <label class="pos-field pos-order-note">Order notes<textarea v-model.trim="notes" :disabled="busy" maxlength="2000" rows="2" placeholder="Instructions for the whole order"></textarea></label>
          </template>
        </div>
        <footer v-if="type" class="pos-panel-footer"><div v-if="quote" class="pos-totals"><div><span>Subtotal</span><span>{{ money(quote.sub_total) }}</span></div><div v-if="quote.delivery_fee"><span>Delivery</span><span>{{ money(quote.delivery_fee) }}</span></div><div v-if="quote.convenience_fee - quote.vat_amount"><span>Fees</span><span>{{ money(quote.convenience_fee - quote.vat_amount) }}</span></div><div v-if="quote.discount"><span>Discount</span><span>−{{ money(quote.discount) }}</span></div><div v-if="existingBill"><span>Earlier table rounds</span><span>{{ money(existingBill.totals.total) }}</span></div><div class="pos-grand-total"><strong>Total due</strong><strong>{{ money(quotedTotal) }}</strong></div></div><p v-if="error" class="pos-error" role="alert">{{ error }}</p><button v-if="error && !quote && !quoting" type="button" class="pos-secondary" @click="retryQuote">Retry total</button><button class="pos-checkout" type="submit" :disabled="!lines.length || !quote || quoting || busy || disabled || (type === 'dine_in' && !table)"><span>{{ quoting ? 'Updating total…' : 'Review Order' }}</span><span class="pos-action-arrow"><pos-icon name="arrow" /></span></button><p class="pos-checkout-hint">Review the basket before sending it to the kitchen.</p></footer>
      </form>

      <div v-else-if="reviewing" class="pos-submitted pos-order-review">
        <div class="pos-panel-scroll">
          <div class="pos-review-context"><pos-icon :name="type === 'dine_in' ? 'table' : 'orders'" /><div><strong>{{ type === 'dine_in' ? 'Dine in · ' + selectedTable?.name : 'Takeaway' }}</strong><small>{{ itemCount }} {{ itemCount === 1 ? 'item' : 'items' }} ready to place</small></div></div>
          <div class="pos-submitted-items"><article v-for="(line, index) in lines" :key="line.key" class="pos-paid-line"><div><span>{{ line.qty }}× {{ line.product.name }}</span><strong>{{ money(lineTotal(line)) }}</strong></div><small v-if="optionNames(line).length">{{ optionNames(line).join(' · ') }}</small><small v-if="line.instruction">{{ line.instruction }}</small></article></div>
          <p v-if="notes" class="pos-saved-note"><b>Order notes:</b> {{ notes }}</p>
          <p v-if="error" class="pos-error" role="alert">{{ error }}</p>
        </div>
        <footer class="pos-panel-footer"><div v-if="quote" class="pos-totals"><div><span>Subtotal</span><span>{{ money(quote.sub_total) }}</span></div><div v-if="quote.convenience_fee - quote.vat_amount"><span>Fees</span><span>{{ money(quote.convenience_fee - quote.vat_amount) }}</span></div><div v-if="quote.discount"><span>Discount</span><span>−{{ money(quote.discount) }}</span></div><div v-if="existingBill"><span>Earlier table rounds</span><span>{{ money(existingBill.totals.total) }}</span></div><div class="pos-grand-total"><strong>Total due</strong><strong>{{ money(quotedTotal) }}</strong></div></div><button class="pos-checkout pos-place-order" type="button" :disabled="busy || disabled || !quote" @click="submit"><span>{{ busy ? 'Sending order…' : 'Place Order' }}</span><span class="pos-action-arrow"><pos-icon name="arrow" /></span></button><button class="pos-secondary pos-back-to-order" type="button" :disabled="busy" @click="reviewing = false"><pos-icon name="back" /> Back to add more items</button></footer>
      </div>

      <div v-else class="pos-submitted">
        <div class="pos-panel-scroll">
          <div class="pos-sent-status" :class="{paid: bill && bill.paid}"><pos-icon name="check" /><div><strong>{{ bill && bill.paid ? 'Paid · Kitchen order saved' : 'Unpaid · Order placed' }}</strong><small>{{ bill && bill.paid ? 'Payment is recorded; preparation continues independently.' : 'Pay now or leave this bill open. Kitchen updates appear here.' }}</small></div></div>
          <div v-if="bill" class="pos-submitted-items"><div v-for="round in bill.orders" :key="round.id" class="pos-submitted-round"><div class="pos-round-heading"><strong>#{{ round.number }}</strong><span class="badge" :class="orderStatus(round.id)">{{ bill.paid ? 'Paid' : 'Unpaid' }} · {{ statusLabel(orderStatus(round.id)) }}</span></div><article v-for="(item, index) in round.items" :key="index" class="pos-paid-line"><div><span>{{ item.qty }}× {{ item.name }}</span><strong>{{ money(item.qty * item.unit_price) }}</strong></div><small v-if="item.variants">{{ item.variants }}</small><small v-if="item.note">{{ item.note }}</small></article><button v-if="canServe(round.id) && data.abilities.serve" class="pos-secondary" type="button" :disabled="busy" @click="serve(round.id)">{{ type === 'pickup' ? 'Complete pickup' : 'Mark served' }}</button></div></div>
          <p v-if="submittedNotes" class="pos-saved-note"><b>Order notes:</b> {{ submittedNotes }}</p>
          <div v-if="bill && bill.paid && bill.payment" class="pos-payment-summary"><div><span>Payment</span><strong>{{ bill.payment.method }}</strong></div><div v-if="bill.payment.cash_tendered !== null"><span>Cash tendered</span><strong>{{ money(bill.payment.cash_tendered) }}</strong></div><div v-if="bill.payment.change !== null"><span>Change</span><strong>{{ money(bill.payment.change) }}</strong></div></div>
          <p v-if="error" class="pos-error" role="alert">{{ error }}</p>
        </div>
        <footer class="pos-panel-footer"><div v-if="bill" class="pos-totals"><div><span>Subtotal</span><span>{{ money(bill.totals.sub_total) }}</span></div><div><span>Fees</span><span>{{ money(bill.totals.delivery_fee + bill.totals.convenience_fee - bill.totals.vat_amount) }}</span></div><div v-if="bill.totals.discount"><span>Discount</span><span>−{{ money(bill.totals.discount) }}</span></div><div class="pos-grand-total"><strong>{{ bill.paid ? 'Total paid' : 'Total due' }}</strong><strong>{{ money(bill.totals.total) }}</strong></div></div><button v-if="bill && !bill.paid && data.abilities.pay" class="pos-checkout pos-pay-now" type="button" :disabled="busy || !data.payment_methods.length" @click="checkout = true">Proceed to Payment</button><p v-if="bill && !bill.paid && data.abilities.pay" class="pos-checkout-hint">Payment does not change the kitchen status.</p><button v-if="bill && bill.paid" class="pos-checkout" type="button" :disabled="busy" @click="$emit('receipt', submitted.bill_id)"><pos-icon name="print" /><span>Print receipt</span></button><button v-else class="pos-secondary" type="button" :disabled="busy" @click="refreshBill">Refresh bill</button><button class="pos-secondary" type="button" :disabled="busy" @click="addMoreOrder">Add another order</button><button class="pos-secondary" type="button" :disabled="busy" @click="newOrder">Start a different order</button></footer>
      </div>
    </aside>
    <button v-if="compact && !panelOpen" type="button" class="pos-mobile-order" @click="showPanel"><pos-icon name="orders" /><span>{{ submitted ? 'Review order #' + submitted.number : reviewing ? 'Review current order' : 'View order · ' + itemCount + (itemCount === 1 ? ' item' : ' items') }}</span><strong>{{ money(bill ? bill.totals.total : quotedTotal) }}</strong><span aria-hidden="true">↑</span></button>
  </section>
  </div>
</template>

<script>
import axios from 'axios';
import paths from './icons';
import StaffCheckout from './StaffCheckout.vue';
import {requestId} from './payment';
const PosIcon = {functional: true, props: ['name'], render(h, context) { return h('svg', {attrs: {viewBox: '0 0 24 24', 'aria-hidden': 'true'}}, [h('path', {attrs: {d: paths[context.props.name] || paths.orders}})]); }};
export default {
  components: {PosIcon, StaffCheckout}, props: ['data', 'endpoint', 'disabled', 'fullscreen'],
  data() { return {search: '', category: 'all', failedImages: {}, type: '', table: '', choosingTable: true, name: '', mobile: '', address: '', lat: '', long: '', fee: 0, notes: '', lines: [], draft: null, editingIndex: null, customError: '', quote: null, quoting: false, quoteTimer: null, quoteSequence: 0, busy: false, error: '', key: null, submitted: null, submittedNotes: '', bill: null, billLoading: false, checkout: false, reviewing: false, compact: false, panelOpen: false, media: null, returnFocus: null}; },
  computed: {
    selectedTable() { return this.data.tables.find(t => t.id === this.table); },
    fulfillmentOptions() { return this.data.fulfillment_types.filter(option => ['dine_in', 'pickup'].includes(option.type)).sort((a, b) => ['dine_in', 'pickup'].indexOf(a.type) - ['dine_in', 'pickup'].indexOf(b.type)); },
    categories() { const groups = new Map(); this.data.menu.forEach(p => { const id = String(p.category_id || 'other'); if (!groups.has(id)) groups.set(id, {id, name: p.category, count: 0}); groups.get(id).count++; }); return [...groups.values()]; },
    categoryName() { return this.category === 'all' ? 'Explore the menu' : this.categories.find(c => c.id === this.category)?.name || 'Menu'; },
    products() { const q = this.search.trim().toLowerCase(); return this.data.menu.filter(p => (this.category === 'all' || String(p.category_id || 'other') === this.category) && (!q || `${p.name} ${p.category} ${p.description}`.toLowerCase().includes(q))); },
    itemCount() { return this.lines.reduce((n, line) => n + line.qty, 0); },
    draftTotal() { return this.draft ? this.lineTotal(this.draft) : 0; },
    existingBill() { return this.type === 'dine_in' && this.table ? this.data.bills.find(b => b.table_id === this.table) : null; },
    quotedTotal() { return (this.quote?.total || 0) + (this.existingBill?.totals.total || 0); },
    draftSignature() { return JSON.stringify({fulfillment_type: this.type, delivery_fee: this.type === 'delivery' ? this.fee : 0, items: this.serializeItems()}); },
  },
  watch: {
    draftSignature() { clearTimeout(this.quoteTimer); const sequence = ++this.quoteSequence; this.quote = null; this.error = ''; if (!this.lines.length || this.submitted) { this.quoting = false; return; } this.quoting = true; this.quoteTimer = setTimeout(() => this.getQuote(sequence), 250); },
    'data.updated_at'() { if (this.submitted) this.refreshBill(); },
    busy(value) { this.$emit('busy', value); },
  },
  mounted() { this.media = window.matchMedia('(max-width: 899px)'); this.resize(); this.media.addEventListener('change', this.resize); window.addEventListener('keydown', this.keyboardShortcut); },
  beforeDestroy() { clearTimeout(this.quoteTimer); this.quoteSequence++; this.media?.removeEventListener('change', this.resize); window.removeEventListener('keydown', this.keyboardShortcut); this.$emit('busy', false); },
  methods: {
    tableOrders(id) { return this.data.orders.filter(o => o.table_id === id && !(o.paid && o.status === 'served') && o.status !== 'cancelled'); },
    tableStatus(table) { if (!table.active || !table.is_available) return 'Ordering paused'; const orders = this.tableOrders(table.id); if (!orders.length) return 'Available'; const status = ['ready', 'preparing', 'new', 'served'].find(s => orders.some(o => o.status === s)); return status === 'served' ? 'Served · Unpaid' : this.statusLabel(status || 'new'); },
    money(n) { return '₱' + (Number(n || 0) / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}); },
    url(suffix) { const url = new URL(this.endpoint, window.location.origin); url.pathname = url.pathname.replace(/\/orders$/, suffix); return url.toString(); },
    headers() { return {'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, Accept: 'application/json'}; },
    message(e) { const data = e.response?.data; return data?.errors ? Object.values(data.errors).flat()[0] : data?.message || 'Unable to connect. Please retry.'; },
    resize() { this.compact = this.media.matches; },
    changeType(type) { if (this.lines.length && type !== this.type) return; this.type = type; this.error = ''; if (type !== 'dine_in') { this.table = ''; this.choosingTable = true; } },
    keyboardShortcut(event) { const typing = /INPUT|TEXTAREA|SELECT/.test(event.target.tagName) || event.target.isContentEditable; if (typing || event.defaultPrevented || this.draft) return; if (!this.checkout && event.key === '/' && !(this.compact && this.panelOpen)) { event.preventDefault(); this.$el.querySelector('input[type="search"]').focus(); return; } if (event.key.toLowerCase() === 'f' && !event.ctrlKey && !event.metaKey && !event.altKey && !event.repeat) { event.preventDefault(); this.$emit('toggle-fullscreen'); } },
    showPanel() { this.panelOpen = true; this.$nextTick(() => this.$refs.panelTitle?.focus({preventScroll: true})); },
    closePanel() { if (this.busy) return; this.panelOpen = false; this.returnFocus?.focus(); },
    panelKeydown(event) { if (!this.compact || !this.panelOpen) return; if (event.key === 'Escape') { event.preventDefault(); this.closePanel(); } if (event.key !== 'Tab') return; const controls = Array.from(this.$refs.panel.querySelectorAll('button:not(:disabled),input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex="0"]')).filter(el => el.getClientRects().length); const first = controls[0], last = controls[controls.length - 1]; if (event.shiftKey && (document.activeElement === first || document.activeElement === this.$refs.panelTitle)) { event.preventDefault(); last?.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); } },
    customizerKeydown(event) { if (event.key === 'Escape') { event.preventDefault(); this.cancelCustomize(); return; } if (event.key !== 'Tab') return; const controls = Array.from(this.$refs.customizer.querySelectorAll('button:not(:disabled),input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex="0"]')).filter(el => el.getClientRects().length); const first = controls[0], last = controls[controls.length - 1]; if (event.shiftKey && (document.activeElement === first || document.activeElement === this.$refs.customizerTitle)) { event.preventDefault(); last?.focus(); } else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); } },
    focusCustomizer() { this.$nextTick(() => this.$refs.customizerTitle?.focus({preventScroll: true})); },
    cancelCustomize() { this.draft = null; this.customError = ''; this.$nextTick(() => this.returnFocus?.focus()); },
    customize(product, event) {
      if (this.busy || this.submitted || this.reviewing || !this.type) return;
      this.returnFocus = event?.currentTarget;
      this.editingIndex = null;
      this.customError = '';
      if (!product.variants.length) {
        this.lines.push({product, qty: 1, options: {}, instruction: '', key: requestId()});
        this.error = '';
        return;
      }
      const options = {};
      for (const group of product.variants) {
        options[group.id] = group.multiple ? [] : '';
      }
      this.draft = {product, qty: 1, options, instruction: '', key: requestId()};
      this.focusCustomizer();
    },
    editItem(index) { this.returnFocus = document.activeElement; this.editingIndex = index; this.customError = ''; const line = this.lines[index]; this.draft = {...line, options: JSON.parse(JSON.stringify(line.options))}; this.focusCustomizer(); },
    optionSelected(group, id) { const selection = this.draft.options[group.id]; return Array.isArray(selection) ? selection.includes(id) : selection === id; },
    chosenOptions(line) { return line.product.variants.flatMap(g => g.options.filter(o => Array.isArray(line.options[g.id]) ? line.options[g.id].includes(o.id) : line.options[g.id] === o.id)); },
    optionNames(line) { return this.chosenOptions(line).map(o => o.name); },
    lineTotal(line) { return (line.product.price + this.chosenOptions(line).reduce((n, o) => n + o.price, 0)) * line.qty; },
    saveItem() { const missing = this.draft.product.variants.find(g => g.required && (!this.draft.options[g.id] || (Array.isArray(this.draft.options[g.id]) && !this.draft.options[g.id].length))); if (missing) { this.customError = 'Choose an option for ' + missing.name + '.'; return; } if (!Number.isInteger(this.draft.qty) || this.draft.qty < 1 || this.draft.qty > 100) return; if (this.editingIndex === null) this.lines.push(this.draft); else this.$set(this.lines, this.editingIndex, this.draft); this.draft = null; this.error = ''; this.$nextTick(() => this.returnFocus?.focus()); },
    serializeItems() { return this.lines.map(line => ({product_id: line.product.id, qty: line.qty, instruction: line.instruction, selections: line.product.variants.flatMap(g => (Array.isArray(line.options[g.id]) ? line.options[g.id] : [line.options[g.id]]).filter(Boolean).map(id => ({variant_id: g.id, product_detail_id: id})))})); },
    retryQuote() { if (!this.lines.length || this.busy) return; clearTimeout(this.quoteTimer); this.quoting = true; this.getQuote(++this.quoteSequence); },
    async getQuote(sequence) { try { const response = await axios.post(this.url('/pos/quote'), JSON.parse(this.draftSignature), {headers: this.headers()}); if (sequence === this.quoteSequence) { this.quote = response.data.totals; this.error = ''; } } catch (e) { if (sequence === this.quoteSequence) this.error = this.message(e); } finally { if (sequence === this.quoteSequence) this.quoting = false; } },
    reviewOrder() { if (this.busy || this.disabled || this.quoting || !this.quote || !this.lines.length || !this.type) return; if (this.type === 'dine_in' && !this.table) { this.error = 'Choose a table before reviewing the order.'; return; } this.error = ''; this.reviewing = true; this.showPanel(); },
    async submit() { if (this.busy || this.disabled || this.quoting || !this.quote || !this.lines.length || !this.type || !this.reviewing) return; if (this.type === 'dine_in' && !this.table) { this.error = 'Choose a table before placing the order.'; return; } this.busy = true; this.error = ''; this.key = this.key || requestId(); try { const response = await axios.post(this.endpoint, {idempotency_key: this.key, fulfillment_type: this.type, dining_table_id: this.type === 'dine_in' ? this.table : null, fullname: this.name || null, mobile: this.mobile || null, address: this.address || null, lat: this.lat || null, long: this.long || null, delivery_fee: this.fee, notes: this.notes || null, items: this.serializeItems()}, {headers: this.headers()}); this.submitted = response.data; this.submittedNotes = this.notes; this.reviewing = false; this.$emit('created'); await this.refreshBill(); } catch (e) { this.error = this.message(e); if (e.response && e.response.status < 500) this.key = null; } finally { this.busy = false; } },
    async refreshBill() { if (!this.submitted?.bill_id || this.billLoading) return; this.billLoading = true; try { const response = await axios.get(this.url('/bills/' + this.submitted.bill_id + '/receipt'), {headers: this.headers()}); this.bill = response.data; } catch (e) { this.error = this.message(e); } finally { this.billLoading = false; } },
    orderStatus(id) { return this.data.orders.find(o => o.id === id)?.status || this.bill?.orders.find(o => o.id === id)?.status || 'new'; },
    statusLabel(status) { return {new: 'New order', preparing: 'Preparing', ready: 'Ready', served: 'Served', cancelled: 'Cancelled', on_the_way: 'With rider', arrived: 'At customer'}[status] || status; },
    canServe(id) { const order = this.data.orders.find(o => o.id === id); return order?.status === 'ready' && order.type !== 'delivery'; },
    async serve(id) { if (this.busy) return; this.busy = true; this.error = ''; try { await axios.post(this.url('/orders/' + id + '/transition'), {action: 'served', expected_status: 4}, {headers: this.headers()}); this.$emit('created'); await this.refreshBill(); } catch (e) { this.error = this.message(e); } finally { this.busy = false; } },
    async paymentSaved() { await this.refreshBill(); this.$emit('created'); },
    addMoreOrder() { if (this.busy) return; this.submitted = null; this.bill = null; this.submittedNotes = ''; this.lines = []; this.draft = null; this.quote = null; this.key = null; this.checkout = false; this.reviewing = false; this.notes = ''; this.error = ''; this.panelOpen = false; },
    newOrder() { if (this.busy) return; this.addMoreOrder(); this.type = ''; this.name = ''; this.mobile = ''; this.address = ''; this.lat = ''; this.long = ''; this.fee = 0; this.table = ''; this.choosingTable = true; },
  },
};
</script>
