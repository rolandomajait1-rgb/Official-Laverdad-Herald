<?php

namespace App\Http\Controllers;

use App\Models\Log;
use App\Models\Staff;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class UserController extends Controller
{
    public function __construct(private AuthService $authService)
    {
    }

    public function getCurrentUser(Request $request)
    {
        return response()->json($request->user());
    }

    public function checkAdminAccess(Request $request)
    {
        return response()->json([
            'authorized' => true,
            'user' => $request->user()->only(['id', 'name', 'email', 'role']),
        ]);
    }

    public function index(Request $request)
    {
        return response()->json(User::query()
            ->select(['id', 'name', 'email', 'email_verified_at', 'role', 'created_at', 'updated_at'])
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 100)));
    }

    public function create()
    {
        return view('users.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:254|unique:users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|in:admin,moderator,editor,author,subscriber',
        ]);

        $user = $this->authService->createUserWithVerification($validated, $validated['role']);
        $this->syncStaffRole($user);

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'created',
            'model_type' => 'User',
            'model_id' => $user->id,
            'new_values' => $user->toArray(),
        ]);

        return response()->json($user->only(['id', 'name', 'email', 'email_verified_at', 'role']), 201);
    }

    public function show(User $user)
    {
        return response()->json($user->only(['id', 'name', 'email', 'email_verified_at', 'role', 'created_at', 'updated_at']));
    }

    public function edit(User $user)
    {
        return view('users.edit', compact('user'));
    }

    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,'.$user->id,
            'role' => 'required|in:admin,moderator,editor,author,subscriber',
        ]);

        $oldValues = $user->toArray();

        $emailChanged = $user->email !== $validated['email'];
        $roleChanged = $user->role !== $validated['role'];
        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'email_verified_at' => $emailChanged ? null : $user->email_verified_at,
        ]);
        $this->syncStaffRole($user);
        if ($emailChanged || $roleChanged) {
            $user->tokens()->delete();
        }
        if ($emailChanged) {
            $this->authService->resendVerification($user->email);
        }

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'updated',
            'model_type' => 'User',
            'model_id' => $user->id,
            'old_values' => $oldValues,
            'new_values' => $user->toArray(),
        ]);

        return response()->json($user->only(['id', 'name', 'email', 'email_verified_at', 'role', 'created_at', 'updated_at']));
    }

    public function destroy(User $user)
    {
        $oldValues = $user->toArray();

        $user->tokens()->delete();
        $user->delete();

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'deleted',
            'model_type' => 'User',
            'model_id' => $user->id,
            'old_values' => $oldValues,
        ]);

        return response()->noContent();
    }

    public function getModerators()
    {
        $moderators = User::where('role', User::ROLE_MODERATOR)
            ->select(['id', 'name', 'email', 'created_at'])
            ->get();

        return response()->json($moderators);
    }

    public function addModerator(Request $request)
    {
        $request->validate([
            'email' => 'required|email|max:254',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user) {
            $user = $this->authService->createUserWithVerification([
                'name' => explode('@', $request->email)[0],
                'email' => $request->email,
                'password' => Str::password(32),
            ], User::ROLE_MODERATOR);
            $this->syncStaffRole($user);
            $this->authService->initiatePasswordReset($user->email);

            Log::create([
                'user_id' => Auth::id(),
                'action' => 'created',
                'model_type' => 'User',
                'model_id' => $user->id,
                'new_values' => $user->toArray(),
            ]);

            return response()->json([
                'message' => 'Moderator invitation sent. The user must verify their email and set a password from the reset link.',
            ], 201);
        }

        if ($user->isAdmin()) {
            return response()->json(['message' => 'An administrator cannot be changed to moderator here'], 409);
        }

        if ($user->role === 'moderator') {
            return response()->json(['message' => 'User is already a moderator'], 409);
        }

        $oldValues = $user->toArray();
        $user->update(['role' => 'moderator']);
        $this->syncStaffRole($user);
        if (! $user->hasVerifiedEmail()) {
            $this->authService->resendVerification($user->email);
            $this->authService->initiatePasswordReset($user->email);
        }

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'updated',
            'model_type' => 'User',
            'model_id' => $user->id,
            'old_values' => $oldValues,
            'new_values' => $user->toArray(),
        ]);

        return response()->json(['message' => 'Moderator added successfully']);
    }

    public function removeModerator($id)
    {
        $user = User::findOrFail($id);

        if ($user->role !== 'moderator') {
            return response()->json(['message' => 'User is not a moderator'], 409);
        }

        $oldValues = $user->toArray();
        $restoredRole = $user->author()->exists() ? User::ROLE_AUTHOR : User::ROLE_USER;
        $user->update(['role' => $restoredRole]);
        Staff::where('user_id', $user->id)->delete();
        $user->tokens()->delete();

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'updated',
            'model_type' => 'User',
            'model_id' => $user->id,
            'old_values' => $oldValues,
            'new_values' => $user->toArray(),
        ]);

        return response()->json(['message' => 'Moderator removed successfully']);
    }

    private function syncStaffRole(User $user): void
    {
        if ($user->isAdmin() || $user->isModerator()) {
            Staff::updateOrCreate(
                ['user_id' => $user->id],
                ['role' => $user->role]
            );
            return;
        }

        Staff::where('user_id', $user->id)->delete();
    }
}
