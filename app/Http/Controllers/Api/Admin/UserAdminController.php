<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserAdminController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            User::query()->orderBy('name')->get(['id', 'name', 'email', 'role', 'created_at'])
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['nullable', Rule::in(['admin', 'editor', 'member'])],
        ]);
        $data['role'] = $data['role'] ?? 'editor';
        $user = User::create($data);

        return response()->json($user->only(['id', 'name', 'email', 'role', 'created_at']), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['nullable', Rule::in(['admin', 'editor', 'member'])],
        ]);

        $passwordChanged = ! empty($data['password']);
        if (! $passwordChanged) {
            unset($data['password']);
        }
        $emailChanged = isset($data['email']) && strtolower($data['email']) !== strtolower($user->email);
        $roleChanged = isset($data['role']) && $data['role'] !== $user->role;

        DB::transaction(function () use ($user, $data, $passwordChanged, $emailChanged, $roleChanged) {
            $user->fill($data);
            if ($emailChanged) {
                $user->email_verified_at = null;
                $user->provider = null;
                $user->provider_id = null;
            }
            if ($passwordChanged || $emailChanged || $roleChanged) {
                $user->remember_token = Str::random(60);
            }
            $user->save();

            if ($passwordChanged || $emailChanged || $roleChanged) {
                $user->tokens()->delete();
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
            }
        });

        return response()->json($user->fresh()->only(['id', 'name', 'email', 'role', 'created_at']));
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($request->user()?->id === $user->id) {
            return response()->json(['message' => 'Tidak bisa menghapus akun sendiri.'], 422);
        }

        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            $user->delete();
        });

        return response()->json(['message' => 'Pengguna dihapus']);
    }
}
