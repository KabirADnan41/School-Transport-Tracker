<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\{
    RouteController,
    VehicleController,
    StaffController,
    StudentController,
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

Route::get('/', function () {
    return view('layouts.app');
});

// R1: Transport Setup
Route::resource('routes', RouteController::class);
Route::resource('vehicles', VehicleController::class);
Route::resource('staff', StaffController::class);
Route::resource('students', StudentController::class);
Route::resource('guardians', GuardianController::class);
Route::resource('pickups', AuthorizedPickupController::class);

// R2-R4: Trips, Checklists, Live Tracking & Alerts
Route::resource('trips', TripController::class);
Route::post('trips/generate', [TripController::class, 'generate'])->name('trips.generate');
Route::resource('trips.checklist', TripChecklistController::class);
Route::post('trips/{trip}/location', [LocationController::class, 'store'])->name('trips.location.store');
Route::post('trip-stops/{tripStop}/arrive', [TripStopController::class, 'markArrived'])->name('trip-stops.arrive');
Route::resource('alerts', AlertController::class);

// R5: Child Safety, Boarding & Handover
Route::resource('boarding', BoardingController::class);
Route::resource('absences', AbsenceRequestController::class);
Route::post('handover/{boardingEvent}/verify', [HandoverController::class, 'verify'])->name('handover.verify');
Route::post('handover/{boardingEvent}/unattended', [HandoverController::class, 'markUnattended'])->name('handover.unattended');

// R6: Incidents
Route::resource('incidents', IncidentController::class);

// R7: Billing & Dues
Route::resource('invoices', InvoiceController::class);
Route::resource('payments', PaymentController::class);
Route::get('dues', [DuesController::class, 'index'])->name('dues.index');

// R8: Communication
Route::resource('route-changes', RouteChangeRequestController::class);
Route::resource('notices', NoticeController::class);
Route::resource('notifications', NotificationController::class);
