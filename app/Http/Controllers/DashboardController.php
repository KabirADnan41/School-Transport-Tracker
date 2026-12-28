<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Quick links shown on each role's landing page: [route name, label, description].
     */
    private const LINKS = [
        User::ROLE_ADMIN => [
            ['routes.index', 'Routes & Stops', 'Configure routes, stop order and monthly fees'],
            ['vehicles.index', 'Vehicles', 'Fleet, capacity and fitness certificates'],
            ['staff.index', 'Staff', 'Drivers, attendants and crew assignments'],
            ['students.index', 'Students', 'Enrolment and stop allocation'],
            ['guardians.index', 'Guardians', 'Link guardians to their children'],
            ['pickups.index', 'Authorised Pickups', 'Approve people guardians nominate to collect children'],
            ['trips.index', 'Trips', 'Daily trip schedule and delays'],
            ['holidays.index', 'Holidays', 'Days when no trips are generated'],
            ['alerts.index', 'Alerts', 'Delay alerts and their likely causes'],
            ['invoices.index', 'Invoices', 'Monthly transport fee billing'],
            ['dues.index', 'Dues', 'Overdue accounts and suspensions'],
            ['refunds.index', 'Refunds', 'Online payments waiting to be returned'],
            ['notices.index', 'Notices', 'Broadcast notices to guardians'],
            ['notifications.index', 'Notifications', 'Your alerts and messages'],
        ],
        User::ROLE_DISPATCHER => [
            ['trips.index', 'Trips', "Today's trips and live status"],
            ['routes.index', 'Routes & Stops', 'Configure routes, stop order and monthly fees'],
            ['vehicles.index', 'Vehicles', 'Fleet, capacity and fitness certificates'],
            ['staff.index', 'Staff', 'Drivers, attendants and crew assignments'],
            ['students.index', 'Students', 'Enrolment and stop allocation'],
            ['holidays.index', 'Holidays', 'Days when no trips are generated'],
            ['alerts.index', 'Alerts', 'Delays and head-count mismatches'],
            ['handover.index', 'Handover & Drop Exceptions', 'Monitor unattended drop cases and record final handovers'],
            ['incidents.index', 'Incidents', 'Reported incidents and resolutions'],
            ['route-changes.index', 'Route Changes', 'Review guardian route-change requests'],
            ['absences.index', 'Absences', 'Planned student absences'],
            ['notices.index', 'Notices', 'Broadcast notices to guardians'],
            ['notifications.index', 'Notifications', 'Your alerts and messages'],
        ],
        User::ROLE_DRIVER => [
            ['trips.index', 'My Trips', 'Pre-trip checklist, start trip and share location'],
            ['incidents.index', 'Incidents', 'Report an incident on the road'],
            ['notifications.index', 'Notifications', 'Messages from dispatch'],
        ],
        User::ROLE_ATTENDANT => [
            ['trips.index', 'My Trips', 'Stops and arrivals for your shift'],
            ['boarding.index', 'Boarding', 'Mark students boarded and verify handovers'],
            ['handover.index', 'Handover & Drop Exceptions', 'Verify drop-offs or mark no one at stop'],
            ['incidents.index', 'Incidents', 'Report an incident'],
            ['notifications.index', 'Notifications', 'Messages from dispatch'],
        ],
        User::ROLE_GUARDIAN => [
            ['track.index', 'Track Bus', "See your child's bus live, stops away and expected time"],
            ['absences.index', 'Absences', 'Tell us when your child will not ride'],
            ['pickups.index', 'Authorised Pickups', 'People allowed to receive your child'],
            ['handover.pin', 'Handover PIN', "Today's code to release your child to you"],
            ['route-changes.index', 'Route Change', 'Request a new route or stop'],
            ['invoices.index', 'Fees', 'Invoices and payments'],
            ['notices.index', 'Notices', 'Announcements from your provider'],
            ['notifications.index', 'Notifications', 'Alerts about your child and the bus'],
        ],
    ];

    public function __invoke(Request $request): View
    {
        $user = $request->user();

        return view('dashboard', [
            'user' => $user,
            'links' => self::LINKS[$user->role] ?? [],
        ]);
    }
}
