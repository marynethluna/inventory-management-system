<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PasswordResetException;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\PasswordResetService;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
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

    public function sendPasswordResetLink(Request $request, PasswordResetService $passwordResetService): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'email', 'max:120'],
        ]);

        return response()->json($passwordResetService->send($data['login'], $request->ip()));
    }

    public function verifyPasswordReset(Request $request, PasswordResetService $passwordResetService): JsonResponse
    {
        $data = $request->validate([
            'login' => ['nullable', 'required_without:token', 'email', 'max:120'],
            'token' => ['nullable', 'required_without:login', 'string', 'max:128'],
            'code' => ['nullable', 'required_with:login', 'digits:6'],
        ]);

        if (isset($data['token']) && (isset($data['login']) || isset($data['code']))) {
            return response()->json([
                'message' => 'Use either a reset link or an email and code.',
            ], 422);
        }

        try {
            if (isset($data['token'])) {
                $passwordResetService->verifyToken($data['token']);
            } else {
                $passwordResetService->verifyCode($data['login'], $data['code']);
            }
        } catch (PasswordResetException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        return response()->json(['message' => 'Code verified.']);
    }

    public function resetPassword(Request $request, PasswordResetService $passwordResetService): JsonResponse
    {
        $data = $request->validate([
            'login' => ['nullable', 'required_without:token', 'email', 'max:120'],
            'token' => ['nullable', 'required_without:login', 'string', 'max:128'],
            'code' => ['nullable', 'required_with:login', 'digits:6'],
            'password' => ['required', 'string', 'max:72', Password::defaults()],
            'confirm_password' => ['required', 'string', 'max:72', 'same:password'],
        ]);

        if (isset($data['token']) && (isset($data['login']) || isset($data['code']))) {
            return response()->json([
                'message' => 'Use either a reset link or an email and code.',
            ], 422);
        }

        try {
            $user = $passwordResetService->reset(
                $data['login'] ?? null,
                $data['code'] ?? null,
                $data['token'] ?? null,
                $data['password'],
            );
        } catch (PasswordResetException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->validator->errors()->first(),
                'errors' => $exception->errors(),
            ], 422);
        }

        $this->logActivity(
            $request,
            'Reset password',
            'User',
            (string) $user->id,
            $user->username,
            'Password reset through email code or link',
        );

        if ($request->hasSession() && Auth::guard('web')->id() === $user->id) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => 'Your password has been reset. Log in with your new password.',
            'redirect' => '/login',
        ]);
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
