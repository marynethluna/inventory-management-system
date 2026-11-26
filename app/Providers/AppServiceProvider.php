<?php

namespace App\Providers;

use App\Models\User;
use Closure;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        ResetPasswordNotification::createUrlUsing(static function (User $user, string $token): string {
            $query = http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);

            return rtrim((string) config('app.url'), '/').'/reset-password?'.$query;
        });

        Password::defaults(static fn (): Password => Password::min(8)
            ->mixedCase()
            ->numbers()
            ->rules(static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match('/[\p{P}\p{S}]/u', $value) !== 1) {
                    $fail('The password must include at least one special character.');
                }
            }));

        RateLimiter::for('auth-login', function (Request $request): array {
            $identifier = Str::lower(trim((string) $request->input('username', '')));
            $ipAddress = (string) $request->ip();

            return [
                Limit::perMinute(10)->by("auth-login:ip:{$ipAddress}"),
                Limit::perMinute(5)->by("auth-login:account:{$identifier}|{$ipAddress}"),
            ];
        });

        $matrix = [
            'dashboard:read' => ['Administrator', 'Inventory Staff', 'Viewer'],
            'inventory:read' => ['Administrator', 'Inventory Staff', 'Viewer'],
            'inventory:create' => ['Administrator', 'Inventory Staff'],
            'inventory:update' => ['Administrator', 'Inventory Staff'],
            'inventory:archive' => ['Administrator'],
            'transactions:read' => ['Administrator', 'Inventory Staff'],
            'transactions:create' => ['Administrator', 'Inventory Staff'],
            'transactions:adjust' => ['Administrator'],
            'borrows:read' => ['Administrator', 'Inventory Staff'],
            'borrows:create' => ['Administrator', 'Inventory Staff'],
            'borrows:update' => ['Administrator', 'Inventory Staff'],
            'categories:read' => ['Administrator', 'Inventory Staff', 'Viewer'],
            'categories:manage' => ['Administrator'],
            'places:read' => ['Administrator', 'Inventory Staff', 'Viewer'],
            'places:manage' => ['Administrator'],
            'reports:read' => ['Administrator', 'Inventory Staff', 'Viewer'],
            'reports:generate' => ['Administrator'],
            'users:read' => ['Administrator'],
            'users:manage' => ['Administrator'],
            'logs:read' => ['Administrator'],
            'settings:manage' => ['Administrator'],
        ];

        foreach ($matrix as $permission => $allowedRoles) {
            Gate::define($permission, fn (User $user) => $user->is_active && in_array($user->role, $allowedRoles, true));
        }
    }
}
