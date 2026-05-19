<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EventController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Event::query()->with('user:id,name,email')->latest()->paginate(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'event_name' => ['required', 'string', 'max:255'],
            'locations' => ['required', 'string', 'max:255'],
            'guest_count' => ['required', 'integer', 'min:0'],
        ]);

        $event = Event::query()->create($validated);

        return response()->json([
            'data' => $event->load('user:id,name,email'),
        ], 201);
    }

    public function show(Event $event): JsonResponse
    {
        return response()->json([
            'data' => $event->load('user:id,name,email'),
        ]);
    }

    public function update(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'required', 'integer', Rule::exists('users', 'id')],
            'event_name' => ['sometimes', 'required', 'string', 'max:255'],
            'locations' => ['sometimes', 'required', 'string', 'max:255'],
            'guest_count' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);

        $event->update($validated);

        return response()->json([
            'data' => $event->refresh()->load('user:id,name,email'),
        ]);
    }

    public function destroy(Event $event): JsonResponse
    {
        $event->delete();

        return response()->json(status: 204);
    }
}
