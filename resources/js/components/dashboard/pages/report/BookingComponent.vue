<template>
  <div>
     <div class="card admin-card dashboard-data-card">
      <div class="admin-card-header">
        <div><h2>Delivery requests</h2><p>Review pickup details, fees, status, and rider assignments.</p></div>
        <span class="dashboard-reload-chip"><i class="fas fa-sync-alt"></i> Refresh in {{ timerInterval }}s</span>
      </div>

        <div class="card-body">
        <div class="tab-content p-0">
          <!-- Morris chart - Sales -->
          <div class="chart tab-pane active" id="revenue-chart">
            <div class="table-responsive">
              <table class="table dashboard-data-table dashboard-bookings-table">
                <thead>
                  <tr>
                    <th>Delivery</th>
                    <th>Pickup schedule</th>
                    <th>COD</th>
                    <th nowrap="">Duration</th>
                    <th>Delivery Fee</th>
                    <th>Status</th>
                     <th>Rider</th>
                  </tr> 
                </thead>
                <tbody>
                  <tr v-if="paginatedBookings.length <= 0">
                    <td colspan="7" class="dashboard-table-empty">No job orders found.</td>
                  </tr>
                  <tr v-for="booking in paginatedBookings" :key="booking.id" v-bind:class="{ inactive: !booking.rider_id}">
                    <td width="10%"> 
                       
                        <button type="button" class="dashboard-order-link" v-on:click="displayOrderDetails(booking)"><i class="fas fa-route"></i>{{ booking.job_order_format }}</button>
                    </td>
                    <td width="25%">
                        <p>Pickup Date/Time:<br><b>{{ booking.booking_date_and_time_format }}</b></p>
                    </td>
                    <td width="5%">{{ booking.cod }}</td>
                    <td width="5%">{{ booking.duration }}</td>
                    <td width="5%"><span class="dashboard-money">₱{{ booking.delivery_rate_format }}</span></td>
                    <td width="8%">
                      <span v-if="booking.status">
                        <span class="dashboard-status-pill">{{ booking.status.title }}</span>
                       </span>
                    </td>
                    <td width="10%" v-if="booking.status">
                        <span v-if="booking.status.id!=4">
                          <select class="form-control" v-model="booking.rider_id" style="font-size:12px;" @change="updateRider($event,booking.id)">
                            <option :value="null">Select rider</option>
                            <option v-for="rider in riders" :value="rider.id">{{ rider.name }}</option>
                          </select>
                        </span>
                        <span v-if="booking.status.id==4" >
                            <p v-if="booking.rider">{{ booking.rider.name }}</p>
                        </span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
           </div>
        </div>
        <admin-pagination :pagination="paginationMeta" @pagination-change-page="setPage" />
      </div><!-- /.card-body -->
    </div>

     <div v-if="selectedOrder" class="modal fade" id="bookingDetails" tabindex="-1" role="dialog" aria-labelledby="exampleModalCenterTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg" role="document">
          <div class="modal-content modal-lg">
            <div class="modal-header">
              <h5 class="modal-title" id="exampleModalLongTitle">Delivery information</h5>
              <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
              </button>
            </div>
            <div class="modal-body">
              <div class="container bootdey">
                <div class="row invoice row-printable">
                    <div class="col-md-12">
                        <!-- col-lg-12 start here -->
                        <div class="panel panel-default plain" id="dash_0">
                            <!-- Start .panel -->
                            <div class="panel-body p30" v-if="selectedOrder">
                                <div class="row">
                                    <!-- Start .row -->
                                    <div class="col-lg-6">
                                      <br>
                                         <div v-if="selectedOrder.pickup">
                                          <p>Pickup Date/Time:<br><b>{{ selectedOrder.booking_date_and_time_format }}</b></p>
                                          <b>Pickup</b> 
                                            <p>Name: {{ selectedOrder.pickup.name }} <br>
                                            Address: {{ selectedOrder.pickup.address }} <br>
                                            Mobile: {{ selectedOrder.pickup.mobile }} <br></p>
                                          </div> 

                                           <div v-if="selectedOrder.dropoff">
                                            <b>Drop-off</b> 
                                            <p>Name: {{ selectedOrder.dropoff.name }} <br>
                                            Address: {{ selectedOrder.dropoff.address }} <br>
                                            Mobile: {{ selectedOrder.dropoff.mobile }} <br></p>
                                          </div> 

                                          <p>
                                            COD: {{ selectedOrder.cod }} <br>
                                            Info: {{ selectedOrder.item_info }} 
                                            <hr>
                                            Instruction: {{ selectedOrder.instruction }} <br>
                                          </p>
                                    </div>
                                    <!-- col-lg-6 end here -->
                                    <div class="col-lg-12">
                                        <!-- col-lg-12 start here -->
                                        <div class="invoice-footer mt25">
                                              <label for="optStatus">Delivery status</label>
                                               <select class="form-control"  id="optStatus" v-if="statuses" v-model="selectedOrder.status_id" @change="updateStatus($event)">
                                                    <option value="0">Select status</option>
                                                    <option v-for="status in statuses" :value="status.id">{{ status.title }}</option>
                                              </select>
                                              <br>
                                        </div>
                                    </div>
                                    <!-- col-lg-12 end here -->
                                </div>
                                <!-- End .row -->
                            </div>
                        </div>
                        <!-- End .panel -->
                    </div>
                    <!-- col-lg-12 end here -->
                </div>
                </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn" data-dismiss="modal">Close</button>
            </div>
          </div>
        </div>
      </div>
      <!-- MODAL -->
  </div>
</template>
<script>
     export default {
       data() {
            return {
                field: {
                },
                errors: {},
                bookings: [],
                timerInterval: 20,
                riders: [],
                selectedOrder: {},
                statuses: [],
                currentPage: 1,
                pageSize: 10,
            }
        },
        computed: {
          paginatedBookings: function() {
            const start = (this.currentPage - 1) * this.pageSize;
            return this.bookings.slice(start, start + this.pageSize);
          },
          paginationMeta: function() {
            const total = this.bookings.length;
            return {
              current_page: this.currentPage,
              last_page: Math.max(1, Math.ceil(total / this.pageSize)),
              from: total ? ((this.currentPage - 1) * this.pageSize) + 1 : 0,
              to: Math.min(this.currentPage * this.pageSize, total),
              total,
            };
          },
        },
        mounted() {
            this.fetchData();
            // this.selectedOrder = this.bookings[0];  
            this.startTimer();
        },
        
        methods: {
          setPage: function(page) {
            this.currentPage = page;
          },
          startTimer: function () {
           setInterval(() => {
                this.timerInterval--;
                if (this.timerInterval ==0) {
                  this.timerInterval = 20;
                  this.fetchData();
                }
           }, 1000)
          },
          fetchData: function() {
              var self = this;
              axios.get('/api/dashboard/booking/list?api_token='+api_token).then(function (response) {

                self.bookings = response.data.bookings;
                self.riders = response.data.riders;
                self.statuses = response.data.statuses;
                
              }).catch(function (error) {
                  console.log(error);
              });
          },
          updateRider:function(event, orderid) {

             let formData = new FormData();
                formData.append('rider_id', event.target.value)

                axios.post('/api/data/dashboard/booking/update/'+orderid+'/rider/submit?api_token='+api_token, formData).then((response) => {
                  if (response.data.status) {
                      toastr.success(response.data.message);
                      this.fetchData();
                  }
                  else {
                    toastr.error(response.data.message);
                  }
                }).catch((errors) => {
                    toastr.error(errors);
                }); 
          },
            updateStatus:function(event) {
              
             let formData = new FormData();
                formData.append('cart_id', this.selectedOrder.id);
                formData.append('status_id', event.target.value);

                axios.post('/api/data/dashboard/booking/update/'+this.selectedOrder.id+'/status/submit?api_token='+api_token, formData).then((response) => {
                  if (response.data.status) {
                      toastr.success(response.data.message);

                      this.fetchData();
                  }
                  else {
                    toastr.error(response.data.message);
                  }
                }).catch((errors) => {
                    toastr.error(errors);
                }); 
          },
          displayOrderDetails: function(order) {
              this.selectedOrder = order;
             
              const modalEl = document.getElementById('bookingDetails');
              const modal = new bootstrap.Modal(modalEl);
              modal.show();
          }
          
        }
    }

</script>
