<?php

namespace App\Http\Controllers;

use App\Models\Draft;
use App\Models\Log;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DraftController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Draft::with(['author.user:id,name']);

        if ($user->isAdmin() || $user->isModerator()) {
            // Staff can review all drafts.
        } elseif ($user->role === User::ROLE_AUTHOR && $user->author) {
            $query->where('author_id', $user->author->id);
        } else {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $perPage = min(max((int) $request->query('per_page', 10), 1), 100);

        return response()->json($query->latest()->paginate($perPage));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        $author = $request->user()->author;
        if ($request->user()->role !== User::ROLE_AUTHOR || ! $author) {
            return response()->json(['message' => 'An author profile is required to create drafts'], 403);
        }

        $draft = Draft::create([
            'title' => $validated['title'],
            'content' => $validated['content'],
            'author_id' => $author->id,
        ]);

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'created',
            'model_type' => 'Draft',
            'model_id' => $draft->id,
            'new_values' => $draft->toArray(),
        ]);

        return response()->json($draft->load(['author.user:id,name']), 201);
    }

    public function show(Draft $draft)
    {
        $this->authorizeDraft($draft);

        return response()->json($draft->load(['author.user:id,name']));
    }

    public function update(Request $request, Draft $draft)
    {
        $this->authorizeDraft($draft);
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        $oldValues = $draft->toArray();
        $draft->update($validated);

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'updated',
            'model_type' => 'Draft',
            'model_id' => $draft->id,
            'old_values' => $oldValues,
            'new_values' => $draft->toArray(),
        ]);

        return response()->json($draft->load(['author.user:id,name']));
    }

    public function destroy(Draft $draft)
    {
        $this->authorizeDraft($draft);
        $oldValues = $draft->toArray();
        $draft->delete();

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'deleted',
            'model_type' => 'Draft',
            'model_id' => $draft->id,
            'old_values' => $oldValues,
        ]);

        return response()->json(['message' => 'Draft deleted successfully']);
    }

    private function authorizeDraft(Draft $draft): void
    {
        $user = request()->user();
        $isStaff = $user->isAdmin() || $user->isModerator();
        $isOwner = $user->role === User::ROLE_AUTHOR
            && $user->author?->id === $draft->author_id;

        abort_unless($isStaff || $isOwner, 403);
    }
}
