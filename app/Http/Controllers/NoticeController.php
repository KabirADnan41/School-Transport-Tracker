<?php

namespace App\Http\Controllers;

use App\Models\Notice;
use App\Models\Route;
use App\Services\NoticeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SRS F20: admin and dispatcher post notices; they and guardians read them. Role limits are on the
 * routes; every list and route id is scoped to the signed-in user's provider.
 */
class NoticeController extends Controller
{
    public function index(Request $request): View
    {
        $this->providerId($request);

        return view('notices.index', [
            'notices' => Notice::query()->visibleTo($request->user())->with('route')->orderByDesc('id')->paginate(20),
        ]);
    }

    public function create(Request $request): View
    {
        return view('notices.create', [
            'routes' => Route::query()->where('provider_id', $this->providerId($request))->orderBy('name')->get(),
            // One per form shown: submitting the same form twice publishes it once.
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, NoticeService $notices): RedirectResponse
    {
        $providerId = $this->providerId($request);

        // A textarea submits CRLF, which would count each line break twice against the limit.
        if (is_string($request->input('body'))) {
            $request->merge(['body' => str_replace("\r\n", "\n", $request->input('body'))]);
        }

        $data = $request->validate([
            // "All routes" must be chosen explicitly: a blank or missing value never broadcasts.
            'route_id' => $request->input('route_id') === 'all'
                ? ['required']
                : ['bail', 'required', 'integer', Rule::exists('routes', 'id')->where('provider_id', $providerId)],
            'title' => ['required', 'string', 'max:150', 'regex:/^[^\p{Cc}\p{Zl}\p{Zp}]+\z/u'],
            'body' => ['required', 'string', 'max:2000'],
            'submission_token' => ['required', 'uuid'],
        ], [
            'route_id.required' => 'Choose a route, or all routes.',
            'title.regex' => 'The title must not contain line breaks or other control or invisible separator characters.',
        ]);

        $sent = $notices->publish(
            $request->user(),
            $data['route_id'] === 'all' ? null : (int) $data['route_id'],
            $data['title'],
            $data['body'],
            $data['submission_token'],
        );

        if ($sent === null) {
            return redirect()->route('notices.index')->with('status', 'This notice was already published. Nobody was notified a second time.');
        }

        return redirect()->route('notices.index')
            ->with('status', "Notice published. {$sent} ".str('guardian')->plural($sent).' notified.');
    }

    private function providerId(Request $request): int
    {
        $providerId = $request->user()->provider_id;
        abort_if($providerId === null, 403);

        return $providerId;
    }
}
