<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Controllers\{
    DashboardController,
    RouteController,
    VehicleController,
    StaffController,
    StudentController,
    StaffAssignmentController,
    GuardianController,
    AuthorizedPickupController,
    HolidayController,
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
    OnlinePaymentController,
    PaymentController,
    DuesController,
    RouteChangeRequestController,
    NoticeController,
    RefundController,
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
Route::middleware(['auth', EnsureAccountActive::class])->group(function () {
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

    // F5: guardian linking (admin) and authorised pickups (guardian nominates, admin approves)
    Route::middleware('role:admin')->group(function () {
        Route::get('guardians', [GuardianController::class, 'index'])->name('guardians.index');
        Route::get('guardians/create', [GuardianController::class, 'create'])->name('guardians.create');
        Route::post('guardians', [GuardianController::class, 'store'])->name('guardians.store');
        Route::get('guardians/{guardian}/edit', [GuardianController::class, 'edit'])->name('guardians.edit');
        Route::put('guardians/{guardian}/students', [GuardianController::class, 'updateStudents'])->name('guardians.students.update');
        Route::post('pickups/{pickup}/approve', [AuthorizedPickupController::class, 'approve'])->name('pickups.approve');
        Route::post('pickups/{pickup}/reject', [AuthorizedPickupController::class, 'reject'])->name('pickups.reject');
    });
    Route::middleware('role:guardian')->group(function () {
        Route::get('pickups/create', [AuthorizedPickupController::class, 'create'])->name('pickups.create');
        Route::post('pickups', [AuthorizedPickupController::class, 'store'])->name('pickups.store');
        Route::delete('pickups/{pickup}', [AuthorizedPickupController::class, 'destroy'])->name('pickups.destroy');
    });
    Route::middleware('role:admin,guardian')->group(function () {
        Route::get('pickups', [AuthorizedPickupController::class, 'index'])->name('pickups.index');
    });
    Route::get('pickups/{pickup}/photo', [AuthorizedPickupController::class, 'photo'])
        ->middleware('role:admin,guardian,attendant')->name('pickups.photo');

    // R2-R4: Trips, Checklists, Live Tracking & Alerts
    Route::resource('trips', TripController::class)->only(['index', 'show']);
    Route::post('trips/{trip}/start', [TripController::class, 'start'])->name('trips.start');
    Route::post('trips/{trip}/complete', [TripController::class, 'complete'])->name('trips.complete');
    Route::post('trips/{trip}/attendant', [TripController::class, 'assignAttendant'])->middleware('role:dispatcher')->name('trips.attendant');
    Route::resource('trips.checklist', TripChecklistController::class)->only(['index', 'store']);
    // F8 live location: drivers send a fix every 10 s, maps poll the live feed every 10 s.
    Route::get('track', [LocationController::class, 'track'])->name('track.index');
    Route::get('trips/{trip}/drive', [LocationController::class, 'drive'])->name('trips.drive');
    Route::get('trips/{trip}/live', [LocationController::class, 'live'])->middleware('throttle:60,1')->name('trips.live');
    Route::post('trips/{trip}/location', [LocationController::class, 'store'])->middleware('throttle:30,1')->name('trips.location.store');
    Route::post('trip-stops/{tripStop}/arrive', [TripStopController::class, 'markArrived'])->name('trip-stops.arrive');
    Route::patch('trip-stops/{tripStop}/arrival', [TripStopController::class, 'updateArrival'])->name('trip-stops.arrival.update');
    Route::resource('alerts', AlertController::class)->only(['index']);

    Route::middleware('role:admin,dispatcher')->group(function () {
        Route::post('trips/generate', [TripController::class, 'generate'])->name('trips.generate');
        Route::get('holidays', [HolidayController::class, 'index'])->name('holidays.index');
        Route::post('holidays', [HolidayController::class, 'store'])->name('holidays.store');
        Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');
        Route::post('alerts/check-delays', [AlertController::class, 'checkDelays'])->name('alerts.check');
        Route::post('alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge'])->name('alerts.acknowledge');
        Route::post('alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');
    });

    // R5: Child Safety, Boarding & Handover
    // F12: guardians report absences; dispatchers only read them.
    Route::get('absences', [AbsenceRequestController::class, 'index'])->middleware('role:guardian,dispatcher')->name('absences.index');
    Route::middleware('role:guardian')->group(function () {
        Route::post('absences', [AbsenceRequestController::class, 'store'])->name('absences.store');
        Route::post('absences/{absence}/cancel', [AbsenceRequestController::class, 'cancel'])->name('absences.cancel');
    });
    Route::middleware('role:attendant,dispatcher')->group(function () {
        Route::get('trips/{trip}/arrival', [TripController::class, 'arrival'])->name('trips.arrival');
        // F11: the trip's assigned attendant marks; a dispatcher only undoes a wrong "boarded".
        Route::get('boarding', [BoardingController::class, 'index'])->name('boarding.index');
        Route::post('boarding/trip-stops/{tripStop}/students/{student}', [BoardingController::class, 'store'])->name('boarding.mark');
        Route::get('handover', [HandoverController::class, 'index'])->name('handover.index');
        Route::post('handover/{boardingEvent}/verify', [HandoverController::class, 'verify'])->name('handover.verify');
        Route::post('handover/{boardingEvent}/unattended', [HandoverController::class, 'markUnattended'])->name('handover.unattended');
        Route::post('handover/{boardingEvent}/note', [HandoverController::class, 'note'])->middleware('role:dispatcher')->name('handover.note');
        Route::post('handover/trips/{trip}/students/{student}/board', [HandoverController::class, 'markBoarded'])->name('handover.board');
        Route::post('handover/students/{student}/unlock', [HandoverController::class, 'unlock'])->middleware('role:dispatcher')->name('handover.unlock');
    });
    Route::get('handover/pin', [HandoverController::class, 'pin'])->middleware('role:guardian')->name('handover.pin');

    // R6: Incidents (F16: Driver, Attendant, Dispatcher report & view; Dispatcher transitions status)
    Route::middleware('role:driver,attendant,dispatcher')->group(function () {
        Route::resource('incidents', IncidentController::class)->only(['index', 'create', 'store', 'show']);
        Route::get('incidents/{incident}/photo', [IncidentController::class, 'photo'])->name('incidents.photo');
        Route::middleware('role:dispatcher')->group(function () {
            Route::post('incidents/{incident}/in-progress', [IncidentController::class, 'markInProgress'])->name('incidents.in-progress');
            Route::post('incidents/{incident}/resolve', [IncidentController::class, 'resolve'])->name('incidents.resolve');
        });
    });

    // R7: Billing & Dues
    Route::resource('invoices', InvoiceController::class)->only(['index', 'store', 'show']);
    Route::resource('payments', PaymentController::class)->only(['store']);
    Route::post('payments/{payment}/void', [PaymentController::class, 'void'])->name('payments.void');

    // Guardians paying online (bKash, Nagad, card).
    Route::middleware(['role:guardian', 'throttle:20,1'])->group(function () {
        Route::post('invoices/{invoice}/pay', [OnlinePaymentController::class, 'store'])->name('invoices.pay');
        Route::get('payment-attempts/{attempt}', [OnlinePaymentController::class, 'show'])->name('payment-attempts.show');
        Route::post('payment-attempts/{attempt}/confirm', [OnlinePaymentController::class, 'confirm'])->name('payment-attempts.confirm');
        Route::post('payment-attempts/{attempt}/resend', [OnlinePaymentController::class, 'resend'])->name('payment-attempts.resend');
    });
    // Online payments the system could not return by itself: the admin refunds them and records the evidence.
    Route::middleware('role:admin')->group(function () {
        Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
        Route::post('refunds/{attempt}/retry', [RefundController::class, 'retry'])->name('refunds.retry');
        Route::post('refunds/{attempt}/mark-refunded', [RefundController::class, 'markRefunded'])->name('refunds.mark-refunded');
    });
    Route::get('dues', [DuesController::class, 'index'])->name('dues.index');
    Route::post('dues/enforce', [DuesController::class, 'enforce'])->middleware('role:admin')->name('dues.enforce');

    // R8: Communication
    // F19: guardians request a route or stop change, the dispatcher decides.
    Route::get('route-changes', [RouteChangeRequestController::class, 'index'])->middleware('role:guardian,dispatcher')->name('route-changes.index');
    Route::post('route-changes', [RouteChangeRequestController::class, 'store'])->middleware('role:guardian')->name('route-changes.store');
    Route::middleware('role:dispatcher')->group(function () {
        Route::post('route-changes/{routeChange}/approve', [RouteChangeRequestController::class, 'approve'])->name('route-changes.approve');
        Route::post('route-changes/{routeChange}/reject', [RouteChangeRequestController::class, 'reject'])->name('route-changes.reject');
    });
    // F20: admin and dispatcher publish notices; they and guardians read them.
    Route::middleware('role:admin,dispatcher')->group(function () {
        Route::get('notices/create', [NoticeController::class, 'create'])->name('notices.create');
        Route::post('notices', [NoticeController::class, 'store'])->middleware('throttle:20,1')->name('notices.store');
    });
    Route::get('notices', [NoticeController::class, 'index'])->middleware('role:admin,dispatcher,guardian')->name('notices.index');
    // Alerts from notices, boarding, delays, handover, dues and route changes. Every signed-in user reads their own.
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
});

Route::get('/hello', function () {
    return 'Hello, World!';
});
