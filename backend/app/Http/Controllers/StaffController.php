<?php

namespace App\Http\Controllers;

use App\Models\Log;
use App\Models\Staff;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StaffController extends Controller
{
    public function __construct(private AuthService $authService)
    {
    }

    public function index(Request $request)
    {
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        return response()->json(Staff::with('user:id,name,email,email_verified_at')
            ->latest()
            ->paginate($perPage));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|in:admin,moderator',
        ]);

        $user = $this->authService->createUserWithVerification([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
        ], $validated['role']);

        $staff = Staff::create([
            'user_id' => $user->id,
            'role' => $validated['role'],
        ]);

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'created',
            'model_type' => 'Staff',
            'model_id' => $staff->id,
            'new_values' => ['name' => $user->name, 'email' => $user->email, 'role' => $staff->role],
        ]);

        return response()->json($staff->load('user:id,name,email,email_verified_at'), 201);
    }

    public function show(Staff $staff)
    {
        return response()->json($staff->load('user:id,name,email,email_verified_at'));
    }

    public function update(Request $request, Staff $staff)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,'.$staff->user_id,
            'role' => 'required|in:admin,moderator',
        ]);

        $user = $staff->user;
        $roleChanged = $user->role !== $validated['role'];
        $emailChanged = $user->email !== $validated['email'];
        $oldValues = [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $staff->role,
        ];

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'email_verified_at' => $emailChanged ? null : $user->email_verified_at,
        ]);
        $staff->update(['role' => $validated['role']]);

        if ($emailChanged || $roleChanged) {
            $user->tokens()->delete();
        }
        if ($emailChanged) {
            $this->authService->resendVerification($user->email);
        }

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'updated',
            'model_type' => 'Staff',
            'model_id' => $staff->id,
            'old_values' => $oldValues,
            'new_values' => ['name' => $user->name, 'email' => $user->email, 'role' => $staff->role],
        ]);

        return response()->json($staff->load('user:id,name,email,email_verified_at'));
    }

    public function destroy(Staff $staff)
    {
        $user = $staff->user;
        $oldValues = [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $staff->role,
        ];

        Log::create([
            'user_id' => Auth::id(),
            'action' => 'deleted',
            'model_type' => 'Staff',
            'model_id' => $staff->id,
            'old_values' => $oldValues,
        ]);

        $user->tokens()->delete();
        $user->delete();

        return response()->noContent();
    }
}
