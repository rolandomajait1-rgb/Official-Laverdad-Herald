<?php

namespace App\Http\Controllers;

use App\Models\TeamMember;
use Illuminate\Http\Request;

class TeamMemberController extends Controller
{
    public function index()
    {
        return TeamMember::all();
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'id' => 'sometimes|integer|exists:team_members,id',
            'name' => 'required|string|max:255',
            'role' => 'required|string|max:255',
            'image' => 'nullable|string|max:2048',
        ]);

        $member = TeamMember::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            [
                'name' => $validated['name'],
                'role' => $validated['role'],
                'image' => $validated['image'] ?? null,
            ]
        );

        return response()->json($member);
    }
}
