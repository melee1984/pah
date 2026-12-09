<template>
  <div class="product-manager">
    <div v-if="actionStatus === 'view'">
      <div class="product-hero">
        <div>
          <span class="eyebrow">Catalog management</span>
          <h2>Manage your products</h2>
          <p>Keep your menu organized, searchable, and ready for customers.</p>
        </div>
        <button type="button" class="btn add-product-button" @click="actionProduct('add')">
          <i class="fas fa-plus" aria-hidden="true"></i>
          Add product
        </button>
      </div>

      <div v-if="locations.length" class="branch-selector">
        <div>
          <span class="eyebrow">Branch availability</span>
          <strong>Choose the location whose product list you want to manage</strong>
          <small>Branches use the product default until you set their availability here.</small>
        </div>
        <select v-model.number="selectedLocationId" class="form-control" @change="changeLocation">
          <option v-for="location in locations" :key="location.id" :value="location.id">
            {{ branchLabel(location) }}
          </option>
        </select>
      </div>

      <div class="catalog-stats" aria-label="Product summary">
        <div class="stat-card">
          <span class="stat-icon stat-icon-all"><i class="fas fa-box-open"></i></span>
          <div>
            <span class="stat-label">Products on this page</span>
            <strong>{{ productsTemp.length }}</strong>
          </div>
        </div>
        <div class="stat-card">
          <span class="stat-icon stat-icon-active"><i class="fas fa-check"></i></span>
          <div>
            <span class="stat-label">Available</span>
            <strong>{{ activeProductCount }}</strong>
          </div>
        </div>
        <div class="stat-card">
          <span class="stat-icon stat-icon-hidden"><i class="fas fa-eye-slash"></i></span>
          <div>
            <span class="stat-label">Unavailable</span>
            <strong>{{ inactiveProductCount }}</strong>
          </div>
        </div>
      </div>

      <div class="catalog-layout">
        <aside class="category-panel">
          <div class="panel-heading">
            <span>Categories</span>
            <i class="fas fa-layer-group" aria-hidden="true"></i>
          </div>
          <div class="category-list">
            <button
              type="button"
              class="category-button"
              :class="{ active: selectedCategoryId === null }"
              @click="showAllProducts"
            >
              <span class="category-dot"></span>
              <span>All products</span>
              <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
            <button
              v-for="category in categories"
              :key="category.id"
              type="button"
              class="category-button"
              :class="{ active: selectedCategoryId === category.id }"
              @click="filterCategory(category)"
            >
              <span class="category-dot"></span>
              <span>{{ category.name }}</span>
              <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
          </div>
        </aside>

        <section class="product-panel">
          <div class="product-toolbar">
            <div>
              <h3>{{ selectedCategoryName }}</h3>
              <p>{{ resultLabel }}</p>
            </div>
            <div class="product-search">
              <i class="fas fa-search" aria-hidden="true"></i>
              <label class="sr-only" for="product-search">Search products</label>
              <input
                id="product-search"
                v-model.trim="productFilterVal"
                type="search"
                class="form-control"
                placeholder="Search by product name"
              >
              <button
                v-if="productFilterVal"
                type="button"
                class="clear-search"
                aria-label="Clear search"
                @click="productFilterVal = ''"
              >
                <i class="fas fa-times"></i>
              </button>
            </div>
          </div>

          <div v-if="isLoading" class="catalog-state" aria-live="polite">
            <span class="loading-spinner"></span>
            <h4>Loading products</h4>
            <p>Your catalog will be ready in a moment.</p>
          </div>

          <div v-else-if="!filteredList.length" class="catalog-state">
            <span class="empty-icon"><i class="fas fa-search"></i></span>
            <h4>{{ productFilterVal ? 'No matching products' : 'No products here yet' }}</h4>
            <p>{{ productFilterVal ? 'Try a different product name or clear your search.' : 'Add a product to start building this category.' }}</p>
            <button v-if="!productFilterVal" type="button" class="btn add-product-button" @click="actionProduct('add')">
              <i class="fas fa-plus" aria-hidden="true"></i>
              Add your first product
            </button>
          </div>

          <div v-else class="product-list">
            <article v-for="product in filteredList" :key="product.id" class="product-row">
              <a :href="productEditUrl(product)" class="product-image-link" :aria-label="'Edit ' + product.title">
                <img
                  v-if="product.imgname"
                  :src="product.imgname + '&s=thumb'"
                  :alt="product.title"
                  class="product-image"
                  @error="hideBrokenImage"
                >
                <span class="product-image-placeholder"><i class="fas fa-utensils"></i></span>
              </a>

              <div class="product-copy">
                <div class="product-title-line">
                  <a :href="productEditUrl(product)" class="product-title">{{ product.title }}</a>
                  <span v-if="selectedLocationId" class="status-pill" :class="isActive(product) ? 'is-active' : 'is-inactive'">
                    {{ isActive(product) ? 'Available here' : 'Unavailable here' }}
                  </span>
                </div>
                <p>{{ product.description || 'No description added yet.' }}</p>
              </div>

              <div class="product-price">
                <span>Price</span>
                <strong>{{ formatPrice(product.price) }}</strong>
              </div>

              <div class="product-actions">
                <label v-if="selectedLocationId" class="availability-switch">
                  <span class="availability-label">Available at this branch</span>
                  <input
                    type="checkbox"
                    :checked="isActive(product)"
                    :disabled="savingAvailability[product.id]"
                    @change="updateBranchAvailability(product, $event)"
                  >
                  <span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>
                </label>
                <a :href="productEditUrl(product)" class="edit-button" :aria-label="'Edit ' + product.title">
                  <i class="fas fa-pen"></i>
                </a>
              </div>
            </article>
          </div>

          <div v-if="products.last_page > 1 && !productFilterVal" class="catalog-pagination">
            <pagination-display :data="products" @pagination-change-page="fetchData"></pagination-display>
          </div>
        </section>
      </div>
    </div>

    <div v-if="actionStatus === 'add'">
      <product-add :categories="categories" :merchant="merchant" @actionProduct="actionProduct" @fetchData="fetchData"></product-add>
    </div>
  </div>
</template>

<script>
import AddingProducts from '../../../merchant/pages/products/AddComponent.vue';

export default {
  components: {
    'product-add': AddingProducts,
  },
  props: {
    categories: {
      type: Array,
      default: () => [],
    },
    merchant: {
      type: Object,
      default: () => ({}),
    },
  },
  data() {
    return {
      products: {},
      productsTemp: [],
      actionStatus: 'view',
      productFilterVal: '',
      selectedCategoryId: null,
      selectedCategoryName: 'All products',
      isLoading: true,
      locations: [],
      selectedLocationId: null,
      hasRestoredLocation: false,
      savingAvailability: {},
    };
  },
  mounted() {
    this.fetchData(1);

    if (new URLSearchParams(window.location.search).get('setup') === 'add-product') {
      this.actionProduct('add');
    }
  },
  computed: {
    filteredList() {
      const search = this.productFilterVal.toLowerCase();

      return this.productsTemp.filter((product) => {
        return (product.title || '').toLowerCase().includes(search);
      });
    },
    activeProductCount() {
      return this.productsTemp.filter((product) => this.isActive(product)).length;
    },
    inactiveProductCount() {
      return this.productsTemp.length - this.activeProductCount;
    },
    resultLabel() {
      const count = this.filteredList.length;
      return `${count} ${count === 1 ? 'product' : 'products'} shown`;
    },
  },
  methods: {
    fetchData(page = 1) {
      this.isLoading = true;

      const location = this.selectedLocationId ? `&location_id=${this.selectedLocationId}` : '';
      axios.get(`/api/merchant/product/list?api_token=${api_token}&page=${page}${location}`)
        .then((response) => {
          this.products = response.data.products;
          this.productsTemp = this.products.data || [];
          this.locations = response.data.locations || this.locations;

          if (!this.hasRestoredLocation && this.locations.length) {
            const storedLocationId = Number(window.localStorage.getItem(this.branchStorageKey()));
            const storedLocation = this.locations.find((location) => Number(location.id) === storedLocationId);
            const responseLocationId = Number(response.data.selected_location_id || this.locations[0].id);

            this.selectedLocationId = storedLocation ? storedLocationId : responseLocationId;
            this.hasRestoredLocation = true;

            if (this.selectedLocationId !== responseLocationId) {
              this.fetchData(page);
            }
          }
        })
        .catch((error) => {
          toastr.error(error.message);
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    actionProduct(action) {
      this.actionStatus = action;
    },
    showAllProducts() {
      this.selectedCategoryId = null;
      this.selectedCategoryName = 'All products';
      this.productFilterVal = '';
      this.fetchData(1);
    },
    filterCategory(category) {
      this.selectedCategoryId = category.id;
      this.selectedCategoryName = category.name;
      this.productFilterVal = '';
      this.isLoading = true;

      axios.post(`/api/merchant/product/category/list?api_token=${api_token}`, {
        category_id: category.id,
        location_id: this.selectedLocationId,
      })
        .then((response) => {
          this.products = response.data.products;
          this.productsTemp = this.products.data || [];
        })
        .catch((error) => {
          toastr.error(error.message);
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    async updateBranchAvailability(product, event) {
      const locationId = this.selectedLocationId;
      const active = event.target.checked;
      event.target.checked = this.isActive(product);
      this.$set(this.savingAvailability, product.id, true);

      try {
        const { data } = await axios.put(`/api/merchant/product/${product.id}/location/${locationId}/status?api_token=${api_token}`, { active });
        const currentProduct = this.productsTemp.find((item) => item.id === product.id) || product;
        const otherLocations = currentProduct.location_availability.filter((item) => Number(item.partner_location_id) !== locationId);
        currentProduct.location_availability = [
          ...otherLocations,
          { partner_location_id: locationId, active: data.location_active },
        ];
        toastr.success(data.message);
      } catch {
        toastr.error('Could not update availability. Please try again.');
      } finally {
        this.$delete(this.savingAvailability, product.id);
      }
    },
    changeLocation() {
      window.localStorage.setItem(this.branchStorageKey(), String(this.selectedLocationId));
      this.fetchData(1);
    },
    branchStorageKey() {
      return `merchant-product-location-${this.merchant.id || 'current'}`;
    },
    isActive(product) {
      const availability = product.location_availability.find((item) => Number(item.partner_location_id) === this.selectedLocationId);
      return availability ? availability.active : Number(product.active) === 1;
    },
    branchLabel(location) {
      return [location.address_1, location.city].filter(Boolean).join(', ') || `Branch ${location.id}`;
    },
    productEditUrl(product) {
      const branch = this.selectedLocationId ? `?location_id=${this.selectedLocationId}` : '';
      return `/merchant/product/${product.id}/edit${branch}`;
    },
    formatPrice(price) {
      const value = Number(price);

      if (Number.isNaN(value)) {
        return `PHP ${price}`;
      }

      return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        minimumFractionDigits: 2,
      }).format(value);
    },
    hideBrokenImage(event) {
      event.target.style.display = 'none';
    },
  },
};
</script>

<style scoped>
.product-manager {
  color: var(--admin-ink);
  padding-bottom: 2rem;
}

.product-hero {
  align-items: center;
  background: linear-gradient(125deg, #fff 42%, #fff1ee);
  border: 1px solid #f0ddd9;
  border-radius: 16px;
  box-shadow: none;
  color: var(--admin-ink);
  display: flex;
  justify-content: space-between;
  margin-bottom: 1rem;
  overflow: hidden;
  padding: 1.6rem 1.8rem;
  position: relative;
}

.product-hero::after {
  border: 45px solid rgba(239, 59, 53, 0.07);
  border-radius: 50%;
  content: '';
  height: 210px;
  position: absolute;
  right: 12%;
  top: -125px;
  width: 210px;
}

.eyebrow {
  color: var(--admin-red);
  display: block;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  margin-bottom: 0.35rem;
  text-transform: uppercase;
}

.product-hero h2 {
  font-size: 1.65rem;
  font-weight: 700;
  margin: 0 0 0.3rem;
}

.product-hero p {
  color: var(--admin-muted);
  margin: 0;
}

.add-product-button {
  align-items: center;
  background: var(--admin-red);
  border: 1px solid var(--admin-red);
  border-radius: 9px;
  box-shadow: 0 10px 24px rgba(239, 59, 53, 0.19);
  color: #fff;
  display: inline-flex;
  font-weight: 700;
  gap: 0.55rem;
  padding: 0.7rem 1rem;
  position: relative;
  white-space: nowrap;
  z-index: 1;
}

.add-product-button:hover,
.add-product-button:focus {
  background: var(--admin-red-dark);
  color: #fff;
  transform: translateY(-1px);
}

.catalog-stats {
  display: grid;
  gap: 1rem;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  margin-bottom: 1rem;
}

.branch-selector {
  align-items: center;
  background: #fff;
  border: 1px solid var(--admin-line);
  border-radius: 14px;
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  margin-bottom: 1rem;
  padding: 1rem 1.15rem;
}

.branch-selector strong { display: block; font-size: 0.9rem; }
.branch-selector small { display: block; color: var(--admin-muted); }
.branch-selector .form-control { max-width: 360px; }

.stat-card {
  align-items: center;
  background: #fff;
  border: 1px solid var(--admin-line);
  border-radius: 14px;
  display: flex;
  gap: 0.8rem;
  padding: 1rem;
}

.stat-icon {
  align-items: center;
  border-radius: 11px;
  display: inline-flex;
  height: 42px;
  justify-content: center;
  width: 42px;
}

.stat-icon-all { background: #fff0ee; color: var(--admin-red); }
.stat-icon-active { background: #e7f7ef; color: #218657; }
.stat-icon-hidden { background: #f1f2f5; color: #667085; }

.stat-label {
  color: #7b8493;
  display: block;
  font-size: 0.75rem;
  margin-bottom: 0.05rem;
}

.stat-card strong {
  color: var(--admin-ink);
  font-size: 1.25rem;
}

.catalog-layout {
  align-items: start;
  display: grid;
  gap: 1rem;
  grid-template-columns: 225px minmax(0, 1fr);
}

.category-panel,
.product-panel {
  background: #fff;
  border: 1px solid var(--admin-line);
  border-radius: 14px;
  box-shadow: 0 4px 16px rgba(26, 35, 50, 0.04);
  overflow: hidden;
}

.panel-heading {
  align-items: center;
  border-bottom: 1px solid #edf0f4;
  display: flex;
  font-weight: 700;
  justify-content: space-between;
  padding: 1rem;
}

.panel-heading i { color: #a8aeba; }

.category-list { padding: 0.55rem; }

.category-button {
  align-items: center;
  background: transparent;
  border: 0;
  border-radius: 9px;
  color: #5d6674;
  display: grid;
  font-size: 0.86rem;
  gap: 0.6rem;
  grid-template-columns: 8px 1fr auto;
  padding: 0.7rem 0.75rem;
  text-align: left;
  transition: background 0.15s ease, color 0.15s ease;
  width: 100%;
}

.category-button:hover { background: #fff7f5; color: var(--admin-red); }
.category-button.active { background: #fff0ee; color: var(--admin-red); font-weight: 700; }
.category-button i { font-size: 0.65rem; opacity: 0; }
.category-button.active i { opacity: 1; }

.category-dot {
  background: #d4d8df;
  border-radius: 50%;
  height: 7px;
  width: 7px;
}

.category-button.active .category-dot { background: var(--admin-red); }

.product-toolbar {
  align-items: center;
  border-bottom: 1px solid #edf0f4;
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 1rem 1.15rem;
}

.product-toolbar h3 {
  font-size: 1rem;
  font-weight: 700;
  margin: 0 0 0.15rem;
}

.product-toolbar p {
  color: #89919e;
  font-size: 0.76rem;
  margin: 0;
}

.product-search {
  max-width: 310px;
  position: relative;
  width: 100%;
}

.product-search > i {
  color: #99a1ad;
  left: 0.85rem;
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  z-index: 2;
}

.product-search .form-control {
  background: #f8f9fb;
  border: 1px solid #e2e6eb;
  border-radius: 9px;
  font-size: 0.84rem;
  height: 40px;
  padding-left: 2.35rem;
  padding-right: 2.2rem;
}

.product-search .form-control:focus {
  background: #fff;
  border-color: var(--admin-red);
  box-shadow: 0 0 0 3px rgba(239, 59, 53, 0.1);
}

.clear-search {
  background: transparent;
  border: 0;
  color: #8c94a0;
  padding: 0.4rem;
  position: absolute;
  right: 0.35rem;
  top: 50%;
  transform: translateY(-50%);
}

.product-list { padding: 0 1.15rem; }

.product-row {
  align-items: center;
  border-bottom: 1px solid #eef0f3;
  display: grid;
  gap: 1rem;
  grid-template-columns: 64px minmax(0, 1fr) 80px auto;
  padding: 1rem 0;
}

.product-row:last-child { border-bottom: 0; }
.product-row:hover .product-title { color: var(--admin-red); }

.product-image-link {
  align-items: center;
  background: #f4f5f7;
  border-radius: 11px;
  display: flex;
  height: 64px;
  justify-content: center;
  overflow: hidden;
  position: relative;
  width: 64px;
}

.product-image {
  height: 100%;
  object-fit: cover;
  position: relative;
  width: 100%;
  z-index: 1;
}

.product-image-placeholder { color: #bdc2ca; position: absolute; }

.product-title-line {
  align-items: center;
  display: flex;
  gap: 0.55rem;
  margin-bottom: 0.3rem;
}

.product-title {
  color: var(--admin-ink);
  font-size: 0.92rem;
  font-weight: 700;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.product-copy { min-width: 0; }

.product-copy p {
  color: #7d8694;
  display: -webkit-box;
  font-size: 0.78rem;
  line-height: 1.45;
  margin: 0;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.status-pill {
  border-radius: 999px;
  flex: 0 0 auto;
  font-size: 0.65rem;
  font-weight: 700;
  padding: 0.2rem 0.45rem;
}

.status-pill.is-active { background: #e7f7ef; color: #218657; }
.status-pill.is-inactive { background: #f0f1f3; color: #737b87; }

.product-price span {
  color: #9299a4;
  display: block;
  font-size: 0.68rem;
  margin-bottom: 0.15rem;
}

.product-price strong { color: #263142; font-size: 0.87rem; }

.product-actions {
  align-items: center;
  display: flex;
  gap: 0.75rem;
  justify-content: flex-end;
}

.availability-switch {
  align-items: center;
  cursor: pointer;
  display: inline-flex;
  gap: 0.4rem;
  justify-content: space-between;
  margin: 0;
}

.availability-label { color: #727b88; font-size: 0.7rem; font-weight: 700; }

.availability-switch input {
  height: 1px;
  opacity: 0;
  position: absolute;
  width: 1px;
}

.switch-track {
  background: #c9ced6;
  border-radius: 999px;
  height: 22px;
  flex: 0 0 39px;
  padding: 3px;
  transition: background 0.15s ease;
  width: 39px;
}

.switch-thumb {
  background: #fff;
  border-radius: 50%;
  box-shadow: 0 1px 3px rgba(18, 27, 39, 0.28);
  display: block;
  height: 16px;
  transition: transform 0.15s ease;
  width: 16px;
}

.availability-switch input:checked + .switch-track { background: #2fa46b; }
.availability-switch input:checked + .switch-track .switch-thumb { transform: translateX(17px); }
.availability-switch input:focus + .switch-track { box-shadow: 0 0 0 3px rgba(47, 164, 107, 0.18); }
.availability-switch input:disabled + .switch-track { opacity: 0.6; }

.edit-button {
  align-items: center;
  background: #fff0ee;
  border-radius: 8px;
  color: var(--admin-red);
  display: inline-flex;
  height: 34px;
  justify-content: center;
  width: 34px;
}

.edit-button:hover { background: var(--admin-red); color: #fff; }

.catalog-state {
  align-items: center;
  color: #7e8794;
  display: flex;
  flex-direction: column;
  min-height: 310px;
  justify-content: center;
  padding: 2rem;
  text-align: center;
}

.catalog-state h4 { color: #2b3544; font-size: 1rem; font-weight: 700; margin: 0.8rem 0 0.25rem; }
.catalog-state p { font-size: 0.82rem; margin: 0 0 1rem; }
.catalog-state .add-product-button { background: var(--admin-red); color: #fff; }

.empty-icon {
  align-items: center;
  background: #fff0ee;
  border-radius: 50%;
  color: var(--admin-red);
  display: inline-flex;
  height: 50px;
  justify-content: center;
  width: 50px;
}

.loading-spinner {
  animation: spin 0.75s linear infinite;
  border: 3px solid #f3d8d4;
  border-radius: 50%;
  border-top-color: var(--admin-red);
  height: 34px;
  width: 34px;
}

.catalog-pagination { border-top: 1px solid #edf0f4; padding: 0.85rem 1.15rem 0.2rem; }

@keyframes spin { to { transform: rotate(360deg); } }

@media (max-width: 991.98px) {
  .catalog-layout { grid-template-columns: 1fr; }
  .category-list { display: flex; gap: 0.4rem; overflow-x: auto; padding: 0.7rem; }
  .category-button { display: inline-flex; flex: 0 0 auto; width: auto; }
  .category-button i { display: none; }
  .product-row { grid-template-columns: 64px minmax(0, 1fr) auto; }
  .product-actions { grid-column: 3; grid-row: 1; }
  .product-price { grid-column: 3; grid-row: 2; text-align: right; }
  .product-copy { grid-row: span 2; }
  .product-image-link { grid-row: span 2; }
}

@media (max-width: 767.98px) {
  .product-hero { align-items: flex-start; padding: 1.25rem; }
  .product-hero h2 { font-size: 1.35rem; }
  .product-hero p { font-size: 0.8rem; max-width: 210px; }
  .catalog-stats { gap: 0.55rem; }
  .stat-card { padding: 0.75rem; }
  .stat-icon { display: none; }
  .stat-label { min-height: 30px; }
  .product-toolbar { align-items: stretch; flex-direction: column; }
  .product-search { max-width: none; }
}

@media (max-width: 575.98px) {
  .branch-selector { align-items: stretch; flex-direction: column; }
  .product-hero { flex-direction: column; gap: 1rem; }
  .product-hero .add-product-button { width: 100%; justify-content: center; }
  .catalog-stats { grid-template-columns: repeat(3, 1fr); }
  .stat-card strong { font-size: 1.05rem; }
  .product-row { align-items: start; grid-template-columns: 58px minmax(0, 1fr) auto; gap: 0.75rem; }
  .product-image-link { height: 58px; width: 58px; }
  .product-copy { grid-column: 2 / 4; grid-row: 1; padding-right: 0.25rem; }
  .product-image-link { grid-column: 1; grid-row: 1 / 3; }
  .product-price { grid-column: 2; grid-row: 2; text-align: left; }
  .product-actions { grid-column: 1 / -1; grid-row: 3; justify-content: space-between; }
  .status-pill { display: none; }
}
</style>
