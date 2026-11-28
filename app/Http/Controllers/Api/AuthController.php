<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    use LogsActivity;

    public function login(Request $request)
    {
        $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $identifier = strtolower(trim($request->username));
        $user = User::where(str_contains($identifier, '@') ? 'email' : 'username', $identifier)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            // Audit failed sign-ins so administrators can spot brute-force or misuse.
            $this->logActivity(
                $request,
                'Failed login attempt',
                'User',
                (string) $user?->id,
                $user?->username ?? $identifier,
                $user
                    ? 'Incorrect password entered for an existing account.'
                    : 'Sign-in attempted with credentials that do not match any account.',
            );

            return response()->json(['message' => 'Incorrect username or password.'], 401);
        }

        if (! $user->is_active) {
            $this->logActivity(
                $request,
                'Failed login attempt',
                'User',
                (string) $user->id,
                $user->username,
                'Correct password entered, but the account is deactivated.',
            );

            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        $user->update(['last_login_at' => now()]);
        $token = $this->authenticate($request, $user);

        $this->logActivity($request, 'Logged in', 'User', (string) $user->id, $user->username, "Signed in as {$user->role}");

        $response = [
            'message' => 'Welcome back, '.explode(' ', $user->name)[0].'.',
            'user' => new UserResource($user),
        ];

        if ($token !== null) {
            $response['token'] = $token;
        }

        return response()->json($response);
    }

    public function signup(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'string', 'max:72', 'confirmed:confirmPassword', Password::defaults()],
        ]);

        $base = preg_replace('/[^a-z0-9._-]/', '', strtolower(explode('@', $data['email'])[0])) ?: 'user';
        $username = strlen($base) >= 3 ? substr($base, 0, 24) : 'usr-'.$base;
        $suffix = 1;
        while (User::where('username', $username)->exists()) {
            $suffix++;
            $username = substr($base, 0, 24).$suffix;
        }

        $user = User::create([
            'name' => trim($data['name']),
            'username' => $username,
            'email' => strtolower(trim($data['email'])),
            'role' => 'Viewer',
            'is_active' => true,
            'password' => $data['password'],
        ]);

        $token = $this->authenticate($request, $user);
        $this->logActivity($request, 'Signed up for an account', 'User', (string) $user->id, $user->username, 'Self-registered as Viewer');

        $response = [
            'message' => 'Your account was created with read-only (Viewer) access.',
            'user' => new UserResource($user),
        ];

        if ($token !== null) {
            $response['token'] = $token;
        }

        return response()->json($response, 201);
    }

    public function sendPasswordResetLink(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:120'],
        ]);

        PasswordBroker::sendResetLink([
            'email' => strtolower(trim($data['email'])),
        ]);

        return response()->json([
            'message' => 'If an account exists for that email, a password reset link has been sent.',
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:120'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'max:72', 'confirmed:confirmPassword', Password::defaults()],
            'confirmPassword' => ['required', 'string', 'max:72'],
        ]);

        $status = PasswordBroker::reset([
            'email' => strtolower(trim($data['email'])),
            'token' => $data['token'],
            'password' => $data['password'],
        ], function (User $user, string $password) use ($request): void {
            DB::transaction(function () use ($user, $password, $request): void {
                $user->forceFill([
                    'password' => $password,
                    'password_changed_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();
                $user->tokens()->delete();

                $this->logActivity(
                    $request,
                    'Reset password',
                    'User',
                    (string) $user->id,
                    $user->username,
                    'Password reset through email link',
                );
            });
        });

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            return response()->json([
                'message' => 'This password reset link is invalid or has expired.',
            ], 422);
        }

        return response()->json(['message' => 'Password reset successfully.']);
    }

    public function me(Request $request)
    {
        return response()->json(['user' => new UserResource($request->user())]);
    }

    public function logout(Request $request)
    {
        $this->logActivity($request, 'Logged out', 'User', (string) $request->user()->id, $request->user()->username);

        $accessToken = $request->user()->currentAccessToken();
        if ($accessToken instanceof PersonalAccessToken) {
            $accessToken->delete();
        } elseif ($request->hasSession() && Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'You have been logged out.']);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'email' => ['nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        if (isset($data['name'])) {
            $user->name = trim($data['name']);
        }
        if (array_key_exists('email', $data)) {
            $user->email = ! empty($data['email']) ? strtolower(trim($data['email'])) : null;
        }
        $user->save();

        $this->logActivity($request, 'Updated own profile', 'User', (string) $user->id, $user->username);

        return response()->json(['message' => 'Profile updated.', 'user' => new UserResource($user)]);
    }

    public function updateAvatar(Request $request)
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();
        $oldAvatarPath = $user->avatar_path;
        $avatarPath = $request->file('avatar')->store('avatars', 'public');

        $user->update(['avatar_path' => $avatarPath]);

        if ($oldAvatarPath) {
            Storage::disk('public')->delete($oldAvatarPath);
        }

        $this->logActivity($request, 'Changed profile picture', 'User', (string) $user->id, $user->username);

        return response()->json([
            'message' => 'Profile picture updated.',
            'user' => new UserResource($user),
        ]);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'password' => ['required', 'string', 'max:72', Password::defaults()],
        ]);

        $user = $request->user();
        if (! Hash::check($data['currentPassword'], $user->password)) {
            return response()->json(['message' => 'Your current password is incorrect.'], 400);
        }

        $usesBearerToken = $user->currentAccessToken() instanceof PersonalAccessToken;
        $token = DB::transaction(function () use ($data, $request, $user, $usesBearerToken): ?string {
            $user->update(['password' => $data['password'], 'password_changed_at' => now()]);
            $user->tokens()->delete();
            $this->logActivity($request, 'Changed password', 'User', (string) $user->id, $user->username);

            return $usesBearerToken
                ? $user->createToken('spa-token')->plainTextToken
                : null;
        });

        if (! $usesBearerToken && $request->hasSession()) {
            $request->session()->regenerate();
        }

        $response = [
            'message' => 'Password updated successfully.',
        ];

        if ($token !== null) {
            $response['token'] = $token;
        }

        return response()->json($response);
    }

    private function authenticate(Request $request, User $user): ?string
    {
        if ($request->attributes->get('sanctum') === true) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return null;
        }

        return $user->createToken('spa-token')->plainTextToken;
    }
}
