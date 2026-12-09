<template>
    <section class="section">
        <div class="section-body">
            <div class="row">
                <div class="col-12 col-md-12 col-lg-12">
                    <div class="card card-primary">
                        <div class="card-header d-flex justify-content-between">
                            <h4>Routes</h4>
                            <div class="card-header-action">
                                <a v-if="checkForSubmenuButtons('add-routes')"
                                    href="#"
                                    data-toggle="modal"
                                    :data-target="'#' + formID"
                                    class="btn btn-primary" @click="clearForm()"
                                >
                                    Add New Route
                                </a>
                            </div>
                        </div>
                        <div class="card-body">
                            <transition name="fade">
                                <div
                                    class="alert alert-danger alert-dismissible fade show"
                                    role="alert"
                                    v-if="error"
                                >
                                    <button
                                        type="button"
                                        class="close"
                                        data-dismiss="alert"
                                        aria-label="Close"
                                        @click="error = !error"
                                    >
                                        <span aria-hidden="true">&times;</span>
                                        <span class="sr-only">Close</span>
                                    </button>
                                    Please Enter All Required Fields !!!
                                </div>
                            </transition>
                            <!-- Table -->
                            <div class="row">
                                <div class="col-12">
                                    <div class="card">
                                        <div class="card-header">
                                            <h4></h4>
                                        </div>
                                        <div class="card-body">
                                            <div class="table-responsive">
                                                <table
                                                    class="table table-striped table-hover"
                                                    id="route_table"
                                                >
                                                    <thead>
                                                    <tr>
                                                        <th>Sr No.</th>
                                                        <th>Name</th>
                                                        <th>Via</th>
                                                        <th>Commission Route</th>
                                                        <th>Added By</th>
                                                        <th v-if="checkForSubmenuButtons('edit-routes') || checkForSubmenuButtons('details-routes') || checkForSubmenuButtons('delete-routes')">Action</th>
                                                    </tr>
                                                    </thead>
                                                    <tbody>
                                                    <tr v-for="(route, i) in routes" :key="i">
                                                        <td>{{ i + 1 }}</td>
                                                        <td>{{ route.name }}</td>
                                                        <td>{{ route.via??'N/A' }}</td>
                                                        <td>{{ route.commission_route == 1 ? 'Yes' : 'No' }}</td>
                                                        <td>{{ route.added_by.name }}</td>
                                                        <td v-if="checkForSubmenuButtons('edit-routes') || checkForSubmenuButtons('details-routes') || checkForSubmenuButtons('delete-routes')">
                                                            <button title="Show Route Details" v-if="checkForSubmenuButtons('details-routes')"
                                                                    class="btn btn-outline-primary"
                                                                    data-toggle="modal"
                                                                    data-target="#showDetails"
                                                                    @click="fetchRouteDetails( route.id )">See Details
                                                            </button>
                                                            <button title="Show Route Details" v-if="checkForSubmenuButtons('details-routes')"
                                                                    class="btn btn-outline-primary ml-1"
                                                                    data-toggle="modal"
                                                                    data-target="#terminalVisibility"
                                                                    @click="editVisibility( route.id )">
                                                                    <i class="far fa-clock"></i>
                                                            </button>
                                                            <button class="btn btn-primary mx-1" title="Edit Routes" v-if="checkForSubmenuButtons('edit-routes')"
                                                                    :data-target="'#' + editFormID" data-toggle="modal"
                                                                    @click="edit(route)"
                                                            ><i class="far fa-edit"></i>
                                                            </button>
                                                            <button title="Delete Route" v-if="checkForSubmenuButtons('delete-routes')"
                                                                :data-target="'#' + hideFormID" @click="delId = route.id" data-toggle="modal"
                                                                    class="btn btn-danger">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                            <!--                                                            :data-target="'#' + deleteFormID "-->
                                                            <!--                                                            data-toggle="modal"-->
                                                            <!--                                                            @click="deleteModal(fareClass,i)"-->
                                                        </td>
                                                    </tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <!-- END TABLE -->
                        </div>
                    </div>
                </div>
            </div>

            <!-- Add Modal -->
            <Add
                :heading="'ADD NEW ROUTE'"
                :errors="this.validationErrors"
                :success="success"
                :formID="formID"
            >
                <div class="row">
                    <div class="form-group col-md-3">
                        <label for="name">Route Start Point Name <span class="text-danger ml-1">*</span></label>
                        <input type="text" class="form-control" v-model="routeStartName"/>
                    </div>

                    <div class="form-group col-md-3">
                        <label for="name">Route End Point Name <span class="text-danger ml-1">*</span></label>
                        <input type="text" class="form-control" v-model="routeEndName"/>
                    </div>
                    <div class="form-group col-md-3">
                        <label for="name">Via</label>
                        <input type="text" class="form-control" v-model="routeVia"/>
                    </div>
                    <div class="form-group col-md-3">
                        <label for="name">Online Seats</label>
                        <input type="number" class="form-control" v-model="routeSeat"/>
                    </div>
                    <div class="form-group col-md-12">
                        <label for="onlineTerminals">Online Terminals</label>
                        <button class="btn btn-success btn-sm m-1" @click="selectAllOnlineTerminals">Select All</button>
                        <button class="btn btn-danger btn-sm" @click="deselectAllOnlineTerminals">Deselect All</button>
                        <select class="form-control" id="onlineTerminals" multiple v-model="addTerminalsOnClick">
                            <option v-if="terminals.length === 0" disabled>No Online Terminal Available</option>
                            <option v-for="terminal in terminals" :value="terminal.id" :key="terminal.id">
                                {{ terminal.name }}
                            </option>
                        </select>
                    </div>
                    <div class="col-md-12 d-flex align-items-center">
                        <div class="col-md-6">
                            <h5>Select Cities</h5>
                        </div>
                        <div class="col-md-3">
                            <label for="reverseSeats" class="text-dark mr-3">Reverse Route</label>
                            <label class="colorinput">
                                <input name="color" type="checkbox" id="reverseSeats" class="colorinput-input"
                                       :checked="this.reverseRoute == 1" @change="checkBox($event)">
                                <span class="colorinput-color bg-primary"></span>
                            </label>
                        </div>
                        <div class="col-md-3">
                            <label for="commissionRoute" class="text-dark mr-3">Commission Route</label>
                            <label class="colorinput">
                                <input name="color" type="checkbox" id="commissionRoute" class="colorinput-input"
                                      v-model="commissioRoute">
                                <span class="colorinput-color bg-primary"></span>
                            </label>
                        </div>
                    </div>
                    <div class="form-group col-md-12 d-flex align-items-center">
                        <table class="table table-striped">
                            <thead>
                            <tr>
                                <th>City From</th>
                                <th>Action</th>
                            </tr>
                            </thead>
                            <tbody>
                            <tr v-for="(value,index) in addCities" :key="index">
                                <td>
                                    <select class="form-control rounded-0" id="selectCities" v-model="addCities[index]"
                                           @change="updateRow($event , index)">
                                        <option value="0" selected>Select City</option>
                                        <option v-for="(city, i) in cities" :value="city.id" :key="i">
                                            {{ city.name }}
                                        </option>
                                    </select>
                                </td>
                                <td>
                                    <button class="btn btn-outline-primary mx-2" @click="addRow(index)">Add</button>
                                    <button class="btn btn-outline-danger" @click="removeRow(index)">Remove</button>
                                </td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <template v-slot:button>
                    <button type="button" class="btn btn-primary" @click="addRoute" :disabled="loading">
                        {{ loading ? 'Loading...' : 'Save Route' }}
                    </button>
                </template>
            </Add>

            <!--            Details Model-->
            <div class="modal fade" id="showDetails" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel"
                 aria-hidden="true">
                <div class="modal-dialog modal-xl" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="exampleModalLabel">Route Fare Chart</h5>
                            <button type="button" class="close" data-dismiss="modal" aria-label="Close" @click="closeModal()">
                                <span aria-hidden="true">&times;</span>
                            </button>
                        </div>
                        <div class="modal-body">
                            <table class="table table-striped">
                                <thead>
                                <tr>

                                    <th>City From</th>
                                    <th>City To</th>
                                    <th v-for="(heading,i) in th" :key="i">
                                        {{ heading.name }}
                                    </th>
                                </tr>
                                </thead>
                                <tbody>
                                <template v-for="(item,j) in routeDetails" :key="j">
                                    <tr v-for="(single, i) in item" :key="i">

                                        <td> {{ single.departure_city }}</td>
                                        <td> {{ single.destination_city }}</td>
                                        <td v-for="(row, k) in th" :key="k">
                                            {{
                                                fareClassValue(single, row.name)
                                            }}
                                        </td>
                                    </tr>
                                </template>
                                </tbody>
                            </table>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-primary" data-dismiss="modal" @click="printPrice()">Print</button>
                            <button type="button" class="btn btn-secondary" data-dismiss="modal" @click="closeModal()">Close</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="terminalVisibility" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel"
                 aria-hidden="true">
                <div class="modal-dialog modal-xl" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="exampleModalLabel">Subroute</h5>
                            <button type="button" class="close" data-dismiss="modal" aria-label="Close" @click="closeModal()">
                                <span aria-hidden="true">&times;</span>
                            </button>
                        </div>
                        <div class="modal-body">
                            <div class="row">
                                <div class="form-group col-md-3">
                                    <label for="name">Departure City</label>
                                </div>

                                <div class="form-group col-md-3">
                                    <label for="name">Destination City</label>
                                </div>

                                <div class="form-group col-md-2">
                                    <label for="name" class="d-block">Minutes for advance booking</label>
                                </div>

                                <div class="form-group col-md-2">
                                    <label for="name" class="d-block">Hide Subroute</label>
                                </div>
                                <div class="form-group col-md-2">
                                    <label for="name" class="d-block">Limited Seats</label>
                                </div>
                            </div>
                            <div class="row"  v-for="(subroute, i) in subroutes" :key="i">
                                <div class="form-group col-md-3">
                                    <select class="form-control" >
                                        <option :value="subroute.departure_id" selected>{{subroute.departure_name}}</option>
                                    </select>
                                </div>

                                <div class="form-group col-md-3">
                                    <select class="form-control">
                                        <option :value="subroute.destination_id" selected>{{subroute.destination_name}}</option>
                                    </select>
                                </div>

                                <div class="form-group col-md-2">
                                    <input type="number" class="form-control" min="0" v-model="subroutes[i].booking_minutes"/>
                                </div>

                                <div class="form-group col-md-2">
                                    <input type="checkbox" v-model="subroutes[i].visibility"/>
                                </div>
                                <div class="form-group col-md-2">
                                    <input type="checkbox" v-model="subroutes[i].seat"/>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-primary" data-dismiss="modal" :disabled="visibleLoading" @click="updateVisibility()">{{ visibleLoading ? 'Loading...' : 'Update Visiblility' }}</button>
                            <button type="button" class="btn btn-secondary" data-dismiss="modal" @click="closeModal()">Close</button>
                        </div>
                    </div>
                </div>
            </div>

            <Edit
                heading="Edit Route Name"
                :errors="this.validationErrors"
                :success="success"
                :editForm="editFormID"
            >
                <div class="row">
                    <div class="form-group col-md-3">
                        <label for="name">Route Start Point Name <span class="text-danger ml-1">*</span></label>
                        <input type="text" class="form-control" v-model="dataEdit.routeStartName"/>
                    </div>

                    <div class="form-group col-md-3">
                        <label for="name">Route End Point Name <span class="text-danger ml-1">*</span></label>
                        <input type="text" class="form-control" v-model="dataEdit.routeEndName"/>
                    </div>

                    <div class="form-group col-md-3">
                        <label for="name">Via</label>
                        <input type="text" class="form-control" v-model="dataEdit.routeVia"/>
                    </div>
                    <div class="form-group col-md-3">
                        <label for="name">Online Seats</label>
                        <input type="number" class="form-control" v-model="dataEdit.routeSeat"/>
                    </div>
                    <div class="form-group col-md-4">
                        <label for="editOnlineTerminals">Online Terminals</label>
                        <button class="btn btn-success btn-sm m-1" @click="selectAllEditOnlineTerminals">Select All</button>
                        <button class="btn btn-danger btn-sm" @click="deselectAllEditOnlineTerminals">Deselect All</button>
                        <select class="form-control" id="editOnlineTerminals" multiple v-model="dataEdit.terminals">
                            <option v-if="terminals.length === 0" disabled>No Online Terminal Available</option>
                            <option v-for="terminal in terminals" :value="terminal.id" :key="terminal.id">
                                {{ terminal.name }}
                            </option>
                        </select>
                    </div>
                    <div class="form-group col-md-12">
                        <h6 class="mb-2">Online Allowed Seats ? by Terminal</h6>
                        <p class="text-muted mb-2">Set a separate seat list for each selected online terminal. Use comma-separated seat numbers, e.g. 1,2,3. Blank means all seats, subject to existing terminal restrictions, availability and quotas.</p>
                        <div v-if="selectedEditOnlineTerminals.length" class="table-responsive">
                            <table class="table table-bordered mb-1">
                                <thead><tr><th>Online Terminal</th><th>Allowed Seat Numbers</th></tr></thead>
                                <tbody>
                                    <tr v-for="terminal in selectedEditOnlineTerminals" :key="terminal.id">
                                        <td><label :for="'online-seats-' + terminal.id" class="mb-0">{{ terminal.name }}</label></td>
                                        <td><input :id="'online-seats-' + terminal.id" type="text" class="form-control"
                                            v-model="onlineTerminalSeats[terminal.id]" maxlength="5000" placeholder="All seats (no route-specific restriction)" :disabled="editLoading" /></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-else class="text-muted mb-0">Select online terminals above to configure their allowed seats.</p>
                        <small class="text-muted">Existing seat rules are retained until you change them. Online Seats remains the shared total limit.</small>
                    </div>
                    <div class="col-md-3">
                        <label for="commissionRouteEdit" class="text-dark mr-3">Commission Route</label>
                        <label class="colorinput">
                            <input name="color" type="checkbox" id="commissionRouteEdit" class="colorinput-input"
                                    v-model="dataEdit.commissionRoute">
                            <span class="colorinput-color bg-primary"></span>
                        </label>
                    </div>
                    <div class="form-group col-md-12 d-flex align-items-center">
                        <table class="table table-striped">
                            <thead>
                            <tr>
                                <th>City From</th>
                                <th>Action</th>
                            </tr>
                            </thead>
                            <tbody>
                            <tr v-for="(value,index) in dataEdit.cityIds" :key="index">
                                <td>
                                    <select class="form-control rounded-0" id="" v-model="dataEdit.cityIds[index]"
                                           @change="updateEditRow($event , index)">
                                        <option value="0" selected>Select City</option>
                                        <option v-for="(city, i) in cities" :value="city.id" :key="i">
                                            {{ city.name }}
                                        </option>
                                    </select>
                                </td>
                                <td>
                                    <button class="btn btn-outline-primary mx-2" @click="addEditRow(index)">Add</button>
                                    <button class="btn btn-outline-danger" @click="removeEditRow(index)">Remove</button>
                                </td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <template v-slot:button>
                    <button type="button" class="btn btn-primary" :disabled="editLoading" @click="updateRoute()">
                        {{ editLoading ? 'Loading...' : 'Update Route' }}
                    </button>
                </template>
            </Edit>

            <!--Daily Summery Report Form-->
            <form :action="$store.state.api_url + 'api/web/v1/fare-table/fare/print'" method="POST"
                  ref="farePrint"
                  target="_blank">
                <input type="hidden" name="token" :value="this.$store.state.token">
                <input type="hidden" name="route_id" :value="this.route_id">
            </form>

            <Hide :hideForm="hideFormID" confirmationMessage="Are You Sure You want To Delete This City ???">
                <template v-slot:button>
                    <button
                        type="button"
                        class="btn btn-danger btn-block"
                       :disabled="loading" @click="hideRoute"
                    >
                    {{ loading ? 'Loading...' : 'Yes, I want to Delete' }}
                    </button>
                </template>
            </Hide>
        </div>
    </section>
</template>

<script>
import Add from "../../components/Add.vue";
import Edit from "../../components/Edit.vue";
import Hide from "../../components/Hide.vue";
import vueMask from "vue-jquery-mask";
import {mapGetters} from "vuex";

export default {
    name: "RoutePage",
    components: {
        Add,
        Edit,
        Hide,
        vueMask,
    },
    data() {
        return {
            csrf: document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            loading: false,
            editLoading: false,
            visibleLoading: false,
            cities: [],
            validationErrors: [],
            city: 0,
            addCities: [0],
            companies: [],
            terminals: [],
            subroutes: [],
            fetchedData: [],
            addTerminalsOnClick: [],
            routes: [],
            formID: "route_form",
            editFormID: 'edit_route_form',
            hideFormID: 'hide_route_form',
            route_id: "",
            data: {},
            dataEdit: {},
            onlineTerminalSeats: {},
            from: {},
            to: {},
            success: false,
            error: false,
            icon: ' <i class="fa fa-bus"></i> ',
            loop: 1,
            routeStartName: '',
            routeVia: '',
            routeSeat: '',
            commissioRoute: false,
            routeEndName: '',
            reverseRoute: 1,
            routeDetails: [],
            th: [],
            delId: "",
            permissions: [],
            classFareName: ''
        };
    },
    computed: {
        selectedEditOnlineTerminals() {
            const selected = (this.dataEdit.terminals || []).map(String);
            return this.terminals.filter(terminal => selected.includes(String(terminal.id)));
        },
    },
    created() {
        $('.modal').remove();
        this.fetchCities();
        this.permissions = this.$store.state.permissions;

    },
    mounted() {
        this.initializeOnlineTerminalSelects();
    },
    methods: {
        syncOnlineTerminalSeats() {
            for (const id of this.dataEdit.terminals || []) {
                if (!Object.prototype.hasOwnProperty.call(this.onlineTerminalSeats, id)) {
                    this.onlineTerminalSeats[id] = this.dataEdit.online_seat_choices || '';
                }
            }
        },
        initializeOnlineTerminalSelects() {
            this.$nextTick(() => {
                const self = this;
                const onlineTerminals = $('#onlineTerminals');
                const editOnlineTerminals = $('#editOnlineTerminals');

                onlineTerminals.select2({ closeOnSelect: false });
                editOnlineTerminals.select2({ closeOnSelect: false });

                onlineTerminals.off('change.routeOnlineTerminals').on('change.routeOnlineTerminals', function () {
                    self.addTerminalsOnClick = $(this).val() || [];
                });
                editOnlineTerminals.off('change.routeOnlineTerminals').on('change.routeOnlineTerminals', function () {
                    self.dataEdit.terminals = $(this).val() || [];
                    self.syncOnlineTerminalSeats();
                });

                onlineTerminals.val(this.addTerminalsOnClick).trigger('change.select2');
                editOnlineTerminals.val(this.dataEdit.terminals || []).trigger('change.select2');
            });
        },
        selectAllOnlineTerminals() {
            this.addTerminalsOnClick = this.terminals.map(terminal => terminal.id);
            $('#onlineTerminals').val(this.addTerminalsOnClick).trigger('change');
        },
        deselectAllOnlineTerminals() {
            this.addTerminalsOnClick = [];
            $('#onlineTerminals').val([]).trigger('change');
        },
        selectAllEditOnlineTerminals() {
            this.dataEdit.terminals = this.terminals.map(terminal => terminal.id);
            $('#editOnlineTerminals').val(this.dataEdit.terminals).trigger('change');
        },
        deselectAllEditOnlineTerminals() {
            this.dataEdit.terminals = [];
            $('#editOnlineTerminals').val([]).trigger('change');
        },
        closeModal(){
            $(".modal").modal('hide');
        },
        clearForm: function () {
            this.data = {};
            this.reverseRoute = 1;
            this.loop = 1;
            this.addCities = [0];
            this.addTerminalsOnClick = [];
            $('#onlineTerminals').val([]).trigger('change.select2');
            $("select#selectCities").prop('selectedIndex', 0);
        },
        fareClassValue(data, className) {
            const dataTwo = data;
            const converted = Object.keys(dataTwo)
            let new_name = '';
            converted.forEach((element, i) => {
                if (className + '_fare' == element) {
                    new_name = dataTwo[element];
                }
            });
            return new_name ? new_name + ' PKR' : 'N/A';
        },
        async edit(route) {
            const routeData = await this.callApi("post", "routes/edit", {
                id: route.id
            });
            if (routeData.status === 200) {

                this.dataEdit = {
                    id: routeData.data.route.id,
                    routeStartName: routeData.data.route.name.split('-')[0],
                    routeEndName: routeData.data.route.name.split('-')[1],
                    routeVia: routeData.data.route.via,
                    routeSeat: routeData.data.route.online_seats,
                    commissionRoute: routeData.data.route.commission_route == 1 ? true : false,
                    cityIds: routeData.data.cityIds,
                    online_seat_choices: routeData.data.route.online_seat_choices,
                    terminals: routeData.data.terminalIds
                }
                this.onlineTerminalSeats = Object.fromEntries((routeData.data.terminalSeatChoices || []).map(row => [row.terminal_id, row.allowed_seats ?? '']));
                this.syncOnlineTerminalSeats();
                this.$nextTick(() => {
                    $('#editOnlineTerminals').val(this.dataEdit.terminals).trigger('change.select2');
                });
            }
        },
        async editVisibility(id) {
            this.subroutes = [];
            const routeVisibilities = await this.callApi("post", "routes/visibilities", {
                id: id
            });
            if (routeVisibilities.status === 200) {
                const data = routeVisibilities.data.visibilities;
                const seatData = routeVisibilities.data.limitedSeats;
                for (let i = 0; i < data.length; i++) {
                    this.subroutes.push(
                        {
                            subroute_id:data[i].id ,
                            departure_name:data[i].departure.name ,
                            destination_name:data[i].destination.name,
                            booking_minutes:data[i].booking_minutes??null,
                            visibility:data[i].online_visibilty==0 ? false : true,
                            seat:!!seatData[i]?.limited_seat,
                        });
                }
            }
        },
        async updateVisibility() {
            this.visibleLoading = true;
            const res = await this.callApi("post", "routes/visibilities/update", {subroutes:this.subroutes});
            if (res.status == 200) {
                $(".modal").modal('hide');
                this.visibleLoading = false;
                swal({
                    title: "Success",
                    text: "Visibility Updated Successfully",
                    icon: "success",
                    timer: 2000
                });
            } else {
                this.visibleLoading = false;
                if (res.status == 422) {
                    let errorContent = "";
                    let count = 0;
                    for (const key in res.data.errors) {
                        res.data.errors[key].forEach((element) => {
                            errorContent += (
                                (++count) + " - " + //creating serial no.
                                element + // main error
                                "\n" // creating new line
                            );
                        });
                        swal({
                            title: "Error",
                            text: errorContent,
                            icon: "error",
                            timer: 2000
                        });

                    }
                }
            }
        },
        async addRoute() {
            if (this.routeStartName == '' || typeof this.routeStartName == 'undefined') {
                return swal({
                    title: "Required!!",
                    text: "Route Start Name is Required",
                    icon: "error",
                    timer: 2000
                });
            }

            if (this.routeEndName == '' || typeof this.routeEndName == 'undefined') {
                return swal({
                    title: "Required!!",
                    text: "Route End Name is Required",
                    icon: "error",
                    timer: 2000
                });
            }

            // check duplication
            const obj = this.addCities;
            const valuesArray = Object.values(obj);
            const checkDuplicate = new Set(valuesArray).size !== valuesArray.length;
            if(checkDuplicate)
            {
                return swal({
                    title: "Required!!",
                    text: "Same city not allowed",
                    icon: "error",
                    timer: 2000
                });
            }
            // check empty city value
            if(Object.values(this.addCities).includes(0))
            {
                return swal({
                    title: "Required!!",
                    text: "Please select all dropdown",
                    icon: "error",
                    timer: 2000
                });
            }
            // if one city is selected
            if(this.addCities.length <= 1)
            {
                return swal({
                    title: "Required!!",
                    text: "Please select minimum two city",
                    icon: "error",
                    timer: 2000
                });
            }

            const data = {
                routeStart: this.routeStartName,
                routeEnd: this.routeEndName,
                routeVia: this.routeVia,
                routeSeat: this.routeSeat,
                commissioRoute: this.commissioRoute,
                cities: this.addCities,
                revereRoute: this.reverseRoute,
                terminals: this.addTerminalsOnClick,
            }
            this.loading = true;
            const res = await this.callApi("post", "routes/store", data);
            if (res.status === 200) {
                $(".modal").modal('hide');
                this.loading = false;
                swal({
                    title: "Success",
                    text: "Route Created Successfully",
                    icon: "success",
                    timer: 2000
                });
                $('#route_table').DataTable().destroy();
                this.routeStartName = "";
                this.routeEndName = "";
                this.routeVia = "";
                this.routeSeat = "";
                this.loop = 1;
                this.addCities = 0;
                this.cities = 0;
                this.routeDetails = [];
                await this.fetchCities();
            } else {
                this.loading = false;
                if (res.status == 422) {
                    let errorContent = "";
                    let count = 0;
                    for (const key in res.data.errors) {
                        res.data.errors[key].forEach((element) => {
                            errorContent += (
                                (++count) + " - " + //creating serial no.
                                element + // main error
                                "\n" // creating new line
                            );
                        });
                        swal({
                            title: "Error",
                            text: errorContent,
                            icon: "error",
                            timer: 2000
                        });

                    }
                }
            }
        },

        async updateRoute() {
            if (this.editLoading) return;

            if (this.dataEdit.routeStartName == '' || typeof this.dataEdit.routeStartName == 'undefined') {
                return swal({
                    title: "Required!!",
                    text: "Route Start Name is Required",
                    icon: "error",
                    timer: 2000
                });
            }

            if (this.dataEdit.routeEndName == '' || typeof this.dataEdit.routeEndName == 'undefined') {
                return swal({
                    title: "Required!!",
                    text: "Route End Name is Required",
                    icon: "error",
                    timer: 2000
                });
            }

            // check duplication
            const obj = this.dataEdit.cityIds;
            const valuesArray = Object.values(obj);
            const checkDuplicate = new Set(valuesArray).size !== valuesArray.length;
            if(checkDuplicate)
            {
                return swal({
                    title: "Required!!",
                    text: "Same city not allowed",
                    icon: "error",
                    timer: 2000
                });
            }
            // check empty city value
            if(Object.values(this.dataEdit.cityIds).includes(0))
            {
                return swal({
                    title: "Required!!",
                    text: "Please select all dropdown",
                    icon: "error",
                    timer: 2000
                });
            }
            // if one city is selected
            if(this.dataEdit.cityIds.length <= 1)
            {
                return swal({
                    title: "Required!!",
                    text: "Please select minimum two city",
                    icon: "error",
                    timer: 2000
                });
            }

            this.editLoading = true;
            this.syncOnlineTerminalSeats();
            const payload = { ...this.dataEdit, terminal_seat_choices: (this.dataEdit.terminals || []).map(id => ({
                terminal_id: Number(id), allowed_seats: this.onlineTerminalSeats[id] || '',
            })) };
            const res = await this.callApi("post", "routes/update", payload);
            if (res.status == 200) {
                $(".modal").modal('hide');
                this.editLoading = false;
                $('#route_table').DataTable().destroy();
                swal({
                    title: "Success",
                    text: "Route Updated Successfully",
                    icon: "success",
                    timer: 2000
                });
                await this.fetchCities();
            } else {
                this.editLoading = false;
                if (res.status == 422) {
                    let errorContent = "";
                    let count = 0;
                    for (const key in res.data.errors) {
                        res.data.errors[key].forEach((element) => {
                            errorContent += (
                                (++count) + " - " + //creating serial no.
                                element + // main error
                                "\n" // creating new line
                            );
                        });
                        swal({
                            title: "Error",
                            text: errorContent,
                            icon: "error",
                            timer: 2000
                        });

                    }
                }
            }
        },
        checkBox: function (e) {
            if (e.target.checked) {
                this.reverseRoute = 1;
            } else {
                this.reverseRoute = 0;
            }
        },
        addRow(index) {
           this.addCities.splice(index+1, 0, 0);
        },
        removeRow(index) {
            this.addCities.splice(index, 1);
        },
        addTerminal(event) {
            const value = event.target.value
            if (event.target.checked) {
                const index = this.addTerminalsOnClick.indexOf(value);
                if (index == -1) {
                    this.addTerminalsOnClick.push(value);
                }
            } else {
                const index = this.addTerminalsOnClick.indexOf(value);
                this.addTerminalsOnClick.splice(index, 1);
            }
        },
        // fetchTerminals(event, index) {
        //     const value = event.target.value;
        //     const indexI = this.addCities.indexOf(value);
        //     if (indexI == -1) {
        //         this.addCities.push(value);
        //     }
        // },
        updateRow(event, index) {
            this.addCities[index] = parseInt(event.target.value);
        },
        updateEditRow(event, index) {
            this.dataEdit.cityIds[index] = parseInt(event.target.value);
        },

        addEditRow(index) {
            this.dataEdit.cityIds.splice(index+1, 0, 0);
        },

        removeEditRow(index) {
            this.dataEdit.cityIds.splice(index, 1);
        },

        async fetchCities() {
            const cityRes = await this.callApi("post", "routes/list");
            if (cityRes.status === 200) {
                this.cities = cityRes.data.cities;
                this.routes = cityRes.data.routes;
                this.terminals = cityRes.data.terminals;
                this.initializeOnlineTerminalSelects();
            }

            setTimeout(() => {
                $('#route_table').DataTable();
            }, 300);
        },
        changeInfo(from, to) {
            this.from = from.name;
            this.to = to.name;
            this.data.from = from.id;
            this.data.to = to.id;
        },
        async fetchRouteDetails(id) {

            this.route_id = id ;

            const routeDetailRes = await this.callApi("post", "routes/details", {
                id: id
            });
            if (routeDetailRes.status === 200) {
                this.routeDetails = routeDetailRes.data.data;
                this.th = routeDetailRes.data.th;
            }
        },
        printPrice()
        {
            this.$refs.farePrint.submit();
        },
        async hideRoute() {
            this.loading = true;
            const resHide = await this.callApi("post", 'routes/hide', {id:this.delId});
            if (resHide.status == 200) {
                $(".modal").modal('hide');
                swal({
                    title: "Success",
                    text: "Route Deleted Successfully",
                    icon: "success",
                    timer: 2000
                });
                this.loading = false;
                $('#route_table').DataTable().destroy();
                await this.fetchCities();
            } else {
                if (resHide.status == 422) {
                    this.loading = false;
                    for (const key in resHide.data.errors) {
                        resHide.data.errors[key].forEach((element) => {
                            this.errorsArray(element, key);
                        });
                    }
                }
                setTimeout(() => {
                    this.loading = false
                }, 3000);
            }
        },
    },
};
</script>
<style scoped>
table,
table * {
    font-size: 10px;
}

.modal-cell {
    padding: 0 !important;
    position: relative;
}

.modal-cell .modal-btn {
    height: 100%;
    transition: 0.5s transform;
}

.modal-cell:hover .modal-btn {
    position: absolute;
    z-index: 20;
    transform: scale(1.3) translateY(-20px);
    box-shadow: 0px 0px 10px black;
}

.header-select {
    width: 35%;
}

.fade-enter-active,
.fade-leave-active {
    transition: opacity 1s;
}

.fade-enter, .fade-leave-to /* .fade-leave-active below version 2.1.8 */
{
    opacity: 0;
}

table, tr, th, td, option, select, label, button, a, div, p {
    font-size: 14px !important;
}

.checkbox-inputs {
    position: relative;
    bottom: 10px;
}
</style>
