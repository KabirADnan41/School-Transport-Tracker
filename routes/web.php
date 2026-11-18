<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\{
    DashboardController,
    RouteController,
    VehicleController,
    StaffController,
    StudentController,
    StaffAssignmentController,
    GuardianController,
    AuthorizedPickupController,
    TripController,
    TripChecklistController,
    LocationController,
    TripStopController,
    AlertController,
    BoardingController,
    AbsenceRequestController,
    HandoverController,
    IncidentController,
    InvoiceController,
    PaymentController,
    DuesController,
    RouteChangeRequestController,
    NoticeController,
    NotificationController
};

// Authentication
Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');
});

Route::post('logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::redirect('/', '/dashboard');

// Everything below requires a signed-in user. Restrict a group to specific roles
// with ->middleware('role:admin,dispatcher').
Route::middleware('auth')->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // F1 & F2: Route, Stop & Fleet Management (Admin, Dispatcher)
    Route::middleware('role:admin,dispatcher')->group(function () {
        Route::resource('routes', RouteController::class);
        Route::post('routes/{route}/stops', [RouteController::class, 'addStop'])->name('routes.stops.add');
        Route::put('routes/{route}/stops/{routeStop}', [RouteController::class, 'updateStop'])->name('routes.stops.update');
        Route::delete('routes/{route}/stops/{routeStop}', [RouteController::class, 'removeStop'])->name('routes.stops.remove');
        Route::post('routes/{route}/stops/{routeStop}/move/{direction}', [RouteController::class, 'moveStop'])->name('routes.stops.move');
        Route::post('stops', [RouteController::class, 'storeStop'])->name('stops.store');
        Route::delete('stops/{stop}', [RouteController::class, 'destroyStop'])->name('stops.destroy');

        Route::resource('vehicles', VehicleController::class);
    });

    // F3 & F4: Staff assignment, Student enrollment & seat allocation (Admin, Dispatcher)
    Route::middleware('role:admin,dispatcher')->group(function () {
        Route::resource('staff', StaffController::class)->except('show');
        Route::resource('assignments', StaffAssignmentController::class)->except(['index', 'show']);
        Route::resource('students', StudentController::class)->except('show');
    });

    // Other Transport Setup
    Route::resource('guardians', GuardianController::class);
    Route::resource('pickups', AuthorizedPickupController::class);

    // R2-R4: Trips, Checklists, Live Tracking & Alerts
    Route::resource('trips', TripController::class)->only(['index', 'show']);
    Route::post('trips/{trip}/start', [TripController::class, 'start'])->name('trips.start');
    Route::post('trips/{trip}/complete', [TripController::class, 'complete'])->name('trips.complete');
    Route::resource('trips.checklist', TripChecklistController::class);
    Route::post('trips/{trip}/location', [LocationController::class, 'store'])->name('trips.location.store');
    Route::post('trip-stops/{tripStop}/arrive', [TripStopController::class, 'markArrived'])->name('trip-stops.arrive');
    Route::resource('alerts', AlertController::class)->only(['index']);

    Route::middleware('role:admin,dispatcher')->group(function () {
        Route::post('trips/generate', [TripController::class, 'generate'])->name('trips.generate');
        Route::post('alerts/check-delays', [AlertController::class, 'checkDelays'])->name('alerts.check');
        Route::post('alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge'])->name('alerts.acknowledge');
        Route::post('alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');
    });

    // R5: Child Safety, Boarding & Handover
    Route::resource('boarding', BoardingController::class);
    Route::resource('absences', AbsenceRequestController::class);
    Route::post('handover/{boardingEvent}/verify', [HandoverController::class, 'verify'])->name('handover.verify');
    Route::post('handover/{boardingEvent}/unattended', [HandoverController::class, 'markUnattended'])->name('handover.unattended');

    // R6: Incidents
    Route::resource('incidents', IncidentController::class);

    // R7: Billing & Dues
    Route::resource('invoices', InvoiceController::class)->only(['index', 'store', 'show']);
    Route::resource('payments', PaymentController::class)->only(['store']);
    Route::get('dues', [DuesController::class, 'index'])->name('dues.index');
    Route::post('dues/enforce', [DuesController::class, 'enforce'])->middleware('role:admin')->name('dues.enforce');

    // R8: Communication
    Route::resource('route-changes', RouteChangeRequestController::class);
    Route::resource('notices', NoticeController::class);
    Route::resource('notifications', NotificationController::class);
});

Route::get('/hello', function () {
    return 'Hello, World!';
});
