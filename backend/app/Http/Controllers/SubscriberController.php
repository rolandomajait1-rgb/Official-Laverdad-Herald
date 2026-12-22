<?php

namespace App\Http\Controllers;

use App\Models\Log;
use App\Models\Subscriber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SubscriberController extends Controller
{
    public function index()
    {
        $subscribers = Subscriber::paginate(10);

        // Return JSON for API requests
        if (request()->wantsJson() || request()->is('api/*')) {
            return response()->json([
                'data' => $subscribers->items(),
                'meta' => [
                    'current_page' => $subscribers->currentPage(),
                    'per_page' => $subscribers->perPage(),
                    'total' => $subscribers->total(),
                    'last_page' => $subscribers->lastPage(),
                ],
            ]);
        }

        return view('subscribers.index', compact('subscribers'));
    }

    public function create()
    {
        return view('subscribers.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email|unique:subscribers',
            'name' => 'nullable|string|max:255',
        ]);

        $subscriber = Subscriber::create([
            'email' => $validated['email'],
            'name' => $validated['name'] ?? null,
            'status' => 'active',
            'subscribed_at' => now(),
        ]);

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'created',
            'model_type' => 'Subscriber',
            'model_id' => $subscriber->id,
            'new_values' => $subscriber->toArray(),
        ]);

        return response()->json($subscriber, 201);
    }

    public function show(Subscriber $subscriber)
    {
        return response()->json($subscriber);
    }

    public function edit(Subscriber $subscriber)
    {
        return view('subscribers.edit', compact('subscriber'));
    }

    public function update(Request $request, Subscriber $subscriber)
    {
        $validated = $request->validate([
            'email' => 'required|email|unique:subscribers,email,'.$subscriber->id,
            'name' => 'nullable|string|max:255',
            'status' => 'in:active,inactive,unsubscribed',
        ]);

        $oldValues = $subscriber->toArray();

        $subscriber->update($validated);

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'updated',
            'model_type' => 'Subscriber',
            'model_id' => $subscriber->id,
            'old_values' => $oldValues,
            'new_values' => $subscriber->toArray(),
        ]);

        return response()->json($subscriber);
    }

    public function destroy(Subscriber $subscriber)
    {
        $oldValues = $subscriber->toArray();

        $subscriber->delete();

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'deleted',
            'model_type' => 'Subscriber',
            'model_id' => $subscriber->id,
            'old_values' => $oldValues,
        ]);

        return response()->noContent();
    }

    // Public-facing: subscribe via homepage/footer
    public function publicStore(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'name' => 'nullable|string|max:255',
        ]);

        $subscriberService = app(\App\Services\SubscriberService::class);
        $result = $subscriberService->subscribe(
            $request->email,
            $request->name
        );

        if ($result['success']) {
            return back()->with('success', $result['message']);
        }

        return back()->withErrors(['email' => $result['message']]);
    }

    // Public unsubscribe endpoint
    public function unsubscribe(Request $request)
    {
        $token = $request->query('token');

        if (! $token) {
            return redirect(config('app.frontend_url').'/?error=invalid_token');
        }

        $subscriberService = app(\App\Services\SubscriberService::class);
        $result = $subscriberService->unsubscribe($token);

        if ($result['success']) {
            return redirect(config('app.frontend_url').'/?unsubscribed=1');
        }

        return redirect(config('app.frontend_url').'/?error=invalid_token');
    }

    // Admin: Send newsletter to all subscribers
    public function sendNewsletter(Request $request)
    {
        $request->validate([
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        $subscriberService = app(\App\Services\SubscriberService::class);
        $result = $subscriberService->sendNewsletter(
            $request->subject,
            $request->content
        );

        return response()->json([
            'message' => "Newsletter sent to {$result['sent']} subscribers",
            'statistics' => $result,
        ]);
    }
}
