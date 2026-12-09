<template>
    <div class="main-sidebar sidebar-style-2">
        <aside id="sidebar-wrapper">
            <div class="sidebar-brand text-center">
                <a href="">
                    <img :src="$store.state.main_url + 'assets/img/kt-logo.png'" style="width:250px !important;" alt="">
                    <!-- <img :src="$store.state.main_url + 'assets/img/sarlogo.png'" style="width:100px !important;" alt=""> -->
                </a>
            </div>
            <SidebarMenuSearch />
            <ul class="sidebar-menu">
                <li class="menu-header">Main</li>
                <li class="dropdown">
                    <router-link :to="{ name: 'admin-dashboard' }" class="nav-link">
                        <i class="fas fa-desktop"></i><span>Dashboard</span>
                    </router-link>
                </li>
                <!-- Admin Panel -->
                <li class="dropdown" v-if="checkPermission('fleet-maintenance')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Inventory
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <!-- Legacy steps remain available by route; the direct stock pages replace their menus. -->
                        <template v-if="false">
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize d-flex justify-content-between"
                                :to="{ name: 'MR' }">
                                <span><i class="far fa-file"></i> MR</span>
                            </router-link>
                        </li>
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize d-flex justify-content-between"
                                :to="{ name: 'PR' }">
                                <span><i class="far fa-file"></i> PRN</span>
                                <span class="badge badge-secondary" style="width: 25px; padding: 6px;">{{ mrsQty || 0
                                    }}</span>
                            </router-link>
                        </li>
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize d-flex justify-content-between"
                                :to="{ name: 'BidSummary' }">
                                <span><i class="far fa-file"></i>Bid Summary</span>
                                <span class="badge badge-secondary" style="width: 25px; padding: 6px;">{{ prnsQty || 0
                                    }}</span>
                            </router-link>
                        </li>
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize d-flex justify-content-between"
                                :to="{ name: 'PO' }">
                                <span><i class="far fa-file"></i> PO</span>
                                <span class="badge badge-secondary" style="width: 25px; padding: 6px;">{{ bidsQty || 0
                                    }}</span>
                            </router-link>
                        </li>
                        </template>
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'stockInward' }">
                                <span><i class="fa fa-warehouse"></i> Stock Inward</span>
                            </router-link>
                        </li>
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'stockOutward' }">
                                <span><i class="fa fa-warehouse"></i> Stock Outward</span>
                            </router-link>
                        </li>
                        <!-- <li class="dropdown" v-if="checkForSubmenu('terminals')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'stock' }">
                                <i class="fa fa-landmark"></i> Stock
                            </router-link>
                        </li> -->
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'products' }">
                                <i class="fab fa-product-hunt"></i> Products
                            </router-link>
                        </li>
                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'suppliers' }">
                                <i class="fas fa-user-tag"></i> Suppliers
                            </router-link>
                        </li>

                        <!-- <li class="dropdown" v-if="checkForSubmenu('cities')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'gpo' }">
                                <i class="fas fa-city"></i> GPO
                            </router-link>
                        </li> -->

                        <li class="dropdown">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'reports' }">
                                <i class="far fa-file"></i> Reports
                            </router-link>
                        </li>

                    </ul>
                </li>
                <li class="dropdown" v-if="checkPermission('admin')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Admin
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('cities')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'cities-page' }">
                                <i class="fas fa-city"></i> Cities
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('terminals')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'terminal' }">
                                <i class="fa fa-landmark"></i> Terminal
                            </router-link>
                        </li>
                        <!-- <li class="dropdown" v-if="checkForSubmenu('difference')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'terminal-difference' }">
                                <i class="fas fa-clock"></i> Terminal Time
                            </router-link>
                        </li> -->
                        <li class="dropdown" v-if="checkForSubmenu('fare-class')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'fare-class' }">
                                <i class="fas fa-table"></i> Fare Class
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('fare-table')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'fare-table' }">
                                <i class="fas fa-table"></i> Fare Table
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('sub-routes')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'sub-routes' }">
                                <i class="fas fa-city"></i> Sub Routes
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('routes')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'routes-page' }">
                                <i class="fas fa-route"></i> Routes
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('discounts')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'discount-page' }">
                                <i class="fas fa-table"></i> Discount
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('surcharge')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'surcharge-page' }">
                                <i class="fas fa-table"></i> Surcharge
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Reporting panel -->
                <li class="dropdown" v-if="checkPermission('reports')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Reports
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('report-header')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'report-header' }">
                                <i class="fas fa-city"></i> Report Headers
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('confirm-cancel')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'confirm-cancel-report' }">
                                <i class="fas fa-city"></i> Confirmed Canceled
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('confirm-cancel')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'over-issue-report' }">
                                <i class="fas fa-city"></i> Over Issue Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('confirm-cancel')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'reschedule-report' }">
                                <i class="fas fa-city"></i> Reschedule Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('sales')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'advance-sale-report' }">
                                <i class="fa fa-landmark"></i> Advance Sales Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('terminal-sale')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'terminal-sale-report' }">
                                <i class="fa fa-landmark"></i> Terminal Sales Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('terminal-sale')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'terminal-discount-report' }">
                                <i class="fa fa-landmark"></i> Discount Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('commission')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'terminal-commission-report' }">
                                <i class="fa fa-landmark"></i> Terminal Commission
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('schedule-drop')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'schedule-drop-report' }">
                                <i class="fa fa-landmark"></i> Schedule Drop Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('close-trip')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'summery-report' }">
                                <i class="fas fa-clock"></i> Closed Trip Report
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="canViewBookingDiscountReports()">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'booking-discount-reports' }">
                                <i class="fas fa-tags"></i> Booking Discount Reports
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('expenses')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'office-expenses-page' }">
                                <i class="fas fa-bookmark"></i> Office Expenses
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Buses panel -->
                <li class="dropdown" v-if="checkPermission('buses')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Buses
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('bus-class')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'bus-class-page' }">
                                <i class="fa fa-bus"></i> Bus Class
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('buses')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'buses-page' }">
                                <i class="fa fa-bus"></i> Buses
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('schedules')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'schedule-page' }">
                                <i class="fas fa-table"></i> Schedule
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('merges')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'booking-schedule-merges' }">
                                <i class="fas fa-bookmark"></i> Merge Buses
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Users Panel -->
                <li class="dropdown" v-if="checkPermission('users')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fa fa-users"></i>
                        <span>
                            Users
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'roles' }"
                                v-if="checkForSubmenu('roles')">
                                <i class="fas fa-project-diagram"></i> roles
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'users' }"
                                v-if="checkForSubmenu('users')">
                                <i class="fa fa-user"></i> Users
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Tickting panel -->
                <li class="dropdown ma-mobile-menu" v-if="mobileAppScreens.length" :class="{ active: String($route.name || '').startsWith('mobile-app'), 'ma-menu-collapsed': !mobileAppExpanded }">
                    <a href="#" class="nav-link ma-menu-toggle" role="button" :aria-expanded="String(mobileAppExpanded)" aria-controls="mobile-app-sidebar-menu" @click.prevent.stop="toggleMobileAppMenu" @keydown.space.prevent="toggleMobileAppMenu" data-testid="mobile-app-sidebar-link"><i class="fas fa-mobile-alt"></i><span>Mobile App</span><i class="fas ma-menu-indicator" :class="mobileAppExpanded ? 'fa-minus' : 'fa-plus'" aria-hidden="true"></i></a>
                    <ul id="mobile-app-sidebar-menu" class="dropdown-menu" v-show="mobileAppExpanded"><li v-for="screen in mobileAppScreens" :key="screen.name"><router-link class="nav-link" :to="{name:screen.name}"><i :class="screen.icon"></i><span class="ma-sidebar-label">{{ screen.label }}</span></router-link></li></ul>
                </li>
                <li class="dropdown" v-if="canAccessCallCenter" :class="{ active: String($route.name || '').startsWith('call-center') }">
                    <router-link class="nav-link" :to="{ name: 'call-center' }"><i class="fas fa-headset"></i><span>Call Center</span></router-link>
                </li>
                <li class="dropdown" v-if="checkPermission('ticketing')">
                    <a href="#" class="menu-toggle nav-link has-dropdown ticketing-menu-link"><i class="fas fa-ticket-alt"></i>
                        <span class="ticketing-menu-label">
                            Ticketing
                        </span>
                        <span v-if="checkForSubmenu('online-terminal-cancellation')"
                            class="badge badge-secondary terminal-cancellation-count"
                            :title="terminalCancellationPendingCount + ' pending terminal cancellation requests'"
                            :aria-label="terminalCancellationPendingCount + ' pending terminal cancellation requests'">
                            {{ terminalCancellationPendingCount }}
                        </span>
                    </a>
                    <!--                    Permission just about terminals-->
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('bookings')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'booking-page' }">
                                <i class="fas fa-bookmark"></i> Booking
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('closing')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'booking-schedule-closing' }">
                                <i class="fas fa-bookmark"></i> Close Booking
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('closing')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'booking-schedule-unclosing' }">
                                <i class="fas fa-bookmark"></i> Unclose Booking
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('closing')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'booking-commission-closing' }">
                                <i class="fas fa-bookmark"></i> Commission Closing
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('closing')">
                            <router-link class="nav-link text-capitalize"
                                :to="{ name: 'booking-schedule-unclosing-spare' }">
                                <i class="fas fa-bookmark"></i> Spare Unclosing
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('all-booking')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'all-booking-page' }">
                                <i class="fas fa-bookmark"></i> All Booking
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('online-terminal-cancellation')">
                            <router-link class="nav-link text-capitalize terminal-cancellation-link"
                                :to="{ name: 'online-terminal-cancellation-requests' }" title="Terminal Cancellation">
                                <i class="fas fa-bookmark" aria-hidden="true"></i>
                                <span class="terminal-cancellation-label">Terminal Cancellation</span>
                                <span class="badge badge-secondary terminal-cancellation-count"
                                    :aria-label="terminalCancellationPendingCount + ' pending requests'">
                                    {{ terminalCancellationPendingCount }}
                                </span>
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('terminal-reschedule')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'terminal-reschedule-requests' }">
                                <i class="fas fa-exchange-alt"></i> Terminal Reschedule
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('counter-expenses')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'counter-expenses-page' }">
                                <i class="fas fa-bookmark"></i> Counter Inc / Exp
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('jazz-cash-refund')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'jazz-cash-refund-page' }">
                                <i class="fas fa-bookmark"></i>JazzCash Refund
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- loyalityCard Panel -->
                <li class="dropdown" v-if="checkPermission('loyaltyCard')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Loyalty Card
                        </span>
                    </a>
                    <!--                    Permission just about terminals-->
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('loyaltyCardCategory')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'loyalty-card-categories' }">
                                <i class="fas fa-bookmark"></i> Card Category
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('loyaltyCardAssign')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'loyalty-card-assign' }">
                                <i class="fas fa-bookmark"></i> Assign Card
                            </router-link>
                        </li>
                    </ul>
                </li>
                <li class="dropdown" v-if="checkPermission('discountCard')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Discount Card
                        </span>
                    </a>
                    <!--                    Permission just about terminals-->
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('discountCardtype')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'discount-card-type' }">
                                <i class="fas fa-bookmark"></i>Discount Card Type
                            </router-link>
                        </li>
                        <li class="dropdown" v-if="checkForSubmenu('discountCardAssign')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'discount-card-assign' }">
                                <i class="fas fa-bookmark"></i> Assign Discount Card
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Expenses panel -->
                <li class="dropdown" v-if="checkPermission('expenses')">
                    <a href="#" class="menu-toggle nav-link has-dropdown"><i class="fas fa-ticket-alt"></i>
                        <span>
                            Expenses
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('categories')">
                            <router-link class="nav-link text-capitalize" :to="{ name: 'expense-category-page' }">
                                <i class="fas fa-city"></i> Expense Categories
                            </router-link>
                        </li>
                     
                    </ul>
                </li>

                <!-- Hrm -->
                <li class="dropdown" v-if="checkPermission('hrm')">

                    <a href="#" class="menu-toggle nav-link has-dropdown">
                        <i class="fas fa-sitemap"></i>
                        <span>
                            HRM
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'employees' }"
                                v-if="checkForSubmenu('employees')">
                                <i class="fas fa-users"></i> Employees
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'leaves' }"
                                v-if="checkForSubmenu('leaves')">
                                <i class="fas fa-street-view"></i> Leave Management
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'departments' }"
                                v-if="checkForSubmenu('departments')">
                                <i class="fas fa-street-view"></i> Departments
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'designations' }"
                                v-if="checkForSubmenu('designations')">
                                <i class="fas fa-street-view"></i> Designations
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Fleet Maintenance Panel -->
                <li class="dropdown" v-if="checkPermission('fleet-maintenance')">

                    <a href="#" class="menu-toggle nav-link has-dropdown">
                        <i class="fas fa-sitemap"></i>
                        <span>
                            Fleet Maintenance
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'maintenance-parts' }"
                                v-if="checkForSubmenu('part')">
                                <i class="fas fa-users"></i> Parts Addition
                            </router-link>
                        </li>
                        <!-- <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'maintenance-link' }"
                                         v-if="checkForSubmenu('linking')">
                                <i class="fas fa-users"></i> Maintenance Linking
                            </router-link>
                        </li> -->
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'maintenance-due' }"
                                v-if="checkForSubmenu('dues')">
                                <i class="fas fa-users"></i> Maintenance
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'maintenance-due-details' }"
                                v-if="checkForSubmenu('dues')">
                                <i class="fas fa-users"></i> Maintenance Details
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'fault-claim' }"
                                v-if="checkForSubmenu('fault-claim')">
                                <i class="fas fa-tools"></i> Fault Claim
                            </router-link>


                            <router-link class="nav-link text-capitalize d-flex justify-content-between"
                                :to="{ name: 'dock-request' }" v-if="checkForSubmenu('dock-request')">
                                <span> <i class="fas fa-warehouse"></i> Dock Requests</span>
                                <span class="badge badge-secondary" style="width: 25px; padding: 6px;">
                                    {{ pendingDockCount }}
                                </span>
                            </router-link>
                        </li>
                         <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'maintenance-due-details' }"
                                v-if="checkForSubmenu('dues')">
                                <i class="fas fa-users"></i> dock time
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Rereshment Panel -->
                <li class="dropdown" v-if="checkPermission('refreshment')">
                    <a href="#" class="menu-toggle nav-link has-dropdown">
                        <i class="fas fa-sitemap"></i>
                        <span>
                            Refreshment
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'hotels' }"
                                v-if="checkForSubmenu('hotels')">
                                <i class="fas fa-users"></i> Hotels
                            </router-link>
                        </li>
                    </ul>
                    <ul class="dropdown-menu">
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'foodOrder' }"
                                v-if="checkForSubmenu('order')">
                                <i class="fas fa-users"></i> Food Order
                            </router-link>
                        </li>
                    </ul>
                </li>
                <!-- Acoounts Panel  -->
                <li class="dropdown" v-if="checkPermission('accounts')">

                    <a href="#" class="menu-toggle nav-link has-dropdown">
                        <i class="fas fa-sitemap"></i>
                        <span>
                            Accounts
                        </span>
                    </a>
                    <ul class="dropdown-menu">
                        <li class="dropdown" v-if="checkForSubmenu('chart-of-accounts')">
                            <a href="#" class="has-dropdown">Add Ledger</a>
                            <ul class="dropdown-menu">
                                <li>
                                    <router-link class="nav-link text-capitalize" :to="{ name: 'account-groups' }">
                                        <i class="fas fa-street-view"></i> Tier 3/4
                                    </router-link>
                                    <router-link class="nav-link text-capitalize" :to="{ name: 'account-head' }">
                                        <i class="fas fa-street-view"></i> Ledger
                                    </router-link>
                                    <router-link class="nav-link text-capitalize" :to="{ name: 'account-head-bank' }">
                                        <i class="fas fa-street-view"></i> Bank-Ledger
                                    </router-link>
                                    <router-link class="nav-link text-capitalize" :to="{ name: 'account-head-cash' }">
                                        <i class="fas fa-street-view"></i> Cash-Ledger
                                    </router-link>
                                </li>
                            </ul>
                        </li>
                        <li class="dropdown">
                            <a href="#" class="has-dropdown"><i
                                    class="far fa-money-bill-alt"></i><span>Transaction</span></a>
                            <ul class="dropdown-menu">
                                <li>
                                    <router-link :to="{ name: 'account-transaction-bank-transactions' }"
                                        class="nav-link"><i class="far fa-dot-circle"></i><span>Bank
                                            Transaction</span></router-link>
                                </li>
                                <li>
                                    <router-link :to="{ name: 'account-transaction-cash-transactions' }"
                                        class="nav-link"><i class="far fa-dot-circle"></i><span>Cash
                                            Transaction</span></router-link>
                                </li>
                                <li>
                                    <router-link :to="{ name: 'account-transaction-journal-transactions' }"
                                        class="nav-link"><i class="far fa-dot-circle"></i><span>Journal
                                            Transaction</span></router-link>
                                </li>
                            </ul>
                        </li>
                        <li class="dropdown">
                            <a href="#" class="has-dropdown"><i class="far fa-file-alt"></i><span>Reports</span></a>
                            <ul class="dropdown-menu">
                                <li><router-link :to="{ name: 'account-report-finance' }" class="nav-link"><i
                                            class="far fa-dot-circle"></i><span>Finance</span></router-link>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </li>
                <!-- settings panel -->
                <li class="dropdown" v-if="checkPermission('settings')">

                    <a href="#" class="menu-toggle nav-link has-dropdown">
                        <i class="material-icons">settings</i>
                        <span>Setting</span>
                    </a>
                    <ul class="dropdown-menu">
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'ticketSettings' }"
                                v-if="checkForSubmenu('tickets')">
                                <i class="fas fa-users"></i> Ticket Format
                            </router-link>
                        </li>
                        <li>
                            <router-link class="nav-link text-capitalize" :to="{ name: 'activityLog' }"
                                v-if="checkForSubmenu('ActivityLog')">
                                <i class="fas fa-users"></i> Activity Log
                            </router-link>
                        </li>
                    </ul>
                </li>
                <li class="sidebar-menu-blank-space" aria-hidden="true">
                    <span></span>
                </li>
            </ul>
        </aside>
    </div>
</template>
<script>
import SidebarMenuSearch from "../../components/SidebarMenuSearch.vue";
import { canAccessCallCenter } from "../../pages/callCenter/callCenter";
import { mobileScreens } from "../../pages/mobileApp/mobileApp";

export default {
    components: { SidebarMenuSearch },
    computed: {
        canAccessCallCenter() {
            return this.callCenterAccess ?? canAccessCallCenter(this.$store.state.permissions);
        },
        mobileAppScreens() {
            // Live grants include company activation and scope checks, including for older login sessions.
            return mobileScreens.filter(screen => this.mobileAppAccess?.[screen.permission] === true);
        },
    },
    data() {
        return {
            iconsClass: {
                users: "fa-users",
                profile: "fa-user-circle",
                roles: "fa-map-signs",
                company: "fa-building",
            },
            permissions: [],
            callCenterAccess: null,
            mobileAppAccess: null,
            mobileAppExpanded: String(this.$route?.name || '').startsWith('mobile-app'),
            terminalCancellationPendingCount: 0,
            pendingDockCount: 0, // 🚀 new
        }
    },
    created() {
        this.permissions = this.$store.state.permissions;
        this.refreshCallCenterAccess();
        this.refreshMobileAppAccess();
        if (this.checkForSubmenu('online-terminal-cancellation')) {
            this.getTerminalCancellationPendingCount();
        }
        this.getPendingDockCount(); // 🚀 call on load
    },
    mounted() {
        this.syncActiveMenu();
        this.$el.querySelector('.sidebar-menu')?.addEventListener('click', this.activateClickedMenu);
        window.addEventListener('terminal-cancellation-count-refresh', this.getTerminalCancellationPendingCount);
    },
    beforeUnmount() {
        this.$el.querySelector('.sidebar-menu')?.removeEventListener('click', this.activateClickedMenu);
        window.removeEventListener('terminal-cancellation-count-refresh', this.getTerminalCancellationPendingCount);
    },
    watch: {
        '$route.fullPath'() {
            this.mobileAppExpanded = String(this.$route.name || '').startsWith('mobile-app');
            this.syncActiveMenu();
            if (this.checkForSubmenu('online-terminal-cancellation')) {
                this.getTerminalCancellationPendingCount();
            }
        },
    },
    methods: {
        toggleMobileAppMenu() {
            this.mobileAppExpanded = !this.mobileAppExpanded;
        },
        async refreshMobileAppAccess() {
            try {
                const response = await this.callApi('get', 'mobile-app/options', null, {headers:{Accept:'application/json'},validateStatus:()=>true});
                this.mobileAppAccess = response?.status === 200 && response.data?.status === true ? response.data.data.permissions : {};
                this.syncActiveMenu();
            } catch (error) { this.mobileAppAccess = {}; }
        },
        async refreshCallCenterAccess() {
            try {
                // Fetch live access: the login permission snapshot may predate module activation.
                const response = await this.callApi('get', 'call-center/options', null, {
                    headers: { Accept: 'application/json' }, validateStatus: () => true,
                });
                this.callCenterAccess = response?.status === 200 && response.data?.data?.permissions?.view === true;
                this.syncActiveMenu();
            } catch (error) {
                this.callCenterAccess = false;
            }
        },
        activateClickedMenu(event) {
            const link = event.target.closest('a.nav-link[href]');
            const menu = this.$el.querySelector('.sidebar-menu');

            if (!link || !menu || !menu.contains(link) || link.getAttribute('href') === '#') return;

            menu.querySelectorAll('li.active').forEach((item) => item.classList.remove('active'));

            let item = link.closest('li');
            while (item && menu.contains(item)) {
                item.classList.add('active', 'opened');

                const submenu = Array.from(item.children).find((child) =>
                    child.matches && child.matches('ul.dropdown-menu')
                );
                if (submenu) submenu.style.display = 'block';

                const parentMenu = item.parentElement;
                item = parentMenu ? parentMenu.closest('li.dropdown') : null;
            }
        },
        syncActiveMenu() {
            this.$nextTick(() => {
                const menu = this.$el.querySelector('.sidebar-menu');
                if (!menu) return;

                menu.querySelectorAll('[data-route-active="true"]').forEach((item) => {
                    item.classList.remove('active', 'opened');
                    delete item.dataset.routeActive;

                    const submenu = Array.from(item.children).find((child) =>
                        child.matches && child.matches('ul.dropdown-menu')
                    );
                    if (submenu) submenu.style.display = '';
                });

                const activeLink = menu.querySelector('a.router-link-exact-active');
                if (!activeLink) return;

                let item = activeLink.closest('li');
                while (item && menu.contains(item)) {
                    item.classList.add('active', 'opened');
                    item.dataset.routeActive = 'true';

                    const submenu = Array.from(item.children).find((child) =>
                        child.matches && child.matches('ul.dropdown-menu')
                    );
                    if (submenu) submenu.style.display = 'block';

                    const parentMenu = item.parentElement;
                    item = parentMenu ? parentMenu.closest('li.dropdown') : null;
                }
            });
        },
        // main menu
        checkPermission(name) {
            let permissions = this.permissions;
            let module = permissions.find(obj => obj.name === name);
            return module ? module.allow : false;
        },
        // Sub menu
        checkForSubmenu(moduleName) {
            let permissions = this.permissions;
            let valid = false;
            for (let i = 0; i < permissions.length; i++) {
                if (permissions[i].allow === false) continue;
                permissions[i].childs.forEach(subMenuItem => {
                    if (subMenuItem.name === moduleName) {
                        valid = subMenuItem.allow;
                        return;
                    }
                });
            }
            return valid;
        },
        canViewBookingDiscountReports() {
            const reports = (this.permissions || []).find(module => module.name === 'reports');
            const hasNewPermission = (reports?.childs || []).some(child => child.name === 'booking-discount-reports');
            return this.checkForSubmenu(hasNewPermission ? 'booking-discount-reports' : 'close-trip');
        },
       
       async getTerminalCancellationPendingCount() {
    // Booking users can submit requests without access to the approval screen.
    // The refresh event must not call its protected endpoint for those users.
    if (!this.checkForSubmenu('online-terminal-cancellation')) {
        this.terminalCancellationPendingCount = 0;
        return;
    }
    try {
        const res = await this.callApi('post', 'online-terminals/cancellations/pending-count');
        this.terminalCancellationPendingCount = Number(res.data.pending_count || 0);
    } catch (err) {
        this.terminalCancellationPendingCount = 0;
    }
},

       async getPendingDockCount() {
    try {
        const res = await this.callApi('get', 'fleet/dock-requests/pending-count'); // ✅ use GET not POST
        this.pendingDockCount = res.data.pending_count;
    } catch (err) {
        console.error("Error fetching dock requests count:", err);
    }
}

    }
};
</script>

<style scoped>
.main-sidebar .sidebar-menu li a.ma-menu-toggle > span {
    flex: 1 1 auto;
    min-width: 0;
    width: auto;
}
.main-sidebar .sidebar-menu li a.ma-menu-toggle .ma-menu-indicator {
    flex: 0 0 14px;
    width: 14px;
    margin: 0 0 0 8px;
    font-size: 12px;
}
/* Keep route highlighting and legacy menu scripts from reopening a collapsed group. */
.ma-mobile-menu.ma-menu-collapsed > .dropdown-menu {
    display: none !important;
}
.ma-mobile-menu:not(.ma-menu-collapsed) > .dropdown-menu {
    display: block !important;
}
.sidebar-mini .main-sidebar .sidebar-menu li a.ma-menu-toggle .ma-menu-indicator {
    display: none;
}

.main-sidebar .sidebar-menu li a.ticketing-menu-link {
    padding-right: 40px;
}

.sidebar-mini .main-sidebar .sidebar-menu li a.ticketing-menu-link {
    padding: 0;
}

.main-sidebar .sidebar-menu li a .ticketing-menu-label,
.main-sidebar .sidebar-menu li a .terminal-cancellation-label {
    flex: 1 1 auto;
    min-width: 0;
    width: auto;
    margin-top: 0;
    white-space: nowrap;
}

.main-sidebar .sidebar-menu li a.terminal-cancellation-link {
    padding-left: 42px;
    padding-right: 12px;
    font-size: 13px;
    letter-spacing: 0;
    flex-wrap: nowrap;
}

.main-sidebar .sidebar-menu li a.terminal-cancellation-link i {
    flex: 0 0 14px;
    width: 14px;
    margin-right: 6px;
}

.main-sidebar .sidebar-menu li a .terminal-cancellation-label {
    overflow: hidden;
    text-overflow: ellipsis;
}

.main-sidebar .sidebar-menu li a .terminal-cancellation-count {
    flex: 0 0 auto;
    width: auto;
    min-width: 25px;
    height: 25px;
    margin: 0 0 0 6px;
    padding: 0 5px;
    line-height: 25px;
    border-radius: 999px;
    text-align: center;
    color: #fff;
}

.sidebar-menu {
    padding-bottom: 170px !important;
}

.sidebar-menu-blank-space {
    display: block !important;
    height: 150px;
    min-height: 150px;
    pointer-events: none;
}

.sidebar-menu-blank-space > span {
    display: block;
    height: 100%;
}

</style>
